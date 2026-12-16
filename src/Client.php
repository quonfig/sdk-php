<?php

declare(strict_types=1);

namespace Quonfig;

use Psr\Log\LoggerInterface;
use Quonfig\Exception\InitFailed;
use Quonfig\Exception\InitializationTimeout;
use Quonfig\Exception\InvalidEnvironment;
use Quonfig\Exception\MissingEnvironment;
use Quonfig\Exception\QuonfigException;
use Quonfig\Internal\Datadir\CompiledDatadir;
use Quonfig\Internal\Delivery\CurlTransport;
use Quonfig\Internal\Delivery\Delivery;
use Quonfig\Internal\Delivery\DeliveryConfig;
use Quonfig\Internal\Engine;
use Quonfig\Internal\ErrorLogLogger;
use Quonfig\Internal\Evaluator\ContextSet;
use Quonfig\Internal\Store\StoreRecord;
use Quonfig\Internal\Store\Stores;
use Quonfig\Internal\SystemClock;
use Quonfig\Internal\Telemetry\Telemetry;
use Quonfig\Internal\Telemetry\TelemetryFactory;

/**
 * The Quonfig client.
 *
 *     $quonfig = new Quonfig\Client(['sdkKey' => getenv('QUONFIG_BACKEND_SDK_KEY')]);
 *     if ($quonfig->featureIsOn('new-checkout', ['user' => ['key' => $userId]])) { ... }
 *
 * Two modes:
 *
 * Delivery mode (an SDK key). The snapshot is shared by every process on
 * the host through a store (APCu, else a file under sys_get_temp_dir(), or
 * the storePath directory). A request reads it and never waits on the
 * network; when it is older than snapshotTtl, one process refreshes it
 * after the response. On a host with no snapshot yet (a deploy, an FPM
 * reload, a new container) the constructor is the init call: it fetches
 * config, retrying until initTimeout, then applies onInitFailure. Under
 * "fail", the default, it throws InitFailed (InitializationTimeout when the
 * delivery legs hung), so the request errors rather than run on in-code
 * defaults. A host that has a snapshot keeps serving it through any later
 * outage.
 *
 * Datadir mode (dataDir, or QUONFIG_DIR): evaluates a workspace directory
 * (`qfg pull --dir`) in process, with no network.
 *
 * Options:
 *   - sdkKey (env QUONFIG_BACKEND_SDK_KEY): selects delivery mode.
 *   - apiUrls: delivery base URLs, primary first. Default
 *     https://primary.<domain> and https://secondary.<domain>, where the
 *     domain is QUONFIG_DOMAIN or quonfig.com. One URL turns failover off.
 *   - telemetry (bool, default true): report evaluation counts and
 *     context shapes and examples to Quonfig, as every SDK does. Needs an
 *     SDK key (in datadir mode too: sdkKey or QUONFIG_BACKEND_SDK_KEY).
 *     From the CLI (scripts, queue workers) a window is sent every 60s and
 *     at shutdown; under PHP-FPM, requests merge into one APCu window that
 *     is sent once a minute after a response (off without APCu).
 *   - telemetryUrl: default https://telemetry.<domain>.
 *   - collectEvaluationSummaries (bool, default true): evaluation counts.
 *   - contextUploadMode: "periodic_example" (default: shapes and example
 *     contexts), "shapes_only", or "none".
 *   - initTimeout (ms, default 10000): how long a cold constructor retries.
 *     0 or less = exactly one attempt, run to completion.
 *   - onInitFailure: "fail" (default), "continue" (getters return your
 *     defaults until config arrives) or "wait" (block until config
 *     arrives; only PHP's own request time limit ends it). "raise" and
 *     "return" are deprecated spellings of fail and continue.
 *   - snapshotTtl (ms, default 15000): snapshot age that triggers a
 *     refresh after the response.
 *   - storePath: a directory for the shared snapshot file, instead of APCu
 *     or the temp directory. Share it with `vendor/bin/quonfig refresh`.
 *   - lockWait (ms, default 1000): how long a cold request waits for
 *     another process's fetch before applying onInitFailure.
 *   - staleWarnAfter (ms, default 600000): no successful refresh for this
 *     long logs a WARN, once a minute.
 *   - dataDir (env QUONFIG_DIR), environment (env QUONFIG_ENVIRONMENT):
 *     datadir mode. The environment is required there and ignored, with a
 *     WARN, in delivery mode, where the SDK key decides it.
 *   - globalContext: a context applied to every evaluation.
 *   - onNoDefault: "error" (default), "warn" or "ignore"; see Getters.
 *   - logger: a PSR-3 logger. Default: error_log() for WARNING and above.
 *   - loggerKey: the log level config shouldLogPath() reads, such as
 *     "log-level.my-app".
 */
final class Client
{
    use Getters;

    private const OPTIONS = [
        'sdkKey', 'apiUrls', 'telemetryUrl', 'dataDir', 'environment', 'globalContext', 'logger', 'loggerKey',
        'onNoDefault', 'telemetry', 'initTimeout', 'onInitFailure', 'snapshotTtl', 'storePath', 'lockWait', 'staleWarnAfter',
        'collectEvaluationSummaries', 'contextUploadMode',
    ];

    private const CONTEXT_UPLOAD_MODES = [Telemetry::MODE_NONE, Telemetry::MODE_SHAPES, Telemetry::MODE_EXAMPLES];

    private const ON_INIT_FAILURE = ['fail' => 'fail', 'wait' => 'wait', 'continue' => 'continue', 'raise' => 'fail', 'return' => 'continue'];

    private const DEFAULT_DOMAIN = 'quonfig.com';

    private const HEDGE_DELAY = 2.0;

    private const HEDGE_ABORT = 6.0;

    /** @var array<int, true> clients (by Delivery object id) with a post-response refresh scheduled */
    private static array $scheduled = [];

    private Engine $engine;

    private readonly ContextSet $globalContext;

    /** @var 'error'|'warn'|'ignore' */
    private readonly string $onNoDefault;

    private readonly LoggerInterface $logger;

    private readonly ?string $loggerKey;

    private ?Delivery $delivery = null;

    private ?StoreRecord $record = null;

    private float $ttl = 15.0;

    private float $nextStoreCheck = 0.0;

    private ?float $loadedAt = null;

    private ?Telemetry $telemetry = null;

    /**
     * @param array<string, mixed> $options
     *
     * @throws InitFailed               delivery mode on a cold host, onInitFailure fail (the default)
     * @throws InitializationTimeout    the same, when the delivery legs hung until initTimeout
     * @throws MissingEnvironment       datadir mode with no environment
     * @throws InvalidEnvironment       an environment the workspace does not declare
     * @throws QuonfigException         no sdkKey and no dataDir, or a workspace with no loadable config
     * @throws \InvalidArgumentException an unknown or mistyped option
     */
    public function __construct(array $options = [])
    {
        $unknown = array_diff(array_keys($options), self::OPTIONS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('unknown Quonfig option(s): ' . implode(', ', $unknown) . '; known options: ' . implode(', ', self::OPTIONS));
        }

        $logger = $options['logger'] ?? new ErrorLogLogger();
        if (!$logger instanceof LoggerInterface) {
            throw new \InvalidArgumentException('logger must implement Psr\Log\LoggerInterface');
        }
        $this->logger = $logger;
        $onNoDefault = $options['onNoDefault'] ?? 'error';
        if (!\in_array($onNoDefault, ['error', 'warn', 'ignore'], true)) {
            throw new \InvalidArgumentException('onNoDefault must be "error", "warn" or "ignore"');
        }
        $this->onNoDefault = $onNoDefault;
        $globalContext = $options['globalContext'] ?? [];
        if (!\is_array($globalContext)) {
            throw new \InvalidArgumentException('globalContext must be an array of named contexts');
        }
        $this->globalContext = ContextSet::from($globalContext);
        $loggerKey = $options['loggerKey'] ?? null;
        if ($loggerKey !== null && (!\is_string($loggerKey) || $loggerKey === '')) {
            throw new \InvalidArgumentException('loggerKey must be a non-empty string, such as "log-level.my-app"');
        }
        $this->loggerKey = $loggerKey;
        if (isset($options['telemetry']) && !\is_bool($options['telemetry'])) {
            throw new \InvalidArgumentException('telemetry must be a bool');
        }
        if (isset($options['telemetryUrl']) && !\is_string($options['telemetryUrl'])) {
            throw new \InvalidArgumentException('telemetryUrl must be a string');
        }
        if (isset($options['collectEvaluationSummaries']) && !\is_bool($options['collectEvaluationSummaries'])) {
            throw new \InvalidArgumentException('collectEvaluationSummaries must be a bool');
        }
        $contextUploadMode = $options['contextUploadMode'] ?? Telemetry::MODE_EXAMPLES;
        if (!\in_array($contextUploadMode, self::CONTEXT_UPLOAD_MODES, true)) {
            throw new \InvalidArgumentException('contextUploadMode must be "periodic_example", "shapes_only" or "none"');
        }
        /** @var 'none'|'shapes_only'|'periodic_example' $contextUploadMode */
        $domain = getenv('QUONFIG_DOMAIN');
        $domain = \is_string($domain) && $domain !== '' ? $domain : self::DEFAULT_DOMAIN;
        $telemetryUrl = self::stringOrEmpty($options['telemetryUrl'] ?? null);
        $telemetryUrl = $telemetryUrl !== '' ? $telemetryUrl : "https://telemetry.{$domain}";
        $telemetryOn = ($options['telemetry'] ?? true) === true;
        $collectSummaries = ($options['collectEvaluationSummaries'] ?? true) === true;
        $makeTelemetry = static fn(?string $sdkKey, string $storeId): ?Telemetry => TelemetryFactory::create(
            $telemetryOn,
            $sdkKey,
            $telemetryUrl,
            $collectSummaries,
            $contextUploadMode,
            $storeId,
            $logger,
            new SystemClock(),
        );
        $onInitFailure = $options['onInitFailure'] ?? 'fail';
        if (!\is_string($onInitFailure) || !isset(self::ON_INIT_FAILURE[$onInitFailure])) {
            throw new \InvalidArgumentException('onInitFailure must be "fail", "wait" or "continue"');
        }
        $initTimeout = self::msOption($options, 'initTimeout', 10_000, true);
        $ttl = self::msOption($options, 'snapshotTtl', 15_000);
        $lockWait = self::msOption($options, 'lockWait', 1_000);
        $staleWarnAfter = self::msOption($options, 'staleWarnAfter', 600_000);
        $storePath = $options['storePath'] ?? null;
        if ($storePath !== null && (!\is_string($storePath) || $storePath === '')) {
            throw new \InvalidArgumentException('storePath must be a non-empty string (a directory)');
        }
        $apiUrls = $options['apiUrls'] ?? null;
        if ($apiUrls !== null && (!\is_array($apiUrls) || $apiUrls === [] || !array_is_list($apiUrls) || array_filter($apiUrls, static fn(mixed $u): bool => !\is_string($u) || $u === '') !== [])) {
            throw new \InvalidArgumentException('apiUrls must be a non-empty list of URLs, primary first');
        }

        $dataDir = self::stringOption($options, 'dataDir', 'QUONFIG_DIR');
        $environment = self::stringOption($options, 'environment', 'QUONFIG_ENVIRONMENT');
        if ($dataDir !== null) {
            $sdkKey = self::stringOption($options, 'sdkKey', 'QUONFIG_BACKEND_SDK_KEY');
            $this->telemetry = $makeTelemetry($sdkKey, substr(hash('sha256', ($sdkKey ?? '') . "\n" . $dataDir), 0, 12));
            $this->adopt(CompiledDatadir::load($dataDir, $environment, $logger));
            $this->loadedAt = microtime(true);

            return;
        }

        $sdkKey = self::stringOption($options, 'sdkKey', 'QUONFIG_BACKEND_SDK_KEY');
        if ($sdkKey === null) {
            throw new QuonfigException('no sdkKey or dataDir: set the sdkKey option (or QUONFIG_BACKEND_SDK_KEY) to fetch config from Quonfig, or dataDir (or QUONFIG_DIR) to evaluate a workspace directory');
        }

        // Configuration warnings. Other SDKs log these once per process at
        // init; under FPM the constructor runs on every request, so they
        // are logged only by the request that fetches from cold (once per
        // host per cold start), not by every request that finds a snapshot.
        $warnings = [];
        if ($onInitFailure !== self::ON_INIT_FAILURE[$onInitFailure]) {
            $warnings[] = \sprintf('[quonfig] onInitFailure "%s" is deprecated; use "%s"', $onInitFailure, self::ON_INIT_FAILURE[$onInitFailure]);
        }
        if ($environment !== null) {
            $warnings[] = \sprintf('[quonfig] environment "%s" was set but the client is in delivery (SDK-key) mode; the active environment is determined by the SDK key, so this setting is ignored (it applies only when loading from a local data dir)', $environment);
        }
        if ($apiUrls === null) {
            $apiUrls = ["https://primary.{$domain}", "https://secondary.{$domain}"];
        } elseif (\count($apiUrls) < 2) {
            $warnings[] = '[quonfig] explicit apiUrls disables automatic failover to the secondary; pass both primary and secondary URLs to keep it';
        }
        /** @var list<string> $apiUrls */
        if ($initTimeout > 0 && $initTimeout / 1000 <= self::HEDGE_ABORT) {
            $warnings[] = \sprintf('[quonfig] initTimeout (%dms) <= the config-fetch hedge abort (%dms); a slow primary may be cut before it can answer', (int) $initTimeout, (int) (self::HEDGE_ABORT * 1000));
        }

        $this->ttl = $ttl / 1000;
        $storeId = Stores::id($sdkKey, $apiUrls);
        $this->telemetry = $telemetry = $makeTelemetry($sdkKey, $storeId);
        $store = Stores::select($storePath, $storeId, $logger, (int) ceil(2 * self::HEDGE_ABORT + 3));
        $this->delivery = $delivery = new Delivery(
            new CurlTransport($sdkKey, $logger),
            $store,
            $logger,
            $apiUrls,
            new DeliveryConfig(
                initTimeout: $initTimeout / 1000,
                onInitFailure: self::ON_INIT_FAILURE[$onInitFailure],
                hedgeDelay: self::HEDGE_DELAY,
                hedgeAbort: self::HEDGE_ABORT,
                ttl: $this->ttl,
                lockWait: $lockWait / 1000,
                staleWarnAfter: $staleWarnAfter / 1000,
            ),
            new SystemClock(),
            null,
            $telemetry === null ? null : static function (string $counter) use ($telemetry): void {
                $telemetry->recordFailover($counter);
            },
        );
        $this->record = $delivery->obtain(static function () use ($warnings, $logger): void {
            foreach ($warnings as $warning) {
                $logger->warning($warning);
            }
        });
        $this->adopt($this->record?->envelope);
        $this->nextStoreCheck = microtime(true) + $this->ttl;
        if ($delivery->refreshDue()) {
            $this->scheduleRefresh();
        }
    }

    /**
     * Whether the client holds config. False only in delivery mode under
     * onInitFailure "continue" before any config arrived.
     */
    public function ready(): bool
    {
        return $this->engine->ready;
    }

    /** The generation of the config this client serves (0 before any, or in datadir mode). */
    public function heldGeneration(): int
    {
        return $this->record->generation ?? 0;
    }

    /**
     * When delivery last answered (200 or 304) for this host's snapshot, or
     * when the workspace directory was loaded. Null before any config.
     * Wire health checks to it: a refresh that keeps failing leaves it
     * behind.
     */
    public function lastSuccessfulRefresh(): ?\DateTimeImmutable
    {
        $at = $this->delivery === null ? $this->loadedAt : $this->record?->lastSuccessfulRefresh;

        return $at === null ? null : (\DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $at)) ?: null);
    }

    /**
     * "initializing" (no config yet), "connected" (the last refresh
     * succeeded) or "disconnected" (refreshes are failing; serving the
     * last config).
     */
    public function connectionState(): string
    {
        if (!$this->engine->ready) {
            return 'initializing';
        }

        return $this->record?->failure !== null ? 'disconnected' : 'connected';
    }

    /** The delivery leg of the config served: "primary", "secondary", or "" (none, or datadir mode). */
    public function resolvedFrom(): string
    {
        return $this->record->resolvedFrom ?? '';
    }

    /** How many 200s the generation guard has accepted into this host's store (1 in datadir mode). */
    public function configInstallCount(): int
    {
        return $this->delivery === null ? 1 : ($this->record->installCount ?? 0);
    }

    /**
     * Fetch config now (delivery mode; a no-op in datadir mode) and serve
     * what the store holds after. For long-lived workers and the refresh
     * command; a request never needs it. Never throws: a failed refresh
     * keeps the current config.
     */
    public function refresh(): void
    {
        if ($this->delivery === null) {
            return;
        }
        try {
            $record = $this->delivery->refresh();
        } catch (\Throwable $e) {
            $this->logger->error('[quonfig] refresh failed: ' . $e->getMessage());

            return;
        }
        $this->take($record);
    }

    /**
     * Send the telemetry collected so far, now (CLI and workers), or merge
     * it into the host's shared window and send that (PHP-FPM). A no-op
     * when telemetry is off. Never throws.
     */
    public function flush(): void
    {
        $this->telemetry?->flush();
    }

    /**
     * Flush telemetry one last time (a 5s deadline) and stop collecting.
     * Runs at shutdown on its own; call it when a long-lived process is
     * done with the client. Reads keep working. Never throws.
     */
    public function close(): void
    {
        $this->telemetry?->close();
    }

    private function engine(): Engine
    {
        $delivery = $this->delivery;
        if ($delivery !== null && microtime(true) >= $this->nextStoreCheck) {
            // A long-lived process re-reads the shared store once per TTL.
            $this->nextStoreCheck = microtime(true) + $this->ttl;
            $this->take($delivery->store()->load());
            if ($delivery->refreshDue()) {
                $this->scheduleRefresh();
            }
        }

        return $this->engine;
    }

    private function boundContext(): ContextSet
    {
        return ContextSet::empty();
    }

    private function take(?StoreRecord $record): void
    {
        if ($record === null || ($record->envelope === null && $this->engine->ready)) {
            return;
        }
        $changed = $record->installCount !== ($this->record->installCount ?? -1)
            || $record->generation !== ($this->record->generation ?? -1)
            || ($record->envelope !== null) !== $this->engine->ready;
        $this->record = $record;
        if ($changed) {
            $this->adopt($record->envelope);
        }
    }

    private function adopt(?Internal\Envelope\ConfigEnvelope $envelope): void
    {
        $this->engine = new Engine($envelope, $this->globalContext, $this->onNoDefault, $this->logger, $this->loggerKey, $this->telemetry);
    }

    /**
     * Refresh after the response: at the very end of shutdown, after
     * fastcgi_finish_request() where it exists, so no user waits for it.
     * Elsewhere (mod_php, CLI) it runs at shutdown, bounded by initTimeout.
     */
    private function scheduleRefresh(): void
    {
        $delivery = $this->delivery;
        if ($delivery === null) {
            return;
        }
        $key = spl_object_id($delivery);
        if (isset(self::$scheduled[$key])) {
            return;
        }
        self::$scheduled[$key] = true;
        register_shutdown_function(static function () use ($delivery, $key): void {
            // Registered from a shutdown function, so it runs after every
            // other one (the app's included).
            register_shutdown_function(static function () use ($delivery, $key): void {
                unset(self::$scheduled[$key]);
                if (\function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                try {
                    // A refresh can take seconds during an outage. Write and
                    // unlock the PHP session first (only when this request
                    // will fetch), or the user's next request blocks on
                    // session_start() behind it: the session module closes
                    // it only after every shutdown function.
                    $delivery->refreshIfDue(static function (): void {
                        if (session_status() === PHP_SESSION_ACTIVE) {
                            session_write_close();
                        }
                    });
                } catch (\Throwable) {
                    // Never surface from shutdown; the next request retries.
                }
            });
        });
    }

    /**
     * A duration option in ms: a number >= 0 ($allowNegative: any number).
     *
     * @param array<string, mixed> $options
     */
    private static function msOption(array $options, string $name, int $default, bool $allowNegative = false): float
    {
        $value = $options[$name] ?? $default;
        if (!\is_int($value) && !\is_float($value)) {
            throw new \InvalidArgumentException("{$name} must be a number of milliseconds");
        }
        if (!$allowNegative && $value < 0) {
            throw new \InvalidArgumentException("{$name} must be >= 0 (milliseconds)");
        }

        return (float) $value;
    }

    private static function stringOrEmpty(mixed $v): string
    {
        return \is_string($v) ? $v : '';
    }

    /**
     * The option, else the env var, else null; an empty string is unset.
     *
     * @param array<string, mixed> $options
     */
    private static function stringOption(array $options, string $name, string $env): ?string
    {
        $value = $options[$name] ?? null;
        if ($value !== null && !\is_string($value)) {
            throw new \InvalidArgumentException("{$name} must be a string");
        }
        if ($value === null || $value === '') {
            $fromEnv = getenv($env);
            $value = \is_string($fromEnv) ? $fromEnv : null;
        }

        return $value === '' ? null : $value;
    }
}
