<?php

declare(strict_types=1);

/*
 * Failover + canonical-ordering chaos runner for sdk-php (qfg-mbxe1.4,
 * plan D12). A port of sdk-ruby chaos/failover_chaos.rb, which mirrors
 * sdk-go failover_chaos_test.go. Consumes the shared corpus rigs in
 * ../integration-test-data/chaos/:
 *
 *   scenarios-failover/ (f01-f04): ONE fixture upstream behind TWO proxies
 *     (primary 'http' leg :18551, 'secondary' leg :18552). Faults hit the
 *     primary leg only; the SDK must resolve off the secondary, fast.
 *   scenarios-ordering/ (o01-o05): TWO fixture upstreams pinned to divergent
 *     Meta.generations (FIXTURE_GENERATION). The SDK must end up holding the
 *     higher generation and never regress.
 *
 * f05 (SSE never fails over) does not apply: sdk-php v1 has no SSE. The
 * workflow skips it with CHAOS_SKIP: "f05" and the summary prints why.
 *
 * How PHP differs from the threaded runners. PHP has no threads, so the SDK
 * runs in its own process, chaos/app.php: one long-running CLI worker with
 * the shipped defaults. This runner is single-threaded: it applies the
 * timed toxiproxy steps and evaluates the expectations against the host's
 * shared snapshot store (the record every process on a host serves from;
 * plan section 9) and the app's PSR-3 log. t=0 is taken before the app
 * process starts, so the initial fetch counts against within_ms (README
 * Timeline rule 2). Restores that have not fired when a scenario ends are
 * dropped; the next scenario starts from clean proxies.
 *
 * Run it through scripts/run-failover-chaos.sh, which builds api-delivery
 * and boots toxiproxy.
 *
 * Env knobs:
 *   TOXIPROXY_URL           admin API base (default http://127.0.0.1:8474)
 *   CHAOS_API_DELIVERY_BIN  built api-delivery binary (required)
 *   CHAOS_FIXTURE_DIR       FIXTURE_DIR for the upstreams (required)
 *   CHAOS_SDK_KEYS_FILE     SDK_KEYS_FILE for the upstreams (required)
 *   CHAOS_UPSTREAM_HOST     host toxiproxy forwards to (default host.docker.internal)
 *   CHAOS_ITD_DIR           integration-test-data checkout (default ../integration-test-data)
 *   CHAOS_LOG_DIR           per-scenario logs and stores (default .chaos-logs)
 *   CHAOS_RUN               only run scenario files whose basename matches this regex
 *   CHAOS_SKIP              skip scenario files whose basename matches this regex
 *   CHAOS_POLL_MS           expectation poll interval (default 200)
 */

use Quonfig\Chaos\AppEnv;
use Quonfig\Chaos\Expectations;
use Quonfig\Chaos\ExpectationState;
use Quonfig\Chaos\Expressions;
use Quonfig\Chaos\Injections;
use Quonfig\Chaos\InjectStep;
use Quonfig\Chaos\StoreProbe;
use Quonfig\Chaos\Toxiproxy;
use Quonfig\Chaos\Yaml;
use Quonfig\Internal\Store\Stores;

require \dirname(__DIR__) . '/vendor/autoload.php';

const RIG_SSE_PORT = 18550;
const RIG_PRIMARY_PORT = 18551;
const RIG_SECONDARY_PORT = 18552;
const SDK_KEY = 'test-backend-key';
const API_URLS = ['http://127.0.0.1:18551', 'http://127.0.0.1:18552'];

/** Why a scenario that CHAOS_SKIP matched does not apply to sdk-php. */
const SKIP_REASONS = [
    'f05-sse-no-failover' => 'sdk-php v1 has no SSE stream; f05 asserts the stream never fails over to the secondary (plan D12)',
];

function env(string $key, string $default = ''): string
{
    $v = getenv($key);

    return is_string($v) && $v !== '' ? $v : $default;
}

function nowMs(): int
{
    return intdiv(hrtime(true), 1_000_000);
}

function say(string $line): void
{
    fwrite(STDOUT, $line . "\n");
}

/** @return array<mixed> */
function arr(mixed $v): array
{
    return is_array($v) ? $v : [];
}

// ----- fixture upstreams -----

final class Upstreams
{
    /** @var array<int, resource> */
    private static array $procs = [];

    public static function spawn(int $generation, string $logDir): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        if ($sock === false) {
            throw new RuntimeException('cannot pick a free port');
        }
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $env = getenv();
        $env['PORT'] = (string) $port;
        $env['FIXTURE_DIR'] = env('CHAOS_FIXTURE_DIR');
        $env['SDK_KEYS_FILE'] = env('CHAOS_SDK_KEYS_FILE');
        $env['QUONFIG_ENVIRONMENT'] = 'development';
        $env['SSE_HEARTBEAT_INTERVAL'] = '1s';
        $env['FIXTURE_GENERATION'] = (string) $generation;
        $log = "{$logDir}/upstream-{$port}-gen{$generation}.log";
        $proc = proc_open([env('CHAOS_API_DELIVERY_BIN')], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('cannot start api-delivery');
        }
        self::$procs[$port] = $proc;
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($c !== false) {
                fclose($c);

                return $port;
            }
            if (!proc_get_status($proc)['running']) {
                throw new RuntimeException("api-delivery exited before listening on :{$port}; see {$log}");
            }
            usleep(50_000);
        }

        throw new RuntimeException("api-delivery did not start on :{$port} within 15s; see {$log}");
    }

    public static function kill(int $port): void
    {
        $proc = self::$procs[$port] ?? null;
        if ($proc !== null) {
            proc_terminate($proc, 9);
            proc_close($proc);
            unset(self::$procs[$port]);
        }
    }

    public static function killAll(): void
    {
        foreach (array_keys(self::$procs) as $port) {
            self::kill($port);
        }
    }
}

register_shutdown_function([Upstreams::class, 'killAll']);

function reconfigureProxies(Toxiproxy $tp, int $primaryPort, int $secondaryPort): void
{
    $host = env('CHAOS_UPSTREAM_HOST', 'host.docker.internal');
    // SSE tracks the primary upstream (failover is HTTP-only).
    $tp->upsertProxy('http', '0.0.0.0:' . RIG_PRIMARY_PORT, "{$host}:{$primaryPort}");
    $tp->upsertProxy('secondary', '0.0.0.0:' . RIG_SECONDARY_PORT, "{$host}:{$secondaryPort}");
    $tp->upsertProxy('sse', '0.0.0.0:' . RIG_SSE_PORT, "{$host}:{$primaryPort}");
}

// ----- one scenario run -----

/**
 * @param array<mixed> $run
 *
 * @return array{int, int, list<string>} [passed, failed, detail lines]
 */
function runScenario(Toxiproxy $tp, array $run, string $dir): array
{
    foreach (['http', 'secondary', 'sse'] as $p) {
        $tp->clearToxics($p);
        $tp->setEnabled($p, true);
    }
    $setup = arr($run['setup'] ?? null);
    $wallMs = (int) round((is_numeric($setup['wall_clock_seconds'] ?? null) ? (float) $setup['wall_clock_seconds'] : 30.0) * 1000);
    $pollMs = max(10, (int) env('CHAOS_POLL_MS', '200'));
    $steps = Injections::plan(arr($run['chaos'] ?? null));

    @mkdir($dir, 0o700, true);
    $log = "{$dir}/app-log.jsonl";
    $out = "{$dir}/app-output.log";
    $probe = new StoreProbe(Stores::tempFileStore($dir, Stores::id(SDK_KEY, API_URLS)), $log);
    $states = [];
    foreach (array_values(arr($run['expectations'] ?? null)) as $i => $exp) {
        $states[] = new ExpectationState($i, arr($exp));
    }
    $eventErrors = [];
    $apply = static function (InjectStep $s, int $elapsed) use ($tp, &$eventErrors): void {
        try {
            $tp->apply($s);
            say(sprintf('[%dms] %s %s %s', $elapsed, $s->action, $s->proxy, $s->label));
        } catch (Throwable $e) {
            $msg = sprintf('[%dms] chaos step %s %s failed: %s', $elapsed, $s->action, $s->proxy, $e->getMessage());
            say($msg);
            $eventErrors[] = $msg;
        }
    };

    $baseline = nowMs();
    // Pre-init injects (at_ms <= 0) are in place before the first fetch.
    while ($steps !== [] && $steps[0]->preInit) {
        $apply(array_shift($steps), nowMs() - $baseline);
    }

    $app = proc_open(
        [PHP_BINARY, '-d', 'apc.enable_cli=0', '-d', "sys_temp_dir={$dir}", __DIR__ . '/app.php', $log, ...API_URLS],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'a'], 2 => ['file', $out, 'a']],
        $pipes,
        null,
        // No inherited QUONFIG_* vars: local and CI runs build the same client.
        AppEnv::forApp(getenv()),
    );
    if (!is_resource($app)) {
        throw new RuntimeException('cannot start chaos/app.php');
    }
    say(sprintf('app process started at %dms after t=0', nowMs() - $baseline));
    $appExit = null;

    try {
        $nextPoll = 0;
        while (true) {
            $elapsed = nowMs() - $baseline;
            if ($elapsed >= $wallMs) {
                break;
            }
            while ($steps !== [] && $steps[0]->atMs <= $elapsed) {
                $apply(array_shift($steps), $elapsed);
            }
            if ($appExit === null) {
                $st = proc_get_status($app);
                if (!$st['running']) {
                    $appExit = $st['exitcode'];
                    say(sprintf('[%dms] app process exited with code %d', $elapsed, $appExit));
                }
            }
            if ($elapsed >= $nextPoll) {
                $nextPoll = $elapsed + $pollMs;
                foreach ($states as $s) {
                    Expectations::step($s, $elapsed, nowMs(), static fn(): array => Expressions::evaluate($s->assert(), $probe));
                }
                if (array_filter($states, static fn(ExpectationState $s): bool => !$s->terminal()) === []) {
                    break;
                }
            }
            $wake = min($nextPoll, $steps === [] ? PHP_INT_MAX : $steps[0]->atMs, $wallMs);
            usleep(max(1, min(50, $wake - (nowMs() - $baseline))) * 1000);
        }
    } finally {
        proc_terminate($app, 9);
        proc_close($app);
    }

    $passed = 0;
    $failed = 0;
    $details = [];
    foreach ($states as $s) {
        Expectations::finalize($s);
        $s->passed ? ++$passed : ++$failed;
        $details[] = Expectations::describe($s);
    }
    foreach ($eventErrors as $msg) {
        ++$failed;
        $details[] = "FAIL  chaos step not applied, scenario is not evidence: {$msg}";
    }
    $warnErr = array_filter($probe->logLines(), static fn(array $l): bool => in_array($l[0], ['warn', 'error', 'critical', 'alert', 'emergency'], true));
    foreach ($warnErr as [$lvl, $msg]) {
        $details[] = "  app log {$lvl}: {$msg}";
    }
    $output = trim((string) @file_get_contents($out));
    if ($output !== '') {
        foreach (explode("\n", $output) as $line) {
            $details[] = "  app output: {$line}";
        }
    }
    $details[] = sprintf(
        'summary: %d passed, %d failed (ready=%s, resolvedFrom=%s, heldGeneration=%d, installCount=%d)',
        $passed,
        $failed,
        var_export($probe->ready(), true),
        var_export($probe->resolvedFrom(), true),
        $probe->heldGeneration(),
        $probe->configInstallCount(),
    );

    return [$passed, $failed, $details];
}

// ----- main -----

$sdkRoot = dirname(__DIR__);
$itd = env('CHAOS_ITD_DIR', dirname($sdkRoot) . '/integration-test-data');
$logRoot = env('CHAOS_LOG_DIR', $sdkRoot . '/.chaos-logs');
@mkdir($logRoot, 0o700, true);
$runRe = env('CHAOS_RUN');
$skipRe = env('CHAOS_SKIP');

foreach (['CHAOS_API_DELIVERY_BIN', 'CHAOS_FIXTURE_DIR', 'CHAOS_SDK_KEYS_FILE'] as $k) {
    if (env($k) === '') {
        fwrite(STDERR, "{$k} not set: run scripts/run-failover-chaos.sh to boot the rig\n");
        exit(1);
    }
}
$tpUrl = env('TOXIPROXY_URL', 'http://127.0.0.1:8474');
$tp = new Toxiproxy($tpUrl);
if (!$tp->ping()) {
    fwrite(STDERR, "toxiproxy not reachable at {$tpUrl}: run scripts/run-failover-chaos.sh first\n");
    exit(1);
}

$results = []; // [label, status, detail]
$failoverPort = null;
$ran = 0;
foreach (['failover' => "{$itd}/chaos/scenarios-failover", 'ordering' => "{$itd}/chaos/scenarios-ordering"] as $suite => $scenDir) {
    $files = glob("{$scenDir}/*.yaml") ?: [];
    if ($files === []) {
        fwrite(STDERR, "no scenarios under {$scenDir}: is integration-test-data checked out?\n");
        exit(1);
    }
    sort($files);
    foreach ($files as $path) {
        $file = basename($path);
        $base = basename($path, '.yaml');
        $match = static fn(string $re): bool => preg_match('~' . str_replace('~', '\~', $re) . '~', $file) === 1;
        if ($runRe !== '' && !$match($runRe)) {
            continue;
        }
        if ($skipRe !== '' && $match($skipRe)) {
            $results[] = [$base, 'SKIPPED', 'CHAOS_SKIP: ' . (SKIP_REASONS[$base] ?? "matched CHAOS_SKIP '{$skipRe}'")];

            continue;
        }
        try {
            $doc = Yaml::parseFile($path);
            Expectations::validate($doc, $path);
        } catch (Throwable $e) {
            // An unreadable scenario or unknown key fails the run (README rule 4).
            $results[] = [$base, 'FAIL', $e->getMessage()];

            continue;
        }
        foreach (arr($doc['tests'] ?? null) as $n => $runDoc) {
            $runDoc = arr($runDoc);
            $name = is_string($runDoc['name'] ?? null) ? $runDoc['name'] : "{$base}#{$n}";
            say('');
            say("=== {$name}");
            ++$ran;
            $ports = [];
            try {
                $dir = sprintf('%s/%s-%d-%s', $logRoot, $base, $n, bin2hex(random_bytes(3)));
                @mkdir($dir, 0o700, true);
                if ($suite === 'failover') {
                    // One upstream (generation 0) behind both legs for the
                    // whole failover suite: identical content proves routing.
                    $failoverPort ??= Upstreams::spawn(0, $logRoot);
                    reconfigureProxies($tp, $failoverPort, $failoverPort);
                } else {
                    $gens = ['primary' => 0, 'secondary' => 0];
                    foreach (arr(arr($runDoc['setup'] ?? null)['upstreams'] ?? null) as $u) {
                        $u = arr($u);
                        if (is_string($u['role'] ?? null) && isset($gens[$u['role']])) {
                            $gens[$u['role']] = is_int($u['generation'] ?? null) ? $u['generation'] : 0;
                        }
                    }
                    $ports[] = $p = Upstreams::spawn($gens['primary'], $dir);
                    $ports[] = $s = Upstreams::spawn($gens['secondary'], $dir);
                    reconfigureProxies($tp, $p, $s);
                }
                [$passed, $failed, $details] = runScenario($tp, $runDoc, $dir);
                foreach ($details as $line) {
                    say($line);
                }
                $results[] = [$name, $failed === 0 ? 'PASS' : 'FAIL', "{$passed} passed, {$failed} failed; logs in {$dir}"];
            } catch (Throwable $e) {
                say('ERROR ' . $e::class . ': ' . $e->getMessage());
                $results[] = [$name, 'FAIL', $e->getMessage()];
            } finally {
                foreach ($ports as $port) {
                    Upstreams::kill($port);
                }
            }
        }
    }
}
Upstreams::killAll();

say('');
say('==== failover-chaos summary (sdk-php)');
$failures = 0;
foreach ($results as [$label, $status, $detail]) {
    say(sprintf('%-8s %s -- %s', $status, $label, $detail));
    if ($status === 'FAIL') {
        ++$failures;
    }
}
$skipped = count(array_filter($results, static fn(array $r): bool => $r[1] === 'SKIPPED'));
say(sprintf('ran %d, failed %d, skipped %d', $ran, $failures, $skipped));
if ($ran === 0) {
    say('FAIL: no scenario ran; a run that tests nothing is not a pass');
    exit(1);
}
exit($failures === 0 ? 0 : 1);
