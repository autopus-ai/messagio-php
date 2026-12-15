<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/** An XLSX export as received. */
final class Download
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $filename,
        public readonly string $contentType,
    ) {
    }

    public function __debugInfo(): array
    {
        return ['filename' => $this->filename, 'bytes' => strlen($this->bytes)];
    }
}
