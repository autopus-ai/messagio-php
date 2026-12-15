<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/**
 * What the server did to an ADVERTISEMENT message. renderedPrefix and renderedSuffix are the exact
 * text put before and after the member's body; addedBytes may be negative.
 */
final class AdvertisingComposition
{
    public function __construct(
        public readonly bool $applied,
        public readonly ?string $compose,
        public readonly ?string $senderName,
        public readonly ?string $optOutNumber,
        public readonly string $titleLabelFix,
        public readonly ?string $labelFix,
        public readonly bool $senderInserted,
        public readonly bool $footerAppended,
        public readonly string $renderedPrefix,
        public readonly string $renderedSuffix,
        public readonly int $addedBytes,
        public readonly ?string $typeBefore,
        public readonly ?string $typeAfter,
    ) {
    }
}
