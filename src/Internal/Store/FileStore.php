<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

/**
 * A snapshot file, `<dir>/<id>.snapshot`, written tmp-then-rename so a
 * reader never sees a torn write, plus `<id>.lock` taken with
 * flock(LOCK_EX|LOCK_NB).
 *
 * The directory is private to this user: directory 0700, files 0600, and
 * a directory another user owns or can write is refused, since the
 * snapshot holds config values and anyone who can replace it decides what
 * the app serves.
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
            $old = umask(0o077);
            $made = @mkdir($this->dir, 0o700, true);
            umask($old);
            if (!$made && !is_dir($this->dir)) {
                return 'cannot create the directory';
            }
        }
        if (($why = $this->untrusted()) !== null) {
            return $why;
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

    /** Why a private directory cannot be trusted, or null. */
    private function untrusted(): ?string
    {
        clearstatcache(true, $this->dir);
        if (is_link($this->dir)) {
            return 'the directory is a symlink';
        }
        $owner = @fileowner($this->dir);
        if (\function_exists('posix_geteuid') && $owner !== posix_geteuid()) {
            return \sprintf('the directory is owned by uid %s, not this process (uid %d)', var_export($owner, true), posix_geteuid());
        }
        $perms = @fileperms($this->dir);
        if ($perms === false || ($perms & 0o022) !== 0) {
            return \sprintf('the directory is writable by other users (mode %04o)', (int) $perms & 0o7777);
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
        $old = umask(0o077);
        $written = @file_put_contents($tmp, Serializer::encode($record));
        umask($old);
        if ($written === false) {
            @unlink($tmp);

            throw new \RuntimeException('cannot write ' . $tmp);
        }
        @chmod($tmp, 0o600);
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
        $old = umask(0o077);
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

    /** flock has no TTL: the OS frees it when the holder dies. */
    public function extendLock(float $seconds): void {}

    public function delete(): void
    {
        @unlink($this->path());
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
