<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

/**
 * A snapshot file, `<dir>/<id>.snapshot`, written tmp-then-rename so a
 * reader never sees a torn write, plus `<id>.lock` taken with
 * flock(LOCK_EX|LOCK_NB). Files are created group-readable/writable
 * (0664, directory 2775) so a refresher and the FPM user can share them
 * through a common group.
 *
 * @internal
 */
final class FileStore implements SnapshotStore
{
    /** @var resource|null */
    private $lockHandle = null;

    public function __construct(
        public readonly string $dir,
        public readonly string $id,
    ) {}

    public function path(): string
    {
        return rtrim($this->dir, '/') . '/' . $this->id . '.snapshot';
    }

    /**
     * Create the directory if needed and check it is writable.
     *
     * @return string|null why it is not usable, or null when it is
     */
    public function probe(): ?string
    {
        if (!is_dir($this->dir)) {
            $old = umask(0o002);
            $made = @mkdir($this->dir, 0o2775, true);
            umask($old);
            if (!$made && !is_dir($this->dir)) {
                return 'cannot create the directory';
            }
            if ($made) {
                // mkdir() drops the setgid bit; new files then inherit the group.
                @chmod($this->dir, 0o2775);
            }
        }
        if (!is_writable($this->dir)) {
            return 'the directory is not writable';
        }
        $file = $this->path();
        if (file_exists($file) && !is_readable($file)) {
            return 'the snapshot file is not readable';
        }

        return null;
    }

    public function load(): ?StoreRecord
    {
        $data = @file_get_contents($this->path());

        return \is_string($data) ? Serializer::decode($data) : null;
    }

    public function save(StoreRecord $record): void
    {
        $file = $this->path();
        $tmp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, Serializer::encode($record)) === false) {
            @unlink($tmp);

            throw new \RuntimeException('cannot write ' . $tmp);
        }
        @chmod($tmp, 0o664);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            throw new \RuntimeException('cannot rename into ' . $file);
        }
    }

    public function tryLock(): bool
    {
        if ($this->lockHandle !== null) {
            return true;
        }
        $lockFile = rtrim($this->dir, '/') . '/' . $this->id . '.lock';
        $old = umask(0o002);
        $h = @fopen($lockFile, 'c');
        umask($old);
        if ($h === false) {
            return false;
        }
        if (!flock($h, LOCK_EX | LOCK_NB)) {
            fclose($h);

            return false;
        }
        $this->lockHandle = $h;

        return true;
    }

    public function unlock(): void
    {
        if ($this->lockHandle !== null) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);
            $this->lockHandle = null;
        }
    }

    public function describe(): string
    {
        return 'file ' . $this->path();
    }

    public function __destruct()
    {
        $this->unlock();
    }
}
