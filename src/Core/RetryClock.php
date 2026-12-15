<?php

declare(strict_types=1);

namespace Msgmcp\Core;

/**
 * The monotonic time, sleep and randomness the retry rule runs on. The default is the system's;
 * a test injects a fake.
 *
 * @internal
 */
interface RetryClock
{
    /** Seconds since an arbitrary fixed start. */
    public function now(): float;

    public function sleep(float $seconds): void;

    /** A value in [0, 1]. */
    public function random(): float;
}
