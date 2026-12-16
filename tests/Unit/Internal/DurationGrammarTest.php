<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Duration;
use Quonfig\Tests\Support\Itd;

/**
 * The shared ISO 8601 duration grammar, ITD tests/duration/grammar.yaml (the
 * "tests/duration" suite of the plan's P3; sdk-go duration_grammar_test.go).
 *
 * The fixture has a fixed flat shape, so it is read with a strict line
 * reader instead of a YAML dependency: every line is a comment, a blank, a
 * section header or a list entry of that section's shape. Any other line
 * fails the test, so a fixture change can't be skipped silently.
 */
final class DurationGrammarTest extends TestCase
{
    /** @var array{valid: list<array{string, int}>, invalid: list<string>}|null */
    private static ?array $fixture = null;

    /** @return array{valid: list<array{string, int}>, invalid: list<string>} */
    private static function fixture(): array
    {
        if (self::$fixture !== null) {
            return self::$fixture;
        }
        $lines = file(Itd::path('tests/duration/grammar.yaml'), FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        $valid = [];
        $invalid = [];
        $section = null;
        foreach ($lines as $n => $line) {
            $where = 'grammar.yaml line ' . ($n + 1) . ': ' . $line;
            if (preg_match('/^\s*(#.*)?$/D', $line) === 1) {
                continue;
            }
            if (preg_match('/^(valid|invalid):\s*$/D', $line, $m) === 1) {
                $section = $m[1];
                continue;
            }
            if ($section === 'valid' && preg_match('/^\s+- \{ value: ("(?:[^"\\\\]|\\\\.)*"), millis: (\d+) \}\s*$/D', $line, $m) === 1) {
                $valid[] = [self::quoted($m[1], $where), (int) $m[2]];
                continue;
            }
            if ($section === 'invalid' && preg_match('/^\s+- ("(?:[^"\\\\]|\\\\.)*")\s*(#.*)?$/D', $line, $m) === 1) {
                $invalid[] = self::quoted($m[1], $where);
                continue;
            }
            self::fail("unrecognised fixture line, update DurationGrammarTest: {$where}");
        }
        self::assertGreaterThanOrEqual(15, \count($valid), 'valid entries read');
        self::assertGreaterThanOrEqual(15, \count($invalid), 'invalid entries read');

        return self::$fixture = ['valid' => $valid, 'invalid' => $invalid];
    }

    /** A YAML double-quoted scalar; its escapes are a subset of JSON's here. */
    private static function quoted(string $literal, string $where): string
    {
        $s = json_decode($literal);
        if (!\is_string($s)) {
            self::fail("cannot read quoted string: {$where}");
        }

        return $s;
    }

    /** @return iterable<string, array{string, int}> */
    public static function valid(): iterable
    {
        foreach (self::fixture()['valid'] as [$value, $millis]) {
            yield json_encode($value, JSON_THROW_ON_ERROR) => [$value, $millis];
        }
    }

    #[DataProvider('valid')]
    public function testValidDurationParsesToItsMillis(string $value, int $millis): void
    {
        self::assertSame($millis, Duration::parseMillis($value));
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        foreach (self::fixture()['invalid'] as $value) {
            yield json_encode($value, JSON_THROW_ON_ERROR) => [$value];
        }
    }

    #[DataProvider('invalid')]
    public function testInvalidDurationIsRejected(string $value): void
    {
        try {
            $got = Duration::parseMillis($value);
        } catch (\InvalidArgumentException $e) {
            // The message never quotes the input.
            self::assertStringNotContainsString(\strlen(trim($value)) >= 3 ? $value : "\0", $e->getMessage());

            return;
        }
        self::fail("accepted {$value} as {$got} ms");
    }
}
