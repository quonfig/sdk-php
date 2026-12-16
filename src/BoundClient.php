<?php

declare(strict_types=1);

namespace Quonfig;

use Quonfig\Internal\Engine;
use Quonfig\Internal\Evaluator\ContextSet;

/**
 * A client with a context bound to it, from Client::withContext(). It is
 * request-scoped: build one per request, never store it on a singleton.
 */
final class BoundClient
{
    use Getters;

    /**
     * @internal create with Client::withContext()
     *
     * @param \Closure(): Engine $engine the client's current snapshot
     */
    public function __construct(
        private readonly \Closure $engine,
        private readonly ContextSet $context,
    ) {}

    private function engine(): Engine
    {
        return ($this->engine)();
    }

    private function boundContext(): ContextSet
    {
        return $this->context;
    }
}
