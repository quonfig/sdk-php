<?php

declare(strict_types=1);

namespace Quonfig\Internal\Evaluator;

/**
 * SemVer 2.0 plus the abbreviated forms "x" and "x.y" (read as x.0.0 and
 * x.y.0), a port of sdk-go evalcore/semver.go.
 *
 * @internal
 */
final class Semver
{
    private const PATTERN = '/^(?P<major>0|[1-9]\d*)(?:\.(?P<minor>0|[1-9]\d*)(?:\.(?P<patch>0|[1-9]\d*)(?:-(?P<prerelease>(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+(?P<buildmetadata>[0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?)?)?$/D';

    private function __construct(
        private readonly int $major,
        private readonly int $minor,
        private readonly int $patch,
        private readonly string $prerelease,
    ) {}

    public static function parse(string $version): ?self
    {
        if ($version === '' || preg_match(self::PATTERN, $version, $m) !== 1) {
            return null;
        }
        // \d is ASCII here (no `u` modifier), as in Go. Components that do
        // not fit an int fail, as Atoi does.
        foreach (['major', 'minor', 'patch'] as $part) {
            if (isset($m[$part]) && \strlen($m[$part]) > 18) {
                return null;
            }
        }

        return new self((int) $m['major'], (int) ($m['minor'] ?? 0), (int) ($m['patch'] ?? 0), $m['prerelease'] ?? '');
    }

    public function compare(self $other): int
    {
        return $this->major <=> $other->major
            ?: $this->minor <=> $other->minor
            ?: $this->patch <=> $other->patch
            ?: self::comparePrerelease($this->prerelease, $other->prerelease);
    }

    private static function comparePrerelease(string $a, string $b): int
    {
        if ($a === $b && $a === '') {
            return 0;
        }
        // A version without a prerelease has higher precedence.
        if ($a === '') {
            return 1;
        }
        if ($b === '') {
            return -1;
        }
        $ids1 = explode('.', $a);
        $ids2 = explode('.', $b);
        $n = min(\count($ids1), \count($ids2));
        for ($i = 0; $i < $n; ++$i) {
            $cmp = self::compareIdentifiers($ids1[$i], $ids2[$i]);
            if ($cmp !== 0) {
                return $cmp;
            }
        }

        return \count($ids1) <=> \count($ids2);
    }

    private static function compareIdentifiers(string $a, string $b): int
    {
        $aNum = preg_match('/^[+-]?[0-9]+$/D', $a) === 1;
        $bNum = preg_match('/^[+-]?[0-9]+$/D', $b) === 1;
        if ($aNum && $bNum) {
            return (int) $a <=> (int) $b;
        }
        if ($aNum) {
            return -1;
        }
        if ($bNum) {
            return 1;
        }

        return strcmp($a, $b) <=> 0;
    }
}
