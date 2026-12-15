<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\Generated\Defaults;
use Msgmcp\MsgmcpException;

/**
 * The runtime every generated operation calls. It holds the caller-supplied origins,
 * credentials and the bound workspace. It builds a request once per call and may send it again
 * under the rule in Retry for a call the contract marks safe; no redirect, per-operation request and
 * answer bounds, strict decoding, the typed 202
 * PostApprovalPendingException and the typed refusal. Generated code passes a static operation
 * descriptor; nothing here knows a route.
 */
final class Runtime
{
    public const USER_AGENT = 'msgmcp-sdk-php/0.1.0';
    public const DEFAULT_MAX_RETRIES = Retry::DEFAULT_MAX_RETRIES;
    public const DEFAULT_TOTAL_TIMEOUT = Retry::DEFAULT_TOTAL_TIMEOUT;
    /** The answer cap, nesting depth and attempt timeout are generated: every SDK shares them. */
    private const JSON_LIMIT = Defaults::RESPONSE_LIMIT;
    private const BYTES_LIMIT = 8388608;
    private const DEPTH = Defaults::DEPTH;
    private const TOKENS = 1048576;

    /** @var array<string,string> */
    private readonly array $origins;
    private readonly Exchange $exchange;
    private readonly float $timeout;
    private readonly RetryClock $clock;
    private int $maxRetries;

    public function __construct(
        ?string $publicOrigin = null,
        ?string $p5Origin = null,
        ?string $crmIngestOrigin = null,
        #[\SensitiveParameter] private readonly ?string $apiKey = null,
        #[\SensitiveParameter] private readonly ?string $ingestKey = null,
        private readonly ?string $publishableKey = null,
        private readonly ?string $workspaceId = null,
        float $timeoutSeconds = Defaults::TIMEOUT_SECONDS,
        float $connectTimeoutSeconds = 10.0,
        ?Exchange $exchange = null,
        int $maxRetries = Retry::DEFAULT_MAX_RETRIES,
        private readonly float $totalTimeout = Retry::DEFAULT_TOTAL_TIMEOUT,
        ?RetryClock $clock = null,
    ) {
        $origins = ['public' => $publicOrigin, 'p5' => $p5Origin, 'crm_ingest' => $crmIngestOrigin];
        MsgmcpException::require(array_filter($origins) !== []);
        $this->origins = array_map([Transport::class, 'origin'], array_filter($origins, fn ($o) => $o !== null));
        MsgmcpException::require($apiKey === null || (strlen($apiKey) <= 249
            && preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $apiKey) === 1));
        $ingestKey === null || Params::visible($ingestKey, 256);
        $publishableKey === null || Params::visible($publishableKey, 256);
        MsgmcpException::require($workspaceId === null || self::pathValue($workspaceId));
        MsgmcpException::require($timeoutSeconds > 0 && $timeoutSeconds <= 300
            && $connectTimeoutSeconds > 0 && $connectTimeoutSeconds <= $timeoutSeconds);
        $this->exchange = $exchange ?? new CurlExchange($timeoutSeconds, $connectTimeoutSeconds);
        $this->timeout = $timeoutSeconds;
        $this->maxRetries = $maxRetries;
        $this->clock = $clock ?? new Retry();
    }

    /**
     * A copy with another maxRetries, for one call or a group of them; 0 is one attempt. It cannot
     * make a call retry that the contract marks never.
     */
    public function withMaxRetries(int $maxRetries): self
    {
        $copy = clone $this;
        $copy->maxRetries = $maxRetries;
        return $copy;
    }

    /**
     * One operation call. $op is the generated descriptor: id, method, path, origin, credential,
     * success (status => json|bytes|empty), media, request (json|multipart|binary), idempotent
     * (a required 1-128 key) or idempotency 'optional' (1-256, generated when null), credentialQuery, maxBody, maxResponse, maxDepth, maxTokens, codes.
     *
     * @param array<string,mixed> $op
     * @param array<string,mixed> $path
     * @param array<string,mixed> $query
     * @param array<string,?string> $headers
     */
    public function call(array $op, array $path, array $query, mixed $body, ?string $idempotencyKey, array $headers = []): mixed
    {
        $origin = $this->origins[$op['origin']] ?? throw MsgmcpException::validation();
        $lines = ['Accept: ' . ($op['media'] ?? 'application/json'), 'Cache-Control: no-store', 'User-Agent: ' . self::USER_AGENT];
        $secrets = array_filter([$this->apiKey, $this->ingestKey]);
        $credential = match ($op['credential']) {
            'api_key' => $this->apiKey,
            'crm_ingest_key' => $this->ingestKey,
            default => null,
        };
        if (isset($op['credentialQuery'])) {
            $query[$op['credentialQuery']] = $this->publishableKey ?? throw MsgmcpException::validation();
        } else {
            $lines[] = 'Authorization: Bearer ' . ($credential ?? throw MsgmcpException::validation());
        }
        $key = null;
        if ($op['idempotent'] ?? false) {
            Params::visible($idempotencyKey, 128);
            $key = $idempotencyKey;
        } elseif (($op['idempotency'] ?? null) === 'optional') {
            // Resend-style optional key: the caller's verbatim, else one UUID v4 for this call.
            $key = $idempotencyKey ?? Params::uuid4();
            Params::visible($key, 256);
        }
        if ($key !== null) {
            $lines[] = 'Idempotency-Key: ' . $key;
        }
        foreach ($headers as $name => $value) {
            if ($value !== null) {
                MsgmcpException::require(preg_match('/^[\x20-\x7E]{1,1024}$/D', $value) === 1);
                $lines[] = $name . ': ' . $value;
            }
        }
        $encoded = null;
        if ($body !== null && isset($op['request'])) {
            [$type, $encoded] = match ($op['request']) {
                'multipart' => Body::multipart($body),
                'binary' => Body::binary($body),
                default => ['application/json', Body::json($body)],
            };
            MsgmcpException::require(!isset($op['maxBody']) || strlen($encoded) <= $op['maxBody']);
            $lines[] = 'Content-Type: ' . $type;
        }
        $url = $origin . $this->path($op['path'], $path) . self::query($query);
        $json = in_array('json', $op['success'], true);
        $limit = $op['maxResponse'] ?? ($json ? self::JSON_LIMIT : self::BYTES_LIMIT);
        try {
            return Retry::drive($op, $this->timeout, $this->maxRetries, $this->totalTimeout, $this->clock,
                fn (float $timeout) => $this->answer($op, $this->exchange->send($op['method'], $url, $lines, $encoded, $limit, $timeout), $limit, $secrets));
        } catch (MsgmcpException $error) {
            // Every attempt carried the same key: the failure reports it so the caller can reconcile.
            throw $key === null ? $error : $error->withIdempotencyKey($key);
        }
    }

    /** @param list<string> $secrets */
    private function answer(array $op, Response $response, int $limit, array $secrets): mixed
    {
        $status = $response->status;
        if ($status >= 300 && $status < 400) {
            throw MsgmcpException::protocol('redirect', $status);
        }
        $length = $response->header('content-length');
        if (strlen($response->body) > $limit) {
            throw MsgmcpException::protocol('response_too_large');
        }
        if ($response->header('content-encoding') !== null || ($length !== null && $length !== (string) strlen($response->body))) {
            throw MsgmcpException::protocol('invalid_framing');
        }
        foreach ($secrets as $secret) {
            if (str_contains($response->body, $secret)) {
                throw MsgmcpException::protocol('credential_echo');
            }
        }
        $kind = $op['success'][(string) $status] ?? ($status >= 200 && $status < 300 ? ($op['success']['2XX'] ?? null) : null);
        $type = strtolower(trim(explode(';', $response->header('content-type') ?? '')[0]));
        if ($kind === null) {
            $value = null;
            if ($type === 'application/json') {
                try {
                    $value = Json::decodeBounded($response->body, $op['maxDepth'] ?? self::DEPTH, $op['maxTokens'] ?? self::TOKENS);
                } catch (MsgmcpException) {
                    $value = null;
                }
            }
            $refusal = Refusal::from($response, $value, $op['codes'] ?? []);
            throw $refusal->refusingRetry($refusal->envelope === 'p1' && ($value['retryable'] ?? null) === false);
        }
        if ($kind === 'empty') {
            return null;
        }
        if ($kind === 'bytes') {
            return $type === strtolower($op['media']) ? $response->body : throw MsgmcpException::protocol('invalid_content_type');
        }
        if ($type !== 'application/json') {
            throw MsgmcpException::protocol('invalid_content_type');
        }
        $value = Json::decodeBounded($response->body, $op['maxDepth'] ?? self::DEPTH, $op['maxTokens'] ?? self::TOKENS);
        ErrorMapper::raiseIfHeld($status, $value);
        return $value;
    }

    /** @param array<string,mixed> $values */
    private function path(string $template, array $values): string
    {
        if (str_contains($template, '{workspace_id}')) {
            $values['workspace_id'] = $this->workspaceId ?? throw MsgmcpException::validation();
        }
        return preg_replace_callback('/\{([A-Za-z0-9_]+)\}/', static function (array $m) use ($values): string {
            $value = $values[$m[1]] ?? null;
            $value = $value instanceof \BackedEnum ? $value->value : $value;
            $value = is_int($value) ? (string) $value : $value;
            MsgmcpException::require(is_string($value) && self::pathValue($value));
            return rawurlencode($value);
        }, $template);
    }

    /** A path value: 1-1024 bytes of UTF-8 without control characters, never "." or "..". */
    private static function pathValue(string $value): bool
    {
        return $value !== '' && $value !== '.' && $value !== '..' && strlen($value) <= 1024
            && preg_match('/^[^\x00-\x1F\x7F]+$/Du', $value) === 1;
    }

    /** @param array<string,mixed> $values */
    private static function query(array $values): string
    {
        $pairs = [];
        foreach ($values as $name => $value) {
            if ($value === null) {
                continue;
            }
            $value = $value instanceof \BackedEnum ? $value->value : $value;
            $value = is_bool($value) ? ($value ? 'true' : 'false') : $value;
            MsgmcpException::require(is_string($value) || is_int($value) || (is_float($value) && is_finite($value)));
            MsgmcpException::require(!is_string($value) || preg_match('//u', $value) === 1);
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }
        return $pairs === [] ? '' : '?' . implode('&', $pairs);
    }

    public function __debugInfo(): array
    {
        return ['credentials' => 'redacted'];
    }
}
