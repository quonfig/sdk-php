<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Client;
use Quonfig\Exception\DecryptionError;
use Quonfig\Exception\EnvVarParseError;
use Quonfig\Exception\InitializationError;
use Quonfig\Exception\InitializationTimeoutError;
use Quonfig\Exception\InvalidEnvironmentError;
use Quonfig\Exception\InvalidSdkKeyError;
use Quonfig\Exception\MissingDefaultError;
use Quonfig\Exception\MissingEnvironmentError;
use Quonfig\Exception\MissingEnvVarError;
use Quonfig\Exception\QuonfigException;
use Quonfig\Exception\TypeMismatchError;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\HttpStub;

/**
 * The public surface after the cross-SDK parity review
 * (project/plans/2026-12-16-new-sdk-parity-review.md, N1 and P4-P14): names
 * and options copied from sdk-node and sdk-ruby.
 */
final class ParitySurfaceTest extends TestCase
{
    private string $dir;

    private CapturingLogger $logger;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        $this->logger = new CapturingLogger();
        $this->dir = sys_get_temp_dir() . '/quonfig-parity-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/feature-flags', 0o777, true);
        file_put_contents($this->dir . '/quonfig.json', '{"environments":["Production"]}');
        file_put_contents($this->dir . '/feature-flags/on.json', json_encode([
            'key' => 'on', 'type' => 'feature_flag', 'valueType' => 'bool',
            'default' => ['rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'bool', 'value' => true]]]],
        ], JSON_THROW_ON_ERROR));
        foreach (['QUONFIG_BACKEND_SDK_KEY', 'QUONFIG_DIR'] as $var) {
            $this->savedEnv[$var] = getenv($var);
            putenv($var);
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/feature-flags/*') ?: []);
        rmdir($this->dir . '/feature-flags');
        unlink($this->dir . '/quonfig.json');
        rmdir($this->dir);
        foreach ($this->savedEnv as $var => $value) {
            putenv($value === false ? $var : "{$var}={$value}");
        }
    }

    /** @param array<string, mixed> $options */
    private function client(array $options = []): Client
    {
        return new Client($options + [
            'datadir' => $this->dir,
            'environment' => 'Production',
            'logger' => $this->logger,
            'collectEvaluationSummaries' => false,
            'contextUploadMode' => 'none',
        ]);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function removedOptions(): iterable
    {
        yield 'N1 storePath' => ['storePath', '/tmp'];
        yield 'P4 lockWait' => ['lockWait', 1000];
        yield 'P5 staleWarnAfter' => ['staleWarnAfter', 600_000];
        yield 'P6 telemetry' => ['telemetry', false];
        yield 'P7 dataDir' => ['dataDir', '/tmp'];
    }

    #[DataProvider('removedOptions')]
    public function testRemovedOptionsAreUnknown(string $name, mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("unknown Quonfig option(s): {$name}");
        $this->client([$name => $value]);
    }

    public function testDatadirSelectsDatadirMode(): void
    {
        self::assertTrue($this->client()->getBool('on'));
    }

    public function testNoSdkKeyAndNoDatadirIsAnInvalidSdkKeyError(): void
    {
        try {
            new Client(['logger' => $this->logger]);
            self::fail('new Client() with no sdkKey and no datadir must throw');
        } catch (InvalidSdkKeyError $e) {
            self::assertInstanceOf(QuonfigException::class, $e);
            self::assertStringContainsString('QUONFIG_BACKEND_SDK_KEY', $e->getMessage());
            self::assertStringContainsString('datadir', $e->getMessage());
        }
    }

    /**
     * `'sdkKey' => getenv('QUONFIG_BACKEND_SDK_KEY')` is the idiomatic PHP
     * spelling, and getenv() returns false for an unset variable. That must
     * read as "not set", not as a bad option type.
     */
    public function testAnUnsetGetenvSdkKeyIsAnInvalidSdkKeyError(): void
    {
        $this->expectException(InvalidSdkKeyError::class);
        new Client(['sdkKey' => getenv('QUONFIG_BACKEND_SDK_KEY'), 'logger' => $this->logger]);
    }

    public function testAnUnsetGetenvSdkKeyIsFineInDatadirMode(): void
    {
        self::assertTrue($this->client(['sdkKey' => getenv('QUONFIG_BACKEND_SDK_KEY')])->getBool('on'));
    }

    public function testANonStringSdkKeyIsStillRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sdkKey must be a string');
        $this->client(['sdkKey' => 123]);
    }

    public function testIsEnabled(): void
    {
        $client = $this->client();
        self::assertTrue($client->isEnabled('on'));
        self::assertTrue($client->withContext(['user' => ['key' => 'u1']])->isEnabled('on'));
        self::assertFalse(method_exists($client, 'featureIsOn'), 'featureIsOn is renamed isEnabled (P8)');
    }

    public function testIsEnabledLogsOneWarnPerMissingKey(): void
    {
        $client = $this->client();
        self::assertFalse($client->isEnabled('missing'));
        self::assertFalse($client->isEnabled('missing'));
        self::assertFalse($client->isEnabled('other-missing'));
        $warns = array_values(array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === LogLevel::WARNING));
        self::assertCount(2, $warns);
        self::assertStringContainsString('"missing"', $warns[0]['message']);
        self::assertStringContainsString('"other-missing"', $warns[1]['message']);
    }

    public function testIsReady(): void
    {
        $client = $this->client();
        self::assertTrue($client->isReady());
        self::assertFalse(method_exists($client, 'ready'), 'ready() is renamed isReady() (P9)');
    }

    public function testShouldLogPathIsFoldedIntoShouldLog(): void
    {
        self::assertFalse(method_exists($this->client(), 'shouldLogPath'), 'one shouldLog(configKey:|loggerPath:) (P10)');
    }

    /** @return iterable<string, array{string}> */
    public static function durationOptions(): iterable
    {
        yield 'initTimeout' => ['initTimeout'];
        yield 'snapshotTtl' => ['snapshotTtl'];
    }

    #[DataProvider('durationOptions')]
    public function testDurationOptionsAreIntegerMilliseconds(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("{$name} must be an integer number of milliseconds");
        $this->client([$name => 1.5]);
    }

    public function testNoTelemetryIsSentWhenBothKindsAreOff(): void
    {
        $sink = HttpStub::always(200, '{}');
        $client = $this->client(['sdkKey' => 'k', 'telemetryUrl' => $sink->url()]);
        $client->getBool('on', ['user' => ['key' => 'u1']]);
        $client->close();
        $requests = $sink->requests();
        $sink->stop();
        self::assertSame([], $requests);
    }

    public function testTelemetryIsSentWithOnlySummariesOn(): void
    {
        $sink = HttpStub::always(200, '{}');
        $client = $this->client(['sdkKey' => 'k', 'telemetryUrl' => $sink->url(), 'collectEvaluationSummaries' => true]);
        $client->getBool('on', ['user' => ['key' => 'u1']]);
        $client->close();
        $requests = $sink->requests();
        $sink->stop();
        self::assertNotSame([], $requests);
    }

    /** @return iterable<string, array{class-string}> */
    public static function errorClasses(): iterable
    {
        foreach ([
            MissingDefaultError::class, TypeMismatchError::class, EnvVarParseError::class, MissingEnvVarError::class,
            DecryptionError::class, InitializationError::class, InitializationTimeoutError::class,
            InvalidSdkKeyError::class, MissingEnvironmentError::class, InvalidEnvironmentError::class,
        ] as $class) {
            yield $class => [$class];
        }
    }

    /** @param class-string $class */
    #[DataProvider('errorClasses')]
    public function testErrorClassesUseRubysNames(string $class): void
    {
        self::assertTrue(is_subclass_of($class, QuonfigException::class), "{$class} extends QuonfigException");
    }

    public function testInitializationTimeoutErrorIsAnInitializationErrorWithReasonTimeout(): void
    {
        $e = new InitializationTimeoutError('slow');
        self::assertInstanceOf(InitializationError::class, $e);
        self::assertSame('timeout', $e->reason);
        self::assertSame('unauthorized', (new InitializationError('no', 'unauthorized'))->reason);
    }
}
