<?php

declare(strict_types=1);

namespace Quonfig\Internal\Delivery;

/**
 * Delivery timing and policy, in seconds. The defaults are the server-SDK
 * defaults every Quonfig SDK ships (plan D9; sdk-go options.go).
 *
 * @internal
 */
final class DeliveryConfig
{
    public function __construct(
        /** <= 0: exactly one attempt, run to completion. */
        public readonly float $initTimeout = 10.0,
        /** Canonical: "fail", "wait" or "continue". */
        public readonly string $onInitFailure = 'fail',
        public readonly float $hedgeDelay = 2.0,
        public readonly float $hedgeAbort = 6.0,
        /** How old a snapshot gets before a request refreshes it (after the response). */
        public readonly float $ttl = 15.0,
        /** How long a cold request waits for another process's fetch. */
        public readonly float $lockWait = 1.0,
        /** No successful refresh for this long logs a WARN (one per minute). */
        public readonly float $staleWarnAfter = 600.0,
    ) {}
}
