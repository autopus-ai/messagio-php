<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/**
 * A previewed composition; complianceWarnings is a list of ComplianceWarning, adKeywords (only with
 * looks_like_advertisement) a list of strings.
 */
final class Preview
{
    public function __construct(
        public readonly MessageType $resolvedType,
        public readonly string $title,
        public readonly string $body,
        public readonly int $titleBytes,
        public readonly int $bodyBytes,
        public readonly int $mediaCount,
        public readonly string $compositionDigest,
        public readonly array $complianceWarnings,
        public readonly ?array $adKeywords = null,
        public readonly ?AdvertisingComposition $advertising = null,
        public readonly ?MessagePrice $price = null,
    ) {
    }

    public function __debugInfo(): array
    {
        return ['redacted' => true];
    }
}
