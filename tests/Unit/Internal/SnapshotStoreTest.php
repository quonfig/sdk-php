<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Internal\Store\ApcuStore;
use Quonfig\Internal\Store\FailureRecord;
use Quonfig\Internal\Store\FallbackStore;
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
        Stores::useDirForTests(null);
        self::remove($this->dir);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            chmod($path, 0o700);
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $f) {
                self::remove($path . '/' . $f);
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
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
        self::assertSame(0o700, fileperms($this->dir) & 0o7777, 'a private directory');

        self::assertRoundTrips($store);

        self::assertSame(['abc.snapshot'], array_values(array_diff(scandir($this->dir) ?: [], ['.', '..'])), 'no temp file left behind');
        self::assertSame(0o600, fileperms($store->path()) & 0o777);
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
        $evil = "quonfig-store-v2\n" . serialize(new \ArrayObject([1]));

        self::assertNull(Serializer::decode($evil));
        self::assertNull(Serializer::decode(serialize(self::record())), 'no format header');
    }

    public function testARecordInTheOldV1FormatReadsAsEmpty(): void
    {
        // v1 records carried staleWarnedAt; decoding one would create a
        // dynamic property (E_DEPRECATED) and re-save it forever.
        $v1 = "quonfig-store-v1\n" . serialize(self::record());

        self::assertNull(Serializer::decode($v1));
        self::assertStringStartsWith("quonfig-store-v2\n", Serializer::encode(self::record()));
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

    public function testWithTheTestSeamAnUnwritableDirectoryFallsThroughToMemoryNotTheSharedStores(): void
    {
        mkdir($this->dir, 0o700);
        mkdir($this->dir . '/ro', 0o500);
        $logger = new CapturingLogger();

        Stores::useDirForTests($this->dir . '/ro/sub');
        $store = Stores::select('abc', $logger, 15, $this->dir);
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can write anywhere');
        }
        self::assertInstanceOf(FallbackStore::class, $store);
        $store->save(self::record());
        self::assertSame(7, $store->load()?->generation);
        $errors = array_values(array_filter($logger->records, static fn(array $r): bool => $r['level'] === LogLevel::ERROR));
        self::assertCount(1, $errors);
        self::assertStringContainsString($this->dir . '/ro/sub', $errors[0]['message']);

        // Isolation: the record went to process memory, not to APCu or
        // the per-user temp store another test (or process) could read.
        self::assertFileDoesNotExist(Stores::tempFileStore($this->dir, 'abc')->path());
        if (ApcuStore::available()) {
            self::assertNull((new ApcuStore('abc', 15))->load());
        }
        rmdir($this->dir . '/ro');
    }

    public function testWithNothingSharedWritableItFallsBackToMemoryWithOneError(): void
    {
        if (ApcuStore::available()) {
            self::markTestSkipped('APCu is the shared fallback here');
        }
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can write anywhere');
        }
        mkdir($this->dir, 0o500);
        $logger = new CapturingLogger();

        $store = Stores::select('abc', $logger, 15, $this->dir);
        Stores::select('abc', $logger, 15, $this->dir);

        self::assertInstanceOf(MemoryStore::class, $store);
        $errors = array_values(array_filter($logger->records, static fn(array $r): bool => $r['level'] === LogLevel::ERROR));
        self::assertCount(1, $errors);
        self::assertStringContainsString($this->dir . '/quonfig-', $errors[0]['message']);
    }

    public function testTheTestSeamSelectsAFileStore(): void
    {
        Stores::useDirForTests($this->dir);
        $store = Stores::select('abc', new CapturingLogger(), 15, $this->dir);

        self::assertInstanceOf(FallbackStore::class, $store);
        self::assertStringStartsWith('file ' . $this->dir . '/abc.snapshot', $store->describe());
        $store->save(self::record());
        self::assertFileExists($this->dir . '/abc.snapshot');
    }

    public function testStoreIdsDifferPerKeyAndUrls(): void
    {
        self::assertNotSame(Stores::id('k1', ['https://a']), Stores::id('k2', ['https://a']));
        self::assertNotSame(Stores::id('k1', ['https://a']), Stores::id('k1', ['https://b']));
        self::assertSame(12, \strlen(Stores::id('k1', ['https://a'])));
    }

    public function testAFailingSaveFallsThroughToTheFallbackAndLogsOncePerWindow(): void
    {
        $primary = new FileStore($this->dir, 'abc');
        self::assertNull($primary->probe());
        mkdir($primary->path()); // rename() onto a directory fails
        $fallback = new MemoryStore('fallback-' . bin2hex(random_bytes(4)));
        $logger = new CapturingLogger();

        // Two "requests", each with its own store objects.
        (new FallbackStore($primary, $fallback, $logger))->save(self::record());
        $second = new FallbackStore(new FileStore($this->dir, 'abc'), $fallback, $logger);
        $loaded = $second->load();
        self::assertSame(7, $loaded?->generation, 'the snapshot is shared through the fallback');
        $second->save($loaded);

        $errors = array_values(array_filter($logger->records, static fn(array $r): bool => $r['level'] === LogLevel::ERROR));
        self::assertCount(1, $errors, 'one ERROR per window, remembered in the shared record');
        self::assertStringContainsString($primary->path(), $errors[0]['message']);
        self::assertStringContainsString('memory', $errors[0]['message']);
        rmdir($primary->path());
    }

    public function testAFallbackStoreServesTheNewerRecordAndClearsTheFallbackOnRecovery(): void
    {
        $primary = new MemoryStore('p-' . bin2hex(random_bytes(4)));
        $fallback = new MemoryStore('f-' . bin2hex(random_bytes(4)));
        $old = self::record();
        $primary->save($old);
        $new = self::record();
        $new->generation = 8;
        $new->fetchedAt = 9.0;
        $fallback->save($new);

        $store = new FallbackStore($primary, $fallback, new CapturingLogger());
        self::assertSame(8, $store->load()?->generation);

        $store->save($new);
        self::assertNull($fallback->load(), 'once the primary takes writes again, the fallback copy goes');
        self::assertSame(8, $store->load()?->generation);
    }

    public function testThePerUserTempStoreIsPrivate(): void
    {
        $store = Stores::tempFileStore($this->dir, 'abc');
        self::assertStringStartsWith($this->dir . '/quonfig-', $store->dir, 'a directory per user');
        self::assertNull($store->probe());
        $store->save(self::record());
        self::assertTrue($store->tryLock());
        $store->unlock();

        self::assertSame(0o700, fileperms($store->dir) & 0o7777);
        self::assertSame(0o600, fileperms($store->path()) & 0o777);
        self::assertSame(0o600, fileperms($store->dir . '/abc.lock') & 0o777);
        foreach (glob($store->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($store->dir);
    }

    public function testThePerUserTempStoreRefusesADirectoryOthersCanWrite(): void
    {
        $store = Stores::tempFileStore($this->dir, 'abc');
        mkdir($store->dir, 0o700, true);
        chmod($store->dir, 0o777);

        self::assertStringContainsString('writable by other users', (string) $store->probe());
        rmdir($store->dir);
    }

    public function testApcuUnlockLeavesAnotherHoldersLock(): void
    {
        if (!ApcuStore::available()) {
            self::markTestSkipped('ext-apcu with apc.enable_cli=1 is not loaded (CI loads it)');
        }
        $id = 'apcu-' . bin2hex(random_bytes(4));
        $a = new ApcuStore($id);
        $b = new ApcuStore($id);
        $c = new ApcuStore($id);
        self::assertTrue($a->tryLock());
        apcu_delete('quonfig:v1:' . $id . ':lock'); // a's TTL ran out
        self::assertTrue($b->tryLock());

        $a->extendLock(30.0);
        $a->unlock();
        self::assertFalse($c->tryLock(), 'a no longer owns the lock, so it neither extends nor frees it');
        $b->unlock();
        self::assertTrue($c->tryLock());
        $c->unlock();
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
