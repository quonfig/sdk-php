<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/datadir_value_type.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class DatadirValueTypeTest extends IntegrationTestCase
{
    // datadir int config value is loaded as a number, not a string
    public function testDatadirIntConfigValueIsLoadedAsANumberNotAString(): void
    {
        $client = $this->newClient(['datadir' => $this->dataDir(), 'environment' => 'Production']);
        self::assertSame(123, $client->getInt('brand.new.int'));
        $raw = $client->evaluateDetails('brand.new.int')->value;
        self::assertTrue(is_int($raw) || is_float($raw), 'datadir loader must load brand.new.int as a number, got ' . get_debug_type($raw));
    }

    // datadir double config value is loaded as a number, not a string
    public function testDatadirDoubleConfigValueIsLoadedAsANumberNotAString(): void
    {
        $client = $this->newClient(['datadir' => $this->dataDir(), 'environment' => 'Production']);
        self::assertSame(9.95, $client->getFloat('my-double-key'));
        $raw = $client->evaluateDetails('my-double-key')->value;
        self::assertTrue(is_int($raw) || is_float($raw), 'datadir loader must load my-double-key as a number, got ' . get_debug_type($raw));
    }
}
