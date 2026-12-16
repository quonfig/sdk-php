<?php

declare(strict_types=1);

namespace Quonfig\Tests\Support;

/**
 * A local HTTP server (`php -S` with stub-router.php) that answers every
 * request from a script of responses and records what it received. One
 * process per stub, so two stubs serve two delivery legs in parallel.
 */
final class HttpStub
{
    /** @var resource */
    private $process;

    private bool $stopped = false;

    /** @param resource $process */
    private function __construct(private readonly string $dir, private readonly int $port, $process)
    {
        $this->process = $process;
    }

    /**
     * @param list<array{status?: int, body?: string, etag?: string, delayMs?: int}> $responses
     */
    public static function start(array $responses): self
    {
        $dir = sys_get_temp_dir() . '/quonfig-stub-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700, true);
        file_put_contents($dir . '/config.json', json_encode(['responses' => $responses], JSON_THROW_ON_ERROR));
        touch($dir . '/requests.jsonl');

        $port = self::freePort();
        $env = getenv();
        $env['QUONFIG_STUB_DIR'] = $dir;
        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/stub-router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . '/server.log', 'a'], 2 => ['file', $dir . '/server.log', 'a']],
            $pipes,
            null,
            $env,
        );
        if (!\is_resource($process)) {
            throw new \RuntimeException('could not start php -S');
        }
        $stub = new self($dir, $port, $process);
        // A fatal error (out of memory, timeout) skips destructors, and a
        // leftover `php -S` keeps the parent's pipes open, which can hang
        // PHPUnit. Shutdown functions still run then. The weak reference
        // keeps this from holding every stub alive until the process ends.
        $weak = \WeakReference::create($stub);
        register_shutdown_function(static function () use ($weak): void {
            $weak->get()?->stop();
        });
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($sock !== false) {
                fclose($sock);

                return $stub;
            }
            usleep(20_000);
        }
        $stub->stop();

        throw new \RuntimeException("php -S did not listen on port {$port}");
    }

    /** One response for every request. */
    public static function always(int $status, string $body = '', ?string $etag = null, int $delayMs = 0): self
    {
        $r = ['status' => $status, 'body' => $body, 'delayMs' => $delayMs];
        if ($etag !== null) {
            $r['etag'] = $etag;
        }

        return self::start([$r]);
    }

    public function url(): string
    {
        return "http://127.0.0.1:{$this->port}";
    }

    /** @return list<array{method: string, uri: string, headers: array<string, string>, body: string}> */
    public function requests(): array
    {
        $out = [];
        foreach (file($this->dir . '/requests.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $r = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $r['body'] = base64_decode((string) ($r['body'] ?? ''), true) ?: '';
            $out[] = $r;
        }

        return $out;
    }

    /**
     * How many requests of $method the stub received, without holding the
     * bodies in memory (telemetry POSTs can be megabytes each).
     */
    public function countRequests(string $method): int
    {
        $n = 0;
        $fh = fopen($this->dir . '/requests.jsonl', 'r');
        if ($fh === false) {
            return 0;
        }
        while (($line = fgets($fh)) !== false) {
            $r = json_decode($line, true);
            if (\is_array($r) && ($r['method'] ?? null) === $method) {
                ++$n;
            }
        }
        fclose($fh);

        return $n;
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        proc_terminate($this->process);
        proc_close($this->process);
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function __destruct()
    {
        $this->stop();
    }

    private static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException("no free port: {$errstr}");
        }
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
