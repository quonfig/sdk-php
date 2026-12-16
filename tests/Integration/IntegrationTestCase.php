<?php

declare(strict_types=1);

namespace Quonfig\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Client;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\HttpStub;
use Quonfig\Tests\Support\Itd;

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
 * Delivery-mode helpers (initFailureClient, startDeliveryServer) stand up
 * local `php -S` servers (tests/Support/HttpStub.php). Every delivery client
 * gets its own storePath, so no snapshot or failure record leaks between
 * cases. Telemetry helpers (startTelemetryClient, assertTelemetryPost) land
 * with the telemetry suites; see the excluded files in phpunit.xml.dist.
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
        // Delivery mode with an environment pin: the SDK key decides the
        // environment, so the pin is ignored with a WARN (sdk-go NewClient).
        '/^\[quonfig\] environment ".*" was set but the client is in delivery \(SDK-key\) mode/',
        // A single explicit API URL has no secondary to fail over to.
        '/^\[quonfig\] explicit apiUrls disables automatic failover to the secondary/',
    ];

    /** The SDK key of every delivery client the harness builds. */
    private const TEST_SDK_KEY = 'qfg-itd-test-sdk-key';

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

    /** @var list<HttpStub> */
    private array $stubs = [];

    private ?string $storePath = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new CapturingLogger();
        $this->anyLogs = false;
        $this->setEnv(self::FIXTURE_ENV);
    }

    protected function tearDown(): void
    {
        foreach ($this->stubs as $stub) {
            $stub->stop();
        }
        $this->stubs = [];
        if ($this->storePath !== null) {
            foreach (glob($this->storePath . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($this->storePath);
            $this->storePath = null;
        }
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
     * `new Client($options)` plus only test isolation: the capturing logger,
     * a per-test storePath, and telemetry off unless $options sets it.
     *
     * @param array<string, mixed> $options
     */
    protected function newClient(array $options): Client
    {
        return new Client(array_merge([
            'logger' => $this->logger,
            'telemetry' => false,
            'storePath' => $this->storePath(),
        ], $options));
    }

    /**
     * Build a delivery client whose init is expected to struggle, and time
     * the constructor, which is the init call (plan D9).
     *
     * @param list<string> $apiUrls     verbatim legs; with $apiStatuses, '' for each local leg
     * @param list<int>    $apiStatuses one local leg per entry answering that status; 0 = $apiUrls[$i]
     * @param array<string, mixed> $options
     *
     * @return array{?Client, ?\Throwable, float}
     */
    protected function initFailureClient(?string $onInitFailure, array $apiUrls, array $apiStatuses, ?string $apiBody, int $initTimeoutMs, array $options = []): array
    {
        $legs = $apiUrls;
        if ($apiStatuses !== []) {
            $legs = [];
            foreach ($apiStatuses as $i => $status) {
                if ($status === 0) {
                    $legs[] = $apiUrls[$i];
                    continue;
                }
                $stub = HttpStub::always($status, $apiBody ?? '');
                $this->stubs[] = $stub;
                $legs[] = $stub->url();
            }
        }
        $opts = ['sdkKey' => self::TEST_SDK_KEY, 'apiUrls' => $legs, 'initTimeout' => $initTimeoutMs];
        if ($onInitFailure !== null) {
            $opts['onInitFailure'] = $onInitFailure;
        }
        $start = hrtime(true);
        try {
            $client = $this->newClient(array_merge($opts, $options));
            $err = null;
        } catch (\Throwable $e) {
            $client = null;
            $err = $e;
        }

        return [$client, $err, (hrtime(true) - $start) / 1e6];
    }

    /**
     * A local server answering /api/v2/configs with $envelopeJson and an
     * ETag. Returns its base URL.
     */
    protected function startDeliveryServer(string $envelopeJson): string
    {
        $stub = HttpStub::always(200, $envelopeJson, '"' . hash('sha256', $envelopeJson) . '"');
        $this->stubs[] = $stub;

        return $stub->url();
    }

    /** This test's own snapshot store directory. */
    protected function storePath(): string
    {
        if ($this->storePath === null) {
            $this->storePath = sys_get_temp_dir() . '/quonfig-itd-store-' . bin2hex(random_bytes(6));
            mkdir($this->storePath, 0o700, true);
        }

        return $this->storePath;
    }

    /** Absolute path of integration-test-data/data/integration-tests. */
    protected function dataDir(): string
    {
        return Itd::path('data/integration-tests');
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
