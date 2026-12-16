<?php

declare(strict_types=1);

namespace Quonfig\Internal\Evaluator;

use Quonfig\Internal\Envelope\Criterion;
use Quonfig\Internal\Envelope\Value;
use Quonfig\Internal\GoFormat;
use Quonfig\Internal\GoStrconv;

/**
 * One criterion against one context value, a port of sdk-go
 * evalcore/operators.go EvaluateCriterion.
 *
 * @internal
 */
final class Operators
{
    private function __construct() {}

    /**
     * @param \Closure(string): array{bool, bool} $segment segment key -> [result, found]
     */
    public static function evaluate(mixed $contextValue, bool $exists, Criterion $c, \Closure $segment): bool
    {
        $match = $c->valueToMatch;
        $op = $c->operator;

        switch ($op) {
            case 'NOT_SET':
                return false;

            case 'ALWAYS_TRUE':
                return true;

            case 'PROP_IS_ONE_OF':
            case 'PROP_IS_NOT_ONE_OF':
                $positive = $op === 'PROP_IS_ONE_OF';
                $list = $exists && $match !== null ? self::stringList($match) : null;
                if ($list === null) {
                    return !$positive;
                }
                $found = false;
                foreach (self::contextStrings($contextValue) as $cv) {
                    if (\in_array($cv, $list, true)) {
                        $found = true;
                        break;
                    }
                }

                return $found === $positive;

            case 'PROP_STARTS_WITH_ONE_OF':
            case 'PROP_DOES_NOT_START_WITH_ONE_OF':
                return self::anyString($exists, $contextValue, $match, $op === 'PROP_STARTS_WITH_ONE_OF', str_starts_with(...));

            case 'PROP_ENDS_WITH_ONE_OF':
            case 'PROP_DOES_NOT_END_WITH_ONE_OF':
                return self::anyString($exists, $contextValue, $match, $op === 'PROP_ENDS_WITH_ONE_OF', str_ends_with(...));

            case 'PROP_CONTAINS_ONE_OF':
            case 'PROP_DOES_NOT_CONTAIN_ONE_OF':
                return self::anyString($exists, $contextValue, $match, $op === 'PROP_CONTAINS_ONE_OF', str_contains(...));

            case 'PROP_MATCHES':
            case 'PROP_DOES_NOT_MATCH':
                // A non-string value, a missing property or a regex error
                // makes BOTH operators false.
                if ($exists && $match !== null && \is_string($contextValue) && \is_string($match->value)) {
                    $matched = Regex::matches($match->value, $contextValue);
                    if ($matched !== null) {
                        return $matched === ($op === 'PROP_MATCHES');
                    }
                }

                return false;

            case 'HIERARCHICAL_MATCH':
                if ($exists && $match !== null) {
                    return str_starts_with(GoFormat::operatorString($contextValue), self::valueString($match));
                }

                return false;

            case 'IN_INT_RANGE':
                if ($exists && $match !== null) {
                    [$start, $end] = self::intRange($match);
                    $n = self::toFloat($contextValue);
                    if ($n !== null) {
                        return $n >= (float) $start && $n < (float) $end;
                    }
                }

                return false;

            case 'PROP_GREATER_THAN':
            case 'PROP_GREATER_THAN_OR_EQUAL':
            case 'PROP_LESS_THAN':
            case 'PROP_LESS_THAN_OR_EQUAL':
                if ($exists && $match !== null && self::isNumber($contextValue) && self::isNumber($match->value)) {
                    /** @var int|float $contextValue */
                    /** @var int|float $m */
                    $m = $match->value;
                    $cmp = (float) $contextValue <=> (float) $m;

                    return match ($op) {
                        'PROP_GREATER_THAN' => $cmp > 0,
                        'PROP_GREATER_THAN_OR_EQUAL' => $cmp >= 0,
                        'PROP_LESS_THAN' => $cmp < 0,
                        default => $cmp <= 0,
                    };
                }

                return false;

            case 'PROP_BEFORE':
            case 'PROP_AFTER':
                if ($exists && $match !== null) {
                    $ctxMillis = self::dateToMillis($contextValue);
                    $matchMillis = self::dateToMillis($match->value);
                    if ($ctxMillis !== null && $matchMillis !== null) {
                        return $op === 'PROP_BEFORE' ? $ctxMillis < $matchMillis : $ctxMillis > $matchMillis;
                    }
                }

                return false;

            case 'PROP_SEMVER_LESS_THAN':
            case 'PROP_SEMVER_EQUAL':
            case 'PROP_SEMVER_GREATER_THAN':
                if ($exists && $match !== null && \is_string($contextValue) && \is_string($match->value)) {
                    $a = Semver::parse($contextValue);
                    $b = Semver::parse($match->value);
                    if ($a !== null && $b !== null) {
                        $cmp = $a->compare($b);

                        return match ($op) {
                            'PROP_SEMVER_LESS_THAN' => $cmp < 0,
                            'PROP_SEMVER_EQUAL' => $cmp === 0,
                            default => $cmp > 0,
                        };
                    }
                }

                return false;

            case 'IS_PRESENT':
            case 'IS_NOT_PRESENT':
                // "", 0 and false are present; only a missing or null value is not.
                $present = $exists && $contextValue !== null;

                return $present === ($op === 'IS_PRESENT');

            case 'IN_SEG':
            case 'NOT_IN_SEG':
                if ($match !== null) {
                    [$result, $found] = $segment(self::valueString($match));
                    if (!$found) {
                        return $op === 'NOT_IN_SEG';
                    }

                    return $result === ($op === 'IN_SEG');
                }

                return $op === 'NOT_IN_SEG';
        }

        return false;
    }

    /**
     * @param \Closure(string, string): bool $test (haystack, needle)
     */
    private static function anyString(bool $exists, mixed $contextValue, ?Value $match, bool $positive, \Closure $test): bool
    {
        $list = $exists && $match !== null ? self::stringList($match) : null;
        if ($list === null) {
            return !$positive;
        }
        $cv = GoFormat::operatorString($contextValue);
        foreach ($list as $needle) {
            if ($test($cv, $needle)) {
                return $positive;
            }
        }

        return !$positive;
    }

    /**
     * Value.StringListValue(): a list's items as %v strings, null otherwise.
     *
     * @return list<string>|null
     */
    private static function stringList(Value $v): ?array
    {
        if (!\is_array($v->value) || !array_is_list($v->value)) {
            return null;
        }

        return array_map(GoFormat::formatV(...), $v->value);
    }

    /**
     * The context value as the strings PROP_IS_ONE_OF compares: each item
     * of a list, or the value itself.
     *
     * @return list<string>
     */
    private static function contextStrings(mixed $v): array
    {
        if (\is_string($v)) {
            return [$v];
        }
        if ($v === null) {
            return [];
        }
        if (\is_array($v) && array_is_list($v)) {
            return array_map(GoFormat::operatorString(...), $v);
        }

        return [GoFormat::operatorString($v)];
    }

    /** Value.StringValue(): the string itself, else %v. */
    private static function valueString(Value $v): string
    {
        return \is_string($v->value) ? $v->value : GoFormat::formatV($v->value);
    }

    /** @return array{int, int} [start, end) defaulting to the int64 extremes */
    private static function intRange(Value $v): array
    {
        $start = PHP_INT_MIN;
        $end = PHP_INT_MAX;
        if (\is_array($v->value)) {
            if (\array_key_exists('start', $v->value)) {
                $start = self::toInt($v->value['start']);
            }
            if (\array_key_exists('end', $v->value)) {
                $end = self::toInt($v->value['end']);
            }
        }

        return [$start, $end];
    }

    private static function toInt(mixed $v): int
    {
        return match (true) {
            \is_int($v) => $v,
            \is_float($v) => is_finite($v) && abs($v) < 9.2e18 ? (int) $v : ($v > 0 ? PHP_INT_MAX : PHP_INT_MIN),
            \is_string($v) => GoStrconv::parseInt($v) ?? 0,
            default => 0,
        };
    }

    private static function isNumber(mixed $v): bool
    {
        return \is_int($v) || \is_float($v);
    }

    /** ToFloat64: numbers, and strings ParseFloat accepts. */
    private static function toFloat(mixed $v): ?float
    {
        return match (true) {
            \is_int($v), \is_float($v) => (float) $v,
            \is_string($v) => GoStrconv::parseFloat($v),
            default => null,
        };
    }

    /**
     * A number of epoch milliseconds, or an RFC 3339 string, or a string of
     * integer millis (sdk-go evalcore dateToMillis).
     *
     * @internal public for tests
     */
    public static function dateToMillis(mixed $v): ?int
    {
        if (\is_int($v)) {
            return $v;
        }
        if (\is_float($v)) {
            return is_finite($v) ? (int) $v : null;
        }
        if (!\is_string($v)) {
            return null;
        }
        // Go's time.Parse(time.RFC3339): upper-case T and Z only, and a
        // fraction of any length after '.' or ',' (truncated to millis).
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(?:[.,](\d+))?(Z|[+-]\d{2}:\d{2})$/D', $v, $m) === 1) {
            $zone = $m[4] === 'Z' ? '+00:00' : $m[4];
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:sP', "{$m[1]} {$m[2]}{$zone}");
            $errors = \DateTimeImmutable::getLastErrors();
            if ($dt !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $fracMillis = $m[3] === '' ? 0 : (int) substr(str_pad($m[3], 3, '0'), 0, 3);

                return $dt->getTimestamp() * 1000 + $fracMillis;
            }
        }

        return GoStrconv::parseInt($v);
    }
}
