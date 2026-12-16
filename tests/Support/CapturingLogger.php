<?php

declare(strict_types=1);

namespace Quonfig\Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * PSR-3 logger that records every line, for tests that assert what the SDK
 * logs. The log() signature leaves $message untyped and returns void so it is
 * compatible with psr/log 1.x, 2.x and 3.x alike.
 */
final class CapturingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string}> */
    public array $records = [];

    /**
     * @param mixed $level
     * @param mixed $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level' => \is_string($level) ? $level : get_debug_type($level),
            'message' => \is_string($message) || $message instanceof \Stringable ? (string) $message : get_debug_type($message),
        ];
    }

    /** @return list<string> */
    public function messages(): array
    {
        return array_map(static fn(array $r): string => $r['message'], $this->records);
    }
}
