<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/** @internal */
final class Meta
{
    public function __construct(
        public readonly string $version,
        public readonly string $environment,
        public readonly string $workspaceId,
        /** Monotonic per-branch commit counter; 0 when the server omits it. */
        public readonly int $generation,
    ) {}
}
