<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/** A weighted distribution (A/B test or percentage rollout). @internal */
final class WeightedValues
{
    /** @param list<WeightedEntry> $entries */
    public function __construct(
        public readonly array $entries,
        public readonly string $hashByPropertyName,
    ) {}
}
