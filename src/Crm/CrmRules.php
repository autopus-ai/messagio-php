<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

/**
 * The contract's clock-skew window and in-order batch cutting, shared by every SDK through
 * contracts/v1/crm-vectors (clock-skew.json and split.json).
 *
 * @internal
 */
final class CrmRules
{
    /** Milliseconds since the epoch for a contract timestamp. */
    public static function millis(string $timestamp): int
    {
        $at = new \DateTimeImmutable($timestamp);
        return intdiv((int) $at->format('Uu'), 1000);
    }

    public static function format(int $millis): string
    {
        $seconds = intdiv($millis, 1000) - ($millis % 1000 < 0 ? 1 : 0);
        $rest = $millis - $seconds * 1000;
        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $rest);
    }

    /**
     * The server's skew correction and time window for one item timestamp.
     *
     * @return array{outcome:string,timestamp:?string,adjusted:bool}
     */
    public static function adjustClock(string $receivedAt, ?string $sentAt, string $timestamp): array
    {
        $received = self::millis($receivedAt);
        $occurred = self::millis($timestamp);
        $adjusted = false;
        if ($sentAt !== null) {
            $offset = $received - self::millis($sentAt);
            if (abs($offset) > 60000) {
                $occurred += $offset;
                $adjusted = true;
            }
        }
        if ($occurred < $received - 2592000000) {
            return ['outcome' => 'too_old', 'timestamp' => null, 'adjusted' => $adjusted];
        }
        if ($occurred > $received + 600000) {
            return ['outcome' => 'clamped', 'timestamp' => self::format($received), 'adjusted' => true];
        }
        return ['outcome' => 'accepted', 'timestamp' => self::format($occurred), 'adjusted' => $adjusted];
    }

    /**
     * Greedy in-order cutting: overhead plus every item plus one comma per item after the first.
     *
     * @param list<int> $sizes
     * @return array{chunks:list<list<int>>,oversize:list<int>}
     */
    public static function split(array $sizes, int $maxItems, int $maxBytes, int $overhead): array
    {
        $chunks = [];
        $oversize = [];
        $current = [];
        $used = $overhead;
        foreach ($sizes as $index => $size) {
            if ($overhead + $size > $maxBytes) {
                $oversize[] = $index;
                continue;
            }
            if (count($current) === $maxItems || $used + ($current === [] ? $size : $size + 1) > $maxBytes) {
                $chunks[] = $current;
                $current = [];
                $used = $overhead;
            }
            $used += $current === [] ? $size : $size + 1;
            $current[] = $index;
        }
        if ($current !== []) {
            $chunks[] = $current;
        }
        return ['chunks' => $chunks, 'oversize' => $oversize];
    }
}
