<?php

declare(strict_types=1);

namespace Msgmcp;

/**
 * Receiver-side verification of a head 106 webhook delivery, identical to the TypeScript and
 * Java SDKs. The signed content is "<Msgmcp-Timestamp>.<raw body>", HMAC-SHA256 keyed by the
 * UTF-8 bytes of the whole whsec_ secret; Msgmcp-Signature may carry several comma-separated
 * v1=<64 lowercase hex> entries and any matching v1 entry is accepted.
 *
 * Everything that arrived with the request is untrusted, so verify() answers false and never
 * throws for it. Only caller misuse - a malformed secret or a negative tolerance - throws a
 * validation failure. Verify over the raw received body, never re-serialised JSON.
 */
final class WebhookSignature
{
    public const DEFAULT_TOLERANCE = 300;
    private const MAXIMUM_HEADER = 2048;

    private function __construct()
    {
    }

    /**
     * @param int|null $now Unix seconds; the system clock when null.
     * @param int $tolerance Seconds; a timestamp exactly this far away is still accepted.
     */
    public static function verify(
        string $payload,
        ?string $signatureHeader,
        ?string $timestampHeader,
        #[\SensitiveParameter] string $secret,
        int $tolerance = self::DEFAULT_TOLERANCE,
        ?int $now = null,
    ): bool {
        // Configuration first, so a mis-copied secret is reported even for a forged request.
        MsgmcpException::require(preg_match('/^whsec_[A-Za-z0-9_-]{43}$/D', $secret) === 1);
        MsgmcpException::require($tolerance >= 0);
        if ($timestampHeader === null || preg_match('/^[0-9]{1,12}$/D', $timestampHeader) !== 1) {
            return false;
        }
        $candidates = self::entries($signatureHeader);
        if ($candidates === []) {
            return false;
        }
        // The signature is checked even for a stale delivery so timing does not reveal which
        // of the two checks refused it.
        $expected = hash_hmac('sha256', $timestampHeader . '.' . $payload, $secret);
        $matched = false;
        foreach ($candidates as $candidate) {
            $matched = hash_equals($expected, $candidate) || $matched;
        }
        return $matched && abs(($now ?? time()) - (int) $timestampHeader) <= $tolerance;
    }

    /** @return list<string> The well-formed v1 entries; other versions are ignored. */
    private static function entries(?string $header): array
    {
        if ($header === null || strlen($header) > self::MAXIMUM_HEADER) {
            return [];
        }
        $out = [];
        foreach (explode(',', $header) as $raw) {
            $entry = trim($raw);
            if (preg_match('/^v1=[0-9a-f]{64}$/D', $entry) === 1) {
                $out[] = substr($entry, 3);
            }
        }
        return $out;
    }
}
