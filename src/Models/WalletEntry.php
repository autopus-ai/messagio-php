<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** One signed ledger entry. */
final class WalletEntry
{
    public function __construct(
        public readonly string $entryId,
        public readonly Money $delta,
        public readonly string $createdAt,
    ) {
    }
}
