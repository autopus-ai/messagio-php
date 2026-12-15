<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** A list of WalletEntry and the next cursor, when there is one. */
final class WalletEntriesPage
{
    public function __construct(
        public readonly array $entries,
        public readonly ?string $nextCursor,
    ) {
    }
}
