<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

use Psr\Log\LoggerInterface;

/**
 * A primary store backed by a second shared one (plan section 1, "No
 * writable store"). When a save to the primary fails (APCu full, disk
 * full, a failed rename, an unusable storePath), the record goes to the
 * fallback, so the next request on the host still finds it and does not
 * fetch. Load reads both and serves the newer record. The ERROR for the
 * failing primary is logged once per hour per host: when it was logged
 * travels in the shared record, not in this (per-request) object.
 *
 * The lock is the primary's, unless the primary cannot be used at all.
 *
 * @internal
 */
final class FallbackStore implements SnapshotStore
{
    private const ERROR_EVERY = 3600.0;

    private bool $fallbackHeld = false;

    public function __construct(
        private readonly SnapshotStore $primary,
        private readonly SnapshotStore $fallback,
        private readonly LoggerInterface $logger,
        /** The primary is known unusable: lock on the fallback instead. */
        private readonly bool $primaryUnusable = false,
        /** Why the primary is unusable, for the ERROR. */
        private readonly string $why = '',
    ) {}

    public function load(): ?StoreRecord
    {
        $a = $this->primaryUnusable ? null : $this->primary->load();
        $b = $this->fallback->load();
        $this->fallbackHeld = $b !== null;
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return self::touched($b) > self::touched($a) ? $b : $a;
    }

    public function save(StoreRecord $record): void
    {
        $error = $this->why;
        if (!$this->primaryUnusable) {
            try {
                $this->primary->save($record);
                if ($this->fallbackHeld) {
                    // The primary takes writes again: drop the copy so it
                    // cannot outlive a newer primary record.
                    $this->fallback->delete();
                    $this->fallbackHeld = false;
                }

                return;
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }

        $now = microtime(true);
        $log = $record->storeErrorLoggedAt === null || $now - $record->storeErrorLoggedAt >= self::ERROR_EVERY;
        if ($log) {
            $record->storeErrorLoggedAt = $now;
        }
        try {
            $this->fallback->save($record);
        } catch (\Throwable $e) {
            throw new \RuntimeException(\sprintf('%s: %s; %s: %s', $this->primary->describe(), $error, $this->fallback->describe(), $e->getMessage()), 0, $e);
        }
        $this->fallbackHeld = true;
        if ($log) {
            $this->logger->error(\sprintf(
                '[quonfig] could not write the snapshot store (%s): %s. Using %s instead. Fix the permissions or free space, or set storePath to a writable directory shared by the processes on this host. (Logged at most once an hour.)',
                $this->primary->describe(),
                $error,
                $this->fallback->describe(),
            ));
        }
    }

    public function tryLock(): bool
    {
        return $this->lockStore()->tryLock();
    }

    public function extendLock(float $seconds): void
    {
        $this->lockStore()->extendLock($seconds);
    }

    public function unlock(): void
    {
        $this->lockStore()->unlock();
    }

    public function delete(): void
    {
        $this->primary->delete();
        $this->fallback->delete();
    }

    public function describe(): string
    {
        return $this->primary->describe() . ' (fallback ' . $this->fallback->describe() . ')';
    }

    private function lockStore(): SnapshotStore
    {
        return $this->primaryUnusable ? $this->fallback : $this->primary;
    }

    private static function touched(StoreRecord $r): float
    {
        return max($r->fetchedAt ?? 0.0, $r->failure->lastFailureAt ?? 0.0);
    }
}
