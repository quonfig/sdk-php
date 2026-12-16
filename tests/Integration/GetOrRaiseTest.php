<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/get_or_raise.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class GetOrRaiseTest extends IntegrationTestCase
{
    private static function qf1TestKeyset(string ...$labels): string
    {
        return implode(',', array_map(
            static fn(string $label): string => 'qf1-priv-' . rtrim(strtr(base64_encode(hash('sha256', 'qf1 test vector private key: ' . $label, true)), '+/', '-_'), '='),
            $labels,
        ));
    }

    // get_or_raise can raise an error if value not found
    public function testGetOrRaiseCanRaiseAnErrorIfValueNotFound(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('my-missing-key');
            self::fail('expected \\Quonfig\\Exception\\MissingDefaultError');
        } catch (\Quonfig\Exception\MissingDefaultError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingDefaultError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // get_or_raise returns a default value instead of raising
    public function testGetOrRaiseReturnsADefaultValueInsteadOfRaising(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        $actual = $client->getString('my-missing-key', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'my-missing-key\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // init fails by default when every delivery leg refuses the connection
    public function testInitFailsByDefaultWhenEveryDeliveryLegRefusesTheConnection(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient(null, ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 0);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure default = fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unavailable, not the init timeout');
        self::assertSame('unavailable', $err->reason);
        self::assertLessThan(8000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // init with on_init_failure fail raises the init timeout when every delivery leg hangs
    public function testInitWithOnInitFailureFailRaisesTheInitTimeoutWhenEveryDeliveryLegHangs(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', ['http://192.0.2.1:8001', 'http://192.0.2.1:8002'], [], null, 200);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err);
        self::assertSame('timeout', $err->reason);
        self::assertLessThan(2000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // init with on_init_failure fail raises at once when every delivery leg answers 401
    public function testInitWithOnInitFailureFailRaisesAtOnceWhenEveryDeliveryLegAnswers401(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', [], [401, 401], null, 8000);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unauthorized, not the init timeout');
        self::assertSame('unauthorized', $err->reason);
        self::assertLessThan(4000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // get_or_raise returns the default after init continues past refused delivery legs
    public function testGetOrRaiseReturnsTheDefaultAfterInitContinuesPastRefusedDeliveryLegs(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        $actual = $client->getString('any-key', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'any-key\', null, \'DEFAULT\')');
        $this->allowAnyLogs();
    }

    // get_or_raise raises missing_default after init continues past refused delivery legs
    public function testGetOrRaiseRaisesMissingDefaultAfterInitContinuesPastRefusedDeliveryLegs(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        try {
            $client->getString('any-key');
            self::fail('expected \\Quonfig\\Exception\\MissingDefaultError');
        } catch (\Quonfig\Exception\MissingDefaultError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingDefaultError::class, $e);
        }
        $this->allowAnyLogs();
    }

    // deprecated on_init_failure raise behaves as fail when every delivery leg refuses the connection
    public function testDeprecatedOnInitFailureRaiseBehavesAsFailWhenEveryDeliveryLegRefusesTheConnection(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('raise', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 0);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure raise)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unavailable, not the init timeout');
        self::assertSame('unavailable', $err->reason);
        self::assertLessThan(8000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // deprecated on_init_failure return behaves as continue when every delivery leg refuses the connection
    public function testDeprecatedOnInitFailureReturnBehavesAsContinueWhenEveryDeliveryLegRefusesTheConnection(): void
    {
        [$client, $err] = $this->initFailureClient('return', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        try {
            $client->getString('any-key');
            self::fail('expected \\Quonfig\\Exception\\MissingDefaultError');
        } catch (\Quonfig\Exception\MissingDefaultError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingDefaultError::class, $e);
        }
        $this->allowAnyLogs();
    }

    // pre-ready STRING details report PROVIDER_NOT_READY
    public function testPreReadySTRINGDetailsReportPROVIDERNOTREADY(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        $details = $client->evaluateDetails('any-key');
        self::assertSame('ERROR', $details->reason);
        self::assertSame('PROVIDER_NOT_READY', $details->errorCode);
        self::assertNull($details->value);
        $this->allowAnyLogs();
    }

    // pre-ready INT details report PROVIDER_NOT_READY
    public function testPreReadyINTDetailsReportPROVIDERNOTREADY(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        $details = $client->evaluateDetails('any-key');
        self::assertSame('ERROR', $details->reason);
        self::assertSame('PROVIDER_NOT_READY', $details->errorCode);
        self::assertNull($details->value);
        $this->allowAnyLogs();
    }

    // pre-ready DOUBLE details report PROVIDER_NOT_READY
    public function testPreReadyDOUBLEDetailsReportPROVIDERNOTREADY(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        $details = $client->evaluateDetails('any-key');
        self::assertSame('ERROR', $details->reason);
        self::assertSame('PROVIDER_NOT_READY', $details->errorCode);
        self::assertNull($details->value);
        $this->allowAnyLogs();
    }

    // pre-ready BOOLEAN details report PROVIDER_NOT_READY
    public function testPreReadyBOOLEANDetailsReportPROVIDERNOTREADY(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        $details = $client->evaluateDetails('any-key');
        self::assertSame('ERROR', $details->reason);
        self::assertSame('PROVIDER_NOT_READY', $details->errorCode);
        self::assertNull($details->value);
        $this->allowAnyLogs();
    }

    // pre-ready STRING_LIST details report PROVIDER_NOT_READY
    public function testPreReadySTRINGLISTDetailsReportPROVIDERNOTREADY(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        $details = $client->evaluateDetails('any-key');
        self::assertSame('ERROR', $details->reason);
        self::assertSame('PROVIDER_NOT_READY', $details->errorCode);
        self::assertNull($details->value);
        $this->allowAnyLogs();
    }

    // pre-ready JSON details report PROVIDER_NOT_READY
    public function testPreReadyJSONDetailsReportPROVIDERNOTREADY(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        $details = $client->evaluateDetails('any-key');
        self::assertSame('ERROR', $details->reason);
        self::assertSame('PROVIDER_NOT_READY', $details->errorCode);
        self::assertNull($details->value);
        $this->allowAnyLogs();
    }

    // pre-ready enabled returns false
    public function testPreReadyEnabledReturnsFalse(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        $actual = $client->isEnabled('any-flag');
        self::assertSame(false, $actual, '$client->isEnabled(\'any-flag\')');
        $this->allowAnyLogs();
    }

    // pre-ready INT get_or_raise raises missing_default
    public function testPreReadyINTGetOrRaiseRaisesMissingDefault(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        try {
            $client->getInt('any-key');
            self::fail('expected \\Quonfig\\Exception\\MissingDefaultError');
        } catch (\Quonfig\Exception\MissingDefaultError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingDefaultError::class, $e);
        }
        $this->allowAnyLogs();
    }

    // pre-ready DOUBLE get_or_raise raises missing_default
    public function testPreReadyDOUBLEGetOrRaiseRaisesMissingDefault(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        try {
            $client->getFloat('any-key');
            self::fail('expected \\Quonfig\\Exception\\MissingDefaultError');
        } catch (\Quonfig\Exception\MissingDefaultError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingDefaultError::class, $e);
        }
        $this->allowAnyLogs();
    }

    // pre-ready BOOLEAN get_or_raise raises missing_default
    public function testPreReadyBOOLEANGetOrRaiseRaisesMissingDefault(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        try {
            $client->getBool('any-key');
            self::fail('expected \\Quonfig\\Exception\\MissingDefaultError');
        } catch (\Quonfig\Exception\MissingDefaultError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingDefaultError::class, $e);
        }
        $this->allowAnyLogs();
    }

    // pre-ready STRING_LIST get_or_raise raises missing_default
    public function testPreReadySTRINGLISTGetOrRaiseRaisesMissingDefault(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        try {
            $client->getStringList('any-key');
            self::fail('expected \\Quonfig\\Exception\\MissingDefaultError');
        } catch (\Quonfig\Exception\MissingDefaultError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingDefaultError::class, $e);
        }
        $this->allowAnyLogs();
    }

    // pre-ready DURATION get_or_raise raises missing_default
    public function testPreReadyDURATIONGetOrRaiseRaisesMissingDefault(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        try {
            $client->getDuration('any-key');
            self::fail('expected \\Quonfig\\Exception\\MissingDefaultError');
        } catch (\Quonfig\Exception\MissingDefaultError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingDefaultError::class, $e);
        }
        $this->allowAnyLogs();
    }

    // pre-ready JSON get_or_raise raises missing_default
    public function testPreReadyJSONGetOrRaiseRaisesMissingDefault(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 500, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        try {
            $client->getJson('any-key');
            self::fail('expected \\Quonfig\\Exception\\MissingDefaultError');
        } catch (\Quonfig\Exception\MissingDefaultError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingDefaultError::class, $e);
        }
        $this->allowAnyLogs();
    }

    // init with on_init_failure fail raises at once when every delivery leg answers 404
    public function testInitWithOnInitFailureFailRaisesAtOnceWhenEveryDeliveryLegAnswers404(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', [], [404, 404], null, 8000);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unauthorized, not the init timeout');
        self::assertSame('unauthorized', $err->reason);
        self::assertLessThan(4000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // init with on_init_failure fail raises at once when every delivery leg answers 410
    public function testInitWithOnInitFailureFailRaisesAtOnceWhenEveryDeliveryLegAnswers410(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', [], [410, 410], null, 8000);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unauthorized, not the init timeout');
        self::assertSame('unauthorized', $err->reason);
        self::assertLessThan(4000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // init with on_init_failure fail raises unavailable after one attempt when only the primary answers 401 and the secondary 503
    public function testInitWithOnInitFailureFailRaisesUnavailableAfterOneAttemptWhenOnlyThePrimaryAnswers401AndTheSecondary503(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', [], [401, 503], null, 0);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unavailable, not the init timeout');
        self::assertSame('unavailable', $err->reason);
        self::assertLessThan(5000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // init with on_init_failure fail raises unavailable at the deadline when the primary answers 401 and the secondary hangs
    public function testInitWithOnInitFailureFailRaisesUnavailableAtTheDeadlineWhenThePrimaryAnswers401AndTheSecondaryHangs(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', ['', 'http://192.0.2.1:8002'], [401, 0], null, 9000);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unavailable, not the init timeout');
        self::assertSame('unavailable', $err->reason);
        self::assertLessThan(12000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // init with init_timeout_ms 0 and on_init_failure fail raises after one attempt when every delivery leg refuses the connection
    public function testInitWithInitTimeoutMs0AndOnInitFailureFailRaisesAfterOneAttemptWhenEveryDeliveryLegRefusesTheConnection(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 0);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unavailable, not the init timeout');
        self::assertSame('unavailable', $err->reason);
        self::assertLessThan(8000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // get_or_raise returns the default after init with init_timeout_ms 0 continues past refused delivery legs
    public function testGetOrRaiseReturnsTheDefaultAfterInitWithInitTimeoutMs0ContinuesPastRefusedDeliveryLegs(): void
    {
        [$client, $err] = $this->initFailureClient('continue', ['http://127.0.0.1:1', 'http://127.0.0.1:2'], [], null, 0, ['onNoDefault' => 'error']);
        self::assertNull($err, 'onInitFailure continue: new Client() must return');
        self::assertNotNull($client);
        $actual = $client->getString('any-key', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'any-key\', null, \'DEFAULT\')');
        $this->allowAnyLogs();
    }

    // init with on_init_failure fail raises the init timeout when every delivery leg hangs past its per-leg abort
    public function testInitWithOnInitFailureFailRaisesTheInitTimeoutWhenEveryDeliveryLegHangsPastItsPerLegAbort(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', ['http://192.0.2.1:8001', 'http://192.0.2.1:8002'], [], null, 10000);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err);
        self::assertSame('timeout', $err->reason);
        self::assertLessThan(14000, $elapsedMs);
        $this->allowAnyLogs();
    }

    // init error never carries the userinfo of a delivery URL
    public function testInitErrorNeverCarriesTheUserinfoOfADeliveryURL(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', ['http://qfguser:qfgsecret@127.0.0.1:1', 'http://qfguser:qfgsecret@127.0.0.1:2'], [], null, 0);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unavailable, not the init timeout');
        self::assertSame('unavailable', $err->reason);
        self::assertLessThan(8000, $elapsedMs);
        for ($e = $err; null !== $e; $e = $e->getPrevious()) {
            self::assertStringNotContainsString('qfgsecret', $e->getMessage());
            self::assertStringNotContainsString('qfguser', $e->getMessage());
        }
        $this->allowAnyLogs();
    }

    // init error never carries an upstream response body
    public function testInitErrorNeverCarriesAnUpstreamResponseBody(): void
    {
        [$client, $err, $elapsedMs] = $this->initFailureClient('fail', [], [503, 503], 'upstream exploded: qfg-upstream-body-marker', 0);
        self::assertNotNull($err, 'new Client() must throw (onInitFailure fail)');
        self::assertNull($client, 'onInitFailure fail returns no client');
        self::assertInstanceOf(\Quonfig\Exception\InitializationError::class, $err);
        self::assertNotInstanceOf(\Quonfig\Exception\InitializationTimeoutError::class, $err, 'reason unavailable, not the init timeout');
        self::assertSame('unavailable', $err->reason);
        self::assertLessThan(5000, $elapsedMs);
        for ($e = $err; null !== $e; $e = $e->getPrevious()) {
            self::assertStringNotContainsString('qfg-upstream-body-marker', $e->getMessage());
        }
        $this->allowAnyLogs();
    }

    // raises an error if a config is provided by a missing environment variable
    public function testRaisesAnErrorIfAConfigIsProvidedByAMissingEnvironmentVariable(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('provided.by.missing.env.var');
            self::fail('expected \\Quonfig\\Exception\\MissingEnvVarError');
        } catch (\Quonfig\Exception\MissingEnvVarError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingEnvVarError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if a weighted variant is provided by a missing environment variable
    public function testRaisesAnErrorIfAWeightedVariantIsProvidedByAMissingEnvironmentVariable(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('weighted.variant.provided.missing', ['user' => ['tracking_id' => '92a202f2']]);
            self::fail('expected \\Quonfig\\Exception\\MissingEnvVarError');
        } catch (\Quonfig\Exception\MissingEnvVarError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingEnvVarError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // get_or_raise on a weighted ENV_VAR variant returns the env var coerced to int
    public function testGetOrRaiseOnAWeightedENVVARVariantReturnsTheEnvVarCoercedToInt(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        $actual = $client->getInt('weighted.variant.provided.int', ['user' => ['tracking_id' => '92a202f2']]);
        self::assertSame(1234, $actual, '$client->getInt(\'weighted.variant.provided.int\', [\'user\' => [\'tracking_id\' => \'92a202f2\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if an env-var-provided config cannot be coerced to configured type
    public function testRaisesAnErrorIfAnEnvVarProvidedConfigCannotBeCoercedToConfiguredType(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('provided.not.a.number');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // coercion error for an int env var names the variable and never its value
    public function testCoercionErrorForAnIntEnvVarNamesTheVariableAndNeverItsValue(): void
    {
        $this->setEnv(['QUONFIG_ITD_SECRET_ENV' => 'postgres://admin:hunter2@db']);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('provided.secret.not.an.int');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
            self::assertStringContainsString('environment variable "QUONFIG_ITD_SECRET_ENV" cannot be converted to int for config "provided.secret.not.an.int"', $e->getMessage());
            self::assertStringNotContainsString('hunter2', $e->getMessage());
            self::assertStringNotContainsString('postgres://', $e->getMessage());
        }
        $this->acknowledgeExpectedWarnings();
    }

    // coercion error for a double env var names the variable and never its value
    public function testCoercionErrorForADoubleEnvVarNamesTheVariableAndNeverItsValue(): void
    {
        $this->setEnv(['QUONFIG_ITD_SECRET_ENV' => 'postgres://admin:hunter2@db']);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getFloat('provided.secret.not.a.double');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
            self::assertStringContainsString('environment variable "QUONFIG_ITD_SECRET_ENV" cannot be converted to double for config "provided.secret.not.a.double"', $e->getMessage());
            self::assertStringNotContainsString('hunter2', $e->getMessage());
            self::assertStringNotContainsString('postgres://', $e->getMessage());
        }
        $this->acknowledgeExpectedWarnings();
    }

    // get_or_raise decrypts a qf1 secret
    public function testGetOrRaiseDecryptsAQf1Secret(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        $actual = $client->getString('qf1.secret.short');
        self::assertSame('hello', $actual, '$client->getString(\'qf1.secret.short\')');
        $this->acknowledgeExpectedWarnings();
    }

    // raises unable_to_decrypt for a qf1 secret on a keyset the environment does not hold
    public function testRaisesUnableToDecryptForAQf1SecretOnAKeysetTheEnvironmentDoesNotHold(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('qf1.secret.keyset.missing');
            self::fail('expected \\Quonfig\\Exception\\DecryptionError');
        } catch (\Quonfig\Exception\DecryptionError $e) {
            self::assertInstanceOf(\Quonfig\Exception\DecryptionError::class, $e);
            self::assertStringNotContainsString('qf1-priv-', $e->getMessage());
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises unable_to_decrypt for a qf1 secret whose fingerprint is not held
    public function testRaisesUnableToDecryptForAQf1SecretWhoseFingerprintIsNotHeld(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('qf1.secret.key.not.held');
            self::fail('expected \\Quonfig\\Exception\\DecryptionError');
        } catch (\Quonfig\Exception\DecryptionError $e) {
            self::assertInstanceOf(\Quonfig\Exception\DecryptionError::class, $e);
            self::assertStringNotContainsString('qf1-priv-', $e->getMessage());
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises unable_to_decrypt for a qf1 secret held only under another keyset
    public function testRaisesUnableToDecryptForAQf1SecretHeldOnlyUnderAnotherKeyset(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('qf1.secret.cross.keyset');
            self::fail('expected \\Quonfig\\Exception\\DecryptionError');
        } catch (\Quonfig\Exception\DecryptionError $e) {
            self::assertInstanceOf(\Quonfig\Exception\DecryptionError::class, $e);
            self::assertStringNotContainsString('qf1-priv-', $e->getMessage());
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises unable_to_decrypt for a qf1 secret with a tampered header
    public function testRaisesUnableToDecryptForAQf1SecretWithATamperedHeader(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('qf1.secret.tampered.header');
            self::fail('expected \\Quonfig\\Exception\\DecryptionError');
        } catch (\Quonfig\Exception\DecryptionError $e) {
            self::assertInstanceOf(\Quonfig\Exception\DecryptionError::class, $e);
            self::assertStringNotContainsString('qf1-priv-', $e->getMessage());
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises unable_to_decrypt for a qf1 secret whose keyset name is invalid even when that env var holds its key
    public function testRaisesUnableToDecryptForAQf1SecretWhoseKeysetNameIsInvalidEvenWhenThatEnvVarHoldsItsKey(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('qf1.secret.keyset.name.invalid');
            self::fail('expected \\Quonfig\\Exception\\DecryptionError');
        } catch (\Quonfig\Exception\DecryptionError $e) {
            self::assertInstanceOf(\Quonfig\Exception\DecryptionError::class, $e);
            self::assertStringNotContainsString('qf1-priv-', $e->getMessage());
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises unable_to_decrypt for a qf1 secret with a trailing colon
    public function testRaisesUnableToDecryptForAQf1SecretWithATrailingColon(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('qf1.secret.trailing.colon');
            self::fail('expected \\Quonfig\\Exception\\DecryptionError');
        } catch (\Quonfig\Exception\DecryptionError $e) {
            self::assertInstanceOf(\Quonfig\Exception\DecryptionError::class, $e);
            self::assertStringNotContainsString('qf1-priv-', $e->getMessage());
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises unable_to_decrypt for a qf1 secret whose shared secret is all zero
    public function testRaisesUnableToDecryptForAQf1SecretWhoseSharedSecretIsAllZero(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('qf1.secret.low.order.ephemeral');
            self::fail('expected \\Quonfig\\Exception\\DecryptionError');
        } catch (\Quonfig\Exception\DecryptionError $e) {
            self::assertInstanceOf(\Quonfig\Exception\DecryptionError::class, $e);
            self::assertStringNotContainsString('qf1-priv-', $e->getMessage());
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if an env-var-provided duration 30s cannot be coerced
    public function testRaisesAnErrorIfAnEnvVarProvidedDuration30sCannotBeCoerced(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_30S' => '30s']);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('provided.duration.malformed.30s');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if an env-var-provided duration PT0.5H cannot be coerced
    public function testRaisesAnErrorIfAnEnvVarProvidedDurationPT05HCannotBeCoerced(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_PT0_5H' => 'PT0.5H']);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('provided.duration.malformed.PT0.5H');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if an env-var-provided duration P1DT cannot be coerced
    public function testRaisesAnErrorIfAnEnvVarProvidedDurationP1DTCannotBeCoerced(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_P1DT' => 'P1DT']);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('provided.duration.malformed.P1DT');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if an env-var-provided duration garbage cannot be coerced
    public function testRaisesAnErrorIfAnEnvVarProvidedDurationGarbageCannotBeCoerced(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_GARBAGE' => 'garbage']);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('provided.duration.malformed.garbage');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if a stored duration 30s cannot be coerced
    public function testRaisesAnErrorIfAStoredDuration30sCannotBeCoerced(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('test.duration.malformed.30s');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if a stored duration PT0.5H cannot be coerced
    public function testRaisesAnErrorIfAStoredDurationPT05HCannotBeCoerced(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('test.duration.malformed.PT0.5H');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if a stored duration P1DT cannot be coerced
    public function testRaisesAnErrorIfAStoredDurationP1DTCannotBeCoerced(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('test.duration.malformed.P1DT');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if a stored duration garbage cannot be coerced
    public function testRaisesAnErrorIfAStoredDurationGarbageCannotBeCoerced(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('test.duration.malformed.garbage');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // raises an error if a stored duration empty cannot be coerced
    public function testRaisesAnErrorIfAStoredDurationEmptyCannotBeCoerced(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('test.duration.malformed.empty');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING get_or_raise on stored int raises type_mismatch
    public function testSTRINGGetOrRaiseOnStoredIntRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('getter.contract.int');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING get_or_raise on stored double raises type_mismatch
    public function testSTRINGGetOrRaiseOnStoredDoubleRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('getter.contract.double');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING get_or_raise on stored bool raises type_mismatch
    public function testSTRINGGetOrRaiseOnStoredBoolRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('getter.contract.bool');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING get_or_raise on stored string_list raises type_mismatch
    public function testSTRINGGetOrRaiseOnStoredStringListRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('getter.contract.string_list');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING get_or_raise on stored json raises type_mismatch
    public function testSTRINGGetOrRaiseOnStoredJsonRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('getter.contract.json');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING get_or_raise on stored duration raises type_mismatch
    public function testSTRINGGetOrRaiseOnStoredDurationRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getString('getter.contract.duration');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored string raises type_mismatch
    public function testINTGetOrRaiseOnStoredStringRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.string');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored double 3.9 raises type_mismatch
    public function testINTGetOrRaiseOnStoredDouble39RaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.double');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored bool raises type_mismatch
    public function testINTGetOrRaiseOnStoredBoolRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.bool');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored string_list raises type_mismatch
    public function testINTGetOrRaiseOnStoredStringListRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.string_list');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored json raises type_mismatch
    public function testINTGetOrRaiseOnStoredJsonRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.json');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored duration raises type_mismatch
    public function testINTGetOrRaiseOnStoredDurationRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.duration');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get_or_raise on stored string raises type_mismatch
    public function testDOUBLEGetOrRaiseOnStoredStringRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getFloat('getter.contract.string');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get_or_raise on stored bool raises type_mismatch
    public function testDOUBLEGetOrRaiseOnStoredBoolRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getFloat('getter.contract.bool');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get_or_raise on stored string_list raises type_mismatch
    public function testDOUBLEGetOrRaiseOnStoredStringListRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getFloat('getter.contract.string_list');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get_or_raise on stored json raises type_mismatch
    public function testDOUBLEGetOrRaiseOnStoredJsonRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getFloat('getter.contract.json');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get_or_raise on stored duration raises type_mismatch
    public function testDOUBLEGetOrRaiseOnStoredDurationRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getFloat('getter.contract.duration');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN get_or_raise on stored string raises type_mismatch
    public function testBOOLEANGetOrRaiseOnStoredStringRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getBool('getter.contract.string');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN get_or_raise on stored int raises type_mismatch
    public function testBOOLEANGetOrRaiseOnStoredIntRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getBool('getter.contract.int');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN get_or_raise on stored double raises type_mismatch
    public function testBOOLEANGetOrRaiseOnStoredDoubleRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getBool('getter.contract.double');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN get_or_raise on stored string_list raises type_mismatch
    public function testBOOLEANGetOrRaiseOnStoredStringListRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getBool('getter.contract.string_list');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN get_or_raise on stored json raises type_mismatch
    public function testBOOLEANGetOrRaiseOnStoredJsonRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getBool('getter.contract.json');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN get_or_raise on stored duration raises type_mismatch
    public function testBOOLEANGetOrRaiseOnStoredDurationRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getBool('getter.contract.duration');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST get_or_raise on stored string raises type_mismatch
    public function testSTRINGLISTGetOrRaiseOnStoredStringRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getStringList('getter.contract.string');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST get_or_raise on stored int raises type_mismatch
    public function testSTRINGLISTGetOrRaiseOnStoredIntRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getStringList('getter.contract.int');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST get_or_raise on stored double raises type_mismatch
    public function testSTRINGLISTGetOrRaiseOnStoredDoubleRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getStringList('getter.contract.double');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST get_or_raise on stored bool raises type_mismatch
    public function testSTRINGLISTGetOrRaiseOnStoredBoolRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getStringList('getter.contract.bool');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST get_or_raise on stored json raises type_mismatch
    public function testSTRINGLISTGetOrRaiseOnStoredJsonRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getStringList('getter.contract.json');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST get_or_raise on stored duration raises type_mismatch
    public function testSTRINGLISTGetOrRaiseOnStoredDurationRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getStringList('getter.contract.duration');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // JSON get_or_raise on stored string raises type_mismatch
    public function testJSONGetOrRaiseOnStoredStringRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getJson('getter.contract.string');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // JSON get_or_raise on stored int raises type_mismatch
    public function testJSONGetOrRaiseOnStoredIntRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getJson('getter.contract.int');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // JSON get_or_raise on stored double raises type_mismatch
    public function testJSONGetOrRaiseOnStoredDoubleRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getJson('getter.contract.double');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // JSON get_or_raise on stored bool raises type_mismatch
    public function testJSONGetOrRaiseOnStoredBoolRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getJson('getter.contract.bool');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // JSON get_or_raise on stored string_list raises type_mismatch
    public function testJSONGetOrRaiseOnStoredStringListRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getJson('getter.contract.string_list');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // JSON get_or_raise on stored duration raises type_mismatch
    public function testJSONGetOrRaiseOnStoredDurationRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getJson('getter.contract.duration');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION get_or_raise on stored string raises type_mismatch
    public function testDURATIONGetOrRaiseOnStoredStringRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('getter.contract.string');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION get_or_raise on stored int raises type_mismatch
    public function testDURATIONGetOrRaiseOnStoredIntRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('getter.contract.int');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION get_or_raise on stored double raises type_mismatch
    public function testDURATIONGetOrRaiseOnStoredDoubleRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('getter.contract.double');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION get_or_raise on stored bool raises type_mismatch
    public function testDURATIONGetOrRaiseOnStoredBoolRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('getter.contract.bool');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION get_or_raise on stored string_list raises type_mismatch
    public function testDURATIONGetOrRaiseOnStoredStringListRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('getter.contract.string_list');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION get_or_raise on stored json raises type_mismatch
    public function testDURATIONGetOrRaiseOnStoredJsonRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('getter.contract.json');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN get_or_raise on stored string "false" raises type_mismatch
    public function testBOOLEANGetOrRaiseOnStoredStringFalseRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getBool('getter.contract.string.false');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN get_or_raise on stored string "true" raises type_mismatch
    public function testBOOLEANGetOrRaiseOnStoredStringTrueRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getBool('getter.contract.string.true');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored string "3" raises type_mismatch
    public function testINTGetOrRaiseOnStoredString3RaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.string.number');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get_or_raise on stored string "3" raises type_mismatch
    public function testDOUBLEGetOrRaiseOnStoredString3RaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getFloat('getter.contract.string.number');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION get_or_raise on stored string "PT1S" raises type_mismatch
    public function testDURATIONGetOrRaiseOnStoredStringPT1SRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getDuration('getter.contract.string.duration');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get_or_raise on stored int 30 returns 30.0
    public function testDOUBLEGetOrRaiseOnStoredInt30Returns300(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        $actual = $client->getFloat('getter.contract.int');
        self::assertSame(30.0, $actual, '$client->getFloat(\'getter.contract.int\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored whole double 3.0 returns 3
    public function testINTGetOrRaiseOnStoredWholeDouble30Returns3(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        $actual = $client->getInt('getter.contract.double.whole');
        self::assertSame(3, $actual, '$client->getInt(\'getter.contract.double.whole\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored double 1e300 raises type_mismatch
    public function testINTGetOrRaiseOnStoredDouble1e300RaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.double.huge');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored double 2^53 (outside the safe int range) raises type_mismatch
    public function testINTGetOrRaiseOnStoredDouble253OutsideTheSafeIntRangeRaisesTypeMismatch(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.double.unsafe');
            self::fail('expected \\Quonfig\\Exception\\TypeMismatchError');
        } catch (\Quonfig\Exception\TypeMismatchError $e) {
            self::assertInstanceOf(\Quonfig\Exception\TypeMismatchError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on stored malformed int "twelve" raises unable_to_coerce_env_var
    public function testINTGetOrRaiseOnStoredMalformedIntTwelveRaisesUnableToCoerceEnvVar(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.int.malformed');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get_or_raise on stored malformed double "abc" raises unable_to_coerce_env_var
    public function testDOUBLEGetOrRaiseOnStoredMalformedDoubleAbcRaisesUnableToCoerceEnvVar(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getFloat('getter.contract.double.malformed');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // INT get_or_raise on env-var-provided malformed int "twelve" raises unable_to_coerce_env_var
    public function testINTGetOrRaiseOnEnvVarProvidedMalformedIntTwelveRaisesUnableToCoerceEnvVar(): void
    {
        $this->setEnv(['QUONFIG_ITD_GETTER_INT' => 'twelve']);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getInt('getter.contract.provided.int.malformed');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get_or_raise on env-var-provided malformed double "abc" raises unable_to_coerce_env_var
    public function testDOUBLEGetOrRaiseOnEnvVarProvidedMalformedDoubleAbcRaisesUnableToCoerceEnvVar(): void
    {
        $this->setEnv(['QUONFIG_ITD_GETTER_DOUBLE' => 'abc']);
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getFloat('getter.contract.provided.double.malformed');
            self::fail('expected \\Quonfig\\Exception\\EnvVarParseError');
        } catch (\Quonfig\Exception\EnvVarParseError $e) {
            self::assertInstanceOf(\Quonfig\Exception\EnvVarParseError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN get_or_raise on a missing bool env var raises missing_env_var
    public function testBOOLEANGetOrRaiseOnAMissingBoolEnvVarRaisesMissingEnvVar(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'error']);
        try {
            $client->getBool('getter.contract.provided.bool.missing');
            self::fail('expected \\Quonfig\\Exception\\MissingEnvVarError');
        } catch (\Quonfig\Exception\MissingEnvVarError $e) {
            self::assertInstanceOf(\Quonfig\Exception\MissingEnvVarError::class, $e);
        }
        $this->acknowledgeExpectedWarnings();
    }
}
