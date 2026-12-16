<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Internal\Store\ApcuStore;
use Quonfig\Internal\Store\FailureRecord;
use Quonfig\Internal\Store\FileStore;
use Quonfig\Internal\Store\MemoryStore;
use Quonfig\Internal\Store\Serializer;
use Quonfig\Internal\Store\SnapshotStore;
use Quonfig\Internal\Store\StoreRecord;
use Quonfig\Internal\Store\Stores;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\FakeTransport;

/** The shared snapshot store (plan section 1, D3). */
final class SnapshotStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/quonfig-store-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        if (is_dir($this->dir)) {
            chmod($this->dir, 0o700);
            rmdir($this->dir);
        }
    }

    private static function record(): StoreRecord
    {
        $r = new StoreRecord();
        $r->envelope = FakeTransport::envelope(7, 'v7');
        $r->generation = 7;
        $r->etags = ['https://p' => '"e7"'];
        $r->installCount = 3;
        $r->resolvedFrom = 'secondary';
        $r->fetchedAt = 1.5;
        $r->failure = new FailureRecord(1.0, 2.0, 1, false, 'unavailable', 'm');

        return $r;
    }

    private static function assertRoundTrips(SnapshotStore $store): void
    {
        self::assertNull($store->load());
        $store->save(self::record());
        $back = $store->load();
        self::assertNotNull($back);
        self::assertSame(7, $back->generation);
        self::assertSame('v7', $back->envelope?->meta->version);
        self::assertSame(['k'], $back->envelope->configs->keys(), 'the indexed form is stored');
        self::assertSame(['https://p' => '"e7"'], $back->etags);
        self::assertSame(3, $back->installCount);
        self::assertSame('secondary', $back->resolvedFrom);
        self::assertSame('unavailable', $back->failure?->reason);
    }

    public function testFileStoreRoundTripsAtomically(): void
    {
        $store = new FileStore($this->dir, 'abc');
        self::assertNull($store->probe());
        self::assertSame(0o2775, fileperms($this->dir) & 0o7777, 'group-writable, setgid directory');

        self::assertRoundTrips($store);

        self::assertSame(['abc.snapshot'], array_values(array_diff(scandir($this->dir) ?: [], ['.', '..'])), 'no temp file left behind');
        self::assertSame(0o664, fileperms($store->path()) & 0o777);
    }

    public function testFileStoreLockIsExclusiveAcrossInstances(): void
    {
        $a = new FileStore($this->dir, 'abc');
        $b = new FileStore($this->dir, 'abc');
        $a->probe();

        self::assertTrue($a->tryLock());
        self::assertFalse($b->tryLock());
        $a->unlock();
        self::assertTrue($b->tryLock());
        $b->unlock();
    }

    public function testFileStoreReadsAGarbledFileAsEmpty(): void
    {
        $store = new FileStore($this->dir, 'abc');
        $store->probe();
        file_put_contents($store->path(), 'not a snapshot');

        self::assertNull($store->load());
    }

    public function testTheSerializerRefusesForeignClasses(): void
    {
        $evil = "quonfig-store-v1\n" . serialize(new \ArrayObject([1]));

        self::assertNull(Serializer::decode($evil));
        self::assertNull(Serializer::decode(serialize(self::record())), 'no format header');
    }

    public function testMemoryStoreIsSharedPerIdAndCopiesOnLoad(): void
    {
        $id = 'mem-' . bin2hex(random_bytes(4));
        $a = new MemoryStore($id);
        self::assertRoundTrips($a);

        $b = new MemoryStore($id);
        $copy = $b->load();
        self::assertNotNull($copy);
        $copy->generation = 99;
        self::assertSame(7, $a->load()?->generation);

        self::assertTrue($a->tryLock());
        self::assertFalse($b->tryLock());
        $a->unlock();
    }

    public function testAnUnwritableStorePathFallsBackToMemoryWithOneError(): void
    {
        mkdir($this->dir, 0o500);
        $logger = new CapturingLogger();

        $store = Stores::select($this->dir . '/sub', 'abc', $logger);
        Stores::select($this->dir . '/sub', 'abc', $logger);

        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can write anywhere');
        }
        self::assertInstanceOf(MemoryStore::class, $store);
        $errors = array_values(array_filter($logger->records, static fn(array $r): bool => $r['level'] === LogLevel::ERROR));
        self::assertCount(1, $errors);
        self::assertStringContainsString($this->dir . '/sub', $errors[0]['message']);
    }

    public function testStorePathSelectsAFileStore(): void
    {
        $store = Stores::select($this->dir, 'abc', new CapturingLogger());

        self::assertInstanceOf(FileStore::class, $store);
        self::assertSame($this->dir . '/abc.snapshot', $store->path());
    }

    public function testStoreIdsDifferPerKeyAndUrls(): void
    {
        self::assertNotSame(Stores::id('k1', ['https://a']), Stores::id('k2', ['https://a']));
        self::assertNotSame(Stores::id('k1', ['https://a']), Stores::id('k1', ['https://b']));
        self::assertSame(12, \strlen(Stores::id('k1', ['https://a'])));
    }

    public function testApcuStore(): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('ext-apcu with apc.enable_cli=1 is not loaded (CI loads it)');
        }
        $id = 'apcu-' . bin2hex(random_bytes(4));
        $a = new ApcuStore($id);
        self::assertRoundTrips($a);
        $b = new ApcuStore($id);
        self::assertTrue($a->tryLock());
        self::assertFalse($b->tryLock());
        $a->unlock();
        self::assertTrue($b->tryLock());
        $b->unlock();
    }
}
