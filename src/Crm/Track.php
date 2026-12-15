<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

/**
 * A named event. eventId and timestamp may be null: the client then mints a lowercase UUIDv4 and
 * the current instant, and returns the id so the event can be resent and counted as a replay.
 * properties and context hold JSON values (scalars, lists and maps).
 */
final class Track implements Item
{
    public function __construct(
        public readonly string $event,
        public readonly ?string $userId = null,
        public readonly ?string $anonymousId = null,
        public readonly ?string $eventId = null,
        public readonly ?\DateTimeInterface $timestamp = null,
        public readonly ?array $properties = null,
        public readonly ?array $context = null,
    ) {
    }
}
