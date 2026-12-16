<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Chaos;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quonfig\Chaos\Expressions;
use Quonfig\Chaos\Probe;

final class ExpressionsTest extends TestCase
{
    private static function probe(): Probe
    {
        return new class implements Probe {
            public function ready(): bool
            {
                return true;
            }

            public function resolvedFrom(): string
            {
                return 'secondary';
            }

            public function heldGeneration(): int
            {
                return 42;
            }

            public function configInstallCount(): int
            {
                return 1;
            }

            public function logCount(string $level, string $pattern): int
            {
                $lines = [['warn', '[quonfig] init: config not loaded yet'], ['error', '[quonfig] refresh failed'], ['info', '[quonfig] init ok']];
                $n = 0;
                foreach ($lines as [$lvl, $msg]) {
                    if ($lvl === $level && preg_match($pattern, $msg) === 1) {
                        ++$n;
                    }
                }

                return $n;
            }
        };
    }

    /** @return iterable<string, array{string, bool}> */
    public static function cases(): iterable
    {
        yield 'ready' => ['client.ready() == true', true];
        yield 'not ready' => ['client.ready() == false', false];
        yield 'resolvedFrom ==' => ["client.resolvedFrom() == 'secondary'", true];
        yield 'resolvedFrom !=' => ["client.resolvedFrom() != 'secondary'", false];
        yield 'held ==' => ['client.heldGeneration() == 42', true];
        yield 'held >=' => ['client.heldGeneration() >= 41', true];
        yield 'held <' => ['client.heldGeneration() < 42', false];
        yield 'installs <=' => ['client.configInstallCount() <= 1', true];
        yield 'installs ==' => ['client.configInstallCount() == 2', false];
        yield 'AND' => ["client.ready() == true AND client.resolvedFrom() == 'secondary' AND client.heldGeneration() == 42", true];
        yield 'AND one false' => ["client.ready() == true AND client.resolvedFrom() == 'primary'", false];
        yield 'OR' => ["client.resolvedFrom() == 'primary' OR client.heldGeneration() == 42", true];
        yield 'sdkLog warn matches' => ["client.sdkLog('warn', /\\[quonfig\\] init/) == 1", true];
        yield 'sdkLog warn zero' => ["client.sdkLog('warn', /\\[quonfig\\] init/) == 0", false];
        yield 'sdkLog error init zero' => ["client.sdkLog('error', /\\[quonfig\\] init/) == 0", true];
        yield 'sdkLog case-insensitive' => ["client.sdkLog('warn', /\\[QUONFIG\\] INIT/i) >= 1", true];
        yield 'sdkLog slash in pattern' => ["client.sdkLog('info', /init ok|a~b/) == 1", true];
        yield 'empty' => ['', true];
    }

    #[DataProvider('cases')]
    public function testEvaluates(string $expr, bool $want): void
    {
        [$ok, $why] = Expressions::evaluate($expr, self::probe());
        self::assertSame($want, $ok, $why);
    }

    public function testAnUnrecognizedLeafFailsAndSaysSo(): void
    {
        [$ok, $why] = Expressions::evaluate('client.somethingElse() == 1', self::probe());
        self::assertFalse($ok);
        self::assertStringContainsString('unrecognized expression', $why);
    }

    public function testSseFailoverIsNotAnswered(): void
    {
        // sdk-php v1 has no SSE: the probe must not answer the expected
        // default (README rule 5), so the leaf fails.
        [$ok, $why] = Expressions::evaluate('client.sseFailedOverToSecondary() == false', self::probe());
        self::assertFalse($ok);
        self::assertStringContainsString('no SSE', $why);
    }

    public function testReasonsNameTheObservedValues(): void
    {
        [, $why] = Expressions::evaluate('client.heldGeneration() == 41 AND client.ready() == true', self::probe());
        self::assertStringContainsString('heldGeneration=42 == 41', $why);
    }
}
