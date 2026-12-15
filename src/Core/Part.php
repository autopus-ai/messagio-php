<?php

declare(strict_types=1);

namespace Msgmcp\Core;

/** One part of a multipart/form-data request body (for example a JPEG under the name "media"). */
final class Part
{
    public function __construct(
        public readonly string $name,
        public readonly string $contentType,
        public readonly string $data,
    ) {
    }
}
