<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/get_weighted_values.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class GetWeightedValuesTest extends IntegrationTestCase
{
    // weighted value is consistent 1
    public function testWeightedValueIsConsistent1(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('feature-flag.weighted', ['user' => ['tracking_id' => 'a72c15f5']]);
        self::assertSame(1, $actual, '$client->getInt(\'feature-flag.weighted\', [\'user\' => [\'tracking_id\' => \'a72c15f5\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted value is consistent 2
    public function testWeightedValueIsConsistent2(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('feature-flag.weighted', ['user' => ['tracking_id' => '92a202f2']]);
        self::assertSame(2, $actual, '$client->getInt(\'feature-flag.weighted\', [\'user\' => [\'tracking_id\' => \'92a202f2\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted value is consistent 3
    public function testWeightedValueIsConsistent3(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('feature-flag.weighted', ['user' => ['tracking_id' => '8f414100']]);
        self::assertSame(3, $actual, '$client->getInt(\'feature-flag.weighted\', [\'user\' => [\'tracking_id\' => \'8f414100\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // even split ones serves first variant at low hash fraction
    public function testEvenSplitOnesServesFirstVariantAtLowHashFraction(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('feature-flag.weighted.even-split-ones', ['user' => ['tracking_id' => 'b7ff78c8']]);
        self::assertSame('a', $actual, '$client->getString(\'feature-flag.weighted.even-split-ones\', [\'user\' => [\'tracking_id\' => \'b7ff78c8\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // even split ones serves first variant at low hash fraction 2
    public function testEvenSplitOnesServesFirstVariantAtLowHashFraction2(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('feature-flag.weighted.even-split-ones', ['user' => ['tracking_id' => '289f4748']]);
        self::assertSame('a', $actual, '$client->getString(\'feature-flag.weighted.even-split-ones\', [\'user\' => [\'tracking_id\' => \'289f4748\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // even split ones serves second variant at high hash fraction
    public function testEvenSplitOnesServesSecondVariantAtHighHashFraction(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('feature-flag.weighted.even-split-ones', ['user' => ['tracking_id' => 'd60b2cb6']]);
        self::assertSame('b', $actual, '$client->getString(\'feature-flag.weighted.even-split-ones\', [\'user\' => [\'tracking_id\' => \'d60b2cb6\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // even split ones serves second variant at high hash fraction 2
    public function testEvenSplitOnesServesSecondVariantAtHighHashFraction2(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('feature-flag.weighted.even-split-ones', ['user' => ['tracking_id' => '21bcfd13']]);
        self::assertSame('b', $actual, '$client->getString(\'feature-flag.weighted.even-split-ones\', [\'user\' => [\'tracking_id\' => \'21bcfd13\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // non-ascii tracking_id emoji hashes utf-8 bytes
    public function testNonAsciiTrackingIdEmojiHashesUtf8Bytes(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('feature-flag.weighted.even-split-ones', ['user' => ['tracking_id' => '🚀-rocket']]);
        self::assertSame('a', $actual, '$client->getString(\'feature-flag.weighted.even-split-ones\', [\'user\' => [\'tracking_id\' => \'🚀-rocket\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // non-ascii tracking_id latin hashes utf-8 bytes
    public function testNonAsciiTrackingIdLatinHashesUtf8Bytes(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('feature-flag.weighted.even-split-ones', ['user' => ['tracking_id' => 'münchen-7']]);
        self::assertSame('a', $actual, '$client->getString(\'feature-flag.weighted.even-split-ones\', [\'user\' => [\'tracking_id\' => \'münchen-7\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // non-ascii tracking_id cjk hashes utf-8 bytes
    public function testNonAsciiTrackingIdCjkHashesUtf8Bytes(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('feature-flag.weighted.even-split-ones', ['user' => ['tracking_id' => 'ユーザー1']]);
        self::assertSame('b', $actual, '$client->getString(\'feature-flag.weighted.even-split-ones\', [\'user\' => [\'tracking_id\' => \'ユーザー1\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // non-standard sum still serves normalized true bucket
    public function testNonStandardSumStillServesNormalizedTrueBucket(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('feature-flag.weighted.non-standard', ['user' => ['tracking_id' => 'ff8adf17']]);
        self::assertSame(true, $actual, '$client->getBool(\'feature-flag.weighted.non-standard\', [\'user\' => [\'tracking_id\' => \'ff8adf17\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // non-standard sum still serves normalized true bucket 2
    public function testNonStandardSumStillServesNormalizedTrueBucket2(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('feature-flag.weighted.non-standard', ['user' => ['tracking_id' => '36ef1a7a']]);
        self::assertSame(true, $actual, '$client->getBool(\'feature-flag.weighted.non-standard\', [\'user\' => [\'tracking_id\' => \'36ef1a7a\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // non-standard sum still serves normalized false bucket
    public function testNonStandardSumStillServesNormalizedFalseBucket(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('feature-flag.weighted.non-standard', ['user' => ['tracking_id' => 'f667c76a']]);
        self::assertSame(false, $actual, '$client->getBool(\'feature-flag.weighted.non-standard\', [\'user\' => [\'tracking_id\' => \'f667c76a\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // non-standard sum still serves normalized false bucket 2
    public function testNonStandardSumStillServesNormalizedFalseBucket2(): void
    {
        $client = $this->buildClient();
        $actual = $client->getBool('feature-flag.weighted.non-standard', ['user' => ['tracking_id' => '7467ca21']]);
        self::assertSame(false, $actual, '$client->getBool(\'feature-flag.weighted.non-standard\', [\'user\' => [\'tracking_id\' => \'7467ca21\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted value with hash property missing from context hashes empty string
    public function testWeightedValueWithHashPropertyMissingFromContextHashesEmptyString(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('feature-flag.weighted.missing-hash', ['user' => ['key' => 'no-tracking-id-user']]);
        self::assertSame(2, $actual, '$client->getInt(\'feature-flag.weighted.missing-hash\', [\'user\' => [\'key\' => \'no-tracking-id-user\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted value with no context hashes empty string
    public function testWeightedValueWithNoContextHashesEmptyString(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('feature-flag.weighted.missing-hash');
        self::assertSame(2, $actual, '$client->getInt(\'feature-flag.weighted.missing-hash\')');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted value with hash property empty string hashes empty string
    public function testWeightedValueWithHashPropertyEmptyStringHashesEmptyString(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('feature-flag.weighted.missing-hash', ['user' => ['key' => 'empty-tracking-id-user', 'tracking_id' => '']]);
        self::assertSame(2, $actual, '$client->getInt(\'feature-flag.weighted.missing-hash\', [\'user\' => [\'key\' => \'empty-tracking-id-user\', \'tracking_id\' => \'\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted value with zero-weight first variant and hash property missing never serves zero-weight variant
    public function testWeightedValueWithZeroWeightFirstVariantAndHashPropertyMissingNeverServesZeroWeightVariant(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('feature-flag.weighted.zero-first', ['user' => ['key' => 'no-tracking-id-user']]);
        self::assertSame(2, $actual, '$client->getInt(\'feature-flag.weighted.zero-first\', [\'user\' => [\'key\' => \'no-tracking-id-user\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted value with no hash property is random on every evaluation
    public function testWeightedValueWithNoHashPropertyIsRandomOnEveryEvaluation(): void
    {
        $client = $this->buildClient();
        $seen = [];
        for ($i = 0; $i < 200; ++$i) {
            $seen[] = $client->getInt('feature-flag.weighted.no-hash');
        }
        $seen = array_values(array_unique($seen));
        sort($seen, SORT_STRING);
        self::assertSame([1, 2], $seen, 'expected values seen over 200 evaluations');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted value with no hash property is random on every evaluation with context
    public function testWeightedValueWithNoHashPropertyIsRandomOnEveryEvaluationWithContext(): void
    {
        $client = $this->buildClient();
        $seen = [];
        for ($i = 0; $i < 200; ++$i) {
            $seen[] = $client->getInt('feature-flag.weighted.no-hash', ['user' => ['key' => 'same-user-every-time', 'tracking_id' => 'same-tracking-id']]);
        }
        $seen = array_values(array_unique($seen));
        sort($seen, SORT_STRING);
        self::assertSame([1, 2], $seen, 'expected values seen over 200 evaluations');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted json variant returns the json object
    public function testWeightedJsonVariantReturnsTheJsonObject(): void
    {
        $client = $this->buildClient();
        $actual = $client->getJson('weighted.variant.json', ['user' => ['tracking_id' => '92a202f2']]);
        $this->assertJsonSame(['variant' => 'json', 'n' => 1], $actual, '$client->getJson(\'weighted.variant.json\', [\'user\' => [\'tracking_id\' => \'92a202f2\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted duration variant returns the duration
    public function testWeightedDurationVariantReturnsTheDuration(): void
    {
        $client = $this->buildClient();
        $actual = $client->getDuration('weighted.variant.duration', ['user' => ['tracking_id' => '92a202f2']]);
        self::assertSame(90000, $actual, '$client->getDuration(\'weighted.variant.duration\', [\'user\' => [\'tracking_id\' => \'92a202f2\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted ENV_VAR variant reads the env var coerced to int
    public function testWeightedENVVARVariantReadsTheEnvVarCoercedToInt(): void
    {
        $client = $this->buildClient();
        $actual = $client->getInt('weighted.variant.provided.int', ['user' => ['tracking_id' => '92a202f2']]);
        self::assertSame(1234, $actual, '$client->getInt(\'weighted.variant.provided.int\', [\'user\' => [\'tracking_id\' => \'92a202f2\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted ENV_VAR variant with a missing env var returns the default
    public function testWeightedENVVARVariantWithAMissingEnvVarReturnsTheDefault(): void
    {
        $client = $this->buildClient();
        $actual = $client->getString('weighted.variant.provided.missing', ['user' => ['tracking_id' => '92a202f2']], 'DEFAULT');
        self::assertSame('DEFAULT', $actual, '$client->getString(\'weighted.variant.provided.missing\', [\'user\' => [\'tracking_id\' => \'92a202f2\']], \'DEFAULT\')');
        $this->acknowledgeExpectedWarnings();
    }

    // weighted ENV_VAR variant with a missing env var and no default returns nil
    public function testWeightedENVVARVariantWithAMissingEnvVarAndNoDefaultReturnsNil(): void
    {
        $client = $this->buildClient(['onNoDefault' => 'warn']);
        $actual = $client->getString('weighted.variant.provided.missing', ['user' => ['tracking_id' => '92a202f2']]);
        self::assertNull($actual, '$client->getString(\'weighted.variant.provided.missing\', [\'user\' => [\'tracking_id\' => \'92a202f2\']])');
        $this->acknowledgeExpectedWarnings();
    }
}
