<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/context_precedence.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class ContextPrecedenceTest extends IntegrationTestCase
{
    // returns the correct `flag` value using the global context (1)
    public function testReturnsTheCorrectFlagValueUsingTheGlobalContext1(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['isHuman' => 'verified']]]);
        $actual = $client->featureIsOn('mixed.case.property.name');
        self::assertSame(true, $actual, '$client->featureIsOn(\'mixed.case.property.name\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `flag` value using the global context (2)
    public function testReturnsTheCorrectFlagValueUsingTheGlobalContext2(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['isHuman' => '?']]]);
        $actual = $client->featureIsOn('mixed.case.property.name');
        self::assertSame(false, $actual, '$client->featureIsOn(\'mixed.case.property.name\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `flag` value when local context clobbers global context (1)
    public function testReturnsTheCorrectFlagValueWhenLocalContextClobbersGlobalContext1(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['isHuman' => '?']]]);
        $actual = $client->featureIsOn('mixed.case.property.name', ['user' => ['isHuman' => 'verified']]);
        self::assertSame(true, $actual, '$client->featureIsOn(\'mixed.case.property.name\', [\'user\' => [\'isHuman\' => \'verified\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `flag` value when local context clobbers global context (2)
    public function testReturnsTheCorrectFlagValueWhenLocalContextClobbersGlobalContext2(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['isHuman' => 'verified']]]);
        $actual = $client->featureIsOn('mixed.case.property.name', ['user' => ['isHuman' => '?']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'mixed.case.property.name\', [\'user\' => [\'isHuman\' => \'?\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `flag` value when block context clobbers global context (1)
    public function testReturnsTheCorrectFlagValueWhenBlockContextClobbersGlobalContext1(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['isHuman' => 'verified']]]);
        $scope = $client->withContext(['user' => ['isHuman' => '?']]);
        $actual = $scope->featureIsOn('mixed.case.property.name');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'mixed.case.property.name\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `flag` value when block context clobbers global context (2)
    public function testReturnsTheCorrectFlagValueWhenBlockContextClobbersGlobalContext2(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['isHuman' => '?']]]);
        $scope = $client->withContext(['user' => ['isHuman' => 'verified']]);
        $actual = $scope->featureIsOn('mixed.case.property.name');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'mixed.case.property.name\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `flag` value when local context clobbers block context (1)
    public function testReturnsTheCorrectFlagValueWhenLocalContextClobbersBlockContext1(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['isHuman' => 'verified']]);
        $actual = $scope->featureIsOn('mixed.case.property.name', ['user' => ['isHuman' => '?']]);
        self::assertSame(false, $actual, '$scope->featureIsOn(\'mixed.case.property.name\', [\'user\' => [\'isHuman\' => \'?\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `flag` value when local context clobbers block context (2)
    public function testReturnsTheCorrectFlagValueWhenLocalContextClobbersBlockContext2(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['isHuman' => '?']]);
        $actual = $scope->featureIsOn('mixed.case.property.name', ['user' => ['isHuman' => 'verified']]);
        self::assertSame(true, $actual, '$scope->featureIsOn(\'mixed.case.property.name\', [\'user\' => [\'isHuman\' => \'verified\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value using the global context (1)
    public function testReturnsTheCorrectGetValueUsingTheGlobalContext1(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['email' => 'test@prefab.cloud']]]);
        $actual = $client->getString('basic.rule.config');
        self::assertSame('override', $actual, '$client->getString(\'basic.rule.config\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value using the global context (2)
    public function testReturnsTheCorrectGetValueUsingTheGlobalContext2(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['email' => 'test@example.com']]]);
        $actual = $client->getString('basic.rule.config');
        self::assertSame('default', $actual, '$client->getString(\'basic.rule.config\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value when local context clobbers global context (1)
    public function testReturnsTheCorrectGetValueWhenLocalContextClobbersGlobalContext1(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['email' => 'test@example.com']]]);
        $actual = $client->getString('basic.rule.config', ['user' => ['email' => 'test@prefab.cloud']]);
        self::assertSame('override', $actual, '$client->getString(\'basic.rule.config\', [\'user\' => [\'email\' => \'test@prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value when local context clobbers global context (2)
    public function testReturnsTheCorrectGetValueWhenLocalContextClobbersGlobalContext2(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['email' => 'test@prefab.cloud']]]);
        $actual = $client->getString('basic.rule.config', ['user' => ['email' => 'test@example.com']]);
        self::assertSame('default', $actual, '$client->getString(\'basic.rule.config\', [\'user\' => [\'email\' => \'test@example.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value when block context clobbers global context (1)
    public function testReturnsTheCorrectGetValueWhenBlockContextClobbersGlobalContext1(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['email' => 'test@prefab.cloud']]]);
        $scope = $client->withContext(['user' => ['email' => 'test@example.com']]);
        $actual = $scope->getString('basic.rule.config');
        self::assertSame('default', $actual, '$scope->getString(\'basic.rule.config\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value when block context clobbers global context (2)
    public function testReturnsTheCorrectGetValueWhenBlockContextClobbersGlobalContext2(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['email' => 'test@example.com']]]);
        $scope = $client->withContext(['user' => ['email' => 'test@prefab.cloud']]);
        $actual = $scope->getString('basic.rule.config');
        self::assertSame('override', $actual, '$scope->getString(\'basic.rule.config\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value when local context clobbers block context (1)
    public function testReturnsTheCorrectGetValueWhenLocalContextClobbersBlockContext1(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'test@prefab.cloud']]);
        $actual = $scope->getString('basic.rule.config', ['user' => ['email' => 'test@example.com']]);
        self::assertSame('default', $actual, '$scope->getString(\'basic.rule.config\', [\'user\' => [\'email\' => \'test@example.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value when local context clobbers block context (2)
    public function testReturnsTheCorrectGetValueWhenLocalContextClobbersBlockContext2(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'test@example.com']]);
        $actual = $scope->getString('basic.rule.config', ['user' => ['email' => 'test@prefab.cloud']]);
        self::assertSame('override', $actual, '$scope->getString(\'basic.rule.config\', [\'user\' => [\'email\' => \'test@prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value when local context replaces the whole global named context (disjoint attributes)
    public function testReturnsTheCorrectGetValueWhenLocalContextReplacesTheWholeGlobalNamedContextDisjointAttributes(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['email' => 'test@prefab.cloud']]]);
        $actual = $client->getString('basic.rule.config', ['user' => ['plan' => 'pro']]);
        self::assertSame('default', $actual, '$client->getString(\'basic.rule.config\', [\'user\' => [\'plan\' => \'pro\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns the correct `get` value when a named context the local context does not mention survives
    public function testReturnsTheCorrectGetValueWhenANamedContextTheLocalContextDoesNotMentionSurvives(): void
    {
        $client = $this->buildClient(['globalContext' => ['user' => ['email' => 'test@prefab.cloud']]]);
        $actual = $client->getString('basic.rule.config', ['team' => ['plan' => 'pro']]);
        self::assertSame('override', $actual, '$client->getString(\'basic.rule.config\', [\'team\' => [\'plan\' => \'pro\']])');
        $this->acknowledgeExpectedWarnings();
    }
}
