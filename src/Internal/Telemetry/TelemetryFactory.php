<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

use Psr\Log\LoggerInterface;
use Quonfig\Internal\Clock;
use Quonfig\Internal\Store\ApcuStore;

/**
 * Picks the telemetry sender for this SAPI (plan D10):
 *   - cli, phpdbg, embed (scripts, queue workers, RoadRunner/Octane
 *     workers) and a FrankenPHP worker ($_SERVER['FRANKENPHP_WORKER'], the
 *     flag FrankenPHP sets in worker mode): the in-process aggregator. A
 *     worker's shutdown runs only when it exits, so the APCu ring's
 *     per-request post-response phase would never run there;
 *   - SAPIs that can end the response early (fastcgi_finish_request():
 *     php-fpm, classic FrankenPHP) with APCu: the shared APCu window (T2), whose
 *     compaction and send run after the response;
 *   - the rest (mod_php, the built-in server, any SAPI without
 *     fastcgi_finish_request()), and FPM without APCu: off, with one INFO
 *     per process. Without an early response end the compaction and the
 *     POST would run inside the user's request.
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
     * @param string|null                             $sapi             PHP_SAPI by default
     * @param bool|null                               $canFinishRequest whether fastcgi_finish_request() exists, by default
     * @param bool|null                               $frankenphpWorker whether this is a FrankenPHP worker, by default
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
        ?bool $canFinishRequest = null,
        ?bool $frankenphpWorker = null,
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
        $frankenphpWorker ??= $sapi === 'frankenphp' && self::frankenphpWorker();
        if ($frankenphpWorker || \in_array($sapi, self::IN_PROCESS_SAPIS, true)) {
            return new InProcessTelemetry($poster, $url, $logger, $clock, $collectSummaries, $contextMode);
        }
        $canFinishRequest ??= \function_exists('fastcgi_finish_request');
        if ($canFinishRequest && ApcuStore::available()) {
            return new ApcuTelemetry($storeId, $poster, $url, $logger, $clock, $collectSummaries, $contextMode);
        }
        if (!self::$offLogged) {
            self::$offLogged = true;
            $logger->info($canFinishRequest
                ? \sprintf('[quonfig] telemetry is off: under the %s SAPI it aggregates across requests in APCu, which is not enabled. Flag evaluation is unaffected.', $sapi)
                : \sprintf('[quonfig] telemetry is off: the %s SAPI cannot end the response early (no fastcgi_finish_request()), so sending would delay requests. Flag evaluation is unaffected.', $sapi));
        }

        return null;
    }

    private static function frankenphpWorker(): bool
    {
        $flag = $_SERVER['FRANKENPHP_WORKER'] ?? getenv('FRANKENPHP_WORKER');

        return $flag !== false && $flag !== '' && $flag !== '0';
    }
}
