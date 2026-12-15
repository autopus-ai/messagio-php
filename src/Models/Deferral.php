<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** An advertising send reserved for the next 08:01 KST: status is SCHEDULED; instants are RFC 3339. */
final class Deferral
{
    public function __construct(
        public readonly string $status,
        public readonly string $scheduledAt,
        public readonly string $deferredFrom,
    ) {
    }
}
