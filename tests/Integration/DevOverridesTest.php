<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/dev_overrides.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class DevOverridesTest extends IntegrationTestCase
{
    // override fires when quonfig-user.email matches
    public function testOverrideFiresWhenQuonfigUserEmailMatches(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['quonfig-user' => ['email' => 'bob@foo.com']]);
        $actual = $scope->featureIsOn('feature-flag.dev-override');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.dev-override\')');
        $this->acknowledgeExpectedWarnings();
    }

    // override does not fire when attribute absent (prod simulation)
    public function testOverrideDoesNotFireWhenAttributeAbsentProdSimulation(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'bob@foo.com']]);
        $actual = $scope->featureIsOn('feature-flag.dev-override');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.dev-override\')');
        $this->acknowledgeExpectedWarnings();
    }

    // override matches any email in IS_ONE_OF list
    public function testOverrideMatchesAnyEmailInISONEOFList(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['quonfig-user' => ['email' => 'alice@foo.com']]);
        $actual = $scope->featureIsOn('feature-flag.dev-override.multi-email');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.dev-override.multi-email\')');
        $this->acknowledgeExpectedWarnings();
    }

    // override beats customer rule by priority
    public function testOverrideBeatsCustomerRuleByPriority(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['quonfig-user' => ['email' => 'bob@foo.com'], 'user' => ['country' => 'DE']]);
        $actual = $scope->featureIsOn('feature-flag.dev-override.priority');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.dev-override.priority\')');
        $this->acknowledgeExpectedWarnings();
    }
}
