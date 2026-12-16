<?php

declare(strict_types=1);

namespace Quonfig\Internal\Delivery;

use Quonfig\Internal\Envelope\ConfigEnvelope;

/**
 * One delivery leg's answer in a fetch cycle.
 *
 * @internal
 */
final class LegResult
{
    public function __construct(
        /** Index into the delivery URLs: 0 primary, 1 secondary. */
        public readonly int $index,
        /** The leg's URL as configured (may carry userinfo: never log it raw). */
        public readonly string $url,
        /** HTTP status, or 0 when no response came back. */
        public readonly int $status,
        /** A decoded, validated snapshot from a 200. */
        public readonly ?ConfigEnvelope $envelope = null,
        public readonly bool $notModified = false,
        /** Why the leg failed (redacted: no userinfo, no body); null on success. */
        public readonly ?string $error = null,
        /** The leg ended on a deadline (per-leg abort or the init deadline). */
        public readonly bool $timedOut = false,
        /** The ETag of a 200, stored only once the guard accepts it. */
        public readonly ?string $etag = null,
    ) {}

    public function ok(): bool
    {
        return $this->error === null;
    }
}
