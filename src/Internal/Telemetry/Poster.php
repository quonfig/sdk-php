<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

/**
 * Sends one telemetry POST.
 *
 * @internal
 */
interface Poster
{
    /**
     * POST $body as JSON to $url. Returns [status, Retry-After header,
     * first 1 KiB of the body]; status 0 with the error text in the third
     * element when no response came back ("timeout" for a deadline).
     *
     * @param float $timeout overall deadline in seconds
     *
     * @return array{int, string, string}
     */
    public function post(string $url, string $body, float $timeout): array;
}
