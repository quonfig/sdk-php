<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Quonfig\Client;
use Quonfig\Internal\DevContext;
use Quonfig\Tests\Support\CapturingLogger;

/**
 * Dev-context injection, ported from sdk-go dev_context.go: a developer who
 * ran `qfg login` gets quonfig-user.email from ~/.quonfig/tokens.json added
 * to the global context. On by default; QUONFIG_DEV_CONTEXT or the
 * enableQuonfigUserContext option turn it off.
 */
final class DevContextTest extends TestCase
{
    private string $home;

    private string $dir;

    private string|false $oldHome;

    private string|false $oldDevContext;

    private string|false $oldDomain;

    protected function setUp(): void
    {
        $this->oldHome = getenv('HOME');
        $this->oldDevContext = getenv('QUONFIG_DEV_CONTEXT');
        $this->oldDomain = getenv('QUONFIG_DOMAIN');
        putenv('QUONFIG_DEV_CONTEXT');
        putenv('QUONFIG_DOMAIN');
        $this->home = sys_get_temp_dir() . '/quonfig-home-' . bin2hex(random_bytes(6));
        mkdir($this->home . '/.quonfig', 0o777, true);
        putenv('HOME=' . $this->home);

        $this->dir = sys_get_temp_dir() . '/quonfig-devctx-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/configs', 0o777, true);
        file_put_contents($this->dir . '/quonfig.json', '{"environments":["Production"]}');
        file_put_contents($this->dir . '/configs/who.json', json_encode([
            'key' => 'who', 'type' => 'config', 'valueType' => 'string',
            'default' => ['rules' => [
                ['criteria' => [['propertyName' => 'quonfig-user.email', 'operator' => 'PROP_IS_ONE_OF', 'valueToMatch' => ['type' => 'string_list', 'value' => ['bob@foo.com']]]], 'value' => ['type' => 'string', 'value' => 'bob']],
                ['criteria' => [['operator' => 'ALWAYS_TRUE']], 'value' => ['type' => 'string', 'value' => 'everyone']],
            ]],
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        foreach (['HOME' => $this->oldHome, 'QUONFIG_DEV_CONTEXT' => $this->oldDevContext, 'QUONFIG_DOMAIN' => $this->oldDomain] as $k => $v) {
            putenv($v === false ? $k : "{$k}={$v}");
        }
        array_map('unlink', glob($this->home . '/.quonfig/*') ?: []);
        rmdir($this->home . '/.quonfig');
        rmdir($this->home);
        array_map('unlink', glob($this->dir . '/configs/*') ?: []);
        rmdir($this->dir . '/configs');
        unlink($this->dir . '/quonfig.json');
        rmdir($this->dir);
    }

    private function tokens(string $json, string $name = 'tokens.json'): void
    {
        file_put_contents($this->home . '/.quonfig/' . $name, $json);
    }

    /** @param array<string, mixed> $options */
    private function client(array $options = [], ?CapturingLogger $logger = null): Client
    {
        return new Client($options + ['datadir' => $this->dir, 'environment' => 'Production', 'logger' => $logger ?? new CapturingLogger(),
            'collectEvaluationSummaries' => false, 'contextUploadMode' => 'none']);
    }

    public function testInjectsQuonfigUserEmailByDefault(): void
    {
        $this->tokens('{"userEmail":"bob@foo.com"}');
        self::assertSame('bob', $this->client()->getString('who'));
    }

    public function testNoTokensFileIsANoOp(): void
    {
        self::assertSame('everyone', $this->client()->getString('who'));
    }

    public function testEnvVarFalseTurnsItOff(): void
    {
        $this->tokens('{"userEmail":"bob@foo.com"}');
        putenv('QUONFIG_DEV_CONTEXT=false');
        self::assertSame('everyone', $this->client()->getString('who'));
    }

    public function testExplicitOptionBeatsEnvVar(): void
    {
        $this->tokens('{"userEmail":"bob@foo.com"}');
        putenv('QUONFIG_DEV_CONTEXT=true');
        self::assertSame('everyone', $this->client(['enableQuonfigUserContext' => false])->getString('who'));
        putenv('QUONFIG_DEV_CONTEXT=false');
        self::assertSame('bob', $this->client(['enableQuonfigUserContext' => true])->getString('who'));
    }

    public function testCustomerGlobalContextWinsOnCollision(): void
    {
        $this->tokens('{"userEmail":"bob@foo.com"}');
        $client = $this->client(['globalContext' => ['quonfig-user' => ['email' => 'alice@foo.com']]]);
        self::assertSame('everyone', $client->getString('who'));
    }

    public function testMalformedFileWarnsAndContinues(): void
    {
        $this->tokens('{not json');
        $logger = new CapturingLogger();
        self::assertSame('everyone', $this->client([], $logger)->getString('who'));
        self::assertNotEmpty(array_filter($logger->records, static fn(array $r): bool => str_contains((string) $r['message'], 'dev-context')));
    }

    public function testMalformedFileWarnsOncePerProcess(): void
    {
        $this->tokens('{not json either');
        $first = new CapturingLogger();
        $second = new CapturingLogger();
        $this->client([], $first)->getString('who');
        $this->client([], $second)->getString('who');
        self::assertCount(1, self::devContextWarnings($first));
        self::assertCount(0, self::devContextWarnings($second));
    }

    /** As sdk-go: JSON of the wrong shape is a parse failure and WARNs. */
    public function testWrongShapeWarns(): void
    {
        foreach (['[]', '"x"', '{"userEmail":5}'] as $i => $json) {
            $this->tokens($json . str_repeat(' ', $i)); // a new size per case, so it is not deduplicated
            $logger = new CapturingLogger();
            self::assertSame('everyone', $this->client([], $logger)->getString('who'));
            self::assertCount(1, self::devContextWarnings($logger), $json);
        }
    }

    /** @return list<mixed> */
    private static function devContextWarnings(CapturingLogger $logger): array
    {
        return array_values(array_filter($logger->records, static fn(array $r): bool => str_contains((string) $r['message'], 'dev-context')));
    }

    public function testMissingUserEmailIsANoOp(): void
    {
        $this->tokens('{"accessToken":"x"}');
        self::assertSame('everyone', $this->client()->getString('who'));
    }

    public function testNonProductionDomainReadsTheSuffixedFile(): void
    {
        $this->tokens('{"userEmail":"bob@foo.com"}', 'tokens-quonfig-staging-com.json');
        putenv('QUONFIG_DOMAIN=quonfig-staging.com');
        self::assertSame('bob', $this->client()->getString('who'));
    }

    /** Same mapping as sdk-go tokenFilenameForAPIURLs. */
    public function testTokenFilename(): void
    {
        self::assertSame('tokens.json', DevContext::tokenFilename([]));
        self::assertSame('tokens.json', DevContext::tokenFilename(['https://primary.quonfig.com']));
        self::assertSame('tokens.json', DevContext::tokenFilename(['https://app.quonfig.com']));
        self::assertSame('tokens-quonfig-staging-com.json', DevContext::tokenFilename(['https://primary.quonfig-staging.com']));
        self::assertSame('tokens-quonfig-localhost.json', DevContext::tokenFilename(['http://primary.quonfig-localhost:6550']));
        self::assertSame('tokens-localhost.json', DevContext::tokenFilename(['http://localhost:6550']));
        self::assertSame('tokens.json', DevContext::tokenFilename(['not a url']));
    }

    public function testRejectsANonBoolOption(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client(['enableQuonfigUserContext' => 'yes']);
    }
}
