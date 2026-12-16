<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Chaos;

use PHPUnit\Framework\TestCase;
use Quonfig\Chaos\Injections;
use Quonfig\Chaos\InvalidExpectation;

/**
 * Each failover-rig inject alias faults the primary leg and clears itself
 * after its own duration (sdk-ruby failover_apply_inject; sdk-go
 * applyFailoverInject). The PHP runner is single-threaded, so the apply and
 * the restore are both planned as timed steps.
 */
final class InjectionsTest extends TestCase
{
    public function testPlansApplyAndRestoreForEveryAlias(): void
    {
        $steps = Injections::plan([
            ['at_ms' => 0, 'inject' => ['name' => 'primary_dead', 'primary_refused_ms' => 15000]],
            ['at_ms' => 5000, 'inject' => ['name' => 'primary_hung', 'primary_hang_ms' => 30000]],
            ['at_ms' => 0, 'inject' => ['name' => 'primary_slow', 'primary_latency_ms' => 3000]],
            ['at_ms' => 2000, 'inject' => ['name' => 'sse_dead', 'sse_down_ms' => 20000]],
        ]);

        self::assertSame([
            [0, 'http', 'disable', null],
            [0, 'http', 'add_toxic', ['name' => 'primary_slow', 'type' => 'latency', 'stream' => 'downstream', 'attributes' => ['latency' => 3000]]],
            [2000, 'sse', 'disable', null],
            [3000, 'http', 'remove_toxic', ['name' => 'primary_slow']],
            [5000, 'http', 'add_toxic', ['name' => 'primary_hung', 'type' => 'timeout', 'stream' => 'downstream', 'attributes' => ['timeout' => 30000]]],
            [15000, 'http', 'enable', null],
            [22000, 'sse', 'enable', null],
            [35000, 'http', 'remove_toxic', ['name' => 'primary_hung']],
        ], array_map(static fn($s): array => [$s->atMs, $s->proxy, $s->action, $s->toxic], $steps));
        self::assertTrue($steps[0]->preInit, 'at_ms 0 is applied before the client starts');
        self::assertFalse($steps[3]->preInit, 'a restore is never pre-init');
    }

    public function testAnUnknownInjectShapeFailsTheRun(): void
    {
        $this->expectException(InvalidExpectation::class);
        $this->expectExceptionMessage('unhandled shape');
        Injections::plan([['at_ms' => 0, 'inject' => ['name' => 'x', 'primary_flap_ms' => 10]]]);
    }

    public function testANonClearingEventFailsTheRun(): void
    {
        $this->expectException(InvalidExpectation::class);
        Injections::plan([['at_ms' => 0, 'clear' => 'http']]);
    }
}
