<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

use Msgmcp\MsgmcpException;

/**
 * Compact JSON in the byte form of JavaScript's JSON.stringify. The contract measures
 * properties, context and batch bodies in UTF-8 bytes of exactly that form, and identity token
 * claims must be byte-identical to every other SDK's.
 *
 * A PHP list (including the empty array) is a JSON array, an associative array or stdClass is
 * an object. Members the contract types as objects are written through object(), so an empty
 * PHP array there is "{}".
 *
 * @internal
 */
final class CrmJson
{
    public static function write(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return self::number($value);
        }
        if (is_string($value)) {
            return self::string($value);
        }
        if ($value instanceof \stdClass) {
            return self::object(get_object_vars($value));
        }
        if (is_array($value)) {
            return array_is_list($value)
                ? '[' . implode(',', array_map([self::class, 'write'], $value)) . ']'
                : self::object($value);
        }
        throw MsgmcpException::validation();
    }

    public static function object(array|\stdClass $map): string
    {
        $parts = [];
        foreach (($map instanceof \stdClass ? get_object_vars($map) : $map) as $key => $value) {
            $parts[] = self::string((string) $key) . ':' . self::write($value);
        }
        return '{' . implode(',', $parts) . '}';
    }

    public static function bytes(mixed $value): int
    {
        return strlen(self::write($value));
    }

    public static function finite(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    private static function number(float $value): string
    {
        if (!is_finite($value)) {
            throw MsgmcpException::validation();
        }
        if ($value === floor($value) && abs($value) < 1e15) {
            return sprintf('%.0f', $value);
        }
        // PHP writes 1.0e+21 where JavaScript writes 1e+21.
        return preg_replace('/\.0(?=e)/', '', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private static function string(string $value): string
    {
        try {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw MsgmcpException::validation();
        }
    }
}
