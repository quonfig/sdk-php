<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/get_feature_flag.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class GetFeatureFlagTest extends IntegrationTestCase
{
    // get returns the underlying value for a feature flag
    public function testGetReturnsTheUnderlyingValueForAFeatureFlag(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('feature-flag.integer');
        self::assertSame(3, $actual, '$client->getInt(\'feature-flag.integer\')');
        $this->acknowledgeExpectedWarnings();
    }

    // get returns the underlying value for a feature flag that matches the highest precedent rule
    public function testGetReturnsTheUnderlyingValueForAFeatureFlagThatMatchesTheHighestPrecedentRule(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('feature-flag.integer', ['user' => ['key' => 'michael']]);
        self::assertSame(5, $actual, '$client->getInt(\'feature-flag.integer\', [\'user\' => [\'key\' => \'michael\']])');
        $this->acknowledgeExpectedWarnings();
    }
}
