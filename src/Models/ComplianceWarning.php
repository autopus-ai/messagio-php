<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** An advisory or enforced advertising finding of a preview. */
final class ComplianceWarning
{
    public function __construct(
        public readonly string $code,
        public readonly string $severity,
    ) {
    }
}
