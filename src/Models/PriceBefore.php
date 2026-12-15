<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** The type and unit price before the advertising text changed the type. */
final class PriceBefore
{
    public function __construct(
        public readonly string $resolvedType,
        public readonly ?int $unitMinor,
    ) {
    }
}
