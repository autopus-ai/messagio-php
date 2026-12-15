<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\ErrorKind;
use Msgmcp\MsgmcpException;

/**
 * The retry rule of generated operations. The contract's x-msgmcp-retry on the
 * descriptor decides whether a call may repeat at all; nothing here looks at the method or the
 * key. Only 429, 5xx and network failures repeat, the key and the body bytes stay the ones the
 * first attempt sent, and maxRetries 0 is one attempt. PHP has no call cancellation, so a wait is
 * bounded by the deadline only.
 *
 * @internal
 */
final class Retry implements RetryClock
{
    public const DEFAULT_MAX_RETRIES = 2;
    public const DEFAULT_TOTAL_TIMEOUT = 60.0;
    private const MAX_TOTAL_TIMEOUT = 90.0;
    /** A longer Retry-After is not waited out: the failure returns at once, with retryAfter. */
    private const MAX_RETRY_AFTER_WAIT = 30.0;
    private const BACKOFF_BASE = 0.5;
    private const BACKOFF_CAP = 8.0;
    /** curl counts in whole milliseconds, and to it 0 means no timeout at all. */
    private const MIN_ATTEMPT = 0.001;

    public function now(): float
    {
        return hrtime(true) / 1e9;
    }

    public function sleep(float $seconds): void
    {
        usleep((int) ceil($seconds * 1e6));
    }

    public function random(): float
    {
        return mt_rand() / mt_getrandmax();
    }

    /**
     * Runs $attempt until it answers or a failure is final, which then reports the attempts. A
     * value out of range refuses the call before it sends anything.
     *
     * @param array<string,mixed> $op
     * @param \Closure(float):mixed $attempt takes the attempt's timeout in seconds
     */
    public static function drive(array $op, float $timeout, int $maxRetries, float $total, RetryClock $clock, \Closure $attempt): mixed
    {
        MsgmcpException::require($maxRetries >= 0 && $maxRetries <= 5 && $total > 0 && $total <= self::MAX_TOTAL_TIMEOUT);
        $retries = in_array($op['retry'] ?? 'never', ['safe', 'keyed'], true) ? $maxRetries : 0;
        $deadline = $retries === 0 ? null : $clock->now() + $total;
        $last = null;
        for ($attempts = 1; ; $attempts++) {
            $limit = $deadline === null ? $timeout : min($timeout, $deadline - $clock->now());
            if ($limit < self::MIN_ATTEMPT) {
                throw $last ?? (new MsgmcpException(ErrorKind::Network))->withAttempts($attempts - 1);
            }
            try {
                return $attempt($limit);
            } catch (MsgmcpException $failure) {
                $last = $failure;
                $failure->withAttempts($attempts);
                if ($attempts > $retries || !self::retryable($failure)) {
                    throw $failure;
                }
                $wait = self::wait($failure, $attempts, $clock);
                if ($wait > self::MAX_RETRY_AFTER_WAIT || $wait >= $deadline - $clock->now()) {
                    throw $failure;
                }
                $clock->sleep($wait);
                if ($deadline - $clock->now() <= 0) {
                    throw $failure;
                }
            }
        }
    }

    private static function wait(MsgmcpException $failure, int $attempts, RetryClock $clock): float
    {
        $base = min(self::BACKOFF_CAP, self::BACKOFF_BASE * 2 ** ($attempts - 1));
        return max((float) ($failure->retryAfter ?? 0), $base / 2 + $clock->random() * ($base / 2));
    }

    private static function retryable(MsgmcpException $failure): bool
    {
        return match ($failure->kind) {
            ErrorKind::Network => true,
            ErrorKind::Http => ($failure->status === 429 || $failure->status >= 500) && !$failure->refusesRetry(),
            default => false,
        };
    }
}
