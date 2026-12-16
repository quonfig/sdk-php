<?php

declare(strict_types=1);

namespace Quonfig\Internal\Datadir;

use Psr\Log\LoggerInterface;
use Quonfig\Internal\CountingLogger;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Store\ApcuStore;
use Quonfig\Internal\Store\SnapshotStore;
use Quonfig\Internal\Store\StoreRecord;
use Quonfig\Internal\Store\Stores;
use Quonfig\Version;

/**
 * The compiled-datadir cache (plan D1: a workspace directory is a supported
 * production mode). Under PHP-FPM every request would otherwise read and
 * decode every file of the workspace; instead the compiled, pre-indexed
 * snapshot is kept in APCu (else a private file under the temp directory)
 * and reused while the workspace is unchanged.
 *
 * "Unchanged" is keyed on what the workspace is, never on file mtimes (a
 * stat of every file per request, torn reads during a `git pull`, and
 * checkout mtimes do not follow commit order):
 *   - a git checkout (dataDir/.git): the commit HEAD points at, from two
 *     small reads (.git/HEAD and its ref, or packed-refs). Uncommitted edits
 *     to the files are NOT picked up until HEAD moves; deploys should check
 *     out a commit and swap the directory atomically (clone to a new
 *     directory, then switch a symlink);
 *   - no .git (an exported artifact): a content hash (xxh128) of every
 *     file the loader reads. That reads every file on every request, so
 *     it costs about as much as the read half of an uncached load (it
 *     still saves the decode and indexing): keep .git, or at least
 *     .git/HEAD and its ref, in the deployed workspace for the cheap key.
 * A clean compile is cached until the key changes. A compile that skipped
 * files with a WARN is cached for WARNED_RETRY seconds, then compiled
 * again: it may have raced a half-written checkout, but a permanently bad
 * file must not recompile and WARN on every request either. A compile
 * that throws (a torn directory with no loadable config) serves the last
 * good compiled snapshot of this workspace, with a WARN, when there is
 * one, and is likewise retried once per WARNED_RETRY, not per request.
 *
 * The CLI SAPIs (scripts, workers, the built-in server) load directly:
 * they build the client once per process or are development servers.
 *
 * @internal
 */
final class CompiledDatadir
{
    public const BYPASS_SAPIS = ['cli', 'phpdbg', 'embed', 'cli-server'];

    /** Seconds a compile that WARNed (or failed) is held before it is retried. */
    public const WARNED_RETRY = 60;

    private const KEY_FIELD = 'datadir-key';

    /** Set on a record compiled with skipped files: when it was compiled. */
    private const WARNED_AT_FIELD = 'datadir-warned-at';

    /** Set on the held good record after a failed compile: the key that failed, and when. */
    private const FAILED_KEY_FIELD = 'datadir-failed-key';
    private const FAILED_AT_FIELD = 'datadir-failed-at';

    private function __construct() {}

    /**
     * @param string|null $sapi PHP_SAPI by default
     */
    public static function load(string $dir, ?string $environment, LoggerInterface $logger, ?string $sapi = null, ?SnapshotStore $cache = null): ConfigEnvelope
    {
        $sapi ??= \PHP_SAPI;
        if ($cache === null && \in_array($sapi, self::BYPASS_SAPIS, true)) {
            return WorkspaceLoader::load($dir, $environment, $logger);
        }
        $key = self::key($dir);
        $cache ??= self::cacheStore($dir, $environment);
        if ($key === null || $cache === null) {
            return WorkspaceLoader::load($dir, $environment, $logger);
        }

        $now = microtime(true);
        $held = $cache->load();
        if ($held?->envelope !== null) {
            if (($held->etags[self::KEY_FIELD] ?? null) === $key && !self::retryDue($held, self::WARNED_AT_FIELD, $now)) {
                return $held->envelope;
            }
            if (($held->etags[self::FAILED_KEY_FIELD] ?? null) === $key && !self::retryDue($held, self::FAILED_AT_FIELD, $now)) {
                return $held->envelope; // this key failed to compile moments ago
            }
        }

        $counting = new CountingLogger($logger);
        try {
            $envelope = WorkspaceLoader::load($dir, $environment, $counting);
        } catch (\Throwable $e) {
            $heldEnvelope = $held?->envelope;
            if ($held !== null && $heldEnvelope !== null) {
                $logger->warning(\sprintf('[quonfig] could not compile the workspace %s (%s); serving the last good compiled snapshot of it', $dir, $e->getMessage()));
                $held->etags[self::FAILED_KEY_FIELD] = $key;
                $held->etags[self::FAILED_AT_FIELD] = (string) $now;
                try {
                    $cache->save($held);
                } catch (\Throwable) {
                    // Retried on the next request instead.
                }

                return $heldEnvelope;
            }

            throw $e;
        }
        $record = new StoreRecord();
        $record->envelope = $envelope;
        $record->etags = [self::KEY_FIELD => $key];
        if ($counting->warnings > 0) {
            $record->etags[self::WARNED_AT_FIELD] = (string) $now;
        }
        $record->fetchedAt = $now;
        try {
            $cache->save($record);
            if ($counting->warnings === 0 && str_starts_with($key, 'git:')) {
                // Once per compile (per HEAD, per host): says why a local
                // edit under php-fpm does not show up.
                $logger->info(\sprintf('[quonfig] compiled the workspace %s at commit %s and cached it until HEAD moves: uncommitted edits to its files are not read until then (the cache follows the commit, not the files)', $dir, substr($key, 4, 12)));
            }
        } catch (\Throwable $e) {
            $logger->debug('[quonfig] could not cache the compiled workspace: ' . $e->getMessage());
        }

        return $envelope;
    }

    /** Whether the time stamped in $field (absent: never) is WARNED_RETRY old. */
    private static function retryDue(StoreRecord $record, string $field, float $now): bool
    {
        $at = $record->etags[$field] ?? null;

        return $at !== null && $now - (float) $at >= self::WARNED_RETRY;
    }

    /**
     * What the workspace is: "git:<commit>" for a checkout, else
     * "xxh128:<hash>" of its files; null when neither can be read. Includes
     * the SDK version, so an upgrade never serves another version's
     * compiled form.
     */
    public static function key(string $dir): ?string
    {
        $dir = rtrim($dir, '/');
        $commit = self::gitHead($dir . '/.git');
        if ($commit !== null) {
            return 'git:' . $commit . ':' . Version::VERSION;
        }
        $ctx = hash_init('xxh128');
        $files = WorkspaceLoader::sourceFiles($dir);
        if ($files === []) {
            return null;
        }
        foreach ($files as $file) {
            $data = @file_get_contents($file);
            if ($data === false) {
                return null;
            }
            hash_update($ctx, substr($file, \strlen($dir)) . "\0" . \strlen($data) . "\0" . $data);
        }

        return 'xxh128:' . hash_final($ctx) . ':' . Version::VERSION;
    }

    /** The commit HEAD points at, or null when it cannot be read. */
    public static function gitHead(string $gitDir): ?string
    {
        if (is_file($gitDir)) {
            // A worktree or submodule: ".git" is "gitdir: <path>".
            $text = @file_get_contents($gitDir);
            if (!\is_string($text) || !str_starts_with($text, 'gitdir:')) {
                return null;
            }
            $path = trim(substr($text, 7));
            $gitDir = str_starts_with($path, '/') ? $path : \dirname($gitDir) . '/' . $path;
        }
        if (!is_dir($gitDir)) {
            return null;
        }
        $head = @file_get_contents($gitDir . '/HEAD');
        if (!\is_string($head)) {
            return null;
        }
        $head = trim($head);
        if (preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $head) === 1) {
            return $head; // detached
        }
        if (!str_starts_with($head, 'ref: ')) {
            return null;
        }
        $ref = trim(substr($head, 5));
        if (str_contains($ref, '..')) {
            return null;
        }
        // A linked worktree keeps its refs in the common directory.
        $common = @file_get_contents($gitDir . '/commondir');
        $dirs = [$gitDir];
        if (\is_string($common) && trim($common) !== '') {
            $c = trim($common);
            $dirs[] = str_starts_with($c, '/') ? $c : $gitDir . '/' . $c;
        }
        foreach ($dirs as $d) {
            $sha = @file_get_contents($d . '/' . $ref);
            if (\is_string($sha) && preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', trim($sha)) === 1) {
                return trim($sha);
            }
        }
        foreach ($dirs as $d) {
            $packed = @file($d . '/packed-refs', FILE_IGNORE_NEW_LINES);
            foreach (\is_array($packed) ? $packed : [] as $line) {
                if (str_ends_with($line, ' ' . $ref) && preg_match('/^([0-9a-f]{40}([0-9a-f]{24})?) /', $line, $m) === 1) {
                    return $m[1];
                }
            }
        }

        return null; // an unborn branch
    }

    /** APCu, else the private per-user temp-dir file, else null (no cache). */
    private static function cacheStore(string $dir, ?string $environment): ?SnapshotStore
    {
        $real = realpath($dir);
        $id = 'datadir-' . substr(hash('sha256', ($real !== false ? $real : $dir) . "\n" . ($environment ?? '')), 0, 16);
        if (ApcuStore::available()) {
            return new ApcuStore($id);
        }
        $file = Stores::tempFileStore(sys_get_temp_dir(), $id);

        return $file->probe() === null ? $file : null;
    }
}
