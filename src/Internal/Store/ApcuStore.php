<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

/**
 * APCu, shared by every worker of one FPM master. Keys live under their
 * own prefix with explicit TTLs. The lock is apcu_add() of an owner token
 * with a TTL, so a holder killed mid-fetch frees it when the TTL ends. A
 * live holder that runs longer (an init loop under backoff) extends the
 * TTL before each wait, and a holder whose TTL ran out never extends or
 * deletes the lock someone else took since.
 *
 * @internal
 */
final class ApcuStore implements SnapshotStore
{
    /** The snapshot outlives any sane TTL; the TTL only bounds an abandoned key. */
    private const RECORD_TTL = 7 * 86400;

    /** Our token while we hold the lock (pid plus random), else null. */
    private ?string $token = null;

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
        if ($this->token !== null) {
            return true;
        }
        $token = getmypid() . ':' . bin2hex(random_bytes(8));
        if (!apcu_add($this->key('lock'), $token, $this->lockTtl)) {
            return false;
        }
        $this->token = $token;

        return true;
    }

    public function extendLock(float $seconds): void
    {
        if ($this->owns()) {
            apcu_store($this->key('lock'), $this->token, max($this->lockTtl, (int) ceil($seconds)));
        }
    }

    public function unlock(): void
    {
        if ($this->owns()) {
            apcu_delete($this->key('lock'));
        }
        $this->token = null;
    }

    public function delete(): void
    {
        apcu_delete($this->key('snapshot'));
    }

    /** Whether the lock key still holds our token (our TTL has not run out). */
    private function owns(): bool
    {
        return $this->token !== null && apcu_fetch($this->key('lock')) === $this->token;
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
