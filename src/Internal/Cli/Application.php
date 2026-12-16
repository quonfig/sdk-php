<?php

declare(strict_types=1);

namespace Quonfig\Internal\Cli;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Quonfig\Doctor;
use Quonfig\Internal\Delivery\CurlTransport;
use Quonfig\Internal\Delivery\Delivery;
use Quonfig\Internal\Delivery\DeliveryConfig;
use Quonfig\Internal\Store\Stores;
use Quonfig\Internal\SystemClock;
use Quonfig\Version;

/**
 * `vendor/bin/quonfig`: the refresher and the doctor (plan section 1,
 * refresher mode).
 *
 *   quonfig refresh --store-path=DIR [--sdk-key=KEY] [--api-urls=A,B] [--interval=SECONDS]
 *     Fetch config once into the shared file store at DIR and stamp a
 *     heartbeat. Run it from cron (or a loop) every --interval seconds
 *     (default 60): while the heartbeat is under 3x that old, requests
 *     never fetch. Exits 0 when the store holds current config, 1 when the
 *     fetch failed, 2 on a usage error.
 *
 *   quonfig doctor [--store-path=DIR] [--sdk-key=KEY] [--api-urls=A,B] [--json]
 *     Check extensions, the store and what it holds, and the refresher.
 *
 * @internal
 */
final class Application
{
    private const USAGE = <<<'TXT'
        Usage:
          quonfig refresh --store-path=DIR [--sdk-key=KEY] [--api-urls=URL,URL] [--interval=SECONDS]
              Fetch config once into the snapshot store shared with PHP-FPM (the
              storePath your Client uses) and mark it refreshed. Run it from cron
              every --interval seconds (default 60); requests then never fetch.
          quonfig doctor [--store-path=DIR] [--sdk-key=KEY] [--api-urls=URL,URL] [--json]
              Check the PHP setup, the snapshot store and the refresher.
          quonfig help | version

        The SDK key defaults to QUONFIG_BACKEND_SDK_KEY, the URLs to
        https://primary.<QUONFIG_DOMAIN> and https://secondary.<QUONFIG_DOMAIN>.

        TXT;

    private const FLAGS = [
        'refresh' => ['store-path', 'sdk-key', 'api-urls', 'interval'],
        'doctor' => ['store-path', 'sdk-key', 'api-urls', 'json'],
    ];

    /**
     * @param resource $out
     * @param resource $err
     * @param float    $lockWait seconds `refresh` waits for a refresh another process is running
     */
    public function __construct(private $out, private $err, private readonly float $lockWait = 10.0) {}

    /** @param list<string> $argv the arguments after the program name */
    public function run(array $argv): int
    {
        $command = $argv[0] ?? 'help';
        if (\in_array($command, ['help', '--help', '-h'], true)) {
            fwrite($this->out, self::USAGE);

            return 0;
        }
        if (\in_array($command, ['version', '--version'], true)) {
            fwrite($this->out, 'quonfig (sdk-php) ' . Version::VERSION . "\n");

            return 0;
        }
        if (!isset(self::FLAGS[$command])) {
            return $this->usage("unknown command \"{$command}\"");
        }
        $flags = [];
        foreach (\array_slice($argv, 1) as $arg) {
            if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $arg, $m) !== 1 || !\in_array($m[1], self::FLAGS[$command], true)) {
                return $this->usage("unknown option \"{$arg}\" for {$command}");
            }
            $flags[$m[1]] = $m[2] ?? '';
        }

        $sdkKey = $flags['sdk-key'] ?? null;
        if ($sdkKey === null) {
            $env = getenv('QUONFIG_BACKEND_SDK_KEY');
            $sdkKey = \is_string($env) ? $env : '';
        }
        $apiUrls = isset($flags['api-urls']) && $flags['api-urls'] !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $flags['api-urls'])), static fn(string $u): bool => $u !== ''))
            : Doctor::defaultApiUrls();
        $storePath = isset($flags['store-path']) && $flags['store-path'] !== '' ? $flags['store-path'] : null;

        if ($command === 'doctor') {
            $options = ['sdkKey' => $sdkKey, 'apiUrls' => $apiUrls];
            if ($storePath !== null) {
                $options['storePath'] = $storePath;
            }
            $report = Doctor::report($options);
            fwrite($this->out, isset($flags['json'])
                ? json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
                : Doctor::text($report));

            return $report['ok'] ? 0 : 1;
        }

        if ($sdkKey === '') {
            return $this->usage('no SDK key: pass --sdk-key or set QUONFIG_BACKEND_SDK_KEY');
        }
        if ($storePath === null) {
            return $this->usage('refresh needs --store-path: the directory your Client\'s storePath option names. APCu is not shared between the CLI and PHP-FPM, so a refresher can only feed requests through a file store');
        }
        $interval = (float) ($flags['interval'] ?? '60');
        if (!is_numeric($flags['interval'] ?? '60') || $interval < 1) {
            return $this->usage('--interval must be a number of seconds >= 1');
        }

        return $this->refresh($sdkKey, $apiUrls, $storePath, $interval);
    }

    /** @param list<string> $apiUrls */
    private function refresh(string $sdkKey, array $apiUrls, string $storePath, float $interval): int
    {
        $err = $this->err;
        $logger = new class ($err) extends AbstractLogger {
            /** @param resource $err */
            public function __construct(private $err) {}

            /**
             * @param mixed        $level
             * @param mixed        $message
             * @param array<mixed> $context
             */
            public function log($level, $message, array $context = []): void
            {
                if ($level !== LogLevel::DEBUG && (\is_string($message) || $message instanceof \Stringable)) {
                    fwrite($this->err, (\is_string($level) ? strtoupper($level) : 'LOG') . ' ' . $message . "\n");
                }
            }
        };

        $store = Stores::select($storePath, Stores::id($sdkKey, $apiUrls), $logger, 15);
        $delivery = new Delivery(
            new CurlTransport($sdkKey, $logger),
            $store,
            $logger,
            $apiUrls,
            new DeliveryConfig(lockWait: $this->lockWait),
            new SystemClock(),
        );
        $started = microtime(true);
        $record = $delivery->refresh();
        $fetched = $record?->fetchedAt !== null && $record->fetchedAt >= $started;
        $failed = $record?->failure !== null && $record->failure->lastFailureAt >= $started;
        if (!$fetched && !$failed) {
            // refresh() gave up on the store lock: nothing was fetched. Do
            // not stamp the heartbeat, so a wedged lock cannot keep requests
            // from refreshing (they take over once the heartbeat is stale).
            fwrite($this->err, \sprintf("quonfig refresh: failed: another process held the store lock for %.1fs; nothing was fetched\n", $this->lockWait));

            return 1;
        }
        if ($record?->envelope === null || ($record->failure !== null && $record->failure->lastFailureAt >= $started)) {
            fwrite($this->err, \sprintf(
                "quonfig refresh: failed%s\n",
                $record?->failure !== null ? ': ' . $record->failure->message : '',
            ));

            return 1;
        }
        $delivery->heartbeat($interval);
        fwrite($this->out, \sprintf(
            "quonfig refresh: %s holds generation %d from %s\n",
            $store->describe(),
            $record->generation,
            $record->resolvedFrom !== '' ? $record->resolvedFrom : 'delivery',
        ));

        return 0;
    }

    private function usage(string $message): int
    {
        fwrite($this->err, "quonfig: {$message}\n\n" . self::USAGE);

        return 2;
    }
}
