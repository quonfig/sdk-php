<?php

declare(strict_types=1);

/*
 * The failover-chaos app process: one long-lived PHP process that emulates
 * a stream of PHP-FPM requests sharing one host store, with the shipped
 * defaults (plan section 9, "Failover-chaos").
 *
 *   php chaos/app.php <log-file> <primary-url> <secondary-url>
 *
 * It builds one Quonfig\Client against the rig's two delivery legs (the
 * runner passes primary :18551 and secondary :18552, the same list it
 * derives the store id from) with no option beyond what the rig needs (SDK
 * key, apiUrls, telemetry off since the rig has no telemetry endpoint):
 * hedge 2s, leg abort 6s, initTimeout 10s, onInitFailure fail, snapshotTtl
 * 15s. Then it serves "requests" until killed: each one evaluates a key
 * (the client re-reads the shared store on TTL and schedules a due refresh)
 * and then runs the SDK's after-response phase by hand.
 *
 * That AfterResponse::run() call is @internal and is NOT what a plain CLI
 * worker does: in production it runs only from the shutdown hook, i.e. at
 * the end of each PHP-FPM request (or when a CLI process exits). Calling it
 * here stands in for the end of each FPM request, so this harness proves
 * the FPM refresh path. A long-lived CLI worker that never calls
 * $client->refresh() does not refresh in-process today; that SDK gap is
 * tracked separately and is not covered by this rig.
 *
 * The runner (chaos/failover-chaos.php) reads the shared snapshot store and
 * this process's log; it never talks to this process.
 */

use Quonfig\Chaos\JsonLinesLogger;
use Quonfig\Client;
use Quonfig\Internal\AfterResponse;

require \dirname(__DIR__) . '/vendor/autoload.php';

$args = is_array($_SERVER['argv'] ?? null) ? array_values(array_filter($_SERVER['argv'], 'is_string')) : [];
$logPath = $args[1] ?? '';
$apiUrls = array_slice($args, 2);
if ($logPath === '' || $apiUrls === []) {
    fwrite(STDERR, "usage: php chaos/app.php <log-file> <primary-url> <secondary-url>\n");
    exit(2);
}
$logger = new JsonLinesLogger($logPath);

try {
    $client = new Client([
        'sdkKey' => 'test-backend-key',
        'apiUrls' => $apiUrls,
        'collectEvaluationSummaries' => false,
        'contextUploadMode' => 'none',
        'logger' => $logger,
    ]);
} catch (Throwable $e) {
    // A real worker would crash and be restarted; the runner reports this
    // and the store shows no config.
    fwrite(STDERR, 'chaos app: client init threw ' . $e::class . ': ' . $e->getMessage() . "\n");
    exit(1);
}
fwrite(STDERR, sprintf("chaos app: client constructed (generation %d via %s)\n", $client->heldGeneration(), $client->resolvedFrom()));

// The runner kills this process when a scenario ends; the deadline only
// stops an orphan if the runner itself dies.
$until = microtime(true) + 300;
while (microtime(true) < $until) {
    $client->isEnabled('chaos-app-request');
    // The end of an emulated FPM request: the shutdown hook's work.
    AfterResponse::run();
    usleep(100_000);
}
