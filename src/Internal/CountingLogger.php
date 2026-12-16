<?php

declare(strict_types=1);

namespace Quonfig\Internal;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Passes every record on to $inner and counts WARNING and above. Untyped
 * like ErrorLogLogger, for psr/log 1, 2 and 3.
 *
 * @internal
 */
final class CountingLogger extends AbstractLogger
{
    private const LOUD = [LogLevel::WARNING, LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY];

    public int $warnings = 0;

    public function __construct(private readonly LoggerInterface $inner) {}

    /**
     * @param mixed        $level
     * @param mixed        $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        if (\in_array($level, self::LOUD, true)) {
            ++$this->warnings;
        }
        if (\is_string($message) || $message instanceof \Stringable) {
            $this->inner->log($level, (string) $message, $context);
        }
    }
}
