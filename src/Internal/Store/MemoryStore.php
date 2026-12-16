<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

/**
 * Process memory: the last resort when no shared store is writable (plan
 * section 1). Shared by every client in the process with the same id, so a
 * long-lived worker (Octane, RoadRunner, FrankenPHP worker mode, the CLI)
 * still refreshes on a TTL rather than on every request.
 *
 * It does NOT help under PHP-FPM or mod_php: those reset every static
 * between requests, so with no APCu and no writable directory each
 * request starts cold and fetches. Nothing on such a host can carry state
 * between requests; the ERROR Stores logs says how to fix it.
 *
 * @internal
 */
final class MemoryStore implements SnapshotStore
{
    /** @var array<string, StoreRecord> */
    private static array $records = [];

    /** @var array<string, true> */
    private static array $locks = [];

    private bool $holding = false;

    public function __construct(public readonly string $id) {}

    public function load(): ?StoreRecord
    {
        // A copy, so a caller's edits land only through save().
        return isset(self::$records[$this->id]) ? Serializer::decode(Serializer::encode(self::$records[$this->id])) : null;
    }

    public function save(StoreRecord $record): void
    {
        self::$records[$this->id] = Serializer::decode(Serializer::encode($record)) ?? $record;
    }

    public function tryLock(): bool
    {
        if ($this->holding) {
            return true;
        }
        if (isset(self::$locks[$this->id])) {
            return false;
        }
        self::$locks[$this->id] = true;
        $this->holding = true;

        return true;
    }

    public function extendLock(float $seconds): void {}

    public function delete(): void
    {
        unset(self::$records[$this->id]);
    }

    public function unlock(): void
    {
        if ($this->holding) {
            unset(self::$locks[$this->id]);
            $this->holding = false;
        }
    }

    public function describe(): string
    {
        return 'memory';
    }

    public function __destruct()
    {
        $this->unlock();
    }
}
