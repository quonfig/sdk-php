<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/telemetry.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class TelemetryTest extends IntegrationTestCase
{
    private static function qf1TestKeyset(string ...$labels): string
    {
        return implode(',', array_map(
            static fn(string $label): string => 'qf1-priv-' . rtrim(strtr(base64_encode(hash('sha256', 'qf1 test vector private key: ' . $label, true)), '+/', '-_'), '='),
            $labels,
        ));
    }

    // reason is STATIC for config with no targeting rules
    public function testReasonIsSTATICForConfigWithNoTargetingRules(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('brand.new.string');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'brand.new.string', 'type' => 'CONFIG', 'value' => 'hello.world', 'value_type' => 'string', 'count' => 1, 'reason' => 1, 'selected_value' => ['string' => 'hello.world'], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // reason is STATIC for feature flag with only ALWAYS_TRUE rules
    public function testReasonIsSTATICForFeatureFlagWithOnlyALWAYSTRUERules(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getBool('always.true');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'always.true', 'type' => 'FEATURE_FLAG', 'value' => true, 'value_type' => 'bool', 'count' => 1, 'reason' => 1, 'selected_value' => ['bool' => true], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // reason is TARGETING_MATCH when config has targeting rules but evaluation falls through
    public function testReasonIsTARGETINGMATCHWhenConfigHasTargetingRulesButEvaluationFallsThrough(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('my-test-key');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'my-test-key', 'type' => 'CONFIG', 'value' => 'my-test-value', 'value_type' => 'string', 'count' => 1, 'reason' => 2, 'selected_value' => ['string' => 'my-test-value'], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 1]]], '/api/v1/telemetry');
    }

    // reason is TARGETING_MATCH when a targeting rule matches
    public function testReasonIsTARGETINGMATCHWhenATargetingRuleMatches(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $scope = $client->withContext(['user' => ['key' => 'michael']]);
        $scope->getInt('feature-flag.integer');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'feature-flag.integer', 'type' => 'FEATURE_FLAG', 'value' => 5, 'value_type' => 'int', 'count' => 1, 'reason' => 2, 'selected_value' => ['int' => 5], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // reason is SPLIT for weighted value evaluation
    public function testReasonIsSPLITForWeightedValueEvaluation(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $scope = $client->withContext(['user' => ['tracking_id' => '92a202f2']]);
        $scope->getInt('feature-flag.weighted');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'feature-flag.weighted', 'type' => 'FEATURE_FLAG', 'value' => 2, 'value_type' => 'int', 'count' => 1, 'reason' => 3, 'selected_value' => ['int' => 2], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0, 'weighted_value_index' => 2]]], '/api/v1/telemetry');
    }

    // reason is SPLIT for weighted value landing in bucket 0
    public function testReasonIsSPLITForWeightedValueLandingInBucket0(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $scope = $client->withContext(['user' => ['tracking_id' => '3e9459d6']]);
        $scope->getInt('feature-flag.weighted');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'feature-flag.weighted', 'type' => 'FEATURE_FLAG', 'value' => 1, 'value_type' => 'int', 'count' => 1, 'reason' => 3, 'selected_value' => ['int' => 1], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0, 'weighted_value_index' => 0]]], '/api/v1/telemetry');
    }

    // reason is TARGETING_MATCH for feature flag fallthrough with targeting rules
    public function testReasonIsTARGETINGMATCHForFeatureFlagFallthroughWithTargetingRules(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getInt('feature-flag.integer');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'feature-flag.integer', 'type' => 'FEATURE_FLAG', 'value' => 3, 'value_type' => 'int', 'count' => 1, 'reason' => 2, 'selected_value' => ['int' => 3], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 1]]], '/api/v1/telemetry');
    }

    // evaluation summary deduplicates identical evaluations
    public function testEvaluationSummaryDeduplicatesIdenticalEvaluations(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('brand.new.string');
        $client->getString('brand.new.string');
        $client->getString('brand.new.string');
        $client->getString('brand.new.string');
        $client->getString('brand.new.string');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'brand.new.string', 'type' => 'CONFIG', 'value' => 'hello.world', 'value_type' => 'string', 'count' => 5, 'reason' => 1, 'selected_value' => ['string' => 'hello.world'], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // evaluation summary creates separate counters for different rules of same config
    public function testEvaluationSummaryCreatesSeparateCountersForDifferentRulesOfSameConfig(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $scope = $client->withContext(['user' => ['key' => 'michael']]);
        $scope->getInt('feature-flag.integer');
        $client->getInt('feature-flag.integer');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'feature-flag.integer', 'type' => 'FEATURE_FLAG', 'value' => 5, 'value_type' => 'int', 'count' => 1, 'reason' => 2, 'selected_value' => ['int' => 5], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]], ['key' => 'feature-flag.integer', 'type' => 'FEATURE_FLAG', 'value' => 3, 'value_type' => 'int', 'count' => 1, 'reason' => 2, 'selected_value' => ['int' => 3], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 1]]], '/api/v1/telemetry');
    }

    // evaluation summary groups by config key
    public function testEvaluationSummaryGroupsByConfigKey(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('brand.new.string');
        $client->getBool('always.true');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'brand.new.string', 'type' => 'CONFIG', 'value' => 'hello.world', 'value_type' => 'string', 'count' => 1, 'reason' => 1, 'selected_value' => ['string' => 'hello.world'], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]], ['key' => 'always.true', 'type' => 'FEATURE_FLAG', 'value' => true, 'value_type' => 'bool', 'count' => 1, 'reason' => 1, 'selected_value' => ['bool' => true], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // selectedValue wraps string correctly
    public function testSelectedValueWrapsStringCorrectly(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('brand.new.string');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'brand.new.string', 'type' => 'CONFIG', 'value' => 'hello.world', 'value_type' => 'string', 'count' => 1, 'reason' => 1, 'selected_value' => ['string' => 'hello.world'], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // selectedValue wraps boolean correctly
    public function testSelectedValueWrapsBooleanCorrectly(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getBool('brand.new.boolean');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'brand.new.boolean', 'type' => 'CONFIG', 'value' => false, 'value_type' => 'bool', 'count' => 1, 'reason' => 1, 'selected_value' => ['bool' => false], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // selectedValue wraps int correctly
    public function testSelectedValueWrapsIntCorrectly(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getInt('brand.new.int');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'brand.new.int', 'type' => 'CONFIG', 'value' => 123, 'value_type' => 'int', 'count' => 1, 'reason' => 1, 'selected_value' => ['int' => 123], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // selectedValue wraps double correctly
    public function testSelectedValueWrapsDoubleCorrectly(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getFloat('brand.new.double');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'brand.new.double', 'type' => 'CONFIG', 'value' => 123.99, 'value_type' => 'double', 'count' => 1, 'reason' => 1, 'selected_value' => ['double' => 123.99], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // selectedValue wraps string list correctly
    public function testSelectedValueWrapsStringListCorrectly(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getStringList('my-string-list-key');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'my-string-list-key', 'type' => 'CONFIG', 'value' => ['a', 'b', 'c'], 'value_type' => 'string_list', 'count' => 1, 'reason' => 1, 'selected_value' => ['stringList' => ['a', 'b', 'c']], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // context shape merges fields across multiple records
    public function testContextShapeMergesFieldsAcrossMultipleRecords(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('brand.new.string', ['user' => ['name' => 'alice', 'age' => 30]]);
        $client->getString('brand.new.string', ['user' => ['name' => 'bob', 'score' => 9.5], 'team' => ['name' => 'engineering']]);
        $this->assertTelemetryPost($client, $sink, 'context_shape', [['name' => 'user', 'field_types' => ['name' => 2, 'age' => 1, 'score' => 4]], ['name' => 'team', 'field_types' => ['name' => 2]]], '/api/v1/context-shapes');
    }

    // example contexts deduplicates by key value
    public function testExampleContextsDeduplicatesByKeyValue(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('brand.new.string', ['user' => ['key' => 'user-123', 'name' => 'alice']]);
        $client->getString('brand.new.string', ['user' => ['key' => 'user-123', 'name' => 'bob']]);
        $this->assertTelemetryPost($client, $sink, 'example_contexts', ['user' => ['key' => 'user-123', 'name' => 'alice']], '/api/v1/telemetry');
    }

    // telemetry disabled emits nothing
    public function testTelemetryDisabledEmitsNothing(): void
    {
        [$client, $sink] = $this->startTelemetryClient(['collectEvaluationSummaries' => false, 'contextUploadMode' => 'none']);
        $client->getString('brand.new.string');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', null, '/api/v1/telemetry');
    }

    // shapes only mode reports shapes but not examples
    public function testShapesOnlyModeReportsShapesButNotExamples(): void
    {
        [$client, $sink] = $this->startTelemetryClient(['contextUploadMode' => 'shapes_only']);
        $client->getString('brand.new.string', ['user' => ['name' => 'alice', 'key' => 'alice-123']]);
        $this->assertTelemetryPost($client, $sink, 'context_shape', [['name' => 'user', 'field_types' => ['name' => 2, 'key' => 2]]], '/api/v1/context-shapes');
    }

    // log level evaluations are excluded from telemetry
    public function testLogLevelEvaluationsAreExcludedFromTelemetry(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('log-level.prefab.criteria_evaluator');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', null, '/api/v1/telemetry');
    }

    // empty context produces no context telemetry
    public function testEmptyContextProducesNoContextTelemetry(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('brand.new.string', []);
        $this->assertTelemetryPost($client, $sink, 'context_shape', null, '/api/v1/context-shapes');
    }

    // confidential plain string is redacted in selectedValue
    public function testConfidentialPlainStringIsRedactedInSelectedValue(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('confidential.new.string');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'confidential.new.string', 'type' => 'CONFIG', 'value' => 'hello.world', 'value_type' => 'string', 'count' => 1, 'reason' => 1, 'selected_value' => ['string' => '*****18aa7'], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // qf1 secret is redacted using the ciphertext hash and reported as a secret
    public function testQf1SecretIsRedactedUsingTheCiphertextHashAndReportedAsASecret(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('qf1.secret.short');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'qf1.secret.short', 'type' => 'SECRET', 'value' => 'hello', 'value_type' => 'string', 'count' => 1, 'reason' => 1, 'selected_value' => ['string' => '*****73985'], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // confidential weighted variant is redacted in selectedValue
    public function testConfidentialWeightedVariantIsRedactedInSelectedValue(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $scope = $client->withContext(['user' => ['tracking_id' => '92a202f2']]);
        $scope->getString('confidential.weighted.variant');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'confidential.weighted.variant', 'type' => 'CONFIG', 'value' => 'weighted-secret-variant', 'value_type' => 'string', 'count' => 1, 'reason' => 3, 'selected_value' => ['string' => '*****364b0'], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0, 'weighted_value_index' => 0]]], '/api/v1/telemetry');
    }

    // confidential ENV_VAR-provided value is redacted in selectedValue
    public function testConfidentialENVVARProvidedValueIsRedactedInSelectedValue(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('confidential.provided.a.number');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'confidential.provided.a.number', 'type' => 'CONFIG', 'value' => '1234', 'value_type' => 'string', 'count' => 1, 'reason' => 1, 'selected_value' => ['redacted' => true], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry', '/^\\*{5}[0-9a-f]{5}$/D');
    }

    // non-confidential ENV_VAR-provided value is reported as its resolved value
    public function testNonConfidentialENVVARProvidedValueIsReportedAsItsResolvedValue(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getInt('provided.a.number');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'provided.a.number', 'type' => 'CONFIG', 'value' => 1234, 'value_type' => 'int', 'count' => 1, 'reason' => 1, 'selected_value' => ['int' => 1234], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]]], '/api/v1/telemetry');
    }

    // weighted ENV_VAR variant is reported as its resolved value with reason SPLIT
    public function testWeightedENVVARVariantIsReportedAsItsResolvedValueWithReasonSPLIT(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $scope = $client->withContext(['user' => ['tracking_id' => '92a202f2']]);
        $scope->getInt('weighted.variant.provided.int');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'weighted.variant.provided.int', 'type' => 'CONFIG', 'value' => 1234, 'value_type' => 'int', 'count' => 1, 'reason' => 3, 'selected_value' => ['int' => 1234], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0, 'weighted_value_index' => 0]]], '/api/v1/telemetry');
    }
}
