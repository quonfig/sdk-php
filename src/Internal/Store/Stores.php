<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

use Psr\Log\LoggerInterface;

/**
 * Picks the snapshot store (plan D3):
 *   - APCu when it is enabled, backed by the per-user temp-dir file;
 *   - else the per-user temp-dir file, sys_get_temp_dir()/quonfig-<uid>
 *     (0700, files 0600).
 * A store that cannot be written falls through to its backing store with
 * one ERROR an hour per host (FallbackStore), so requests keep sharing a
 * snapshot instead of each fetching. Only when nothing shared is writable
 * does it log an ERROR and keep the snapshot in process memory, which
 * carries over only in long-lived workers (see MemoryStore).
 *
 * @internal
 */
final class Stores
{
    /** @var array<string, true> paths already reported unusable in this process */
    private static array $reported = [];

    /** Test seam: a private directory used as the primary store. */
    private static ?string $testDir = null;

    private function __construct() {}

    /**
     * The store id: sha256 of the SDK key and delivery URLs, so two keys
     * (or one key against two delivery domains) never share a snapshot.
     *
     * @param list<string> $apiUrls
     */
    public static function id(string $sdkKey, array $apiUrls): string
    {
        return substr(hash('sha256', $sdkKey . "\n" . implode("\n", $apiUrls)), 0, 12);
    }

    /** The private per-user file store under $base (sys_get_temp_dir() by default). */
    public static function tempFileStore(string $base, string $id): FileStore
    {
        $uid = \function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();

        return new FileStore(rtrim($base, '/') . '/quonfig-' . (int) $uid, $id);
    }

    /**
     * Test seam: make select() use a file store in $dir (0700, owned by
     * this user) as the primary store, backed only by process memory
     * (never APCu or the per-user temp store), so tests never see each
     * other's snapshots. Null restores the default. Not an option: nothing
     * a Client is constructed with reaches it.
     *
     * @internal tests only
     */
    public static function useDirForTests(?string $dir): void
    {
        self::$testDir = $dir;
    }

    public static function select(string $id, LoggerInterface $logger, int $lockTtl = 15, ?string $tempBase = null): SnapshotStore
    {
        $temp = static function () use ($tempBase, $id): ?FileStore {
            $store = self::tempFileStore($tempBase ?? sys_get_temp_dir(), $id);

            return $store->probe() === null ? $store : null;
        };
        $apcu = ApcuStore::available() ? new ApcuStore($id, $lockTtl) : null;

        if (self::$testDir !== null) {
            $primary = new FileStore(self::$testDir, $id);
            $why = $primary->probe();
            $dir = $primary->dir;
            $backing = new MemoryStore('test:' . self::$testDir . ':' . $id);
        } elseif ($apcu !== null) {
            $primary = $apcu;
            $why = null;
            $dir = '';
            $backing = $temp();
        } else {
            $primary = self::tempFileStore($tempBase ?? sys_get_temp_dir(), $id);
            $why = $primary->probe();
            $dir = $primary->dir;
            $backing = null;
        }

        if ($backing !== null) {
            return new FallbackStore($primary, $backing, $logger, $why !== null, $why ?? '');
        }
        if ($why === null) {
            // Nothing shared to fall back to: a failed save keeps the
            // snapshot for this process (long-lived workers) only.
            return new FallbackStore($primary, new MemoryStore($id), $logger);
        }
        if (!isset(self::$reported[$dir])) {
            self::$reported[$dir] = true;
            $logger->error(\sprintf(
                '[quonfig] snapshot store %s is unusable (%s) and neither APCu nor a private temp directory is available; keeping the snapshot in process memory instead, so under PHP-FPM every request fetches config. Fix the permissions of the temp directory, or enable APCu.',
                $dir,
                $why,
            ));
        }

        return new MemoryStore($id);
    }
}
