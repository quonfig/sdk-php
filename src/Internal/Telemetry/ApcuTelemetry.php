<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

use Psr\Log\LoggerInterface;
use Quonfig\Internal\AfterResponse;
use Quonfig\Internal\Clock;

/**
 * Telemetry on PHP-FPM with APCu (plan D10, T2). A request records into its
 * own window in process memory, with no APCu traffic on the evaluation
 * path. At request shutdown it appends that window to a ring of slots in
 * APCu: one counter increment and one store, never a lock, so requests do
 * not wait on each other however many workers finish at once.
 *
 * Folding the slots into the shared window (compaction) and sending it are
 * done by one process at a time, under a non-blocking lock: every
 * COMPACT_EVERY requests, and when the shared window is 60s old, when it is
 * also sent. Request shutdown does both in the SDK's post-response phase
 * (Internal\AfterResponse), after fastcgi_finish_request() and after a
 * due config refresh, so no user waits for them and the refresh's failover
 * counters are in the window. This class never ends a response itself. The transport state (retained batches, resend floor,
 * disabled) lives in APCu too, so the requests that take turns sending
 * share one policy. One POST per FPM master per minute; instanceHash is
 * stable per store.
 *
 * A slot whose writer had taken its number but not yet stored it is
 * looked for again at each compaction, for up to 10s. Known undercount (documented): windows
 * are lost when APCu is wiped (a deploy, an FPM reload, a full-cache
 * expunge), or when requests outrun compaction by more than RING slots.
 *
 * A process whose window is 60s old appends, compacts and sends from the
 * record path, inline (no response is ended): a FrankenPHP worker, whose
 * shutdown runs only when the worker exits, the way the in-process
 * aggregator sends from the record path; or a request over 60s long.
 *
 * Every telemetry key has a TTL (a few intervals; small counters aside),
 * so telemetry never fills APCu enough to expunge the config snapshot.
 *
 * @internal
 */
final class ApcuTelemetry extends Telemetry
{
    /**
     * Slots in the ring: how far requests may run ahead of compaction (4s
     * at 4000 requests/s, should the compacting process be descheduled).
     * Slots are deleted once compacted, so this bounds the worst case
     * (about 0.5 KB a slot, 8 MB in all), not the usual footprint.
     */
    public const RING = 16384;

    /**
     * Compact once this many slots are pending (else only when the window
     * is due). Each compaction rewrites the shared window, up to a few MB
     * with 10k example contexts, so it is kept rare: frequent rewrites churn
     * and fragment APCu, and a full APCu expunges everything, the config
     * snapshot included.
     */
    public const COMPACT_EVERY = 1024;

    private const LOCK_TTL = 30;
    private const SLOT_TTL = 3600;

    /** The TTL of the shared window, transport state, late list and window clock (10 intervals at least). */
    private const STATE_TTL = 600;

    /** How long a 401/403/404 keeps this host's telemetry off before it is tried again. */
    private const DISABLED_TTL = 3600;
    private const MAX_LATE = 1024;

    /** How long a numbered slot may stay unstored before it counts as lost. */
    private const LATE_GRACE = 10.0;

    private bool $closed = false;

    private bool $sharedDisabled;

    private float $localOpenedAt;

    private readonly int $stateTtl;

    public function __construct(
        private readonly string $storeId,
        Poster $poster,
        string $url,
        LoggerInterface $logger,
        Clock $clock,
        bool $collectSummaries,
        string $contextMode,
        float $interval = self::SYNC_INTERVAL,
    ) {
        parent::__construct($poster, $url, $logger, $clock, $collectSummaries, $contextMode, $interval);
        $this->stateTtl = max(self::STATE_TTL, (int) ceil(10 * $interval));
        $this->localOpenedAt = $clock->now();
        // Read once per client (once per request): never on the
        // evaluation path.
        $this->sharedDisabled = apcu_fetch($this->key('disabled')) === true;
    }

    private function key(string $suffix): string
    {
        return 'quonfig:v1:tel:' . $this->storeId . ':' . $suffix;
    }

    /** Stable per store: the first process to ask creates it. */
    public function instanceHash(): string
    {
        $key = $this->key('instance');
        $hash = apcu_fetch($key, $ok);
        if ($ok && \is_string($hash)) {
            return $hash;
        }
        apcu_add($key, self::newInstanceHash(), 0);
        $hash = apcu_fetch($key, $ok);

        return $ok && \is_string($hash) ? $hash : self::newInstanceHash();
    }

    protected function disabled(): bool
    {
        return $this->closed || $this->sharedDisabled;
    }

    protected function recorded(): void
    {
        $this->scheduleClose();
        if ($this->clock->now() - $this->localOpenedAt >= $this->interval) {
            // Inline, never ending the response (see the class docblock).
            $this->append();
            $this->afterResponse(false);
        }
    }

    /**
     * Append this process's window to the ring (the part a request waits
     * for). Returns false when APCu refused the slot.
     */
    public function append(): bool
    {
        $local = $this->window;
        $this->window = new Window();
        $this->localOpenedAt = $this->clock->now();
        if ($local->isEmpty()) {
            return true;
        }
        $local->seen = []; // the rate limit is the shared window's
        $seq = $this->key('seq');
        $n = self::int(apcu_inc($seq, 1, $ok));
        if (!$ok || $n === null) {
            apcu_add($seq, 0, 0);
            $n = self::int(apcu_inc($seq, 1, $ok));
        }
        if (!$ok || $n === null) {
            return false;
        }
        $stored = apcu_store($this->slotKey($n), serialize([$n, $local]), self::SLOT_TTL);
        apcu_add($this->key('opened'), $this->clock->now(), $this->stateTtl);

        return $stored;
    }

    /**
     * Compact, and send when the shared window is $interval old (or now,
     * $force), unless another process is doing it. Compacts only when
     * COMPACT_EVERY slots are pending or the window is due. Runs inline:
     * it never ends the response (request shutdown calls it from the
     * post-response phase, Internal\AfterResponse).
     */
    public function afterResponse(bool $force): void
    {
        $opened = apcu_fetch($this->key('opened'), $ok);
        $sendDue = $force || ($ok && (\is_float($opened) || \is_int($opened)) && $this->clock->now() - (float) $opened >= $this->interval);
        if (!$sendDue) {
            $seq = apcu_fetch($this->key('seq'));
            $consumed = apcu_fetch($this->key('consumed'));
            $pending = (\is_int($seq) ? $seq : 0) - (\is_int($consumed) ? $consumed : 0);
            if ($pending > -1 && $pending < self::COMPACT_EVERY) {
                return;
            }
        }
        if (!$this->lock($force ? 1.0 : 0.0)) {
            return; // another process is compacting or sending
        }
        try {
            $c = $this->compact();
            if ($sendDue) {
                $this->send($c->shared);
            }
            $saved = apcu_store($this->key('window'), serialize($c->shared), $this->stateTtl);
            if (!$saved && !$sendDue) {
                // Nothing is committed: the slots stay and the next
                // compaction merges them again.
                $this->logger->debug('[quonfig] Telemetry: APCu refused the shared window; will retry');

                return;
            }
            if (!$saved && !$c->shared->isEmpty()) {
                // Sent what could be sent; what the transport held back
                // for its resend floor is gone with the window.
                $c->lost += $c->merged === [] ? 1 : \count($c->merged);
                $this->logger->debug('[quonfig] Telemetry: APCu refused the shared window after a send; its unsent remainder is lost');
            }
            $this->commit($c);
        } catch (\Throwable $e) {
            $this->logger->debug('[quonfig] Telemetry send failed: ' . $e->getMessage());
        } finally {
            apcu_delete($this->key('lock'));
        }
    }

    /** Fold the pending slots into a copy of the shared window (under the lock); commit() records it. */
    private function compact(): Compaction
    {
        $now = $this->clock->now();
        $shared = $this->loadWindow() ?? new Window();
        $seq = apcu_fetch($this->key('seq'));
        $seq = \is_int($seq) ? $seq : 0;
        $consumed = apcu_fetch($this->key('consumed'));
        $consumed = \is_int($consumed) && $consumed <= $seq ? $consumed : 0; // a wiped counter restarts at 0
        $late = apcu_fetch($this->key('late'));
        $late = \is_array($late) ? $late : [];

        $from = max($consumed + 1, $seq - self::RING + 1);
        $lost = $from - $consumed - 1;
        $indexes = array_keys($late);
        for ($i = $from; $i <= $seq; ++$i) {
            $indexes[] = $i;
        }
        $stillLate = [];
        $merged = [];
        foreach ($indexes as $i) {
            if (!\is_int($i)) {
                continue;
            }
            $data = apcu_fetch($this->slotKey($i), $ok);
            $slot = $ok && \is_string($data) ? @unserialize($data, ['allowed_classes' => [Window::class]]) : null;
            [$n, $window] = \is_array($slot) ? [self::int($slot[0] ?? null), $slot[1] ?? null] : [null, null];
            if ($n === $i && $window instanceof Window) {
                $shared->merge($window, $now);
                $merged[] = $i;
            } elseif ($n !== null && $n > $i) {
                ++$lost; // overwritten: requests outran compaction by RING
            } else {
                // Numbered but not stored yet (its writer was descheduled
                // between the two calls): look again until LATE_GRACE.
                $since = $late[$i] ?? $now;
                if ($now - (\is_float($since) ? $since : $now) < self::LATE_GRACE) {
                    $stillLate[$i] = \is_float($since) ? $since : $now;
                } else {
                    ++$lost;
                }
            }
        }
        if (\count($stillLate) > self::MAX_LATE) {
            $lost += \count($stillLate) - self::MAX_LATE;
            $stillLate = \array_slice($stillLate, -self::MAX_LATE, null, true);
        }
        return new Compaction($shared, $merged, $seq, $stillLate, $lost);
    }

    /**
     * Record a compaction once the shared window holding it is stored:
     * delete the merged slots and advance the consumed mark. Until then a
     * failure leaves every slot in place for the next compaction.
     */
    private function commit(Compaction $c): void
    {
        foreach ($c->merged as $i) {
            apcu_delete($this->slotKey($i));
        }
        apcu_store($this->key('consumed'), $c->seq, 0);
        apcu_store($this->key('late'), $c->late, $this->stateTtl);
        if ($c->lost > 0) {
            apcu_inc($this->key('lost'), $c->lost, $ok);
            if (!$ok) {
                apcu_add($this->key('lost'), $c->lost, 0);
            }
            $this->logger->debug(\sprintf('[quonfig] Telemetry: %d request windows were lost', $c->lost));
        }
    }

    /** Send $shared through the shared transport state; drains it (keeping the example rate limit). */
    private function send(Window $shared): void
    {
        apcu_delete($this->key('opened'));
        $queue = $this->loadQueue();
        $queue->tick(function () use ($shared): ?string {
            $events = $shared->drainEvents($this->clock->now());

            return $events === [] ? null : self::payload($this->instanceHash(), $events);
        }, $this->poster, $this->url, $this->logger, $this->clock->now());
        if (!$shared->isEmpty()) {
            // The resend floor or Retry-After holds: keep aggregating and
            // wait a full interval before the next check.
            apcu_add($this->key('opened'), $this->clock->now(), $this->stateTtl);
        }
        apcu_store($this->key('transport'), serialize($queue), $this->stateTtl);
        if ($queue->disabled) {
            apcu_store($this->key('disabled'), true, self::DISABLED_TTL);
            $shared->drainEvents($this->clock->now());
        }
    }

    /** Windows lost on this host so far (for the bench and doctor). */
    public function lostWindows(): int
    {
        $lost = apcu_fetch($this->key('lost'));

        return \is_int($lost) ? $lost : 0;
    }

    /**
     * Append and send the shared window now, inline (an explicit flush;
     * it does not end the response).
     */
    public function flush(): void
    {
        if ($this->closed) {
            return;
        }
        $this->append();
        $this->afterResponse(true);
    }

    /**
     * Request shutdown (the post-response phase): append, then compact or
     * send when due.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            $this->append();
            $this->afterResponse(false);
        } catch (\Throwable $e) {
            $this->logger->debug('[quonfig] Telemetry merge failed: ' . $e->getMessage());
        }
    }

    /**
     * Freed before shutdown (a client in a function scope, a container
     * replacing it): append only, cheap and inline, and leave compaction
     * to the post-response phase.
     */
    public function __destruct()
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->window->isEmpty()) {
            return;
        }
        try {
            $this->append();
        } catch (\Throwable) {
            return;
        }
        $storeId = $this->storeId;
        $poster = $this->poster;
        $url = $this->url;
        $logger = $this->logger;
        $clock = $this->clock;
        $interval = $this->interval;
        AfterResponse::final('telemetry-compact:' . $storeId, static function () use ($storeId, $poster, $url, $logger, $clock, $interval): void {
            (new self($storeId, $poster, $url, $logger, $clock, false, self::MODE_NONE, $interval))->afterResponse(false);
        });
    }

    private static function int(mixed $v): ?int
    {
        return \is_int($v) ? $v : null;
    }

    private function slotKey(int $n): string
    {
        return $this->key('slot:' . ($n % self::RING));
    }

    private function loadWindow(): ?Window
    {
        $data = apcu_fetch($this->key('window'), $ok);
        if (!$ok || !\is_string($data)) {
            return null;
        }
        $w = @unserialize($data, ['allowed_classes' => [Window::class]]);

        return $w instanceof Window ? $w : null;
    }

    private function loadQueue(): TransportQueue
    {
        $data = apcu_fetch($this->key('transport'), $ok);
        if ($ok && \is_string($data)) {
            $q = @unserialize($data, ['allowed_classes' => [TransportQueue::class]]);
            if ($q instanceof TransportQueue) {
                return $q;
            }
        }

        return new TransportQueue();
    }

    private function lock(float $wait): bool
    {
        $deadline = microtime(true) + $wait;
        while (!apcu_add($this->key('lock'), getmypid(), self::LOCK_TTL)) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(1000);
        }

        return true;
    }
}
