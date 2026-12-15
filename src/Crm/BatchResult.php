<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

/**
 * A batch is cut into requests that commit independently. unsent lists the caller indexes never
 * delivered because a request failed as a whole, and error is that failure.
 */
final class BatchResult
{
    /**
     * @param list<Rejection> $rejected
     * @param list<string> $eventIds
     * @param list<int> $unsent
     */
    public function __construct(
        public readonly int $accepted,
        public readonly int $duplicate,
        public readonly array $rejected,
        public readonly array $eventIds,
        public readonly array $unsent,
        public readonly ?\Msgmcp\MsgmcpException $error,
    ) {
    }
}
