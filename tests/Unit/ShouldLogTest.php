<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Client;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\HttpStub;

/** shouldLog / shouldLogPath, a port of sdk-go logger.go. */
final class ShouldLogTest extends TestCase
{
    private string $dir;

    private CapturingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new CapturingLogger();
        $this->dir = sys_get_temp_dir() . '/quonfig-shouldlog-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/log-levels', 0o777, true);
        mkdir($this->dir . '/configs', 0o777, true);
        file_put_contents($this->dir . '/quonfig.json', '{"environments":["Production"]}');
        $level = static fn(string $v): array => ['type' => 'log_level', 'value' => $v];
        $always = static fn(array $value): array => ['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => $value];
        // log-level.app: WARN, except DEBUG for the logger path
        // "MyApp::Auth", and ERROR for user u-quiet.
        file_put_contents($this->dir . '/log-levels/log-level.app.json', json_encode([
            'key' => 'log-level.app', 'type' => 'log_level', 'valueType' => 'log_level',
            'default' => ['rules' => [
                ['criteria' => [['propertyName' => 'quonfig-sdk-logging.key', 'operator' => 'PROP_IS_ONE_OF', 'valueToMatch' => ['type' => 'string_list', 'value' => ['MyApp::Auth']]]], 'value' => $level('DEBUG')],
                ['criteria' => [['propertyName' => 'user.key', 'operator' => 'PROP_IS_ONE_OF', 'valueToMatch' => ['type' => 'string_list', 'value' => ['u-quiet']]]], 'value' => $level('ERROR')],
                $always($level('WARN')),
            ]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->dir . '/configs/not-a-level.json', json_encode([
            'key' => 'not-a-level', 'type' => 'config', 'valueType' => 'int',
            'default' => ['rules' => [$always(['type' => 'int', 'value' => 3])]],
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        foreach (['log-levels', 'configs'] as $sub) {
            array_map('unlink', glob("{$this->dir}/{$sub}/*") ?: []);
            rmdir("{$this->dir}/{$sub}");
        }
        unlink($this->dir . '/quonfig.json');
        rmdir($this->dir);
    }

    /** @param array<string, mixed> $options */
    private function client(array $options = []): Client
    {
        return new Client($options + ['dataDir' => $this->dir, 'environment' => 'Production', 'logger' => $this->logger, 'telemetry' => false]);
    }

    /** @return iterable<array{string, bool}> */
    public static function levelsAgainstWarn(): iterable
    {
        yield ['trace', false];
        yield ['DEBUG', false];
        yield ['info', false];
        yield ['warn', true];
        yield ['Error', true];
        yield ['FATAL', true];
        // Go logLevelOrder: an unknown level orders below TRACE.
        yield ['verbose', false];
    }

    #[DataProvider('levelsAgainstWarn')]
    public function testShouldLogComparesTheDesiredLevelWithTheConfiguredOne(string $desired, bool $want): void
    {
        self::assertSame($want, $this->client()->shouldLog('log-level.app', $desired));
    }

    public function testShouldLogEvaluatesTheContext(): void
    {
        $client = $this->client();
        self::assertFalse($client->shouldLog('log-level.app', 'warn', ['user' => ['key' => 'u-quiet']]));
        self::assertTrue($client->withContext(['user' => ['key' => 'u-loud']])->shouldLog('log-level.app', 'warn'));
        self::assertFalse($client->withContext(['user' => ['key' => 'u-quiet']])->shouldLog('log-level.app', 'warn'));
    }

    public function testShouldLogIsTrueWhenTheConfigIsMissingOrNotALevel(): void
    {
        // Missing keys log everything, even under the throwing onNoDefault,
        // and never write an SDK log line.
        $client = $this->client(['onNoDefault' => 'error']);
        self::assertTrue($client->shouldLog('log-level.nope', 'trace'));
        self::assertTrue($client->shouldLog('not-a-level', 'trace'));
        self::assertSame([], $this->logger->records);
    }

    public function testShouldLogPathUsesTheLoggerKeyAndTheLoggingContext(): void
    {
        $client = $this->client(['loggerKey' => 'log-level.app']);
        self::assertTrue($client->shouldLogPath('MyApp::Auth', 'debug'));
        self::assertFalse($client->shouldLogPath('MyApp::Billing', 'debug'));
        self::assertTrue($client->shouldLogPath('MyApp::Billing', 'warn'));
        // The path is passed through verbatim, never normalized.
        self::assertFalse($client->shouldLogPath('myapp.auth', 'debug'));
    }

    public function testShouldLogPathLayersTheLoggingContextOverTheCallersContext(): void
    {
        $client = $this->client(['loggerKey' => 'log-level.app']);
        // The logger path rule comes first, so it wins over user u-quiet.
        self::assertTrue($client->shouldLogPath('MyApp::Auth', 'debug', ['user' => ['key' => 'u-quiet']]));
        self::assertFalse($client->shouldLogPath('MyApp::Billing', 'warn', ['user' => ['key' => 'u-quiet']]));
        // A caller's own quonfig-sdk-logging context is replaced.
        self::assertTrue($client->shouldLogPath('MyApp::Auth', 'debug', ['quonfig-sdk-logging' => ['key' => 'other']]));
        self::assertFalse($client->withContext(['user' => ['key' => 'u-quiet']])->shouldLogPath('MyApp::Billing', 'warn'));
    }

    public function testShouldLogPathOverridesABoundLoggingContext(): void
    {
        $client = $this->client(['loggerKey' => 'log-level.app']);
        $bound = $client->withContext(['quonfig-sdk-logging' => ['key' => 'other']]);
        self::assertTrue($bound->shouldLogPath('MyApp::Auth', 'debug'));
        self::assertFalse($bound->shouldLogPath('MyApp::Billing', 'debug'));
    }

    public function testAMalformedPerCallContextNeverThrowsOrLogs(): void
    {
        // A context type whose value is not an array is a caller bug; the
        // never-throw contract still holds: log everything, write nothing.
        $client = $this->client(['loggerKey' => 'log-level.app', 'onNoDefault' => 'error']);
        self::assertTrue($client->shouldLog('log-level.app', 'debug', ['user' => 'notarray']));
        self::assertTrue($client->shouldLogPath('MyApp::Billing', 'debug', ['user' => 'bad']));
        self::assertTrue($client->withContext(['user' => ['key' => 'u-quiet']])->shouldLog('log-level.app', 'trace', ['user' => 'bad']));
        self::assertSame([], $this->logger->records);
    }

    public function testShouldLogPathWithoutALoggerKeyIsAProgrammingError(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('loggerKey');
        $this->client()->shouldLogPath('MyApp::Auth', 'debug');
    }

    public function testLoggerKeyMustBeANonEmptyString(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('loggerKey');
        $this->client(['loggerKey' => 42]);
    }

    public function testNoWarningsOnTheHappyPath(): void
    {
        $this->client(['loggerKey' => 'log-level.app'])->shouldLogPath('MyApp::Auth', 'debug');
        self::assertSame([], array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === LogLevel::WARNING));
    }

    /**
     * shouldLogPath reports the quonfig-sdk-logging named context as an
     * example context (api-telemetry's logger capture depends on it), and a
     * log level evaluation is never counted in the evaluation summaries.
     */
    public function testShouldLogPathRecordsTheSdkLoggingExampleContext(): void
    {
        $sink = HttpStub::always(200, '{}');
        $client = $this->client(['loggerKey' => 'log-level.app', 'telemetry' => true, 'sdkKey' => 'k', 'telemetryUrl' => $sink->url()]);
        self::assertTrue($client->shouldLogPath('MyApp::Auth', 'debug', ['user' => ['key' => 'u1']]));
        $client->close();

        $contexts = [];
        $summaries = 0;
        foreach ($sink->requests() as $r) {
            foreach (json_decode($r['body'], true, 512, JSON_THROW_ON_ERROR)['events'] as $e) {
                foreach ($e['exampleContexts']['examples'] ?? [] as $ex) {
                    foreach ($ex['contextSet']['contexts'] as $c) {
                        $contexts[$c['type']] = $c['values'];
                    }
                }
                $summaries += isset($e['summaries']) ? 1 : 0;
            }
        }
        $sink->stop();
        self::assertSame(['key' => 'MyApp::Auth'], $contexts['quonfig-sdk-logging'] ?? null);
        self::assertSame(['key' => 'u1'], $contexts['user'] ?? null);
        self::assertSame(0, $summaries, 'log level evaluations are not counted');
    }
}
