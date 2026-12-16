<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

use Psr\Log\LoggerInterface;
use Quonfig\Internal\Clock;

/**
 * Telemetry on PHP-FPM with APCu (plan D10, T2). A request records into its
 * own window in process memory and merges it into one shared window in
 * APCu once, at request shutdown, under a short lock: no APCu traffic on
 * the evaluation path. The first request to finish after the shared window
 * is 60s old takes the send lock and POSTs it after
 * fastcgi_finish_request(), so no user waits for it. The transport state
 * (retained batches, resend floor, disabled) lives in APCu too, so the
 * requests that take turns sending share one policy. One POST per FPM
 * master per minute; instanceHash is stable per store.
 *
 * Long-lived processes on this path (a FrankenPHP worker) also merge from
 * the record path once their own window is 60s old.
 *
 * Known undercount (documented): a window is lost when APCu is wiped (a
 * deploy, an FPM reload, a full-cache expunge), and a request whose merge
 * cannot get the lock within 50ms drops its window.
 *
 * @internal
 */
final class ApcuTelemetry extends Telemetry
{
    private const MERGE_LOCK_TTL = 2;
    private const MERGE_LOCK_WAIT = 0.05;
    private const SEND_LOCK_TTL = 30;
    private const STATE_TTL = 86400;

    private bool $shutdownRegistered = false;

    private bool $closed = false;

    private bool $sharedDisabled;

    private float $localOpenedAt;

    /** Windows dropped because the merge lock was busy (for tests and the bench). */
    public int $droppedMerges = 0;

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
        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            $weak = \WeakReference::create($this);
            register_shutdown_function(static function () use ($weak): void {
                $weak->get()?->close();
            });
        }
        if ($this->clock->now() - $this->localOpenedAt >= $this->interval) {
            $this->mergeLocal();
            $this->sendIfDue(false);
        }
    }

    /**
     * Fold this process's window into the shared one. Returns false when
     * the lock stayed busy (the window is then dropped).
     */
    public function mergeLocal(): bool
    {
        $local = $this->window;
        $this->window = new Window();
        $this->localOpenedAt = $this->clock->now();
        if ($local->isEmpty()) {
            return true;
        }
        if (!$this->lock('merge-lock', self::MERGE_LOCK_TTL, self::MERGE_LOCK_WAIT)) {
            ++$this->droppedMerges;
            $this->logger->debug('[quonfig] Telemetry: the shared window was busy; this request\'s counts were dropped');

            return false;
        }
        try {
            $now = $this->clock->now();
            $shared = $this->loadWindow() ?? new Window();
            $shared->merge($local, $now);
            apcu_store($this->key('window'), serialize($shared), self::STATE_TTL);
            apcu_add($this->key('opened'), $now, self::STATE_TTL);
        } finally {
            apcu_delete($this->key('merge-lock'));
        }

        return true;
    }

    /**
     * Send the shared window when it is $interval old (or now, $force),
     * unless another process is sending. The caller has merged first.
     */
    public function sendIfDue(bool $force): void
    {
        $opened = apcu_fetch($this->key('opened'), $ok);
        if (!$ok || !\is_float($opened) && !\is_int($opened)) {
            return; // nothing merged yet
        }
        if (!$force && $this->clock->now() - (float) $opened < $this->interval) {
            return;
        }
        if (!apcu_add($this->key('send-lock'), getmypid(), self::SEND_LOCK_TTL)) {
            return; // another process is sending
        }
        try {
            if (\function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            $queue = $this->loadQueue();
            $taken = null;
            $queue->tick(function () use (&$taken): ?string {
                $taken = $this->takeShared();
                $events = $taken?->drainEvents($this->clock->now()) ?? [];

                return $events === [] ? null : self::payload($this->instanceHash(), $events);
            }, $this->poster, $this->url, $this->logger, $this->clock->now());
            if ($taken === null && !$queue->sendAllowed($this->clock->now())) {
                // The resend floor or Retry-After holds: the shared window
                // keeps aggregating; restart its clock so the next check
                // waits a full interval.
                apcu_store($this->key('opened'), $this->clock->now(), self::STATE_TTL);
            }
            apcu_store($this->key('transport'), serialize($queue), self::STATE_TTL);
            if ($queue->disabled) {
                apcu_store($this->key('disabled'), true, self::STATE_TTL);
                $this->takeShared();
            }
        } catch (\Throwable $e) {
            $this->logger->debug('[quonfig] Telemetry send failed: ' . $e->getMessage());
        } finally {
            apcu_delete($this->key('send-lock'));
        }
    }

    /** Remove and return the shared window (under the merge lock). */
    private function takeShared(): ?Window
    {
        if (!$this->lock('merge-lock', self::MERGE_LOCK_TTL, 1.0)) {
            return null;
        }
        try {
            $window = $this->loadWindow();
            apcu_delete($this->key('window'));
            apcu_delete($this->key('opened'));
            if ($window !== null) {
                // Keep the example rate limit across windows.
                $seen = new Window();
                $seen->seen = $window->seen;
                apcu_store($this->key('window'), serialize($seen), self::STATE_TTL);
            }

            return $window;
        } finally {
            apcu_delete($this->key('merge-lock'));
        }
    }

    public function flush(): void
    {
        if ($this->closed) {
            return;
        }
        $this->mergeLocal();
        $this->sendIfDue(true);
    }

    /** Request shutdown: merge, and send if the shared window is due. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            $this->mergeLocal();
            $this->sendIfDue(false);
        } catch (\Throwable $e) {
            $this->logger->debug('[quonfig] Telemetry merge failed: ' . $e->getMessage());
        }
    }

    public function __destruct()
    {
        $this->close();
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

    private function lock(string $name, int $ttl, float $wait): bool
    {
        $deadline = microtime(true) + $wait;
        $key = $this->key($name);
        while (!apcu_add($key, 1, $ttl)) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(100);
        }

        return true;
    }
}
