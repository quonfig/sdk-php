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

    /**
     * Keep a held lock for at least $seconds more (an APCu lock's TTL);
     * a no-op when the lock is not ours any more or has no TTL.
     */
    public function extendLock(float $seconds): void;

    public function unlock(): void;

    /** Remove the stored record, if any. */
    public function delete(): void;

    /** "apcu", "file <path>" or "memory", for logs. */
    public function describe(): string;
}
