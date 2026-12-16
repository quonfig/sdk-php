<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Duration;

/** Port of sdk-go duration.go (grammar: ITD tests/duration/grammar.yaml). */
final class DurationTest extends TestCase
{
    /** @return iterable<array{string, int}> */
    public static function valid(): iterable
    {
        yield ['PT0.2S', 200];
        yield ['PT90S', 90000];
        yield ['PT30M', 1800000];
        yield ['P1DT6H2M1.5S', 108121500];
        yield ['P0D', 0];
        yield ['PT1.005S', 1005];
        yield ['PT0.0005S', 1];
        yield ['PT0.0004S', 0];
        yield ['P36500D', 36500 * 86400 * 1000];
    }

    #[DataProvider('valid')]
    public function testParsesToMilliseconds(string $iso, int $ms): void
    {
        self::assertSame($ms, Duration::parseMillis($iso));
    }

    /** @return iterable<array{string}> */
    public static function invalid(): iterable
    {
        yield ['30s'];
        yield ['PT0.5H'];
        yield ['P1DT'];
        yield ['P'];
        yield ['PT'];
        yield [''];
        yield ['garbage'];
        yield ["PT1S\n"];
        yield ['P1W'];
        yield ['PT1.0000000001S'];
        yield ['P36500DT0.001S'];
        yield ['P36501D'];
        yield ['PT99999999999999999999S'];
    }

    #[DataProvider('invalid')]
    public function testRejects(string $iso): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Duration::parseMillis($iso);
    }
}
