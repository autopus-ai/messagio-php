<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

/** A null member leaves that consent unchanged; at least one must be stated. */
final class Consent
{
    public function __construct(
        public readonly ?ConsentValue $analytics = null,
        public readonly ?ConsentValue $marketing = null,
    ) {
    }
}
