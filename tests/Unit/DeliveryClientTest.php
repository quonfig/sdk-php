<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Client;
use Quonfig\Exception\InitializationError;
use Quonfig\Exception\QuonfigException;
use Quonfig\Internal\Store\FileStore;
use Quonfig\Internal\Store\Stores;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\HttpStub;

/** Client in delivery (SDK-key) mode, on local `php -S` legs. */
final class DeliveryClientTest extends TestCase
{
    private string $storeDir;

    private CapturingLogger $logger;

    /** @var list<HttpStub> */
    private array $stubs = [];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        $this->storeDir = sys_get_temp_dir() . '/quonfig-client-test-' . bin2hex(random_bytes(6));
        Stores::useDirForTests($this->storeDir);
        $this->logger = new CapturingLogger();
        foreach (['QUONFIG_DIR', 'QUONFIG_ENVIRONMENT', 'QUONFIG_BACKEND_SDK_KEY', 'QUONFIG_DOMAIN'] as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        Stores::useDirForTests(null);
        foreach ($this->stubs as $s) {
            $s->stop();
        }
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        foreach (glob($this->storeDir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        @rmdir($this->storeDir);
    }

    public static function envelope(int $generation, string $value): string
    {
        return json_encode([
            'meta' => ['version' => "v{$generation}", 'environment' => 'production', 'generation' => $generation],
            'configs' => [[
                'id' => '1', 'key' => 'greeting', 'type' => 'config', 'valueType' => 'string', 'sendToClientSdk' => false,
                'default' => ['rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'string', 'value' => $value]]]],
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /** @param list<array<string, mixed>> $responses */
    private function stub(array $responses): HttpStub
    {
        $s = HttpStub::start($responses);
        $this->stubs[] = $s;

        return $s;
    }

    /** @param array<string, mixed> $options */
    private function client(array $options): Client
    {
        return new Client($options + ['sdkKey' => 'test-key', 'logger' => $this->logger, 'collectEvaluationSummaries' => false, 'contextUploadMode' => 'none']);
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_map(static fn(array $r): string => $r['message'], array_filter(
            $this->logger->records,
            static fn(array $r): bool => \in_array($r['level'], [LogLevel::WARNING, LogLevel::ERROR], true),
        )));
    }

    public function testServesDeliveredConfigAndSharesTheSnapshot(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::envelope(3, 'hello'), 'etag' => '"g3"']]);
        $s = $this->stub([['status' => 500]]);

        $client = $this->client(['apiUrls' => [$p->url(), $s->url()]]);

        self::assertSame('hello', $client->getString('greeting'));
        self::assertTrue($client->isReady());
        self::assertSame(3, $client->heldGeneration());
        self::assertSame('primary', $client->resolvedFrom());
        self::assertSame(1, $client->configInstallCount());
        self::assertSame('connected', $client->connectionState());
        self::assertInstanceOf(\DateTimeImmutable::class, $client->lastSuccessfulRefresh());
        self::assertSame([], $this->warnings());

        // The next "request" on this host reads the store: no fetch.
        $again = $this->client(['apiUrls' => [$p->url(), $s->url()]]);
        self::assertSame('hello', $again->getString('greeting'));
        self::assertCount(1, $p->requests());
        self::assertCount(0, $s->requests());
    }

    public function testWithoutAStorePathApcuSharesTheSnapshot(): void
    {
        if (!\Quonfig\Internal\Store\ApcuStore::available()) {
            self::markTestSkipped('ext-apcu with apc.enable_cli=1 is not loaded (CI loads it)');
        }
        $p = $this->stub([['status' => 200, 'body' => self::envelope(3, 'hello')]]);
        $options = ['sdkKey' => 'apcu-key-' . bin2hex(random_bytes(4)), 'apiUrls' => [$p->url(), $p->url()], 'logger' => $this->logger, 'collectEvaluationSummaries' => false, 'contextUploadMode' => 'none'];

        self::assertSame('hello', (new Client($options))->getString('greeting'));
        self::assertSame('hello', (new Client($options))->getString('greeting'));

        self::assertCount(1, $p->requests());
    }

    public function testRefreshInstallsANewerGeneration(): void
    {
        $p = $this->stub([
            ['status' => 200, 'body' => self::envelope(3, 'hello')],
            ['status' => 200, 'body' => self::envelope(4, 'bonjour')],
        ]);
        $client = $this->client(['apiUrls' => [$p->url(), $p->url()]]);
        self::assertSame('hello', $client->getString('greeting'));

        $client->refresh();

        self::assertSame('bonjour', $client->getString('greeting'));
        self::assertSame(4, $client->heldGeneration());
        self::assertSame(2, $client->configInstallCount());
    }

    public function testAnEnvironmentPinIsIgnoredWithAWarnInDeliveryMode(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::envelope(1, 'x')]]);

        $this->client(['apiUrls' => [$p->url(), $p->url()], 'environment' => 'staging']);

        self::assertCount(1, $this->warnings());
        self::assertStringContainsString('environment "staging" was set but the client is in delivery (SDK-key) mode', $this->warnings()[0]);
    }

    public function testASingleApiUrlWarnsThatFailoverIsOff(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::envelope(1, 'x')]]);

        $this->client(['apiUrls' => [$p->url()]]);

        self::assertStringContainsString('explicit apiUrls disables automatic failover', $this->warnings()[0] ?? '');
    }

    public function testQuonfigDomainDerivesTheDeliveryUrls(): void
    {
        putenv('QUONFIG_DOMAIN=quonfig.invalid');
        try {
            $this->client(['initTimeout' => 0]);
            self::fail('expected InitializationError');
        } catch (InitializationError $e) {
            self::assertStringContainsString('primary=primary.quonfig.invalid', $e->getMessage());
            self::assertStringContainsString('secondary=secondary.quonfig.invalid', $e->getMessage());
        }
    }

    public function testContinueGivesANotReadyClient(): void
    {
        $client = $this->client(['apiUrls' => ['http://127.0.0.1:1', 'http://127.0.0.1:2'], 'initTimeout' => 0, 'onInitFailure' => 'continue']);

        self::assertFalse($client->isReady());
        self::assertSame('initializing', $client->connectionState());
        self::assertSame('', $client->resolvedFrom());
        self::assertNull($client->lastSuccessfulRefresh());
        self::assertSame([], $client->keys());
        self::assertSame('d', $client->getString('greeting', null, 'd'));
    }

    public function testOnInitFailureIsValidated(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('onInitFailure');
        $this->client(['apiUrls' => ['http://127.0.0.1:1'], 'onInitFailure' => 'explode']);
    }

    public function testNeitherASdkKeyNorADataDirFailsClearly(): void
    {
        $this->expectException(QuonfigException::class);
        $this->expectExceptionMessage('sdkKey');
        new Client(['logger' => $this->logger]);
    }

    public function testAStaleSnapshotIsRefreshedAfterTheResponse(): void
    {
        $p = $this->stub([
            ['status' => 200, 'body' => self::envelope(3, 'hello')],
            ['status' => 200, 'body' => self::envelope(4, 'bonjour')],
        ]);
        $urls = [$p->url(), $p->url()];
        // A child PHP process stands in for one request: snapshotTtl 0 makes
        // its snapshot stale at once, so it refreshes at shutdown.
        $script = \sprintf(
            'require %s; Quonfig\Internal\Store\Stores::useDirForTests(%s); $c = new Quonfig\Client(["sdkKey" => "test-key", "apiUrls" => %s, "snapshotTtl" => 0, "collectEvaluationSummaries" => false, "contextUploadMode" => "none"]); echo $c->getString("greeting");',
            var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            var_export($this->storeDir, true),
            var_export($urls, true),
        );
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1');

        self::assertSame('hello', $out, 'the request was served before the refresh');
        self::assertCount(2, $p->requests(), 'the second fetch ran at shutdown');
        $record = (new FileStore($this->storeDir, Stores::id('test-key', $urls)))->load();
        self::assertSame(4, $record?->generation);
    }

    public function testAStoreThatCannotBeWrittenDoesNotFetchOnEveryRequest(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::envelope(3, 'hello')]]);
        $urls = [$p->url(), $p->url()];
        $key = 'unwritable-' . bin2hex(random_bytes(4));
        $id = Stores::id($key, $urls);
        mkdir($this->storeDir, 0o700, true);
        mkdir($this->storeDir . '/' . $id . '.snapshot'); // the rename into place fails

        try {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame('hello', $this->client(['sdkKey' => $key, 'apiUrls' => $urls])->getString('greeting'));
            }

            self::assertCount(1, $p->requests(), 'later requests read the fallback store');
            $errors = array_values(array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === LogLevel::ERROR));
            self::assertCount(1, $errors);
            self::assertStringContainsString('could not write the snapshot store', $errors[0]['message']);
        } finally {
            rmdir($this->storeDir . '/' . $id . '.snapshot');
            $fallback = Stores::tempFileStore(sys_get_temp_dir(), $id);
            @unlink($fallback->path());
            @unlink($fallback->dir . '/' . $id . '.lock');
            if (\function_exists('apcu_delete')) {
                apcu_delete('quonfig:v1:' . $id . ':snapshot');
            }
        }
    }

    public function testConfigurationWarningsAreLoggedOnceNotOnEveryRequest(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::envelope(1, 'x')]]);
        $options = ['apiUrls' => [$p->url()], 'environment' => 'staging', 'initTimeout' => 5000, 'onInitFailure' => 'raise'];

        $this->client($options);
        $first = $this->warnings();
        $this->client($options);
        $this->client($options);

        self::assertCount(4, $first, 'environment pin, single apiUrl, initTimeout <= hedge abort, deprecated alias');
        self::assertSame($first, $this->warnings(), 'a request that finds a snapshot logs none of them again');
    }

    public function testThePostResponseRefreshReleasesTheSessionFirst(): void
    {
        $p = $this->stub([
            ['status' => 200, 'body' => self::envelope(3, 'hello')],
            ['status' => 500],
            ['status' => 500],
        ]);
        $urls = [$p->url(), $p->url()];
        // The child's session handler and logger both print, so the output
        // shows whether the session was written and unlocked before the
        // refresh (which fails here, so it logs a WARN).
        $script = \sprintf(
            <<<'PHP'
                require %s;
                final class H implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface {
                    public function open($p, $n): bool { return true; }
                    public function create_sid(): string { return 'sid'; }
                    public function validateId($id): bool { return true; }
                    public function updateTimestamp($id, $d): bool { return true; }
                    public function close(): bool { echo "[session-closed]"; return true; }
                    public function read($id): string { return ''; }
                    public function write($id, $d): bool { return true; }
                    public function destroy($id): bool { return true; }
                    public function gc($m): int|false { return 0; }
                }
                final class L extends Psr\Log\AbstractLogger {
                    public function log($level, $message, array $context = []): void { if ($level !== 'debug') { echo "[{$level}]"; } }
                }
                // false: like the default files handler, the session closes at
                // module shutdown, after every shutdown function.
                session_set_save_handler(new H(), false);
                ini_set('session.use_cookies', '0');
                session_start();
                Quonfig\Internal\Store\Stores::useDirForTests(%s);
                $c = new Quonfig\Client(["sdkKey" => "test-key", "apiUrls" => %s, "snapshotTtl" => 0, "collectEvaluationSummaries" => false, "contextUploadMode" => "none", "logger" => new L()]);
                echo $c->getString("greeting");
                PHP,
            var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            var_export($this->storeDir, true),
            var_export($urls, true),
        );
        $file = $this->storeDir . '-child.php';
        file_put_contents($file, "<?php\n" . $script);
        try {
            $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
        } finally {
            unlink($file);
        }

        self::assertCount(3, $p->requests(), 'the refresh ran at shutdown');
        self::assertSame('hello[session-closed][warning]', $out);
    }
}
