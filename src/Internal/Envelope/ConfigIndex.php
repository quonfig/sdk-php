<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/**
 * A snapshot's configs by key, decoded lazily.
 *
 * Serialized (into the shared snapshot store) as one serialize() blob per
 * config. Loading a snapshot then only unpacks the blobs; a config is
 * decoded the first time a request evaluates it (or a segment it uses), so
 * the per-request cost follows the keys a request reads, not the size of
 * the workspace (plan section 1, "Per-request cost budget").
 *
 * @internal
 *
 * @implements \ArrayAccess<string, Config>
 * @implements \IteratorAggregate<string, Config>
 */
final class ConfigIndex implements \ArrayAccess, \IteratorAggregate, \Countable
{
    /** Classes a config blob may contain. */
    public const ALLOWED_CLASSES = [
        Config::class,
        ConfigType::class,
        Criterion::class,
        Provided::class,
        Rule::class,
        Value::class,
        ValueType::class,
        WeightedEntry::class,
        WeightedValues::class,
        \stdClass::class,
    ];

    /** @var array<string, Config> */
    private array $decoded;

    /** @var array<string, string> serialized configs not decoded yet */
    private array $blobs = [];

    /** @var list<string> */
    private array $keys;

    /** @param array<string, Config> $configs */
    public function __construct(array $configs = [])
    {
        $this->decoded = $configs;
        $this->keys = array_map('strval', array_keys($configs));
    }

    public function get(string $key): ?Config
    {
        if (isset($this->decoded[$key])) {
            return $this->decoded[$key];
        }
        $blob = $this->blobs[$key] ?? null;
        if ($blob === null) {
            return null;
        }
        unset($this->blobs[$key]);
        $config = @unserialize($blob, ['allowed_classes' => self::ALLOWED_CLASSES]);
        if (!$config instanceof Config) {
            return null; // a corrupt store entry reads as a missing key
        }

        return $this->decoded[$key] = $config;
    }

    public function has(string $key): bool
    {
        return isset($this->decoded[$key]) || isset($this->blobs[$key]);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return $this->keys;
    }

    public function count(): int
    {
        return \count($this->keys);
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->has((string) $offset);
    }

    public function offsetGet(mixed $offset): ?Config
    {
        return $this->get((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new \LogicException('ConfigIndex is immutable');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new \LogicException('ConfigIndex is immutable');
    }

    /** @return \Generator<string, Config> */
    public function getIterator(): \Generator
    {
        foreach ($this->keys as $key) {
            $config = $this->get($key);
            if ($config !== null) {
                yield $key => $config;
            }
        }
    }

    /** @return array{blobs: array<string, string>} */
    public function __serialize(): array
    {
        $blobs = [];
        foreach ($this->keys as $key) {
            $blobs[$key] = $this->blobs[$key] ?? serialize($this->decoded[$key]);
        }

        return ['blobs' => $blobs];
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        $this->decoded = [];
        $this->blobs = [];
        $blobs = $data['blobs'] ?? [];
        if (\is_array($blobs)) {
            foreach ($blobs as $key => $blob) {
                if (\is_string($blob)) {
                    $this->blobs[(string) $key] = $blob;
                }
            }
        }
        $this->keys = array_map('strval', array_keys($this->blobs));
    }
}
