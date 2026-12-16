<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Store\StoreRecord;
use Quonfig\Internal\Store\Stores;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\FakeTransport;
use Quonfig\Tests\Support\HttpStub;

/**
 * The real request-shutdown order, in a PHP subprocess: a refresh that is
 * due runs after the response, and the failover counters it records reach
 * the telemetry sent at the end of that same shutdown.
 */
final class ShutdownOrderTest extends TestCase
{
    private string $dir;

    /** @var list<HttpStub> */
    private array $stubs = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/quonfig-shutdown-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        Stores::useDirForTests(null);
        foreach ($this->stubs as $s) {
            $s->stop();
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testFailoverCountersFromThePostResponseRefreshAreSent(): void
    {
        $envelope = static fn(int $gen, string $value): string => json_encode([
            'meta' => ['version' => 'v1', 'environment' => 'production', 'generation' => $gen],
            'configs' => [[
                'id' => 'id-k', 'key' => 'k', 'type' => 'config', 'valueType' => 'string', 'sendToClientSdk' => false,
                'default' => ['rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'string', 'value' => $value]]]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $primary = $this->stubs[] = HttpStub::always(503, 'down');
        $secondary = $this->stubs[] = HttpStub::always(200, $envelope(6, 'fresh'), '"e6"');
        $telemetry = $this->stubs[] = HttpStub::always(202);
        $urls = [$primary->url(), $secondary->url()];

        // A stale snapshot on this host: the request serves it, and the
        // refresh is due after the response.
        Stores::useDirForTests($this->dir);
        $store = Stores::select(Stores::id('shutdown-key', $urls), new CapturingLogger());
        $rec = new StoreRecord();
        $rec->envelope = FakeTransport::envelope(5, 'v1', 'k', 'stale');
        $rec->generation = 5;
        $rec->fetchedAt = $rec->lastSuccessfulRefresh = microtime(true) - 3600;
        self::assertTrue($store->tryLock());
        $store->save($rec);
        $store->unlock();

        $script = $this->dir . '/request.php';
        file_put_contents($script, '<?php
require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
Quonfig\Internal\Store\Stores::useDirForTests(' . var_export($this->dir, true) . ');
$client = new Quonfig\Client(' . var_export([
            'sdkKey' => 'shutdown-key',
            'apiUrls' => $urls,
            'telemetryUrl' => $telemetry->url(),
        ], true) . ');
echo $client->getString("k");
');
        $stderr = $this->dir . '/stderr.log';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>' . escapeshellarg($stderr), $out, $code);
        self::assertSame(0, $code, (string) file_get_contents($stderr));
        self::assertSame('stale', implode('', $out), 'the request served the held snapshot; the refresh came after');
        self::assertNotSame([], $secondary->requests(), 'the refresh ran at shutdown');

        $failover = [];
        foreach ($telemetry->requests() as $r) {
            $payload = json_decode($r['body'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($payload['events'] as $event) {
                $failover = $event['failover'] ?? $failover;
            }
        }
        self::assertSame(1, $failover['resolvedFromSecondary'] ?? null, 'the post-response refresh\'s failover counter was sent: ' . json_encode($telemetry->requests()));
    }

    /**
     * PHP's session module writes the session and releases its lock only
     * after every shutdown function. The post-response phase can POST
     * telemetry, so it must close the session first, or the user's next
     * request blocks on session_start() behind that POST.
     */
    public function testThePostResponsePhaseClosesTheSessionBeforeAnyTaskRuns(): void
    {
        $out = $this->dir . '/status.txt';
        $script = $this->dir . '/session.php';
        file_put_contents($script, '<?php
require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
ini_set("session.save_path", ' . var_export($this->dir, true) . ');
ini_set("session.use_cookies", "0");
session_start();
$_SESSION["n"] = 1;
Quonfig\Internal\AfterResponse::final("probe", static function (): void {
    file_put_contents(' . var_export($out, true) . ', (string) session_status());
});
');
        $stderr = $this->dir . '/stderr.log';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>' . escapeshellarg($stderr), $lines, $code);
        self::assertSame(0, $code, (string) file_get_contents($stderr));
        self::assertSame((string) PHP_SESSION_NONE, (string) @file_get_contents($out), 'the session was closed (written, lock released) before the post-response task ran');
        $files = glob($this->dir . '/sess_*') ?: [];
        self::assertCount(1, $files);
        self::assertStringContainsString('n|i:1;', (string) file_get_contents($files[0]), 'and its data was written');
    }
}
