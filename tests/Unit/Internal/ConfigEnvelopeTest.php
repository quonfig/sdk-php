<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Envelope\InvalidEnvelope;
use Quonfig\Internal\Envelope\ValueType;
use Quonfig\Internal\Envelope\WeightedValues;
use Quonfig\Tests\Support\CapturingLogger;

/** Port of sdk-go config.go decodeEnvelope/validate (qfg-9dxb.3, qfg-9dxb.6). */
final class ConfigEnvelopeTest extends TestCase
{
    private static function config(string $key, string $valueType, mixed $value, string $type = 'config'): array
    {
        return [
            'id' => 'id-' . $key,
            'key' => $key,
            'type' => $type,
            'valueType' => $valueType,
            'sendToClientSdk' => false,
            'default' => ['rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => $valueType, 'value' => $value]]]],
        ];
    }

    private static function envelope(array $configs, array $meta = ['version' => 'abc123', 'environment' => 'Production', 'generation' => 7]): string
    {
        return json_encode(['configs' => $configs, 'meta' => $meta], JSON_THROW_ON_ERROR);
    }

    public function testDecodesConfigsAndMeta(): void
    {
        $env = ConfigEnvelope::fromJson(self::envelope([self::config('a', 'string', 'hello')]), new CapturingLogger());

        self::assertSame('abc123', $env->meta->version);
        self::assertSame('Production', $env->meta->environment);
        self::assertSame(7, $env->meta->generation);
        self::assertSame(['a'], $env->configs->keys());
        $cfg = $env->configs['a'];
        self::assertSame('id-a', $cfg->id);
        self::assertSame(ValueType::String, $cfg->defaultRules[0]->value->type);
        self::assertSame('hello', $cfg->defaultRules[0]->value->value);
        self::assertSame('ALWAYS_TRUE', $cfg->defaultRules[0]->criteria[0]->operator);
        self::assertNull($cfg->environmentRules);
    }

    public function testNumbersKeepTheirDeclaredType(): void
    {
        $env = ConfigEnvelope::fromJson(self::envelope([
            self::config('i', 'int', 30),
            self::config('istr', 'int', '42'),
            self::config('d', 'double', 30),
            self::config('dstr', 'double', '2.5'),
        ]), new CapturingLogger());

        self::assertSame(30, $env->configs['i']->defaultRules[0]->value->value);
        self::assertSame(42, $env->configs['istr']->defaultRules[0]->value->value);
        self::assertSame(30.0, $env->configs['d']->defaultRules[0]->value->value);
        self::assertSame(2.5, $env->configs['dstr']->defaultRules[0]->value->value);
    }

    public function testAMalformedNumberIsKeptAsMalformedNotDropped(): void
    {
        // The typed getters report it as unable-to-coerce (qfg-zvyy).
        $env = ConfigEnvelope::fromJson(self::envelope([
            self::config('i', 'int', 'twelve'),
            self::config('d', 'double', 'abc'),
            self::config('big', 'int', '92233720368547758070'),
        ]), new CapturingLogger());

        foreach (['i', 'd', 'big'] as $key) {
            self::assertTrue($env->configs[$key]->defaultRules[0]->value->malformed, $key);
        }
    }

    public function testJsonValuesKeepEmptyObjectsDistinct(): void
    {
        $env = ConfigEnvelope::fromJson(self::envelope([self::config('j', 'json', ['o' => new \stdClass(), 'l' => []])]), new CapturingLogger());
        $value = $env->configs['j']->defaultRules[0]->value->value;

        self::assertIsArray($value);
        self::assertInstanceOf(\stdClass::class, $value['o']);
        self::assertSame([], $value['l']);
    }

    public function testWeightedValuesDecode(): void
    {
        $env = ConfigEnvelope::fromJson(self::envelope([self::config('w', 'weighted_values', [
            'hashByPropertyName' => 'user.key',
            'weightedValues' => [
                ['weight' => 1, 'value' => ['type' => 'bool', 'value' => true]],
                ['weight' => 3, 'value' => ['type' => 'bool', 'value' => false]],
            ],
        ], 'feature_flag')]), new CapturingLogger());
        $wv = $env->configs['w']->defaultRules[0]->value->value;

        self::assertInstanceOf(WeightedValues::class, $wv);
        self::assertSame('user.key', $wv->hashByPropertyName);
        self::assertSame([1, 3], array_map(static fn($e) => $e->weight, $wv->entries));
        self::assertFalse($wv->entries[1]->value->value);
    }

    public function testAnUndecodableEntryIsSkippedWithAWarnThatNeverEchoesTheValue(): void
    {
        $logger = new CapturingLogger();
        $env = ConfigEnvelope::fromJson(self::envelope([
            self::config('good', 'string', 'ok'),
            self::config('bad', 'json', 'stringified {"secret":1}'),
        ]), $logger);

        self::assertSame(['good'], $env->configs->keys());
        self::assertCount(1, $logger->records);
        self::assertStringContainsString('"bad"', $logger->records[0]['message']);
        self::assertStringNotContainsString('secret', $logger->records[0]['message']);
    }

    public function testAnEnvelopeWhoseEveryEntryFailsIsRejected(): void
    {
        $this->expectException(InvalidEnvelope::class);
        ConfigEnvelope::fromJson(self::envelope([self::config('bad', 'json', 'stringified')]), new CapturingLogger());
    }

    public function testABodyWithoutMetaVersionIsNotAnEnvelope(): void
    {
        foreach (['{}', '{"configs":[]}', '{"meta":{"version":""}}', '[]', 'null', '"x"', '<html>'] as $body) {
            try {
                ConfigEnvelope::fromJson($body, new CapturingLogger());
                self::fail("accepted {$body}");
            } catch (InvalidEnvelope) {
                self::assertTrue(true);
            }
        }
    }

    public function testAnEmptyEnvelopeWithAVersionIsValid(): void
    {
        $env = ConfigEnvelope::fromJson('{"configs":[],"meta":{"version":"v1"}}', new CapturingLogger());
        self::assertSame([], $env->configs->keys());
        self::assertSame(0, $env->meta->generation);
    }
}
