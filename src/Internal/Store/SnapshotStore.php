<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

/**
 * Where processes on one host share the config snapshot (APCu, a file, or
 * process memory as the last resort), plus the refresh lock.
 *
 * @internal
 */
interface SnapshotStore
{
    /** The record, or null when the store has none (or it is unreadable). */
    public function load(): ?StoreRecord;

    /** Write the record atomically. Callers hold the lock. */
    public function save(StoreRecord $record): void;

    /**
     * Try to take the refresh lock once. A holder that dies frees it (the
     * OS drops a file lock; an APCu lock has a TTL).
     */
    public function tryLock(): bool;

    public function unlock(): void;

    /** "apcu", "file <path>" or "memory", for logs. */
    public function describe(): string;
}
