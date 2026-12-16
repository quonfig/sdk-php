<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/**
 * Turns a failover/ordering scenario's chaos list into timed toxiproxy
 * steps. Each alias faults the primary leg ('http', or 'sse' for
 * sse_down_ms) and clears itself after its own duration, so the rig needs
 * no explicit clear event (sdk-ruby failover_apply_inject, sdk-go
 * applyFailoverInject). A shape the rig cannot apply fails the run, never a
 * printed no-op.
 */
final class Injections
{
    private function __construct() {}

    /**
     * @param array<mixed> $events the scenario's `chaos` list
     *
     * @return list<InjectStep> ordered by time (stable)
     *
     * @throws InvalidExpectation
     */
    public static function plan(array $events): array
    {
        $steps = [];
        foreach ($events as $ev) {
            $inj = \is_array($ev) ? ($ev['inject'] ?? null) : null;
            if (!\is_array($ev) || !\is_array($inj)) {
                throw new InvalidExpectation('failover chaos: unhandled event ' . json_encode($ev) . ' (the failover rig only applies self-clearing inject aliases)');
            }
            $at = \is_int($ev['at_ms'] ?? null) ? $ev['at_ms'] : 0;
            $name = \is_string($inj['name'] ?? null) ? $inj['name'] : 'primary_fault';
            $label = json_encode($inj, JSON_UNESCAPED_SLASHES) ?: $name;
            $pre = $at <= 0;
            if (($ms = self::ms($inj, 'primary_refused_ms')) !== null) {
                $steps[] = new InjectStep($at, 'http', 'disable', null, $pre, $label);
                $steps[] = new InjectStep($at + $ms, 'http', 'enable', null, false, "restore {$name}");
            } elseif (($ms = self::ms($inj, 'primary_hang_ms')) !== null) {
                $steps[] = new InjectStep($at, 'http', 'add_toxic', ['name' => $name, 'type' => 'timeout', 'stream' => 'downstream', 'attributes' => ['timeout' => $ms]], $pre, $label);
                $steps[] = new InjectStep($at + $ms, 'http', 'remove_toxic', ['name' => $name], false, "restore {$name}");
            } elseif (($ms = self::ms($inj, 'primary_latency_ms')) !== null) {
                $steps[] = new InjectStep($at, 'http', 'add_toxic', ['name' => $name, 'type' => 'latency', 'stream' => 'downstream', 'attributes' => ['latency' => $ms]], $pre, $label);
                $steps[] = new InjectStep($at + $ms, 'http', 'remove_toxic', ['name' => $name], false, "restore {$name}");
            } elseif (($ms = self::ms($inj, 'sse_down_ms')) !== null) {
                $steps[] = new InjectStep($at, 'sse', 'disable', null, $pre, $label);
                $steps[] = new InjectStep($at + $ms, 'sse', 'enable', null, false, "restore {$name}");
            } else {
                throw new InvalidExpectation('failover inject: unhandled shape ' . $label);
            }
        }
        // Stable sort by time: usort is stable since PHP 8.0.
        usort($steps, static fn(InjectStep $a, InjectStep $b): int => $a->atMs <=> $b->atMs);

        return $steps;
    }

    /** @param array<mixed> $inject */
    private static function ms(array $inject, string $key): ?int
    {
        $v = $inject[$key] ?? null;

        return \is_int($v) ? $v : null;
    }
}
