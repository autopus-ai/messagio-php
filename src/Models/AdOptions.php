<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/**
 * Advertising request fields, valid only with Classification::Advertisement; null keeps the server
 * default. compose: 'auto' (default) or 'manual'. senderName: 1-20 characters, at most 60 UTF-8
 * bytes. nightPolicy: 'defer' (default), 'refuse' or 'allow' inside 20:50-08:01 KST.
 */
final class AdOptions
{
    public function __construct(
        public readonly ?string $compose = null,
        public readonly ?string $senderName = null,
        public readonly ?string $nightPolicy = null,
    ) {
    }
}
