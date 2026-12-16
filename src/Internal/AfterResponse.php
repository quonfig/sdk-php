<?php

declare(strict_types=1);

namespace Quonfig\Internal;

/**
 * The SDK's one post-response phase. At request shutdown it runs after
 * every other shutdown function (the app's included), in this order:
 *
 *   1. fastcgi_finish_request(), where it exists (PHP-FPM, FrankenPHP),
 *      so no user waits for what follows, then session_write_close() when
 *      a session is open: the session module releases its lock only after
 *      every shutdown function, so the user's next request would block on
 *      session_start() behind a refresh or a telemetry POST;
 *   2. the due config refreshes, which may record delivery failover
 *      counters into telemetry;
 *   3. the telemetry closes (append the request's window, compact and
 *      send when due), so those counters are in the window they close.
 *
 * Nothing else in the SDK calls fastcgi_finish_request(): ending the
 * response anywhere but here would cut off a live request.
 *
 * @internal
 */
final class AfterResponse
{
    /** @var array<string, \Closure(): void> */
    private static array $refresh = [];

    /** @var array<string, \Closure(): void> */
    private static array $final = [];

    private static bool $registered = false;

    /**
     * Ends the response before the tasks run (tests replace it). Null:
     * fastcgi_finish_request() where it exists.
     *
     * @var (\Closure(): void)|null
     */
    public static ?\Closure $finisher = null;

    private function __construct() {}

    /** Run $task in phase 2, once per $key. */
    public static function refresh(string $key, \Closure $task): void
    {
        self::$refresh[$key] ??= $task;
        self::register();
    }

    /** Run $task in phase 3, once per $key. */
    public static function final(string $key, \Closure $task): void
    {
        self::$final[$key] ??= $task;
        self::register();
    }

    /** Whether a task is pending under $key (either phase). */
    public static function pending(string $key): bool
    {
        return isset(self::$refresh[$key]) || isset(self::$final[$key]);
    }

    private static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        register_shutdown_function(static function (): void {
            // Registered from a shutdown function, so it runs after every
            // other one.
            register_shutdown_function(static function (): void {
                self::run();
            });
        });
    }

    /** Run every pending task now, in phase order (the shutdown hook; tests). */
    public static function run(): void
    {
        if (self::$refresh === [] && self::$final === []) {
            self::$registered = false;

            return;
        }
        $finish = self::$finisher;
        if ($finish !== null) {
            $finish();
        } elseif (\function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        if (\function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        // Tasks keep what they capture alive until every phase is done
        // (a refresh's failover callback holds the telemetry it reports to).
        // A refresh added by a task still runs before the next close.
        $done = [];
        while (self::$final !== [] || self::$refresh !== []) {
            if (self::$refresh !== []) {
                $key = array_key_first(self::$refresh);
                $done[] = $task = self::$refresh[$key];
                unset(self::$refresh[$key]);
            } else {
                $key = array_key_first(self::$final);
                $done[] = $task = self::$final[$key];
                unset(self::$final[$key]);
            }
            self::call($task);
        }
        self::$registered = false;
        unset($done);
    }

    private static function call(\Closure $task): void
    {
        try {
            $task();
        } catch (\Throwable) {
            // Never surface from shutdown; the next request retries.
        }
    }
}
