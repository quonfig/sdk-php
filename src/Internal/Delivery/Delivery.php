<?php

declare(strict_types=1);

namespace Quonfig\Internal\Delivery;

use Psr\Log\LoggerInterface;
use Quonfig\Exception\InitFailed;
use Quonfig\Exception\InitializationTimeout;
use Quonfig\Exception\QuonfigException;
use Quonfig\Internal\Clock;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Store\FailureRecord;
use Quonfig\Internal\Store\SnapshotStore;
use Quonfig\Internal\Store\StoreRecord;

/**
 * Delivery mode on a shared-nothing runtime: obtain a snapshot from the
 * host's shared store, or, on a cold host, run the init loop; refresh a
 * stale snapshot after the response. One class for the request path, the
 * refresher and the CLI (plan sections 1, 3 and 6).
 *
 * Init loop (sdk-go init.go): hedged attempts with backoff 0.5s, 1s, 2s, ...
 * (x[0.8, 1.2], capped at 30s) until initTimeout; initTimeout <= 0 is one
 * attempt run to completion; every leg auth-class decides at once
 * (unauthorized); then onInitFailure: fail throws InitFailed (reason
 * unavailable or unauthorized) or InitializationTimeout (the last attempt
 * hung), continue returns no snapshot, wait keeps retrying with no deadline.
 *
 * Shared state (the store record): a failure record whose nextAttemptAt is
 * in the future makes every process skip the fetch (the negative cache:
 * 5s doubling to 30s, or the auth-failed probe window of 150-300s), and
 * only the process that ran the failing loop logs its ERROR.
 *
 * @internal
 */
final class Delivery
{
    private const BACKOFF_BASE = 0.5;
    private const BACKOFF_MAX = 30.0;
    private const FAILURE_BACKOFF_BASE = 5.0;
    private const FAILURE_BACKOFF_MAX = 30.0;
    private const AUTH_PROBE_MIN = 150.0;
    private const AUTH_PROBE_MAX = 300.0;
    private const WAIT_PROGRESS_EVERY = 30.0;
    private const STALE_WARN_EVERY = 60.0;
    private const LOCK_POLL = 0.02;

    /** @var \Closure(): float uniform in [0, 1) */
    private readonly \Closure $random;

    private bool $saveFailureLogged = false;

    /**
     * @param list<string>          $urls   delivery base URLs, primary first
     * @param (\Closure(): float)|null $random uniform in [0, 1), for jitter
     * @param (\Closure(string): void)|null $onFailover gets each failover
     *                                    counter (telemetry Window::FAILOVER_COUNTERS)
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly SnapshotStore $store,
        private readonly LoggerInterface $logger,
        private readonly array $urls,
        private readonly DeliveryConfig $config,
        private readonly Clock $clock,
        ?\Closure $random = null,
        private readonly ?\Closure $onFailover = null,
    ) {
        $this->random = $random ?? static fn(): float => mt_rand() / (mt_getrandmax() + 1);
    }

    public function store(): SnapshotStore
    {
        return $this->store;
    }

    /**
     * The snapshot to serve this request: the store's, at once, whatever
     * its age; or, on a cold host, the init loop's. Null under continue
     * when no snapshot could be had.
     *
     * @param (\Closure(): void)|null $onCold runs once, before the init
     *                                   loop fetches from cold (the place for
     *                                   once-per-host startup warnings)
     *
     * @throws InitFailed under fail (InitializationTimeout for a timeout)
     */
    public function obtain(?\Closure $onCold = null): ?StoreRecord
    {
        $record = $this->store->load() ?? new StoreRecord();
        if ($record->envelope !== null) {
            $this->warnIfStale($record);

            return $record;
        }

        return $this->coldInit($record, $onCold);
    }

    /** Whether a refresh is due (a stale snapshot, outside any failure window). */
    public function refreshDue(): bool
    {
        return $this->due($this->store->load() ?? new StoreRecord());
    }

    /**
     * Refresh when due, if no other process is refreshing (non-blocking on
     * the lock). Run after the response.
     *
     * @param (\Closure(): void)|null $beforeFetch runs only when this call
     *                                        will fetch (due, lock taken)
     */
    public function refreshIfDue(?\Closure $beforeFetch = null): ?StoreRecord
    {
        if (!$this->refreshDue() || !$this->store->tryLock()) {
            return null;
        }
        try {
            $record = $this->store->load() ?? new StoreRecord();
            if (!$this->due($record)) {
                return null;
            }
            if ($beforeFetch !== null) {
                $beforeFetch();
            }
            $this->warnStaleRefresher($record);

            return $this->refreshCycle($record);
        } finally {
            $this->store->unlock();
        }
    }

    /**
     * Refresh now (failure windows aside), waiting up to lockWait for a
     * refresh another process is running. Returns the store's record after.
     */
    public function refresh(): ?StoreRecord
    {
        $deadline = $this->clock->now() + $this->config->lockWait;
        while (!$this->store->tryLock()) {
            if ($this->clock->now() >= $deadline) {
                return $this->store->load();
            }
            $this->clock->sleep(self::LOCK_POLL);
        }
        try {
            return $this->refreshCycle($this->store->load() ?? new StoreRecord());
        } finally {
            $this->store->unlock();
        }
    }

    /**
     * Mark this host's store as kept fresh by `quonfig refresh`, which runs
     * every $interval seconds: until the heartbeat is 3x that old, requests
     * never fetch (plan section 1, refresher mode).
     */
    public function heartbeat(float $interval): void
    {
        $deadline = $this->clock->now() + $this->config->lockWait;
        while (!$this->store->tryLock()) {
            if ($this->clock->now() >= $deadline) {
                return;
            }
            $this->clock->sleep(self::LOCK_POLL);
        }
        try {
            $record = $this->store->load() ?? new StoreRecord();
            $record->refresherHeartbeatAt = $this->clock->now();
            $record->refresherInterval = $interval;
            $this->persist($record);
        } finally {
            $this->store->unlock();
        }
    }

    /** Whether a refresher keeps this store fresh (its heartbeat is under 3x its interval old). */
    private function refresherAlive(StoreRecord $record): bool
    {
        return $record->refresherHeartbeatAt !== null
            && $record->refresherInterval !== null
            && $this->clock->now() - $record->refresherHeartbeatAt < 3 * $record->refresherInterval;
    }

    private function due(StoreRecord $record): bool
    {
        $now = $this->clock->now();
        if ($record->failure !== null && $record->failure->nextAttemptAt > $now) {
            return false;
        }
        if ($record->envelope !== null && $this->refresherAlive($record)) {
            return false;
        }

        return $record->envelope === null
            || $record->fetchedAt === null
            || $now - $record->fetchedAt >= $this->config->ttl;
    }

    // ------------------------------------------------------------------
    // Cold host
    // ------------------------------------------------------------------

    /**
     * @param (\Closure(): void)|null $onCold
     *
     * @throws InitFailed
     */
    private function coldInit(StoreRecord $record, ?\Closure $onCold): ?StoreRecord
    {
        $mode = $this->config->onInitFailure;
        $failure = $record->failure;
        if ($mode !== 'wait' && $failure !== null && $failure->nextAttemptAt > $this->clock->now()) {
            return $this->remembered($failure);
        }
        if ($mode === 'continue' && $failure !== null) {
            // continue never blocks a request after its first failed init:
            // the retry runs after the response (refreshIfDue).
            $this->logger->debug('[quonfig] no config yet (onInitFailure=continue); retrying after the response');

            return null;
        }

        $waitUntil = $mode === 'wait' ? null : $this->clock->now() + $this->config->lockWait;
        while (!$this->store->tryLock()) {
            $other = $this->store->load();
            if ($other?->envelope !== null) {
                return $other;
            }
            if ($waitUntil !== null && $this->clock->now() >= $waitUntil) {
                return $this->lockTimedOut();
            }
            $this->clock->sleep(self::LOCK_POLL);
        }
        try {
            return $this->initLoop($onCold);
        } finally {
            $this->store->unlock();
        }
    }

    /** @throws InitFailed */
    private function remembered(FailureRecord $failure): null
    {
        $this->logger->debug(\sprintf(
            '[quonfig] init: skipping the fetch, a failure on this host %.1fs ago holds until the next attempt in %.1fs (%s)',
            $this->clock->now() - $failure->lastFailureAt,
            $failure->nextAttemptAt - $this->clock->now(),
            $failure->reason,
        ));
        if ($this->config->onInitFailure === 'continue') {
            return null;
        }

        throw self::initError($failure->reason, $failure->message . ' (remembered: this host\'s last attempt failed; the next one is due in ' . \sprintf('%.1fs', max(0.0, $failure->nextAttemptAt - $this->clock->now())) . ')');
    }

    /** @throws InitFailed */
    private function lockTimedOut(): null
    {
        $msg = \sprintf('quonfig: init failed: initialization timeout: another process on this host is fetching config and none arrived within lockWait (%.1fs)', $this->config->lockWait);
        if ($this->config->onInitFailure === 'continue') {
            $this->logger->error('[quonfig] init: ' . $msg . '. onInitFailure=continue: STARTING ON CODE DEFAULTS. This instance may disagree with the rest of your fleet.');

            return null;
        }
        $this->logger->error('[quonfig] init FAILED: ' . $msg . '. onInitFailure=fail: throwing InitializationTimeout.');

        throw new InitializationTimeout($msg);
    }

    /**
     * The init loop, under the refresh lock.
     *
     * @param (\Closure(): void)|null $onCold
     *
     * @throws InitFailed
     */
    private function initLoop(?\Closure $onCold): ?StoreRecord
    {
        $record = $this->store->load() ?? new StoreRecord();
        if ($record->envelope !== null) {
            return $record; // another process installed while we waited
        }
        if ($onCold !== null) {
            $onCold();
        }
        $mode = $this->config->onInitFailure;
        $timeout = $this->config->initTimeout;
        $start = $this->clock->now();
        $deadline = $timeout > 0 ? $start + $timeout : null;
        $backoff = self::BACKOFF_BASE;
        $attempts = 0;
        $last = null;
        $timedOut = false;
        $failureLogged = false;
        $authLogged = false;
        $lastWaitWarn = 0.0;

        $this->logger->debug(\sprintf('[quonfig] init: fetching config (initTimeout=%s, onInitFailure=%s)', self::seconds($timeout), $mode));

        while (true) {
            if (!$timedOut && $deadline !== null && $this->clock->now() >= $deadline) {
                $timedOut = true;
                $failureLogged = true;
                $lastWaitWarn = $this->clock->now();
                if ($this->onTimeout($record, $last, $start) === 'return') {
                    return null;
                }
            }

            $attemptDeadline = ($timedOut || $mode === 'wait') ? null : $deadline;
            $outcome = $this->cycle($record, $attemptDeadline);
            $record = $outcome->record;
            ++$attempts;

            $envelope = $record->envelope;
            if ($outcome->succeeded && $envelope !== null) {
                if ($record->failure !== null) {
                    $record->failure = null;
                    $this->persist($record);
                }
                if ($failureLogged) {
                    $this->logger->warning(\sprintf(
                        '[quonfig] init recovered: config loaded after %s via %s (version %s). Now serving live config.',
                        self::seconds($this->clock->now() - $start),
                        $record->resolvedFrom,
                        $envelope->meta->version,
                    ));
                }

                return $record;
            }
            $last = $outcome;

            if ($outcome->allAuth(\count($this->urls))) {
                $rejected = \sprintf('SDK key rejected (%d) by %s. Check the key and environment.', $outcome->authStatus(), $this->legsPhrase());
                if ($mode === 'fail') {
                    $this->logger->error("[quonfig] init FAILED: {$rejected} onInitFailure=fail: throwing InitFailed now.");
                    $msg = 'quonfig: init failed: SDK key rejected by every delivery leg. ' . $outcome->legSummary();
                    $this->recordFailure($record, true, 'unauthorized', $msg);

                    throw self::initError('unauthorized', $msg, $outcome);
                }
                if ($mode === 'continue') {
                    $this->logger->error("[quonfig] init FAILED: {$rejected} onInitFailure=continue: STARTING ON CODE DEFAULTS. This instance may disagree with the rest of your fleet. Retrying after the response.");
                    $this->recordFailure($record, true, 'unauthorized', 'quonfig: init failed: SDK key rejected by every delivery leg. ' . $outcome->legSummary());

                    return null;
                }
                if (!$authLogged) {
                    $authLogged = true;
                    $failureLogged = true;
                    $this->logger->error("[quonfig] init: {$rejected} onInitFailure=wait: still blocking startup and retrying.");
                }
            }

            if ($attempts === 1 && $timeout > 0 && !$failureLogged) {
                $failureLogged = true;
                $this->logger->warning(\sprintf('[quonfig] init: config not loaded yet, retrying until initTimeout (%s). %s', self::seconds($timeout), $outcome->legSummary()));
            }

            if (!$timedOut && ($timeout <= 0 || ($deadline !== null && $this->clock->now() >= $deadline))) {
                $timedOut = true;
                $failureLogged = true;
                $lastWaitWarn = $this->clock->now();
                if ($this->onTimeout($record, $last, $start) === 'return') {
                    return null;
                }
            }

            $sleep = $this->jitter($backoff);
            $backoff = min($backoff * 2, self::BACKOFF_MAX);
            if (!$timedOut && $deadline !== null) {
                $sleep = min($sleep, max(0.0, $deadline - $this->clock->now()));
            }
            // An APCu lock has a TTL sized for one fetch; keep it through the
            // wait and the next fetch so no second process starts its own
            // init loop while this one is alive.
            $this->store->extendLock($sleep + 2 * $this->config->hedgeAbort + 3);
            $this->clock->sleep($sleep);

            if ($timedOut && $mode === 'wait' && $this->clock->now() - $lastWaitWarn >= self::WAIT_PROGRESS_EVERY) {
                $lastWaitWarn = $this->clock->now();
                $this->logger->warning(\sprintf('[quonfig] init: still waiting for config (%s elapsed, attempt %d). %s', self::seconds($this->clock->now() - $start), $attempts, $outcome->legSummary()));
            }
        }
    }

    /**
     * Apply onInitFailure at the deadline.
     *
     * @return 'return'|'wait' return: the loop returns no snapshot (continue)
     *
     * @throws InitFailed fail
     */
    private function onTimeout(StoreRecord $record, ?CycleOutcome $last, float $start): string
    {
        $elapsed = self::seconds($this->clock->now() - $start);
        $legs = $last?->legSummary() ?? 'no attempt completed';
        switch ($this->config->onInitFailure) {
            case 'wait':
                $this->logger->warning("[quonfig] init: no config after {$elapsed}. onInitFailure=wait: still blocking startup and retrying indefinitely. {$legs}. Use onInitFailure=fail or continue to bound startup.");

                return 'wait';
            case 'continue':
                $this->logger->error("[quonfig] init: no config after {$elapsed}. onInitFailure=continue: STARTING ON CODE DEFAULTS. This instance may disagree with the rest of your fleet. Retrying after the response.");
                $this->recordFailure($record, false, 'unavailable', "quonfig: init failed: no config after {$elapsed} (delivery unavailable). {$legs}");

                return 'return';
            default:
                $hung = $last === null || $last->hung();
                $msg = $hung
                    ? "quonfig: init failed: initialization timeout: no config after {$elapsed}. {$legs}"
                    : "quonfig: init failed: no config after {$elapsed} (delivery unavailable). {$legs}";
                $this->logger->error("[quonfig] init FAILED: no config after {$elapsed}. {$legs}. onInitFailure=fail: throwing " . ($hung ? 'InitializationTimeout' : 'InitFailed') . '. Options: onInitFailure=wait to keep waiting, onInitFailure=continue to start on code defaults, or raise initTimeout.');
                $reason = $hung ? 'timeout' : 'unavailable';
                $this->recordFailure($record, false, $reason, $msg);

                throw self::initError($reason, $msg, $last);
        }
    }

    // ------------------------------------------------------------------
    // Warm host
    // ------------------------------------------------------------------

    /** One refresh cycle under the lock, then the failure bookkeeping. */
    private function refreshCycle(StoreRecord $record): StoreRecord
    {
        $hadSnapshot = $record->envelope !== null;
        $deadline = $this->config->initTimeout > 0 ? $this->clock->now() + max($this->config->initTimeout, $this->config->hedgeAbort) : null;
        $outcome = $this->cycle($record, $deadline);
        $record = $outcome->record;
        $failure = $record->failure;

        if ($outcome->succeeded) {
            if ($failure?->authFailed === true) {
                $this->logger->info('[quonfig] SDK key accepted again; leaving the auth-failed state and serving live config.');
            } elseif ($failure !== null || !$hadSnapshot) {
                $this->logger->info(\sprintf('[quonfig] config refresh recovered via %s (version %s).', $record->resolvedFrom, $record->envelope?->meta->version ?? ''));
            }
            if ($failure !== null) {
                $record->failure = null;
                $this->persist($record);
            }

            return $record;
        }

        $legs = $outcome->legSummary();
        $serving = $hadSnapshot ? 'serving the last config' : 'still no config (onInitFailure=continue: code defaults)';
        if ($outcome->primaryAuth()) {
            if ($failure?->authFailed !== true) {
                $this->logger->error(\sprintf(
                    '[quonfig] SDK key rejected (%d) by %s; %s and probing every %d-%ds. Check the key and environment. %s',
                    $outcome->authStatus(),
                    Urls::host($this->urls[0]),
                    $serving,
                    (int) self::AUTH_PROBE_MIN,
                    (int) self::AUTH_PROBE_MAX,
                    $legs,
                ));
            } else {
                $this->logger->debug("[quonfig] auth-failed probe rejected again; {$serving}. {$legs}");
            }
            $this->recordFailure($record, true, 'unauthorized', 'quonfig: SDK key rejected by the primary delivery leg. ' . $legs);
        } else {
            if ($failure === null || $failure->authFailed) {
                $this->logger->warning("[quonfig] config refresh failed; {$serving}. {$legs}");
            } else {
                $this->logger->debug("[quonfig] config refresh failed again; {$serving}. {$legs}");
            }
            $this->recordFailure($record, false, $outcome->hung() ? 'timeout' : 'unavailable', 'quonfig: config refresh failed. ' . $legs);
        }

        return $record;
    }

    /** One WARN when requests take refreshing back from a refresher that stopped. */
    private function warnStaleRefresher(StoreRecord $record): void
    {
        $hb = $record->refresherHeartbeatAt;
        if ($hb === null || ($record->refresherStaleWarnedAt !== null && $record->refresherStaleWarnedAt >= $hb)) {
            return;
        }
        $record->refresherStaleWarnedAt = $this->clock->now();
        $this->persist($record);
        $this->logger->warning(\sprintf(
            '[quonfig] `quonfig refresh` last ran %s ago (it said every %s); requests are refreshing config themselves until it runs again. Check its cron job or loop.',
            self::seconds($this->clock->now() - $hb),
            self::seconds((float) $record->refresherInterval),
        ));
    }

    private function warnIfStale(StoreRecord $record): void
    {
        if (!$this->staleWarnDue($record) || !$this->store->tryLock()) {
            return;
        }
        try {
            $record = $this->store->load() ?? $record;
            if (!$this->staleWarnDue($record)) {
                return;
            }
            $now = $this->clock->now();
            $age = $now - (float) ($record->lastSuccessfulRefresh ?? $record->fetchedAt);
            $record->staleWarnedAt = $now;
            $this->persist($record);
            $why = $record->failure === null ? 'no refresh has succeeded since' : 'refreshes are failing: ' . $record->failure->message;
            $this->logger->warning(\sprintf(
                '[quonfig] config is stale: last successful refresh %s ago (staleWarnAfter %s); serving it anyway. %s',
                self::seconds($age),
                self::seconds($this->config->staleWarnAfter),
                $why,
            ));
        } finally {
            $this->store->unlock();
        }
    }

    private function staleWarnDue(StoreRecord $record): bool
    {
        $last = $record->lastSuccessfulRefresh ?? $record->fetchedAt;
        $now = $this->clock->now();

        return $last !== null
            && $now - $last >= $this->config->staleWarnAfter
            && ($record->staleWarnedAt === null || $now - $record->staleWarnedAt >= self::STALE_WARN_EVERY);
    }

    // ------------------------------------------------------------------
    // The fetch cycle and the generation guard
    // ------------------------------------------------------------------

    /**
     * One hedged fetch; each leg's 200 goes through the generation guard
     * (sdk-go quonfig.go fetchCycle/shouldInstall) and the store is written
     * as legs arrive, so a late newer leg heals forward. Callers hold the
     * lock.
     */
    private function cycle(StoreRecord $record, ?float $deadline): CycleOutcome
    {
        $outcome = new CycleOutcome($record);
        $etags = [];
        foreach ($this->urls as $url) {
            // A cold store sends no If-None-Match: a 304 would give it nothing.
            $etags[] = $record->envelope !== null ? ($record->etags[Urls::redact($url)] ?? null) : null;
        }

        $this->transport->fetch(
            $this->urls,
            $etags,
            $this->config->hedgeDelay,
            $this->config->hedgeAbort,
            $deadline,
            function (LegResult $leg) use ($outcome): void {
                $outcome->legs[] = $leg;
                if (!$leg->ok()) {
                    return;
                }
                $record = $outcome->record;
                $now = $this->clock->now();
                $outcome->succeeded = true;
                $record->fetchedAt = $now;
                $record->lastSuccessfulRefresh = $now;
                $envelope = $leg->envelope;
                if ($leg->notModified || $envelope === null) {
                    // 304: the held config is current; nothing to install.
                    $this->persist($record);

                    return;
                }
                $generation = $envelope->meta->generation;
                if ($this->shouldInstall($record, $envelope)) {
                    $record->envelope = $envelope;
                    if ($generation > 0) {
                        $record->generation = $generation;
                    }
                    ++$record->installCount;
                    $record->resolvedFrom = $leg->index === 0 ? 'primary' : 'secondary';
                    $this->failover($leg->index === 0 ? 'resolvedFromPrimary' : 'resolvedFromSecondary');
                    if ($leg->etag !== null) {
                        $record->etags[Urls::redact($leg->url)] = $leg->etag;
                    }
                    $outcome->installed = true;
                } elseif ($generation > 0 && $generation < $record->generation) {
                    // Strictly older: a leg trying to move the host back
                    // (an equal generation is a routine no-op, not counted).
                    $this->failover('guardRejected');
                } elseif ($generation > 0 && $generation === $record->generation && $leg->etag !== null) {
                    // An equal generation is a no-op that keeps its ETag. A
                    // strictly older or gen<=0 payload leaves the previous
                    // ETag in place (rollback), so a repaired same-sha
                    // response is not stuck behind 304s.
                    $record->etags[Urls::redact($leg->url)] = $leg->etag;
                }
                $this->persist($record);
            },
        );

        foreach ($outcome->legs as $leg) {
            if ($leg->index > 0) {
                $this->failover('hedgeFired');
                break;
            }
        }

        return $outcome;
    }

    private function failover(string $counter): void
    {
        if ($this->onFailover !== null) {
            try {
                ($this->onFailover)($counter);
            } catch (\Throwable) {
                // Telemetry never breaks delivery.
            }
        }
    }

    private function shouldInstall(StoreRecord $record, ConfigEnvelope $envelope): bool
    {
        if ($record->envelope === null) {
            return true;
        }
        $generation = $envelope->meta->generation;
        if ($generation <= 0) {
            return $record->generation === 0;
        }

        return $generation > $record->generation;
    }

    private function recordFailure(StoreRecord $record, bool $authFailed, string $reason, string $message): void
    {
        $now = $this->clock->now();
        $attempt = ($record->failure->attempt ?? 0) + 1;
        $window = $authFailed
            ? self::AUTH_PROBE_MIN + (self::AUTH_PROBE_MAX - self::AUTH_PROBE_MIN) * ($this->random)()
            : $this->jitter(min(self::FAILURE_BACKOFF_MAX, self::FAILURE_BACKOFF_BASE * 2 ** ($attempt - 1)));
        $record->failure = new FailureRecord($now, $now + $window, $attempt, $authFailed, $reason, $message, $now);
        $this->persist($record);
    }

    private function persist(StoreRecord $record): void
    {
        try {
            $this->store->save($record);
        } catch (\Throwable $e) {
            if (!$this->saveFailureLogged) {
                $this->saveFailureLogged = true;
                $this->logger->error(\sprintf('[quonfig] could not write the snapshot store (%s): %s', $this->store->describe(), $e->getMessage()));
            }
        }
    }

    private function jitter(float $seconds): float
    {
        return $seconds * (0.8 + 0.4 * ($this->random)());
    }

    private function legsPhrase(): string
    {
        return match (\count($this->urls)) {
            1 => 'primary',
            2 => 'primary and secondary',
            default => 'all ' . \count($this->urls) . ' delivery legs',
        };
    }

    private static function seconds(float $s): string
    {
        return \sprintf('%.1fs', $s);
    }

    private static function initError(string $reason, string $message, ?CycleOutcome $outcome = null): InitFailed
    {
        $last = $outcome?->lastError();
        $previous = $last !== null ? new QuonfigException($last) : null;

        return $reason === 'timeout'
            ? new InitializationTimeout($message, $previous)
            : new InitFailed($message, $reason, $previous);
    }
}
