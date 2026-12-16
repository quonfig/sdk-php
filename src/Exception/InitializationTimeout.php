<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * InitFailed with reason "timeout": initTimeout ran out while the last
 * attempt was still waiting on delivery (the legs hung), or before any
 * attempt could run.
 */
final class InitializationTimeout extends InitFailed
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 'timeout', $previous);
    }
}
