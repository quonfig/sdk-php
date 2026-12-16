<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

use Psr\Log\LoggerInterface;

/**
 * The telemetry transport policy (qfg-y8je.6, P1-P10; a port of sdk-go
 * internal/telemetry/transport_queue.go and the Submitter's tick/drain):
 *
 *   - failed batches are retained byte-for-byte, at most 5 batches / 2 MiB,
 *     each for at most 5 minutes (drop oldest); a batch over the byte cap
 *     is sent once and never retained;
 *   - after a failure, no send for 30s, or until Retry-After (capped at
 *     10 minutes) if that is later;
 *   - 2xx ok; 401/403/404 turn telemetry off (one ERROR); 408/429/5xx are
 *     retried; any other status drops the batch (ERROR at most every 10
 *     minutes);
 *   - data loss logs one WARN per outage, then DEBUG with a WARN summary
 *     every 10 minutes; recovery logs one INFO.
 *
 * Plain public state, so the APCu sender (T2) can keep it in shared memory
 * between the requests that take turns sending.
 *
 * @internal
 */
final class TransportQueue
{
    public const MAX_RETAINED_BATCHES = 5;
    public const MAX_RETAINED_BYTES = 2 * 1024 * 1024;
    public const MAX_RETAINED_AGE = 300.0;
    public const RESEND_FLOOR = 30.0;
    public const RETRY_AFTER_CAP = 600.0;
    public const DROP_WARN_INTERVAL = 600.0;
    public const TIMEOUT = 15.0;
    public const SHUTDOWN_FLUSH_DEADLINE = 5.0;

    /**
     * The whole-tick budget of a send from the evaluation path (a CLI or
     * worker process, or a request over 60s on APCu): a user may be
     * waiting on that evaluation, so a slow or unreachable endpoint costs
     * it at most this, once a minute, never one 15s timeout per retained
     * batch. What is not sent in time stays retained.
     */
    public const INLINE_BUDGET = 2.0;

    /**
     * The whole-tick budget of a send under the APCu compaction lock, kept
     * well under that lock's 30s TTL so the lock never expires mid-send.
     */
    public const LOCKED_BUDGET = 20.0;

    /** @var list<array{body: string, createdAt: float, oversize: bool}> oldest first */
    public array $queue = [];

    public float $lastFailureAt = 0.0;

    public float $retryAfterUntil = 0.0;

    public bool $disabled = false;

    public int $failuresSinceSuccess = 0;

    public float $firstFailureAt = 0.0;

    public string $lastResult = '';

    public float $lastDropWarnAt = 0.0;

    public int $dropsSinceWarn = 0;

    public int $dropsThisOutage = 0;

    public float $lastRejectErrorAt = 0.0;

    public int $rejectsSinceError = 0;

    /**
     * One tick: expire aged batches; if the resend floor and Retry-After
     * allow it, append the live window ($serialize returns its body, or
     * null when empty) and drain oldest first, stopping at the first
     * failure. When sending is not allowed yet, $serialize is not called,
     * so the live window keeps aggregating.
     *
     * $budget bounds the whole drain in wall-clock seconds (null: no bound
     * beyond $timeout per POST): no POST is given longer than what is left
     * of it, and once it is spent the rest stays retained for the next tick
     * (that is not a failure, so no resend floor).
     *
     * @param \Closure(): ?string $serialize
     */
    public function tick(\Closure $serialize, Poster $poster, string $url, LoggerInterface $logger, float $now, float $timeout = self::TIMEOUT, ?float $budget = null): void
    {
        if ($this->disabled) {
            return;
        }
        $this->expire($logger, $now);
        if (!$this->sendAllowed($now)) {
            return;
        }
        $body = $serialize();
        if ($body !== null) {
            $this->append($body, $logger, $now);
        }
        $this->drain($poster, $url, $logger, $now, $timeout, $budget === null ? null : microtime(true) + $budget);
    }

    /**
     * The shutdown flush (P8): one POST of the live window bounded by the
     * shutdown deadline. Never retains; the retained queue is abandoned.
     */
    public function sendFinal(string $body, Poster $poster, string $url, LoggerInterface $logger, float $timeout = self::TIMEOUT): void
    {
        if ($this->disabled) {
            return;
        }
        [$status, , $detail] = $poster->post($url, $body, min(self::SHUTDOWN_FLUSH_DEADLINE, $timeout));
        $class = self::classify($status);
        if ($class === 'auth') {
            $this->disable($status, $url, $logger);

            return;
        }
        if ($class !== 'ok') {
            $logger->debug(\sprintf(
                '[quonfig] Telemetry final flush at shutdown failed (%s); %d bytes dropped, %d retained batch(es) abandoned',
                $status === 0 ? $detail : (string) $status,
                \strlen($body),
                \count($this->queue),
            ));
        }
    }

    public function sendAllowed(float $now): bool
    {
        if ($this->lastFailureAt > 0 && $now < $this->lastFailureAt + self::RESEND_FLOOR) {
            return false;
        }

        return $now >= $this->retryAfterUntil;
    }

    /** @return 'ok'|'auth'|'retryable'|'rejected' */
    public static function classify(int $status): string
    {
        return match (true) {
            $status >= 200 && $status < 300 => 'ok',
            $status === 401 || $status === 403 || $status === 404 => 'auth',
            $status === 0 || $status === 408 || $status === 429 || ($status >= 500 && $status < 600) => 'retryable',
            default => 'rejected',
        };
    }

    /**
     * Retry-After as seconds to wait: delta-seconds or an HTTP-date (a
     * past date is 0), capped at 10 minutes; null when absent or unparseable.
     */
    public static function parseRetryAfter(string $header, float $now): ?float
    {
        $v = trim($header);
        if ($v === '') {
            return null;
        }
        if (ctype_digit($v)) {
            return \strlen($v) > 6 ? self::RETRY_AFTER_CAP : min((float) $v, self::RETRY_AFTER_CAP);
        }
        $at = strtotime($v);
        if ($at === false) {
            return null;
        }

        return min(max(0.0, $at - $now), self::RETRY_AFTER_CAP);
    }

    private function expire(LoggerInterface $logger, float $now): void
    {
        while ($this->queue !== [] && $now - $this->queue[0]['createdAt'] > self::MAX_RETAINED_AGE) {
            array_shift($this->queue);
            $this->recordDrop(\sprintf('batch older than %d min', (int) round(self::MAX_RETAINED_AGE / 60)), $logger, $now);
        }
    }

    private function append(string $body, LoggerInterface $logger, float $now): void
    {
        $this->queue[] = ['body' => $body, 'createdAt' => $now, 'oversize' => \strlen($body) > self::MAX_RETAINED_BYTES];
        [$count, $bytes] = $this->retained();
        while ($count > self::MAX_RETAINED_BATCHES || $bytes > self::MAX_RETAINED_BYTES) {
            $evict = null;
            foreach ($this->queue as $i => $b) {
                if (!$b['oversize']) {
                    $evict = $i;
                    break;
                }
            }
            if ($evict === null) {
                break;
            }
            $bytes -= \strlen($this->queue[$evict]['body']);
            --$count;
            array_splice($this->queue, $evict, 1);
            $this->recordDrop('retained queue full', $logger, $now);
        }
    }

    /** @return array{int, int} retained batches and bytes, oversize ones not counted */
    private function retained(): array
    {
        $count = 0;
        $bytes = 0;
        foreach ($this->queue as $b) {
            if (!$b['oversize']) {
                ++$count;
                $bytes += \strlen($b['body']);
            }
        }

        return [$count, $bytes];
    }

    private function bytes(): int
    {
        return array_sum(array_map(static fn(array $b): int => \strlen($b['body']), $this->queue));
    }

    private function drain(Poster $poster, string $url, LoggerInterface $logger, float $now, float $timeout, ?float $deadline): void
    {
        try {
            while (!$this->disabled && $this->queue !== []) {
                $postTimeout = $timeout;
                if ($deadline !== null) {
                    $left = $deadline - microtime(true);
                    if ($left < 0.05) {
                        return; // budget spent: the rest waits for the next tick
                    }
                    $postTimeout = min($timeout, $left);
                }
                $batch = $this->queue[0];
                [$status, $retryAfter, $detail] = $poster->post($url, $batch['body'], $postTimeout);
                switch (self::classify($status)) {
                    case 'ok':
                        array_shift($this->queue);
                        $this->onSuccess($logger, $now);
                        break;
                    case 'retryable':
                        $this->onRetryableFailure($status === 0 ? $detail : (string) $status, $retryAfter, $logger, $now);

                        return;
                    case 'auth':
                        $this->disable($status, $url, $logger);

                        return;
                    default:
                        array_shift($this->queue);
                        $this->onRejected($status, \strlen($batch['body']), $detail, $logger, $now);
                }
            }
        } finally {
            // Oversize batches are never carried across ticks.
            for ($i = \count($this->queue) - 1; $i >= 0; --$i) {
                if ($this->queue[$i]['oversize']) {
                    array_splice($this->queue, $i, 1);
                    $this->recordDrop('batch larger than the byte cap', $logger, $now);
                }
            }
        }
    }

    private function onSuccess(LoggerInterface $logger, float $now): void
    {
        if ($this->failuresSinceSuccess === 0) {
            return;
        }
        $logger->info(\sprintf(
            '[quonfig] Telemetry recovered: POST succeeded after %d failed attempt(s) over %ds; %d batch(es) were dropped.',
            $this->failuresSinceSuccess,
            (int) round($now - $this->firstFailureAt),
            $this->dropsThisOutage,
        ));
        $this->failuresSinceSuccess = 0;
        $this->firstFailureAt = 0.0;
        $this->dropsThisOutage = 0;
        $this->lastDropWarnAt = 0.0;
        $this->dropsSinceWarn = 0;
    }

    private function onRetryableFailure(string $result, string $retryAfter, LoggerInterface $logger, float $now): void
    {
        ++$this->failuresSinceSuccess;
        if ($this->firstFailureAt === 0.0) {
            $this->firstFailureAt = $now;
        }
        $this->lastFailureAt = $now;
        $this->lastResult = $result;
        $wait = self::parseRetryAfter($retryAfter, $now);
        if ($wait !== null) {
            $this->retryAfterUntil = $now + $wait;
        }
        $next = max($this->lastFailureAt + self::RESEND_FLOOR, $this->retryAfterUntil);
        $logger->debug(\sprintf(
            '[quonfig] Telemetry POST failed (%s); %d batch(es) / %d bytes retained, next send in >= %ds',
            $result,
            \count($this->queue),
            $this->bytes(),
            (int) ceil($next - $now),
        ));
    }

    private function disable(int $status, string $url, LoggerInterface $logger): void
    {
        $logger->error(\sprintf(
            '[quonfig] Telemetry disabled: %s answered %d (%s). Flag evaluation is unaffected.',
            $url,
            $status,
            $status === 404 ? 'wrong telemetry URL' : 'the SDK key was rejected',
        ));
        $this->queue = [];
        $this->disabled = true;
    }

    private function onRejected(int $status, int $bytes, string $snippet, LoggerInterface $logger, float $now): void
    {
        if ($this->lastRejectErrorAt === 0.0 || $now - $this->lastRejectErrorAt >= self::DROP_WARN_INTERVAL) {
            $more = $this->rejectsSinceError > 0 ? \sprintf(', %d more since the last report', $this->rejectsSinceError) : '';
            $logger->error(\sprintf(
                '[quonfig] Telemetry batch rejected with %d and dropped (%d bytes%s): %s. This is likely an SDK bug; please report it.',
                $status,
                $bytes,
                $more,
                $snippet,
            ));
            $this->lastRejectErrorAt = $now;
            $this->rejectsSinceError = 0;

            return;
        }
        ++$this->rejectsSinceError;
        $logger->debug(\sprintf('[quonfig] Telemetry batch rejected with %d and dropped (%d bytes)', $status, $bytes));
    }

    private function recordDrop(string $reason, LoggerInterface $logger, float $now): void
    {
        ++$this->dropsSinceWarn;
        ++$this->dropsThisOutage;
        $last = $this->lastResult !== '' ? $this->lastResult : 'none';
        if ($this->lastDropWarnAt === 0.0) {
            $logger->warning(\sprintf(
                '[quonfig] Telemetry is dropping data: %s (last POST result: %s). %d batch(es) dropped so far; retained queue %d/%d batches, %d bytes. Flag evaluation is unaffected; further drops log at debug with a summary every 10 min.',
                $reason,
                $last,
                $this->dropsThisOutage,
                \count($this->queue),
                self::MAX_RETAINED_BATCHES,
                $this->bytes(),
            ));
            $this->lastDropWarnAt = $now;
            $this->dropsSinceWarn = 0;
        } elseif ($now - $this->lastDropWarnAt >= self::DROP_WARN_INTERVAL) {
            $logger->warning(\sprintf(
                '[quonfig] Telemetry still dropping data: %d batch(es) dropped in the last %d min (last POST result: %s); retained queue %d batches, %d bytes.',
                $this->dropsSinceWarn,
                (int) round(($now - $this->lastDropWarnAt) / 60),
                $last,
                \count($this->queue),
                $this->bytes(),
            ));
            $this->lastDropWarnAt = $now;
            $this->dropsSinceWarn = 0;
        } else {
            $logger->debug(\sprintf('[quonfig] Telemetry dropped a batch: %s; %d since the last warning', $reason, $this->dropsSinceWarn));
        }
    }
}
