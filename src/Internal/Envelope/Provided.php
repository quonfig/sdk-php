<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/** A value provided at runtime, e.g. source ENV_VAR with the variable in lookup. @internal */
final class Provided
{
    public function __construct(
        public readonly string $source,
        public readonly string $lookup,
    ) {}
}
