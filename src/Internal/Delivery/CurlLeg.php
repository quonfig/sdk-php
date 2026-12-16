<?php

declare(strict_types=1);

namespace Quonfig\Internal\Delivery;

/**
 * Mutable per-leg state while a curl handle runs.
 *
 * @internal
 */
final class CurlLeg
{
    public string $body = '';

    public ?string $etag = null;

    public bool $oversized = false;

    public function __construct(
        public readonly int $index,
        public readonly \CurlHandle $handle,
    ) {}
}
