<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Chaos;

use PHPUnit\Framework\TestCase;
use Quonfig\Chaos\JsonLinesLogger;
use Quonfig\Chaos\StoreProbe;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Store\FileStore;
use Quonfig\Internal\Store\StoreRecord;
use Quonfig\Tests\Support\CapturingLogger;

/**
 * The runner reads what the app process's client serves from the host's
 * shared snapshot store (plan section 9, "Failover-chaos"), and sdkLog from
 * the app's PSR-3 log, written as JSON lines.
 */
final class StoreProbeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/qf-chaos-probe-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testAnEmptyStoreIsNotReady(): void
    {
        $probe = new StoreProbe(new FileStore($this->dir, 'abc'), $this->dir . '/app.log');
        self::assertFalse($probe->ready());
        self::assertSame('', $probe->resolvedFrom());
        self::assertSame(0, $probe->heldGeneration());
        self::assertSame(0, $probe->configInstallCount());
        self::assertSame(0, $probe->logCount('warn', '/./'));
    }

    public function testReadsTheStoreRecord(): void
    {
        $store = new FileStore($this->dir, 'abc');
        $record = new StoreRecord();
        $record->envelope = ConfigEnvelope::fromJson('{"configs":[],"meta":{"version":"v42","generation":42}}', new CapturingLogger());
        $record->generation = 42;
        $record->resolvedFrom = 'secondary';
        $record->installCount = 2;
        $store->save($record);

        $probe = new StoreProbe($store, $this->dir . '/app.log');
        self::assertTrue($probe->ready());
        self::assertSame('secondary', $probe->resolvedFrom());
        self::assertSame(42, $probe->heldGeneration());
        self::assertSame(2, $probe->configInstallCount());
    }

    public function testCountsLogLinesAtExactlyALevel(): void
    {
        $log = $this->dir . '/app.log';
        $logger = new JsonLinesLogger($log);
        $logger->warning('[quonfig] init: config not loaded yet');
        $logger->error("[quonfig] init FAILED:\nmultiline");
        $logger->critical('[quonfig] init critical');
        $logger->info('[quonfig] init fetching');

        $probe = new StoreProbe(new FileStore($this->dir, 'abc'), $log);
        self::assertSame(1, $probe->logCount('warn', '/\[quonfig\] init/'), 'PSR-3 "warning" is the scenario level "warn"');
        self::assertSame(1, $probe->logCount('error', '/\[quonfig\] init/'));
        self::assertSame(1, $probe->logCount('error', '/multiline/'));
        self::assertSame(0, $probe->logCount('debug', '/./'));
        self::assertSame(1, $probe->logCount('info', '/fetching/'));
    }
}
