<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

/**
 * The shared failure state (plan section 3, init step 4): while
 * nextAttemptAt is in the future, no process on the host fetches. This is
 * the negative cache and the auth-failed probe window.
 *
 * @internal
 */
final class FailureRecord
{
    public function __construct(
        public float $lastFailureAt,
        public float $nextAttemptAt,
        /** Consecutive failed cycles in this episode (drives the backoff). */
        public int $attempt,
        /** Auth-failed (R2): the primary rejected the key and no leg succeeded. */
        public bool $authFailed,
        /** "unavailable", "unauthorized" or "timeout": what a cold request reports while the window lasts. */
        public string $reason,
        /** The init error message of the failure, for cold requests inside the window. */
        public string $message,
        /** When this episode's ERROR was logged; null if not yet. */
        public ?float $errorLoggedAt = null,
    ) {}
}
