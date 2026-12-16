<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/** One timed toxiproxy action of a scenario (see Injections). */
final class InjectStep
{
    /**
     * @param 'disable'|'enable'|'add_toxic'|'remove_toxic' $action
     * @param array<string, mixed>|null                    $toxic
     */
    public function __construct(
        public readonly int $atMs,
        public readonly string $proxy,
        public readonly string $action,
        public readonly ?array $toxic,
        public readonly bool $preInit,
        public readonly string $label,
    ) {}
}
