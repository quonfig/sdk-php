<?php

declare(strict_types=1);

namespace Quonfig\Tests\Support;

use Quonfig\Internal\Clock;

/** A clock that only moves when told to, or when the SDK sleeps. */
final class FakeClock implements Clock
{
    /** @var list<float> every sleep, in seconds */
    public array $sleeps = [];

    public function __construct(public float $now = 1_800_000_000.0) {}

    public function now(): float
    {
        return $this->now;
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $this->now += max(0.0, $seconds);
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }
}
