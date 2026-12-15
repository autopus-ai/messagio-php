<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** message.sms or message.lms, quantity 1-1,000,000. */
final class QuoteInput
{
    public function __construct(
        public readonly string $productCode,
        public readonly int $quantity,
    ) {
    }
}
