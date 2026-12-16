<?php

declare(strict_types=1);

namespace Quonfig;

use Psr\Log\NullLogger;
use Quonfig\Internal\Datadir\CompiledDatadir;
use Quonfig\Internal\Store\ApcuStore;
use Quonfig\Internal\Store\Stores;

/**
 * Diagnose this host's setup: the PHP extensions the SDK uses, the
 * snapshot store a client with these options would use, what it holds,
 * whether `quonfig refresh` keeps it fresh, and how telemetry is sent.
 * It never fetches config, writes a snapshot or prints the SDK key (it may
 * create the store directory, as a Client would).
 *
 * `vendor/bin/quonfig doctor` runs it from the command line. Under PHP-FPM
 * APCu is per-pool and not shared with the CLI, so to see what requests
 * see, call it from a page the pool serves (and protect that page):
 *
 *     header('Content-Type: text/plain');
 *     echo \Quonfig\Doctor::text(\Quonfig\Doctor::report(['sdkKey' => $key]));
 */
final class Doctor
{
    private function __construct() {}

    /**
     * @param array{sdkKey?: string, apiUrls?: list<string>, storePath?: string, dataDir?: string} $options the
     *                                                                                                    same as the Client's (sdkKey defaults to QUONFIG_BACKEND_SDK_KEY,
     *                                                                                                    dataDir to QUONFIG_DIR)
     *
     * @return array{ok: bool, checks: list<array{check: string, status: 'ok'|'info'|'warn'|'fail', detail: string}>}
     */
    public static function report(array $options = [], ?float $now = null): array
    {
        $now ??= microtime(true);
        $checks = [];
        $add = static function (string $check, string $status, string $detail) use (&$checks): void {
            /** @var 'ok'|'info'|'warn'|'fail' $status */
            $checks[] = ['check' => $check, 'status' => $status, 'detail' => $detail];
        };

        $add('php', 'ok', \sprintf('PHP %s, SAPI %s, SDK %s', \PHP_VERSION, \PHP_SAPI, Version::VERSION));
        $add('ext-curl', \extension_loaded('curl') ? 'ok' : 'fail', \extension_loaded('curl') ? 'loaded' : 'missing: the SDK cannot fetch config or send telemetry');
        $add('ext-json', \extension_loaded('json') ? 'ok' : 'fail', \extension_loaded('json') ? 'loaded' : 'missing');
        $apcu = ApcuStore::available();
        if ($apcu) {
            $add('ext-apcu', 'ok', 'enabled: the snapshot, refresh lock and telemetry window are shared by this SAPI\'s processes');
        } else {
            $add('ext-apcu', 'warn', \extension_loaded('apcu')
                ? 'loaded but disabled in this SAPI (apc.enabled, or apc.enable_cli on the CLI)'
                : 'missing: the snapshot is kept in files, and under PHP-FPM telemetry is off');
        }
        $secrets = \extension_loaded('sodium') && \extension_loaded('openssl');
        $add('ext-sodium/openssl', $secrets ? 'ok' : 'info', $secrets ? 'loaded' : 'missing: configs holding encrypted secrets cannot be read');

        $dataDir = $options['dataDir'] ?? '';
        if ($dataDir === '') {
            $env = getenv('QUONFIG_DIR');
            $dataDir = \is_string($env) ? $env : '';
        }
        if ($dataDir !== '') {
            $key = CompiledDatadir::key($dataDir);
            $add('datadir', $key === null ? 'warn' : 'info', match (true) {
                $key === null => $dataDir . ': no workspace files found',
                str_starts_with($key, 'git:') => \sprintf('%s: under PHP-FPM the compiled workspace is cached per commit (%s); uncommitted edits to its files are not read until HEAD moves', $dataDir, substr($key, 4, 12)),
                default => \sprintf('%s: no .git, so the compiled workspace is cached per content hash; edits are read on the next request', $dataDir),
            });
        }

        $sdkKey = $options['sdkKey'] ?? '';
        if ($sdkKey === '') {
            $env = getenv('QUONFIG_BACKEND_SDK_KEY');
            $sdkKey = \is_string($env) ? $env : '';
        }
        if ($sdkKey === '') {
            $add('sdk-key', 'fail', 'not set: pass sdkKey or set QUONFIG_BACKEND_SDK_KEY');

            return self::finish($checks);
        }
        $add('sdk-key', 'ok', 'set (' . \strlen($sdkKey) . ' characters)');

        $apiUrls = $options['apiUrls'] ?? self::defaultApiUrls();
        $storePath = $options['storePath'] ?? null;
        $store = Stores::select($storePath, Stores::id($sdkKey, $apiUrls), new NullLogger());
        $cli = \in_array(\PHP_SAPI, ['cli', 'phpdbg'], true);
        $add('store', $cli && $storePath === null ? 'warn' : 'ok', $store->describe() . ($cli && $storePath === null
            ? '. This is the CLI\'s own store; PHP-FPM requests use another (APCu is per process tree). Pass --store-path to check a shared file store, or run Doctor from a page the pool serves'
            : ''));

        $record = $store->load();
        if ($record?->envelope === null) {
            $add('snapshot', 'warn', 'none yet: the next request fetches config before it can answer (a cold start)');
        } else {
            $age = $now - ($record->fetchedAt ?? $now);
            $add('snapshot', 'ok', \sprintf('generation %d from %s, fetched %s ago, %d configs', $record->generation, $record->resolvedFrom !== '' ? $record->resolvedFrom : 'unknown', self::ago($age), \count($record->envelope->configs)));
        }
        $failure = $record?->failure;
        if ($failure !== null) {
            $add('refresh', $failure->authFailed ? 'fail' : 'warn', \sprintf('failing for %s (attempt %d): %s', self::ago($now - $failure->lastFailureAt), $failure->attempt, $failure->message));
        } elseif ($record?->lastSuccessfulRefresh !== null) {
            $add('refresh', 'ok', 'last succeeded ' . self::ago($now - $record->lastSuccessfulRefresh) . ' ago');
        }

        $hb = $record?->refresherHeartbeatAt;
        $interval = $record?->refresherInterval;
        if ($hb === null || $interval === null) {
            $add('refresher', 'info', 'not in use: requests refresh the snapshot after their response when it is older than snapshotTtl');
        } elseif ($now - $hb < 3 * $interval) {
            $add('refresher', 'ok', \sprintf('`quonfig refresh` ran %s ago (every %s): requests never fetch', self::ago($now - $hb), self::ago($interval)));
        } else {
            $add('refresher', 'warn', \sprintf('`quonfig refresh` last ran %s ago (every %s): stopped? Requests are refreshing on their own', self::ago($now - $hb), self::ago($interval)));
        }

        if (\in_array(\PHP_SAPI, ['cli', 'phpdbg', 'embed'], true)) {
            $add('telemetry', 'ok', 'this SAPI sends from the process every 60s and at exit');
        } else {
            $finish = \function_exists('fastcgi_finish_request');
            $add('telemetry', $apcu && $finish ? 'ok' : 'warn', match (true) {
                !$finish => 'off: this SAPI cannot end the response early (no fastcgi_finish_request()), so sending would delay requests',
                !$apcu => 'off: needs APCu under this SAPI',
                default => 'requests merge into a shared APCu window after their response; it is sent once a minute',
            });
        }

        return self::finish($checks);
    }

    /**
     * The report as aligned text, one check per line.
     *
     * @param array{ok: bool, checks: list<array{check: string, status: string, detail: string}>} $report
     */
    public static function text(array $report): string
    {
        $width = max(0, ...array_map(static fn(array $c): int => \strlen($c['check']), $report['checks']));
        $out = '';
        foreach ($report['checks'] as $c) {
            $out .= \sprintf("  %-4s  %-{$width}s  %s\n", $c['status'], $c['check'], $c['detail']);
        }

        return $out . ($report['ok'] ? "\nok\n" : "\nproblems found (see fail above)\n");
    }

    /** @return list<string> */
    public static function defaultApiUrls(): array
    {
        $domain = getenv('QUONFIG_DOMAIN');
        $domain = \is_string($domain) && $domain !== '' ? $domain : 'quonfig.com';

        return ["https://primary.{$domain}", "https://secondary.{$domain}"];
    }

    /**
     * @param list<array{check: string, status: 'ok'|'info'|'warn'|'fail', detail: string}> $checks
     *
     * @return array{ok: bool, checks: list<array{check: string, status: 'ok'|'info'|'warn'|'fail', detail: string}>}
     */
    private static function finish(array $checks): array
    {
        $ok = true;
        foreach ($checks as $c) {
            $ok = $ok && $c['status'] !== 'fail';
        }

        return ['ok' => $ok, 'checks' => $checks];
    }

    private static function ago(float $seconds): string
    {
        $s = (int) round(max(0.0, $seconds));

        return match (true) {
            $s < 120 => "{$s}s",
            $s < 7200 => intdiv($s, 60) . 'm',
            default => intdiv($s, 3600) . 'h',
        };
    }
}
