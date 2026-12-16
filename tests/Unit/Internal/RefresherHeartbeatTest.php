<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Internal\Delivery\Delivery;
use Quonfig\Internal\Delivery\DeliveryConfig;
use Quonfig\Internal\Store\MemoryStore;
use Quonfig\Internal\Store\StoreRecord;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\FakeClock;
use Quonfig\Tests\Support\FakeTransport;

/**
 * Refresher mode (plan section 1): while `quonfig refresh` keeps its
 * heartbeat fresh, requests never fetch; a heartbeat older than 3x its
 * interval hands refreshing back to requests, with one WARN.
 */
final class RefresherHeartbeatTest extends TestCase
{
    private FakeClock $clock;

    private CapturingLogger $logger;

    private MemoryStore $store;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->logger = new CapturingLogger();
        $this->store = new MemoryStore('hb-' . bin2hex(random_bytes(6)));
        $this->transport = new FakeTransport([[['index' => 0, 'status' => 200, 'envelope' => FakeTransport::envelope(2), 'etag' => '"e2"']]]);
        $rec = new StoreRecord();
        $rec->envelope = FakeTransport::envelope(1);
        $rec->generation = 1;
        $rec->fetchedAt = $rec->lastSuccessfulRefresh = $this->clock->now - 100; // older than the 15s TTL
        $this->store->save($rec);
    }

    private function delivery(): Delivery
    {
        return new Delivery($this->transport, $this->store, $this->logger, ['https://p.example', 'https://s.example'], new DeliveryConfig(), $this->clock, static fn(): float => 0.5);
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_map(static fn(array $r): string => $r['message'], array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === LogLevel::WARNING)));
    }

    public function testAFreshHeartbeatMeansRequestsNeverFetch(): void
    {
        $this->delivery()->heartbeat(60.0);
        self::assertFalse($this->delivery()->refreshDue());
        self::assertNull($this->delivery()->refreshIfDue());
        self::assertSame([], $this->transport->calls);

        $this->clock->advance(179);
        self::assertFalse($this->delivery()->refreshDue(), 'up to 3x the interval');
    }

    public function testAStaleHeartbeatFallsBackToLazyRefreshWithOneWarn(): void
    {
        $this->delivery()->heartbeat(60.0);
        $this->clock->advance(181);
        self::assertTrue($this->delivery()->refreshDue());
        $this->delivery()->refreshIfDue();
        self::assertCount(1, $this->transport->calls, 'a request refreshes again');
        self::assertSame(2, $this->store->load()?->generation);
        self::assertCount(1, $this->warnings());
        self::assertStringContainsString('quonfig refresh', $this->warnings()[0]);

        $this->clock->advance(20);
        $this->delivery()->refreshIfDue();
        self::assertCount(1, $this->warnings(), 'one WARN per stale-refresher episode');

        $this->delivery()->heartbeat(60.0);
        $this->clock->advance(181);
        $this->delivery()->refreshIfDue();
        self::assertCount(2, $this->warnings(), 'a new episode after the refresher came back');
    }
}
