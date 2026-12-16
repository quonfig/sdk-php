<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Evaluator\Regex;

/** PROP_MATCHES contract (plan section 7). null = the pattern could not run. */
final class RegexTest extends TestCase
{
    public function testUnanchoredSearch(): void
    {
        self::assertTrue(Regex::matches('b+', 'abbbc'));
        self::assertFalse(Regex::matches('^b', 'abc'));
    }

    public function testSlashAndHashNeedNoEscaping(): void
    {
        self::assertTrue(Regex::matches('a/b#c', 'xa/b#cx'));
    }

    public function testDollarIsEndOfStringOnly(): void
    {
        self::assertFalse(Regex::matches('abc$', "abc\n"));
        self::assertTrue(Regex::matches('abc$', 'abc'));
    }

    public function testDotMatchesOneCodepoint(): void
    {
        self::assertTrue(Regex::matches('^caf.$', 'café'));
    }

    public function testAnInvalidPatternIsAnErrorNotANoMatch(): void
    {
        self::assertNull(Regex::matches('(abc', 'abc'));
        self::assertNull(Regex::matches('a{2}{3}', 'aaaaaa'));
    }

    public function testAnInvalidUtf8SubjectIsAnError(): void
    {
        self::assertNull(Regex::matches('a', "a\xff"));
    }

    public function testTheDelimiterCannotBeInjected(): void
    {
        self::assertNull(Regex::matches("a\x01e", 'ae'));
    }
}
