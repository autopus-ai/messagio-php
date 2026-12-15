<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

/**
 * Local item checks in the contract's x-rejection-precedence order, so an item this client
 * refuses carries exactly the code the server would answer. contracts/v1/crm-vectors pins every
 * rule; the server stays authoritative.
 *
 * @internal
 */
final class CrmValidation
{
    public const USER_ID = '/^[^\x00-\x1f\x7f]{1,128}$/Du';
    private const ANONYMOUS_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
    private const PROPERTY_KEY = '/^[A-Za-z0-9_.:-]{1,64}$/D';
    private const TRAIT_KEY = '/^[a-z][a-z0-9_]{0,39}$/D';
    private const KEYS = [
        'track' => ['type', 'event_id', 'event', 'anonymous_id', 'user_id', 'timestamp', 'properties', 'context'],
        'identify' => ['type', 'event_id', 'anonymous_id', 'user_id', 'timestamp', 'traits', 'consent', 'context'],
    ];
    private const CONTEXT = ['library' => ['name', 'version'], 'app' => ['id', 'version', 'build'], 'os' => ['name', 'version']];

    public static function eventName(mixed $name): bool
    {
        return is_string($name) && preg_match('/^[a-z][a-z0-9_.:]{0,63}$/D', $name) === 1
            && preg_match('/[0-9]{6}/', $name) !== 1;
    }

    public static function piiHint(string $key): bool
    {
        return preg_match('/(^|[_.:-])(phone|mobile|tel|email|mail|rrn|jumin|ssn|card|password|passwd)([_.:-]|$)/i', $key) === 1;
    }

    /** The map behind an object value, or null when the value is not an object. */
    public static function map(mixed $value): ?array
    {
        if ($value instanceof \stdClass) {
            return get_object_vars($value);
        }
        return is_array($value) && ($value === [] || !array_is_list($value)) ? $value : null;
    }

    private static function points(string $value): int
    {
        return preg_match_all('/./su', $value);
    }

    private static function scalar(mixed $value): bool
    {
        return $value === null || is_bool($value) || is_string($value) || CrmJson::finite($value);
    }

    // Depth counts the properties object as 1 and each nested container as one more level.
    private static function property(mixed $value, int $depth): bool
    {
        if (is_string($value)) {
            return strlen($value) <= 1024;
        }
        if (self::scalar($value)) {
            return true;
        }
        if ($depth >= 2) {
            return false;
        }
        if (is_array($value) && array_is_list($value)) {
            return count($value) <= 64 && array_reduce($value, fn ($ok, $v) => $ok && self::property($v, $depth + 1), true);
        }
        $map = self::map($value);
        return $map !== null && self::object($map, $depth + 1);
    }

    private static function object(array $map, int $depth): bool
    {
        if (count($map) > 64) {
            return false;
        }
        foreach ($map as $key => $value) {
            if (preg_match(self::PROPERTY_KEY, (string) $key) !== 1 || !self::property($value, $depth)) {
                return false;
            }
        }
        return true;
    }

    private static function properties(mixed $value): ?string
    {
        $map = self::map($value);
        if ($map === null || !self::object($map, 1)) {
            return 'properties_invalid';
        }
        return strlen(CrmJson::object($map)) > 8192 ? 'properties_too_large' : null;
    }

    /** A secret key's identify may carry traits.email (a non-empty string, or null to remove it) where the email channel runs. */
    private static function traits(mixed $value, bool $secret): ?string
    {
        $map = self::map($value);
        if ($map === null || count($map) > 100) {
            return 'traits_invalid';
        }
        $reserved = false;
        foreach ($map as $key => $item) {
            $key = (string) $key;
            if (preg_match(self::TRAIT_KEY, $key) !== 1 || !self::scalar($item)
                || (is_string($item) && self::points($item) > 256)) {
                return 'traits_invalid';
            }
            if ($secret && $key === 'email') {
                if ($item !== null && (!is_string($item) || $item === '')) {
                    return 'traits_invalid';
                }
                continue;
            }
            $reserved = $reserved || in_array($key, ['email', 'name', 'external_id'], true);
        }
        return $reserved ? 'trait_reserved' : null;
    }

    private static function consent(mixed $value): ?string
    {
        $map = self::map($value);
        if ($map === null || $map === []) {
            return 'consent_invalid';
        }
        foreach ($map as $key => $item) {
            if (!in_array((string) $key, ['analytics', 'marketing'], true) || !in_array($item, ['GRANTED', 'DENIED'], true)) {
                return 'consent_invalid';
            }
        }
        return null;
    }

    private static function short(mixed $value): bool
    {
        return is_string($value) && self::points($value) <= 64;
    }

    private static function context(mixed $value): ?string
    {
        $map = self::map($value);
        if ($map === null) {
            return 'context_invalid';
        }
        foreach ($map as $key => $item) {
            $key = (string) $key;
            if ($key === 'locale' || $key === 'timezone') {
                if (!self::short($item)) {
                    return 'context_invalid';
                }
                continue;
            }
            $inner = self::map($item);
            if (!isset(self::CONTEXT[$key]) || $inner === null) {
                return 'context_invalid';
            }
            foreach ($inner as $field => $text) {
                if (!in_array((string) $field, self::CONTEXT[$key], true) || !self::short($text)) {
                    return 'context_invalid';
                }
            }
            if ($key === 'library' && (($inner['name'] ?? '') === '' || ($inner['version'] ?? '') === '')) {
                return 'context_invalid';
            }
        }
        return strlen(CrmJson::object($map)) > 1024 ? 'context_too_large' : null;
    }

    public static function timestamp(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(\.[0-9]{1,3})?Z$/D', $value, $m) !== 1) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60;
    }

    /** The first refusal in precedence order, or null. client selects the publishable route rules. */
    public static function validate(mixed $value, bool $client, bool $token): ?string
    {
        $item = self::map($value);
        $type = $item['type'] ?? null;
        if ($item === null || !is_string($type) || !isset(self::KEYS[$type])) {
            return 'item_invalid';
        }
        foreach (array_keys($item) as $key) {
            if (!in_array((string) $key, self::KEYS[$type], true)) {
                return 'item_invalid';
            }
        }
        $id = $item['event_id'] ?? null;
        if (!is_string($id) || preg_match('/^[!-~]{1,128}$/D', $id) !== 1) {
            return 'invalid_event_id';
        }
        if (!self::timestamp($item['timestamp'] ?? null)) {
            return 'invalid_timestamp';
        }
        $anonymous = array_key_exists('anonymous_id', $item);
        $user = array_key_exists('user_id', $item);
        if ($anonymous && !(is_string($item['anonymous_id']) && preg_match(self::ANONYMOUS_ID, $item['anonymous_id']) === 1)) {
            return 'invalid_anonymous_id';
        }
        if ($user && !(is_string($item['user_id']) && preg_match(self::USER_ID, $item['user_id']) === 1)) {
            return 'invalid_user_id';
        }
        if (!$anonymous && !$user) {
            return 'identity_missing';
        }
        $codes = $type === 'track'
            ? [self::eventName($item['event'] ?? null) ? null : 'invalid_event_name',
                array_key_exists('properties', $item) ? self::properties($item['properties']) : null]
            : [array_key_exists('traits', $item) ? self::traits($item['traits'], !$client) : null,
                array_key_exists('consent', $item) ? self::consent($item['consent']) : null];
        $codes[] = array_key_exists('context', $item) ? self::context($item['context']) : null;
        foreach ($codes as $code) {
            if ($code !== null) {
                return $code;
            }
        }
        if ($client && ($user || array_key_exists('traits', $item)) && !$token) {
            return 'identity_token_required';
        }
        $consent = self::map($item['consent'] ?? null);
        if ($client && $consent !== null && ($consent['marketing'] ?? null) === 'GRANTED') {
            return 'consent_not_allowed';
        }
        return null;
    }
}
