<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal\Telemetry;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Telemetry\Window;

/** The aggregators of one window, their caps and the cross-request merge (sdk-go internal/telemetry). */
final class WindowTest extends TestCase
{
    private const NOW = 1_800_000_000.0;

    private static function eval(Window $w, string $id, int $rule = 0, string $value = 'v', int $count = 1): void
    {
        $w->recordEvaluation($id, "key-{$id}", 'config', $rule, 0, ['string' => $value], $value, 2, 1000, $count);
    }

    public function testSummariesGroupByConfigRuleWeightedAndValue(): void
    {
        $w = new Window();
        self::eval($w, 'a');
        self::eval($w, 'a');
        self::eval($w, 'a', 1);
        self::eval($w, 'b');
        $events = $w->drainEvents(self::NOW);
        self::assertCount(1, $events);
        $summaries = $events[0]['summaries']['summaries'];
        self::assertCount(2, $summaries, 'one summary per key');
        $counts = [];
        foreach ($summaries as $s) {
            foreach ($s['counters'] as $c) {
                $counts[$s['key'] . '/' . $c['conditionalValueIndex']] = $c['count'];
                self::assertArrayNotHasKey('weightedValueIndex', $c, 'weightedValueIndex 0 is omitted, as in Go');
                self::assertSame(0, $c['configRowIndex']);
            }
        }
        self::assertSame(['key-a/0' => 2, 'key-a/1' => 1, 'key-b/0' => 1], $counts);
        self::assertSame(1000, $events[0]['summaries']['start']);
        self::assertTrue($w->isEmpty(), 'drain resets the window');
    }

    public function testSummaryCapDropsNewCountersButKeepsCountingOld(): void
    {
        $w = new Window(maxSummaries: 2);
        self::eval($w, 'a');
        self::eval($w, 'b');
        self::eval($w, 'c');
        self::eval($w, 'a');
        $counters = array_merge(...array_map(static fn(array $s): array => $s['counters'], $w->drainEvents(self::NOW)[0]['summaries']['summaries']));
        self::assertSame(['a' => 2, 'b' => 1], array_column(array_map(static fn(array $c): array => ['id' => $c['configId'], 'n' => $c['count']], $counters), 'n', 'id'));
    }

    public function testShapesInferFieldTypesAndCapFields(): void
    {
        $w = new Window(maxShapeFields: 3);
        $w->recordShapes(['user' => ['name' => 'a', 'age' => 3, 'score' => 1.5, 'admin' => true], 'team' => ['tags' => ['x'], 'meta' => ['a' => 1], 'none' => null]]);
        $events = $w->drainEvents(self::NOW);
        $shapes = [];
        foreach ($events[0]['contextShapes']['shapes'] as $s) {
            $shapes[$s['name']] = (array) $s['fieldTypes'];
        }
        self::assertSame(['user' => ['name' => 2, 'age' => 1, 'score' => 4]], $shapes, 'the cap keeps the first 3 fields');

        $w = new Window();
        $w->recordShapes(['c' => ['bool' => false, 'list' => [1, 2], 'map' => ['a' => 1], 'null' => null, 'emptyList' => []]]);
        $fields = (array) $w->drainEvents(self::NOW)[0]['contextShapes']['shapes'][0]['fieldTypes'];
        self::assertSame(['bool' => 5, 'list' => 10, 'map' => 2, 'null' => 2, 'emptyList' => 10], $fields);
    }

    public function testExamplesNeedAKeyAndAreRateLimitedPerHour(): void
    {
        $w = new Window();
        $w->recordExample(['user' => ['name' => 'no key']], self::NOW);
        $w->recordExample(['user' => ['key' => '']], self::NOW);
        self::assertTrue($w->isEmpty(), 'no key or trackingId: not an example');

        $w->recordExample(['user' => ['key' => 'u1', 'name' => 'first']], self::NOW);
        $w->recordExample(['user' => ['key' => 'u1', 'name' => 'second']], self::NOW);
        $w->recordExample(['device' => ['trackingId' => 't1']], self::NOW);
        $examples = $w->drainEvents(self::NOW)[0]['exampleContexts']['examples'];
        self::assertCount(2, $examples);
        self::assertSame('first', ((array) $examples[0]['contextSet']['contexts'][0]['values'])['name'], 'the first example of a group wins');

        $w->recordExample(['user' => ['key' => 'u1']], self::NOW + 3599);
        self::assertTrue($w->isEmpty(), 'one example per group key per hour, across windows');
        $w->recordExample(['user' => ['key' => 'u1']], self::NOW + 3600);
        self::assertFalse($w->isEmpty(), 'an hour later it is sent again');
    }

    public function testDrainPrunesExpiredSeenEntries(): void
    {
        $w = new Window();
        $w->recordExample(['user' => ['key' => 'u1']], self::NOW);
        $w->drainEvents(self::NOW);
        self::assertCount(1, $w->seen);
        $w->drainEvents(self::NOW + 3600);
        self::assertSame([], $w->seen);
    }

    public function testFailoverCountersAreSentOnlyWhenNonZero(): void
    {
        $w = new Window();
        $w->recordFailover('nonsense', 5);
        self::assertTrue($w->isEmpty());
        $w->recordFailover('hedgeFired', 5);
        $w->recordFailover('resolvedFromSecondary', 6);
        $w->recordFailover('resolvedFromSecondary', 7);
        $event = $w->drainEvents(self::NOW)[0]['failover'];
        self::assertSame(['start' => 5, 'end' => 1_800_000_000_000, 'hedgeFired' => 1, 'guardRejected' => 0, 'resolvedFromPrimary' => 0, 'resolvedFromSecondary' => 2, 'resolvedFromLkg' => 0], $event);
    }

    public function testMergeAddsCountsUnionsShapesAndRateLimitsExamples(): void
    {
        $shared = new Window();
        $a = new Window();
        self::eval($a, 'x', count: 2);
        $a->recordShapes(['user' => ['name' => 'a']]);
        $a->recordExample(['user' => ['key' => 'u1']], self::NOW);
        $a->recordFailover('guardRejected', 10);
        $b = new Window();
        self::eval($b, 'x', count: 3);
        $b->recordShapes(['user' => ['age' => 1]]);
        $b->recordExample(['user' => ['key' => 'u1', 'other' => true]], self::NOW);

        $shared->merge($a, self::NOW);
        $shared->merge($b, self::NOW);
        $shared = unserialize(serialize($shared), ['allowed_classes' => [Window::class]]);
        self::assertInstanceOf(Window::class, $shared, 'a window survives serialize() (the APCu form)');

        $events = $shared->drainEvents(self::NOW);
        $byKind = [];
        foreach ($events as $e) {
            $byKind[array_key_first($e)] = $e[array_key_first($e)];
        }
        self::assertSame(5, $byKind['summaries']['summaries'][0]['counters'][0]['count']);
        self::assertSame(['name' => 2, 'age' => 1], (array) $byKind['contextShapes']['shapes'][0]['fieldTypes']);
        self::assertCount(1, $byKind['exampleContexts']['examples'], 'two requests, one context group: one example');
        self::assertSame(1, $byKind['failover']['guardRejected']);
    }

    public function testMergeOfAnEarlierWindowWithOnlyKnownGroupsLowersTheStart(): void
    {
        $shared = new Window();
        $shared->recordEvaluation('id-a', 'flag.a', 'feature_flag', 0, 0, ['bool' => true], 'true', 2, 5000);
        $late = new Window(); // a late slot: same counter group, recorded earlier
        $late->recordEvaluation('id-a', 'flag.a', 'feature_flag', 0, 0, ['bool' => true], 'true', 2, 1000);
        $shared->merge($late, 6.0);
        self::assertSame(1000, $shared->summaryStart, 'the merged window covers the earlier evaluation');
    }
}
