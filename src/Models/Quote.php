<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** A priced quote. Creating it does not debit the wallet. */
final class Quote
{
    public function __construct(
        public readonly string $quoteId,
        public readonly string $productCode,
        public readonly int $quantity,
        public readonly Money $unit,
        public readonly Money $total,
        public readonly string $expiresAt,
        public readonly bool $replayed,
    ) {
    }
}
