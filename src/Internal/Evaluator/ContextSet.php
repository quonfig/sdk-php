<?php

declare(strict_types=1);

namespace Quonfig\Internal\Evaluator;

/**
 * The evaluation context: named contexts, each a map of properties, e.g.
 * ['user' => ['key' => 'u1', 'plan' => 'pro']]. Layers merge by whole named
 * context (sdk-go context.go Merge): a later layer's "user" replaces an
 * earlier "user" entirely.
 *
 * @internal
 */
final class ContextSet
{
    /** @param array<string, array<string, mixed>> $contexts */
    private function __construct(public readonly array $contexts) {}

    /**
     * @param array<mixed> $contexts
     *
     * @throws \InvalidArgumentException when it is not a map of maps
     */
    public static function from(array $contexts): self
    {
        $out = [];
        foreach ($contexts as $name => $props) {
            if (!\is_array($props)) {
                throw new \InvalidArgumentException(\sprintf('context "%s" must be an array of properties, got %s', $name, get_debug_type($props)));
            }
            $named = [];
            foreach ($props as $k => $v) {
                $named[(string) $k] = $v;
            }
            $out[(string) $name] = $named;
        }

        return new self($out);
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /** $over's named contexts replace this set's contexts of the same name. */
    public function mergedWith(self $over): self
    {
        if ($over->contexts === []) {
            return $this;
        }
        if ($this->contexts === []) {
            return $over;
        }

        return new self(array_replace($this->contexts, $over->contexts));
    }

    /**
     * Look up "name.prop": split at the first dot; a name with no dot is a
     * property of the unnamed ("") context.
     *
     * @return array{bool, mixed} [exists, value]
     */
    public function get(string $propertyName): array
    {
        $dot = strpos($propertyName, '.');
        $name = $dot === false ? '' : substr($propertyName, 0, $dot);
        $key = $dot === false ? $propertyName : substr($propertyName, $dot + 1);
        if (!isset($this->contexts[$name]) || !\array_key_exists($key, $this->contexts[$name])) {
            return [false, null];
        }

        return [true, $this->contexts[$name][$key]];
    }
}
