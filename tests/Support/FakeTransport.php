<?php

declare(strict_types=1);

namespace Quonfig\Tests\Support;

use Quonfig\Internal\Delivery\LegResult;
use Quonfig\Internal\Delivery\Transport;
use Quonfig\Internal\Envelope\ConfigEnvelope;

/**
 * A Transport that answers each fetch cycle from a script. Each cycle is a
 * list of legs (in the order they "arrive"); the last cycle repeats. A leg
 * may advance the fake clock to model a slow or hung leg.
 */
final class FakeTransport implements Transport
{
    /** @var list<array{urls: list<string>, etags: list<?string>, deadline: ?float}> */
    public array $calls = [];

    /**
     * @param list<list<array{index?: int, status?: int, envelope?: ConfigEnvelope, notModified?: bool, error?: string, timedOut?: bool, etag?: string, takes?: float}>> $cycles
     */
    public function __construct(private array $cycles, private readonly ?FakeClock $clock = null) {}

    /** @param list<list<array<string, mixed>>> $cycles */
    public function script(array $cycles): void
    {
        $this->cycles = $cycles;
    }

    public function fetch(array $urls, array $etags, float $hedgeDelay, float $hedgeAbort, ?float $deadline, \Closure $onLeg): void
    {
        $this->calls[] = ['urls' => $urls, 'etags' => $etags, 'deadline' => $deadline];
        $cycle = \count($this->calls) - 1 < \count($this->cycles) ? $this->cycles[\count($this->calls) - 1] : $this->cycles[\count($this->cycles) - 1];
        foreach ($cycle as $i => $leg) {
            if (isset($leg['takes'])) {
                $this->clock?->advance($leg['takes']);
            }
            $index = $leg['index'] ?? $i;
            $onLeg(new LegResult(
                index: $index,
                url: $urls[$index] ?? '',
                status: $leg['status'] ?? 0,
                envelope: $leg['envelope'] ?? null,
                notModified: $leg['notModified'] ?? false,
                error: $leg['error'] ?? null,
                timedOut: $leg['timedOut'] ?? false,
                etag: $leg['etag'] ?? null,
            ));
        }
    }

    public static function envelope(int $generation, string $version = 'v1', string $key = 'k', string $value = 'x'): ConfigEnvelope
    {
        return ConfigEnvelope::fromJson(json_encode([
            'meta' => ['version' => $version, 'environment' => 'production', 'generation' => $generation],
            'configs' => [[
                'id' => 'id-' . $key,
                'key' => $key,
                'type' => 'config',
                'valueType' => 'string',
                'sendToClientSdk' => false,
                'default' => ['rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'string', 'value' => $value]]]],
            ]],
        ], JSON_THROW_ON_ERROR), new CapturingLogger());
    }
}
