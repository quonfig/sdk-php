<?php

declare(strict_types=1);

namespace Quonfig\Internal;

/**
 * The string forms sdk-go gives a context value, so PHP hashes and compares
 * exactly like Go (plan section 7).
 *
 * @internal
 */
final class GoFormat
{
    /** 2^53: below it every whole float is an exact integer. */
    private const MAX_EXACT_FLOAT_INT = 9007199254740992.0;

    private function __construct() {}

    /**
     * sdk-go evalcore/weighted.go hashInputString(): the weighted-rollout
     * hash input. A whole float with |x| < 1e21 is plain digits ("-0" is
     * "0"); everything else is Go's %v (bools "true"/"false", never PHP's
     * "1"/"").
     */
    public static function hashInputString(mixed $value): string
    {
        if (\is_float($value) && is_finite($value) && $value === floor($value) && abs($value) < 1e21) {
            if ($value == 0.0) {
                return '0';
            }
            [$digits, $exp] = self::shortestDigits(abs($value));

            return ($value < 0 ? '-' : '') . self::fixed($digits, $exp);
        }

        return self::formatV($value);
    }

    /**
     * sdk-go evalcore/operators.go ToString(): the string the string
     * operators compare. null is "", a whole float with |x| < 2^53 is plain
     * digits, everything else is %v.
     */
    public static function operatorString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (\is_float($value) && is_finite($value) && $value === floor($value) && abs($value) < self::MAX_EXACT_FLOAT_INT) {
            return (string) (int) $value;
        }

        return self::formatV($value);
    }

    /** Go's fmt %v for the value types a decoded context can hold. */
    public static function formatV(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value) => (string) $value,
            \is_float($value) => self::floatV($value),
            $value === null => '<nil>',
            \is_array($value) && array_is_list($value) => '[' . implode(' ', array_map(self::formatV(...), $value)) . ']',
            \is_array($value) => self::mapV($value),
            $value instanceof \stdClass => self::mapV(get_object_vars($value)),
            default => get_debug_type($value),
        };
    }

    /** @param array<mixed> $map */
    private static function mapV(array $map): string
    {
        ksort($map, SORT_STRING);
        $parts = [];
        foreach ($map as $k => $v) {
            $parts[] = $k . ':' . self::formatV($v);
        }

        return 'map[' . implode(' ', $parts) . ']';
    }

    /**
     * strconv.FormatFloat(f, 'g', -1, 64), which is what %v prints: the
     * shortest digits that round-trip, in exponent form when the exponent
     * is < -4 or >= 6 (Go uses 6 for the shortest precision).
     */
    private static function floatV(float $f): string
    {
        if (is_nan($f)) {
            return 'NaN';
        }
        if (is_infinite($f)) {
            return $f > 0 ? '+Inf' : '-Inf';
        }
        if ($f == 0.0) {
            // Go prints a negative zero as "-0".
            return fdiv(1.0, $f) < 0 ? '-0' : '0';
        }
        $sign = $f < 0 ? '-' : '';
        [$digits, $exp] = self::shortestDigits(abs($f));
        if ($exp < -4 || $exp >= 6) {
            $mantissa = $digits[0] . (\strlen($digits) > 1 ? '.' . substr($digits, 1) : '');
            $e = abs($exp);

            return $sign . $mantissa . 'e' . ($exp < 0 ? '-' : '+') . ($e < 10 ? '0' . $e : (string) $e);
        }

        return $sign . self::fixed($digits, $exp);
    }

    /** Digits d1d2... with the point after d1 times 10^$exp, as plain decimal. */
    private static function fixed(string $digits, int $exp): string
    {
        $n = \strlen($digits);
        if ($exp < 0) {
            return '0.' . str_repeat('0', -$exp - 1) . $digits;
        }
        if ($exp + 1 >= $n) {
            return $digits . str_repeat('0', $exp + 1 - $n);
        }

        return substr($digits, 0, $exp + 1) . '.' . substr($digits, $exp + 1);
    }

    /**
     * The shortest decimal digits that read back as $f (positive, finite)
     * and the decimal exponent of the first digit. Independent of the
     * precision and serialize_precision ini settings.
     *
     * @return array{string, int}
     */
    private static function shortestDigits(float $f): array
    {
        for ($p = 0; $p < 17; ++$p) {
            $s = \sprintf('%.' . $p . 'e', $f);
            if ((float) $s === $f) {
                break;
            }
        }
        // PHP's %e is "d.ddde+X" (no zero padding on the exponent).
        [$mantissa, $exp] = explode('e', $s);
        $digits = rtrim(str_replace('.', '', $mantissa), '0');

        return [$digits === '' ? '0' : $digits, (int) $exp];
    }
}
