<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Quonfig\Client;
use Quonfig\Doctor;
use Quonfig\Internal\Cli\Application;
use Quonfig\Internal\Store\Stores;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\HttpStub;

/**
 * `vendor/bin/quonfig refresh` and `doctor` (plan section 1, refresher
 * mode; P6 rows .3j and .3k).
 */
final class ApplicationTest extends TestCase
{
    private string $storePath;

    /** @var list<HttpStub> */
    private array $stubs = [];

    protected function setUp(): void
    {
        $this->storePath = sys_get_temp_dir() . '/quonfig-cli-' . bin2hex(random_bytes(6));
        mkdir($this->storePath, 0o700);
    }

    protected function tearDown(): void
    {
        foreach ($this->stubs as $s) {
            $s->stop();
        }
        exec('rm -rf ' . escapeshellarg($this->storePath));
    }

    private function delivery(string $value = 'from-refresh', int $status = 200): HttpStub
    {
        $body = json_encode([
            'meta' => ['version' => 'v1', 'environment' => 'production', 'generation' => 3],
            'configs' => [[
                'id' => 'id-greeting', 'key' => 'greeting', 'type' => 'config', 'valueType' => 'string', 'sendToClientSdk' => false,
                'default' => ['rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'string', 'value' => $value]]]],
            ]],
        ], JSON_THROW_ON_ERROR);

        return $this->stubs[] = HttpStub::always($status, $body, '"e3"');
    }

    /**
     * @param list<string> $argv
     *
     * @return array{int, string, string}
     */
    private function cli(array $argv, float $lockWait = 10.0): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Application($out, $err, $lockWait))->run($argv);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testRefreshWritesTheSharedSnapshotAndAHeartbeat(): void
    {
        $stub = $this->delivery();
        [$code, $out, $err] = $this->cli(['refresh', '--sdk-key=cli-key', '--api-urls=' . $stub->url(), '--store-path=' . $this->storePath, '--interval=60']);
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('generation 3', $out);
        self::assertStringNotContainsString('cli-key', $out . $err, 'the SDK key is never printed');

        // A request on this host serves the refreshed snapshot without fetching.
        $requests = \count($stub->requests());
        $client = new Client(['sdkKey' => 'cli-key', 'apiUrls' => [$stub->url()], 'storePath' => $this->storePath, 'telemetry' => false]);
        self::assertSame('from-refresh', $client->getString('greeting'));
        self::assertSame($requests, \count($stub->requests()));
    }

    public function testRefreshNeedsAStorePathOnTheCli(): void
    {
        $stub = $this->delivery();
        [$code, , $err] = $this->cli(['refresh', '--sdk-key=cli-key', '--api-urls=' . $stub->url()]);
        self::assertSame(2, $code);
        self::assertStringContainsString('--store-path', $err);
        self::assertSame([], $stub->requests(), 'nothing fetched');
    }

    public function testRefreshFailureExitsNonZero(): void
    {
        $stub = $this->delivery(status: 503);
        [$code, , $err] = $this->cli(['refresh', '--sdk-key=cli-key', '--api-urls=' . $stub->url(), '--store-path=' . $this->storePath]);
        self::assertSame(1, $code);
        self::assertStringContainsString('503', $err);
    }

    public function testRefreshThatCannotTakeTheStoreLockFailsAndKeepsTheHeartbeat(): void
    {
        $stub = $this->delivery();
        [$code] = $this->cli(['refresh', '--sdk-key=cli-key', '--api-urls=' . $stub->url(), '--store-path=' . $this->storePath]);
        self::assertSame(0, $code);
        $store = Stores::select($this->storePath, Stores::id('cli-key', [$stub->url()]), new CapturingLogger());
        $heartbeat = $store->load()?->refresherHeartbeatAt;
        self::assertNotNull($heartbeat);
        $requests = \count($stub->requests());

        // Something holds the store lock (a wedged refresh).
        self::assertTrue($store->tryLock());
        try {
            usleep(10_000);
            [$code, $out, $err] = $this->cli(['refresh', '--sdk-key=cli-key', '--api-urls=' . $stub->url(), '--store-path=' . $this->storePath], 0.2);
        } finally {
            $store->unlock();
        }
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('lock', $err);
        self::assertSame($requests, \count($stub->requests()), 'nothing was fetched');
        self::assertSame($heartbeat, $store->load()?->refresherHeartbeatAt, 'no fetch, no heartbeat: requests take refreshing back once it goes stale');
    }

    public function testRefreshNeedsAnSdkKey(): void
    {
        [$code, , $err] = $this->cli(['refresh', '--store-path=' . $this->storePath, '--sdk-key=']);
        self::assertSame(2, $code);
        self::assertStringContainsString('QUONFIG_BACKEND_SDK_KEY', $err);
    }

    public function testDoctorReportsTheSnapshotAndRefresher(): void
    {
        $stub = $this->delivery();
        $this->cli(['refresh', '--sdk-key=cli-key', '--api-urls=' . $stub->url(), '--store-path=' . $this->storePath, '--interval=30']);
        [$code, $out] = $this->cli(['doctor', '--sdk-key=cli-key', '--api-urls=' . $stub->url(), '--store-path=' . $this->storePath, '--json']);
        self::assertSame(0, $code, $out);
        $report = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        $checks = array_column($report['checks'], null, 'check');
        self::assertSame('ok', $checks['snapshot']['status']);
        self::assertStringContainsString('generation 3', $checks['snapshot']['detail']);
        self::assertSame('ok', $checks['refresher']['status']);
        self::assertSame('ok', $checks['ext-curl']['status']);
        self::assertStringNotContainsString('cli-key', $out);

        [, $text] = $this->cli(['doctor', '--sdk-key=cli-key', '--api-urls=' . $stub->url(), '--store-path=' . $this->storePath]);
        self::assertMatchesRegularExpression('/^\s*ok\s+snapshot\s+generation 3/m', $text);
    }

    public function testDoctorOnAColdStoreAndWithoutAKey(): void
    {
        $report = Doctor::report(['sdkKey' => 'cli-key', 'apiUrls' => ['https://p.example'], 'storePath' => $this->storePath]);
        $checks = array_column($report['checks'], null, 'check');
        self::assertSame('warn', $checks['snapshot']['status'], 'a cold store is not an error: the first request fetches');
        self::assertSame('info', $checks['refresher']['status'], 'no refresher: lazy mode');

        $report = Doctor::report(['sdkKey' => '', 'storePath' => $this->storePath]);
        $checks = array_column($report['checks'], null, 'check');
        self::assertSame('fail', $checks['sdk-key']['status']);
        self::assertFalse($report['ok']);
    }

    public function testUsage(): void
    {
        [$code, $out] = $this->cli(['help']);
        self::assertSame(0, $code);
        self::assertStringContainsString('refresh', $out);
        [$code, , $err] = $this->cli(['nonsense']);
        self::assertSame(2, $code);
        self::assertStringContainsString('unknown command', $err);
        [$code, , $err] = $this->cli(['refresh', '--bogus=1']);
        self::assertSame(2, $code);
        self::assertStringContainsString('--bogus', $err);
    }
}
