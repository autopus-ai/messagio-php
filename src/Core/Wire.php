<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\MsgmcpException;

/**
 * Typed reads and writes for generated models. A read refuses any value that does not match
 * the declared shape (protocol "invalid_shape"); unknown members of a closed object are
 * ignored, members of an open object are kept. Writes produce JSON objects (stdClass) so an
 * empty object never serialises as an array.
 *
 * @internal
 */
final class Wire
{
    /** @return array<string,mixed> */
    public static function object(mixed $value): array
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw self::shape();
        }
        return $value;
    }

    /** @param array<string,mixed> $object */
    public static function required(array $object, string $key): mixed
    {
        if (!array_key_exists($key, $object)) {
            throw self::shape();
        }
        return $object[$key];
    }

    /** @param array<string,mixed> $object */
    public static function optional(array $object, string $key, callable $read): mixed
    {
        return array_key_exists($key, $object) ? $read($object[$key]) : null;
    }

    /**
     * The members of an open object that are not declared properties.
     *
     * @param array<string,mixed> $object
     * @param list<string> $declared
     * @return array<string,mixed>
     */
    public static function extra(array $object, array $declared): array
    {
        return array_diff_key($object, array_flip($declared));
    }

    public static function string(mixed $value): string
    {
        return is_string($value) ? $value : throw self::shape();
    }

    public static function int(mixed $value): int
    {
        return is_int($value) ? $value : throw self::shape();
    }

    public static function number(mixed $value): int|float
    {
        return is_int($value) || is_float($value) ? $value : throw self::shape();
    }

    public static function bool(mixed $value): bool
    {
        return is_bool($value) ? $value : throw self::shape();
    }

    public static function null(mixed $value): mixed
    {
        return $value === null ? null : throw self::shape();
    }

    public static function literal(mixed $value, mixed $expected): mixed
    {
        return $value === $expected ? $value : throw self::shape();
    }

    /** @param list<string|int> $values */
    public static function oneOf(mixed $value, array $values): string|int
    {
        return (is_string($value) || is_int($value)) && in_array($value, $values, true) ? $value : throw self::shape();
    }

    public static function nullable(mixed $value, callable $read): mixed
    {
        return $value === null ? null : $read($value);
    }

    /** @return list<mixed> */
    public static function list(mixed $value, ?callable $read = null): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw self::shape();
        }
        return $read === null ? $value : array_map($read, $value);
    }

    /** @return array<string,mixed> */
    public static function map(mixed $value, ?callable $read = null): array
    {
        $object = self::object($value);
        if ($read !== null) {
            foreach ($object as $key => $item) {
                $object[$key] = $read($item);
            }
        }
        return $object;
    }

    /** The first member read that accepts the value (union types). @param list<callable> $reads */
    public static function anyOf(mixed $value, array $reads): mixed
    {
        foreach ($reads as $read) {
            try {
                return $read($value);
            } catch (MsgmcpException) {
                continue;
            }
        }
        throw self::shape();
    }

    /** Untyped JSON (opaque in the contract), kept as decoded. */
    public static function raw(mixed $value): mixed
    {
        return $value;
    }

    /**
     * A JSON object from declared members plus an open object's extra members. An extra member
     * that collides with a declared one, even only by case, is refused.
     *
     * @param array<string,mixed> $members
     * @param array<string,mixed> $extra
     */
    public static function emit(array $members, array $extra = []): \stdClass
    {
        foreach (array_keys($extra) as $key) {
            MsgmcpException::require(!isset(array_change_key_case($members)[strtolower((string) $key)]));
        }
        return (object) ($members + $extra);
    }

    /** @param array<string,mixed> $map */
    public static function asObject(array $map): \stdClass
    {
        return (object) $map;
    }

    private static function shape(): MsgmcpException
    {
        return MsgmcpException::protocol('invalid_shape');
    }
}
