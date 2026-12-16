<?php

declare(strict_types=1);

namespace Quonfig\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Client;
use Quonfig\Internal\Store\Stores;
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
 * gets its own snapshot store directory (Stores::useDirForTests), so no snapshot or failure record leaks between
 * cases. Telemetry helpers (startTelemetryClient, assertTelemetryPost) point
 * a datadir client's telemetry at a local sink and decode what the SDK's
 * own reporter POSTed, the way sdk-go's internal/fixtures
 * telemetry_helpers_test.go does: nothing here computes a reason, a
 * redaction, a shape or an example on the SDK's behalf.
 */
abstract class IntegrationTestCase extends TestCase
{
    private const ENVIRONMENT = 'Production';

    /** Telemetry off: neither evaluation summaries nor contexts. */
    private const TELEMETRY_OFF = ['collectEvaluationSummaries' => false, 'contextUploadMode' => 'none'];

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
        // failure), and isEnabled on such a key: warned once per key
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

    /** The SDK key a telemetry client authenticates its POSTs with. */
    private const TELEMETRY_SDK_KEY = 'itd-telemetry-key';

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

    private ?string $storeDir = null;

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
        Stores::useDirForTests(null);
        if ($this->storeDir !== null) {
            foreach (glob($this->storeDir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($this->storeDir);
            $this->storeDir = null;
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
            'datadir' => $this->dataDir(),
            'environment' => self::ENVIRONMENT,
            'logger' => $this->logger,
        ] + self::TELEMETRY_OFF, $options));
    }

    /**
     * `new Client($options)` plus only test isolation: the capturing logger,
     * a per-test snapshot store directory, and telemetry off unless $options
     * turns it on.
     *
     * @param array<string, mixed> $options
     */
    protected function newClient(array $options): Client
    {
        Stores::useDirForTests($this->storeDir());

        return new Client(array_merge(['logger' => $this->logger] + self::TELEMETRY_OFF, $options));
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

    /**
     * A buildClient() client with telemetry on, posting to a local sink
     * that answers 200. $options: globalContext, collectEvaluationSummaries,
     * contextUploadMode.
     *
     * @param array<string, mixed> $options
     *
     * @return array{Client, HttpStub}
     */
    protected function startTelemetryClient(array $options): array
    {
        $sink = HttpStub::always(200, '{}');
        $this->stubs[] = $sink;
        $client = $this->buildClient(array_merge([
            'sdkKey' => self::TELEMETRY_SDK_KEY,
            'collectEvaluationSummaries' => true,
            'contextUploadMode' => 'periodic_example',
            'telemetryUrl' => $sink->url(),
        ], $options));

        return [$client, $sink];
    }

    /**
     * Close the client (its shutdown flush POSTs the live window), then
     * compare the $aggregator projection of every event the sink received
     * with $expected (null = nothing of that kind). Every kind travels in
     * the one /api/v1/telemetry/ POST; the YAML's legacy
     * /api/v1/context-shapes endpoint names the event, not a request.
     */
    protected function assertTelemetryPost(Client $client, HttpStub $sink, string $aggregator, mixed $expected, string $endpoint, ?string $redactedPattern = null): void
    {
        self::assertContains($endpoint, ['/api/v1/telemetry', '/api/v1/context-shapes'], "unknown telemetry endpoint {$endpoint}");
        $client->close();

        $events = [];
        foreach ($sink->requests() as $request) {
            self::assertSame('POST', $request['method'], 'telemetry request method');
            self::assertSame('/api/v1/telemetry', rtrim((string) parse_url($request['uri'], PHP_URL_PATH), '/'), 'telemetry POST path');
            self::assertSame('Basic ' . base64_encode('1:' . self::TELEMETRY_SDK_KEY), $request['headers']['authorization'] ?? null, 'telemetry Authorization header');
            self::assertMatchesRegularExpression('/^php-\d+\.\d+\.\d+/', $request['headers']['x-quonfig-sdk-version'] ?? '', 'X-Quonfig-SDK-Version header');
            $payload = json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertIsString($payload['instanceHash'] ?? null, 'instanceHash');
            self::assertIsArray($payload['events'] ?? null, 'events');
            foreach ($payload['events'] as $event) {
                $events[] = $event;
            }
        }

        match ($aggregator) {
            'evaluation_summary' => $this->assertSummaryWire(self::eventsOfKind($events, 'summaries'), $expected, $redactedPattern),
            'context_shape' => $this->assertShapeWire(self::eventsOfKind($events, 'contextShapes'), $expected),
            'example_contexts' => $this->assertExampleWire(self::eventsOfKind($events, 'exampleContexts'), $expected),
            default => self::fail("unknown telemetry aggregator {$aggregator}"),
        };
    }

    /**
     * @param list<mixed> $events
     *
     * @return list<array<mixed>>
     */
    private static function eventsOfKind(array $events, string $wireKey): array
    {
        $out = [];
        foreach ($events as $event) {
            if (\is_array($event) && isset($event[$wireKey]) && \is_array($event[$wireKey])) {
                $out[] = $event[$wireKey];
            }
        }

        return $out;
    }

    /** @param list<array<mixed>> $summaries */
    private function assertSummaryWire(array $summaries, mixed $expected, ?string $redactedPattern): void
    {
        $got = [];
        foreach ($summaries as $window) {
            foreach ((array) ($window['summaries'] ?? []) as $summary) {
                foreach ((array) ($summary['counters'] ?? []) as $c) {
                    $got[] = [
                        'key' => $summary['key'] ?? null,
                        'type' => strtoupper((string) ($summary['type'] ?? '')),
                        'count' => (int) ($c['count'] ?? 0),
                        'reason' => (int) ($c['reason'] ?? 0),
                        'row' => (int) ($c['configRowIndex'] ?? 0),
                        'cond' => (int) ($c['conditionalValueIndex'] ?? 0),
                        'weighted' => (int) ($c['weightedValueIndex'] ?? 0),
                        'selected' => $c['selectedValue'] ?? null,
                    ];
                }
            }
        }
        if ($expected === null) {
            self::assertSame([], $got, 'expected no evaluation summaries');

            return;
        }
        self::assertIsArray($expected);
        $want = [];
        foreach ($expected as $row) {
            self::assertIsArray($row);
            self::assertArrayHasKey('selected_value', $row, 'evaluation_summary expected row has no selected_value');
            $sum = (array) ($row['summary'] ?? []);
            $want[] = [
                'key' => $row['key'] ?? null,
                'type' => strtoupper((string) ($row['type'] ?? '')),
                'count' => (int) ($row['count'] ?? 0),
                'reason' => (int) ($row['reason'] ?? 0),
                'row' => (int) ($sum['config_row_index'] ?? 0),
                'cond' => (int) ($sum['conditional_value_index'] ?? 0),
                'weighted' => (int) ($sum['weighted_value_index'] ?? 0),
                'selected' => $row['selected_value'],
            ];
        }
        // A redacted expectation matches a wire {"string": s} with s
        // matching the pattern; the rest of the row compares exactly.
        foreach ($want as $i => $w) {
            if ($w['selected'] !== ['redacted' => true]) {
                continue;
            }
            self::assertNotNull($redactedPattern, 'a redacted expected row needs a pattern');
            foreach ($got as $g) {
                $s = \is_array($g['selected']) && array_keys($g['selected']) === ['string'] ? $g['selected']['string'] : null;
                if (\is_string($s) && preg_match($redactedPattern, $s) === 1 && array_diff_key($g, ['selected' => 1]) === array_diff_key($w, ['selected' => 1])) {
                    $want[$i]['selected'] = $g['selected'];
                    break;
                }
            }
        }
        self::assertSame(self::sortedRows($want), self::sortedRows($got), 'evaluation summary mismatch');
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private static function sortedRows(array $rows): array
    {
        $out = array_map(static fn(array $r): string => json_encode(self::canonical($r), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $rows);
        sort($out);

        return $out;
    }

    /** JSON with object keys sorted and whole floats as ints, for comparison. */
    private static function canonical(mixed $v): mixed
    {
        if (\is_float($v) && floor($v) === $v && abs($v) < 2 ** 53) {
            return (int) $v;
        }
        if (!\is_array($v)) {
            return $v;
        }
        if (!array_is_list($v)) {
            ksort($v, SORT_STRING);
        }

        return array_map(self::canonical(...), $v);
    }

    /** @param list<array<mixed>> $shapeEvents */
    private function assertShapeWire(array $shapeEvents, mixed $expected): void
    {
        $got = [];
        foreach ($shapeEvents as $event) {
            foreach ((array) ($event['shapes'] ?? []) as $shape) {
                $name = (string) ($shape['name'] ?? '');
                self::assertArrayNotHasKey($name, $got, "context shape {$name} reported more than once");
                $got[$name] = array_map('intval', (array) ($shape['fieldTypes'] ?? []));
            }
        }
        if ($expected === null) {
            self::assertSame([], $got, 'expected no context shapes');

            return;
        }
        self::assertIsArray($expected);
        $want = [];
        foreach ($expected as $row) {
            self::assertIsArray($row);
            $want[(string) $row['name']] = array_map('intval', (array) ($row['field_types'] ?? []));
        }
        self::assertSame(self::canonical($want), self::canonical($got), 'context shape mismatch');
    }

    /** @param list<array<mixed>> $exampleEvents */
    private function assertExampleWire(array $exampleEvents, mixed $expected): void
    {
        $got = [];
        foreach ($exampleEvents as $event) {
            foreach ((array) ($event['examples'] ?? []) as $example) {
                $flat = [];
                foreach ((array) ($example['contextSet']['contexts'] ?? []) as $ctx) {
                    $flat[(string) ($ctx['type'] ?? '')] = $ctx['values'] ?? null;
                }
                $got[] = $flat;
            }
        }
        if ($expected === null) {
            self::assertSame([], $got, 'expected no example contexts');

            return;
        }
        self::assertCount(1, $got, 'expected exactly one example context');
        self::assertSame(self::canonical($expected), self::canonical($got[0]), 'example context mismatch');
    }

    /** This test's own snapshot store directory. */
    protected function storeDir(): string
    {
        if ($this->storeDir === null) {
            $this->storeDir = sys_get_temp_dir() . '/quonfig-itd-store-' . bin2hex(random_bytes(6));
            mkdir($this->storeDir, 0o700, true);
        }

        return $this->storeDir;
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
