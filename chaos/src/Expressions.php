<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/**
 * The failover/ordering assertion language (a port of sdk-ruby
 * failover_chaos.rb failover_evaluate): leaves joined by " AND " / " OR ".
 *
 *   client.ready() == true|false
 *   client.resolvedFrom() ==|!= '<leg>'
 *   client.heldGeneration() <op> <int>
 *   client.configInstallCount() <op> <int>
 *   client.sdkLog('<level>', /<regex>/[i]) <op> <int>
 *
 * client.sseFailedOverToSecondary() is f05's leaf. sdk-php v1 has no SSE,
 * so it fails with that reason rather than answering the expected default
 * (README rule 5); f05 is skipped through CHAOS_SKIP.
 */
final class Expressions
{
    private const RE_READY = '/^client\.ready\(\)\s*==\s*(true|false)$/';
    private const RE_RESOLVED = '/^client\.resolvedFrom\(\)\s*(==|!=)\s*\'([^\']+)\'$/';
    private const RE_HELD = '/^client\.heldGeneration\(\)\s*(>=|<=|==|!=|<|>)\s*(-?\d+)$/';
    private const RE_INSTALLS = '/^client\.configInstallCount\(\)\s*(>=|<=|==|!=|<|>)\s*(-?\d+)$/';
    private const RE_SSE = '/^client\.sseFailedOverToSecondary\(\)/';
    private const RE_LOG = '~^client\.sdkLog\(\s*\'([^\']+)\'\s*,\s*/(.+)/(i?)\s*\)\s*(>=|<=|==|!=|<|>)\s*(\d+)$~';

    private function __construct() {}

    /** @return array{bool, string} [ok, reason] */
    public static function evaluate(string $expr, Probe $probe): array
    {
        $expr = trim($expr);
        if ($expr === '') {
            return [true, ''];
        }
        if (str_contains($expr, ' OR ')) {
            $reasons = [];
            foreach (explode(' OR ', $expr) as $part) {
                [$ok, $why] = self::evaluate($part, $probe);
                if ($ok) {
                    return [true, ''];
                }
                $reasons[] = $why;
            }

            return [false, 'OR: ' . implode(' | ', $reasons)];
        }
        if (str_contains($expr, ' AND ')) {
            foreach (explode(' AND ', $expr) as $part) {
                [$ok, $why] = self::evaluate($part, $probe);
                if (!$ok) {
                    return [false, 'AND: ' . $why];
                }
            }

            return [true, ''];
        }

        return self::leaf($expr, $probe);
    }

    /** @return array{bool, string} */
    private static function leaf(string $expr, Probe $probe): array
    {
        if (preg_match(self::RE_READY, $expr, $m) === 1) {
            $want = $m[1] === 'true';
            $got = $probe->ready();

            return [$got === $want, \sprintf('ready=%s want %s', var_export($got, true), $m[1])];
        }
        if (preg_match(self::RE_RESOLVED, $expr, $m) === 1) {
            $got = $probe->resolvedFrom();
            $ok = $m[1] === '==' ? $got === $m[2] : $got !== $m[2];

            return [$ok, \sprintf("resolvedFrom='%s' %s '%s'", $got, $m[1], $m[2])];
        }
        if (preg_match(self::RE_HELD, $expr, $m) === 1) {
            $got = $probe->heldGeneration();

            return [self::compare($m[1], $got, (int) $m[2]), "heldGeneration={$got} {$m[1]} {$m[2]}"];
        }
        if (preg_match(self::RE_INSTALLS, $expr, $m) === 1) {
            $got = $probe->configInstallCount();

            return [self::compare($m[1], $got, (int) $m[2]), "configInstallCount={$got} {$m[1]} {$m[2]}"];
        }
        if (preg_match(self::RE_SSE, $expr) === 1) {
            return [false, 'sseFailedOverToSecondary: not answered, sdk-php v1 has no SSE stream (plan D12)'];
        }
        if (preg_match(self::RE_LOG, $expr, $m) === 1) {
            $pattern = '~' . str_replace('~', '\~', $m[2]) . '~' . $m[3];
            if (@preg_match($pattern, '') === false) {
                return [false, "sdkLog: invalid regex /{$m[2]}/{$m[3]}"];
            }
            $got = $probe->logCount(strtolower($m[1]), $pattern);

            return [self::compare($m[4], $got, (int) $m[5]), "sdkLog({$m[1]},/{$m[2]}/{$m[3]})={$got} {$m[4]} {$m[5]}"];
        }

        return [false, "unrecognized expression: {$expr}"];
    }

    private static function compare(string $op, int $a, int $b): bool
    {
        return match ($op) {
            '==' => $a === $b,
            '!=' => $a !== $b,
            '<' => $a < $b,
            '<=' => $a <= $b,
            '>' => $a > $b,
            '>=' => $a >= $b,
            default => false,
        };
    }
}
