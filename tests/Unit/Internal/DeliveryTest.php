<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Exception\InitializationError;
use Quonfig\Exception\InitializationTimeoutError;
use Quonfig\Internal\Delivery\Delivery;
use Quonfig\Internal\Delivery\DeliveryConfig;
use Quonfig\Internal\Store\MemoryStore;
use Quonfig\Internal\Store\SnapshotStore;
use Quonfig\Internal\Store\StoreRecord;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\FakeClock;
use Quonfig\Tests\Support\FakeTransport;

/**
 * The init loop, refresh cycle, generation guard, negative cache, auth-failed
 * probes, on a fake clock and a scripted transport
 * (plan sections 3 and 6; sdk-go init.go and quonfig.go fetchCycle).
 */
final class DeliveryTest extends TestCase
{
    private const URLS = ['https://primary.example', 'https://secondary.example'];

    private FakeClock $clock;

    private CapturingLogger $logger;

    private SnapshotStore $store;

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->logger = new CapturingLogger();
        $this->store = new MemoryStore('delivery-test-' . bin2hex(random_bytes(6)));
    }

    /** @param array<string, mixed> $config */
    private function delivery(FakeTransport $transport, array $config = []): Delivery
    {
        return new Delivery(
            $transport,
            $this->store,
            $this->logger,
            self::URLS,
            new DeliveryConfig(...$config),
            $this->clock,
            static fn(): float => 0.5,
        );
    }

    /** @return list<string> */
    private function logs(string $level): array
    {
        return array_values(array_map(
            static fn(array $r): string => $r['message'],
            array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === $level),
        ));
    }

    private function seed(int $generation, float $fetchedAgo, ?string $etag = '"e1"'): StoreRecord
    {
        $rec = new StoreRecord();
        $rec->envelope = FakeTransport::envelope($generation);
        $rec->generation = $generation;
        $rec->fetchedAt = $this->clock->now - $fetchedAgo;
        $rec->lastSuccessfulRefresh = $rec->fetchedAt;
        $rec->installCount = 1;
        $rec->resolvedFrom = 'primary';
        if ($etag !== null) {
            $rec->etags = [self::URLS[0] => $etag];
        }
        $this->store->save($rec);

        return $rec;
    }

    // ---- cold init ----

    public function testColdInitInstallsTheFirstSnapshot(): void
    {
        $t = new FakeTransport([[['status' => 200, 'envelope' => FakeTransport::envelope(5), 'etag' => '"e5"']]]);

        $rec = $this->delivery($t)->obtain();

        self::assertNotNull($rec);
        self::assertSame(5, $rec->generation);
        self::assertSame('primary', $rec->resolvedFrom);
        self::assertSame(1, $rec->installCount);
        self::assertSame([self::URLS[0] => '"e5"'], $rec->etags);
        self::assertSame($this->clock->now, $rec->lastSuccessfulRefresh);
        self::assertSame(5, $this->store->load()?->generation, 'the snapshot is in the shared store');
        self::assertSame([null, null], $t->calls[0]['etags'], 'a cold fetch sends no If-None-Match');
        self::assertSame([], $this->logs(LogLevel::WARNING));
    }

    public function testAWarmStoreIsServedWithoutFetching(): void
    {
        $this->seed(5, 1.0);
        $t = new FakeTransport([]);

        $rec = $this->delivery($t)->obtain();

        self::assertSame(5, $rec?->generation);
        self::assertSame([], $t->calls);
    }

    public function testAStaleStoreIsServedAtOnceAndRefreshedLater(): void
    {
        $this->seed(5, 60.0);
        $t = new FakeTransport([[['status' => 304, 'notModified' => true]]]);
        $d = $this->delivery($t);

        self::assertSame(5, $d->obtain()?->generation);
        self::assertSame([], $t->calls, 'obtain() never fetches on a warm store');
        self::assertTrue($d->refreshDue());

        $d->refreshIfDue();

        self::assertCount(1, $t->calls);
        self::assertSame(['"e1"', null], $t->calls[0]['etags'], 'per-leg ETag sent as If-None-Match');
        $rec = $this->store->load();
        self::assertSame($this->clock->now, $rec?->fetchedAt, 'a 304 is a successful refresh');
        self::assertSame(1, $rec?->installCount, 'a 304 installs nothing');
        self::assertFalse($d->refreshDue());
    }

    public function testEveryLegAuthClassFailsAtOnceAsUnauthorized(): void
    {
        $t = new FakeTransport([[['status' => 401, 'error' => 'unexpected status 401'], ['status' => 403, 'error' => 'unexpected status 403']]]);

        try {
            $this->delivery($t, ['initTimeout' => 10.0])->obtain();
            self::fail('expected InitializationError');
        } catch (InitializationError $e) {
            self::assertNotInstanceOf(InitializationTimeoutError::class, $e);
            self::assertSame('unauthorized', $e->reason);
        }
        self::assertCount(1, $t->calls, 'a rejected key does not wait out initTimeout');
        self::assertSame([], $this->clock->sleeps);
        self::assertCount(1, $this->logs(LogLevel::ERROR));
        self::assertStringContainsString('SDK key rejected (401)', $this->logs(LogLevel::ERROR)[0]);
        self::assertTrue($this->store->load()?->failure?->authFailed);
    }

    public function testInitTimeoutZeroIsExactlyOneAttempt(): void
    {
        $t = new FakeTransport([[['error' => 'connection refused'], ['error' => 'connection refused']]]);

        try {
            $this->delivery($t, ['initTimeout' => 0.0])->obtain();
            self::fail('expected InitializationError');
        } catch (InitializationError $e) {
            self::assertSame('unavailable', $e->reason);
            self::assertStringContainsString('primary=primary.example: connection refused', $e->getMessage());
        }
        self::assertCount(1, $t->calls);
        self::assertNull($t->calls[0]['deadline'], 'the one attempt runs to completion');
    }

    public function testFailRetriesWithBackoffUntilInitTimeoutThenRaisesUnavailable(): void
    {
        $t = new FakeTransport([[['error' => 'connection refused'], ['status' => 503, 'error' => 'unexpected status 503']]]);

        try {
            $this->delivery($t, ['initTimeout' => 10.0])->obtain();
            self::fail('expected InitializationError');
        } catch (InitializationError $e) {
            self::assertNotInstanceOf(InitializationTimeoutError::class, $e);
            self::assertSame('unavailable', $e->reason);
        }
        // Backoff 0.5, 1, 2, 4 (jitter x1.0 at random 0.5), then the deadline
        // cuts the last sleep at 10s.
        self::assertSame([0.5, 1.0, 2.0, 4.0, 2.5], $this->clock->sleeps);
        self::assertCount(5, $t->calls);
        self::assertCount(1, $this->logs(LogLevel::WARNING), 'one WARN after the first failed attempt');
        self::assertCount(1, $this->logs(LogLevel::ERROR), 'one ERROR when init gives up');
    }

    public function testHungLegsAtTheDeadlineRaiseInitializationTimeout(): void
    {
        $t = new FakeTransport([[['timedOut' => true, 'error' => 'timed out', 'takes' => 6.0], ['index' => 1, 'timedOut' => true, 'error' => 'timed out', 'takes' => 2.0]]], $this->clock);
        $this->clock->sleeps = [];

        try {
            $this->delivery($t, ['initTimeout' => 10.0])->obtain();
            self::fail('expected InitializationTimeoutError');
        } catch (InitializationTimeoutError $e) {
            self::assertSame('timeout', $e->reason);
        }
        self::assertSame(1_800_000_000.0 + 10.0, $t->calls[0]['deadline']);
    }

    public function testOneAnsweringLegMakesTheDeadlineUnavailableNotTimeout(): void
    {
        $t = new FakeTransport([[['status' => 401, 'error' => 'unexpected status 401'], ['index' => 1, 'timedOut' => true, 'error' => 'timed out', 'takes' => 6.0]]], $this->clock);

        try {
            $this->delivery($t, ['initTimeout' => 9.0])->obtain();
            self::fail('expected InitializationError');
        } catch (InitializationError $e) {
            self::assertNotInstanceOf(InitializationTimeoutError::class, $e);
            self::assertSame('unavailable', $e->reason, 'not every leg rejected the key, and the primary answered');
        }
    }

    public function testInitErrorsNeverCarryUserinfo(): void
    {
        $t = new FakeTransport([[['error' => 'connection refused']]]);
        $d = new Delivery($t, $this->store, $this->logger, ['http://qfguser:qfgsecret@127.0.0.1:1'], new DeliveryConfig(initTimeout: 0.0), $this->clock, static fn(): float => 0.5);

        try {
            $d->obtain();
            self::fail('expected InitializationError');
        } catch (InitializationError $e) {
            for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                self::assertStringNotContainsString('qfgsecret', $x->getMessage());
                self::assertStringNotContainsString('qfguser', $x->getMessage());
            }
        }
        foreach ($this->logger->messages() as $m) {
            self::assertStringNotContainsString('qfgsecret', $m);
        }
    }

    // ---- negative cache ----

    public function testAFailedColdInitIsRememberedSoOtherRequestsFailAtOnce(): void
    {
        $t = new FakeTransport([[['error' => 'connection refused'], ['error' => 'connection refused']]]);
        try {
            $this->delivery($t, ['initTimeout' => 0.0])->obtain();
        } catch (InitializationError) {
        }
        $failure = $this->store->load()?->failure;
        self::assertNotNull($failure);
        self::assertSame($this->clock->now + 5.0, $failure->nextAttemptAt, 'first failure backs off 5s (jitter x1.0)');

        // A second request on the same host, inside the window: no fetch.
        $t2 = new FakeTransport([[['error' => 'connection refused']]]);
        $this->clock->advance(1.0);
        try {
            $this->delivery($t2, ['initTimeout' => 10.0])->obtain();
            self::fail('expected InitializationError');
        } catch (InitializationError $e) {
            self::assertSame('unavailable', $e->reason);
        }
        self::assertSame([], $t2->calls, 'the negative cache skips the fetch');
        self::assertCount(1, $this->logs(LogLevel::ERROR), 'one ERROR per failure window, not per request');

        // After the window, the next request tries again.
        $this->clock->advance(5.0);
        $t3 = new FakeTransport([[['status' => 200, 'envelope' => FakeTransport::envelope(3)]]]);
        self::assertSame(3, $this->delivery($t3)->obtain()?->generation);
        self::assertNull($this->store->load()?->failure, 'a success clears the failure record');
    }

    public function testTheFailureBackoffDoublesTo30Seconds(): void
    {
        $t = new FakeTransport([[['error' => 'connection refused']]]);
        $windows = [];
        for ($i = 0; $i < 5; ++$i) {
            try {
                $this->delivery($t, ['initTimeout' => 0.0])->obtain();
            } catch (InitializationError) {
            }
            $f = $this->store->load()?->failure;
            self::assertNotNull($f);
            $windows[] = $f->nextAttemptAt - $this->clock->now;
            $this->clock->now = $f->nextAttemptAt;
        }
        self::assertSame([5.0, 10.0, 20.0, 30.0, 30.0], $windows);
    }

    // ---- continue and wait ----

    public function testContinueReturnsNoSnapshotAndRetriesAfterTheResponse(): void
    {
        $t = new FakeTransport([[['error' => 'connection refused'], ['error' => 'connection refused']]]);
        $d = $this->delivery($t, ['initTimeout' => 0.5, 'onInitFailure' => 'continue']);

        self::assertNull($d->obtain());
        self::assertStringContainsString('STARTING ON CODE DEFAULTS', $this->logs(LogLevel::ERROR)[0] ?? '');

        // Next request after the backoff window: no blocking retry in the
        // constructor, a post-response refresh instead.
        $this->clock->advance(60.0);
        $calls = \count($t->calls);
        $d2 = $this->delivery($t, ['initTimeout' => 0.5, 'onInitFailure' => 'continue']);
        self::assertNull($d2->obtain());
        self::assertCount($calls, $t->calls, 'continue never blocks a request once it has failed');
        self::assertTrue($d2->refreshDue());

        $t->script([[['status' => 200, 'envelope' => FakeTransport::envelope(9)]]]);
        $d2->refreshIfDue();
        self::assertSame(9, $this->store->load()?->generation);
    }

    public function testWaitBlocksPastTheTimeoutUntilConfigArrives(): void
    {
        $t = new FakeTransport([
            [['error' => 'connection refused']],
            [['error' => 'connection refused']],
            [['error' => 'connection refused']],
            [['error' => 'connection refused']],
            [['error' => 'connection refused']],
            [['status' => 200, 'envelope' => FakeTransport::envelope(4)]],
        ]);

        $rec = $this->delivery($t, ['initTimeout' => 2.0, 'onInitFailure' => 'wait'])->obtain();

        self::assertSame(4, $rec?->generation);
        self::assertCount(6, $t->calls);
        self::assertNull($t->calls[5]['deadline'], 'past the timeout, wait attempts have no deadline');
        $warns = $this->logs(LogLevel::WARNING);
        self::assertTrue((bool) preg_grep('/onInitFailure=wait: still blocking/', $warns));
        self::assertTrue((bool) preg_grep('/init recovered/', $warns));
    }

    // ---- refresh cycle and the generation guard ----

    public function testTheGuardInstallsOnlyANewerGeneration(): void
    {
        $this->seed(5, 60.0);
        $t = new FakeTransport([[['status' => 200, 'envelope' => FakeTransport::envelope(4), 'etag' => '"e4"']]]);
        $d = $this->delivery($t);

        $d->refreshIfDue();
        $rec = $this->store->load();
        self::assertSame(5, $rec?->generation, 'an older generation never installs');
        self::assertSame(1, $rec?->installCount);
        self::assertSame('"e1"', $rec?->etags[self::URLS[0]], 'the dropped response ETag is rolled back');
        self::assertSame($this->clock->now, $rec?->lastSuccessfulRefresh, 'a guard drop still advances liveness');

        $this->clock->advance(60.0);
        $t->script([[['status' => 200, 'envelope' => FakeTransport::envelope(5), 'etag' => '"e5"']]]);
        $d->refreshIfDue();
        $rec = $this->store->load();
        self::assertSame(1, $rec?->installCount, 'an equal generation is a no-op');
        self::assertSame('"e5"', $rec?->etags[self::URLS[0]], 'an equal generation keeps its ETag');

        $this->clock->advance(60.0);
        $t->script([[['status' => 200, 'envelope' => FakeTransport::envelope(0), 'etag' => '"e0"']]]);
        $d->refreshIfDue();
        $rec = $this->store->load();
        self::assertSame(5, $rec?->generation, 'gen 0 never replaces a real generation');
        self::assertSame('"e5"', $rec?->etags[self::URLS[0]], 'a dropped gen 0 rolls its ETag back');

        $this->clock->advance(60.0);
        $t->script([[['status' => 200, 'envelope' => FakeTransport::envelope(6), 'etag' => '"e6"']]]);
        $d->refreshIfDue();
        $rec = $this->store->load();
        self::assertSame(6, $rec?->generation);
        self::assertSame(2, $rec?->installCount);
    }

    public function testALateNewerSecondaryHealsForward(): void
    {
        $t = new FakeTransport([[
            ['status' => 200, 'envelope' => FakeTransport::envelope(5)],
            ['index' => 1, 'status' => 200, 'envelope' => FakeTransport::envelope(7), 'etag' => '"s7"'],
        ]]);

        $rec = $this->delivery($t)->obtain();

        self::assertSame(7, $rec?->generation);
        self::assertSame('secondary', $rec?->resolvedFrom);
        self::assertSame(2, $rec?->installCount);
        self::assertSame('"s7"', $rec?->etags[self::URLS[1]]);
    }

    public function testAFailedRefreshKeepsServingAndBacksOff(): void
    {
        $this->seed(5, 60.0);
        $t = new FakeTransport([[['error' => 'connection refused'], ['status' => 503, 'error' => 'unexpected status 503']]]);
        $d = $this->delivery($t);

        $d->refreshIfDue();

        $rec = $this->store->load();
        self::assertSame(5, $rec?->generation);
        self::assertSame($this->clock->now + 5.0, $rec?->failure?->nextAttemptAt);
        self::assertFalse($d->refreshDue(), 'no retry inside the backoff window');
        self::assertCount(1, $this->logs(LogLevel::WARNING));
    }

    // ---- auth-failed (R2-R4) ----

    public function testAnEstablishedStoreEntersAuthFailedAndProbes(): void
    {
        $this->seed(5, 60.0);
        $t = new FakeTransport([[['status' => 401, 'error' => 'unexpected status 401'], ['index' => 1, 'status' => 503, 'error' => 'unexpected status 503']]]);
        $d = $this->delivery($t);

        $d->refreshIfDue();
        $rec = $this->store->load();
        self::assertTrue($rec?->failure?->authFailed, 'R2: primary auth-class and no leg succeeded');
        self::assertSame($this->clock->now + 225.0, $rec?->failure?->nextAttemptAt, 'R3: probe window uniform [150s, 300s]');
        self::assertCount(1, $this->logs(LogLevel::ERROR));
        self::assertSame(5, $rec?->generation, 'keeps serving the last snapshot');

        $this->clock->advance(100.0);
        self::assertFalse($d->refreshDue());
        $this->clock->advance(125.0);
        self::assertTrue($d->refreshDue());
        $d->refreshIfDue();
        self::assertCount(2, $t->calls);
        self::assertCount(1, $this->logs(LogLevel::ERROR), 'exactly one ERROR per episode');

        $this->clock->advance(300.0);
        $t->script([[['status' => 304, 'notModified' => true]]]);
        $d->refreshIfDue();
        self::assertNull($this->store->load()?->failure, 'R4: a probe 200/304 exits auth-failed');
        self::assertTrue((bool) preg_grep('/auth/i', $this->logs(LogLevel::INFO)));
    }

    public function testPrimary503AndSecondary401IsNotAuthFailed(): void
    {
        $this->seed(5, 60.0);
        $t = new FakeTransport([[['status' => 503, 'error' => 'unexpected status 503'], ['index' => 1, 'status' => 401, 'error' => 'unexpected status 401']]]);

        $this->delivery($t)->refreshIfDue();

        self::assertFalse($this->store->load()?->failure?->authFailed);
    }

    // ---- staleness ----

    public function testAnOldSnapshotIsServedWithoutAStalenessWarn(): void
    {
        // No SDK warns on staleness (parity review P5): an old snapshot is
        // served quietly, and lastSuccessfulRefresh() is the health signal.
        $this->seed(5, 11 * 60.0);
        $rec = $this->store->load();
        self::assertNotNull($rec);
        $rec->failure = null;
        $this->store->save($rec);
        $t = new FakeTransport([[['error' => 'connection refused']]]);

        $this->delivery($t)->obtain();
        $this->clock->advance(61.0);
        $this->delivery($t)->obtain();
        self::assertSame([], $this->logs(LogLevel::WARNING));
    }

    // ---- the refresh lock ----

    public function testAColdWaiterThatCannotTakeTheLockFailsWithoutFetching(): void
    {
        $holder = new MemoryStore($this->storeId());
        self::assertTrue($holder->tryLock());
        $t = new FakeTransport([[['status' => 200, 'envelope' => FakeTransport::envelope(1)]]]);

        try {
            $this->delivery($t, ['lockWait' => 0.2])->obtain();
            self::fail('expected InitializationError');
        } catch (InitializationTimeoutError $e) {
            self::assertSame('timeout', $e->reason);
            // lockWait is an internal constant, not an option: the message
            // must not send the user looking for a setting.
            self::assertStringNotContainsString('lockWait', $e->getMessage());
            self::assertStringContainsString('none arrived within 0.2s', $e->getMessage());
        }
        self::assertSame([], $t->calls);
        $holder->unlock();
    }

    public function testTheLockIsExtendedToCoverEveryBackoffSleep(): void
    {
        // An APCu lock has a TTL (2*hedgeAbort+3s); an init loop that sleeps
        // past it would let a second process in. Each wait keeps it alive.
        $spy = new LockSpyStore($this->store);
        $this->store = $spy;
        $cycles = array_fill(0, 7, [['error' => 'connection refused']]);
        $cycles[] = [['status' => 200, 'envelope' => FakeTransport::envelope(4)]];
        $t = new FakeTransport($cycles);

        self::assertSame(4, $this->delivery($t, ['initTimeout' => 2.0, 'onInitFailure' => 'wait'])->obtain()?->generation);

        self::assertNotSame([], $this->clock->sleeps);
        foreach ($this->clock->sleeps as $i => $sleep) {
            self::assertGreaterThanOrEqual($sleep + 6.0, $spy->extensions[$i] ?? 0.0, "sleep {$i} ({$sleep}s) plus a fetch is covered by the lock");
        }
    }

    public function testRefreshIfDueReleasesTheSessionHookOnlyWhenItFetches(): void
    {
        $this->seed(5, 1.0);
        $t = new FakeTransport([[['status' => 304, 'notModified' => true]]]);
        $calls = 0;
        $hook = static function () use (&$calls): void {
            ++$calls;
        };

        $this->delivery($t)->refreshIfDue($hook);
        self::assertSame(0, $calls, 'not due: the hook does not run');

        $this->clock->advance(60.0);
        $this->delivery($t)->refreshIfDue($hook);
        self::assertSame(1, $calls);
        self::assertCount(1, $t->calls);
    }

    public function testTheStoreRecordHoldsNoUrlCredentials(): void
    {
        $urls = ['https://user:s3cret@primary.example', 'https://user:s3cret@secondary.example'];
        $t = new FakeTransport([[['status' => 200, 'envelope' => FakeTransport::envelope(5), 'etag' => '"e5"']]]);
        $d = new Delivery($t, $this->store, $this->logger, $urls, new DeliveryConfig(), $this->clock, static fn(): float => 0.5);

        $rec = $d->obtain();

        self::assertSame(['https://primary.example' => '"e5"'], $rec?->etags);
        self::assertStringNotContainsString('s3cret', serialize($this->store->load()));
    }

    public function testAnInitLoopRunsTheColdHookOnce(): void
    {
        $t = new FakeTransport([[['status' => 200, 'envelope' => FakeTransport::envelope(5)]]]);
        $calls = 0;
        $hook = static function () use (&$calls): void {
            ++$calls;
        };

        $this->delivery($t)->obtain($hook);
        $this->delivery($t)->obtain($hook);

        self::assertSame(1, $calls, 'only the request that fetches from cold runs it');
    }

    private function storeId(): string
    {
        self::assertInstanceOf(MemoryStore::class, $this->store);

        return $this->store->id;
    }
}

/** Records each extendLock() and forwards everything to the wrapped store. */
final class LockSpyStore implements SnapshotStore
{
    /** @var list<float> */
    public array $extensions = [];

    public function __construct(private readonly SnapshotStore $inner) {}

    public function load(): ?StoreRecord
    {
        return $this->inner->load();
    }

    public function save(StoreRecord $record): void
    {
        $this->inner->save($record);
    }

    public function tryLock(): bool
    {
        return $this->inner->tryLock();
    }

    public function extendLock(float $seconds): void
    {
        $this->extensions[] = $seconds;
        $this->inner->extendLock($seconds);
    }

    public function unlock(): void
    {
        $this->inner->unlock();
    }

    public function delete(): void
    {
        $this->inner->delete();
    }

    public function describe(): string
    {
        return $this->inner->describe();
    }
}
