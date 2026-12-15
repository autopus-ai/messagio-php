<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** KRW minor units (scale 2); unitMinor and costMinor are null while no rate is published. */
final class MessagePrice
{
    public function __construct(
        public readonly string $resolvedType,
        public readonly ?int $unitMinor,
        public readonly ?int $costMinor,
        public readonly ?PriceBefore $before,
    ) {
    }
}
