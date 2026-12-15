<?php

declare(strict_types=1);

namespace Msgmcp\Models;

final class MediaAsset
{
    public function __construct(
        public readonly string $assetId,
        public readonly string $mimeType,
        public readonly int $byteCount,
    ) {
    }
}
