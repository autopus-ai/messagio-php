<?php

declare(strict_types=1);

namespace Msgmcp\Models;

final class SuppressionQuery
{
    public function __construct(
        public readonly ?string $senderId = null,
        public readonly ?int $limit = null,
        public readonly ?string $cursor = null,
    ) {
    }
}
