<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** KRW at scale 2: amountMinor is hundredths of a won. */
final class Money
{
    public function __construct(
        public readonly string $currency,
        public readonly int $scale,
        public readonly int $amountMinor,
    ) {
    }
}
