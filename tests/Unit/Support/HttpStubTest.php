<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

/**
 * The test helper's own contract: a `php -S` stub must not outlive the
 * process that started it, even when that process dies of a fatal error
 * (destructors do not run then). A leftover stub holds the parent's pipes
 * open and can hang the whole PHPUnit run.
 */
final class HttpStubTest extends TestCase
{
    public function testStubStopsWhenItsProcessDiesOfAFatalError(): void
    {
        $script = <<<'PHP'
            <?php
            require $argv[1];
            $stub = Quonfig\Tests\Support\HttpStub::always(200);
            fwrite(STDOUT, $stub->url() . "\n");
            fflush(STDOUT);
            // A real fatal (memory exhausted), not an uncaught Error: the
            // engine skips destructors for it.
            ini_set('memory_limit', '32M');
            $hog = [];
            while (true) {
                $hog[] = str_repeat('x', 1 << 20);
            }
            PHP;
        $file = tempnam(sys_get_temp_dir(), 'quonfig-stub-fatal-');
        self::assertIsString($file);
        file_put_contents($file, $script);
        try {
            $out = [];
            exec(\sprintf('%s %s %s 2>/dev/null', escapeshellarg(PHP_BINARY), escapeshellarg($file), escapeshellarg(\dirname(__DIR__, 3) . '/vendor/autoload.php')), $out, $code);
        } finally {
            @unlink($file);
        }
        self::assertNotSame(0, $code, 'the child script should have died');
        $url = $out[0] ?? '';
        self::assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+$#', $url);
        $port = (int) substr($url, strrpos($url, ':') + 1);

        $listening = false;
        $deadline = microtime(true) + 2.0;
        do {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            $listening = $sock !== false;
            if ($sock !== false) {
                fclose($sock);
                usleep(50_000);
            }
        } while ($listening && microtime(true) < $deadline);

        if ($listening) {
            // Do not leave it behind for the rest of the run.
            exec('pkill -f ' . escapeshellarg("127.0.0.1:{$port}"));
        }
        self::assertFalse($listening, "the php -S stub on port {$port} outlived its parent's fatal error");
    }
}
