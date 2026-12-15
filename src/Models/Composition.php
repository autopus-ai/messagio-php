<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** One single-recipient message; variables map names to values. Never printed by var_dump. */
final class Composition
{
    public function __construct(
        public readonly string $senderId,
        public readonly string $recipient,
        public readonly Classification $classification,
        public readonly Mode $mode,
        public readonly MessageType $requestedType,
        public readonly string $body,
        public readonly ?string $title = null,
        public readonly array $variables = [],
        public readonly ?string $assetId = null,
        public readonly ?AdOptions $advertising = null,
    ) {
    }

    public function __debugInfo(): array
    {
        return ['redacted' => true];
    }
}
