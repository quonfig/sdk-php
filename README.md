# Quonfig PHP SDK

The PHP SDK for [Quonfig](https://quonfig.com) feature flags, dynamic config,
secrets and log levels. It evaluates in your PHP process, with the same rules
as every other Quonfig server SDK, and it is built for PHP's request model:
PHP-FPM, mod_php, the CLI, and long-lived workers (Octane, RoadRunner,
FrankenPHP).

**Status:** pre-release. The first release will be `0.1.0`; it is not on
Packagist yet.

- PHP 8.2 or later
- Required extensions: `curl`, `json`
- Optional extensions: `apcu` (shares one config snapshot and one telemetry
  window across PHP-FPM workers), `sodium` and `openssl` (needed to read
  [secrets](#secrets))
- One runtime dependency: `psr/log` (^1.1, ^2.0 or ^3.0)

## Install

```bash
composer require quonfig/quonfig
```

## Pick a mode

The SDK has two ways to get your configuration. Both evaluate in process, and
the read API is the same.

| | Datadir (bundled at deploy) | Delivery (lazy TTL refresh) |
|---|---|---|
| Config comes from | A copy of your workspace shipped with your app (`qfg pull --dir`) | Quonfig's delivery service, with your SDK key |
| Network on the request path | None | None while the snapshot is fresh; one process refreshes it after a response |
| A config change goes live | At your next deploy | Within `snapshotTtl` (15s by default) |
| Delivery requests billed | None | About 4 a minute per host while it serves traffic |
| Set | `QUONFIG_DIR` and `QUONFIG_ENVIRONMENT` | `QUONFIG_BACKEND_SDK_KEY` |

Use datadir mode when a config change can wait for a deploy, and always on
serverless. Use delivery mode when you want to change flags live.

### Datadir mode: bundle your workspace at deploy

Your Quonfig workspace is a git repo of JSON files. Pull it in your build and
ship it with the app:

```bash
qfg pull --dir ./build/quonfig
# Ship the files and the commit id, but not the clone's .git directory:
# its .git/config holds the read token qfg used to clone the workspace.
mkdir -p ./quonfig-workspace/.git
rsync -a --delete --exclude .git ./build/quonfig/ ./quonfig-workspace/
git -C ./build/quonfig rev-parse HEAD > ./quonfig-workspace/.git/HEAD
```

Then point the client at it and pick the environment to evaluate:

```php
use Quonfig\Client;

$quonfig = new Client([
    'datadir' => __DIR__ . '/quonfig-workspace', // or env QUONFIG_DIR
    'environment' => 'production',                // or env QUONFIG_ENVIRONMENT
]);

if ($quonfig->isEnabled('new-checkout', ['user' => ['key' => $userId]])) {
    // ...
}
```

The request path makes no network calls. The
environment is required and must be one the workspace's `quonfig.json`
declares, spelled the same way (names are case-sensitive): otherwise the
constructor throws `MissingEnvironmentError` or `InvalidEnvironmentError`.

Under PHP-FPM the SDK does not re-read the workspace on every request. It
compiles the workspace once and caches the result in APCu (else in a private
file under the system temp directory). The cache key is the commit the
workspace's `.git/HEAD` points at, so:

- Ship a `.git/HEAD` that holds the commit id, as the build step above does.
  Do not ship the clone's whole `.git` directory: `qfg pull` stores a read
  token for your workspace repo in its `.git/config`. Without any
  `.git/HEAD` the SDK hashes every workspace file on each request to detect
  changes, which works but costs more.
- Deploy a new workspace by checking it out into a new directory and swapping
  a symlink, not by editing files in place. Uncommitted edits are not picked
  up until HEAD moves.

If you also set an SDK key, the SDK sends usage telemetry to Quonfig. Without
one, datadir mode makes no network calls at all.

### Delivery mode: lazy TTL refresh

```php
use Quonfig\Client;

$quonfig = new Client([
    'sdkKey' => getenv('QUONFIG_BACKEND_SDK_KEY'), // also read from the env when omitted
]);
```

PHP-FPM keeps no memory between requests, so the SDK keeps the config
snapshot in a store every process on the host shares: APCu when it is enabled,
else a private file under `sys_get_temp_dir()`.

- A request reads the snapshot and never waits on the network.
- When the snapshot is older than `snapshotTtl` (15 000 ms by default), one
  process takes a lock and refreshes it after its response has been sent
  (`fastcgi_finish_request()`), so no user waits for the fetch. The other
  processes keep serving the current snapshot.
- A refresh fetches from `https://primary.quonfig.com` and fails over to
  `https://secondary.quonfig.com`, on separate infrastructure, as every
  Quonfig SDK does. An unchanged config is a `304`.
- There is no streaming connection and no background process in v1. A config
  change reaches a host within `snapshotTtl` of its next request.

Each refresh, `304`s included, is one billed delivery request. At the default
15s TTL that is about 4 a minute per shared store (one per host for the file
store, or one per PHP-FPM master when APCu is on) while it serves traffic. An
idle host fetches nothing. Long-lived workers that call `refresh()` themselves
are billed differently; see the worker section below.

### If Quonfig is unreachable on a cold host

A host with no snapshot yet (the first request after a deploy, an FPM reload,
a new container) has to fetch one, so on that host the constructor is the
init call. It fetches, retrying with backoff for up to `initTimeout` (10 000
ms by default), then applies `onInitFailure`:

| `onInitFailure` | When no config arrives |
|---|---|
| `fail` (default) | The constructor throws `Quonfig\Exception\InitializationError`, so the request errors instead of running on in-code defaults. `$e->reason` is `unavailable`, `unauthorized` (every leg rejected the SDK key; thrown at once) or `timeout` (`InitializationTimeoutError`). |
| `continue` | The constructor returns. Getters return your defaults and `isReady()` is false until config arrives. |
| `wait` | The constructor keeps trying until config arrives or PHP's own request time limit ends the request. |

```php
use Quonfig\Client;
use Quonfig\Exception\InitializationError;

try {
    $quonfig = new Client(['onInitFailure' => 'fail', 'initTimeout' => 10_000]);
} catch (InitializationError $e) {
    error_log("Quonfig unavailable ({$e->reason}): " . $e->getMessage());
    throw $e;
}
```

Only one request per host waits during an outage: the failure is recorded in
the shared store, and other requests in the backoff window apply
`onInitFailure` at once instead of each waiting `initTimeout`. A host that
already has a snapshot keeps serving it through any later outage.

## Reading flags and config

### Feature flags

```php
if ($quonfig->isEnabled('new-checkout')) {
    // ...
}
```

`isEnabled()` is true only when the flag resolves to the bool `true`. It never
throws: a missing key, no matching rule, a non-bool value or any error is
`false`, with one WARN per key (none for a missing key under
`onNoDefault: ignore`).

### Typed getters

One getter per type. Each takes the key, an optional per-call context and an
optional default:

```php
$name = $quonfig->getString('app.display-name', default: 'Acme');
$limit = $quonfig->getInt('rate-limit', ['user' => ['key' => 'u-123']], 100);
$rate = $quonfig->getFloat('sample-rate', default: 0.1);
$banner = $quonfig->getBool('beta-banner', default: false);
$regions = $quonfig->getStringList('allowed-regions', default: []);
$timeoutMs = $quonfig->getDuration('request-timeout', default: 5_000); // integer milliseconds
$pricing = $quonfig->getJson('pricing-table', default: []);
```

- A missing key, or a read that fails (a value of another type, a malformed
  value, an unset `ENV_VAR`, a decryption failure), returns your default. A
  failed read also logs one WARN per key per process. An explicit `null` default counts as
  a default.
- There is no string coercion: a stored string `"false"` is not a bool and
  `"3"` is not an int. An int is accepted for a float.
- `getJson()` returns objects as associative arrays, except an empty object,
  which is a `\stdClass`, so `{}` and `[]` stay distinct.
- With no default, the `onNoDefault` client option decides:

| `onNoDefault` | A missing key | A failed read |
|---|---|---|
| `error` (default) | throws `MissingDefaultError` | throws the failure's class: `TypeMismatchError`, `EnvVarParseError`, `MissingEnvVarError` or `DecryptionError` |
| `warn` | returns `null`, logs a WARN on every such read | returns `null`, logs one WARN per key |
| `ignore` | returns `null` | returns `null`, logs one WARN per key |

Every exception is under `Quonfig\Exception\` and extends
`Quonfig\Exception\QuonfigException`.

### Context

A context is a nested array of named contexts. Rules match on properties such
as `user.key` or `team.plan`:

```php
$context = [
    'user' => ['key' => 'u-123', 'email' => 'alice@example.com', 'plan' => 'pro'],
    'team' => ['key' => 't-456', 'name' => 'AliceCorp'],
];

$quonfig->isEnabled('new-checkout', $context);
```

Contexts layer from least to most specific: the `globalContext` option, then
`withContext()`, then the per-call context. A named context replaces the one
of the same name below it.

`withContext()` returns a request-scoped `BoundClient` with the same read
methods. Build it once per request; do not store it on a long-lived object:

```php
$bound = $quonfig->withContext(['user' => ['key' => $user->id, 'plan' => $user->plan]]);

$bound->isEnabled('new-checkout');
$bound->getInt('max-items', default: 10);
```

### Evaluation details

`evaluateDetails()` evaluates a key of any type and says why. It never throws:

```php
$details = $quonfig->evaluateDetails('new-checkout', ['user' => ['key' => 'u-123']]);

$details->value;        // the value, or null
$details->reason;       // TARGETING_MATCH, SPLIT, STATIC, DEFAULT or ERROR
$details->errorCode;    // null, or FLAG_NOT_FOUND, PROVIDER_NOT_READY, PARSE_ERROR, GENERAL
$details->errorMessage;
$details->variant;
```

### Secrets

A [secret](https://docs.quonfig.com/docs/explanations/features/secret-management)
is read like any string config, and the SDK returns the decrypted value:

```php
$webhookSecret = $quonfig->getString('stripe.webhook.secret');
```

The SDK decrypts in your process with the private key in the environment
variable the value names (for example `QUONFIG_KEYSET_PROD`). It needs the
`sodium` and `openssl` extensions. If either is missing, or the variable is
unset or holds the wrong key, only that read fails with `DecryptionError` (or
returns your default); every other config is unaffected. Plaintext is never
written to the shared snapshot store.

### Dynamic log levels

Store a log level config (for example `log-level.my-app`) and ask the SDK
before logging. Pass exactly one of `configKey` or `loggerPath`:

```php
$quonfig = new Client(['loggerKey' => 'log-level.my-app']);

// Read one log level config directly:
$quonfig->shouldLog(configKey: 'log-level.my-app', desiredLevel: 'debug');

// Or read the loggerKey config for a named logger. The logger name becomes
// the quonfig-sdk-logging.key context, so rules can target one class:
if ($quonfig->shouldLog(loggerPath: 'App\Services\Auth', desiredLevel: 'debug')) {
    // ...
}
```

Levels are `TRACE`, `DEBUG`, `INFO`, `WARN`, `ERROR` and `FATAL`, in any case.
`shouldLog()` is true when the config is missing, so logging stays on.
`loggerPath` needs the `loggerKey` option.

## Running it

### PHP-FPM, mod_php, the CLI

Build one client per request, for example in your container's service
definition. On a warm host the constructor only reads the shared snapshot.

Under mod_php and the CLI there is no `fastcgi_finish_request()`, so a due
refresh runs at the end of the request or script, bounded by `initTimeout`.

### Octane, RoadRunner, FrankenPHP worker mode, queue workers

This section covers any long-lived PHP process: Octane, RoadRunner and
FrankenPHP workers, and CLI queue workers or daemons. Build the client once
per process and share it. It holds no per-request
state; use `withContext()` for request context.

A long-lived worker re-reads the shared store every `snapshotTtl`, so it picks
up a snapshot any other process on the host refreshed. It does not refresh on
its own until the process exits, so something on the host has to call
`refresh()` on a timer.

`refresh()` always fetches: it does not check whether another process on the
host refreshed the shared store a moment ago. Each call is its own billed
delivery request, so if every worker calls it every 15s, a host with N workers
makes about N x 4 requests a minute, not 4. To keep it at 4 a minute per host,
call `refresh()` from one process per host, such as a small loop the workers
share the store with:

```php
// bin/quonfig-refresh.php, run once per host (supervisor, systemd, a sidecar).
$quonfig = new Quonfig\Client(); // same sdkKey and apiUrls as the workers
while (true) {
    $quonfig->refresh(); // never throws; keeps the current config on failure
    sleep(15);
}
```

The loop and the workers share the snapshot through the temp-dir file store.
Leave APCu off in the CLI (the default, `apc.enable_cli=0`): each CLI process
gets its own APCu memory, so a snapshot the loop wrote there would not reach
the workers.

If you would rather refresh from inside each worker (simpler, at N times the
requests), do it from a hook that runs after the response, or between jobs in a
queue worker:

```php
use Illuminate\Support\Facades\Event;
use Laravel\Octane\Events\RequestTerminated;
use Quonfig\Client;

// In a service provider's boot():
Event::listen(RequestTerminated::class, function () {
    static $last = 0;
    if (time() - $last >= 15) {
        $last = time();
        app(Client::class)->refresh(); // never throws; keeps the current config on failure
    }
});
```

APCu is off in the CLI by default (`apc.enable_cli=0`), so Octane and
RoadRunner workers share the snapshot through the temp-dir file unless you
enable it. Call `close()` when a long-lived process is done with the client
to send its last telemetry.

### Serverless (Bref, Laravel Vapor)

Use datadir mode: run `qfg pull --dir` in your build and ship the workspace
inside the deploy artifact (keep its `.git/HEAD`). Each Lambda instance has
its own empty APCu and `/tmp`, so in delivery mode every new instance would
fetch config inside a user's request, and Lambda may freeze an instance before
an after-response refresh finishes.

Telemetry on serverless is best effort: each instance sends what it collected
when it shuts down, with a short timeout.

### Health checks

`isReady()` is false only in delivery mode under `onInitFailure: continue`
before any config has arrived. To alert on a host that keeps serving old
config because refreshes are failing (a revoked key, a broken egress proxy),
check how old the last successful refresh is:

```php
$last = $quonfig->lastSuccessfulRefresh(); // ?\DateTimeImmutable
$healthy = $quonfig->isReady()
    && $last !== null
    && time() - $last->getTimestamp() < 600;
```

`connectionState()` is `initializing`, `connected` or `disconnected` (refreshes
are failing; serving the last config). `resolvedFrom()` is the delivery leg the
current config came from (`primary` or `secondary`), and `heldGeneration()` is
its generation.

## Telemetry

By default the SDK reports evaluation counts, context shapes and example
contexts to Quonfig, which powers the usage views in the app. It needs an SDK
key. How it is sent depends on the SAPI:

| SAPI | Telemetry |
|---|---|
| CLI, queue workers, Octane, RoadRunner, FrankenPHP worker | In process: sent every 60s and at shutdown |
| PHP-FPM with APCu | Requests merge into one shared window, sent once a minute after a response |
| PHP-FPM without APCu, mod_php | Off, with one INFO log line |

Turn it down or off with `contextUploadMode` (`periodic_example`, the default;
`shapes_only`; or `none`) and `collectEvaluationSummaries` (`true` by default).
With `none` and `false`, nothing is sent.

## Options

```php
use Quonfig\Client;

$quonfig = new Client([
    'sdkKey' => getenv('QUONFIG_BACKEND_SDK_KEY'), // env QUONFIG_BACKEND_SDK_KEY
    'datadir' => null,                // env QUONFIG_DIR; selects datadir mode
    'environment' => null,            // env QUONFIG_ENVIRONMENT; datadir mode only
    'apiUrls' => [                    // primary first; derived from QUONFIG_DOMAIN when omitted
        'https://primary.quonfig.com',
        'https://secondary.quonfig.com',
    ],
    'telemetryUrl' => 'https://telemetry.quonfig.com',
    'snapshotTtl' => 15_000,          // ms before a refresh after the response
    'initTimeout' => 10_000,          // ms a cold host retries; 0 or less = one attempt
    'onInitFailure' => 'fail',        // fail | continue | wait
    'onNoDefault' => 'error',         // error | warn | ignore
    'globalContext' => [],            // applied to every evaluation
    'logger' => null,                 // any PSR-3 logger; default error_log() for WARNING and up
    'loggerKey' => null,              // the log level config shouldLog(loggerPath: ...) reads
    'collectEvaluationSummaries' => true,
    'contextUploadMode' => 'periodic_example',
]);
```

An unknown option throws `\InvalidArgumentException`. The constructor throws
`InvalidSdkKeyError` when there is neither an SDK key nor a `datadir`. Pass
only one delivery URL to turn failover off. `environment` is ignored, with a
WARN, in delivery mode: the SDK key decides the environment there.

## Testing your code

`Client` is a final class. In tests, build a real client on a workspace
directory with the values your tests expect (`qfg pull --dir`), or put the
reads your code makes behind your own interface and fake that.

## Development

Requires PHP 8.2 or later and Composer.

```bash
composer install
composer test      # PHPUnit
composer phpstan   # PHPStan, level max on src/ and chaos/
composer cs        # php-cs-fixer dry run (composer cs-fix to apply)
```

The integration and golden-corpus tests read
[integration-test-data](https://github.com/quonfig/integration-test-data) from a
sibling checkout, or from the checkout `QUONFIG_ITD_DIR` names.

### Failover chaos

`scripts/run-failover-chaos.sh` runs the shared failover (f01-f04) and
ordering (o01-o05) chaos scenarios from integration-test-data against the
SDK, with sibling checkouts of `integration-test-data` and `api-delivery`,
Go and Docker. The SDK runs in `chaos/app.php`, one long-lived PHP
process with the shipped defaults that emulates a stream of PHP-FPM requests
(it runs the SDK's after-response phase after each one, as FPM's shutdown
would); `chaos/failover-chaos.php` injects the faults through toxiproxy
and reads the host's shared snapshot store and the app's log. f05 (SSE never
fails over) does not apply, since there is no SSE:

```bash
CHAOS_SKIP=f05 ./scripts/run-failover-chaos.sh
```

## License

MIT
