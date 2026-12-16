<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/delivery_environment.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class DeliveryEnvironmentTest extends IntegrationTestCase
{
    // singular environment override wins over default when env not pinned
    public function testSingularEnvironmentOverrideWinsOverDefaultWhenEnvNotPinned(): void
    {
        $this->setEnv(['QUONFIG_ENVIRONMENT' => null]);
        $url = $this->startDeliveryServer('{"meta":{"version":"v1","environment":"development"},"configs":[{"id":"c-env","key":"flag.env-scoped","type":"bool","valueType":"bool","sendToClientSdk":false,"default":{"rules":[{"criteria":[{"operator":"ALWAYS_TRUE"}],"value":{"type":"bool","value":true}}]},"environment":{"id":"development","rules":[{"criteria":[{"operator":"ALWAYS_TRUE"}],"value":{"type":"bool","value":false}}]}}]}');
        $client = $this->newClient(['sdkKey' => 'sdk-test', 'apiUrls' => [$url]]);
        self::assertSame(false, $client->getBool('flag.env-scoped'), 'delivery-wire env override: expected false for flag.env-scoped');
        $this->acknowledgeExpectedWarnings();
    }

    // explicit environment pin is ignored in delivery mode (meta.environment authoritative)
    public function testExplicitEnvironmentPinIsIgnoredInDeliveryModeMetaEnvironmentAuthoritative(): void
    {
        $this->setEnv(['QUONFIG_ENVIRONMENT' => null]);
        $url = $this->startDeliveryServer('{"meta":{"version":"v1","environment":"development"},"configs":[{"id":"c-env","key":"flag.env-scoped","type":"bool","valueType":"bool","sendToClientSdk":false,"default":{"rules":[{"criteria":[{"operator":"ALWAYS_TRUE"}],"value":{"type":"bool","value":true}}]},"environment":{"id":"development","rules":[{"criteria":[{"operator":"ALWAYS_TRUE"}],"value":{"type":"bool","value":false}}]}}]}');
        $client = $this->newClient(['sdkKey' => 'sdk-test', 'apiUrls' => [$url], 'environment' => 'staging']);
        self::assertSame(false, $client->getBool('flag.env-scoped'), 'delivery-wire env override: expected false for flag.env-scoped');
        $this->acknowledgeExpectedWarnings();
    }

    // config without environment block falls back to default in delivery mode
    public function testConfigWithoutEnvironmentBlockFallsBackToDefaultInDeliveryMode(): void
    {
        $this->setEnv(['QUONFIG_ENVIRONMENT' => null]);
        $url = $this->startDeliveryServer('{"meta":{"version":"v1","environment":"development"},"configs":[{"id":"c-def","key":"flag.default-only","type":"bool","valueType":"bool","sendToClientSdk":false,"default":{"rules":[{"criteria":[{"operator":"ALWAYS_TRUE"}],"value":{"type":"bool","value":true}}]}}]}');
        $client = $this->newClient(['sdkKey' => 'sdk-test', 'apiUrls' => [$url]]);
        self::assertSame(true, $client->getBool('flag.default-only'), 'delivery-wire env override: expected true for flag.default-only');
        $this->acknowledgeExpectedWarnings();
    }
}
