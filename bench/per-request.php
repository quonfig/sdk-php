<?php

declare(strict_types=1);

// Per-request cost of delivery mode on a warm host (plan section 1,
// "Per-request cost budget": snapshot load + first evaluation under 1ms p50
// at 300 configs). Each iteration is what one PHP-FPM request does: build a
// Client (read the shared store, decode the snapshot, build the evaluator)
// and evaluate one flag. No network: the store is seeded first.
//
//   php bench/per-request.php [configs=300] [iterations=2000]

require __DIR__ . '/../vendor/autoload.php';

use Psr\Log\NullLogger;
use Quonfig\Client;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Store\ApcuStore;
use Quonfig\Internal\Store\FileStore;
use Quonfig\Internal\Store\StoreRecord;
use Quonfig\Internal\Store\Stores;

$configs = (int) ($argv[1] ?? 300);
$iterations = (int) ($argv[2] ?? 2000);

$entries = [];
for ($i = 0; $i < $configs; ++$i) {
    $entries[] = [
        'id' => "id-{$i}",
        'key' => "flag.{$i}",
        'type' => 'feature_flag',
        'valueType' => 'bool',
        'sendToClientSdk' => false,
        'default' => ['rules' => [
            ['criteria' => [['propertyName' => 'user.plan', 'operator' => 'PROP_IS_ONE_OF', 'valueToMatch' => ['type' => 'string_list', 'value' => ['pro', 'enterprise']]]], 'value' => ['type' => 'bool', 'value' => true]],
            ['criteria' => [['propertyName' => 'user.email', 'operator' => 'PROP_ENDS_WITH_ONE_OF', 'valueToMatch' => ['type' => 'string_list', 'value' => ['@example.org']]]], 'value' => ['type' => 'bool', 'value' => true]],
            ['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'bool', 'value' => false]],
        ]],
    ];
}
$json = json_encode(['meta' => ['version' => 'bench', 'environment' => 'production', 'generation' => 1], 'configs' => $entries], JSON_THROW_ON_ERROR);
$envelope = ConfigEnvelope::fromJson($json, new NullLogger());

$sdkKey = 'bench-key';
$urls = ['http://127.0.0.1:1', 'http://127.0.0.1:2'];
$id = Stores::id($sdkKey, $urls);

$record = new StoreRecord();
$record->envelope = $envelope;
$record->generation = 1;
$record->installCount = 1;
$record->resolvedFrom = 'primary';
$record->fetchedAt = $record->lastSuccessfulRefresh = microtime(true) + 86400; // never stale during the run

/** @return array{float, float, float} p50, p95, p99 in ms */
function run(int $iterations, array $options): array
{
    $times = [];
    $context = ['user' => ['key' => 'u1', 'plan' => 'free', 'email' => 'a@b.c']];
    for ($i = 0; $i < $iterations; ++$i) {
        $t = hrtime(true);
        $client = new Client($options);
        $client->featureIsOn('flag.150', $context);
        $times[] = (hrtime(true) - $t) / 1e6;
        unset($client);
    }
    sort($times);
    $at = static fn(float $q): float => $times[(int) floor($q * (count($times) - 1))];

    return [$at(0.50), $at(0.95), $at(0.99)];
}

$base = ['sdkKey' => $sdkKey, 'apiUrls' => $urls, 'logger' => new NullLogger(), 'telemetry' => false, 'snapshotTtl' => 86_400_000];

$dir = sys_get_temp_dir() . '/quonfig-bench-' . bin2hex(random_bytes(4));
$file = new FileStore($dir, $id);
$file->probe();
$file->save($record);
$size = filesize($file->path());

printf("PHP %s, %d configs, %d iterations, snapshot %.1f KiB serialized\n", PHP_VERSION, $configs, $iterations, $size / 1024);
memory_reset_peak_usage();
$before = memory_get_usage();
[$p50, $p95, $p99] = run($iterations, $base + ['storePath' => $dir]);
printf("file store:  p50 %.3f ms  p95 %.3f ms  p99 %.3f ms  peak +%.1f MiB\n", $p50, $p95, $p99, (memory_get_peak_usage() - $before) / 1048576);

if (ApcuStore::available()) {
    (new ApcuStore($id))->save($record);
    memory_reset_peak_usage();
    $before = memory_get_usage();
    [$p50, $p95, $p99] = run($iterations, $base);
    printf("apcu store:  p50 %.3f ms  p95 %.3f ms  p99 %.3f ms  peak +%.1f MiB\n", $p50, $p95, $p99, (memory_get_peak_usage() - $before) / 1048576);
} else {
    echo "apcu store:  skipped (ext-apcu with apc.enable_cli=1 not loaded)\n";
}

foreach (glob($dir . '/*') ?: [] as $f) {
    unlink($f);
}
rmdir($dir);
