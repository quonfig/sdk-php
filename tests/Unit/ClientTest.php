<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Quonfig\Client;
use Quonfig\Exception\MissingDefault;
use Quonfig\Exception\QuonfigException;
use Quonfig\Exception\TypeMismatch;
use Quonfig\Tests\Support\CapturingLogger;

final class ClientTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/quonfig-client-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/configs', 0o777, true);
        file_put_contents($this->dir . '/quonfig.json', '{"environments":["Production"]}');
        $rule = static fn(string $type, mixed $v): array => ['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => $type, 'value' => $v]];
        file_put_contents($this->dir . '/configs/greeting.json', json_encode([
            'key' => 'greeting', 'type' => 'config', 'valueType' => 'string',
            'default' => ['rules' => [
                ['criteria' => [['propertyName' => 'user.lang', 'operator' => 'PROP_IS_ONE_OF', 'valueToMatch' => ['type' => 'string_list', 'value' => ['fr']]]], 'value' => ['type' => 'string', 'value' => 'bonjour']],
                $rule('string', 'hello'),
            ]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->dir . '/configs/count.json', json_encode([
            'key' => 'count', 'type' => 'config', 'valueType' => 'int', 'default' => ['rules' => [$rule('int', 3)]],
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/configs/*') ?: []);
        rmdir($this->dir . '/configs');
        unlink($this->dir . '/quonfig.json');
        rmdir($this->dir);
    }

    private function client(array $options = []): Client
    {
        return new Client($options + ['dataDir' => $this->dir, 'environment' => 'Production', 'logger' => new CapturingLogger()]);
    }

    public function testAnUnknownOptionIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('datDir');
        new Client(['datDir' => $this->dir]);
    }

    public function testWithoutADataDirThisBuildFailsClearly(): void
    {
        $saved = getenv('QUONFIG_DIR');
        putenv('QUONFIG_DIR');
        try {
            $this->expectException(QuonfigException::class);
            $this->expectExceptionMessage('dataDir');
            new Client(['sdkKey' => 'k']);
        } finally {
            if ($saved !== false) {
                putenv("QUONFIG_DIR={$saved}");
            }
        }
    }

    public function testAnExplicitNullDefaultIsADefault(): void
    {
        self::assertNull($this->client()->getString('missing', null, null));
    }

    public function testNoDefaultThrowsMissingDefaultByDefault(): void
    {
        $this->expectException(MissingDefault::class);
        $this->client()->getString('missing');
    }

    public function testATypeMismatchThrowsItsOwnClassWithNoDefault(): void
    {
        $this->expectException(TypeMismatch::class);
        $this->client()->getString('count');
    }

    public function testIntReadsAsFloat(): void
    {
        self::assertSame(3.0, $this->client()->getFloat('count'));
    }

    public function testContextLayers(): void
    {
        $client = $this->client(['globalContext' => ['user' => ['lang' => 'fr']]]);

        self::assertSame('bonjour', $client->getString('greeting'));
        $en = $client->withContext(['user' => ['lang' => 'en']]);
        self::assertSame('hello', $en->getString('greeting'));
        self::assertSame('bonjour', $en->getString('greeting', ['user' => ['lang' => 'fr']]));
        self::assertSame('bonjour', $en->withContext(['user' => ['lang' => 'fr']])->getString('greeting'));
        self::assertSame(['count', 'greeting'], $client->keys());
    }

    private function writeConfig(string $key, string $valueType, string $valueJson): void
    {
        file_put_contents($this->dir . "/configs/{$key}.json", \sprintf(
            '{"key":"%s","type":"config","valueType":"%s","default":{"rules":[{"criteria":[{"operator":"ALWAYS_TRUE"}],"value":{"type":"%s","value":%s}}]}}',
            $key,
            $valueType,
            $valueType,
            $valueJson,
        ));
    }

    public function testFeatureIsOnWithABadContextIsFalseAndDoesNotThrow(): void
    {
        $logger = new CapturingLogger();
        $client = $this->client(['onNoDefault' => 'ignore', 'logger' => $logger]);

        self::assertFalse($client->featureIsOn('count', ['user' => 'abc']));
        self::assertNotEmpty($logger->messages());
    }

    public function testEvaluateDetailsWithABadContextIsAGeneralError(): void
    {
        $details = $this->client()->evaluateDetails('count', ['user' => 'abc']);

        self::assertNull($details->value);
        self::assertSame('ERROR', $details->reason);
        self::assertSame('GENERAL', $details->errorCode);
    }

    public function testATypedReadWithABadContextReturnsTheDefault(): void
    {
        self::assertSame(7, $this->client()->getInt('count', ['user' => 'abc'], 7));
    }

    public function testATypedReadWithABadContextAndNoDefaultFollowsOnNoDefault(): void
    {
        self::assertNull($this->client(['onNoDefault' => 'ignore'])->getInt('count', ['user' => 'abc']));

        $this->expectException(QuonfigException::class);
        $this->client()->getInt('count', ['user' => 'abc']);
    }

    public function testEvaluateDetailsReportsAMalformedValueAsStored(): void
    {
        // Like sdk-node and sdk-go: a stored-form read does not check the
        // stored number; only the typed getters do.
        $this->writeConfig('bad-int', 'int', '"abc"');
        $client = $this->client();

        $details = $client->evaluateDetails('bad-int');
        self::assertSame('abc', $details->value);
        self::assertNull($details->errorCode);
        self::assertSame(9, $client->getInt('bad-int', null, 9));
    }

    public function testGetJsonKeepsAnIntegerOutsideInt64AsANumber(): void
    {
        // Go and Node decode it as a float64 / number.
        $this->writeConfig('big', 'json', '{"n":12345678901234567890}');

        self::assertSame(['n' => 1.2345678901234567e19], $this->client()->getJson('big'));
    }

    public function testGetJsonKeepsAnObjectWithListLikeKeysAnObject(): void
    {
        $this->writeConfig('obj', 'json', '{"o":{"0":"a","1":"b"},"l":["a","b"]}');

        $value = $this->client()->getJson('obj');
        self::assertIsArray($value);
        self::assertInstanceOf(\stdClass::class, $value['o']);
        self::assertSame(['a', 'b'], array_values(get_object_vars($value['o'])));
        self::assertSame(['a', 'b'], $value['l']);
    }
}
