<?php

declare(strict_types=1);

namespace Quonfig\Internal;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * The default logger: WARNING and above to error_log(). $message is untyped
 * and log() returns void so the class is compatible with psr/log 1, 2 and 3.
 *
 * @internal
 */
final class ErrorLogLogger extends AbstractLogger
{
    private const LOUD = [LogLevel::WARNING, LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY];

    /**
     * @param mixed        $level
     * @param mixed        $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        if (\in_array($level, self::LOUD, true) && (\is_string($message) || $message instanceof \Stringable)) {
            error_log(strtoupper((string) $level) . ' ' . $message);
        }
    }
}
