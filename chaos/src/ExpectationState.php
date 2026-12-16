<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/** One expectation's progress through a scenario run (see Expectations). */
final class ExpectationState
{
    public bool $passed = false;

    public bool $failed = false;

    public bool $notApplicable = false;

    /** Became applicable (a client object while init was pending). */
    public bool $applicable = false;

    public int $naTicks = 0;

    public ?int $hitAt = null;

    public ?int $heldSince = null;

    public ?int $passedAt = null;

    public string $lastReason = '';

    /** @param array<mixed> $exp */
    public function __construct(
        public readonly int $idx,
        public readonly array $exp,
    ) {}

    public function terminal(): bool
    {
        return $this->passed || $this->failed || $this->notApplicable;
    }

    public function withinMs(): int
    {
        return self::int($this->exp['within_ms'] ?? 0);
    }

    public function afterMs(): int
    {
        return self::int($this->exp['after_ms'] ?? 0);
    }

    public function holdMs(): int
    {
        return self::int($this->exp['must_hold_for_ms'] ?? 0);
    }

    public function assert(): string
    {
        $a = $this->exp['assert'] ?? '';

        return \is_string($a) ? $a : '';
    }

    private static function int(mixed $v): int
    {
        return \is_int($v) ? $v : (is_numeric($v) ? (int) $v : 0);
    }
}
