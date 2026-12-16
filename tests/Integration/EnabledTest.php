<?php

declare(strict_types=1);

// AUTO-GENERATED from integration-test-data/tests/eval/enabled.yaml.
// Regenerate with:
//   cd integration-test-data/generators && npm run generate -- --target=php
// Source: integration-test-data/generators/src/targets/php.ts
// Do NOT edit by hand - changes will be overwritten.

namespace Quonfig\Tests\Integration;

final class EnabledTest extends IntegrationTestCase
{
    private static function qf1TestKeyset(string ...$labels): string
    {
        return implode(',', array_map(
            static fn(string $label): string => 'qf1-priv-' . rtrim(strtr(base64_encode(hash('sha256', 'qf1 test vector private key: ' . $label, true)), '+/', '-_'), '='),
            $labels,
        ));
    }

    // returns the correct value for a simple flag
    public function testReturnsTheCorrectValueForASimpleFlag(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.simple');
        self::assertSame(true, $actual, '$client->featureIsOn(\'feature-flag.simple\')');
        $this->acknowledgeExpectedWarnings();
    }

    // always returns false for a non-boolean flag
    public function testAlwaysReturnsFalseForANonBooleanFlag(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.integer');
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.integer\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for a flag key that does not exist
    public function testReturnsFalseForAFlagKeyThatDoesNotExist(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('my-missing-key');
        self::assertSame(false, $actual, '$client->featureIsOn(\'my-missing-key\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for a flag key that does not exist with a context
    public function testReturnsFalseForAFlagKeyThatDoesNotExistWithAContext(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('my-missing-key', ['user' => ['key' => 'michael', 'email' => 'michael@example.com']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'my-missing-key\', [\'user\' => [\'key\' => \'michael\', \'email\' => \'michael@example.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for a PROP_IS_ONE_OF rule when any prop matches
    public function testReturnsTrueForAPROPISONEOFRuleWhenAnyPropMatches(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.properties.positive', ['' => ['name' => 'michael', 'domain' => 'something.com']]);
        self::assertSame(true, $actual, '$client->featureIsOn(\'feature-flag.properties.positive\', [\'\' => [\'name\' => \'michael\', \'domain\' => \'something.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for a PROP_IS_ONE_OF rule when no prop matches
    public function testReturnsFalseForAPROPISONEOFRuleWhenNoPropMatches(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.properties.positive', ['' => ['name' => 'lauren', 'domain' => 'something.com']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.properties.positive\', [\'\' => [\'name\' => \'lauren\', \'domain\' => \'something.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for a PROP_IS_NOT_ONE_OF rule when any prop doesn't match
    public function testReturnsTrueForAPROPISNOTONEOFRuleWhenAnyPropDoesnTMatch(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.properties.negative', ['' => ['name' => 'lauren', 'domain' => 'prefab.cloud']]);
        self::assertSame(true, $actual, '$client->featureIsOn(\'feature-flag.properties.negative\', [\'\' => [\'name\' => \'lauren\', \'domain\' => \'prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for a PROP_IS_NOT_ONE_OF rule when all props match
    public function testReturnsFalseForAPROPISNOTONEOFRuleWhenAllPropsMatch(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.properties.negative', ['' => ['name' => 'michael', 'domain' => 'prefab.cloud']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.properties.negative\', [\'\' => [\'name\' => \'michael\', \'domain\' => \'prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_ENDS_WITH_ONE_OF rule when the given prop has a matching suffix
    public function testReturnsTrueForPROPENDSWITHONEOFRuleWhenTheGivenPropHasAMatchingSuffix(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['' => ['email' => 'jeff@prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.ends-with-one-of.positive');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.ends-with-one-of.positive\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_ENDS_WITH_ONE_OF rule when the given prop doesn't have a matching suffix
    public function testReturnsFalseForPROPENDSWITHONEOFRuleWhenTheGivenPropDoesnTHaveAMatchingSuffix(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.ends-with-one-of.positive', ['' => ['email' => 'jeff@test.com']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.ends-with-one-of.positive\', [\'\' => [\'email\' => \'jeff@test.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_DOES_NOT_END_WITH_ONE_OF rule when the given prop doesn't have a matching suffix
    public function testReturnsTrueForPROPDOESNOTENDWITHONEOFRuleWhenTheGivenPropDoesnTHaveAMatchingSuffix(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['' => ['email' => 'michael@test.com']]);
        $actual = $scope->featureIsOn('feature-flag.ends-with-one-of.negative');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.ends-with-one-of.negative\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_DOES_NOT_END_WITH_ONE_OF rule when the given prop has a matching suffix
    public function testReturnsFalseForPROPDOESNOTENDWITHONEOFRuleWhenTheGivenPropHasAMatchingSuffix(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.ends-with-one-of.negative', ['' => ['email' => 'michael@prefab.cloud']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.ends-with-one-of.negative\', [\'\' => [\'email\' => \'michael@prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_STARTS_WITH_ONE_OF rule when the given prop has a matching prefix
    public function testReturnsTrueForPROPSTARTSWITHONEOFRuleWhenTheGivenPropHasAMatchingPrefix(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'foo@prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.starts-with-one-of.positive');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.starts-with-one-of.positive\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_STARTS_WITH_ONE_OF rule when the given prop doesn't have a matching prefix
    public function testReturnsFalseForPROPSTARTSWITHONEOFRuleWhenTheGivenPropDoesnTHaveAMatchingPrefix(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'notfoo@prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.starts-with-one-of.positive');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.starts-with-one-of.positive\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_DOES_NOT_START_WITH_ONE_OF rule when the given prop doesn't have a matching prefix
    public function testReturnsTrueForPROPDOESNOTSTARTWITHONEOFRuleWhenTheGivenPropDoesnTHaveAMatchingPrefix(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'notfoo@prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.starts-with-one-of.negative');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.starts-with-one-of.negative\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_DOES_NOT_START_WITH_ONE_OF rule when the given prop has a matching prefix
    public function testReturnsFalseForPROPDOESNOTSTARTWITHONEOFRuleWhenTheGivenPropHasAMatchingPrefix(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'foo@prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.starts-with-one-of.negative');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.starts-with-one-of.negative\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_CONTAINS_ONE_OF rule when the given prop has a matching substring
    public function testReturnsTrueForPROPCONTAINSONEOFRuleWhenTheGivenPropHasAMatchingSubstring(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'somefoo@prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.contains-one-of.positive');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.contains-one-of.positive\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_CONTAINS_ONE_OF rule when the given prop doesn't have a matching substring
    public function testReturnsFalseForPROPCONTAINSONEOFRuleWhenTheGivenPropDoesnTHaveAMatchingSubstring(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'info@prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.contains-one-of.positive');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.contains-one-of.positive\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_DOES_NOT_CONTAIN_ONE_OF rule when the given prop doesn't have a matching substring
    public function testReturnsTrueForPROPDOESNOTCONTAINONEOFRuleWhenTheGivenPropDoesnTHaveAMatchingSubstring(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'info@prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.contains-one-of.negative');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.contains-one-of.negative\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_DOES_NOT_CONTAIN_ONE_OF rule when the given prop has a matching substring
    public function testReturnsFalseForPROPDOESNOTCONTAINONEOFRuleWhenTheGivenPropHasAMatchingSubstring(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['email' => 'notfoo@prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.contains-one-of.negative');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.contains-one-of.negative\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_SEG when the segment rule matches
    public function testReturnsTrueForINSEGWhenTheSegmentRuleMatches(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'lauren']]);
        $actual = $scope->featureIsOn('feature-flag.in-segment.positive');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-segment.positive\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IN_SEG when the segment rule doesn't match
    public function testReturnsFalseForINSEGWhenTheSegmentRuleDoesnTMatch(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.in-segment.positive', ['user' => ['key' => 'josh']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.in-segment.positive\', [\'user\' => [\'key\' => \'josh\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IN_SEG if any segment rule fails to match
    public function testReturnsFalseForINSEGIfAnySegmentRuleFailsToMatch(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'josh'], '' => ['domain' => 'prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.in-seg.segment-and');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.in-seg.segment-and\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_SEG (segment-and) if all rules matches
    public function testReturnsTrueForINSEGSegmentAndIfAllRulesMatches(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.in-seg.segment-and', ['user' => ['key' => 'michael'], '' => ['domain' => 'prefab.cloud']]);
        self::assertSame(true, $actual, '$client->featureIsOn(\'feature-flag.in-seg.segment-and\', [\'user\' => [\'key\' => \'michael\'], \'\' => [\'domain\' => \'prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_SEG (segment-or) if any segment rule matches (lookup)
    public function testReturnsTrueForINSEGSegmentOrIfAnySegmentRuleMatchesLookup(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'michael'], '' => ['domain' => 'example.com']]);
        $actual = $scope->featureIsOn('feature-flag.in-seg.segment-or');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-seg.segment-or\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_SEG (segment-or) if any segment rule matches (prop)
    public function testReturnsTrueForINSEGSegmentOrIfAnySegmentRuleMatchesProp(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.in-seg.segment-or', ['user' => ['key' => 'nobody'], '' => ['domain' => 'gmail.com']]);
        self::assertSame(true, $actual, '$client->featureIsOn(\'feature-flag.in-seg.segment-or\', [\'user\' => [\'key\' => \'nobody\'], \'\' => [\'domain\' => \'gmail.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for NOT_IN_SEG when the segment rule doesn't match
    public function testReturnsTrueForNOTINSEGWhenTheSegmentRuleDoesnTMatch(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'josh']]);
        $actual = $scope->featureIsOn('feature-flag.in-segment.negative');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-segment.negative\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for NOT_IN_SEG when the segment rule matches
    public function testReturnsFalseForNOTINSEGWhenTheSegmentRuleMatches(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.in-segment.negative', ['user' => ['key' => 'michael']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.in-segment.negative\', [\'user\' => [\'key\' => \'michael\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for NOT_IN_SEG if any segment rule matches
    public function testReturnsFalseForNOTINSEGIfAnySegmentRuleMatches(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'josh'], '' => ['domain' => 'prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.in-segment.multiple-criteria.negative');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-segment.multiple-criteria.negative\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for NOT_IN_SEG if no segment rule matches
    public function testReturnsTrueForNOTINSEGIfNoSegmentRuleMatches(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.in-segment.multiple-criteria.negative', ['user' => ['key' => 'josh'], '' => ['domain' => 'something.com']]);
        self::assertSame(true, $actual, '$client->featureIsOn(\'feature-flag.in-segment.multiple-criteria.negative\', [\'user\' => [\'key\' => \'josh\'], \'\' => [\'domain\' => \'something.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for NOT_IN_SEG (segment-and) if not segment rule fails to match
    public function testReturnsTrueForNOTINSEGSegmentAndIfNotSegmentRuleFailsToMatch(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'josh'], '' => ['domain' => 'prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.not-in-seg.segment-and');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.not-in-seg.segment-and\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_SEG (segment-and) if not segment rule fails to match
    public function testReturnsTrueForINSEGSegmentAndIfNotSegmentRuleFailsToMatch(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.in-seg.segment-and', ['user' => ['key' => 'josh'], '' => ['domain' => 'prefab.cloud']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.in-seg.segment-and\', [\'user\' => [\'key\' => \'josh\'], \'\' => [\'domain\' => \'prefab.cloud\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for NOT_IN_SEG (segment-and) if segment rules matches
    public function testReturnsFalseForNOTINSEGSegmentAndIfSegmentRulesMatches(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'michael'], '' => ['domain' => 'prefab.cloud']]);
        $actual = $scope->featureIsOn('feature-flag.not-in-seg.segment-and');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.not-in-seg.segment-and\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for NOT_IN_SEG (segment-or) if no segment rule matches
    public function testReturnsTrueForNOTINSEGSegmentOrIfNoSegmentRuleMatches(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.not-in-seg.segment-or', ['user' => ['key' => 'nobody'], '' => ['domain' => 'example.com']]);
        self::assertSame(true, $actual, '$client->featureIsOn(\'feature-flag.not-in-seg.segment-or\', [\'user\' => [\'key\' => \'nobody\'], \'\' => [\'domain\' => \'example.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for NOT_IN_SEG (segment-or) if one segment rule matches (prop)
    public function testReturnsFalseForNOTINSEGSegmentOrIfOneSegmentRuleMatchesProp(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'nobody'], '' => ['domain' => 'gmail.com']]);
        $actual = $scope->featureIsOn('feature-flag.not-in-seg.segment-or');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.not-in-seg.segment-or\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for NOT_IN_SEG (segment-or) if one segment rule matches (lookup)
    public function testReturnsFalseForNOTINSEGSegmentOrIfOneSegmentRuleMatchesLookup(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.not-in-seg.segment-or', ['user' => ['key' => 'michael'], '' => ['domain' => 'example.com']]);
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.not-in-seg.segment-or\', [\'user\' => [\'key\' => \'michael\'], \'\' => [\'domain\' => \'example.com\']])');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_BEFORE rule when the given prop represents a date (string) before the rule's time
    public function testReturnsTrueForPROPBEFORERuleWhenTheGivenPropRepresentsADateStringBeforeTheRuleSTime(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => '2024-11-01T00:00:00Z']]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_BEFORE rule when the given prop represents a date (number) before the rule's time
    public function testReturnsTrueForPROPBEFORERuleWhenTheGivenPropRepresentsADateNumberBeforeTheRuleSTime(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 1730419200000]]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_BEFORE rule when the given prop represents a date (number) exactly matching rule's time
    public function testReturnsFalseForPROPBEFORERuleWhenTheGivenPropRepresentsADateNumberExactlyMatchingRuleSTime(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 1733011200000]]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_BEFORE rule when the given prop represents a date (number) AFTER the rule's time
    public function testReturnsFalseForPROPBEFORERuleWhenTheGivenPropRepresentsADateNumberAFTERTheRuleSTime(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => '2025-01-01T00:00:00Z']]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_BEFORE rule when the given prop won't parse as a date
    public function testReturnsFalseForPROPBEFORERuleWhenTheGivenPropWonTParseAsADate(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 'not a date']]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_BEFORE rule using current-time relative to 2050-01-01
    public function testReturnsFalseForPROPBEFORERuleUsingCurrentTimeRelativeTo20500101(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.before.current-time');
        self::assertSame(true, $actual, '$client->featureIsOn(\'feature-flag.before.current-time\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_AFTER rule when the given prop represents a date (string) after the rule's time
    public function testReturnsTrueForPROPAFTERRuleWhenTheGivenPropRepresentsADateStringAfterTheRuleSTime(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => '2025-01-01T00:00:00Z']]);
        $actual = $scope->featureIsOn('feature-flag.after');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.after\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_AFTER rule when the given prop represents a date (number) after the rule's time
    public function testReturnsTrueForPROPAFTERRuleWhenTheGivenPropRepresentsADateNumberAfterTheRuleSTime(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 1735689600000]]);
        $actual = $scope->featureIsOn('feature-flag.after');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.after\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_AFTER rule when the given prop represents a date (number) exactly matching rule's time
    public function testReturnsFalseForPROPAFTERRuleWhenTheGivenPropRepresentsADateNumberExactlyMatchingRuleSTime(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 1733011200000]]);
        $actual = $scope->featureIsOn('feature-flag.after');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.after\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_BEFORE rule when the given prop represents a date (number) BEFORE the rule's time
    public function testReturnsFalseForPROPBEFORERuleWhenTheGivenPropRepresentsADateNumberBEFORETheRuleSTime(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => '2024-01-01T00:00:00Z']]);
        $actual = $scope->featureIsOn('feature-flag.after');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.after\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_AFTER rule when the given prop won't parse as a date
    public function testReturnsFalseForPROPAFTERRuleWhenTheGivenPropWonTParseAsADate(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 'not a date']]);
        $actual = $scope->featureIsOn('feature-flag.after');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.after\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_AFTER rule using current-time relative to 2025-01-01
    public function testReturnsFalseForPROPAFTERRuleUsingCurrentTimeRelativeTo20250101(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.after.current-time');
        self::assertSame(true, $actual, '$client->featureIsOn(\'feature-flag.after.current-time\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_LESS_THAN rule when the given prop is less than the rule's value
    public function testReturnsTrueForPROPLESSTHANRuleWhenTheGivenPropIsLessThanTheRuleSValue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 20]]);
        $actual = $scope->featureIsOn('feature-flag.less-than');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.less-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_LESS_THAN rule when the given prop is less than the rule's value (float)
    public function testReturnsTrueForPROPLESSTHANRuleWhenTheGivenPropIsLessThanTheRuleSValueFloat(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 20.5]]);
        $actual = $scope->featureIsOn('feature-flag.less-than');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.less-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_LESS_THAN rule when the given prop is equal to rule's value
    public function testReturnsFalseForPROPLESSTHANRuleWhenTheGivenPropIsEqualToRuleSValue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 30]]);
        $actual = $scope->featureIsOn('feature-flag.less-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.less-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_LESS_THAN rule when the given prop a string
    public function testReturnsFalseForPROPLESSTHANRuleWhenTheGivenPropAString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => '20']]);
        $actual = $scope->featureIsOn('feature-flag.less-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.less-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_LESS_THAN_OR_EQUAL rule when the given prop is less than the rule's value
    public function testReturnsTrueForPROPLESSTHANOREQUALRuleWhenTheGivenPropIsLessThanTheRuleSValue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 20]]);
        $actual = $scope->featureIsOn('feature-flag.less-than-or-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.less-than-or-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_LESS_THAN_OR_EQUAL rule when the given prop is less than the rule's value (float)
    public function testReturnsTrueForPROPLESSTHANOREQUALRuleWhenTheGivenPropIsLessThanTheRuleSValueFloat(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 20.5]]);
        $actual = $scope->featureIsOn('feature-flag.less-than-or-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.less-than-or-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_LESS_THAN_OR_EQUAL rule when the given prop is equal to rule's value
    public function testReturnsFalseForPROPLESSTHANOREQUALRuleWhenTheGivenPropIsEqualToRuleSValue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 30]]);
        $actual = $scope->featureIsOn('feature-flag.less-than-or-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.less-than-or-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_LESS_THAN_OR_EQUAL rule when the given prop a string
    public function testReturnsFalseForPROPLESSTHANOREQUALRuleWhenTheGivenPropAString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => '20']]);
        $actual = $scope->featureIsOn('feature-flag.less-than-or-equal');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.less-than-or-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_GREATER_THAN rule when the given prop is greater than the rule's value
    public function testReturnsTrueForPROPGREATERTHANRuleWhenTheGivenPropIsGreaterThanTheRuleSValue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 100]]);
        $actual = $scope->featureIsOn('feature-flag.greater-than');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.greater-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_GREATER_THAN rule when the given prop is greater than the rule's value (float)
    public function testReturnsTrueForPROPGREATERTHANRuleWhenTheGivenPropIsGreaterThanTheRuleSValueFloat(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 30.5]]);
        $actual = $scope->featureIsOn('feature-flag.greater-than');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.greater-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_GREATER_THAN rule when the given prop is greater than the rule's float value (float)
    public function testReturnsTrueForPROPGREATERTHANRuleWhenTheGivenPropIsGreaterThanTheRuleSFloatValueFloat(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 32.7]]);
        $actual = $scope->featureIsOn('feature-flag.greater-than.double');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.greater-than.double\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_GREATER_THAN rule when the given prop is greater than the rule's float value (integer)
    public function testReturnsTrueForPROPGREATERTHANRuleWhenTheGivenPropIsGreaterThanTheRuleSFloatValueInteger(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 32]]);
        $actual = $scope->featureIsOn('feature-flag.greater-than.double');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.greater-than.double\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_GREATER_THAN rule when the given prop is equal to rule's value
    public function testReturnsFalseForPROPGREATERTHANRuleWhenTheGivenPropIsEqualToRuleSValue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 30]]);
        $actual = $scope->featureIsOn('feature-flag.greater-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.greater-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_GREATER_THAN rule when the given prop a string
    public function testReturnsFalseForPROPGREATERTHANRuleWhenTheGivenPropAString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => '100']]);
        $actual = $scope->featureIsOn('feature-flag.greater-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.greater-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_GREATER_THAN_OR_EQUAL rule when the given prop is greater than the rule's value
    public function testReturnsTrueForPROPGREATERTHANOREQUALRuleWhenTheGivenPropIsGreaterThanTheRuleSValue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 30]]);
        $actual = $scope->featureIsOn('feature-flag.greater-than-or-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.greater-than-or-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_GREATER_THAN_OR_EQUAL rule when the given prop is greater than the rule's value (float)
    public function testReturnsTrueForPROPGREATERTHANOREQUALRuleWhenTheGivenPropIsGreaterThanTheRuleSValueFloat(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 30.5]]);
        $actual = $scope->featureIsOn('feature-flag.greater-than-or-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.greater-than-or-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_GREATER_THAN_OR_EQUAL rule when the given prop is equal to rule's value
    public function testReturnsTrueForPROPGREATERTHANOREQUALRuleWhenTheGivenPropIsEqualToRuleSValue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => 30]]);
        $actual = $scope->featureIsOn('feature-flag.greater-than-or-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.greater-than-or-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_GREATER_THAN_OR_EQUAL rule when the given prop a string
    public function testReturnsFalseForPROPGREATERTHANOREQUALRuleWhenTheGivenPropAString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => '100']]);
        $actual = $scope->featureIsOn('feature-flag.greater-than-or-equal');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.greater-than-or-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_MATCHES rule when the given prop matches the regex
    public function testReturnsTrueForPROPMATCHESRuleWhenTheGivenPropMatchesTheRegex(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 'aaaaaab']]);
        $actual = $scope->featureIsOn('feature-flag.matches');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.matches\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_MATCHES rule when the given prop does not match the regex
    public function testReturnsFalseForPROPMATCHESRuleWhenTheGivenPropDoesNotMatchTheRegex(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 'aa']]);
        $actual = $scope->featureIsOn('feature-flag.matches');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.matches\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_DOES_NOT_MATCH rule when the given prop does not match the regex
    public function testReturnsTrueForPROPDOESNOTMATCHRuleWhenTheGivenPropDoesNotMatchTheRegex(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 'b']]);
        $actual = $scope->featureIsOn('feature-flag.does-not-match');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.does-not-match\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_DOES_NOT_MATCH rule when the given prop matches the regex
    public function testReturnsFalseForPROPDOESNOTMATCHRuleWhenTheGivenPropMatchesTheRegex(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 'aabb']]);
        $actual = $scope->featureIsOn('feature-flag.does-not-match');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.does-not-match\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_MATCHES when the regex matches part of the prop (unanchored search)
    public function testReturnsTrueForPROPMATCHESWhenTheRegexMatchesPartOfThePropUnanchoredSearch(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 'xaab']]);
        $actual = $scope->featureIsOn('feature-flag.matches');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.matches\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_DOES_NOT_MATCH when the regex matches part of the prop (unanchored search)
    public function testReturnsFalseForPROPDOESNOTMATCHWhenTheRegexMatchesPartOfThePropUnanchoredSearch(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 'xaab']]);
        $actual = $scope->featureIsOn('feature-flag.does-not-match');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.does-not-match\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_MATCHES with an anchored regex when the whole prop matches
    public function testReturnsTrueForPROPMATCHESWithAnAnchoredRegexWhenTheWholePropMatches(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => '123']]);
        $actual = $scope->featureIsOn('feature-flag.matches.anchored');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.matches.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_MATCHES with an anchored regex when the prop is too long
    public function testReturnsFalseForPROPMATCHESWithAnAnchoredRegexWhenThePropIsTooLong(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => '1234']]);
        $actual = $scope->featureIsOn('feature-flag.matches.anchored');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.matches.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_MATCHES with an anchored regex when the prop has a non-matching character
    public function testReturnsFalseForPROPMATCHESWithAnAnchoredRegexWhenThePropHasANonMatchingCharacter(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => '12a']]);
        $actual = $scope->featureIsOn('feature-flag.matches.anchored');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.matches.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_MATCHES when the prop is not a string
    public function testReturnsFalseForPROPMATCHESWhenThePropIsNotAString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 123]]);
        $actual = $scope->featureIsOn('feature-flag.matches.anchored');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.matches.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_MATCHES when the prop is missing
    public function testReturnsFalseForPROPMATCHESWhenThePropIsMissing(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'michael']]);
        $actual = $scope->featureIsOn('feature-flag.matches.anchored');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.matches.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_DOES_NOT_MATCH with an anchored regex when the prop is too long
    public function testReturnsTrueForPROPDOESNOTMATCHWithAnAnchoredRegexWhenThePropIsTooLong(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => '1234']]);
        $actual = $scope->featureIsOn('feature-flag.does-not-match.anchored');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.does-not-match.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_DOES_NOT_MATCH with an anchored regex when the prop has a non-matching character
    public function testReturnsTrueForPROPDOESNOTMATCHWithAnAnchoredRegexWhenThePropHasANonMatchingCharacter(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => '12a']]);
        $actual = $scope->featureIsOn('feature-flag.does-not-match.anchored');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.does-not-match.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_DOES_NOT_MATCH with an anchored regex when the whole prop matches
    public function testReturnsFalseForPROPDOESNOTMATCHWithAnAnchoredRegexWhenTheWholePropMatches(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => '123']]);
        $actual = $scope->featureIsOn('feature-flag.does-not-match.anchored');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.does-not-match.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_DOES_NOT_MATCH when the prop is not a string
    public function testReturnsFalseForPROPDOESNOTMATCHWhenThePropIsNotAString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 123]]);
        $actual = $scope->featureIsOn('feature-flag.does-not-match.anchored');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.does-not-match.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_DOES_NOT_MATCH when the prop is missing
    public function testReturnsFalseForPROPDOESNOTMATCHWhenThePropIsMissing(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'michael']]);
        $actual = $scope->featureIsOn('feature-flag.does-not-match.anchored');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.does-not-match.anchored\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_MATCHES when the stored regex is invalid
    public function testReturnsFalseForPROPMATCHESWhenTheStoredRegexIsInvalid(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => '(']]);
        $actual = $scope->featureIsOn('feature-flag.matches.invalid-pattern');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.matches.invalid-pattern\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_DOES_NOT_MATCH when the stored regex is invalid
    public function testReturnsFalseForPROPDOESNOTMATCHWhenTheStoredRegexIsInvalid(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 'abc']]);
        $actual = $scope->featureIsOn('feature-flag.does-not-match.invalid-pattern');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.does-not-match.invalid-pattern\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_SEG when the segment's PROP_DOES_NOT_MATCH criterion holds
    public function testReturnsTrueForINSEGWhenTheSegmentSPROPDOESNOTMATCHCriterionHolds(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => 'abc']]);
        $actual = $scope->featureIsOn('feature-flag.in-segment.does-not-match');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-segment.does-not-match\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IN_SEG when the segment's PROP_DOES_NOT_MATCH regex matches
    public function testReturnsFalseForINSEGWhenTheSegmentSPROPDOESNOTMATCHRegexMatches(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['code' => '123']]);
        $actual = $scope->featureIsOn('feature-flag.in-segment.does-not-match');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.in-segment.does-not-match\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IN_SEG when the segment's PROP_DOES_NOT_MATCH prop is missing
    public function testReturnsFalseForINSEGWhenTheSegmentSPROPDOESNOTMATCHPropIsMissing(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['key' => 'michael']]);
        $actual = $scope->featureIsOn('feature-flag.in-segment.does-not-match');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.in-segment.does-not-match\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IS_PRESENT rule when the given prop is a non-empty string
    public function testReturnsTrueForISPRESENTRuleWhenTheGivenPropIsANonEmptyString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['id' => 'abc']]);
        $actual = $scope->featureIsOn('feature-flag.is-present');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IS_PRESENT rule when the given prop is an empty string
    public function testReturnsTrueForISPRESENTRuleWhenTheGivenPropIsAnEmptyString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['id' => '']]);
        $actual = $scope->featureIsOn('feature-flag.is-present');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IS_PRESENT rule when the given prop is the integer zero
    public function testReturnsTrueForISPRESENTRuleWhenTheGivenPropIsTheIntegerZero(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['id' => 0]]);
        $actual = $scope->featureIsOn('feature-flag.is-present');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IS_PRESENT rule when the given prop is boolean false
    public function testReturnsTrueForISPRESENTRuleWhenTheGivenPropIsBooleanFalse(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['id' => false]]);
        $actual = $scope->featureIsOn('feature-flag.is-present');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IS_PRESENT rule when the given prop is null
    public function testReturnsFalseForISPRESENTRuleWhenTheGivenPropIsNull(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['id' => null]]);
        $actual = $scope->featureIsOn('feature-flag.is-present');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.is-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IS_PRESENT rule when the given prop key is missing from the context
    public function testReturnsFalseForISPRESENTRuleWhenTheGivenPropKeyIsMissingFromTheContext(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['name' => 'bob']]);
        $actual = $scope->featureIsOn('feature-flag.is-present');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.is-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IS_PRESENT rule when no contexts are provided at all
    public function testReturnsFalseForISPRESENTRuleWhenNoContextsAreProvidedAtAll(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('feature-flag.is-present');
        self::assertSame(false, $actual, '$client->featureIsOn(\'feature-flag.is-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IS_NOT_PRESENT rule when the given prop is a non-empty string
    public function testReturnsFalseForISNOTPRESENTRuleWhenTheGivenPropIsANonEmptyString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['id' => 'abc']]);
        $actual = $scope->featureIsOn('feature-flag.is-not-present');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.is-not-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IS_NOT_PRESENT rule when the given prop is null
    public function testReturnsTrueForISNOTPRESENTRuleWhenTheGivenPropIsNull(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['id' => null]]);
        $actual = $scope->featureIsOn('feature-flag.is-not-present');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-not-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IS_NOT_PRESENT rule when the given prop key is missing from the context
    public function testReturnsTrueForISNOTPRESENTRuleWhenTheGivenPropKeyIsMissingFromTheContext(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['name' => 'bob']]);
        $actual = $scope->featureIsOn('feature-flag.is-not-present');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-not-present\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IS_PRESENT rule on a nested path when the nested prop is set
    public function testReturnsTrueForISPRESENTRuleOnANestedPathWhenTheNestedPropIsSet(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['organization' => ['domain' => 'example.com']]);
        $actual = $scope->featureIsOn('feature-flag.is-present-nested');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-present-nested\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IS_PRESENT rule on a nested path when the nested key is missing but the parent context exists
    public function testReturnsFalseForISPRESENTRuleOnANestedPathWhenTheNestedKeyIsMissingButTheParentContextExists(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['organization' => ['name' => 'Acme Inc']]);
        $actual = $scope->featureIsOn('feature-flag.is-present-nested');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.is-present-nested\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IS_PRESENT rule on a nested path when the parent context is entirely absent
    public function testReturnsFalseForISPRESENTRuleOnANestedPathWhenTheParentContextIsEntirelyAbsent(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['id' => 'abc']]);
        $actual = $scope->featureIsOn('feature-flag.is-present-nested');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.is-present-nested\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_SEMVER_EQUAL rule when the given prop equals the version
    public function testReturnsTrueForPROPSEMVEREQUALRuleWhenTheGivenPropEqualsTheVersion(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0.0']]);
        $actual = $scope->featureIsOn('feature-flag.semver-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.semver-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_SEMVER_EQUAL rule when the given prop does not equal the version
    public function testReturnsFalseForPROPSEMVEREQUALRuleWhenTheGivenPropDoesNotEqualTheVersion(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0.1']]);
        $actual = $scope->featureIsOn('feature-flag.semver-equal');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.semver-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_SEMVER_EQUAL rule when the given prop is an abbreviated major.minor version
    public function testReturnsTrueForPROPSEMVEREQUALRuleWhenTheGivenPropIsAnAbbreviatedMajorMinorVersion(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0']]);
        $actual = $scope->featureIsOn('feature-flag.semver-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.semver-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_SEMVER_LESS_THAN rule when the given prop is less than 2.0.0
    public function testReturnsTrueForPROPSEMVERLESSTHANRuleWhenTheGivenPropIsLessThan200(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '1.5.1']]);
        $actual = $scope->featureIsOn('feature-flag.semver-less-than');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.semver-less-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_SEMVER_LESS_THAN rule when the given prop equals the version
    public function testReturnsFalseForPROPSEMVERLESSTHANRuleWhenTheGivenPropEqualsTheVersion(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0.0']]);
        $actual = $scope->featureIsOn('feature-flag.semver-less-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.semver-less-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_SEMVER_LESS_THAN rule when the given prop is greater than the version
    public function testReturnsFalseForPROPSEMVERLESSTHANRuleWhenTheGivenPropIsGreaterThanTheVersion(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.2.1']]);
        $actual = $scope->featureIsOn('feature-flag.semver-less-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.semver-less-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_SEMVER_GREATER_THAN rule when the given prop is greater than 2.0.0
    public function testReturnsTrueForPROPSEMVERGREATERTHANRuleWhenTheGivenPropIsGreaterThan200(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.5.1']]);
        $actual = $scope->featureIsOn('feature-flag.semver-greater-than');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.semver-greater-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_SEMVER_GREATER_THAN rule when the given prop equals the version
    public function testReturnsFalseForPROPSEMVERGREATERTHANRuleWhenTheGivenPropEqualsTheVersion(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0.0']]);
        $actual = $scope->featureIsOn('feature-flag.semver-greater-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.semver-greater-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_SEMVER_EQUAL rule when the given prop is less than the version
    public function testReturnsFalseForPROPSEMVEREQUALRuleWhenTheGivenPropIsLessThanTheVersion(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '0.0.5']]);
        $actual = $scope->featureIsOn('feature-flag.semver-greater-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.semver-greater-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_IS_ONE_OF ["true"] when the context value is boolean true
    public function testReturnsTrueForPROPISONEOFTrueWhenTheContextValueIsBooleanTrue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['beta' => true]]);
        $actual = $scope->featureIsOn('feature-flag.is-one-of.bool');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-one-of.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_IS_ONE_OF ["true"] when the context value is boolean false
    public function testReturnsFalseForPROPISONEOFTrueWhenTheContextValueIsBooleanFalse(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['beta' => false]]);
        $actual = $scope->featureIsOn('feature-flag.is-one-of.bool');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.is-one-of.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_IS_ONE_OF ["true"] when the context value is the string "true"
    public function testReturnsTrueForPROPISONEOFTrueWhenTheContextValueIsTheStringTrue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['beta' => 'true']]);
        $actual = $scope->featureIsOn('feature-flag.is-one-of.bool');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-one-of.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_IS_NOT_ONE_OF ["true"] when the context value is boolean true
    public function testReturnsFalseForPROPISNOTONEOFTrueWhenTheContextValueIsBooleanTrue(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['beta' => true]]);
        $actual = $scope->featureIsOn('feature-flag.is-not-one-of.bool');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.is-not-one-of.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_IS_ONE_OF number strings when the context value is the integer 1
    public function testReturnsTrueForPROPISONEOFNumberStringsWhenTheContextValueIsTheInteger1(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 1]]);
        $actual = $scope->featureIsOn('feature-flag.is-one-of.number');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-one-of.number\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_IS_ONE_OF number strings when the context value is the number 1.5
    public function testReturnsTrueForPROPISONEOFNumberStringsWhenTheContextValueIsTheNumber15(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 1.5]]);
        $actual = $scope->featureIsOn('feature-flag.is-one-of.number');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-one-of.number\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_IS_ONE_OF number strings when the context value is the integer 1234567
    public function testReturnsTrueForPROPISONEOFNumberStringsWhenTheContextValueIsTheInteger1234567(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 1234567]]);
        $actual = $scope->featureIsOn('feature-flag.is-one-of.number');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.is-one-of.number\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_IS_ONE_OF number strings when the context value is the integer 2
    public function testReturnsFalseForPROPISONEOFNumberStringsWhenTheContextValueIsTheInteger2(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 2]]);
        $actual = $scope->featureIsOn('feature-flag.is-one-of.number');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.is-one-of.number\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_ENDS_WITH_ONE_OF ["3"] when the context value is the integer 123
    public function testReturnsTrueForPROPENDSWITHONEOF3WhenTheContextValueIsTheInteger123(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 123]]);
        $actual = $scope->featureIsOn('feature-flag.ends-with-one-of.number');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.ends-with-one-of.number\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_ENDS_WITH_ONE_OF ["3"] when the context value is the integer 124
    public function testReturnsFalseForPROPENDSWITHONEOF3WhenTheContextValueIsTheInteger124(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 124]]);
        $actual = $scope->featureIsOn('feature-flag.ends-with-one-of.number');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.ends-with-one-of.number\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_INT_RANGE [0, 10) when the context value is the start bound 0
    public function testReturnsTrueForININTRANGE010WhenTheContextValueIsTheStartBound0(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 0]]);
        $actual = $scope->featureIsOn('feature-flag.in-int-range');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-int-range\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_INT_RANGE [0, 10) when the context value is 9
    public function testReturnsTrueForININTRANGE010WhenTheContextValueIs9(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 9]]);
        $actual = $scope->featureIsOn('feature-flag.in-int-range');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-int-range\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IN_INT_RANGE [0, 10) when the context value is the end bound 10
    public function testReturnsFalseForININTRANGE010WhenTheContextValueIsTheEndBound10(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 10]]);
        $actual = $scope->featureIsOn('feature-flag.in-int-range');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.in-int-range\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for IN_INT_RANGE [0, 10) when the context value is -1
    public function testReturnsFalseForININTRANGE010WhenTheContextValueIs1(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => -1]]);
        $actual = $scope->featureIsOn('feature-flag.in-int-range');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.in-int-range\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_INT_RANGE with no end when the context value is 5000000000
    public function testReturnsTrueForININTRANGEWithNoEndWhenTheContextValueIs5000000000(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => 5000000000]]);
        $actual = $scope->featureIsOn('feature-flag.in-int-range.open-end');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-int-range.open-end\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for IN_INT_RANGE with no start when the context value is -5
    public function testReturnsTrueForININTRANGEWithNoStartWhenTheContextValueIs5(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['n' => -5]]);
        $actual = $scope->featureIsOn('feature-flag.in-int-range.open-start');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.in-int-range.open-start\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_SEMVER_EQUAL 2.0.0 when the given prop is the prerelease 2.0.0-beta.1
    public function testReturnsFalseForPROPSEMVEREQUAL200WhenTheGivenPropIsThePrerelease200Beta1(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0.0-beta.1']]);
        $actual = $scope->featureIsOn('feature-flag.semver-equal');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.semver-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_SEMVER_LESS_THAN 2.0.0 when the given prop is the prerelease 2.0.0-beta.1
    public function testReturnsTrueForPROPSEMVERLESSTHAN200WhenTheGivenPropIsThePrerelease200Beta1(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0.0-beta.1']]);
        $actual = $scope->featureIsOn('feature-flag.semver-less-than');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.semver-less-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_SEMVER_GREATER_THAN 2.0.0 when the given prop is the prerelease 2.0.0-beta.1
    public function testReturnsFalseForPROPSEMVERGREATERTHAN200WhenTheGivenPropIsThePrerelease200Beta1(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0.0-beta.1']]);
        $actual = $scope->featureIsOn('feature-flag.semver-greater-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.semver-greater-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_SEMVER_EQUAL 2.0.0 when the given prop differs only by build metadata
    public function testReturnsTrueForPROPSEMVEREQUAL200WhenTheGivenPropDiffersOnlyByBuildMetadata(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0.0+build.5']]);
        $actual = $scope->featureIsOn('feature-flag.semver-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.semver-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_SEMVER_LESS_THAN 2.0.0-beta when the given prop is the prerelease 2.0.0-alpha
    public function testReturnsTrueForPROPSEMVERLESSTHAN200BetaWhenTheGivenPropIsThePrerelease200Alpha(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2.0.0-alpha']]);
        $actual = $scope->featureIsOn('feature-flag.semver-less-than.prerelease');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.semver-less-than.prerelease\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_SEMVER_EQUAL 2.0.0 when the given prop is the abbreviated major version 2
    public function testReturnsTrueForPROPSEMVEREQUAL200WhenTheGivenPropIsTheAbbreviatedMajorVersion2(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => '2']]);
        $actual = $scope->featureIsOn('feature-flag.semver-equal');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.semver-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_SEMVER_EQUAL 2.0.0 when the given prop has a v prefix
    public function testReturnsFalseForPROPSEMVEREQUAL200WhenTheGivenPropHasAVPrefix(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['app' => ['version' => 'v2.0.0']]);
        $actual = $scope->featureIsOn('feature-flag.semver-equal');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.semver-equal\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_BEFORE when the given prop is a date-only string
    public function testReturnsFalseForPROPBEFOREWhenTheGivenPropIsADateOnlyString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => '2024-11-01']]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_BEFORE when the given prop is an RFC3339 string without an offset
    public function testReturnsFalseForPROPBEFOREWhenTheGivenPropIsAnRFC3339StringWithoutAnOffset(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => '2024-11-01T00:00:00']]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_BEFORE when the given prop is a free-form date string
    public function testReturnsFalseForPROPBEFOREWhenTheGivenPropIsAFreeFormDateString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 'Nov 1 2024']]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_BEFORE when the given prop is an RFC3339 string with a numeric offset
    public function testReturnsTrueForPROPBEFOREWhenTheGivenPropIsAnRFC3339StringWithANumericOffset(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => '2024-11-01T02:00:00+02:00']]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_BEFORE when the given prop is an all-digit epoch-ms string
    public function testReturnsTrueForPROPBEFOREWhenTheGivenPropIsAnAllDigitEpochMsString(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => '1730419200000']]);
        $actual = $scope->featureIsOn('feature-flag.before');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.before\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_BEFORE an RFC3339 criterion when the given prop is an earlier epoch-ms number
    public function testReturnsTrueForPROPBEFOREAnRFC3339CriterionWhenTheGivenPropIsAnEarlierEpochMsNumber(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 1730419200000]]);
        $actual = $scope->featureIsOn('feature-flag.before.rfc3339-criterion');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.before.rfc3339-criterion\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_BEFORE an RFC3339 criterion when the given prop is a later RFC3339 string
    public function testReturnsFalseForPROPBEFOREAnRFC3339CriterionWhenTheGivenPropIsALaterRFC3339String(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => '2025-01-01T00:00:00Z']]);
        $actual = $scope->featureIsOn('feature-flag.before.rfc3339-criterion');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.before.rfc3339-criterion\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_AFTER an all-digit criterion "999" when the given prop is 500
    public function testReturnsFalseForPROPAFTERAnAllDigitCriterion999WhenTheGivenPropIs500(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 500]]);
        $actual = $scope->featureIsOn('feature-flag.after.numeric-string-criterion');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.after.numeric-string-criterion\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns true for PROP_AFTER an all-digit criterion "999" when the given prop is 1000
    public function testReturnsTrueForPROPAFTERAnAllDigitCriterion999WhenTheGivenPropIs1000(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['creation_date' => 1000]]);
        $actual = $scope->featureIsOn('feature-flag.after.numeric-string-criterion');
        self::assertSame(true, $actual, '$scope->featureIsOn(\'feature-flag.after.numeric-string-criterion\')');
        $this->acknowledgeExpectedWarnings();
    }

    // returns false for PROP_GREATER_THAN 30 when the given prop is a numeric string above the threshold
    public function testReturnsFalseForPROPGREATERTHAN30WhenTheGivenPropIsANumericStringAboveTheThreshold(): void
    {
        $client = $this->buildClient();
        $scope = $client->withContext(['user' => ['age' => '35']]);
        $actual = $scope->featureIsOn('feature-flag.greater-than');
        self::assertSame(false, $actual, '$scope->featureIsOn(\'feature-flag.greater-than\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on stored bool true returns true
    public function testEnabledOnStoredBoolTrueReturnsTrue(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.bool');
        self::assertSame(true, $actual, '$client->featureIsOn(\'getter.contract.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on env-var-provided bool "true" returns true
    public function testEnabledOnEnvVarProvidedBoolTrueReturnsTrue(): void
    {
        $this->setEnv(['QUONFIG_ITD_GETTER_BOOL' => 'true']);
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.provided.bool');
        self::assertSame(true, $actual, '$client->featureIsOn(\'getter.contract.provided.bool\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on stored string returns false
    public function testEnabledOnStoredStringReturnsFalse(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.string');
        self::assertSame(false, $actual, '$client->featureIsOn(\'getter.contract.string\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on stored int returns false
    public function testEnabledOnStoredIntReturnsFalse(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.int');
        self::assertSame(false, $actual, '$client->featureIsOn(\'getter.contract.int\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on stored double returns false
    public function testEnabledOnStoredDoubleReturnsFalse(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.double');
        self::assertSame(false, $actual, '$client->featureIsOn(\'getter.contract.double\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on stored string_list returns false
    public function testEnabledOnStoredStringListReturnsFalse(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.string_list');
        self::assertSame(false, $actual, '$client->featureIsOn(\'getter.contract.string_list\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on stored json returns false
    public function testEnabledOnStoredJsonReturnsFalse(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.json');
        self::assertSame(false, $actual, '$client->featureIsOn(\'getter.contract.json\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on stored duration returns false
    public function testEnabledOnStoredDurationReturnsFalse(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.duration');
        self::assertSame(false, $actual, '$client->featureIsOn(\'getter.contract.duration\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on stored string "true" returns false
    public function testEnabledOnStoredStringTrueReturnsFalse(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.string.true');
        self::assertSame(false, $actual, '$client->featureIsOn(\'getter.contract.string.true\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on stored malformed int "twelve" returns false
    public function testEnabledOnStoredMalformedIntTwelveReturnsFalse(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.int.malformed');
        self::assertSame(false, $actual, '$client->featureIsOn(\'getter.contract.int.malformed\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on a missing bool env var returns false
    public function testEnabledOnAMissingBoolEnvVarReturnsFalse(): void
    {
        $client = $this->buildClient();
        $actual = $client->featureIsOn('getter.contract.provided.bool.missing');
        self::assertSame(false, $actual, '$client->featureIsOn(\'getter.contract.provided.bool.missing\')');
        $this->acknowledgeExpectedWarnings();
    }

    // enabled on a decryption failure returns false
    public function testEnabledOnADecryptionFailureReturnsFalse(): void
    {
        $this->setEnv(['QUONFIG_KEYSET' => self::qf1TestKeyset('QUONFIG_KEYSET/1'), 'QUONFIG_KEYSETX' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST/1'), 'QUONFIG_KEYSET_TEST_PROD' => self::qf1TestKeyset('QUONFIG_KEYSET_TEST_PROD/new', 'QUONFIG_KEYSET_TEST_PROD/old')]);
        $client = $this->buildClient();
        $actual = $client->featureIsOn('qf1.secret.key.not.held');
        self::assertSame(false, $actual, '$client->featureIsOn(\'qf1.secret.key.not.held\')');
        $this->acknowledgeExpectedWarnings();
    }
}
