<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/** What a failover-chaos expression reads (see Expressions). */
interface Probe
{
    public function ready(): bool;

    public function resolvedFrom(): string;

    public function heldGeneration(): int;

    public function configInstallCount(): int;

    /** Log lines at exactly $level ("warn", "error", ...) whose message matches the PCRE $pattern. */
    public function logCount(string $level, string $pattern): int;
}
