<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/get.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class GetTest extends IntegrationTestCase
{
    private static function qf1TestKeyset(string ...$labels): string
    {
        return implode(',', array_map(
            static fn(string $label): string => 'qf1-priv-' . rtrim(strtr(base64_encode(hash('sha256', 'qf1 test vector private key: ' . $label, true)), '+/', '-_'), '='),
            $labels,
        ));
    }

    // get returns a found value for key
    public function testGetReturnsAFoundValueForKey(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('my-test-key');
        self::assertSame('my-test-value', $actual, '$client->getString(\'my-test-key\')');
        $this->acknowledgeExpectedWarnings();
    }

    // get returns nil if value not found
    public function testGetReturnsNilIfValueNotFound(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('my-missing-key');
        self::assertNull($actual, '$client->getString(\'my-missing-key\')');
        $this->acknowledgeExpectedWarnings();
    }

    // get returns a default for a missing value if a default is given
    public function testGetReturnsADefaultForAMissingValueIfADefaultIsGiven(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('my-missing-key', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'my-missing-key\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // get ignores a provided default if the key is found
    public function testGetIgnoresAProvidedDefaultIfTheKeyIsFound(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('my-test-key', null, 'DEFAULT');
        self::assertSame('my-test-value', $actual, '$client->getString(\'my-test-key\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // get can return a double
    public function testGetCanReturnADouble(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('my-double-key');
        self::assertSame(9.95, $actual, '$client->getFloat(\'my-double-key\')');
        $this->acknowledgeExpectedWarnings();
    }

    // get can return a string list
    public function testGetCanReturnAStringList(): void
    {
        $client = $this->buildClient();
        $actual = $client->getStringList('my-string-list-key');
        self::assertSame(['a', 'b', 'c'], $actual, '$client->getStringList(\'my-string-list-key\')');
        $this->acknowledgeExpectedWarnings();
    }

    // can return a value provided by an environment variable
    public function testCanReturnAValueProvidedByAnEnvironmentVariable(): void
    {
        $this->setEnv(['GREETING' => 'hello from the environment']);
        $client = $this->buildClient();
        $actual = $client->getString('greeting.from.env');
        self::assertSame('hello from the environment', $actual, '$client->getString(\'greeting.from.env\')');
        $this->acknowledgeExpectedWarnings();
    }

    // can return a value provided by an environment variable after type coercion
    public function testCanReturnAValueProvidedByAnEnvironmentVariableAfterTypeCoercion(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('provided.a.number');
        self::assertSame(1234, $actual, '$client->getInt(\'provided.a.number\')');
        $this->acknowledgeExpectedWarnings();
    }

    // decrypts a qf1 secret
    public function testDecryptsAQf1Secret(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.short');
        self::assertSame('hello', $actual, '$client->getString(\'qf1.secret.short\')');
        $this->acknowledgeExpectedWarnings();
    }

    // decrypts a qf1 secret whose value is the empty string
    public function testDecryptsAQf1SecretWhoseValueIsTheEmptyString(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.empty');
        self::assertSame('', $actual, '$client->getString(\'qf1.secret.empty\')');
        $this->acknowledgeExpectedWarnings();
    }

    // decrypts a qf1 secret with multi-byte UTF-8
    public function testDecryptsAQf1SecretWithMultiByteUTF8(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.multibyte');
        self::assertSame('pässwörd 日本語 🔑', $actual, '$client->getString(\'qf1.secret.multibyte\')');
        $this->acknowledgeExpectedWarnings();
    }

    // decrypts a qf1 secret and keeps its leading U+FEFF
    public function testDecryptsAQf1SecretAndKeepsItsLeadingUFEFF(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.leading.bom');
        self::assertSame("\u{feff}bom stays", $actual, '$client->getString(\'qf1.secret.leading.bom\')');
        $this->acknowledgeExpectedWarnings();
    }

    // decrypts a qf1 secret with quotes, backslash, newline, tab and colons
    public function testDecryptsAQf1SecretWithQuotesBackslashNewlineTabAndColons(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.json.special');
        self::assertSame("a\"b\\c\nd\te:f,g qf1:x", $actual, '$client->getString(\'qf1.secret.json.special\')');
        $this->acknowledgeExpectedWarnings();
    }

    // decrypts a qf1 secret on the bare QUONFIG_KEYSET keyset
    public function testDecryptsAQf1SecretOnTheBareQUONFIGKEYSETKeyset(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.default.keyset');
        self::assertSame('sk_test_default_keyset_value', $actual, '$client->getString(\'qf1.secret.default.keyset\')');
        $this->acknowledgeExpectedWarnings();
    }

    // decrypts a qf1 secret encrypted to the second key of a two-key keyset
    public function testDecryptsAQf1SecretEncryptedToTheSecondKeyOfATwoKeyKeyset(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.older.key');
        self::assertSame('written before rotation', $actual, '$client->getString(\'qf1.secret.older.key\')');
        $this->acknowledgeExpectedWarnings();
    }

    // decrypts the environment-scoped value of a qf1 secret on a second keyset
    public function testDecryptsTheEnvironmentScopedValueOfAQf1SecretOnASecondKeyset(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.env.scoped');
        self::assertSame('written with the first public key', $actual, '$client->getString(\'qf1.secret.env.scoped\')');
        $this->acknowledgeExpectedWarnings();
    }

    // qf1 secret on a keyset the environment does not hold returns the default
    public function testQf1SecretOnAKeysetTheEnvironmentDoesNotHoldReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.keyset.missing', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'qf1.secret.keyset.missing\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // qf1 secret on a keyset the environment does not hold with no default returns nil
    public function testQf1SecretOnAKeysetTheEnvironmentDoesNotHoldWithNoDefaultReturnsNil(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('qf1.secret.keyset.missing');
        self::assertNull($actual, '$client->getString(\'qf1.secret.keyset.missing\')');
        $this->acknowledgeExpectedWarnings();
    }

    // qf1 secret whose fingerprint is not held returns the default
    public function testQf1SecretWhoseFingerprintIsNotHeldReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.key.not.held', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'qf1.secret.key.not.held\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // qf1 secret is looked up by keyset and fingerprint, never in another keyset
    public function testQf1SecretIsLookedUpByKeysetAndFingerprintNeverInAnotherKeyset(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.cross.keyset', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'qf1.secret.cross.keyset\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // qf1 secret with a tampered header returns the default
    public function testQf1SecretWithATamperedHeaderReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.tampered.header', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'qf1.secret.tampered.header\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // qf1 secret whose keyset name is invalid is refused even when that env var holds its key
    public function testQf1SecretWhoseKeysetNameIsInvalidIsRefusedEvenWhenThatEnvVarHoldsItsKey(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.keyset.name.invalid', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'qf1.secret.keyset.name.invalid\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // qf1 secret with a trailing colon is refused
    public function testQf1SecretWithATrailingColonIsRefused(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.trailing.colon', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'qf1.secret.trailing.colon\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // qf1 secret whose ephemeral key gives an all-zero shared secret is refused
    public function testQf1SecretWhoseEphemeralKeyGivesAnAllZeroSharedSecretIsRefused(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.low.order.ephemeral', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'qf1.secret.low.order.ephemeral\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration 200 ms
    public function testDuration200Ms(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT0.2S');
        self::assertSame(200, $actual, '$client->getDuration(\'test.duration.PT0.2S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration 90S
    public function testDuration90S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT90S');
        self::assertSame(90000, $actual, '$client->getDuration(\'test.duration.PT90S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration 30M
    public function testDuration30M(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT30M');
        self::assertSame(1800000, $actual, '$client->getDuration(\'test.duration.PT30M\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration test.duration.P1DT6H2M1.5S
    public function testDurationTestDurationP1DT6H2M15S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.P1DT6H2M1.5S');
        self::assertSame(108121500, $actual, '$client->getDuration(\'test.duration.P1DT6H2M1.5S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration zero PT0S
    public function testDurationZeroPT0S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT0S');
        self::assertSame(0, $actual, '$client->getDuration(\'test.duration.PT0S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration zero P0D
    public function testDurationZeroP0D(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.P0D');
        self::assertSame(0, $actual, '$client->getDuration(\'test.duration.P0D\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration days only P2D
    public function testDurationDaysOnlyP2D(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.P2D');
        self::assertSame(172800000, $actual, '$client->getDuration(\'test.duration.P2D\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration hours only PT1H
    public function testDurationHoursOnlyPT1H(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT1H');
        self::assertSame(3600000, $actual, '$client->getDuration(\'test.duration.PT1H\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration minutes only PT1M
    public function testDurationMinutesOnlyPT1M(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT1M');
        self::assertSame(60000, $actual, '$client->getDuration(\'test.duration.PT1M\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration seconds only PT1S
    public function testDurationSecondsOnlyPT1S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT1S');
        self::assertSame(1000, $actual, '$client->getDuration(\'test.duration.PT1S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration leading zero PT05S
    public function testDurationLeadingZeroPT05S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT05S');
        self::assertSame(5000, $actual, '$client->getDuration(\'test.duration.PT05S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration hours and minutes PT1H30M
    public function testDurationHoursAndMinutesPT1H30M(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT1H30M');
        self::assertSame(5400000, $actual, '$client->getDuration(\'test.duration.PT1H30M\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration days and hours P1DT2H
    public function testDurationDaysAndHoursP1DT2H(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.P1DT2H');
        self::assertSame(93600000, $actual, '$client->getDuration(\'test.duration.P1DT2H\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration one millisecond PT0.001S
    public function testDurationOneMillisecondPT0001S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT0.001S');
        self::assertSame(1, $actual, '$client->getDuration(\'test.duration.PT0.001S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration magnitude ceiling P36500D
    public function testDurationMagnitudeCeilingP36500D(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.P36500D');
        self::assertSame(3153600000000, $actual, '$client->getDuration(\'test.duration.P36500D\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration rounding PT2.01S
    public function testDurationRoundingPT201S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT2.01S');
        self::assertSame(2010, $actual, '$client->getDuration(\'test.duration.PT2.01S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration rounding PT1.005S
    public function testDurationRoundingPT1005S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT1.005S');
        self::assertSame(1005, $actual, '$client->getDuration(\'test.duration.PT1.005S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration rounding half up PT0.0005S
    public function testDurationRoundingHalfUpPT00005S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT0.0005S');
        self::assertSame(1, $actual, '$client->getDuration(\'test.duration.PT0.0005S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // duration rounding down PT0.0004S
    public function testDurationRoundingDownPT00004S(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.PT0.0004S');
        self::assertSame(0, $actual, '$client->getDuration(\'test.duration.PT0.0004S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // json test
    public function testJsonTest(): void
    {
        $client = $this->buildClient();
        $actual = $client->getJson('test.json');
        $this->assertJsonSame(['a' => 1, 'b' => 'c'], $actual, '$client->getJson(\'test.json\')');
        $this->acknowledgeExpectedWarnings();
    }

    // get returns a native json object (not a stringified payload)
    public function testGetReturnsANativeJsonObjectNotAStringifiedPayload(): void
    {
        $client = $this->buildClient();
        $actual = $client->getJson('test.json');
        $this->assertJsonSame(['a' => 1, 'b' => 'c'], $actual, '$client->getJson(\'test.json\')');
        $this->acknowledgeExpectedWarnings();
    }

    // list on left side test (1)
    public function testListOnLeftSideTest1(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('left.hand.list.test', ['user' => ['name' => 'james', 'aka' => ['happy', 'sleepy']]]);
        self::assertSame('correct', $actual, '$client->getString(\'left.hand.list.test\', [\'user\' => [\'name\' => \'james\', \'aka\' => [\'happy\', \'sleepy\']]])');
        $this->acknowledgeExpectedWarnings();
    }

    // list on left side test (2)
    public function testListOnLeftSideTest2(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('left.hand.list.test', ['user' => ['name' => 'james', 'aka' => ['a', 'b']]]);
        self::assertSame('default', $actual, '$client->getString(\'left.hand.list.test\', [\'user\' => [\'name\' => \'james\', \'aka\' => [\'a\', \'b\']]])');
        $this->acknowledgeExpectedWarnings();
    }

    // list on left side test opposite (1)
    public function testListOnLeftSideTestOpposite1(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('left.hand.test.opposite', ['user' => ['name' => 'james', 'aka' => ['happy', 'sleepy']]]);
        self::assertSame('default', $actual, '$client->getString(\'left.hand.test.opposite\', [\'user\' => [\'name\' => \'james\', \'aka\' => [\'happy\', \'sleepy\']]])');
        $this->acknowledgeExpectedWarnings();
    }

    // list on left side test (3)
    public function testListOnLeftSideTest3(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('left.hand.test.opposite', ['user' => ['name' => 'james', 'aka' => ['a', 'b']]]);
        self::assertSame('correct', $actual, '$client->getString(\'left.hand.test.opposite\', [\'user\' => [\'name\' => \'james\', \'aka\' => [\'a\', \'b\']]])');
        $this->acknowledgeExpectedWarnings();
    }

    // env-var-provided duration PT1.5S via get
    public function testEnvVarProvidedDurationPT15SViaGet(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_PT1_5S' => 'PT1.5S']);
        $client = $this->buildClient();
        $actual = $client->getDuration('provided.duration.PT1.5S');
        self::assertSame(1500, $actual, '$client->getDuration(\'provided.duration.PT1.5S\')');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration 30s returns the default
    public function testStoredMalformedDuration30sReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.malformed.30s', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'test.duration.malformed.30s\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration 30s with no default returns nil
    public function testStoredMalformedDuration30sWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('test.duration.malformed.30s');
        self::assertNull($actual, '$client->getDuration(\'test.duration.malformed.30s\')');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration PT0.5H returns the default
    public function testStoredMalformedDurationPT05HReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.malformed.PT0.5H', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'test.duration.malformed.PT0.5H\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration PT0.5H with no default returns nil
    public function testStoredMalformedDurationPT05HWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('test.duration.malformed.PT0.5H');
        self::assertNull($actual, '$client->getDuration(\'test.duration.malformed.PT0.5H\')');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration P1DT returns the default
    public function testStoredMalformedDurationP1DTReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.malformed.P1DT', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'test.duration.malformed.P1DT\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration P1DT with no default returns nil
    public function testStoredMalformedDurationP1DTWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('test.duration.malformed.P1DT');
        self::assertNull($actual, '$client->getDuration(\'test.duration.malformed.P1DT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration garbage returns the default
    public function testStoredMalformedDurationGarbageReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.malformed.garbage', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'test.duration.malformed.garbage\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration garbage with no default returns nil
    public function testStoredMalformedDurationGarbageWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('test.duration.malformed.garbage');
        self::assertNull($actual, '$client->getDuration(\'test.duration.malformed.garbage\')');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration empty returns the default
    public function testStoredMalformedDurationEmptyReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('test.duration.malformed.empty', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'test.duration.malformed.empty\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // stored malformed duration empty with no default returns nil
    public function testStoredMalformedDurationEmptyWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('test.duration.malformed.empty');
        self::assertNull($actual, '$client->getDuration(\'test.duration.malformed.empty\')');
        $this->acknowledgeExpectedWarnings();
    }

    // env-var-provided malformed duration 30s returns the default
    public function testEnvVarProvidedMalformedDuration30sReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_30S' => '30s']);
        $client = $this->buildClient();
        $actual = $client->getDuration('provided.duration.malformed.30s', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'provided.duration.malformed.30s\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // env-var-provided malformed duration 30s with no default returns nil
    public function testEnvVarProvidedMalformedDuration30sWithNoDefaultReturnsNil(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_30S' => '30s']);
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('provided.duration.malformed.30s');
        self::assertNull($actual, '$client->getDuration(\'provided.duration.malformed.30s\')');
        $this->acknowledgeExpectedWarnings();
    }

    // env-var-provided malformed duration PT0.5H returns the default
    public function testEnvVarProvidedMalformedDurationPT05HReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_PT0_5H' => 'PT0.5H']);
        $client = $this->buildClient();
        $actual = $client->getDuration('provided.duration.malformed.PT0.5H', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'provided.duration.malformed.PT0.5H\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // env-var-provided malformed duration PT0.5H with no default returns nil
    public function testEnvVarProvidedMalformedDurationPT05HWithNoDefaultReturnsNil(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_PT0_5H' => 'PT0.5H']);
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('provided.duration.malformed.PT0.5H');
        self::assertNull($actual, '$client->getDuration(\'provided.duration.malformed.PT0.5H\')');
        $this->acknowledgeExpectedWarnings();
    }

    // env-var-provided malformed duration P1DT returns the default
    public function testEnvVarProvidedMalformedDurationP1DTReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_P1DT' => 'P1DT']);
        $client = $this->buildClient();
        $actual = $client->getDuration('provided.duration.malformed.P1DT', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'provided.duration.malformed.P1DT\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // env-var-provided malformed duration P1DT with no default returns nil
    public function testEnvVarProvidedMalformedDurationP1DTWithNoDefaultReturnsNil(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_P1DT' => 'P1DT']);
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('provided.duration.malformed.P1DT');
        self::assertNull($actual, '$client->getDuration(\'provided.duration.malformed.P1DT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // env-var-provided malformed duration garbage returns the default
    public function testEnvVarProvidedMalformedDurationGarbageReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_GARBAGE' => 'garbage']);
        $client = $this->buildClient();
        $actual = $client->getDuration('provided.duration.malformed.garbage', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'provided.duration.malformed.garbage\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // env-var-provided malformed duration garbage with no default returns nil
    public function testEnvVarProvidedMalformedDurationGarbageWithNoDefaultReturnsNil(): void
    {
        $this->setEnv(['QUONFIG_ITD_DURATION_GARBAGE' => 'garbage']);
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('provided.duration.malformed.garbage');
        self::assertNull($actual, '$client->getDuration(\'provided.duration.malformed.garbage\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored int returns the default
    public function testSTRINGGetterOnStoredIntReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('getter.contract.int', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'getter.contract.int\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored int with no default returns nil
    public function testSTRINGGetterOnStoredIntWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('getter.contract.int');
        self::assertNull($actual, '$client->getString(\'getter.contract.int\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored double returns the default
    public function testSTRINGGetterOnStoredDoubleReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('getter.contract.double', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'getter.contract.double\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored double with no default returns nil
    public function testSTRINGGetterOnStoredDoubleWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('getter.contract.double');
        self::assertNull($actual, '$client->getString(\'getter.contract.double\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored bool returns the default
    public function testSTRINGGetterOnStoredBoolReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('getter.contract.bool', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'getter.contract.bool\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored bool with no default returns nil
    public function testSTRINGGetterOnStoredBoolWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('getter.contract.bool');
        self::assertNull($actual, '$client->getString(\'getter.contract.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored string_list returns the default
    public function testSTRINGGetterOnStoredStringListReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('getter.contract.string_list', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'getter.contract.string_list\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored string_list with no default returns nil
    public function testSTRINGGetterOnStoredStringListWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('getter.contract.string_list');
        self::assertNull($actual, '$client->getString(\'getter.contract.string_list\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored json returns the default
    public function testSTRINGGetterOnStoredJsonReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('getter.contract.json', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'getter.contract.json\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored json with no default returns nil
    public function testSTRINGGetterOnStoredJsonWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('getter.contract.json');
        self::assertNull($actual, '$client->getString(\'getter.contract.json\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored duration returns the default
    public function testSTRINGGetterOnStoredDurationReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('getter.contract.duration', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'getter.contract.duration\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on stored duration with no default returns nil
    public function testSTRINGGetterOnStoredDurationWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('getter.contract.duration');
        self::assertNull($actual, '$client->getString(\'getter.contract.duration\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored string returns the default
    public function testINTGetterOnStoredStringReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.string', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.string\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored string with no default returns nil
    public function testINTGetterOnStoredStringWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.string');
        self::assertNull($actual, '$client->getInt(\'getter.contract.string\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored double 3.9 returns the default
    public function testINTGetterOnStoredDouble39ReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.double', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.double\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored double 3.9 with no default returns nil
    public function testINTGetterOnStoredDouble39WithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.double');
        self::assertNull($actual, '$client->getInt(\'getter.contract.double\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored bool returns the default
    public function testINTGetterOnStoredBoolReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.bool', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.bool\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored bool with no default returns nil
    public function testINTGetterOnStoredBoolWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.bool');
        self::assertNull($actual, '$client->getInt(\'getter.contract.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored string_list returns the default
    public function testINTGetterOnStoredStringListReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.string_list', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.string_list\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored string_list with no default returns nil
    public function testINTGetterOnStoredStringListWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.string_list');
        self::assertNull($actual, '$client->getInt(\'getter.contract.string_list\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored json returns the default
    public function testINTGetterOnStoredJsonReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.json', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.json\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored json with no default returns nil
    public function testINTGetterOnStoredJsonWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.json');
        self::assertNull($actual, '$client->getInt(\'getter.contract.json\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored duration returns the default
    public function testINTGetterOnStoredDurationReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.duration', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.duration\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored duration with no default returns nil
    public function testINTGetterOnStoredDurationWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.duration');
        self::assertNull($actual, '$client->getInt(\'getter.contract.duration\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored string returns the default
    public function testDOUBLEGetterOnStoredStringReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.string', null, 7.5);
        self::assertSame(7.5, $actual, '$client->getFloat(\'getter.contract.string\', null, 7.5)');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored string with no default returns nil
    public function testDOUBLEGetterOnStoredStringWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getFloat('getter.contract.string');
        self::assertNull($actual, '$client->getFloat(\'getter.contract.string\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored bool returns the default
    public function testDOUBLEGetterOnStoredBoolReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.bool', null, 7.5);
        self::assertSame(7.5, $actual, '$client->getFloat(\'getter.contract.bool\', null, 7.5)');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored bool with no default returns nil
    public function testDOUBLEGetterOnStoredBoolWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getFloat('getter.contract.bool');
        self::assertNull($actual, '$client->getFloat(\'getter.contract.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored string_list returns the default
    public function testDOUBLEGetterOnStoredStringListReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.string_list', null, 7.5);
        self::assertSame(7.5, $actual, '$client->getFloat(\'getter.contract.string_list\', null, 7.5)');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored string_list with no default returns nil
    public function testDOUBLEGetterOnStoredStringListWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getFloat('getter.contract.string_list');
        self::assertNull($actual, '$client->getFloat(\'getter.contract.string_list\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored json returns the default
    public function testDOUBLEGetterOnStoredJsonReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.json', null, 7.5);
        self::assertSame(7.5, $actual, '$client->getFloat(\'getter.contract.json\', null, 7.5)');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored json with no default returns nil
    public function testDOUBLEGetterOnStoredJsonWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getFloat('getter.contract.json');
        self::assertNull($actual, '$client->getFloat(\'getter.contract.json\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored duration returns the default
    public function testDOUBLEGetterOnStoredDurationReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.duration', null, 7.5);
        self::assertSame(7.5, $actual, '$client->getFloat(\'getter.contract.duration\', null, 7.5)');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored duration with no default returns nil
    public function testDOUBLEGetterOnStoredDurationWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getFloat('getter.contract.duration');
        self::assertNull($actual, '$client->getFloat(\'getter.contract.duration\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored string returns the default
    public function testBOOLEANGetterOnStoredStringReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.string', null, false);
        self::assertSame(false, $actual, '$client->getBool(\'getter.contract.string\', null, false)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored string with no default returns nil
    public function testBOOLEANGetterOnStoredStringWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getBool('getter.contract.string');
        self::assertNull($actual, '$client->getBool(\'getter.contract.string\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored int returns the default
    public function testBOOLEANGetterOnStoredIntReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.int', null, false);
        self::assertSame(false, $actual, '$client->getBool(\'getter.contract.int\', null, false)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored int with no default returns nil
    public function testBOOLEANGetterOnStoredIntWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getBool('getter.contract.int');
        self::assertNull($actual, '$client->getBool(\'getter.contract.int\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored double returns the default
    public function testBOOLEANGetterOnStoredDoubleReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.double', null, false);
        self::assertSame(false, $actual, '$client->getBool(\'getter.contract.double\', null, false)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored double with no default returns nil
    public function testBOOLEANGetterOnStoredDoubleWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getBool('getter.contract.double');
        self::assertNull($actual, '$client->getBool(\'getter.contract.double\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored string_list returns the default
    public function testBOOLEANGetterOnStoredStringListReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.string_list', null, false);
        self::assertSame(false, $actual, '$client->getBool(\'getter.contract.string_list\', null, false)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored string_list with no default returns nil
    public function testBOOLEANGetterOnStoredStringListWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getBool('getter.contract.string_list');
        self::assertNull($actual, '$client->getBool(\'getter.contract.string_list\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored json returns the default
    public function testBOOLEANGetterOnStoredJsonReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.json', null, false);
        self::assertSame(false, $actual, '$client->getBool(\'getter.contract.json\', null, false)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored json with no default returns nil
    public function testBOOLEANGetterOnStoredJsonWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getBool('getter.contract.json');
        self::assertNull($actual, '$client->getBool(\'getter.contract.json\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored duration returns the default
    public function testBOOLEANGetterOnStoredDurationReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.duration', null, false);
        self::assertSame(false, $actual, '$client->getBool(\'getter.contract.duration\', null, false)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored duration with no default returns nil
    public function testBOOLEANGetterOnStoredDurationWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getBool('getter.contract.duration');
        self::assertNull($actual, '$client->getBool(\'getter.contract.duration\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored string returns the default
    public function testSTRINGLISTGetterOnStoredStringReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getStringList('getter.contract.string', null, ['DEFAULT']);
        self::assertSame(['DEFAULT'], $actual, '$client->getStringList(\'getter.contract.string\', null, [\'DEFAULT\'])');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored string with no default returns nil
    public function testSTRINGLISTGetterOnStoredStringWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getStringList('getter.contract.string');
        self::assertNull($actual, '$client->getStringList(\'getter.contract.string\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored int returns the default
    public function testSTRINGLISTGetterOnStoredIntReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getStringList('getter.contract.int', null, ['DEFAULT']);
        self::assertSame(['DEFAULT'], $actual, '$client->getStringList(\'getter.contract.int\', null, [\'DEFAULT\'])');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored int with no default returns nil
    public function testSTRINGLISTGetterOnStoredIntWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getStringList('getter.contract.int');
        self::assertNull($actual, '$client->getStringList(\'getter.contract.int\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored double returns the default
    public function testSTRINGLISTGetterOnStoredDoubleReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getStringList('getter.contract.double', null, ['DEFAULT']);
        self::assertSame(['DEFAULT'], $actual, '$client->getStringList(\'getter.contract.double\', null, [\'DEFAULT\'])');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored double with no default returns nil
    public function testSTRINGLISTGetterOnStoredDoubleWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getStringList('getter.contract.double');
        self::assertNull($actual, '$client->getStringList(\'getter.contract.double\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored bool returns the default
    public function testSTRINGLISTGetterOnStoredBoolReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getStringList('getter.contract.bool', null, ['DEFAULT']);
        self::assertSame(['DEFAULT'], $actual, '$client->getStringList(\'getter.contract.bool\', null, [\'DEFAULT\'])');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored bool with no default returns nil
    public function testSTRINGLISTGetterOnStoredBoolWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getStringList('getter.contract.bool');
        self::assertNull($actual, '$client->getStringList(\'getter.contract.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored json returns the default
    public function testSTRINGLISTGetterOnStoredJsonReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getStringList('getter.contract.json', null, ['DEFAULT']);
        self::assertSame(['DEFAULT'], $actual, '$client->getStringList(\'getter.contract.json\', null, [\'DEFAULT\'])');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored json with no default returns nil
    public function testSTRINGLISTGetterOnStoredJsonWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getStringList('getter.contract.json');
        self::assertNull($actual, '$client->getStringList(\'getter.contract.json\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored duration returns the default
    public function testSTRINGLISTGetterOnStoredDurationReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getStringList('getter.contract.duration', null, ['DEFAULT']);
        self::assertSame(['DEFAULT'], $actual, '$client->getStringList(\'getter.contract.duration\', null, [\'DEFAULT\'])');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING_LIST getter on stored duration with no default returns nil
    public function testSTRINGLISTGetterOnStoredDurationWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getStringList('getter.contract.duration');
        self::assertNull($actual, '$client->getStringList(\'getter.contract.duration\')');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored string returns the default
    public function testJSONGetterOnStoredStringReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getJson('getter.contract.string', null, ['default' => true]);
        $this->assertJsonSame(['default' => true], $actual, '$client->getJson(\'getter.contract.string\', null, [\'default\' => true])');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored string with no default returns nil
    public function testJSONGetterOnStoredStringWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getJson('getter.contract.string');
        self::assertNull($actual, '$client->getJson(\'getter.contract.string\')');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored int returns the default
    public function testJSONGetterOnStoredIntReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getJson('getter.contract.int', null, ['default' => true]);
        $this->assertJsonSame(['default' => true], $actual, '$client->getJson(\'getter.contract.int\', null, [\'default\' => true])');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored int with no default returns nil
    public function testJSONGetterOnStoredIntWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getJson('getter.contract.int');
        self::assertNull($actual, '$client->getJson(\'getter.contract.int\')');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored double returns the default
    public function testJSONGetterOnStoredDoubleReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getJson('getter.contract.double', null, ['default' => true]);
        $this->assertJsonSame(['default' => true], $actual, '$client->getJson(\'getter.contract.double\', null, [\'default\' => true])');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored double with no default returns nil
    public function testJSONGetterOnStoredDoubleWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getJson('getter.contract.double');
        self::assertNull($actual, '$client->getJson(\'getter.contract.double\')');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored bool returns the default
    public function testJSONGetterOnStoredBoolReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getJson('getter.contract.bool', null, ['default' => true]);
        $this->assertJsonSame(['default' => true], $actual, '$client->getJson(\'getter.contract.bool\', null, [\'default\' => true])');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored bool with no default returns nil
    public function testJSONGetterOnStoredBoolWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getJson('getter.contract.bool');
        self::assertNull($actual, '$client->getJson(\'getter.contract.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored string_list returns the default
    public function testJSONGetterOnStoredStringListReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getJson('getter.contract.string_list', null, ['default' => true]);
        $this->assertJsonSame(['default' => true], $actual, '$client->getJson(\'getter.contract.string_list\', null, [\'default\' => true])');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored string_list with no default returns nil
    public function testJSONGetterOnStoredStringListWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getJson('getter.contract.string_list');
        self::assertNull($actual, '$client->getJson(\'getter.contract.string_list\')');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored duration returns the default
    public function testJSONGetterOnStoredDurationReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getJson('getter.contract.duration', null, ['default' => true]);
        $this->assertJsonSame(['default' => true], $actual, '$client->getJson(\'getter.contract.duration\', null, [\'default\' => true])');
        $this->acknowledgeExpectedWarnings();
    }

    // JSON getter on stored duration with no default returns nil
    public function testJSONGetterOnStoredDurationWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getJson('getter.contract.duration');
        self::assertNull($actual, '$client->getJson(\'getter.contract.duration\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored string returns the default
    public function testDURATIONGetterOnStoredStringReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('getter.contract.string', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'getter.contract.string\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored string with no default returns nil
    public function testDURATIONGetterOnStoredStringWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('getter.contract.string');
        self::assertNull($actual, '$client->getDuration(\'getter.contract.string\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored int returns the default
    public function testDURATIONGetterOnStoredIntReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('getter.contract.int', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'getter.contract.int\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored int with no default returns nil
    public function testDURATIONGetterOnStoredIntWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('getter.contract.int');
        self::assertNull($actual, '$client->getDuration(\'getter.contract.int\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored double returns the default
    public function testDURATIONGetterOnStoredDoubleReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('getter.contract.double', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'getter.contract.double\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored double with no default returns nil
    public function testDURATIONGetterOnStoredDoubleWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('getter.contract.double');
        self::assertNull($actual, '$client->getDuration(\'getter.contract.double\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored bool returns the default
    public function testDURATIONGetterOnStoredBoolReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('getter.contract.bool', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'getter.contract.bool\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored bool with no default returns nil
    public function testDURATIONGetterOnStoredBoolWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('getter.contract.bool');
        self::assertNull($actual, '$client->getDuration(\'getter.contract.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored string_list returns the default
    public function testDURATIONGetterOnStoredStringListReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('getter.contract.string_list', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'getter.contract.string_list\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored string_list with no default returns nil
    public function testDURATIONGetterOnStoredStringListWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('getter.contract.string_list');
        self::assertNull($actual, '$client->getDuration(\'getter.contract.string_list\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored json returns the default
    public function testDURATIONGetterOnStoredJsonReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('getter.contract.json', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'getter.contract.json\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored json with no default returns nil
    public function testDURATIONGetterOnStoredJsonWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('getter.contract.json');
        self::assertNull($actual, '$client->getDuration(\'getter.contract.json\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored string "false" returns the default
    public function testBOOLEANGetterOnStoredStringFalseReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.string.false', null, false);
        self::assertSame(false, $actual, '$client->getBool(\'getter.contract.string.false\', null, false)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored string "false" with no default returns nil
    public function testBOOLEANGetterOnStoredStringFalseWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getBool('getter.contract.string.false');
        self::assertNull($actual, '$client->getBool(\'getter.contract.string.false\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored string "false" returns a true default
    public function testBOOLEANGetterOnStoredStringFalseReturnsATrueDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.string.false', null, true);
        self::assertSame(true, $actual, '$client->getBool(\'getter.contract.string.false\', null, true)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored string "true" returns the default
    public function testBOOLEANGetterOnStoredStringTrueReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.string.true', null, false);
        self::assertSame(false, $actual, '$client->getBool(\'getter.contract.string.true\', null, false)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on stored string "true" with no default returns nil
    public function testBOOLEANGetterOnStoredStringTrueWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getBool('getter.contract.string.true');
        self::assertNull($actual, '$client->getBool(\'getter.contract.string.true\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored string "3" returns the default
    public function testINTGetterOnStoredString3ReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.string.number', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.string.number\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored string "3" with no default returns nil
    public function testINTGetterOnStoredString3WithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.string.number');
        self::assertNull($actual, '$client->getInt(\'getter.contract.string.number\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored string "3" returns the default
    public function testDOUBLEGetterOnStoredString3ReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.string.number', null, 7.5);
        self::assertSame(7.5, $actual, '$client->getFloat(\'getter.contract.string.number\', null, 7.5)');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored string "3" with no default returns nil
    public function testDOUBLEGetterOnStoredString3WithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getFloat('getter.contract.string.number');
        self::assertNull($actual, '$client->getFloat(\'getter.contract.string.number\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored string "PT1S" returns the default
    public function testDURATIONGetterOnStoredStringPT1SReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('getter.contract.string.duration', null, 7000);
        self::assertSame(7000, $actual, '$client->getDuration(\'getter.contract.string.duration\', null, 7000)');
        $this->acknowledgeExpectedWarnings();
    }

    // DURATION getter on stored string "PT1S" with no default returns nil
    public function testDURATIONGetterOnStoredStringPT1SWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getDuration('getter.contract.string.duration');
        self::assertNull($actual, '$client->getDuration(\'getter.contract.string.duration\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE get on stored int 30 returns 30.0
    public function testDOUBLEGetOnStoredInt30Returns300(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.int');
        self::assertSame(30.0, $actual, '$client->getFloat(\'getter.contract.int\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT get on stored whole double 3.0 returns 3
    public function testINTGetOnStoredWholeDouble30Returns3(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.double.whole');
        self::assertSame(3, $actual, '$client->getInt(\'getter.contract.double.whole\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored int 30 ignores the default
    public function testDOUBLEGetterOnStoredInt30IgnoresTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.int', null, 7.5);
        self::assertSame(30.0, $actual, '$client->getFloat(\'getter.contract.int\', null, 7.5)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored whole double 3.0 ignores the default
    public function testINTGetterOnStoredWholeDouble30IgnoresTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.double.whole', null, 7);
        self::assertSame(3, $actual, '$client->getInt(\'getter.contract.double.whole\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored double 1e300 returns the default
    public function testINTGetterOnStoredDouble1e300ReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.double.huge', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.double.huge\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored double 1e300 with no default returns nil
    public function testINTGetterOnStoredDouble1e300WithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.double.huge');
        self::assertNull($actual, '$client->getInt(\'getter.contract.double.huge\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored double 2^53 (outside the safe int range) returns the default
    public function testINTGetterOnStoredDouble253OutsideTheSafeIntRangeReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.double.unsafe', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.double.unsafe\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored double 2^53 (outside the safe int range) with no default returns nil
    public function testINTGetterOnStoredDouble253OutsideTheSafeIntRangeWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.double.unsafe');
        self::assertNull($actual, '$client->getInt(\'getter.contract.double.unsafe\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored malformed int "twelve" returns the default
    public function testINTGetterOnStoredMalformedIntTwelveReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.int.malformed', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.int.malformed\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on stored malformed int "twelve" with no default returns nil
    public function testINTGetterOnStoredMalformedIntTwelveWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.int.malformed');
        self::assertNull($actual, '$client->getInt(\'getter.contract.int.malformed\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored malformed double "abc" returns the default
    public function testDOUBLEGetterOnStoredMalformedDoubleAbcReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.double.malformed', null, 7.5);
        self::assertSame(7.5, $actual, '$client->getFloat(\'getter.contract.double.malformed\', null, 7.5)');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on stored malformed double "abc" with no default returns nil
    public function testDOUBLEGetterOnStoredMalformedDoubleAbcWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getFloat('getter.contract.double.malformed');
        self::assertNull($actual, '$client->getFloat(\'getter.contract.double.malformed\')');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on env-var-provided malformed int "twelve" returns the default
    public function testINTGetterOnEnvVarProvidedMalformedIntTwelveReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_ITD_GETTER_INT' => 'twelve']);
        $client = $this->buildClient();
        $actual = $client->getInt('getter.contract.provided.int.malformed', null, 7);
        self::assertSame(7, $actual, '$client->getInt(\'getter.contract.provided.int.malformed\', null, 7)');
        $this->acknowledgeExpectedWarnings();
    }

    // INT getter on env-var-provided malformed int "twelve" with no default returns nil
    public function testINTGetterOnEnvVarProvidedMalformedIntTwelveWithNoDefaultReturnsNil(): void
    {
        $this->setEnv(['QUONFIG_ITD_GETTER_INT' => 'twelve']);
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getInt('getter.contract.provided.int.malformed');
        self::assertNull($actual, '$client->getInt(\'getter.contract.provided.int.malformed\')');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on env-var-provided malformed double "abc" returns the default
    public function testDOUBLEGetterOnEnvVarProvidedMalformedDoubleAbcReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_ITD_GETTER_DOUBLE' => 'abc']);
        $client = $this->buildClient();
        $actual = $client->getFloat('getter.contract.provided.double.malformed', null, 7.5);
        self::assertSame(7.5, $actual, '$client->getFloat(\'getter.contract.provided.double.malformed\', null, 7.5)');
        $this->acknowledgeExpectedWarnings();
    }

    // DOUBLE getter on env-var-provided malformed double "abc" with no default returns nil
    public function testDOUBLEGetterOnEnvVarProvidedMalformedDoubleAbcWithNoDefaultReturnsNil(): void
    {
        $this->setEnv(['QUONFIG_ITD_GETTER_DOUBLE' => 'abc']);
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getFloat('getter.contract.provided.double.malformed');
        self::assertNull($actual, '$client->getFloat(\'getter.contract.provided.double.malformed\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on a missing env var returns the default
    public function testSTRINGGetterOnAMissingEnvVarReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('provided.by.missing.env.var', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'provided.by.missing.env.var\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on a missing env var with no default returns nil
    public function testSTRINGGetterOnAMissingEnvVarWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('provided.by.missing.env.var');
        self::assertNull($actual, '$client->getString(\'provided.by.missing.env.var\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on a decryption failure returns the default
    public function testSTRINGGetterOnADecryptionFailureReturnsTheDefault(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->getString('qf1.secret.key.not.held', null, 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'qf1.secret.key.not.held\', null, \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // STRING getter on a decryption failure with no default returns nil
    public function testSTRINGGetterOnADecryptionFailureWithNoDefaultReturnsNil(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('qf1.secret.key.not.held');
        self::assertNull($actual, '$client->getString(\'qf1.secret.key.not.held\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on a missing bool env var returns the default
    public function testBOOLEANGetterOnAMissingBoolEnvVarReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.provided.bool.missing', null, true);
        self::assertSame(true, $actual, '$client->getBool(\'getter.contract.provided.bool.missing\', null, true)');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on a missing bool env var with no default returns nil
    public function testBOOLEANGetterOnAMissingBoolEnvVarWithNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getBool('getter.contract.provided.bool.missing');
        self::assertNull($actual, '$client->getBool(\'getter.contract.provided.bool.missing\')');
        $this->acknowledgeExpectedWarnings();
    }

    // BOOLEAN getter on env-var-provided bool "false" returns false
    public function testBOOLEANGetterOnEnvVarProvidedBoolFalseReturnsFalse(): void
    {
        $this->setEnv(['QUONFIG_ITD_GETTER_BOOL' => 'false']);
        $client = $this->buildClient();
        $actual = $client->getBool('getter.contract.provided.bool');
        self::assertSame(false, $actual, '$client->getBool(\'getter.contract.provided.bool\')');
        $this->acknowledgeExpectedWarnings();
    }
}
