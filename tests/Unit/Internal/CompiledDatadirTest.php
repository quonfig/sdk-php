<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Internal\Datadir\CompiledDatadir;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Store\MemoryStore;
use Quonfig\Tests\Support\CapturingLogger;

/** The compiled-datadir cache (plan D1): keyed on git HEAD or a content hash, never on mtimes. */
final class CompiledDatadirTest extends TestCase
{
    private string $dir;

    private CapturingLogger $logger;

    private MemoryStore $cache;

    private const SHA_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SHA_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        $this->logger = new CapturingLogger();
        $this->cache = new MemoryStore('compiled-' . bin2hex(random_bytes(6)));
        $this->dir = sys_get_temp_dir() . '/quonfig-compiled-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/configs', 0o777, true);
        file_put_contents($this->dir . '/quonfig.json', '{"environments":["Production"]}');
        $this->writeConfig('greeting', 'hello');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function writeConfig(string $key, string $value): void
    {
        file_put_contents("{$this->dir}/configs/{$key}.json", json_encode([
            'key' => $key, 'type' => 'config', 'valueType' => 'string',
            'default' => ['rules' => [['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'string', 'value' => $value]]]],
        ], JSON_THROW_ON_ERROR));
    }

    private function git(string $headSha, bool $packed = false): void
    {
        @mkdir($this->dir . '/.git/refs/heads', 0o777, true);
        file_put_contents($this->dir . '/.git/HEAD', "ref: refs/heads/main\n");
        if ($packed) {
            @unlink($this->dir . '/.git/refs/heads/main');
            file_put_contents($this->dir . '/.git/packed-refs', "# pack-refs with: peeled fully-peeled sorted\n{$headSha} refs/heads/main\n");
        } else {
            file_put_contents($this->dir . '/.git/refs/heads/main', $headSha . "\n");
        }
    }

    private function load(): ConfigEnvelope
    {
        return CompiledDatadir::load($this->dir, 'Production', $this->logger, 'fpm-fcgi', $this->cache);
    }

    private static function value(ConfigEnvelope $e, string $key): mixed
    {
        return $e->configs->get($key)?->defaultRules[0]->value->value;
    }

    public function testGitHeadFromLooseRefPackedRefsDetachedAndWorktree(): void
    {
        $this->git(self::SHA_A);
        self::assertSame(self::SHA_A, CompiledDatadir::gitHead($this->dir . '/.git'));
        $this->git(self::SHA_B, packed: true);
        self::assertSame(self::SHA_B, CompiledDatadir::gitHead($this->dir . '/.git'));
        file_put_contents($this->dir . '/.git/HEAD', self::SHA_A . "\n");
        self::assertSame(self::SHA_A, CompiledDatadir::gitHead($this->dir . '/.git'), 'detached HEAD');

        $wt = $this->dir . '/wt';
        mkdir($wt);
        rename($this->dir . '/.git', $this->dir . '/realgit');
        file_put_contents($wt . '/.git', 'gitdir: ../realgit');
        self::assertSame(self::SHA_A, CompiledDatadir::gitHead($wt . '/.git'), 'a .git file points at the git directory');

        file_put_contents($this->dir . '/realgit/HEAD', "ref: refs/heads/unborn\n");
        self::assertNull(CompiledDatadir::gitHead($wt . '/.git'), 'an unborn branch has no commit');
    }

    public function testContentHashKeyFollowsContentsNotMtimes(): void
    {
        $k1 = CompiledDatadir::key($this->dir);
        self::assertStringStartsWith('xxh128:', (string) $k1);
        touch($this->dir . '/configs/greeting.json', time() + 100);
        self::assertSame($k1, CompiledDatadir::key($this->dir), 'an mtime change is not a change');
        $this->writeConfig('greeting', 'changed');
        self::assertNotSame($k1, CompiledDatadir::key($this->dir));
        $this->git(self::SHA_A);
        self::assertStringStartsWith('git:' . self::SHA_A, (string) CompiledDatadir::key($this->dir));
    }

    public function testGitCheckoutIsRecompiledOnlyWhenHeadMoves(): void
    {
        $this->git(self::SHA_A);
        self::assertSame('hello', self::value($this->load(), 'greeting'));
        $this->writeConfig('greeting', 'edited');
        self::assertSame('hello', self::value($this->load(), 'greeting'), 'same HEAD: the cached compile is served');
        $this->git(self::SHA_B);
        self::assertSame('edited', self::value($this->load(), 'greeting'), 'HEAD moved: recompiled');
    }

    public function testCachingAGitCheckoutSaysUncommittedEditsWaitForHead(): void
    {
        $this->git(self::SHA_A);
        $this->load();
        $this->load();
        $infos = array_values(array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === 'info'));
        self::assertCount(1, $infos, 'once per compile, not per request');
        self::assertStringContainsString('aaaaaaaaaaaa', $infos[0]['message']);
        self::assertStringContainsString('uncommitted edits', $infos[0]['message']);
    }

    public function testDoctorSaysHowTheDatadirIsCached(): void
    {
        $checks = static fn(array $report): array => array_column($report['checks'], null, 'check');
        $plain = $checks(\Quonfig\Doctor::report(['dataDir' => $this->dir, 'sdkKey' => '']));
        self::assertStringContainsString('content hash', $plain['datadir']['detail']);
        $this->git(self::SHA_A);
        $git = $checks(\Quonfig\Doctor::report(['dataDir' => $this->dir, 'sdkKey' => '']));
        self::assertSame('info', $git['datadir']['status']);
        self::assertStringContainsString('uncommitted edits', $git['datadir']['detail']);
    }

    public function testExportedWorkspaceIsRecompiledWhenContentChanges(): void
    {
        self::assertSame('hello', self::value($this->load(), 'greeting'));
        self::assertNotNull($this->cache->load(), 'a clean compile is cached');
        $this->writeConfig('greeting', 'edited');
        self::assertSame('edited', self::value($this->load(), 'greeting'));
    }

    public function testACompileThatSkippedFilesIsNotCached(): void
    {
        file_put_contents($this->dir . '/configs/broken.json', '{not json');
        $this->load();
        self::assertNull($this->cache->load(), 'a compile with skipped files may be a torn read: retry next request');
        self::assertNotEmpty(array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === LogLevel::WARNING));
    }

    public function testAFailedCompileServesTheLastGoodSnapshot(): void
    {
        $this->load();
        unlink($this->dir . '/configs/greeting.json');
        file_put_contents($this->dir . '/configs/broken.json', '{not json');
        self::assertSame('hello', self::value($this->load(), 'greeting'));
        self::assertStringContainsString('serving the last good compiled snapshot', $this->logger->records[array_key_last($this->logger->records)]['message']);
    }

    public function testCliSapisLoadDirectly(): void
    {
        $envelope = CompiledDatadir::load($this->dir, 'Production', $this->logger, 'cli');
        self::assertSame('hello', self::value($envelope, 'greeting'));
    }
}
