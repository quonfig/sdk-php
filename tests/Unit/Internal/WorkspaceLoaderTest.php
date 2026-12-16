<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Quonfig\Exception\InvalidEnvironmentError;
use Quonfig\Exception\MissingEnvironmentError;
use Quonfig\Internal\Datadir\WorkspaceLoader;
use Quonfig\Internal\Envelope\ConfigType;
use Quonfig\Tests\Support\CapturingLogger;

/** Port of sdk-go workspace_loader.go. */
final class WorkspaceLoaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/quonfig-loader-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function put(string $rel, mixed $doc): void
    {
        $path = $this->dir . '/' . $rel;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o777, true);
        }
        file_put_contents($path, \is_string($doc) ? $doc : json_encode($doc, JSON_THROW_ON_ERROR));
    }

    private static function doc(string $key, string $value, array $envs = [], string $type = 'config'): array
    {
        $rule = static fn(string $v): array => ['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'string', 'value' => $v]];

        return [
            'id' => 'id-' . $key,
            'key' => $key,
            'type' => $type,
            'valueType' => 'string',
            'default' => ['rules' => [$rule($value)]],
            'environments' => array_map(static fn(string $id, string $v): array => ['id' => $id, 'rules' => [$rule($v)]], array_keys($envs), $envs),
        ];
    }

    public function testLoadsTheEnvironmentRowsOfTheChosenEnvironment(): void
    {
        $this->put('quonfig.json', ['environments' => ['Production', 'Staging']]);
        $this->put('configs/a.json', self::doc('a', 'default', ['Production' => 'prod', 'Staging' => 'stg']));
        $this->put('feature-flags/f.json', self::doc('f', 'flag', [], 'feature_flag'));

        $env = WorkspaceLoader::load($this->dir, 'Staging', new CapturingLogger());

        self::assertSame('local', $env->meta->version);
        self::assertSame('Staging', $env->meta->environment);
        self::assertSame(basename($this->dir), $env->meta->workspaceId);
        self::assertSame('stg', $env->configs['a']->environmentRules[0]->value->value ?? null);
        self::assertNull($env->configs['f']->environmentRules);
        self::assertTrue($env->configs['f']->sendToClientSdk);
    }

    public function testASecretInSecretsShadowsASameKeyDocumentAndIsTypedSecret(): void
    {
        $this->put('configs/s.json', self::doc('s', 'plain'));
        $this->put('secrets/s.json', self::doc('s', 'qf1:QUONFIG_KEYSET:00000000:x'));

        $env = WorkspaceLoader::load($this->dir, 'Production', new CapturingLogger());

        self::assertSame(ConfigType::Secret, $env->configs['s']->type);
        self::assertSame('qf1:QUONFIG_KEYSET:00000000:x', $env->configs['s']->defaultRules[0]->value->value);
    }

    public function testSkipsSchemasDotfilesAndNonJson(): void
    {
        $this->put('configs/a.json', self::doc('a', 'x'));
        $this->put('configs/.hidden.json', self::doc('hidden', 'x'));
        $this->put('configs/.git/b.json', self::doc('b', 'x'));
        $this->put('configs/readme.md', 'not json');
        $this->put('schemas/s.json', ['type' => 'object']);

        $env = WorkspaceLoader::load($this->dir, 'Production', new CapturingLogger());

        self::assertSame(['a'], $env->configs->keys());
    }

    public function testABrokenFileIsSkippedWithAWarn(): void
    {
        $this->put('configs/a.json', self::doc('a', 'x'));
        $this->put('configs/broken.json', '{"key":');
        $this->put('configs/nokey.json', ['id' => 'x']);
        $logger = new CapturingLogger();

        $env = WorkspaceLoader::load($this->dir, 'Production', $logger);

        self::assertSame(['a'], $env->configs->keys());
        self::assertCount(1, $logger->records);
        self::assertStringContainsString('broken.json', $logger->records[0]['message']);
        self::assertStringContainsString('nokey.json', $logger->records[0]['message']);
    }

    public function testEnvironmentIsRequired(): void
    {
        $this->put('quonfig.json', ['environments' => ['Production']]);
        $this->put('configs/a.json', self::doc('a', 'x'));

        $this->expectException(MissingEnvironmentError::class);
        $this->expectExceptionMessage('available: Production');
        WorkspaceLoader::load($this->dir, null, new CapturingLogger());
    }

    public function testAnUnknownEnvironmentIsRejected(): void
    {
        $this->put('quonfig.json', ['environments' => ['Production']]);
        $this->put('configs/a.json', self::doc('a', 'x'));

        $this->expectException(InvalidEnvironmentError::class);
        WorkspaceLoader::load($this->dir, 'nonexistent', new CapturingLogger());
    }

    public function testEnvironmentsFallBackToTheConfigsWhenQuonfigJsonIsAbsent(): void
    {
        $this->put('configs/a.json', self::doc('a', 'x', ['Beta' => 'b']));

        self::assertSame('Beta', WorkspaceLoader::load($this->dir, 'Beta', new CapturingLogger())->meta->environment);
        $this->expectException(InvalidEnvironmentError::class);
        WorkspaceLoader::load($this->dir, 'Gamma', new CapturingLogger());
    }
}
