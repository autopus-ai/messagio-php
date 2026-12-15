<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

use Msgmcp\ErrorKind;
use Msgmcp\Core\Transport;
use Msgmcp\Generated\Defaults;
use Msgmcp\MsgmcpException;

/**
 * Writes CRM track and identify events from a customer backend with a secret ingest key
 * (msk_ev_<id>.<secret>), per contracts/v1/crm-ingest.schema.json. The routes are write-only.
 * Items are checked locally in the contract's precedence order, and a batch is cut into
 * requests within the 500-item and 512 KB caps.
 *
 * Retries are off by default. Ingest deduplicates on event_id, so a caller may opt in to up to
 * ten retries of 429, 5xx and network failures; a retry resends the identical item.
 */
final class CrmIngestClient
{
    private const SINGLE_MAX_BYTES = 32768;
    private const BATCH_MAX_ITEMS = 500;
    private const BATCH_MAX_BYTES = 524288;
    private const CALL_MAX_ITEMS = 10000;

    private readonly CrmTransport $transport;
    private readonly \Closure $clock;

    /**
     * @param ?\Closure(int):void $sleeper milliseconds; usleep when null
     * @param ?\Closure():float $random jitter source in [0, 1)
     * @param ?\Closure():int $clock unix milliseconds
     */
    public function __construct(
        string $origin,
        #[\SensitiveParameter] string $secretKey,
        int $maxRetries = 0,
        float $timeoutSeconds = Defaults::TIMEOUT_SECONDS,
        ?\Closure $sleeper = null,
        ?\Closure $random = null,
        ?\Closure $clock = null,
    ) {
        MsgmcpException::require(preg_match('/^msk_ev_[0-9a-f]{32}\.[A-Za-z0-9_-]{43}$/D', $secretKey) === 1);
        MsgmcpException::require($maxRetries >= 0 && $maxRetries <= 10 && $timeoutSeconds > 0 && $timeoutSeconds <= 300);
        $this->transport = new CrmTransport(Transport::origin($origin), new Transport($secretKey, $timeoutSeconds,
            min(10.0, $timeoutSeconds)), $maxRetries,
            $sleeper ?? static function (int $ms): void {
                usleep($ms * 1000);
            },
            $random ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1));
        $this->clock = $clock ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    public function track(Track $item): SingleResult
    {
        return $this->single('/v1/track', $item);
    }

    public function identify(Identify $item): SingleResult
    {
        return $this->single('/v1/identify', $item);
    }

    /**
     * Sends every valid item in order. A request that fails as a whole stops delivery: the
     * remaining caller indexes are returned as unsent with that failure. Resending the same
     * items with the returned event ids is safe.
     *
     * @param list<Item> $items
     */
    public function batch(array $items): BatchResult
    {
        MsgmcpException::require($items !== [] && array_is_list($items) && count($items) <= self::CALL_MAX_ITEMS);
        $prepared = [];
        $rejected = [];
        $valid = [];
        $sizes = [];
        foreach ($items as $index => $input) {
            MsgmcpException::require($input instanceof Item);
            $prepared[] = $item = $this->map($input);
            $code = $this->refusal($item);
            if ($code !== null) {
                $rejected[] = new Rejection($index, $code);
            } else {
                $valid[] = $index;
                $sizes[] = strlen(self::encode($item));
            }
        }
        $envelope = strlen('{"batch":[],"sent_at":"0000-00-00T00:00:00.000Z"}');
        $split = CrmRules::split($sizes, self::BATCH_MAX_ITEMS, self::BATCH_MAX_BYTES, $envelope);
        foreach ($split['oversize'] as $position) {
            $rejected[] = new Rejection($valid[$position], 'item_too_large');
        }
        $accepted = $duplicate = 0;
        $unsent = [];
        $error = null;
        foreach ($split['chunks'] as $positions) {
            $chunk = array_map(fn (int $p): int => $valid[$p], $positions);
            if ($error !== null) {
                array_push($unsent, ...$chunk);
                continue;
            }
            $batch = array_map(fn (int $i): string => self::encode($prepared[$i]), $chunk);
            try {
                [$a, $d, $rows] = $this->transport->post('/v1/batch', fn (): string =>
                    '{"batch":[' . implode(',', $batch) . '],"sent_at":' . CrmJson::write($this->now()) . '}', count($chunk));
                $accepted += $a;
                $duplicate += $d;
                foreach ($rows as $row) {
                    $rejected[] = new Rejection($chunk[$row->index], $row->code);
                }
            } catch (MsgmcpException $failure) {
                $error = $failure;
                array_push($unsent, ...$chunk);
            }
        }
        usort($rejected, fn (Rejection $l, Rejection $r): int => $l->index <=> $r->index);
        return new BatchResult($accepted, $duplicate, $rejected, array_map(fn ($i) => (string) $i['event_id'], $prepared), $unsent, $error);
    }

    private function single(string $path, Item $input): SingleResult
    {
        $item = $this->map($input);
        $code = $this->refusal($item);
        if ($code !== null) {
            throw new MsgmcpException(ErrorKind::Validation, null, $code);
        }
        $body = fn (): string => self::encode($item + ['sent_at' => $this->now()]);
        if (strlen($body()) > self::SINGLE_MAX_BYTES) {
            throw new MsgmcpException(ErrorKind::Validation, null, 'item_too_large');
        }
        [$accepted, $duplicate, $rejected] = $this->transport->post($path, $body, 1);
        return new SingleResult($accepted, $duplicate, $rejected, $item['event_id']);
    }

    private function refusal(array $item): ?string
    {
        $code = CrmValidation::validate($item, false, false);
        if ($code !== null) {
            return $code;
        }
        $now = $this->now();
        return CrmRules::adjustClock($now, $now, $item['timestamp'])['outcome'] === 'too_old' ? 'too_old' : null;
    }

    // The wire item in the contract's member order, minting event_id and timestamp when absent.
    // A caller's malformed event id is kept so validation refuses it rather than replacing it.
    private function map(Item $input): array
    {
        $track = $input instanceof Track;
        $item = ['type' => $track ? 'track' : 'identify', 'event_id' => $input->eventId ?? self::uuid()];
        if ($track) {
            $item['event'] = $input->event;
        }
        $item += array_filter(['anonymous_id' => $input->anonymousId, 'user_id' => $input->userId], fn ($v) => $v !== null);
        $item['timestamp'] = $input->timestamp === null ? $this->now()
            : CrmRules::format(intdiv((int) \DateTimeImmutable::createFromInterface($input->timestamp)->format('Uu'), 1000));
        if ($input instanceof Track && $input->properties !== null) {
            $item['properties'] = $input->properties;
        }
        if ($input instanceof Identify) {
            if ($input->traits !== null) {
                $item['traits'] = $input->traits;
            }
            if ($input->consent !== null) {
                $item['consent'] = array_filter(['analytics' => $input->consent->analytics?->value,
                    'marketing' => $input->consent->marketing?->value], fn ($v) => $v !== null);
            }
        }
        if ($input->context !== null) {
            $item['context'] = $input->context;
        }
        return $item;
    }

    // Writes an item with its object-typed members as JSON objects even when empty.
    private static function encode(array $item): string
    {
        $parts = [];
        foreach ($item as $key => $value) {
            $object = in_array($key, ['properties', 'traits', 'consent', 'context'], true) && is_array($value);
            $parts[] = CrmJson::write($key) . ':' . ($object ? CrmJson::object($value) : CrmJson::write($value));
        }
        return '{' . implode(',', $parts) . '}';
    }

    private function now(): string
    {
        return CrmRules::format(($this->clock)());
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
