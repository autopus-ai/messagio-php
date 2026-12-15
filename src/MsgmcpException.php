<?php

declare(strict_types=1);

namespace Msgmcp;

/**
 * A sanitized failure. It never carries upstream text, URLs, request data, the API key or the
 * original transport error: only a closed kind, the HTTP status, a bounded refusal code from the
 * route's own vocabulary and the server's request id when it stated one.
 *
 * A network failure after a mutation may have an unknown outcome: reconcile with the same
 * persisted idempotency key, never with a new one.
 */
class MsgmcpException extends \RuntimeException
{
    public readonly ErrorKind $kind;
    public readonly ?int $status;
    /** The declared refusal code; "http_error" for an unrecognised one, the kind otherwise. */
    public readonly string $errorCode;
    public readonly ?string $requestId;
    /** Present on send_auth_required and foreign_access_denied: the gate's bounded reason. */
    public readonly ?string $reason;
    /** Seconds from a Retry-After answer header. */
    public readonly ?int $retryAfter;
    /** Generated operations: the refusal envelope read ("p1", "p2" or "error_string"). */
    public readonly ?string $envelope;
    private ?string $idempotencyKey = null;
    private ?int $attempts = null;
    private bool $noRetry = false;

    public function __construct(
        ErrorKind $kind,
        ?int $status = null,
        ?string $code = null,
        ?string $requestId = null,
        ?string $reason = null,
        ?int $retryAfter = null,
        ?string $envelope = null,
    ) {
        parent::__construct('msgmcp ' . $kind->value . ' error', $status ?? 0);
        $this->kind = $kind;
        $this->status = $status;
        $this->errorCode = $code ?? $kind->value;
        $this->requestId = $requestId;
        $this->reason = $reason;
        $this->retryAfter = $retryAfter;
        $this->envelope = $envelope;
    }

    /**
     * The Idempotency-Key the failed request carried (the caller's or, on an operation whose key
     * is optional, the one generated for the call); null when it carried none. Call again with it
     * to reconcile an ambiguous outcome. The idempotency key deduplicates acceptance of a request;
     * it does not make delivery exactly-once.
     */
    public function idempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    /** @internal Records the key the failed request carried. */
    public function withIdempotencyKey(string $key): static
    {
        $this->idempotencyKey = $key;
        return $this;
    }

    /** How many attempts the call started, on a failure of a generated operation; otherwise null. */
    public function attempts(): ?int
    {
        return $this->attempts;
    }

    /** @internal Records the attempts the call started. */
    public function withAttempts(int $attempts): static
    {
        $this->attempts = $attempts;
        return $this;
    }

    /** @internal A P1 guidance of retryable false, the one guidance value the client obeys. */
    public function refusesRetry(): bool
    {
        return $this->noRetry;
    }

    /** @internal Records a P1 guidance of retryable false. */
    public function refusingRetry(bool $refuses): static
    {
        $this->noRetry = $refuses;
        return $this;
    }

    public static function validation(?string $code = null): self
    {
        return new self(ErrorKind::Validation, null, $code);
    }

    /**
     * A malformed or refused answer. $code names the rule when one applies: redirect,
     * response_too_large, duplicate_key, depth_exceeded, token_limit, invalid_json, invalid_shape.
     */
    public static function protocol(?string $code = null, ?int $status = null): self
    {
        return new self(ErrorKind::Protocol, $status, $code);
    }

    /** @internal Throws a validation failure unless the caller's input is acceptable. */
    public static function require(bool $valid): void
    {
        if (!$valid) {
            throw self::validation();
        }
    }
}
