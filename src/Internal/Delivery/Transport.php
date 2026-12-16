<?php

declare(strict_types=1);

namespace Quonfig\Internal\Delivery;

/**
 * One hedged fetch cycle of GET /api/v2/configs across the delivery legs.
 *
 * @internal
 */
interface Transport
{
    /**
     * Fire the primary; fire the secondary at once if the primary fails,
     * or in parallel once the primary has been pending for $hedgeDelay.
     * Each leg aborts $hedgeAbort after it starts, or at $deadline (unix
     * time) if that is sooner. $onLeg gets each fired leg's LegResult as it
     * settles.
     *
     * @param list<string>             $urls  delivery base URLs, primary first
     * @param list<?string>            $etags If-None-Match per leg
     * @param \Closure(LegResult): void $onLeg
     */
    public function fetch(array $urls, array $etags, float $hedgeDelay, float $hedgeAbort, ?float $deadline, \Closure $onLeg): void;
}
