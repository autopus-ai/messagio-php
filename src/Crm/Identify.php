<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

/** Attaches traits and consent to a user or an anonymous visitor. */
final class Identify implements Item
{
    public function __construct(
        public readonly ?string $userId = null,
        public readonly ?string $anonymousId = null,
        public readonly ?string $eventId = null,
        public readonly ?\DateTimeInterface $timestamp = null,
        public readonly ?array $traits = null,
        public readonly ?Consent $consent = null,
        public readonly ?array $context = null,
    ) {
    }
}
