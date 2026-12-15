<?php

declare(strict_types=1);

namespace Msgmcp\Models;

final class WalletEntriesQuery
{
    public function __construct(
        public readonly ?int $limit = null,
        public readonly ?string $cursor = null,
    ) {
    }
}
