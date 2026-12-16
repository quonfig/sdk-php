<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Evaluator\ContextSet;

final class ContextSetTest extends TestCase
{
    public function testLookupSplitsAtTheFirstDot(): void
    {
        $ctx = ContextSet::from(['user' => ['a.b' => 1, 'key' => 'u1'], '' => ['email' => 'x@y.z']]);

        self::assertSame([true, 1], $ctx->get('user.a.b'));
        self::assertSame([true, 'u1'], $ctx->get('user.key'));
        self::assertSame([true, 'x@y.z'], $ctx->get('email'), 'no dot reads the unnamed context');
        self::assertSame([false, null], $ctx->get('user.missing'));
        self::assertSame([false, null], $ctx->get('team.key'));
    }

    public function testANullPropertyExists(): void
    {
        self::assertSame([true, null], ContextSet::from(['user' => ['k' => null]])->get('user.k'));
    }

    public function testMergeReplacesAWholeNamedContext(): void
    {
        $global = ContextSet::from(['user' => ['key' => 'g', 'plan' => 'pro'], 'device' => ['os' => 'ios']]);
        $merged = $global->mergedWith(ContextSet::from(['user' => ['key' => 'c']]));

        self::assertSame([true, 'c'], $merged->get('user.key'));
        self::assertSame([false, null], $merged->get('user.plan'));
        self::assertSame([true, 'ios'], $merged->get('device.os'));
    }

    public function testRejectsANonArrayNamedContext(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ContextSet::from(['user' => 'u1']);
    }
}
