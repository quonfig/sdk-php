<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

use Psr\Log\AbstractLogger;

/**
 * The chaos app process's PSR-3 logger: one JSON object per line
 * ({"level", "message"}), appended with a lock, so the runner (another
 * process) can count sdkLog lines while the client runs. The log()
 * signature is compatible with psr/log 1.x, 2.x and 3.x.
 */
final class JsonLinesLogger extends AbstractLogger
{
    public function __construct(private readonly string $path) {}

    /**
     * @param mixed        $level
     * @param mixed        $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $line = json_encode([
            'level' => \is_string($level) ? $level : get_debug_type($level),
            'message' => \is_string($message) || $message instanceof \Stringable ? (string) $message : get_debug_type($message),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
