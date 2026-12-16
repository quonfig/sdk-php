<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

/**
 * One telemetry window: the four sdk-go aggregators (internal/telemetry
 * eval_summary_aggregator.go, context_shape_aggregator.go,
 * example_context_aggregator.go, failover_aggregator.go) as plain arrays,
 * so a window can be serialized into APCu and merged across PHP-FPM
 * requests (plan D10, T2) as well as kept in process memory.
 *
 * Caps per window, as in Go: 10k evaluation counters, 10k (context, field)
 * pairs, 10k example contexts; a new entry past a cap is dropped, existing
 * ones keep counting. Example contexts are rate-limited to one per context
 * group key per hour through $seen, which outlives the window (pruned on
 * drain) and holds at most 100k keys.
 *
 * @internal
 */
final class Window
{
    public const MAX_EVALUATION_SUMMARIES = 10_000;
    public const MAX_CONTEXT_SHAPE_FIELDS = 10_000;
    public const MAX_EXAMPLE_CONTEXTS = 10_000;
    public const MAX_EXAMPLE_CONTEXTS_SEEN = 100_000;
    public const EXAMPLE_SEEN_TTL = 3600.0;

    public const FIELD_INT = 1;
    public const FIELD_STRING = 2;
    public const FIELD_DOUBLE = 4;
    public const FIELD_BOOL = 5;
    public const FIELD_ARRAY = 10;

    public const FAILOVER_COUNTERS = ['hedgeFired', 'guardRejected', 'resolvedFromPrimary', 'resolvedFromSecondary', 'resolvedFromLkg'];

    /** Unix ms of the first evaluation counter of the window, or 0. */
    public int $summaryStart = 0;

    /**
     * @var array<string, array{key: string, type: string, configId: string, rule: int, weighted: int, selected: array<string, mixed>, reason: int, count: int}>
     */
    public array $summaries = [];

    /** @var array<string, array<string, int>> context name => field => type */
    public array $shapes = [];

    public int $shapeFields = 0;

    /** @var array<string, array{timestamp: int, contexts: array<string, array<string, mixed>>}> */
    public array $examples = [];

    /** @var array<string, float> context group key => when (unix s) its example was last taken */
    public array $seen = [];

    /** Unix ms of the first failover counter of the window, or 0. */
    public int $failoverStart = 0;

    /** @var array<string, int> */
    public array $failover = [];

    public function __construct(
        private readonly int $maxSummaries = self::MAX_EVALUATION_SUMMARIES,
        private readonly int $maxShapeFields = self::MAX_CONTEXT_SHAPE_FIELDS,
        private readonly int $maxExamples = self::MAX_EXAMPLE_CONTEXTS,
        private readonly int $maxSeen = self::MAX_EXAMPLE_CONTEXTS_SEEN,
    ) {}

    /** Whether there is anything to send (the seen-map is not data). */
    public function isEmpty(): bool
    {
        return $this->summaries === [] && $this->shapes === [] && $this->examples === [] && $this->failover === [];
    }

    /**
     * Count one evaluation. $groupValue is the reported form of the value
     * (the redacted one for confidential and secret values), so those
     * group on the hash, never the plaintext.
     *
     * @param array<string, mixed> $selected the wire selectedValue wrapper
     */
    public function recordEvaluation(string $configId, string $key, string $type, int $rule, int $weighted, array $selected, string $groupValue, int $reason, int $nowMs, int $count = 1): void
    {
        $group = $configId . '-' . $rule . '-' . $weighted . '-' . $groupValue;
        if (isset($this->summaries[$group])) {
            $this->summaries[$group]['count'] += $count;

            return;
        }
        if (\count($this->summaries) >= $this->maxSummaries) {
            return; // cap reached: drop the new counter
        }
        if ($this->summaryStart === 0) {
            $this->summaryStart = $nowMs;
        }
        $this->summaries[$group] = [
            'key' => $key,
            'type' => $type,
            'configId' => $configId,
            'rule' => $rule,
            'weighted' => $weighted,
            'selected' => $selected,
            'reason' => $reason,
            'count' => $count,
        ];
    }

    /**
     * Record a context set's field types (sdk-go ContextShapeAggregator).
     *
     * @param array<string, array<string, mixed>> $contexts
     */
    public function recordShapes(array $contexts): void
    {
        foreach ($contexts as $name => $props) {
            $name = (string) $name;
            if (!isset($this->shapes[$name]) && $this->shapeFields < $this->maxShapeFields) {
                $this->shapes[$name] = [];
            }
            foreach ($props as $field => $value) {
                $field = (string) $field;
                if (!isset($this->shapes[$name][$field])) {
                    if ($this->shapeFields >= $this->maxShapeFields) {
                        continue; // cap reached: drop the new field
                    }
                    ++$this->shapeFields;
                }
                $this->shapes[$name][$field] = self::fieldType($value);
            }
        }
    }

    /**
     * Keep one example of a context set (sdk-go ExampleContextAggregator):
     * only a set that carries a non-empty "key" or "trackingId", one per
     * group key per window, and one per group key per hour across windows.
     * $contexts must already be a copy that is safe to serialize.
     *
     * @param array<string, array<string, mixed>> $contexts
     */
    public function recordExample(array $contexts, float $now): void
    {
        if (!self::hasIdentifyingKey($contexts)) {
            return;
        }
        $this->addExample(self::groupKey($contexts), $contexts, (int) floor($now * 1000), $now);
    }

    /** @param array<string, array<string, mixed>> $contexts */
    private function addExample(string $key, array $contexts, int $timestampMs, float $now): void
    {
        if (isset($this->examples[$key])) {
            return;
        }
        $last = $this->seen[$key] ?? null;
        if ($last !== null && $now - $last < self::EXAMPLE_SEEN_TTL) {
            return; // sent within the last hour
        }
        if (\count($this->examples) >= $this->maxExamples) {
            return; // cap reached; not marked seen, so retried later
        }
        if ($last === null && \count($this->seen) >= $this->maxSeen) {
            return; // seen-map full: drop newest
        }
        $this->seen[$key] = $now;
        $this->examples[$key] = ['timestamp' => $timestampMs, 'contexts' => $contexts];
    }

    public function recordFailover(string $counter, int $nowMs, int $by = 1): void
    {
        if (!\in_array($counter, self::FAILOVER_COUNTERS, true) || $by <= 0) {
            return;
        }
        if ($this->failoverStart === 0) {
            $this->failoverStart = $nowMs;
        }
        $this->failover[$counter] = ($this->failover[$counter] ?? 0) + $by;
    }

    /**
     * Fold $other (one request's window) into this one, under the same
     * caps and rate limits as recording each item here.
     */
    public function merge(self $other, float $now): void
    {
        // Once per merge, not per new group: a window of known groups only
        // (a late slot) can still start earlier than this one.
        if ($other->summaryStart !== 0 && $other->summaries !== [] && ($this->summaryStart === 0 || $other->summaryStart < $this->summaryStart)) {
            $this->summaryStart = $other->summaryStart;
        }
        foreach ($other->summaries as $group => $s) {
            if (isset($this->summaries[$group])) {
                $this->summaries[$group]['count'] += $s['count'];
                continue;
            }
            if (\count($this->summaries) >= $this->maxSummaries) {
                continue;
            }
            if ($this->summaryStart === 0) {
                $this->summaryStart = (int) floor($now * 1000);
            }
            $this->summaries[$group] = $s;
        }
        $this->recordShapesTyped($other->shapes);
        foreach ($other->examples as $key => $example) {
            $this->addExample((string) $key, $example['contexts'], $example['timestamp'], $now);
        }
        foreach ($other->failover as $counter => $n) {
            if ($this->failoverStart === 0 || ($other->failoverStart !== 0 && $other->failoverStart < $this->failoverStart)) {
                $this->failoverStart = $other->failoverStart;
            }
            $this->failover[$counter] = ($this->failover[$counter] ?? 0) + $n;
        }
    }

    /** @param array<string, array<string, int>> $shapes field types already inferred */
    private function recordShapesTyped(array $shapes): void
    {
        foreach ($shapes as $name => $fields) {
            if (!isset($this->shapes[$name]) && $this->shapeFields < $this->maxShapeFields) {
                $this->shapes[$name] = [];
            }
            foreach ($fields as $field => $type) {
                if (!isset($this->shapes[$name][$field])) {
                    if ($this->shapeFields >= $this->maxShapeFields) {
                        continue;
                    }
                    ++$this->shapeFields;
                }
                $this->shapes[$name][$field] = $type;
            }
        }
    }

    /**
     * The window as telemetry events (the wire shapes of sdk-go
     * internal/telemetry/types.go), and reset it. The seen-map is pruned of
     * entries older than an hour and otherwise kept.
     *
     * @return list<array<string, mixed>>
     */
    public function drainEvents(float $now): array
    {
        $nowMs = (int) floor($now * 1000);
        foreach ($this->seen as $key => $at) {
            if ($now - $at >= self::EXAMPLE_SEEN_TTL) {
                unset($this->seen[$key]);
            }
        }
        $events = [];
        if ($this->summaries !== []) {
            $byKey = [];
            foreach ($this->summaries as $s) {
                $counter = [
                    'configId' => $s['configId'],
                    'conditionalValueIndex' => $s['rule'],
                    'configRowIndex' => 0,
                ];
                if ($s['weighted'] !== 0) {
                    $counter['weightedValueIndex'] = $s['weighted'];
                }
                $counter['selectedValue'] = $s['selected'];
                $counter['count'] = $s['count'];
                $counter['reason'] = $s['reason'];
                $byKey[$s['key'] . "\0" . $s['type']]['key'] = $s['key'];
                $byKey[$s['key'] . "\0" . $s['type']]['type'] = $s['type'];
                $byKey[$s['key'] . "\0" . $s['type']]['counters'][] = $counter;
            }
            $events[] = ['summaries' => [
                'start' => $this->summaryStart,
                'end' => $nowMs,
                'summaries' => array_values($byKey),
            ]];
        }
        if ($this->shapes !== []) {
            $shapes = [];
            foreach ($this->shapes as $name => $fields) {
                $shapes[] = ['name' => (string) $name, 'fieldTypes' => (object) $fields];
            }
            $events[] = ['contextShapes' => ['shapes' => $shapes]];
        }
        if ($this->examples !== []) {
            $examples = [];
            foreach ($this->examples as $example) {
                $contexts = [];
                foreach ($example['contexts'] as $name => $values) {
                    $contexts[] = ['type' => (string) $name, 'values' => (object) $values];
                }
                $examples[] = ['timestamp' => $example['timestamp'], 'contextSet' => ['contexts' => $contexts]];
            }
            $events[] = ['exampleContexts' => ['examples' => $examples]];
        }
        if ($this->failover !== []) {
            $failover = ['start' => $this->failoverStart, 'end' => $nowMs];
            foreach (self::FAILOVER_COUNTERS as $counter) {
                $failover[$counter] = $this->failover[$counter] ?? 0;
            }
            $events[] = ['failover' => $failover];
        }

        $this->summaryStart = 0;
        $this->summaries = [];
        $this->shapes = [];
        $this->shapeFields = 0;
        $this->examples = [];
        $this->failoverStart = 0;
        $this->failover = [];

        return $events;
    }

    /** The telemetry field type of a context value (sdk-go inferFieldType). */
    public static function fieldType(mixed $value): int
    {
        return match (true) {
            \is_bool($value) => self::FIELD_BOOL,
            \is_int($value) => self::FIELD_INT,
            \is_float($value) => self::FIELD_DOUBLE,
            \is_array($value) && array_is_list($value) => self::FIELD_ARRAY,
            default => self::FIELD_STRING,
        };
    }

    /** @param array<string, array<string, mixed>> $contexts */
    private static function hasIdentifyingKey(array $contexts): bool
    {
        foreach ($contexts as $props) {
            foreach (['key', 'trackingId'] as $name) {
                if (isset($props[$name]) && \Quonfig\Internal\GoFormat::formatV($props[$name]) !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Context names with their identifying value ("key", else
     * "trackingId"), sorted (sdk-go contextGroupKey).
     *
     * @param array<string, array<string, mixed>> $contexts
     */
    private static function groupKey(array $contexts): string
    {
        $parts = [];
        foreach ($contexts as $name => $props) {
            $id = $props['key'] ?? $props['trackingId'] ?? null;
            $parts[] = $id !== null ? $name . '=' . \Quonfig\Internal\GoFormat::formatV($id) : (string) $name;
        }
        sort($parts, SORT_STRING);

        return implode('|', $parts);
    }
}
