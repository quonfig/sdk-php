<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/post.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class PostTest extends IntegrationTestCase
{
    // reports context shape aggregation
    public function testReportsContextShapeAggregation(): void
    {
        [$client, $sink] = $this->startTelemetryClient(['contextUploadMode' => 'shapes_only']);
        $client->getString('brand.new.string', ['user' => ['name' => 'Michael', 'age' => 38, 'human' => true], 'role' => ['name' => 'developer', 'admin' => false, 'salary' => 15.75, 'permissions' => ['read', 'write']]]);
        $this->assertTelemetryPost($client, $sink, 'context_shape', [['name' => 'user', 'field_types' => ['name' => 2, 'age' => 1, 'human' => 5]], ['name' => 'role', 'field_types' => ['name' => 2, 'admin' => 5, 'salary' => 4, 'permissions' => 10]]], '/api/v1/context-shapes');
    }

    // reports evaluation summary
    public function testReportsEvaluationSummary(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $scope = $client->withContext(['user' => ['tracking_id' => '92a202f2']]);
        $scope->getString('my-test-key');
        $scope->getInt('feature-flag.integer');
        $scope->getStringList('my-string-list-key');
        $scope->getInt('feature-flag.integer');
        $scope->getInt('feature-flag.weighted');
        $this->assertTelemetryPost($client, $sink, 'evaluation_summary', [['key' => 'my-test-key', 'type' => 'CONFIG', 'value' => 'my-test-value', 'value_type' => 'string', 'count' => 1, 'reason' => 2, 'selected_value' => ['string' => 'my-test-value'], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 1]], ['key' => 'my-string-list-key', 'type' => 'CONFIG', 'value' => ['a', 'b', 'c'], 'value_type' => 'string_list', 'count' => 1, 'reason' => 1, 'selected_value' => ['stringList' => ['a', 'b', 'c']], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0]], ['key' => 'feature-flag.integer', 'type' => 'FEATURE_FLAG', 'value' => 3, 'value_type' => 'int', 'count' => 2, 'reason' => 2, 'selected_value' => ['int' => 3], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 1]], ['key' => 'feature-flag.weighted', 'type' => 'FEATURE_FLAG', 'value' => 2, 'value_type' => 'int', 'count' => 1, 'reason' => 3, 'selected_value' => ['int' => 2], 'summary' => ['config_row_index' => 0, 'conditional_value_index' => 0, 'weighted_value_index' => 2]]], '/api/v1/telemetry');
    }

    // reports example contexts
    public function testReportsExampleContexts(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('brand.new.string', ['user' => ['name' => 'michael', 'age' => 38, 'key' => 'michael:1234'], 'device' => ['mobile' => false], 'team' => ['id' => 3.5]]);
        $this->assertTelemetryPost($client, $sink, 'example_contexts', ['user' => ['name' => 'michael', 'age' => 38, 'key' => 'michael:1234'], 'device' => ['mobile' => false], 'team' => ['id' => 3.5]], '/api/v1/telemetry');
    }

    // example contexts without key are not reported
    public function testExampleContextsWithoutKeyAreNotReported(): void
    {
        [$client, $sink] = $this->startTelemetryClient([]);
        $client->getString('brand.new.string', ['user' => ['name' => 'michael', 'age' => 38], 'device' => ['mobile' => false], 'team' => ['id' => 3.5]]);
        $this->assertTelemetryPost($client, $sink, 'example_contexts', null, '/api/v1/telemetry');
    }
}
