<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal\Telemetry;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\AfterResponse;
use Quonfig\Internal\Delivery\Delivery;
use Quonfig\Internal\Delivery\DeliveryConfig;
use Quonfig\Internal\Envelope\Config;
use Quonfig\Internal\Envelope\ConfigType;
use Quonfig\Internal\Envelope\Value;
use Quonfig\Internal\Envelope\ValueType;
use Quonfig\Internal\Evaluator\ContextSet;
use Quonfig\Internal\Evaluator\EvalMatch;
use Quonfig\Internal\Store\ApcuStore;
use Quonfig\Internal\Store\MemoryStore;
use Quonfig\Internal\Store\StoreRecord;
use Quonfig\Internal\Telemetry\ApcuTelemetry;
use Quonfig\Internal\Telemetry\InProcessTelemetry;
use Quonfig\Internal\Telemetry\Telemetry;
use Quonfig\Internal\Telemetry\TelemetryFactory;
use Quonfig\Internal\Telemetry\TransportQueue;
use Quonfig\Internal\Telemetry\Window;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\FakeClock;
use Quonfig\Tests\Support\FakePoster;
use Quonfig\Tests\Support\FakeTransport;

/** The senders (plan D10): in-process cadence, the APCu shared window, SAPI selection, failover counters. */
final class TelemetryTest extends TestCase
{
    private const URL = 'https://telemetry.example/api/v1/telemetry/';

    private CapturingLogger $logger;

    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->logger = new CapturingLogger();
        $this->clock = new FakeClock();
    }

    private static function ctx(string $key): ContextSet
    {
        return ContextSet::from(['user' => ['key' => $key]]);
    }

    public function testInProcessSendsEverySixtySecondsAndOnClose(): void
    {
        $poster = new FakePoster();
        $t = new InProcessTelemetry($poster, self::URL, $this->logger, $this->clock, true, Telemetry::MODE_EXAMPLES);
        $t->recordContext(self::ctx('a'));
        self::assertSame([], $poster->posts, 'nothing is sent inside the window');
        $this->clock->advance(60);
        $t->recordContext(self::ctx('b'));
        self::assertCount(1, $poster->posts, 'the record that finds the window 60s old sends it');
        self::assertSame(self::URL, $poster->posts[0]['url']);
        self::assertLessThanOrEqual(TransportQueue::INLINE_BUDGET, $poster->posts[0]['timeout'], 'a send from the evaluation path is bounded by the inline budget, not the 15s timeout');

        $t->recordContext(self::ctx('c'));
        $t->close();
        self::assertCount(2, $poster->posts, 'close() sends the live window');
        self::assertSame(5.0, $poster->posts[1]['timeout'], 'with the 5s shutdown deadline');
        $payload = json_decode($poster->posts[1]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($t->instanceHash(), $payload['instanceHash']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $payload['instanceHash']);

        $t->recordContext(self::ctx('d'));
        $t->close();
        self::assertCount(2, $poster->posts, 'records after close() are dropped');
    }

    public function testFlushSendsNowAndAnEmptyWindowSendsNothing(): void
    {
        $poster = new FakePoster();
        $t = new InProcessTelemetry($poster, self::URL, $this->logger, $this->clock, true, Telemetry::MODE_SHAPES);
        $t->flush();
        self::assertSame([], $poster->posts);
        $t->recordContext(self::ctx('a'));
        $t->flush();
        self::assertCount(1, $poster->posts);
        $events = $poster->events();
        self::assertArrayHasKey('contextShapes', $events[0]);
        self::assertCount(1, $events, 'shapes_only sends no example contexts');
    }

    public function testAuthFailureStopsCollecting(): void
    {
        $poster = new FakePoster([[403, '', '']]);
        $t = new InProcessTelemetry($poster, self::URL, $this->logger, $this->clock, true, Telemetry::MODE_EXAMPLES);
        $t->recordContext(self::ctx('a'));
        $t->flush();
        $t->recordContext(self::ctx('b'));
        $t->close();
        self::assertCount(1, $poster->posts, 'disabled after 403: no final flush');
    }

    public function testFactoryPicksTheSenderBySapi(): void
    {
        $make = fn(string $sapi, bool $enabled = true, ?string $key = 'k', bool $summaries = true, string $mode = Telemetry::MODE_EXAMPLES, bool $finish = true): ?Telemetry => TelemetryFactory::create($enabled, $key, 'https://t.example', $summaries, $mode, 'store', $this->logger, $this->clock, $sapi, new FakePoster(), $finish);
        self::assertInstanceOf(InProcessTelemetry::class, $make('cli'));
        self::assertInstanceOf(InProcessTelemetry::class, $make('phpdbg'));
        self::assertNull($make('cli', enabled: false));
        self::assertNull($make('cli', key: null), 'no SDK key: nothing to attribute the data to');
        self::assertNull($make('cli', summaries: false, mode: Telemetry::MODE_NONE), 'nothing to collect');
        self::assertNull($make('apache2handler', finish: false), 'mod_php cannot end the response early: off, even with APCu');
        self::assertNull($make('cli-server', finish: false), 'the built-in server: off');
        if (ApcuStore::available()) {
            self::assertInstanceOf(ApcuTelemetry::class, $make('fpm-fcgi'));
            self::assertInstanceOf(ApcuTelemetry::class, $make('frankenphp'));
        } else {
            self::assertNull($make('fpm-fcgi'), 'FPM without APCu: off');
        }
    }

    public function testFactoryGivesAFrankenphpWorkerTheInProcessAggregator(): void
    {
        // Plan D10: Octane/RoadRunner/FrankenPHP workers get the in-process
        // aggregator. A worker's shutdown runs only when it exits, so the
        // APCu ring's post-response phase never runs per request there.
        $make = fn(string $sapi, bool $worker): ?Telemetry => TelemetryFactory::create(true, 'k', 'https://t.example', true, Telemetry::MODE_EXAMPLES, 'store', $this->logger, $this->clock, $sapi, new FakePoster(), true, $worker);
        self::assertInstanceOf(InProcessTelemetry::class, $make('frankenphp', true), 'with or without APCu');
        self::assertNotInstanceOf(InProcessTelemetry::class, $make('frankenphp', false) ?? new \stdClass(), 'classic (non-worker) FrankenPHP is per-request, like FPM');
    }

    public function testDeliveryReportsFailoverCounters(): void
    {
        $counters = [];
        $store = new MemoryStore('failover-' . bin2hex(random_bytes(4)));
        $rec = new StoreRecord();
        $rec->envelope = FakeTransport::envelope(5);
        $rec->generation = 5;
        $rec->fetchedAt = $rec->lastSuccessfulRefresh = $this->clock->now - 100;
        $store->save($rec);
        $transport = new FakeTransport([
            // the primary fails, the secondary serves a newer generation
            [['index' => 0, 'status' => 503, 'error' => '503'], ['index' => 1, 'status' => 200, 'envelope' => FakeTransport::envelope(6), 'etag' => '"e6"']],
            // the primary serves an older generation than held
            [['index' => 0, 'status' => 200, 'envelope' => FakeTransport::envelope(4), 'etag' => '"e4"']],
        ]);
        $delivery = new Delivery($transport, $store, $this->logger, ['https://p.example', 'https://s.example'], new DeliveryConfig(), $this->clock, static fn(): float => 0.5, static function (string $c) use (&$counters): void {
            $counters[] = $c;
        });
        $delivery->refresh();
        self::assertSame(['resolvedFromSecondary', 'hedgeFired'], $counters);
        $counters = [];
        $delivery->refresh();
        self::assertSame(['guardRejected'], $counters);
    }

    public function testApcuWindowsMergeAcrossRequestsAndOneProcessSends(): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('needs APCu with apc.enable_cli=1 (CI enables it)');
        }
        $store = 'tel-' . bin2hex(random_bytes(6));
        $poster = new FakePoster();
        $request = fn(): ApcuTelemetry => new ApcuTelemetry($store, $poster, self::URL, $this->logger, $this->clock, true, Telemetry::MODE_EXAMPLES);

        $a = $request();
        $a->recordContext(self::ctx('a'));
        $a->close();
        $b = $request();
        $b->recordContext(self::ctx('b'));
        $b->recordContext(ContextSet::from(['user' => ['key' => 'a', 'extra' => 1]]));
        $b->close();
        self::assertSame([], $poster->posts, 'merged, not sent: the shared window is not 60s old');
        self::assertSame($a->instanceHash(), $b->instanceHash(), 'instanceHash is stable per store');

        $this->clock->advance(60);
        $c = $request();
        $c->recordContext(self::ctx('c'));
        $c->close();
        self::assertCount(1, $poster->posts, 'the first request after 60s sends the shared window');
        $examples = [];
        foreach ($poster->events() as $e) {
            foreach ($e['exampleContexts']['examples'] ?? [] as $ex) {
                $examples[] = $ex['contextSet']['contexts'][0]['values']['key'];
            }
        }
        sort($examples);
        self::assertSame(['a', 'b', 'c'], $examples, 'every request\'s window arrived, one example per context group');

        $d = $request();
        $d->recordContext(self::ctx('a'));
        $d->flush();
        self::assertCount(2, $poster->posts, 'flush() sends the shared window now');
        $last = json_decode($poster->posts[1]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['contextShapes'], array_merge(...array_map('array_keys', $last['events'])), 'user a was sent within the hour: its example is rate-limited across windows');
    }

    public function testApcuAppendIsCompactedEveryCompactEveryRequestsAndALateSlotIsKept(): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('needs APCu with apc.enable_cli=1 (CI enables it)');
        }
        $store = 'tel-' . bin2hex(random_bytes(6));
        $poster = new FakePoster();
        $config = new Config('id-a', 'flag.a', ConfigType::FeatureFlag, ValueType::Bool, false, [], null);
        $request = function () use ($store, $poster, $config): ApcuTelemetry {
            $t = new ApcuTelemetry($store, $poster, self::URL, $this->logger, $this->clock, true, Telemetry::MODE_NONE);
            $t->recordEvaluation($config, new EvalMatch(Value::of(ValueType::Bool, true), 0), null);

            return $t;
        };
        $seqKey = "quonfig:v1:tel:{$store}:seq";

        for ($i = 0; $i < ApcuTelemetry::COMPACT_EVERY - 1; ++$i) {
            $request()->close();
        }
        self::assertSame(ApcuTelemetry::COMPACT_EVERY - 1, apcu_fetch($seqKey));
        self::assertFalse(apcu_exists("quonfig:v1:tel:{$store}:consumed"), 'under COMPACT_EVERY pending: no compaction yet');

        // A writer that has taken its number but not stored its slot yet.
        $late = apcu_inc($seqKey);
        self::assertSame(ApcuTelemetry::COMPACT_EVERY, $late);
        $request()->close(); // COMPACT_EVERY + 1 pending: compacts
        self::assertSame(ApcuTelemetry::COMPACT_EVERY + 1, apcu_fetch("quonfig:v1:tel:{$store}:consumed"));
        self::assertSame([$late], array_keys((array) apcu_fetch("quonfig:v1:tel:{$store}:late")));

        // The late writer stores its slot; the next compaction takes it.
        $w = new Window();
        $w->recordEvaluation('id-a', 'flag.a', 'feature_flag', 0, 0, ['bool' => true], 'true', 1, 1000, 1);
        apcu_store("quonfig:v1:tel:{$store}:slot:" . ($late % ApcuTelemetry::RING), serialize([$late, $w]));
        $request()->flush();
        $count = 0;
        foreach ($poster->events() as $e) {
            foreach ($e['summaries']['summaries'] ?? [] as $summary) {
                foreach ($summary['counters'] as $c) {
                    $count += $c['count'];
                }
            }
        }
        self::assertSame(ApcuTelemetry::COMPACT_EVERY + 2, $count, 'every request\'s evaluation arrives, the late one included');
        self::assertSame(0, (new ApcuTelemetry($store, $poster, self::URL, $this->logger, $this->clock, true, Telemetry::MODE_NONE))->lostWindows());
    }

    private function apcuRequest(string $store, \Quonfig\Internal\Telemetry\Poster $poster): ApcuTelemetry
    {
        return new ApcuTelemetry($store, $poster, self::URL, $this->logger, $this->clock, true, Telemetry::MODE_EXAMPLES);
    }

    public function testApcuNeverEndsTheResponseOutsideThePostResponsePhase(): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('needs APCu with apc.enable_cli=1 (CI enables it)');
        }
        AfterResponse::run(); // tasks other tests left pending
        $ended = 0;
        AfterResponse::$finisher = static function () use (&$ended): void {
            ++$ended;
        };
        try {
            $store = 'tel-' . bin2hex(random_bytes(6));
            $poster = new FakePoster();
            $t = $this->apcuRequest($store, $poster);
            $t->recordContext(self::ctx('a'));
            $this->clock->advance(61);
            $t->recordContext(self::ctx('b')); // a 60s-old window: appended and compacted inline
            $t->flush(); // an explicit flush sends inline
            self::assertCount(1, $poster->posts);
            self::assertSame(0, $ended, 'neither a long request nor flush() ends the user\'s response');

            $t->recordContext(self::ctx('c'));
            AfterResponse::run();
            self::assertSame(1, $ended, 'only the post-response phase ends it');

            // A client freed mid-request appends and leaves compaction to
            // the post-response phase.
            $u = $this->apcuRequest($store, $poster);
            $u->recordContext(self::ctx('d'));
            unset($u);
            self::assertSame(1, $ended);
            self::assertTrue(AfterResponse::pending('telemetry-compact:' . $store));
            $this->clock->advance(61);
            AfterResponse::run();
            self::assertSame(2, $ended);
            self::assertCount(2, $poster->posts, 'the freed client\'s window was sent from the post-response phase');
        } finally {
            AfterResponse::$finisher = null;
        }
    }

    public function testApcuFailedSendIsRetainedAndTheResendFloorHoldsAcrossProcesses(): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('needs APCu with apc.enable_cli=1 (CI enables it)');
        }
        $store = 'tel-' . bin2hex(random_bytes(6));
        $poster = new FakePoster([[503, '', ''], [202, '', '']]);
        $request = function (string $user) use ($store, $poster): ApcuTelemetry {
            $t = $this->apcuRequest($store, $poster);
            $t->recordContext(self::ctx($user));

            return $t;
        };
        $request('a')->close();
        $this->clock->advance(60);
        $request('b')->close();
        self::assertCount(1, $poster->posts, 'the due window was sent, and failed');

        // Another process 10s later: inside the 30s resend floor, kept in
        // APCu, so even a forced flush does not send.
        $this->clock->advance(10);
        $request('c')->flush();
        self::assertCount(1, $poster->posts, 'the resend floor holds for every process on the host');
        self::assertTrue(apcu_exists("quonfig:v1:tel:{$store}:opened"), 'the window clock is re-armed while sending is held');
        foreach (['window', 'transport', 'late'] as $key) {
            $info = apcu_key_info("quonfig:v1:tel:{$store}:{$key}");
            self::assertIsArray($info, $key);
            self::assertGreaterThan(0, $info['ttl'], "{$key} has a TTL");
        }

        $this->clock->advance(60);
        $request('d')->close();
        self::assertCount(3, $poster->posts, 'the retained batch is resent, then the live window');
        self::assertSame($poster->posts[0]['body'], $poster->posts[1]['body'], 'retained byte-for-byte');
        $users = [];
        foreach (\array_slice($poster->posts, 2) as $p) {
            foreach (json_decode($p['body'], true, 512, JSON_THROW_ON_ERROR)['events'] as $e) {
                foreach ($e['exampleContexts']['examples'] ?? [] as $ex) {
                    $users[] = $ex['contextSet']['contexts'][0]['values']['key'];
                }
            }
        }
        sort($users);
        self::assertSame(['c', 'd'], $users);
    }

    public function testApcuRetryAfterHoldsSendingForEveryProcessUntilItEnds(): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('needs APCu with apc.enable_cli=1 (CI enables it)');
        }
        $store = 'tel-' . bin2hex(random_bytes(6));
        $poster = new FakePoster([[503, '120', ''], [202, '', '']]);
        $request = function (string $user) use ($store, $poster): ApcuTelemetry {
            $t = $this->apcuRequest($store, $poster);
            $t->recordContext(self::ctx($user));

            return $t;
        };
        $request('a')->close();
        $this->clock->advance(60);
        $request('b')->close();
        self::assertCount(1, $poster->posts, 'the due window was sent, and got 503 + Retry-After: 120');

        // Past the 30s resend floor but inside Retry-After: another process
        // holds off too, even on a forced flush.
        $this->clock->advance(60);
        $request('c')->flush();
        self::assertCount(1, $poster->posts, 'Retry-After holds for every process on the host');

        $this->clock->advance(61);
        $request('d')->close();
        self::assertGreaterThanOrEqual(2, \count($poster->posts), 'sending resumes once Retry-After has passed');
        self::assertSame($poster->posts[0]['body'], $poster->posts[1]['body'], 'the batch that got the 503 is resent first, byte-for-byte');
    }

    public function testApcuSendFromTheEvaluationPathIsBoundedByTheInlineBudget(): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('needs APCu with apc.enable_cli=1 (CI enables it)');
        }
        $store = 'tel-' . bin2hex(random_bytes(6));
        $poster = new FakePoster();
        // A long-lived process (a FrankenPHP worker, a request over 60s):
        // the record that finds its window 60s old sends inline.
        $t = $this->apcuRequest($store, $poster);
        $t->recordContext(self::ctx('a'));
        $opener = $this->apcuRequest($store, $poster);
        $opener->recordContext(self::ctx('z'));
        $opener->close(); // opens the shared window
        $this->clock->advance(60);
        $t->recordContext(self::ctx('b'));
        self::assertCount(1, $poster->posts, 'the 60s-old shared window was sent from the record path');
        self::assertLessThanOrEqual(TransportQueue::INLINE_BUDGET, $poster->posts[0]['timeout'], 'bounded by the inline budget, not the 15s timeout');

        // Post-response (close), the user is not waiting: the locked budget.
        $opener = $this->apcuRequest($store, $poster);
        $opener->recordContext(self::ctx('y'));
        $opener->close(); // opens the next shared window
        $this->clock->advance(60);
        $u = $this->apcuRequest($store, $poster);
        $u->recordContext(self::ctx('c'));
        $u->close();
        self::assertCount(2, $poster->posts);
        self::assertLessThanOrEqual(TransportQueue::LOCKED_BUDGET, $poster->posts[1]['timeout']);
    }

    public function testApcuLockIsReleasedOnlyByItsHolder(): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('needs APCu with apc.enable_cli=1 (CI enables it)');
        }
        $store = 'tel-' . bin2hex(random_bytes(6));
        $lockKey = "quonfig:v1:tel:{$store}:lock";
        // The send outlives the lock TTL: another process takes the lock
        // while this one is still sending.
        $poster = new class implements \Quonfig\Internal\Telemetry\Poster {
            public string $lockKey = '';

            public function post(string $url, string $body, float $timeout): array
            {
                apcu_delete($this->lockKey);
                apcu_add($this->lockKey, 'another-process', 30);

                return [202, '', ''];
            }
        };
        $poster->lockKey = $lockKey;
        $a = $this->apcuRequest($store, $poster);
        $a->recordContext(self::ctx('a'));
        $a->close();
        $this->clock->advance(60);
        $b = $this->apcuRequest($store, $poster);
        $b->recordContext(self::ctx('b'));
        $b->close();
        self::assertSame('another-process', apcu_fetch($lockKey), 'the first sender did not delete the lock the second one now holds');
    }

    /** @return iterable<string, array{int}> */
    public static function disablingStatuses(): iterable
    {
        yield '401' => [401];
        yield '403' => [403];
        yield '404' => [404];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('disablingStatuses')]
    public function testApcuAuthFailureTurnsTelemetryOffForEveryProcessForAnHour(int $status): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('needs APCu with apc.enable_cli=1 (CI enables it)');
        }
        $store = 'tel-' . bin2hex(random_bytes(6));
        $poster = new FakePoster([[$status, '', '']]);
        $a = $this->apcuRequest($store, $poster);
        $a->recordContext(self::ctx('a'));
        $a->close();
        $this->clock->advance(60);
        $b = $this->apcuRequest($store, $poster);
        $b->recordContext(self::ctx('b'));
        $b->close();
        self::assertCount(1, $poster->posts);
        $info = apcu_key_info("quonfig:v1:tel:{$store}:disabled");
        self::assertIsArray($info);
        self::assertSame(3600, $info['ttl']);

        $c = $this->apcuRequest($store, $poster);
        $c->recordContext(self::ctx('c'));
        $c->flush();
        $c->close();
        self::assertCount(1, $poster->posts, 'a new request honours the shared off switch');
    }
}
