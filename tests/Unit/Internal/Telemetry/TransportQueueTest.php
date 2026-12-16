<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal\Telemetry;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Internal\Telemetry\TransportQueue;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\FakePoster;

/**
 * The transport policy (chaos/telemetry-transport-contract.md, sdk-go
 * transport_queue.go): retention, resend floor, Retry-After, disable on
 * auth, reject, final flush.
 */
final class TransportQueueTest extends TestCase
{
    private const URL = 'https://telemetry.example/api/v1/telemetry/';

    private const NOW = 1_800_000_000.0;

    private CapturingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new CapturingLogger();
    }

    private function tick(TransportQueue $q, FakePoster $p, float $now, ?string $body = 'b'): void
    {
        $q->tick(static fn(): ?string => $body, $p, self::URL, $this->logger, $now);
    }

    /** @return list<string> */
    private function logs(string $level): array
    {
        return array_values(array_map(static fn(array $r): string => $r['message'], array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === $level)));
    }

    public function testClassify(): void
    {
        self::assertSame('ok', TransportQueue::classify(202));
        foreach ([401, 403, 404] as $s) {
            self::assertSame('auth', TransportQueue::classify($s));
        }
        foreach ([0, 408, 429, 500, 503] as $s) {
            self::assertSame('retryable', TransportQueue::classify($s));
        }
        foreach ([301, 400, 413] as $s) {
            self::assertSame('rejected', TransportQueue::classify($s));
        }
    }

    public function testRetryAfter(): void
    {
        self::assertNull(TransportQueue::parseRetryAfter('', self::NOW));
        self::assertNull(TransportQueue::parseRetryAfter('soon', self::NOW));
        self::assertSame(120.0, TransportQueue::parseRetryAfter('120', self::NOW));
        self::assertSame(600.0, TransportQueue::parseRetryAfter('99999999999', self::NOW), 'capped at 10 minutes');
        self::assertSame(0.0, TransportQueue::parseRetryAfter('Wed, 21 Oct 2015 07:28:00 GMT', self::NOW), 'a past date is 0');
        self::assertSame(60.0, TransportQueue::parseRetryAfter(gmdate('D, d M Y H:i:s', (int) self::NOW + 60) . ' GMT', self::NOW));
    }

    public function testRetryableFailureRetainsAndHonorsTheFloorThenResendsOldestFirst(): void
    {
        $q = new TransportQueue();
        $p = new FakePoster([[503, '', ''], [200, '', '']]);
        $this->tick($q, $p, self::NOW, 'first');
        self::assertCount(1, $q->queue, 'a failed batch is retained');

        $serialized = false;
        $q->tick(static function () use (&$serialized): ?string {
            $serialized = true;

            return 'second';
        }, $p, self::URL, $this->logger, self::NOW + 29);
        self::assertFalse($serialized, 'within the 30s floor the live window is not taken');
        self::assertCount(1, $p->posts);

        $this->tick($q, $p, self::NOW + 30, 'second');
        self::assertSame(['first', 'first', 'second'], array_column($p->posts, 'body'));
        self::assertSame([], $q->queue);
        self::assertCount(1, $this->logs(LogLevel::INFO), 'recovery logs once');
    }

    public function testRetryAfterHoldsLongerThanTheFloor(): void
    {
        $q = new TransportQueue();
        $p = new FakePoster([[429, '120', '']]);
        $this->tick($q, $p, self::NOW);
        self::assertFalse($q->sendAllowed(self::NOW + 119));
        self::assertTrue($q->sendAllowed(self::NOW + 120));
    }

    public function testRetainedQueueKeepsAtMostFiveBatches(): void
    {
        $q = new TransportQueue();
        $p = new FakePoster([[500, '', '']]);
        for ($i = 0; $i < 7; ++$i) {
            $this->tick($q, $p, self::NOW + 30 * $i, "b{$i}");
        }
        self::assertSame(['b2', 'b3', 'b4', 'b5', 'b6'], array_column($q->queue, 'body'), 'drop oldest');
        self::assertCount(1, $this->logs(LogLevel::WARNING), 'the first drop of an outage WARNs, later ones are DEBUG');
    }

    public function testABudgetBoundsTheWholeDrainAndKeepsWhatItDidNotSend(): void
    {
        $q = new TransportQueue();
        $p = new FakePoster([[503, '', ''], [503, '', ''], [503, '', ''], [200, '', '']]);
        for ($i = 0; $i < 3; ++$i) {
            $this->tick($q, $p, self::NOW + 30 * $i, "b{$i}");
        }
        self::assertCount(3, $q->queue);
        $p->delay = 0.2; // the endpoint answers 200, slowly

        $started = microtime(true);
        $q->tick(static fn(): ?string => 'live', $p, self::URL, $this->logger, self::NOW + 90, TransportQueue::TIMEOUT, 0.3);
        $took = microtime(true) - $started;

        $sent = \array_slice($p->posts, 3);
        self::assertLessThanOrEqual(2, \count($sent), 'the drain stops when the budget is spent');
        self::assertLessThan(0.6, $took, 'and takes about the budget, not one timeout per batch');
        foreach ($sent as $post) {
            self::assertLessThanOrEqual(0.3, $post['timeout'], 'no POST may outlast the budget');
        }
        self::assertSame(['b0', 'b1', 'b2', 'live'], array_merge(array_column($sent, 'body'), array_column($q->queue, 'body')), 'what was not sent stays retained, in order');
        self::assertTrue($q->sendAllowed(self::NOW + 90), 'running out of budget is not a failure: no resend floor');
    }

    public function testBatchesOlderThanFiveMinutesExpire(): void
    {
        $q = new TransportQueue();
        $p = new FakePoster([[500, '', '']]);
        $this->tick($q, $p, self::NOW, 'old');
        $this->tick($q, $p, self::NOW + 301, null);
        self::assertSame([], $q->queue);
    }

    public function testAuthStatusDisablesTelemetryWithOneError(): void
    {
        $q = new TransportQueue();
        $p = new FakePoster([[401, '', '']]);
        $this->tick($q, $p, self::NOW);
        self::assertTrue($q->disabled);
        self::assertSame([], $q->queue);
        $this->tick($q, $p, self::NOW + 60);
        self::assertCount(1, $p->posts, 'nothing is sent once disabled');
        self::assertCount(1, $this->logs(LogLevel::ERROR));
    }

    public function testRejectedBatchIsDroppedWithoutAFloor(): void
    {
        $q = new TransportQueue();
        $p = new FakePoster([[400, '', 'bad'], [200, '', '']]);
        $this->tick($q, $p, self::NOW, 'x');
        self::assertSame([], $q->queue);
        self::assertTrue($q->sendAllowed(self::NOW));
        self::assertStringContainsString('rejected with 400', $this->logs(LogLevel::ERROR)[0]);
    }

    public function testOversizeBatchIsSentOnceAndNeverRetained(): void
    {
        $q = new TransportQueue();
        $p = new FakePoster([[500, '', '']]);
        $this->tick($q, $p, self::NOW, str_repeat('x', TransportQueue::MAX_RETAINED_BYTES + 1));
        self::assertCount(1, $p->posts);
        self::assertSame([], $q->queue);
    }

    public function testFinalFlushUsesTheShutdownDeadlineAndNeverRetains(): void
    {
        $q = new TransportQueue();
        $p = new FakePoster([[500, '', '']]);
        $q->sendFinal('last', $p, self::URL, $this->logger);
        self::assertSame(5.0, $p->posts[0]['timeout']);
        self::assertSame([], $q->queue);
        self::assertSame([], $this->logs(LogLevel::WARNING));
    }
}
