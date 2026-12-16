<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

use Psr\Log\LoggerInterface;
use Quonfig\Internal\Clock;
use Quonfig\Internal\Store\ApcuStore;

/**
 * Picks the telemetry sender for this SAPI (plan D10):
 *   - cli, phpdbg, embed (scripts, queue workers, RoadRunner/Octane
 *     workers): the in-process aggregator;
 *   - every other SAPI (php-fpm, mod_php, FrankenPHP, the built-in
 *     server) with APCu: the shared APCu window (T2);
 *   - those without APCu: off, with one INFO per process.
 * Telemetry needs an SDK key (the endpoint authenticates with it and
 * attributes the data to its workspace), a telemetry URL, and at least one
 * kind of data to collect (sdk-go Options.TelemetryEnabled).
 *
 * @internal
 */
final class TelemetryFactory
{
    public const IN_PROCESS_SAPIS = ['cli', 'phpdbg', 'embed'];

    private static bool $offLogged = false;

    private function __construct() {}

    /**
     * @param 'none'|'shapes_only'|'periodic_example' $contextMode
     * @param string|null                             $sapi        PHP_SAPI by default
     */
    public static function create(
        bool $enabled,
        ?string $sdkKey,
        string $telemetryUrl,
        bool $collectSummaries,
        string $contextMode,
        string $storeId,
        LoggerInterface $logger,
        Clock $clock,
        ?string $sapi = null,
        ?Poster $poster = null,
    ): ?Telemetry {
        if (!$enabled || $sdkKey === null || $sdkKey === '' || $telemetryUrl === '') {
            return null;
        }
        if (!$collectSummaries && $contextMode === Telemetry::MODE_NONE) {
            return null;
        }
        $url = rtrim($telemetryUrl, '/') . '/api/v1/telemetry/';
        $poster ??= new CurlPoster($sdkKey);
        $sapi ??= \PHP_SAPI;
        if (\in_array($sapi, self::IN_PROCESS_SAPIS, true)) {
            return new InProcessTelemetry($poster, $url, $logger, $clock, $collectSummaries, $contextMode);
        }
        if (ApcuStore::available()) {
            return new ApcuTelemetry($storeId, $poster, $url, $logger, $clock, $collectSummaries, $contextMode);
        }
        if (!self::$offLogged) {
            self::$offLogged = true;
            $logger->info(\sprintf('[quonfig] telemetry is off: under the %s SAPI it aggregates across requests in APCu, which is not enabled. Flag evaluation is unaffected.', $sapi));
        }

        return null;
    }
}
