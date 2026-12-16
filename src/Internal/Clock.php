<?php

declare(strict_types=1);

namespace Quonfig\Internal;

/**
 * Wall-clock time and sleeping, behind an interface so the init loop,
 * backoff and probe windows can be tested on a fake clock.
 *
 * @internal
 */
interface Clock
{
    /** Unix time in seconds. */
    public function now(): float;

    public function sleep(float $seconds): void;
}
