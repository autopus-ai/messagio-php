<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\ErrorKind;
use Msgmcp\MsgmcpException;
use Msgmcp\SendAuthRequiredException;

/**
 * Reads a generated operation's refusal into the typed error. The three envelopes are P2
 * {"error":{"code","message","request_id",...}}, P1 {"code","message"} (optionally field, reason,
 * index, request_id and the email guidance; no other member) and the gate's {"error":"<code>","reason",...}. A code surfaces only when it is in the declared vocabulary
 * (the contract's x-msgmcp-error-codes plus the gate and route codes of ErrorMapper); anything
 * else is "http_error". The request id comes from the body, else from X-Request-Id; Retry-After
 * is reported in seconds. Messages are never kept.
 *
 * @internal
 */
final class Refusal
{
    private const VISIBLE = '/^[!-~]{1,128}$/D';
    private const CODE = '/^[a-z][a-z0-9_]{0,63}$/D';

    /** @param array<string,true> $vocabulary */
    public static function from(Response $response, mixed $body, array $vocabulary): MsgmcpException
    {
        $status = $response->status;
        $header = self::visible($response->header('x-request-id'));
        $retry = $response->header('retry-after');
        $retry = $retry !== null && preg_match('/^[0-9]{1,9}$/D', $retry) === 1 ? (int) $retry : null;
        if (!is_array($body)) {
            return new MsgmcpException(ErrorKind::Http, $status, 'http_error', $header, null, $retry);
        }
        $error = $body['error'] ?? null;
        if (is_string($error)) {
            return new MsgmcpException(ErrorKind::Http, $status, self::known($error, $vocabulary), $header,
                self::token($body['reason'] ?? null), $retry, 'error_string');
        }
        if (is_array($error)) {
            $request = self::visible($error['request_id'] ?? null) ?? $header;
            $code = self::known($error['code'] ?? null, $vocabulary);
            $reason = self::token($error['reason'] ?? null);
            if ($code === 'send_auth_required' && $reason !== null) {
                return new SendAuthRequiredException($status, $request, $reason, self::visible($error['sender_id'] ?? null),
                    ($error['bulk'] ?? false) === true);
            }
            $kind = $code === 'body_search_not_enabled' ? ErrorKind::BodySearchNotEnabled : ErrorKind::Http;
            return new MsgmcpException($kind, $status, $code, $request, $reason, $retry, 'p2');
        }
        if (self::flat($body)) {
            return new MsgmcpException(ErrorKind::Http, $status, self::known($body['code'], $vocabulary),
                $header ?? self::visible($body['request_id'] ?? null), null, $retry, 'p1');
        }
        return new MsgmcpException(ErrorKind::Http, $status, 'http_error', $header, null, $retry);
    }

    /**
     * The flat P1 body: code and a non-empty message, optionally field, reason, index (>= 0) and
     * request_id (the email error body), and the email guidance: impact,
     * next_action and actor (strings), retryable (a boolean) and retry_after_seconds (>= 0); their
     * values are not kept. Any other or wrong-typed member is not P1.
     *
     * @param array<mixed> $body
     */
    private static function flat(array $body): bool
    {
        if (!is_string($body['code'] ?? null) || !is_string($body['message'] ?? null) || $body['message'] === '') {
            return false;
        }
        foreach ($body as $name => $value) {
            $valid = match ($name) {
                'code', 'message', 'field', 'reason', 'request_id', 'impact', 'next_action', 'actor' => is_string($value),
                'retryable' => is_bool($value),
                'index', 'retry_after_seconds' => is_int($value) && $value >= 0,
                default => false,
            };
            if (!$valid) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,true> $vocabulary */
    private static function known(mixed $code, array $vocabulary): string
    {
        if (!is_string($code) || preg_match(self::CODE, $code) !== 1) {
            return 'http_error';
        }
        $declared = isset($vocabulary[$code]) || in_array($code, ErrorMapper::ROUTE, true)
            || in_array($code, ErrorMapper::GATE, true) || $code === 'foreign_access_denied';
        return $declared ? $code : 'http_error';
    }

    private static function visible(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::VISIBLE, $value) === 1 ? $value : null;
    }

    private static function token(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-z_]{1,32}$/D', $value) === 1 ? $value : null;
    }
}
