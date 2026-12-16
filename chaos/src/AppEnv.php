<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/**
 * The environment the runner gives the app process: its own, minus every
 * QUONFIG_* variable. The Client reads QUONFIG_DIR (datadir mode, which wins
 * over sdkKey), QUONFIG_ENVIRONMENT, QUONFIG_DOMAIN and
 * QUONFIG_BACKEND_SDK_KEY; a developer shell that exports any of them would
 * build a different client locally than in CI.
 */
final class AppEnv
{
    private function __construct() {}

    /**
     * @param array<string, string> $env
     *
     * @return array<string, string>
     */
    public static function forApp(array $env): array
    {
        return array_filter($env, static fn(string $name): bool => !str_starts_with($name, 'QUONFIG_'), ARRAY_FILTER_USE_KEY);
    }
}
