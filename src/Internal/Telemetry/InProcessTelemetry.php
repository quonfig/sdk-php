<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

use Psr\Log\LoggerInterface;
use Quonfig\Internal\Clock;

/**
 * The in-process aggregator (plan D10) for the CLI SAPI and long-lived
 * workers: one window in this process, sent under the transport policy
 * every 60s (checked when something is recorded, since PHP has no timer
 * thread), on flush(), and once more by close() at shutdown, the way
 * sdk-go's Submitter.Stop gives the live window one POST with a 5s
 * deadline.
 *
 * @internal
 */
final class InProcessTelemetry extends Telemetry
{
    private readonly TransportQueue $queue;

    private readonly string $instanceHash;

    private float $nextTickAt;

    private bool $closed = false;

    private bool $shutdownRegistered = false;

    public function __construct(
        Poster $poster,
        string $url,
        LoggerInterface $logger,
        Clock $clock,
        bool $collectSummaries,
        string $contextMode,
        float $interval = self::SYNC_INTERVAL,
    ) {
        parent::__construct($poster, $url, $logger, $clock, $collectSummaries, $contextMode, $interval);
        $this->queue = new TransportQueue();
        $this->instanceHash = self::newInstanceHash();
        $this->nextTickAt = $clock->now() + $interval;
    }

    public function instanceHash(): string
    {
        return $this->instanceHash;
    }

    public function transport(): TransportQueue
    {
        return $this->queue;
    }

    protected function disabled(): bool
    {
        return $this->closed || $this->queue->disabled;
    }

    protected function recorded(): void
    {
        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            // A weak reference: the shutdown hook must not keep a client
            // (and its snapshot) alive. A client freed earlier flushes from
            // its destructor.
            $weak = \WeakReference::create($this);
            register_shutdown_function(static function () use ($weak): void {
                $weak->get()?->close();
            });
        }
        if ($this->clock->now() >= $this->nextTickAt) {
            $this->tick();
        }
    }

    public function flush(): void
    {
        if (!$this->closed) {
            $this->tick();
        }
    }

    private function tick(): void
    {
        $now = $this->clock->now();
        $this->nextTickAt = $now + $this->interval;
        try {
            $this->queue->tick(fn(): ?string => $this->serialize(), $this->poster, $this->url, $this->logger, $now);
        } catch (\Throwable $e) {
            $this->logger->debug('[quonfig] Telemetry send failed: ' . $e->getMessage());
        }
        if ($this->queue->disabled) {
            $this->window = new Window();
        }
    }

    private function serialize(): ?string
    {
        $events = $this->window->drainEvents($this->clock->now());

        return $events === [] ? null : self::payload($this->instanceHash, $events);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            if (!$this->queue->disabled && ($body = $this->serialize()) !== null) {
                $this->queue->sendFinal($body, $this->poster, $this->url, $this->logger);
            }
        } catch (\Throwable $e) {
            $this->logger->debug('[quonfig] Telemetry final flush failed: ' . $e->getMessage());
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
