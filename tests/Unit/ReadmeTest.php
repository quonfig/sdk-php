<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quonfig\BoundClient;
use Quonfig\Client;

/**
 * Keeps the PHP in README.md honest: every ```php block parses, every method
 * called on a client exists and is public, every option passed to
 * `new Client([...])` is one the constructor accepts, and every
 * `Exception\...` class named exists.
 *
 * Set QUONFIG_DOCS_PAGE to a Markdown file (the docs site's sdks/php.md) to
 * run the same checks on it.
 */
final class ReadmeTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        yield 'README.md' => [\dirname(__DIR__, 2) . '/README.md'];
        $docs = getenv('QUONFIG_DOCS_PAGE');
        if (\is_string($docs) && $docs !== '') {
            yield basename($docs) => [$docs];
        }
    }

    public function testReadmeCoversTheV1Story(): void
    {
        $readme = self::read(\dirname(__DIR__, 2) . '/README.md');
        foreach ([
            'composer require quonfig/quonfig',
            'qfg pull --dir',
            'QUONFIG_DIR',
            'QUONFIG_ENVIRONMENT',
            'QUONFIG_BACKEND_SDK_KEY',
            'snapshotTtl',
            'onInitFailure',
            'onNoDefault',
            'isEnabled(',
            'isReady(',
            'shouldLog(',
            'withContext(',
            'evaluateDetails(',
            'lastSuccessfulRefresh(',
            'Octane',
            'Bref',
        ] as $needle) {
            self::assertStringContainsString($needle, $readme, "README.md should mention {$needle}");
        }
        self::assertStringNotContainsString('OrThrow', $readme, 'there are no ...OrThrow getters (plan D8)');
        self::assertStringNotContainsString('vendor/bin/quonfig', $readme, 'there is no refresher CLI in v1 (plan N1)');
        self::assertGreaterThanOrEqual(8, \count(self::phpBlocks($readme)), 'README.md should show the API in ```php blocks');
    }

    #[DataProvider('pages')]
    public function testPhpBlocksParse(string $path): void
    {
        $blocks = self::phpBlocks(self::read($path));
        self::assertNotSame([], $blocks, "{$path} has no ```php blocks");
        foreach ($blocks as $i => $code) {
            $file = tempnam(sys_get_temp_dir(), 'quonfig-readme-');
            self::assertIsString($file);
            file_put_contents($file, str_starts_with(ltrim($code), '<?php') ? $code : "<?php\n" . $code);
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $status);
            unlink($file);
            self::assertSame(0, $status, "{$path} php block #{$i} does not parse:\n{$code}\n" . implode("\n", $out));
        }
    }

    #[DataProvider('pages')]
    public function testClientCallsExist(string $path): void
    {
        $text = implode("\n", self::phpBlocks(self::read($path)));
        preg_match_all('/\$(?:quonfig|bound|client)->(\w+)\(/', $text, $m);
        self::assertNotSame([], $m[1], "{$path} calls no client methods");
        foreach (array_unique($m[1]) as $method) {
            $public = (method_exists(Client::class, $method) && (new \ReflectionMethod(Client::class, $method))->isPublic())
                || (method_exists(BoundClient::class, $method) && (new \ReflectionMethod(BoundClient::class, $method))->isPublic());
            self::assertTrue($public, "{$path} calls ->{$method}(), which is not a public client method");
        }
    }

    #[DataProvider('pages')]
    public function testClientOptionsExist(string $path): void
    {
        $known = (new \ReflectionClass(Client::class))->getConstant('OPTIONS');
        self::assertIsArray($known);
        $text = implode("\n", self::phpBlocks(self::read($path)));
        $offset = 0;
        $seen = 0;
        while (preg_match('/new\s+\\\\?(?:Quonfig\\\\)?Client\(\[/', $text, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $m[0][1] + \strlen($m[0][0]);
            foreach (self::topLevelKeys($text, $start) as $key) {
                ++$seen;
                self::assertContains($key, $known, "{$path} passes unknown option '{$key}' to new Client()");
            }
            $offset = $start;
        }
        self::assertGreaterThan(0, $seen, "{$path} shows no Client options");
    }

    #[DataProvider('pages')]
    public function testExceptionClassesExist(string $path): void
    {
        preg_match_all('/Exception\\\\(\w+)/', self::read($path), $m);
        foreach (array_unique($m[1]) as $class) {
            self::assertTrue(class_exists('Quonfig\\Exception\\' . $class), "{$path} names Quonfig\\Exception\\{$class}, which does not exist");
        }
    }

    private static function read(string $path): string
    {
        $text = file_get_contents($path);
        self::assertIsString($text, "cannot read {$path}");

        return $text;
    }

    /** @return list<string> */
    private static function phpBlocks(string $markdown): array
    {
        preg_match_all('/^```php[^\n]*\n(.*?)^```/ms', $markdown, $m);

        return $m[1];
    }

    /**
     * The string keys at depth 1 of the array literal that starts at $start
     * (just after its "[").
     *
     * @return list<string>
     */
    private static function topLevelKeys(string $text, int $start): array
    {
        $keys = [];
        $depth = 1;
        $len = \strlen($text);
        for ($i = $start; $i < $len && $depth > 0; ++$i) {
            $c = $text[$i];
            if ($c === '[' || $c === '(') {
                ++$depth;
            } elseif ($c === ']' || $c === ')') {
                --$depth;
            } elseif ($c === "'" && $depth === 1 && preg_match("/\\G'(\\w+)'\\s*=>/", $text, $m, 0, $i) === 1) {
                $keys[] = $m[1];
                $i += \strlen($m[0]) - 1;
            } elseif ($c === "'") {
                // Skip a string value so brackets inside it don't count.
                $end = strpos($text, "'", $i + 1);
                $i = $end === false ? $len : $end;
            }
        }

        return $keys;
    }
}
