<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

/**
 * APCu, shared by every worker of one FPM master. Keys live under their
 * own prefix with explicit TTLs. The lock is apcu_add() with a TTL, so a
 * holder killed mid-fetch frees it when the TTL ends.
 *
 * @internal
 */
final class ApcuStore implements SnapshotStore
{
    /** The snapshot outlives any sane TTL; the TTL only bounds an abandoned key. */
    private const RECORD_TTL = 7 * 86400;

    private bool $holding = false;

    public function __construct(
        public readonly string $id,
        /** Lock TTL in seconds: 2 * hedgeAbort + 3s (15s by default). */
        private readonly int $lockTtl = 15,
    ) {}

    public static function available(): bool
    {
        return \function_exists('apcu_enabled') && apcu_enabled();
    }

    private function key(string $suffix): string
    {
        return 'quonfig:v1:' . $this->id . ':' . $suffix;
    }

    public function load(): ?StoreRecord
    {
        $data = apcu_fetch($this->key('snapshot'), $ok);

        return $ok && \is_string($data) ? Serializer::decode($data) : null;
    }

    public function save(StoreRecord $record): void
    {
        if (!apcu_store($this->key('snapshot'), Serializer::encode($record), self::RECORD_TTL)) {
            throw new \RuntimeException('apcu_store failed (is apc.shm_size too small?)');
        }
    }

    public function tryLock(): bool
    {
        if ($this->holding) {
            return true;
        }
        $this->holding = apcu_add($this->key('lock'), getmypid(), $this->lockTtl);

        return $this->holding;
    }

    public function unlock(): void
    {
        if ($this->holding) {
            apcu_delete($this->key('lock'));
            $this->holding = false;
        }
    }

    public function describe(): string
    {
        return 'apcu';
    }

    public function __destruct()
    {
        $this->unlock();
    }
}
