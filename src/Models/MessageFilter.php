<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** A window of at most 31 days, optionally narrowed by state and channel. */
final class MessageFilter
{
    public function __construct(
        public readonly \DateTimeInterface $from,
        public readonly \DateTimeInterface $to,
        public readonly ?string $status = null,
        public readonly ?MessageType $type = null,
    ) {
    }
}
