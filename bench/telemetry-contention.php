<?php

declare(strict_types=1);

// Request-shutdown contention of the APCu telemetry window (plan D10, T2;
// section 8 "the P7 contention bench"). Forks N workers that share one APCu
// segment, as the workers of one PHP-FPM master do. Each simulated request
// records a few evaluations and a context into its own window, then does
// what request shutdown does: append its window to the shared ring (what
// the user waits for), then compact and send when due (after the response
// under FPM). The send interval is shortened to 1s so compaction and
// sending run throughout; the poster counts what arrives.
//
// Gate: p99 of the user-facing append <= 10ms, and every evaluation
// recorded arrives (at most 0.1% missing). Exits 1 when the gate is
// missed, 0 otherwise (and when APCu or pcntl is unavailable).
//
//   php -d apc.enable_cli=1 bench/telemetry-contention.php [workers=200] [requests=50]

require __DIR__ . '/../vendor/autoload.php';

use Psr\Log\NullLogger;
use Quonfig\Internal\Envelope\Config;
use Quonfig\Internal\Envelope\ConfigType;
use Quonfig\Internal\Envelope\Value;
use Quonfig\Internal\Envelope\ValueType;
use Quonfig\Internal\Evaluator\ContextSet;
use Quonfig\Internal\Evaluator\EvalMatch;
use Quonfig\Internal\Store\ApcuStore;
use Quonfig\Internal\SystemClock;
use Quonfig\Internal\Telemetry\ApcuTelemetry;
use Quonfig\Internal\Telemetry\Poster;
use Quonfig\Internal\Telemetry\Telemetry;

$workers = (int) ($argv[1] ?? 200);
$requests = (int) ($argv[2] ?? 50);
const EVALS_PER_REQUEST = 5;

if (!ApcuStore::available() || !\function_exists('pcntl_fork')) {
    fwrite(STDERR, "telemetry-contention: needs APCu (apc.enable_cli=1) and pcntl; skipped\n");
    exit(0);
}

// Counts the evaluations that arrive, across every forked sender.
$poster = new class implements Poster {
    public function post(string $url, string $body, float $timeout): array
    {
        $delivered = 0;
        foreach (json_decode($body, true)['events'] ?? [] as $event) {
            foreach ($event['summaries']['summaries'] ?? [] as $summary) {
                foreach ($summary['counters'] as $counter) {
                    $delivered += $counter['count'];
                }
            }
        }
        apcu_inc('bench:delivered', $delivered);

        return [202, '', ''];
    }
};
apcu_store('bench:delivered', 0);

$store = 'bench-' . bin2hex(random_bytes(4));
$url = 'http://127.0.0.1/api/v1/telemetry/';
$telemetry = static fn(): ApcuTelemetry => new ApcuTelemetry($store, $poster, $url, new NullLogger(), new SystemClock(), true, Telemetry::MODE_EXAMPLES, 1.0);
$out = sys_get_temp_dir() . '/quonfig-contention-' . bin2hex(random_bytes(4));
mkdir($out, 0o700);

$configs = [];
for ($i = 0; $i < 20; ++$i) {
    $configs[] = new Config("id-{$i}", "flag.{$i}", ConfigType::FeatureFlag, ValueType::Bool, true, [], null);
}

$start = microtime(true);
$pids = [];
for ($w = 0; $w < $workers; ++$w) {
    $pid = pcntl_fork();
    if ($pid === -1) {
        fwrite(STDERR, "fork failed\n");
        exit(1);
    }
    if ($pid === 0) {
        mt_srand(getmypid());
        $append = [];
        $after = [];
        for ($r = 0; $r < $requests; ++$r) {
            $t = $telemetry();
            for ($e = 0; $e < EVALS_PER_REQUEST; ++$e) {
                $config = $configs[mt_rand(0, \count($configs) - 1)];
                $t->recordEvaluation($config, new EvalMatch(Value::of(ValueType::Bool, (bool) mt_rand(0, 1)), mt_rand(0, 2)), null);
            }
            $t->recordContext(ContextSet::from(['user' => ['key' => 'u' . mt_rand(0, 5000), 'plan' => 'pro'], 'device' => ['mobile' => true]]));
            $t0 = hrtime(true);
            $t->append();
            $append[] = (hrtime(true) - $t0) / 1e6;
            $t1 = hrtime(true);
            $t->afterResponse(false);
            $after[] = (hrtime(true) - $t1) / 1e6;
            // The rest of the request (5-15ms, the scale of a real one). Far
            // shorter keeps 200 workers runnable on a 4-CPU runner, and the
            // latencies measure the run queue, not the shared window.
            usleep(mt_rand(5000, 15000));
        }
        file_put_contents("{$out}/" . getmypid() . '.json', json_encode(['append' => $append, 'after' => $after]));
        exit(0);
    }
    $pids[] = $pid;
}
foreach ($pids as $pid) {
    pcntl_waitpid($pid, $status);
}
$elapsed = microtime(true) - $start;

// The last windows: what a later request would compact and send.
$final = $telemetry();
$final->flush();
$lost = $final->lostWindows();

$append = [];
$after = [];
foreach (glob("{$out}/*.json") ?: [] as $f) {
    $r = json_decode((string) file_get_contents($f), true);
    array_push($append, ...$r['append']);
    array_push($after, ...$r['after']);
    unlink($f);
}
rmdir($out);
sort($append);
sort($after);
$pct = static fn(array $xs, float $p): float => $xs === [] ? 0.0 : $xs[min(\count($xs) - 1, (int) floor($p * \count($xs)))];
$n = \count($append);
$expected = $workers * $requests * EVALS_PER_REQUEST;
$delivered = (int) apcu_fetch('bench:delivered');
$missing = $expected === 0 ? 1.0 : ($expected - $delivered) / $expected;

printf("telemetry request shutdown, %d workers x %d requests (%d samples, %.1fs, %d CPUs)\n", $workers, $requests, $n, $elapsed, (int) (shell_exec('getconf _NPROCESSORS_ONLN') ?: 0));
printf("  append (the user waits):       p50 %.3fms  p95 %.3fms  p99 %.3fms  max %.3fms\n", $pct($append, 0.50), $pct($append, 0.95), $pct($append, 0.99), $pct($append, 1.0));
printf("  compact/send (after response): p50 %.3fms  p99 %.3fms  max %.3fms\n", $pct($after, 0.50), $pct($after, 0.99), $pct($after, 1.0));
$apcu = apcu_cache_info(true);
$sma = apcu_sma_info(true);
printf("  evaluations recorded %d, delivered %d (%.3f%% missing); windows lost %d\n", $expected, $delivered, 100 * $missing, $lost);
printf("  APCu: %d expunges, %.1f of %.1f MiB free\n", $apcu['expunges'] ?? -1, ($sma['avail_mem'] ?? 0) / 1048576, (($sma['num_seg'] ?? 0) * ($sma['seg_size'] ?? 0)) / 1048576);

$ok = $n === $workers * $requests && $pct($append, 0.99) <= 10.0 && $missing <= 0.001;
echo $ok ? "  PASS (append p99 <= 10ms, <= 0.1% missing)\n" : "  FAIL: the budget is append p99 <= 10ms and <= 0.1% of evaluations missing\n";
exit($ok ? 0 : 1);
