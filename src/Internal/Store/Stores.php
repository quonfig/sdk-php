<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

use Psr\Log\LoggerInterface;

/**
 * Picks the snapshot store (plan D3):
 *   - storePath set: a file in that directory (the refresher mode, and
 *     what a deploy that shares one store between the CLI and FPM uses);
 *   - else APCu when it is enabled;
 *   - else a file under sys_get_temp_dir()/quonfig;
 *   - and when the chosen file store is not writable, one ERROR naming the
 *     path and reason, then process memory (never a fetch per request).
 *
 * @internal
 */
final class Stores
{
    /** @var array<string, true> paths already reported unusable in this process */
    private static array $reported = [];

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

    public static function select(?string $storePath, string $id, LoggerInterface $logger, int $lockTtl = 15): SnapshotStore
    {
        if ($storePath === null && ApcuStore::available()) {
            return new ApcuStore($id, $lockTtl);
        }
        $file = new FileStore($storePath ?? rtrim(sys_get_temp_dir(), '/') . '/quonfig', $id);
        $why = $file->probe();
        if ($why === null) {
            return $file;
        }
        if (!isset(self::$reported[$file->dir])) {
            self::$reported[$file->dir] = true;
            $logger->error(\sprintf(
                '[quonfig] snapshot store %s is unusable (%s); keeping the snapshot in process memory instead, so each process fetches its own. Fix the permissions or set storePath to a writable directory shared by the processes on this host.',
                $file->dir,
                $why,
            ));
        }

        return new MemoryStore($id);
    }
}
