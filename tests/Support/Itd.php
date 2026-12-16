<?php

declare(strict_types=1);

namespace Quonfig\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Paths into integration-test-data: a sibling checkout (the CI layout), or
 * the checkout named by QUONFIG_ITD_DIR.
 */
final class Itd
{
    public static function path(string $relative): string
    {
        $override = getenv('QUONFIG_ITD_DIR');
        $root = \is_string($override) && $override !== ''
            ? $override
            : \dirname(__DIR__, 3) . '/integration-test-data';
        $path = rtrim($root, '/') . '/' . ltrim($relative, '/');
        if (!file_exists($path)) {
            Assert::fail("integration-test-data file not found at {$path}: check out quonfig/integration-test-data next to sdk-php, or set QUONFIG_ITD_DIR to a checkout");
        }

        return $path;
    }
}
