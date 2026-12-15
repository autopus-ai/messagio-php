<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** Rows as decoded JSON objects; request the next page explicitly with nextCursor. */
final class Page
{
    public function __construct(
        public readonly array $items,
        public readonly ?string $nextCursor,
    ) {
    }
}
