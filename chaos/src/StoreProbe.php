<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

use Quonfig\Internal\Store\SnapshotStore;
use Quonfig\Internal\Store\StoreRecord;

/**
 * Reads what the chaos app's client serves from the host's shared snapshot
 * store, the record every process on a host serves from (plan section 9:
 * ready(), resolvedFrom(), heldGeneration() and configInstallCount() come
 * from the store record). The record is written as each delivery leg
 * arrives, so a host is ready the moment a leg installs, even while the
 * constructor that fetched it is still waiting out a hung primary leg.
 * sdkLog reads the app's JSON-lines log (JsonLinesLogger).
 */
final class StoreProbe implements Probe
{
    private const LEVELS = ['warning' => 'warn'];

    public function __construct(
        private readonly SnapshotStore $store,
        private readonly string $logPath,
    ) {}

    public function record(): ?StoreRecord
    {
        return $this->store->load();
    }

    public function ready(): bool
    {
        return $this->record()?->envelope !== null;
    }

    public function resolvedFrom(): string
    {
        return $this->record()->resolvedFrom ?? '';
    }

    public function heldGeneration(): int
    {
        return $this->record()->generation ?? 0;
    }

    public function configInstallCount(): int
    {
        return $this->record()->installCount ?? 0;
    }

    public function logCount(string $level, string $pattern): int
    {
        $n = 0;
        foreach ($this->logLines() as [$lvl, $msg]) {
            if ($lvl === $level && preg_match($pattern, $msg) === 1) {
                ++$n;
            }
        }

        return $n;
    }

    /** @return list<array{string, string}> [level (warn, not warning), message] */
    public function logLines(): array
    {
        $raw = @file_get_contents($this->logPath);
        if (!\is_string($raw)) {
            return [];
        }
        $out = [];
        foreach (explode("\n", $raw) as $line) {
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (!\is_array($row) || !\is_string($row['level'] ?? null) || !\is_string($row['message'] ?? null)) {
                continue;
            }
            $lvl = strtolower($row['level']);
            $out[] = [self::LEVELS[$lvl] ?? $lvl, $row['message']];
        }

        return $out;
    }
}
