<?php

declare(strict_types=1);

namespace Quonfig\Internal\Evaluator;

/**
 * PROP_MATCHES / PROP_DOES_NOT_MATCH through PCRE, read like Go's RE2
 * unanchored search (plan section 7; dialect: ITD tests/regex/dialect.yaml,
 * probed in tests/Unit/Internal/RegexDialectProbeTest.php):
 *   - delimiter \x01, which no pattern contains, so / and # need no escaping;
 *   - `u`: UTF-8, `.` is one code point; `D`: `$` is the end of the string
 *     only, never before a final newline.
 *
 * @internal
 */
final class Regex
{
    private const DELIMITER = "\x01";

    /** @var array<string, string|false> pattern -> delimited form, false when unusable */
    private static array $compiled = [];

    private function __construct() {}

    /**
     * Whether $pattern matches anywhere in $subject; null when the search
     * could not run (an invalid pattern, an invalid UTF-8 subject, a
     * backtrack or JIT limit). Callers make BOTH operators false on null:
     * an error is never "no match".
     */
    public static function matches(string $pattern, string $subject): ?bool
    {
        $delimited = self::$compiled[$pattern] ??= self::delimit($pattern);
        if ($delimited === false) {
            return null;
        }
        $result = @preg_match($delimited, $subject);

        return $result === false ? null : $result === 1;
    }

    private static function delimit(string $pattern): string|false
    {
        if (str_contains($pattern, self::DELIMITER)) {
            return false;
        }
        if (\count(self::$compiled) >= 1000) {
            self::$compiled = [];
        }

        return self::DELIMITER . $pattern . self::DELIMITER . 'uD';
    }
}
