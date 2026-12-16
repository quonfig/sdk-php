<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/** @internal */
final class WeightedEntry
{
    public function __construct(
        public readonly int $weight,
        public readonly Value $value,
    ) {}
}
