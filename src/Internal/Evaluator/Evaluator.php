<?php

declare(strict_types=1);

namespace Quonfig\Internal\Evaluator;

use Quonfig\Internal\Envelope\Config;
use Quonfig\Internal\Envelope\ConfigIndex;
use Quonfig\Internal\Envelope\Rule;
use Quonfig\Internal\Envelope\ValueType;
use Quonfig\Internal\Envelope\WeightedValues;
use Quonfig\Internal\GoFormat;

/**
 * Evaluates a config against a context, a port of sdk-go
 * evalcore/evaluator.go and weighted.go: the environment rules top to
 * bottom, then the default rules; first rule whose criteria all match wins;
 * a weighted_values result resolves to one bucket.
 *
 * @internal
 */
final class Evaluator
{
    private const CURRENT_TIME = ['quonfig.current-time', 'prefab.current-time', 'reforge.current-time'];

    /** @var \Closure(): float */
    private readonly \Closure $random;

    private readonly ConfigIndex $configs;

    /**
     * @param array<string, Config>|ConfigIndex $configs every config of the snapshot, for segment lookups
     * @param (\Closure(): float)|null $random [0, 1) source for splits with no hash property
     */
    public function __construct(
        array|ConfigIndex $configs,
        ?\Closure $random = null,
    ) {
        $this->configs = $configs instanceof ConfigIndex ? $configs : new ConfigIndex($configs);
        $this->random = $random ?? static fn(): float => mt_rand() / (mt_getrandmax() + 1);
    }

    public function evaluate(Config $config, ContextSet $context): ?EvalMatch
    {
        return $this->evaluateConfig($config, $context, [], true);
    }

    /**
     * @param list<string> $segPath keys of the configs being evaluated above
     *                              this one through IN_SEG / NOT_IN_SEG, so a
     *                              reference cycle stops instead of recursing
     *                              forever (qfg-9dxb.4)
     */
    private function evaluateConfig(Config $config, ContextSet $context, array $segPath, bool $useEnvironment): ?EvalMatch
    {
        if ($useEnvironment && $config->environmentRules !== null) {
            $match = $this->evaluateRules($config, $config->environmentRules, $context, $segPath);
            if ($match !== null) {
                return $match;
            }
        }

        return $this->evaluateRules($config, $config->defaultRules, $context, $segPath);
    }

    /**
     * @param list<Rule>   $rules
     * @param list<string> $segPath
     */
    private function evaluateRules(Config $config, array $rules, ContextSet $context, array $segPath): ?EvalMatch
    {
        foreach ($rules as $i => $rule) {
            foreach ($rule->criteria as $criterion) {
                if (!$this->criterionMatches($config, $criterion, $context, $segPath)) {
                    continue 2;
                }
            }
            $value = $rule->value;
            if ($value->type === ValueType::WeightedValues && $value->value instanceof WeightedValues) {
                $resolved = $this->resolveWeighted($value->value, $config->key, $context);
                if ($resolved !== null) {
                    return $resolved->withRuleIndex($i);
                }
            }

            return new EvalMatch($value, $i, static: $i === 0 && !self::hasTargetingRules($config));
        }

        return null;
    }

    /** @param list<string> $segPath */
    private function criterionMatches(Config $config, \Quonfig\Internal\Envelope\Criterion $criterion, ContextSet $context, array $segPath): bool
    {
        if (\in_array($criterion->propertyName, self::CURRENT_TIME, true)) {
            [$exists, $value] = [true, (int) floor(microtime(true) * 1000)];
        } else {
            [$exists, $value] = $context->get($criterion->propertyName);
        }

        $segment = function (string $segmentKey) use ($config, $context, $segPath): array {
            // A reference back to any config on the current path is a cycle:
            // treat it like a missing segment.
            if ($segmentKey === $config->key || \in_array($segmentKey, $segPath, true) || !$this->configs->has($segmentKey)) {
                return [false, false];
            }
            // Segments have no environment rows: default rules only.
            $segmentConfig = $this->configs->get($segmentKey);
            if ($segmentConfig === null) {
                return [false, false];
            }
            $match = $this->evaluateConfig($segmentConfig, $context, [...$segPath, $config->key], false);
            if ($match === null) {
                return [false, false];
            }

            return [$match->value->value === true, true];
        };

        return Operators::evaluate($value, $exists, $criterion, $segment);
    }

    private function resolveWeighted(WeightedValues $wv, string $configKey, ContextSet $context): ?WeightedResult
    {
        $missing = false;
        if ($wv->hashByPropertyName === '') {
            $fraction = ($this->random)();
        } else {
            [$exists, $value] = $context->get($wv->hashByPropertyName);
            $missing = !$exists || $value === null;
            $input = $configKey . ($missing ? '' : GoFormat::hashInputString($value));
            $fraction = self::hashZeroToOne($input);
        }

        $total = 0;
        foreach ($wv->entries as $entry) {
            $total += $entry->weight;
        }
        $threshold = $fraction * $total;
        $running = 0;
        foreach ($wv->entries as $i => $entry) {
            $running += $entry->weight;
            if ($running >= $threshold) {
                return new WeightedResult($entry->value, $i, $missing ? $wv->hashByPropertyName : null);
            }
        }
        if ($wv->entries !== []) {
            return new WeightedResult($wv->entries[0]->value, 0, $missing ? $wv->hashByPropertyName : null);
        }

        return null;
    }

    /**
     * Murmur3 (x86, 32-bit, seed 0) of the UTF-8 bytes, over math.MaxUint32
     * (sdk-go evalcore/hashing.go), not 2^32.
     */
    public static function hashZeroToOne(string $input): float
    {
        return hexdec(hash('murmur3a', $input)) / 4294967295;
    }

    private static function hasTargetingRules(Config $config): bool
    {
        foreach ([$config->defaultRules, $config->environmentRules ?? []] as $rules) {
            foreach ($rules as $rule) {
                foreach ($rule->criteria as $c) {
                    if ($c->operator !== 'ALWAYS_TRUE') {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
