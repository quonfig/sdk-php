<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Chaos;

use PHPUnit\Framework\TestCase;
use Quonfig\Chaos\Expectations;
use Quonfig\Chaos\ExpectationState;
use Quonfig\Chaos\InvalidExpectation;

/**
 * Port of sdk-ruby chaos/expectations.rb and its tests: the ITD chaos
 * README "Timeline rules (every harness)".
 */
final class ExpectationsTest extends TestCase
{
    public function testRejectsAnUnknownExpectationKeyNamingIt(): void
    {
        $this->expectException(InvalidExpectation::class);
        $this->expectExceptionMessage('unknown expectation key(s) within');
        Expectations::validate(['tests' => [['name' => 'x', 'expectations' => [['within' => 1, 'assert' => 'client.ready() == true']]]]], 'f.yaml');
    }

    public function testRejectsAMalformedNotApplicable(): void
    {
        $this->expectException(InvalidExpectation::class);
        $this->expectExceptionMessage('not_applicable.when');
        Expectations::validate(['tests' => [['name' => 'x', 'expectations' => [['within_ms' => 1, 'assert' => 'a', 'not_applicable' => ['when' => 'later', 'reason' => 'r']]]]]], 'f.yaml');
    }

    public function testAcceptsTheKnownKeys(): void
    {
        Expectations::validate(['tests' => [['name' => 'x', 'expectations' => [[
            'within_ms' => 10, 'after_ms' => 1, 'must_hold_for_ms' => 2, 'assert' => 'a',
            'not_applicable' => ['when' => 'no_client_object_while_init_pending', 'reason' => 'because'],
        ]]]]], 'f.yaml');
        $this->addToAssertionCount(1);
    }

    public function testPassesOnTheFirstTrueSampleWithNoHold(): void
    {
        $s = new ExpectationState(0, ['within_ms' => 4000, 'assert' => 'a']);
        Expectations::step($s, 100, 100, static fn(): array => [false, 'no']);
        self::assertFalse($s->terminal());
        Expectations::step($s, 300, 300, static fn(): array => [true, '']);
        self::assertTrue($s->passed);
        self::assertSame(300, $s->hitAt);
    }

    public function testFailsPastWithinMs(): void
    {
        $s = new ExpectationState(0, ['within_ms' => 4000, 'assert' => 'a']);
        Expectations::step($s, 4001, 4001, static fn(): array => [false, 'still no']);
        self::assertTrue($s->failed);
        self::assertStringContainsString('FAIL', Expectations::describe($s));
        self::assertStringContainsString('still no', Expectations::describe($s));
    }

    public function testDoesNotEvaluateBeforeAfterMs(): void
    {
        $s = new ExpectationState(0, ['within_ms' => 10000, 'after_ms' => 4000, 'must_hold_for_ms' => 1000, 'assert' => 'a']);
        $called = 0;
        $eval = static function () use (&$called): array {
            ++$called;

            return [true, ''];
        };
        Expectations::step($s, 3999, 3999, $eval);
        self::assertSame(0, $called);
        self::assertNull($s->heldSince);
        Expectations::step($s, 4000, 4000, $eval);
        self::assertSame(1, $called);
        self::assertFalse($s->passed);
        Expectations::step($s, 5000, 5000, $eval);
        self::assertTrue($s->passed);
        self::assertSame(4000, $s->hitAt);
        self::assertSame(5000, $s->passedAt);
    }

    public function testAFalseSampleResetsTheHold(): void
    {
        $s = new ExpectationState(0, ['within_ms' => 10000, 'must_hold_for_ms' => 1000, 'assert' => 'a']);
        Expectations::step($s, 0, 0, static fn(): array => [true, '']);
        Expectations::step($s, 500, 500, static fn(): array => [false, 'blip']);
        Expectations::step($s, 900, 900, static fn(): array => [true, '']);
        Expectations::step($s, 1500, 1500, static fn(): array => [true, '']);
        self::assertFalse($s->passed);
        Expectations::step($s, 1900, 1900, static fn(): array => [true, '']);
        self::assertTrue($s->passed);
        self::assertSame(900, $s->hitAt);
    }

    public function testAHoldThatCannotCompleteByWithinMsFails(): void
    {
        $s = new ExpectationState(0, ['within_ms' => 2000, 'must_hold_for_ms' => 1500, 'assert' => 'a']);
        Expectations::step($s, 1000, 1000, static fn(): array => [true, '']);
        Expectations::step($s, 1999, 1999, static fn(): array => [true, '']);
        self::assertFalse($s->terminal(), 'still inside within_ms, hold 999ms of 1500ms');
        Expectations::step($s, 2001, 2001, static fn(): array => [true, '']);
        self::assertTrue($s->failed, 'past within_ms with the hold at 1001ms of 1500ms');
    }

    public function testFinalizeFailsAnUnsettledExpectation(): void
    {
        $s = new ExpectationState(0, ['within_ms' => 20000, 'must_hold_for_ms' => 15000, 'assert' => 'a']);
        Expectations::step($s, 1000, 1000, static fn(): array => [true, '']);
        Expectations::finalize($s);
        self::assertTrue($s->failed);
    }

    public function testNotApplicableWhenNoClientWhilePendingForTheWholeWindow(): void
    {
        $s = new ExpectationState(0, ['within_ms' => 1000, 'assert' => 'a', 'not_applicable' => ['when' => 'no_client_object_while_init_pending', 'reason' => 'why']]);
        Expectations::step($s, 500, 500, static fn(): array => [false, ''], false, 'pending');
        Expectations::step($s, 1001, 1001, static fn(): array => [false, ''], false, 'pending');
        self::assertTrue($s->notApplicable);
        self::assertStringContainsString('NOT_APPLICABLE', Expectations::describe($s));
    }
}
