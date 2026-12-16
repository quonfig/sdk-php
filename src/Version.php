<?php

declare(strict_types=1);

namespace Quonfig;

/**
 * The SDK's own version. Release tooling bumps VERSION; it is reported to
 * Quonfig in the X-Quonfig-SDK-Version header.
 */
final class Version
{
    public const VERSION = '0.1.0';

    private function __construct() {}

    public static function sdkVersionHeader(): string
    {
        return 'php-' . self::VERSION;
    }
}
