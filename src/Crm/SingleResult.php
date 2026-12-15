<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

final class SingleResult
{
    /** @param list<Rejection> $rejected */
    public function __construct(
        public readonly int $accepted,
        public readonly int $duplicate,
        public readonly array $rejected,
        public readonly string $eventId,
    ) {
    }
}
