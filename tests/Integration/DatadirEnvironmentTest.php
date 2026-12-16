<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/datadir_environment.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class DatadirEnvironmentTest extends IntegrationTestCase
{
    // datadir with environment option gets environment-specific value
    public function testDatadirWithEnvironmentOptionGetsEnvironmentSpecificValue(): void
    {
        $client = $this->newClient(['dataDir' => $this->dataDir(), 'environment' => 'Production']);
        self::assertSame('test4', $client->getString('james.test.key'));
    }

    // datadir with QUONFIG_ENVIRONMENT env var gets environment-specific value
    public function testDatadirWithQUONFIGENVIRONMENTEnvVarGetsEnvironmentSpecificValue(): void
    {
        $this->setEnv(['QUONFIG_ENVIRONMENT' => 'Production']);
        $client = $this->newClient(['dataDir' => $this->dataDir()]);
        self::assertSame('test4', $client->getString('james.test.key'));
    }

    // environment option supersedes QUONFIG_ENVIRONMENT env var
    public function testEnvironmentOptionSupersedesQUONFIGENVIRONMENTEnvVar(): void
    {
        $this->setEnv(['QUONFIG_ENVIRONMENT' => 'nonexistent']);
        $client = $this->newClient(['dataDir' => $this->dataDir(), 'environment' => 'Production']);
        self::assertSame('test4', $client->getString('james.test.key'));
    }

    // config without environment override returns default value
    public function testConfigWithoutEnvironmentOverrideReturnsDefaultValue(): void
    {
        $client = $this->newClient(['dataDir' => $this->dataDir(), 'environment' => 'Production']);
        self::assertSame('hello from no env row', $client->getString('config.with.only.default.env.row'));
    }

    // datadir without environment fails to init
    public function testDatadirWithoutEnvironmentFailsToInit(): void
    {
        try {
            $this->newClient(['dataDir' => $this->dataDir()]);
            self::fail('expected \\Quonfig\\Exception\\MissingEnvironment');
        } catch (\Quonfig\Exception\MissingEnvironment $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingEnvironment::class, $e);
        }
    }

    // datadir with invalid environment fails to init
    public function testDatadirWithInvalidEnvironmentFailsToInit(): void
    {
        try {
            $this->newClient(['dataDir' => $this->dataDir(), 'environment' => 'nonexistent']);
            self::fail('expected \\Quonfig\\Exception\\InvalidEnvironment');
        } catch (\Quonfig\Exception\InvalidEnvironment $e) {
            self::assertInstanceOf(\Quonfig\Exception\InvalidEnvironment::class, $e);
        }
    }
}
