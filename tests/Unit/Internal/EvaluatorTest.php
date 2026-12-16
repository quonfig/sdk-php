<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Envelope\Config;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Evaluator\ContextSet;
use Quonfig\Internal\Evaluator\Evaluator;
use Quonfig\Internal\Evaluator\Operators;
use Quonfig\Tests\Support\CapturingLogger;

final class EvaluatorTest extends TestCase
{
    /** @param list<array<string, mixed>> $configs */
    private static function configs(array $configs): array
    {
        return iterator_to_array(ConfigEnvelope::fromJson(json_encode(['configs' => $configs, 'meta' => ['version' => 'v']], JSON_THROW_ON_ERROR), new CapturingLogger())->configs->getIterator());
    }

    private static function flag(string $key, array $criteria, bool $then = true, string $type = 'feature_flag'): array
    {
        return [
            'id' => $key, 'key' => $key, 'type' => $type, 'valueType' => 'bool',
            'default' => ['rules' => [
                ['criteria' => $criteria, 'value' => ['type' => 'bool', 'value' => $then]],
                ['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'bool', 'value' => !$then]],
            ]],
        ];
    }

    private static function on(array $configs, string $key, array $context = []): bool
    {
        $match = (new Evaluator($configs))->evaluate($configs[$key], ContextSet::from($context));

        return $match?->value->value === true;
    }

    public function testTheHashFractionDividesByMaxUint32(): void
    {
        // murmur3_32("hello", seed 0) = 0x248bfa47; sdk-go divides by
        // math.MaxUint32, not 2^32 (evalcore/hashing.go).
        self::assertSame(0x248BFA47 / 4294967295, Evaluator::hashZeroToOne('hello'));
        self::assertNotSame(0x248BFA47 / 4294967296, Evaluator::hashZeroToOne('hello'));
    }

    public function testCurrentTimeAliasesAreNowInMillis(): void
    {
        foreach (['quonfig.current-time', 'prefab.current-time', 'reforge.current-time'] as $prop) {
            $configs = self::configs([
                self::flag('past', [['propertyName' => $prop, 'operator' => 'PROP_AFTER', 'valueToMatch' => ['type' => 'string', 'value' => '2020-01-01T00:00:00Z']]]),
                self::flag('future', [['propertyName' => $prop, 'operator' => 'PROP_BEFORE', 'valueToMatch' => ['type' => 'int', 'value' => 4102444800000]]]),
            ]);
            self::assertTrue(self::on($configs, 'past'), $prop);
            self::assertTrue(self::on($configs, 'future'), $prop);
        }
    }

    public function testASegmentCycleStopsInsteadOfRecursingForever(): void
    {
        $configs = self::configs([
            self::flag('seg-a', [['operator' => 'IN_SEG', 'valueToMatch' => ['type' => 'string', 'value' => 'seg-b']]], true, 'segment'),
            self::flag('seg-b', [['operator' => 'IN_SEG', 'valueToMatch' => ['type' => 'string', 'value' => 'seg-a']]], true, 'segment'),
            self::flag('f', [['operator' => 'IN_SEG', 'valueToMatch' => ['type' => 'string', 'value' => 'seg-a']]]),
            self::flag('g', [['operator' => 'NOT_IN_SEG', 'valueToMatch' => ['type' => 'string', 'value' => 'missing-seg']]]),
        ]);

        self::assertFalse(self::on($configs, 'f'));
        self::assertTrue(self::on($configs, 'g'));
    }

    public function testAnInvalidRegexMakesBothOperatorsFalse(): void
    {
        $configs = self::configs([
            self::flag('m', [['propertyName' => 'user.email', 'operator' => 'PROP_MATCHES', 'valueToMatch' => ['type' => 'string', 'value' => '(bad']]]),
            self::flag('n', [['propertyName' => 'user.email', 'operator' => 'PROP_DOES_NOT_MATCH', 'valueToMatch' => ['type' => 'string', 'value' => '(bad']]]),
            self::flag('num', [['propertyName' => 'user.age', 'operator' => 'PROP_DOES_NOT_MATCH', 'valueToMatch' => ['type' => 'string', 'value' => 'x']]]),
        ]);
        $ctx = ['user' => ['email' => 'a@b.c', 'age' => 3]];

        self::assertFalse(self::on($configs, 'm', $ctx));
        self::assertFalse(self::on($configs, 'n', $ctx));
        self::assertFalse(self::on($configs, 'num', $ctx), 'a non-string value makes PROP_DOES_NOT_MATCH false too');
    }

    public function testStringOperatorsCompareWholeFloatsAsDigits(): void
    {
        $configs = self::configs([
            self::flag('f', [['propertyName' => 'user.id', 'operator' => 'PROP_IS_ONE_OF', 'valueToMatch' => ['type' => 'string_list', 'value' => ['1234567']]]]),
            self::flag('b', [['propertyName' => 'user.admin', 'operator' => 'PROP_IS_ONE_OF', 'valueToMatch' => ['type' => 'string_list', 'value' => ['true']]]]),
        ]);

        self::assertTrue(self::on($configs, 'f', ['user' => ['id' => 1234567.0]]));
        self::assertTrue(self::on($configs, 'b', ['user' => ['admin' => true]]));
    }

    public function testNumericAndRangeAndSemverOperators(): void
    {
        $configs = self::configs([
            self::flag('range', [['propertyName' => 'user.age', 'operator' => 'IN_INT_RANGE', 'valueToMatch' => ['type' => 'int_range', 'value' => ['start' => 18, 'end' => 65]]]]),
            self::flag('gt', [['propertyName' => 'user.age', 'operator' => 'PROP_GREATER_THAN', 'valueToMatch' => ['type' => 'double', 'value' => 20.5]]]),
            self::flag('semver', [['propertyName' => 'app.version', 'operator' => 'PROP_SEMVER_LESS_THAN', 'valueToMatch' => ['type' => 'string', 'value' => '2.0.0']]]),
        ]);

        self::assertTrue(self::on($configs, 'range', ['user' => ['age' => 18]]));
        self::assertFalse(self::on($configs, 'range', ['user' => ['age' => 65]]));
        self::assertTrue(self::on($configs, 'range', ['user' => ['age' => '30']]), 'IN_INT_RANGE parses a numeric string, as Go ToFloat64 does');
        self::assertTrue(self::on($configs, 'gt', ['user' => ['age' => 21]]));
        self::assertFalse(self::on($configs, 'gt', ['user' => ['age' => '21']]), 'a string is not a number for the comparison operators');
        self::assertTrue(self::on($configs, 'semver', ['app' => ['version' => '2.0.0-rc.1']]));
        self::assertTrue(self::on($configs, 'semver', ['app' => ['version' => '1.9']]));
    }

    public function testTheEnvironmentRowWinsAndSegmentsUseDefaultRulesOnly(): void
    {
        $cfg = Config::decodeWorkspaceDocument(json_decode(json_encode([
            'key' => 'k', 'type' => 'config', 'valueType' => 'string',
            'default' => ['rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'string', 'value' => 'default']]]],
            'environments' => [['id' => 'Production', 'rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'string', 'value' => 'prod']]]]],
        ], JSON_THROW_ON_ERROR)), 'Production', false);

        self::assertSame('prod', (new Evaluator(['k' => $cfg]))->evaluate($cfg, ContextSet::empty())?->value->value);
    }

    public function testAWeightedSplitWithAMissingHashPropertyHashesTheEmptyString(): void
    {
        $configs = self::configs([[
            'id' => 'w', 'key' => 'w', 'type' => 'feature_flag', 'valueType' => 'string',
            'default' => ['rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'weighted_values', 'value' => [
                'hashByPropertyName' => 'user.key',
                'weightedValues' => [
                    ['weight' => 1, 'value' => ['type' => 'string', 'value' => 'a']],
                    ['weight' => 1, 'value' => ['type' => 'string', 'value' => 'b']],
                ],
            ]]]]],
        ]]);
        $match = (new Evaluator($configs))->evaluate($configs['w'], ContextSet::empty());

        self::assertNotNull($match);
        self::assertTrue($match->isWeighted);
        self::assertSame('user.key', $match->missingHashProperty);
        $expected = Evaluator::hashZeroToOne('w') * 2 <= 1 ? 'a' : 'b';
        self::assertSame($expected, $match->value->value);
    }

    public function testDatesParseLikeGoTimeRfc3339(): void
    {
        // Answers from go1.26 time.Parse(time.RFC3339, s).UnixMilli().
        self::assertNull(Operators::dateToMillis('2024-01-01t00:00:00z'));
        self::assertNull(Operators::dateToMillis('2024-01-01T00:00:00.5z'));
        self::assertNull(Operators::dateToMillis('2024-01-01T00:00:00.Z'));
        self::assertSame(1704067200123, Operators::dateToMillis('2024-01-01T00:00:00.1234567891Z'));
        self::assertSame(1704067200500, Operators::dateToMillis('2024-01-01T00:00:00,5Z'));
        self::assertSame(1704067200123, Operators::dateToMillis('2024-01-01T00:00:00,123456Z'));
        self::assertSame(1704083400999, Operators::dateToMillis('2024-01-01T10:00:00.999+05:30'));
        self::assertSame(1704067200000, Operators::dateToMillis('2024-01-01T00:00:00Z'));
    }
}
