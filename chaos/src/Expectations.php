<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/**
 * Expectation validation and the per-tick step, a port of sdk-ruby
 * chaos/expectations.rb. Contract: integration-test-data chaos/README.md
 * "Timeline rules (every harness)" and scenario.schema.json.
 *
 * Each tick, per non-terminal expectation: the first true sample starts the
 * hold, a false sample resets it, the expectation passes once the hold
 * completes and fails past within_ms. Before after_ms it is not evaluated
 * at all (rule 1).
 */
final class Expectations
{
    /** Every key an expectation may carry (the schema's additionalProperties: false). */
    public const KNOWN_KEYS = ['within_ms', 'assert', 'must_hold_for_ms', 'after_ms', 'not_applicable'];

    public const NOT_APPLICABLE_KEYS = ['when', 'reason'];

    public const NOT_APPLICABLE_WHEN = ['no_client_object_while_init_pending'];

    private function __construct() {}

    /**
     * Reject unknown expectation keys (naming them) and a malformed
     * not_applicable (rules 4 and 5).
     *
     * @param array<mixed> $doc
     *
     * @throws InvalidExpectation
     */
    public static function validate(array $doc, string $source): void
    {
        $tests = $doc['tests'] ?? [];
        if (!\is_array($tests)) {
            throw new InvalidExpectation("{$source}: tests must be a list");
        }
        foreach ($tests as $run) {
            if (!\is_array($run)) {
                throw new InvalidExpectation("{$source}: a test must be a mapping");
            }
            $name = \is_string($run['name'] ?? null) ? $run['name'] : '?';
            $exps = $run['expectations'] ?? [];
            if (!\is_array($exps)) {
                throw new InvalidExpectation("{$source}: test \"{$name}\": expectations must be a list");
            }
            foreach ($exps as $i => $exp) {
                $where = "{$source}: test \"{$name}\" exp[{$i}]";
                if (!\is_array($exp)) {
                    throw new InvalidExpectation("{$where}: an expectation must be a mapping");
                }
                $unknown = array_diff(array_map('strval', array_keys($exp)), self::KNOWN_KEYS);
                if ($unknown !== []) {
                    throw new InvalidExpectation("{$where}: unknown expectation key(s) " . implode(', ', $unknown) . ' (allowed: ' . implode(', ', self::KNOWN_KEYS) . ')');
                }
                if (\array_key_exists('not_applicable', $exp)) {
                    self::validateNotApplicable($exp['not_applicable'], $where);
                }
            }
        }
    }

    private static function validateNotApplicable(mixed $na, string $where): void
    {
        if (!\is_array($na)) {
            throw new InvalidExpectation("{$where}: not_applicable must be an object with when and reason");
        }
        $unknown = array_diff(array_map('strval', array_keys($na)), self::NOT_APPLICABLE_KEYS);
        if ($unknown !== []) {
            throw new InvalidExpectation("{$where}: unknown not_applicable key(s) " . implode(', ', $unknown) . ' (allowed: ' . implode(', ', self::NOT_APPLICABLE_KEYS) . ')');
        }
        if (!\in_array($na['when'] ?? null, self::NOT_APPLICABLE_WHEN, true)) {
            throw new InvalidExpectation("{$where}: not_applicable.when " . json_encode($na['when'] ?? null) . ' is not one of ' . implode(', ', self::NOT_APPLICABLE_WHEN));
        }
        $reason = $na['reason'] ?? null;
        if (!\is_string($reason) || trim($reason) === '') {
            throw new InvalidExpectation("{$where}: not_applicable.reason must be a non-empty string");
        }
    }

    /**
     * Advance one expectation by one tick. $eval returns [bool ok, string reason].
     *
     * @param \Closure(): array{bool, string} $eval
     */
    public static function step(ExpectationState $s, int $elapsedMs, int $nowMs, \Closure $eval, bool $clientPresent = true, string $initState = 'returned'): void
    {
        if ($s->terminal()) {
            return;
        }
        if ($elapsedMs < $s->afterMs()) {
            $s->lastReason = "pending: elapsed {$elapsedMs}ms < after_ms {$s->afterMs()}ms";

            return;
        }
        if (isset($s->exp['not_applicable']) && !$s->applicable && $initState === 'pending') {
            if ($clientPresent) {
                $s->applicable = true;
            } else {
                ++$s->naTicks;
                $s->lastReason = 'not applicable this tick: no client object while initState() is pending';
                self::pastWindow($s, $elapsedMs);

                return;
            }
        }

        [$ok, $reason] = $eval();
        $s->lastReason = $reason;
        if ($ok) {
            if ($s->heldSince === null) {
                $s->heldSince = $nowMs;
                $s->hitAt = $elapsedMs;
            }
            if ($s->holdMs() <= 0 || $nowMs - $s->heldSince >= $s->holdMs()) {
                $s->passed = true;
                $s->passedAt = $elapsedMs;
            }
        } else {
            $s->heldSince = null;
        }
        self::pastWindow($s, $elapsedMs);
    }

    /** Wall clock ran out: settle anything not yet terminal. */
    public static function finalize(ExpectationState $s): void
    {
        if (!$s->terminal()) {
            self::settle($s);
        }
    }

    private static function pastWindow(ExpectationState $s, int $elapsedMs): void
    {
        if (!$s->passed && $elapsedMs > $s->withinMs()) {
            self::settle($s);
        }
    }

    private static function settle(ExpectationState $s): void
    {
        if (isset($s->exp['not_applicable']) && !$s->applicable && $s->naTicks > 0) {
            $s->notApplicable = true;
        } else {
            $s->failed = true;
        }
    }

    /** One-line outcome for the run log. */
    public static function describe(ExpectationState $s): string
    {
        $label = \sprintf('exp[%d] after=%dms within=%dms hold=%dms: %s', $s->idx, $s->afterMs(), $s->withinMs(), $s->holdMs(), $s->assert());
        if ($s->notApplicable) {
            $na = $s->exp['not_applicable'];
            $reason = \is_array($na) && \is_string($na['reason'] ?? null) ? $na['reason'] : '';

            return "NOT_APPLICABLE  {$label} -- no client object while initState() was pending ({$s->naTicks} tick(s)), never evaluated: {$reason}";
        }
        if ($s->passed) {
            return "PASS  {$label} (hit at {$s->hitAt}ms, passed at {$s->passedAt}ms)";
        }

        return "FAIL  {$label} -- last: {$s->lastReason}";
    }
}
