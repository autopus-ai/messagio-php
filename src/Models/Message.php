<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/**
 * A masked message projection. delivery_unknown is a state, never a retry signal. A send answer
 * may be 'scheduled' by the advertising night deferral (deferred set) and carries its advertising
 * findings (a list of ComplianceWarning), composition and price; reads leave them empty.
 */
final class Message
{
    public function __construct(
        public readonly string $messageId,
        public readonly string $state,
        public readonly bool $replayed,
        public readonly MessageType $resolvedType,
        public readonly Mode $mode,
        public readonly int $titleBytes,
        public readonly int $bodyBytes,
        public readonly int $mediaCount,
        public readonly string $recipientMask,
        public readonly ?Deferral $deferred = null,
        public readonly array $complianceWarnings = [],
        public readonly ?AdvertisingComposition $advertising = null,
        public readonly ?MessagePrice $price = null,
    ) {
    }
}
