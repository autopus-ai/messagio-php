<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

/**
 * A refused item. index points into the caller's own list; code is a contract rejection code,
 * or item_too_large for an item that could not fit in a request and was never sent.
 * dropped_consent is not a failure and must not be retried.
 */
final class Rejection
{
    public function __construct(public readonly int $index, public readonly string $code)
    {
    }
}
