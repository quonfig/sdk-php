<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/** A set of criteria (all must match) and the value it produces. @internal */
final class Rule
{
    /** @param list<Criterion> $criteria */
    public function __construct(
        public readonly array $criteria,
        public readonly Value $value,
    ) {}
}
