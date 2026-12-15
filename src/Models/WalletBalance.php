<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** posted - held = available. Separate reads are not an atomic snapshot. */
final class WalletBalance
{
    public function __construct(
        public readonly Money $posted,
        public readonly Money $held,
        public readonly Money $available,
    ) {
    }
}
