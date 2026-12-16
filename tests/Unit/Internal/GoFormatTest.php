<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quonfig\Internal\GoFormat;

/**
 * The string forms sdk-go gives a context value: hashInputString()
 * (evalcore/weighted.go, the weighted-rollout hash input) and ToString()
 * (evalcore/operators.go, the string operators). Expected values were
 * produced by running those Go functions (go1.26) on the same inputs.
 */
final class GoFormatTest extends TestCase
{
    /** @return iterable<string, array{float, string, string}> input, hashInputString, ToString */
    public static function floats(): iterable
    {
        yield 'zero' => [0.0, '0', '0'];
        yield 'negative zero' => [-0.0, '0', '0'];
        yield 'one' => [1.0, '1', '1'];
        yield 'minus one' => [-1.0, '-1', '-1'];
        yield 'whole million-ish' => [1234567.0, '1234567', '1234567'];
        yield '1e20' => [1e20, '100000000000000000000', '1e+20'];
        yield '1e21' => [1e21, '1e+21', '1e+21'];
        yield '-1e21' => [-1e21, '-1e+21', '-1e+21'];
        yield '2e21' => [2e21, '2e+21', '2e+21'];
        yield '1.5' => [1.5, '1.5', '1.5'];
        yield '0.1' => [0.1, '0.1', '0.1'];
        yield '0.0001' => [0.0001, '0.0001', '0.0001'];
        yield '1e-5' => [0.00001, '1e-05', '1e-05'];
        yield '1e-7' => [1e-7, '1e-07', '1e-07'];
        yield 'fraction above 1e6' => [123456789.125, '1.23456789125e+08', '1.23456789125e+08'];
        yield '1.5e300' => [1.5e300, '1.5e+300', '1.5e+300'];
        yield '-2.5e-10' => [-2.5e-10, '-2.5e-10', '-2.5e-10'];
        yield '2^53' => [9007199254740992.0, '9007199254740992', '9.007199254740992e+15'];
        yield '1e100' => [1e100, '1e+100', '1e+100'];
        yield 'pi-ish' => [3.14159, '3.14159', '3.14159'];
        yield '100.5' => [100.5, '100.5', '100.5'];
        yield 'whole 1.23e19' => [12345678901234567890.0, '12345678901234567000', '1.2345678901234567e+19'];
        yield '0.000123' => [0.000123, '0.000123', '0.000123'];
        yield '123456.5' => [123456.5, '123456.5', '123456.5'];
        yield '1234567.5' => [1234567.5, '1.2345675e+06', '1.2345675e+06'];
        yield '999999.5' => [999999.5, '999999.5', '999999.5'];
        yield '1e15+0.5' => [1e15 + 0.5, '1.0000000000000005e+15', '1.0000000000000005e+15'];
        yield 'smallest subnormal' => [5e-324, '5e-324', '5e-324'];
        yield 'max float' => [1.7976931348623157e308, '1.7976931348623157e+308', '1.7976931348623157e+308'];
        yield '4.35' => [4.35, '4.35', '4.35'];
        yield '1e6' => [1e6, '1000000', '1000000'];
        yield '1e5' => [1e5, '100000', '100000'];
    }

    #[DataProvider('floats')]
    public function testHashInputStringOfAFloatMatchesGo(float $f, string $hashInput, string $toString): void
    {
        self::assertSame($hashInput, GoFormat::hashInputString($f));
    }

    #[DataProvider('floats')]
    public function testOperatorStringOfAFloatMatchesGo(float $f, string $hashInput, string $toString): void
    {
        self::assertSame($toString, GoFormat::operatorString($f));
    }

    public function testHashInputStringOfOtherTypes(): void
    {
        // PHP's (string) true is "1"; Go's %v is "true".
        self::assertSame('true', GoFormat::hashInputString(true));
        self::assertSame('false', GoFormat::hashInputString(false));
        self::assertSame('42', GoFormat::hashInputString(42));
        self::assertSame('-9223372036854775808', GoFormat::hashInputString(PHP_INT_MIN));
        self::assertSame('user-1', GoFormat::hashInputString('user-1'));
        self::assertSame('', GoFormat::hashInputString(''));
    }

    public function testOperatorStringOfOtherTypes(): void
    {
        self::assertSame('', GoFormat::operatorString(null));
        self::assertSame('true', GoFormat::operatorString(true));
        self::assertSame('7', GoFormat::operatorString(7));
        self::assertSame('[a 1 true]', GoFormat::operatorString(['a', 1, true]));
    }

    public function testFormatVOfANonEmptyObjectIsAMap(): void
    {
        // Go: fmt.Sprintf("%v", map[string]any{"0": "a", "1": "b"}).
        self::assertSame('map[0:a 1:b]', GoFormat::formatV((object) ['0' => 'a', '1' => 'b']));
        self::assertSame('map[]', GoFormat::formatV(new \stdClass()));
    }
}
