<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\MsgmcpException;

/**
 * Operation-independent request parameter rules: visible bounded tokens, path segments that
 * cannot change the path or authority, UTF-8 text bounds, RFC 3339 instants and query encoding.
 * Generated operations build on these; nothing here knows a route.
 *
 * @internal
 */
final class Params
{
    public static function visible(mixed $value, int $max): void
    {
        MsgmcpException::require(is_string($value) && strlen($value) <= $max && preg_match('/^[!-~]+$/D', $value) === 1);
    }

    /** A lowercase random (version 4) UUID: the Idempotency-Key generated for one call. */
    public static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** One path segment: visible, bounded, and unable to change the path or the authority. */
    public static function segment(string $value): string
    {
        self::visible($value, 128);
        MsgmcpException::require($value !== '.' && $value !== '..' && strpbrk($value, '\\/?#%') === false);
        return rawurlencode($value);
    }

    public static function text(?string $value, int $maxBytes, bool $required): void
    {
        MsgmcpException::require($value !== null && (!$required || $value !== '') && strlen($value) <= $maxBytes
            && preg_match('//u', $value) === 1);
    }

    /** RFC 3339 UTC with the fraction trimmed, as the server echoes it. */
    public static function time(\DateTimeInterface $value): string
    {
        $utc = \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));
        MsgmcpException::require((int) $utc->format('Y') >= 1);
        $micro = rtrim($utc->format('u'), '0');
        return $utc->format('Y-m-d\TH:i:s') . ($micro === '' ? '' : '.' . $micro) . 'Z';
    }

    /** @param array<string,string> $values */
    public static function query(array $values): string
    {
        if ($values === []) {
            return '';
        }
        $pairs = [];
        foreach ($values as $key => $value) {
            $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode($value);
        }
        return '?' . implode('&', $pairs);
    }
}
