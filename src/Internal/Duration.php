<?php

declare(strict_types=1);

namespace Quonfig\Internal;

/**
 * The Quonfig ISO 8601 duration grammar (ITD tests/duration/grammar.yaml),
 * a port of sdk-go duration.go: P[nD][T[nH][nM][n[.fff]S]], at least one
 * component, no dangling T, a fraction only on S (1-9 digits), at most
 * P36500D. Years, months and weeks are not supported.
 *
 * @internal
 */
final class Duration
{
    private const PATTERN = '/^P(?:([0-9]+)D)?(?:(T)(?:([0-9]+)H)?(?:([0-9]+)M)?(?:([0-9]+)(?:\.([0-9]{1,9}))?S)?)?$/D';

    private const MAX_SECONDS = 36500 * 86400;

    private function __construct() {}

    /**
     * Milliseconds, with fractional seconds rounded half up.
     *
     * @throws \InvalidArgumentException for anything outside the grammar.
     *                                   The message never quotes the input.
     */
    public static function parseMillis(string $iso): int
    {
        if (preg_match(self::PATTERN, $iso, $m) !== 1) {
            throw new \InvalidArgumentException('not a valid ISO 8601 duration');
        }
        $days = $m[1] ?? '';
        $t = $m[2] ?? '';
        $hours = $m[3] ?? '';
        $minutes = $m[4] ?? '';
        $secs = $m[5] ?? '';
        $frac = $m[6] ?? '';
        if ($t !== '' && $hours === '' && $minutes === '' && $secs === '') {
            throw new \InvalidArgumentException('not a valid ISO 8601 duration: a T with no time component');
        }
        if ($days === '' && $t === '') {
            throw new \InvalidArgumentException('not a valid ISO 8601 duration: no component');
        }

        $total = 0;
        foreach ([[$days, 86400], [$hours, 3600], [$minutes, 60], [$secs, 1]] as [$digits, $unit]) {
            if ($digits === '') {
                continue;
            }
            // Bound each component before multiplying so nothing overflows.
            $digits = ltrim($digits, '0');
            if (\strlen($digits) > 18 || (int) $digits > intdiv(self::MAX_SECONDS, $unit)) {
                throw new \InvalidArgumentException('not a valid ISO 8601 duration: exceeds P36500D');
            }
            $total += (int) $digits * $unit;
        }

        $fracNanos = $frac === '' ? 0 : (int) str_pad($frac, 9, '0');
        if ($total > self::MAX_SECONDS || ($total === self::MAX_SECONDS && $fracNanos > 0)) {
            throw new \InvalidArgumentException('not a valid ISO 8601 duration: exceeds P36500D');
        }

        return $total * 1000 + intdiv($fracNanos + 500_000, 1_000_000);
    }
}
