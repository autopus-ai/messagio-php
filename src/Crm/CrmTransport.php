<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

use Msgmcp\ErrorKind;
use Msgmcp\Core\Json;
use Msgmcp\Core\Transport;
use Msgmcp\MsgmcpException;

/**
 * One ingest POST with the contract's opt-in retry rule. Only a code from the contract's errors
 * table is surfaced; the message is dropped because it may echo request content. A rejection
 * index outside the request it answers is a protocol failure.
 *
 * @internal
 */
final class CrmTransport
{
    // Public for CrmContractTest, which holds both lists to the contract.
    public const ERRORS = 'validation_failed invalid_json invalid_event_name invalid_event_id invalid_anonymous_id '
        . 'invalid_user_id invalid_timestamp identity_missing properties_invalid properties_too_large traits_invalid '
        . 'trait_reserved consent_invalid context_invalid context_too_large item_invalid too_old attribute_unregistered '
        . 'attribute_limit_reached event_name_blocked event_name_limit_reached event_name_unregistered unauthorized '
        . 'identity_token_invalid forbidden origin_not_allowed app_id_not_allowed identity_token_required consent_not_allowed consent_wording_required '
        . 'not_found method_not_allowed event_id_conflict crm_identity_conflict profile_erasing phone_unlink_denied_consent payload_too_large '
        . 'batch_too_large unsupported_media_type rate_limited crm_quota_exceeded profile_cap_reached internal_error crm_unavailable';
    public const REJECTIONS = 'item_invalid invalid_event_id invalid_timestamp invalid_anonymous_id invalid_user_id '
        . 'identity_missing invalid_event_name properties_invalid properties_too_large traits_invalid trait_reserved '
        . 'consent_invalid context_invalid context_too_large identity_token_required consent_not_allowed consent_wording_required too_old '
        . 'event_id_conflict dropped_consent attribute_unregistered attribute_limit_reached event_name_blocked '
        . 'event_name_limit_reached event_name_unregistered crm_identity_conflict profile_erasing profile_cap_reached phone_unlink_denied_consent';
    private const MAX_DELAY = 60000;

    /**
     * @param \Closure(int):void $sleeper milliseconds
     * @param \Closure():float $random in [0, 1)
     */
    public function __construct(
        private readonly string $base,
        private readonly Transport $http,
        private readonly int $maxRetries,
        private readonly \Closure $sleeper,
        private readonly \Closure $random,
    ) {
    }

    /** The contract's schedule: min(60 s, 1 s * 2^attempt), equal jitter, at least Retry-After. */
    public static function backoff(int $attempt, float $random, int $retryAfter): int
    {
        $delay = min(self::MAX_DELAY, 1000 << min($attempt, 16));
        $jittered = (int) ($delay / 2 + $random * $delay / 2);
        return min(self::MAX_DELAY, max($jittered, $retryAfter));
    }

    /**
     * @param \Closure():string $body rebuilt per attempt so sent_at is current
     * @return array{0:int,1:int,2:list<Rejection>}
     */
    public function post(string $path, \Closure $body, int $items): array
    {
        for ($attempt = 0; ; $attempt++) {
            [$status, $answer, $retryAfter] = $this->send($path, $body());
            if ($status === 200) {
                return self::result($answer, $items);
            }
            $code = self::code($answer);
            // A 429 profile_cap_reached is a rejection, not back-pressure: a retry is refused again.
            $retryable = $status === 0 || ($status === 429 && $code !== 'profile_cap_reached') || $status >= 500;
            if (!$retryable || $attempt >= $this->maxRetries) {
                throw $status === 0 ? new MsgmcpException(ErrorKind::Network)
                    : new MsgmcpException(ErrorKind::Http, $status, $code ?? 'http_error');
            }
            ($this->sleeper)(self::backoff($attempt, ($this->random)(), $retryAfter));
        }
    }

    /** @return array{0:int,1:?array,2:int} */
    private function send(string $path, string $body): array
    {
        try {
            $response = $this->http->request($this->base . $path, 'POST', $body, null, 'application/json', Transport::JSON_LIMIT);
        } catch (MsgmcpException $failure) {
            if ($failure->kind === ErrorKind::Network) {
                return [0, null, 0];
            }
            throw $failure;
        }
        $status = $response->status;
        $header = $response->header('retry-after') ?? '';
        $retryAfter = preg_match('/^[0-9]{1,6}$/D', $header) === 1 ? (int) $header * 1000 : 0;
        try {
            if ($response->header('content-type') !== 'application/json') {
                throw MsgmcpException::protocol();
            }
            $this->http->rejectCredential($response->body);
            $value = Json::decode($response->body);
            if (!is_array($value)) {
                throw MsgmcpException::protocol();
            }
            return [$status, $value, $retryAfter];
        } catch (MsgmcpException $failure) {
            // An intermediary's 429 or 5xx often carries an HTML page; it is still retryable.
            if ($status === 429 || $status >= 500) {
                return [$status, null, $retryAfter];
            }
            throw $failure;
        }
    }

    private static function code(?array $body): ?string
    {
        $inner = $body['error'] ?? null;
        if ($body === null || count($body) !== 1 || !is_array($inner) || count($inner) !== 2
            || !is_string($inner['message'] ?? null) || !is_string($inner['code'] ?? null)) {
            return null;
        }
        return in_array($inner['code'], explode(' ', self::ERRORS), true) ? $inner['code'] : null;
    }

    private static function count(mixed $value, int $max): int
    {
        if (!is_int($value) || $value < 0 || $value > $max) {
            throw MsgmcpException::protocol();
        }
        return $value;
    }

    /** @return array{0:int,1:int,2:list<Rejection>} */
    public static function result(?array $body, int $items): array
    {
        $rows = $body['rejected'] ?? null;
        if ($body === null || count($body) !== 3 || !is_array($rows) || !array_is_list($rows) || count($rows) > $items) {
            throw MsgmcpException::protocol();
        }
        $accepted = self::count($body['accepted'] ?? null, $items);
        $duplicate = self::count($body['duplicate'] ?? null, $items);
        $rejected = [];
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 2 || !is_string($row['code'] ?? null)
                || !in_array($row['code'], explode(' ', self::REJECTIONS), true)) {
                throw MsgmcpException::protocol();
            }
            $rejected[] = new Rejection(self::count($row['index'] ?? null, $items - 1), $row['code']);
        }
        if ($accepted + $duplicate + count($rejected) > $items) {
            throw MsgmcpException::protocol();
        }
        return [$accepted, $duplicate, $rejected];
    }
}
