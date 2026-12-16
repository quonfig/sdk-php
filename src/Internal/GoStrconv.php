<?php

declare(strict_types=1);

namespace Quonfig\Internal;

/**
 * The parts of Go's strconv the SDK needs, so a stored or ENV_VAR-provided
 * value parses (or fails) exactly as in sdk-go.
 *
 * @internal
 */
final class GoStrconv
{
    private function __construct() {}

    /** strconv.ParseInt(s, 10, 64): optional sign, ASCII digits, in int64. */
    public static function parseInt(string $s): ?int
    {
        if (preg_match('/^[+-]?[0-9]+$/D', $s) !== 1) {
            return null;
        }
        $negative = $s[0] === '-';
        $digits = ltrim(ltrim($s, '+-'), '0');
        if ($digits === '') {
            return 0;
        }
        $limit = $negative ? '9223372036854775808' : '9223372036854775807';
        if (\strlen($digits) > 19 || (\strlen($digits) === 19 && strcmp($digits, $limit) > 0)) {
            return null;
        }
        if ($negative && $digits === '9223372036854775808') {
            return PHP_INT_MIN;
        }

        return $negative ? -(int) $digits : (int) $digits;
    }

    /**
     * strconv.ParseFloat(s, 64) for decimal input: optional sign, digits
     * with an optional point and exponent, or inf/infinity/nan (any case).
     * Out of range is a failure, as in Go. Hex floats and underscores are
     * not accepted.
     */
    public static function parseFloat(string $s): ?float
    {
        if (preg_match('/^[+-]?(?:inf|infinity)$/Di', $s) === 1) {
            return $s[0] === '-' ? -INF : INF;
        }
        if (preg_match('/^[+-]?nan$/Di', $s) === 1) {
            return NAN;
        }
        if (preg_match('/^[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $s) !== 1) {
            return null;
        }
        $f = (float) $s;

        return is_finite($f) ? $f : null;
    }

    /** strconv.ParseBool. */
    public static function parseBool(string $s): ?bool
    {
        return match ($s) {
            '1', 't', 'T', 'TRUE', 'true', 'True' => true,
            '0', 'f', 'F', 'FALSE', 'false', 'False' => false,
            default => null,
        };
    }
}
