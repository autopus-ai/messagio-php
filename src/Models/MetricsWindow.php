<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** A closed monthly window ending at until: 1-12 months. */
final class MetricsWindow
{
    public function __construct(
        public readonly \DateTimeInterface $until,
        public readonly int $months = 1,
        public readonly ?MessageType $type = null,
    ) {
    }
}
