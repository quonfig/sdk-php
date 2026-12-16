<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/enabled_with_contexts.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class EnabledWithContextsTest extends IntegrationTestCase
{
    // returns true from global context
    public function testReturnsTrueFromGlobalContext(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['' => ['domain' => 'prefab.cloud'], 'user' => ['key' => 'michael']]);
        $actual = $scope->featureIsOn('feature-flag.in-seg.segment-and');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-seg.segment-and\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false due to local context override
    public function testReturnsFalseDueToLocalContextOverride(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['' => ['domain' => 'prefab.cloud'], 'user' => ['key' => 'michael']]);
        $actual = $scope->featureIsOn('feature-flag.in-seg.segment-and', ['user' => ['key' => 'james']]);
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.in-seg.segment-and\', [\'user\' => [\'key\' => \'james\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for untouched scope context
    public function testReturnsFalseForUntouchedScopeContext(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['' => ['domain' => 'example.com'], 'user' => ['key' => 'nobody']]);
        $actual = $scope->featureIsOn('feature-flag.in-seg.segment-and');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.in-seg.segment-and\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false due to partial scope context override of user.key
    public function testReturnsFalseDueToPartialScopeContextOverrideOfUserKey(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['' => ['domain' => 'example.com'], 'user' => ['key' => 'nobody']]);
        $actual = $scope->featureIsOn('feature-flag.in-seg.segment-and', ['user' => ['key' => 'michael']]);
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.in-seg.segment-and\', [\'user\' => [\'key\' => \'michael\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false due to partial scope context override of domain
    public function testReturnsFalseDueToPartialScopeContextOverrideOfDomain(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['' => ['domain' => 'example.com'], 'user' => ['key' => 'nobody']]);
        $actual = $scope->featureIsOn('feature-flag.in-seg.segment-and', ['' => ['domain' => 'prefab.cloud']]);
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.in-seg.segment-and\', [\'\' => [\'domain\' => \'prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true due to local override of domain when scope user.key already matches
    public function testReturnsTrueDueToLocalOverrideOfDomainWhenScopeUserKeyAlreadyMatches(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['' => ['domain' => 'example.com'], 'user' => ['key' => 'michael']]);
        $actual = $scope->featureIsOn('feature-flag.in-seg.segment-and', ['' => ['domain' => 'prefab.cloud']]);
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-seg.segment-and\', [\'\' => [\'domain\' => \'prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true due to full scope context override of user.key and domain
    public function testReturnsTrueDueToFullScopeContextOverrideOfUserKeyAndDomain(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['' => ['domain' => 'example.com'], 'user' => ['key' => 'nobody']]);
        $actual = $scope->featureIsOn('feature-flag.in-seg.segment-and', ['user' => ['key' => 'michael'], '' => ['domain' => 'prefab.cloud']]);
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-seg.segment-and\', [\'user\' => [\'key\' => \'michael\'], \'\' => [\'domain\' => \'prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for rule with different case on context property name
    public function testReturnsFalseForRuleWithDifferentCaseOnContextPropertyName(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('mixed.case.property.name', ['user' => ['IsHuman' => 'verified']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'mixed.case.property.name\', [\'user\' => [\'IsHuman\' => \'verified\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for matching case on context property name
    public function testReturnsTrueForMatchingCaseOnContextPropertyName(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('mixed.case.property.name', ['user' => ['isHuman' => 'verified']]);
        self::assertSame(true, $actual, '$client->featureIsOn(\'mixed.case.property.name\', [\'user\' => [\'isHuman\' => \'verified\']])');
        $this->acknowledgeExpectedWarnings();
    }
}
