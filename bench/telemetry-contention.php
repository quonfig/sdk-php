<?php

declare(strict_types=1);

// Request-shutdown contention of the APCu telemetry window (plan D10, T2;
// section 8 "the P7 contention bench"). Forks N workers that share one APCu
// segment, as the workers of one PHP-FPM master do. Each simulated request
// records a few evaluations and a context into its own window, then does
// what request shutdown does (ApcuTelemetry::close()): append its window to
// the shared ring, then compact and send when due. The send interval is
// shortened to 1s so compaction and sending run throughout; the poster
// counts what arrives.
//
// On FPM all of that runs in the SDK's post-response phase
// (Internal\AfterResponse), after fastcgi_finish_request(): the user waits
// for none of it, and the request path only records into process memory.
// So the append is worker time after the response, not user latency.
//
// Gate: every evaluation recorded arrives (at most 0.1% missing), and the
// append's p50 <= 1ms. The median is what catches a return to
// lock-serialized merging: one shared window under a global lock measured
// p50 58ms here, while the lock-free ring measures 0.01-0.04ms. Exits 1
// when the gate is missed, 0 otherwise. Without APCu or pcntl it skips
// with exit 0, unless REQUIRE_BENCH=1 (CI sets it), when a skip is exit 1:
// a gate that silently measured nothing must not pass.
//
// The p95 and p99 are printed, not gated. The bench runs 200 processes on
// a 4-CPU runner, so a process descheduled while it holds APCu's
// cache-wide lock stalls the others for a scheduler slice: the same code
// measured an append p99 of 4ms and of 260ms in back-to-back CI runs, and
// 2-73ms in five local runs at 2 CPUs. A p99 gate there measures runner
// load, not the design. On FPM the append runs after the response, so
// that tail is worker time, never user latency.
//
// The append is printed beside a control: a window of the same shape
// serialized and read back in process memory, with no APCu, whose p99
// stays under 0.2ms.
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
use Quonfig\Internal\Telemetry\Window;

$workers = (int) ($argv[1] ?? 200);
$requests = (int) ($argv[2] ?? 50);
const EVALS_PER_REQUEST = 5;

if (!ApcuStore::available() || !\function_exists('pcntl_fork')) {
    $required = getenv('REQUIRE_BENCH') === '1';
    fwrite(STDERR, 'telemetry-contention: needs APCu (apc.enable_cli=1) and pcntl; ' . ($required ? "REQUIRE_BENCH=1, so this is a failure\n" : "skipped\n"));
    exit($required ? 1 : 0);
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
        usleep(mt_rand(0, 15000)); // workers do not all start at once
        $append = [];
        $control = [];
        $after = [];
        for ($r = 0; $r < $requests; ++$r) {
            $t = $telemetry();
            for ($e = 0; $e < EVALS_PER_REQUEST; ++$e) {
                $config = $configs[mt_rand(0, \count($configs) - 1)];
                $t->recordEvaluation($config, new EvalMatch(Value::of(ValueType::Bool, (bool) mt_rand(0, 1)), mt_rand(0, 2)), null);
            }
            $t->recordContext(ContextSet::from(['user' => ['key' => 'u' . mt_rand(0, 5000), 'plan' => 'pro'], 'device' => ['mobile' => true]]));
            $mirror = new Window(); // the same shape of window, kept local
            for ($e = 0; $e < EVALS_PER_REQUEST; ++$e) {
                $mirror->recordEvaluation('id-' . $e, 'flag.' . $e, 'feature_flag', 0, 0, ['bool' => true], 'true', 2, 0);
            }
            $mirror->recordExample(['user' => ['key' => 'u' . $r, 'plan' => 'pro']], 0.0);
            $tc = hrtime(true);
            unserialize(serialize([$r, $mirror]), ['allowed_classes' => [Window::class]]);
            $control[] = (hrtime(true) - $tc) / 1e6;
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
        file_put_contents("{$out}/" . getmypid() . '.json', json_encode(['append' => $append, 'after' => $after, 'control' => $control]));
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
$control = [];
foreach (glob("{$out}/*.json") ?: [] as $f) {
    $r = json_decode((string) file_get_contents($f), true);
    array_push($append, ...$r['append']);
    array_push($after, ...$r['after']);
    array_push($control, ...$r['control']);
    unlink($f);
}
rmdir($out);
sort($append);
sort($after);
sort($control);
$pct = static fn(array $xs, float $p): float => $xs === [] ? 0.0 : $xs[min(\count($xs) - 1, (int) floor($p * \count($xs)))];
$n = \count($append);
$expected = $workers * $requests * EVALS_PER_REQUEST;
$delivered = (int) apcu_fetch('bench:delivered');
$missing = $expected === 0 ? 1.0 : ($expected - $delivered) / $expected;

printf("telemetry request shutdown, %d workers x %d requests (%d samples, %.1fs, %d CPUs)\n", $workers, $requests, $n, $elapsed, (int) (shell_exec('getconf _NPROCESSORS_ONLN') ?: 0));
printf("  append (after the response):   p50 %.3fms  p95 %.3fms  p99 %.3fms  max %.3fms\n", $pct($append, 0.50), $pct($append, 0.95), $pct($append, 0.99), $pct($append, 1.0));
printf("  control (no APCu):              p50 %.3fms  p95 %.3fms  p99 %.3fms  max %.3fms\n", $pct($control, 0.50), $pct($control, 0.95), $pct($control, 0.99), $pct($control, 1.0));
printf("  compact/send (after response): p50 %.3fms  p99 %.3fms  max %.3fms\n", $pct($after, 0.50), $pct($after, 0.99), $pct($after, 1.0));
$apcu = apcu_cache_info(true);
$sma = apcu_sma_info(true);
printf("  evaluations recorded %d, delivered %d (%.3f%% missing); windows lost %d\n", $expected, $delivered, 100 * $missing, $lost);
printf("  APCu: %d expunges, %.1f of %.1f MiB free\n", $apcu['expunges'] ?? -1, ($sma['avail_mem'] ?? 0) / 1048576, (($sma['num_seg'] ?? 0) * ($sma['seg_size'] ?? 0)) / 1048576);

$ok = $n === $workers * $requests && $pct($append, 0.50) <= 1.0 && $missing <= 0.001;
echo $ok ? "  PASS (<= 0.1% missing, append p50 <= 1ms)\n" : "  FAIL: the budget is <= 0.1% of evaluations missing and append p50 <= 1ms\n";
exit($ok ? 0 : 1);
