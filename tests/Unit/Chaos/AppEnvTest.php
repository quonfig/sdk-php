<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Chaos;

use PHPUnit\Framework\TestCase;
use Quonfig\Chaos\AppEnv;

/**
 * The app process must build the same client locally as in CI: a developer
 * shell that exports QUONFIG_DIR (datadir mode wins over sdkKey),
 * QUONFIG_ENVIRONMENT, QUONFIG_DOMAIN or QUONFIG_BACKEND_SDK_KEY must not
 * leak into it.
 */
final class AppEnvTest extends TestCase
{
    public function testDropsEveryQuonfigVariableAndKeepsTheRest(): void
    {
        $env = AppEnv::forApp([
            'PATH' => '/usr/bin',
            'HOME' => '/home/u',
            'QUONFIG_DIR' => '/work/our-config',
            'QUONFIG_ENVIRONMENT' => 'production',
            'QUONFIG_DOMAIN' => 'quonfig-localhost',
            'QUONFIG_BACKEND_SDK_KEY' => 'real-key',
            'QUONFIG_KEYSET' => 'secret',
        ]);

        self::assertSame(['PATH' => '/usr/bin', 'HOME' => '/home/u'], $env);
    }

    public function testLeavesNonQuonfigPrefixesAlone(): void
    {
        self::assertSame(['MY_QUONFIG_DIR' => 'x', 'quonfig_dir' => 'y'], AppEnv::forApp(['MY_QUONFIG_DIR' => 'x', 'quonfig_dir' => 'y']));
    }
}
