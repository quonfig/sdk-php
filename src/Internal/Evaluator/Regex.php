<?php

declare(strict_types=1);

namespace Quonfig\Internal\Evaluator;

/**
 * PROP_MATCHES / PROP_DOES_NOT_MATCH through PCRE, read like Go's RE2
 * unanchored search (plan section 7; dialect: ITD tests/regex/dialect.yaml,
 * probed in tests/Unit/Internal/RegexDialectProbeTest.php):
 *   - delimiter \x01, which no pattern contains, so / and # need no escaping;
 *   - `u`: UTF-8, `.` is one code point; `D`: `$` is the end of the string
 *     only, never before a final newline;
 *   - a subject that is not valid UTF-8 is searched with each invalid byte
 *     read as U+FFFD, as RE2 does (PCRE would refuse it).
 *
 * @internal
 */
final class Regex
{
    private const DELIMITER = "\x01";

    /** @var array<string, string|false> pattern -> delimited form, false when unusable */
    private static array $compiled = [];

    private function __construct() {}

    /** One well-formed UTF-8 sequence (as Go's utf8.DecodeRune accepts), or any single byte. */
    private const UTF8_SCAN = '/([\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})|./s';

    /**
     * Whether $pattern matches anywhere in $subject; null when the search
     * could not run (an invalid pattern, a backtrack or JIT limit). Callers
     * make BOTH operators false on null: an error is never "no match".
     */
    public static function matches(string $pattern, string $subject): ?bool
    {
        $delimited = self::$compiled[$pattern] ??= self::delimit($pattern);
        if ($delimited === false) {
            return null;
        }
        $result = @preg_match($delimited, $subject);
        if ($result === false && preg_last_error() === PREG_BAD_UTF8_ERROR) {
            $result = @preg_match($delimited, self::scrub($subject));
        }

        return $result === false ? null : $result === 1;
    }

    /** $subject with each byte that is not part of valid UTF-8 replaced by U+FFFD. */
    private static function scrub(string $subject): string
    {
        return (string) preg_replace_callback(
            self::UTF8_SCAN,
            static fn(array $m): string => $m[1] ?? "\u{FFFD}",
            $subject,
            -1,
            $count,
            PREG_UNMATCHED_AS_NULL,
        );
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
