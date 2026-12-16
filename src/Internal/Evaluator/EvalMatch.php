<?php

declare(strict_types=1);

namespace Quonfig\Internal\Evaluator;

use Quonfig\Internal\Envelope\Value;

/** The rule that matched and the value it produced. @internal */
final class EvalMatch
{
    public function __construct(
        public readonly Value $value,
        public readonly int $ruleIndex,
        /** The value came from a weighted_values split (reason SPLIT). */
        public readonly bool $isWeighted = false,
        public readonly int $weightedValueIndex = 0,
        /** The split's hashByPropertyName when it was missing from the context. */
        public readonly ?string $missingHashProperty = null,
        /** Every rule of the config's matched rule set is ALWAYS_TRUE-only. */
        public readonly bool $static = false,
    ) {}
}
