<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/** @internal */
final class Criterion
{
    public function __construct(
        public readonly string $propertyName,
        public readonly string $operator,
        public readonly ?Value $valueToMatch,
    ) {}
}
