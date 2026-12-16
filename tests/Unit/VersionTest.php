<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Quonfig\Version;

final class VersionTest extends TestCase
{
    public function testVersionIsFirstRelease(): void
    {
        self::assertSame('0.1.0', Version::VERSION);
    }

    public function testVersionIsSemver(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', Version::VERSION);
    }

    public function testSdkVersionHeaderValue(): void
    {
        // Sent as X-Quonfig-SDK-Version on every config fetch and telemetry
        // POST; api-telemetry derives client name and version from it.
        self::assertSame('php-0.1.0', Version::sdkVersionHeader());
    }
}
