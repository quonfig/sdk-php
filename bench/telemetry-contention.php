<?php

declare(strict_types=1);

// Shutdown-merge lock contention of the APCu telemetry window (plan D10,
// T2; section 8 "the P7 contention bench"). Forks N workers that share one
// APCu segment, as the workers of one PHP-FPM master do. Each simulated
// request records a few evaluations and contexts into its own window and
// then does what request shutdown does: merge into the shared window under
// the lock, and send when the window is due (to a no-op poster; the send
// interval is shortened to 1s so the send path runs during the bench).
//
// Gate: p99 merge-at-shutdown latency <= 10ms and at most 0.1% of request
// windows dropped because the lock stayed busy for 50ms. Exits 1 when the
// gate is missed, 0 otherwise (and when APCu or pcntl is unavailable).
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

if (!ApcuStore::available() || !\function_exists('pcntl_fork')) {
    fwrite(STDERR, "telemetry-contention: needs APCu (apc.enable_cli=1) and pcntl; skipped\n");
    exit(0);
}

$poster = new class implements Poster {
    public function post(string $url, string $body, float $timeout): array
    {
        return [202, '', ''];
    }
};

$store = 'bench-' . bin2hex(random_bytes(4));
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
        $lat = [];
        $dropped = 0;
        for ($r = 0; $r < $requests; ++$r) {
            $t = new ApcuTelemetry($store, $poster, 'http://127.0.0.1/api/v1/telemetry/', new NullLogger(), new SystemClock(), true, Telemetry::MODE_EXAMPLES, 1.0);
            for ($e = 0; $e < 5; ++$e) {
                $config = $configs[mt_rand(0, \count($configs) - 1)];
                $t->recordEvaluation($config, new EvalMatch(Value::of(ValueType::Bool, (bool) mt_rand(0, 1)), mt_rand(0, 2), static: false), null);
            }
            $t->recordContext(ContextSet::from(['user' => ['key' => 'u' . mt_rand(0, 5000), 'plan' => 'pro'], 'device' => ['mobile' => true]]));
            $t0 = hrtime(true);
            $t->close();
            $lat[] = (hrtime(true) - $t0) / 1e6;
            $dropped += $t->droppedMerges;
            usleep(mt_rand(0, 2000)); // the rest of a request
        }
        file_put_contents("{$out}/" . getmypid() . '.json', json_encode(['lat' => $lat, 'dropped' => $dropped]));
        exit(0);
    }
    $pids[] = $pid;
}
foreach ($pids as $pid) {
    pcntl_waitpid($pid, $status);
}
$elapsed = microtime(true) - $start;

$lat = [];
$dropped = 0;
foreach (glob("{$out}/*.json") ?: [] as $f) {
    $r = json_decode((string) file_get_contents($f), true);
    array_push($lat, ...$r['lat']);
    $dropped += $r['dropped'];
    unlink($f);
}
rmdir($out);
sort($lat);
$n = \count($lat);
$pct = static fn(float $p): float => $n === 0 ? 0.0 : $lat[min($n - 1, (int) floor($p * $n))];
$dropRate = $n === 0 ? 1.0 : $dropped / $n;

printf("telemetry shutdown merge, %d workers x %d requests (%d samples, %.1fs, %d CPUs)\n", $workers, $requests, $n, $elapsed, (int) (shell_exec('getconf _NPROCESSORS_ONLN') ?: 0));
printf("  p50 %.3fms  p95 %.3fms  p99 %.3fms  max %.3fms\n", $pct(0.50), $pct(0.95), $pct(0.99), $n > 0 ? $lat[$n - 1] : 0.0);
printf("  dropped windows: %d (%.3f%%)\n", $dropped, 100 * $dropRate);

$ok = $n === $workers * $requests && $pct(0.99) <= 10.0 && $dropRate <= 0.001;
echo $ok ? "  PASS (p99 <= 10ms, drops <= 0.1%)\n" : "  FAIL: budget is p99 <= 10ms and drops <= 0.1%\n";
exit($ok ? 0 : 1);
