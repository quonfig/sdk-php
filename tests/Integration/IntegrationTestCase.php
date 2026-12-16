<?php

declare(strict_types=1);

namespace Quonfig\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Client;
use Quonfig\Tests\Support\CapturingLogger;

/**
 * Base class of the generated integration tests in this directory
 * (generator: integration-test-data/generators/src/targets/php.ts, whose
 * header documents this contract). A port of sdk-ruby's
 * test/integration/test_helpers.rb.
 *
 * Every generated case drives the PUBLIC Quonfig\Client the way a customer
 * does. Nothing here resolves a config, maps an exception or merges a
 * context on the SDK's behalf: if the SDK gets it wrong, the test goes red.
 *
 * The corpus is integration-test-data/data/integration-tests, read from a
 * sibling checkout of integration-test-data (the CI layout), or from the
 * directory named by QUONFIG_ITD_DIR (the root of an integration-test-data
 * checkout) when that is set.
 *
 * Helpers for suites that later PRs add (initFailureClient,
 * startDeliveryServer, startTelemetryClient, assertTelemetryPost) land with
 * those suites; see the excluded files in phpunit.xml.dist.
 */
abstract class IntegrationTestCase extends TestCase
{
    private const ENVIRONMENT = 'Production';

    /**
     * Log lines the SDK is REQUIRED to write on paths the shared YAML
     * exercises on purpose. acknowledgeExpectedWarnings() drops them; any
     * other WARN or ERROR fails the test at tearDown.
     */
    private const EXPECTED_WARNINGS = [
        // A weighted rollout whose hash property is missing from the context
        // (qfg-9dxb.8): it hashes an empty value and warns.
        '/which is missing from context; hashing an empty value instead/',
        // A read that returned no value (missing key under onNoDefault
        // "warn", wrong type, malformed value, unset ENV_VAR, decryption
        // failure), and featureIsOn on such a key: warned once per key
        // (typed-getter contract, qfg-zvyy).
        '/^\[quonfig\] read of ".*" returned no value: /',
    ];

    /**
     * Env vars every case starts with, as in sdk-ruby's test_helpers.rb and
     * sdk-node's test/integration/setup.ts. null = unset.
     *
     * @var array<string, ?string>
     */
    private const FIXTURE_ENV = [
        'IS_A_NUMBER' => '1234',
        'NOT_A_NUMBER' => 'not_a_number',
        'MISSING_ENV_VAR' => null,
        // Start unset so the developer's shell never picks the datadir or
        // environment of a case.
        'QUONFIG_ENVIRONMENT' => null,
        'QUONFIG_DIR' => null,
        'QUONFIG_BACKEND_SDK_KEY' => null,
    ];

    protected CapturingLogger $logger;

    /** @var array<string, string|false> original values of every env var a test changed */
    private array $savedEnv = [];

    private bool $anyLogs = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new CapturingLogger();
        $this->anyLogs = false;
        $this->setEnv(self::FIXTURE_ENV);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        $this->savedEnv = [];

        $unexpected = [];
        if (!$this->anyLogs) {
            foreach ($this->logger->records as $record) {
                if (\in_array($record['level'], [LogLevel::WARNING, LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY], true)) {
                    $unexpected[] = "[{$record['level']}] {$record['message']}";
                }
            }
        }
        parent::tearDown();
        if ($unexpected !== []) {
            self::fail("unexpected SDK log lines:\n" . implode("\n", $unexpected));
        }
    }

    /**
     * A datadir client on the shared corpus (environment Production),
     * telemetry off, with $options merged over that.
     *
     * @param array<string, mixed> $options
     */
    protected function buildClient(array $options = []): Client
    {
        return new Client(array_merge([
            'dataDir' => $this->dataDir(),
            'environment' => self::ENVIRONMENT,
            'logger' => $this->logger,
            'telemetry' => false,
        ], $options));
    }

    /**
     * `new Client($options)` plus only test isolation: the capturing logger
     * and telemetry off unless $options sets it. (A per-test storePath joins
     * this when the snapshot store lands.)
     *
     * @param array<string, mixed> $options
     */
    protected function newClient(array $options): Client
    {
        return new Client(array_merge([
            'logger' => $this->logger,
            'telemetry' => false,
        ], $options));
    }

    /** Absolute path of integration-test-data/data/integration-tests. */
    protected function dataDir(): string
    {
        $override = getenv('QUONFIG_ITD_DIR');
        $root = \is_string($override) && $override !== ''
            ? $override
            : \dirname(__DIR__, 3) . '/integration-test-data';
        $dir = rtrim($root, '/') . '/data/integration-tests';
        if (!is_dir($dir)) {
            self::fail("integration-test-data corpus not found at {$dir}: check out quonfig/integration-test-data next to sdk-php, or set QUONFIG_ITD_DIR to a checkout");
        }

        return $dir;
    }

    /**
     * putenv() each var for the rest of the test (null = unset). Restored in
     * tearDown.
     *
     * @param array<string, ?string> $vars
     */
    protected function setEnv(array $vars): void
    {
        foreach ($vars as $name => $value) {
            if (!\array_key_exists($name, $this->savedEnv)) {
                $this->savedEnv[$name] = getenv($name);
            }
            putenv($value === null ? $name : "{$name}={$value}");
        }
    }

    /** Drop the allowlisted WARN lines so tearDown only trips on others. */
    protected function acknowledgeExpectedWarnings(): void
    {
        $this->logger->records = array_values(array_filter(
            $this->logger->records,
            static function (array $record): bool {
                foreach (self::EXPECTED_WARNINGS as $pattern) {
                    if (preg_match($pattern, $record['message']) === 1) {
                        return false;
                    }
                }

                return true;
            },
        ));
    }

    /** Disarm the tearDown log check (cases that log on purpose). */
    protected function allowAnyLogs(): void
    {
        $this->anyLogs = true;
    }

    /**
     * Strict recursive comparison for getJson values: scalars, null, a list
     * vs an assoc array and stdClass vs array must match exactly; int and
     * float are accepted for each other only when numerically equal (a JSON
     * number may decode either way). Never loose (==) equality.
     */
    protected function assertJsonSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        $diff = self::jsonDiff($expected, $actual, '$');
        if ($diff !== null) {
            self::fail(($message !== '' ? $message . ': ' : '') . $diff);
        }
        self::assertTrue(true);
    }

    private static function jsonDiff(mixed $expected, mixed $actual, string $path): ?string
    {
        if ((\is_int($expected) || \is_float($expected)) && (\is_int($actual) || \is_float($actual))) {
            return $expected == $actual ? null : "{$path}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
        }
        if ($expected instanceof \stdClass || $actual instanceof \stdClass) {
            if (!($expected instanceof \stdClass && $actual instanceof \stdClass)) {
                return "{$path}: expected " . get_debug_type($expected) . ', got ' . get_debug_type($actual);
            }

            return self::jsonDiff(get_object_vars($expected), get_object_vars($actual), $path);
        }
        if (\is_array($expected) && \is_array($actual)) {
            if (array_is_list($expected) !== array_is_list($actual) && $expected !== [] && $actual !== []) {
                return "{$path}: expected " . (array_is_list($expected) ? 'a list' : 'an object') . ', got ' . (array_is_list($actual) ? 'a list' : 'an object');
            }
            if (array_keys($expected) !== array_keys($actual)) {
                $e = array_keys($expected);
                $a = array_keys($actual);
                sort($e);
                sort($a);
                if ($e !== $a) {
                    return "{$path}: keys differ: expected [" . implode(', ', $e) . '], got [' . implode(', ', $a) . ']';
                }
            }
            foreach ($expected as $k => $v) {
                $d = self::jsonDiff($v, $actual[$k], "{$path}.{$k}");
                if ($d !== null) {
                    return $d;
                }
            }

            return null;
        }

        return $expected === $actual ? null : "{$path}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}
