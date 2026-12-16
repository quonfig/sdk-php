<?php

declare(strict_types=1);

namespace Quonfig\Internal\Evaluator;

use Quonfig\Internal\Envelope\Value;

/** @internal */
final class WeightedResult
{
    public function __construct(
        public readonly Value $value,
        public readonly int $index,
        public readonly ?string $missingHashProperty,
    ) {}

    public function withRuleIndex(int $ruleIndex): EvalMatch
    {
        return new EvalMatch($this->value, $ruleIndex, true, $this->index, $this->missingHashProperty);
    }
}
