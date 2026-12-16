<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal\Telemetry;

use PHPUnit\Framework\TestCase;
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
        self::assertSame(15.0, $poster->posts[0]['timeout']);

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
        $make = fn(string $sapi, bool $enabled = true, ?string $key = 'k', bool $summaries = true, string $mode = Telemetry::MODE_EXAMPLES): ?Telemetry => TelemetryFactory::create($enabled, $key, 'https://t.example', $summaries, $mode, 'store', $this->logger, $this->clock, $sapi, new FakePoster());
        self::assertInstanceOf(InProcessTelemetry::class, $make('cli'));
        self::assertInstanceOf(InProcessTelemetry::class, $make('phpdbg'));
        self::assertNull($make('cli', enabled: false));
        self::assertNull($make('cli', key: null), 'no SDK key: nothing to attribute the data to');
        self::assertNull($make('cli', summaries: false, mode: Telemetry::MODE_NONE), 'nothing to collect');
        if (ApcuStore::available()) {
            self::assertInstanceOf(ApcuTelemetry::class, $make('fpm-fcgi'));
        } else {
            self::assertNull($make('fpm-fcgi'), 'FPM without APCu: off');
            self::assertStringContainsString('telemetry is off', $this->logger->records[0]['message'] ?? '');
        }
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
}
