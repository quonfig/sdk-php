<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

/**
 * One compaction of the APCu slot ring, not yet committed (ApcuTelemetry).
 *
 * @internal
 */
final class Compaction
{
    /**
     * @param list<int>          $merged the slot numbers folded into $shared
     * @param array<int, float>  $late   slot numbers taken but not yet stored, with when they were first seen
     */
    public function __construct(
        public readonly Window $shared,
        public readonly array $merged,
        public readonly int $seq,
        public readonly array $late,
        public int $lost,
    ) {}
}
