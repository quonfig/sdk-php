<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * The client could not obtain a config snapshot on a host that had none,
 * and onInitFailure is "fail" (the default). Thrown by the Client
 * constructor, which is the init call.
 *
 * $reason is "unavailable" (every attempt failed until initTimeout),
 * "unauthorized" (every delivery leg rejected the SDK key; raised at once)
 * or "timeout" (see InitializationTimeoutError). The message names the delivery
 * hosts and each leg's error, never the SDK key, URL userinfo or a response
 * body.
 */
class InitializationError extends QuonfigException
{
    public function __construct(
        string $message,
        /** "unavailable", "unauthorized" or "timeout" */
        public readonly string $reason,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
