<?php

declare(strict_types=1);

namespace Quonfig\Tests\Golden;

use Psr\Log\NullLogger;
use Quonfig\BoundClient;
use Quonfig\Client;
use Quonfig\Exception\DecryptionError;
use Quonfig\Exception\EnvVarParseError;
use Quonfig\Exception\MissingDefaultError;
use Quonfig\Exception\MissingEnvVarError;
use Quonfig\Exception\TypeMismatchError;
use Quonfig\Tests\Support\HttpStub;
use Quonfig\Tests\Support\Itd;

/**
 * Replay of the shared golden evaluation corpus
 * (integration-test-data corpus/golden-v1, see its README) through the
 * PUBLIC Quonfig\Client, producing this SDK's canonical output stream.
 * A port of sdk-ruby's test/golden/golden_corpus.rb.
 *
 * - One datadir client per distinct global context, telemetry at default
 *   settings: the SDK key 123-production-golden-SDK and telemetryUrl
 *   pointing at a local sink that answers 200. The SDK's own telemetry
 *   runs (under the CLI SAPI, the in-process aggregator); close() flushes.
 * - Context tiers are passed separately, so the SDK's merge rule runs:
 *   global -> the globalContext option, block -> withContext(block), local
 *   -> the per-call context (on the bound client when there is a block).
 * - No default on any read, onNoDefault "error" (the default): the failure
 *   class comes from the public exception, mapped as integration-test-data
 *   generators/src/shared/error-mapping.ts PHP_ERRORS does.
 *
 * Nothing here resolves, coerces or merges on the SDK's behalf. Expected
 * outputs and the SDK's outputs are rendered by the same canonical
 * renderer and compared as text, which is structural equality: objects by
 * key set ({} is not []), arrays in order, numbers by value.
 */
final class GoldenCorpus
{
    public const SDK_KEY = '123-production-golden-SDK';

    /** SHA-256 of the decompressed cases.jsonl, from the corpus README's coverage section. */
    public const CASES_SHA256 = '4f094fd30b637a4ddec4ec86dc437ba771d025b1ec9adc7f504ffe97aa895e19';

    private const ERROR_CLASSES = [
        MissingDefaultError::class => 'missing_default',
        TypeMismatchError::class => 'type_mismatch',
        EnvVarParseError::class => 'unable_to_coerce_env_var',
        MissingEnvVarError::class => 'missing_env_var',
        DecryptionError::class => 'unable_to_decrypt',
    ];

    private const GETTERS = [
        'STRING' => 'getString',
        'INT' => 'getInt',
        'BOOLEAN' => 'getBool',
        'DOUBLE' => 'getFloat',
        'STRING_LIST' => 'getStringList',
        'DURATION' => 'getDuration',
        'JSON' => 'getJson',
    ];

    /** 2^53: whole numbers up to it are written as integers. */
    private const MAX_SAFE = 9007199254740992.0;

    private function __construct() {}

    public static function corpusDir(): string
    {
        return \dirname(Itd::path('corpus/golden-v1/cases.jsonl.gz'));
    }

    /**
     * Run every case.
     *
     * @return array{lines: list<string>, diffs: list<array{id: string, key: string, read: string, shape: string, actual: string, expected: string}>, reads: int, cases: int, posts: int, casesSha256: string}
     */
    public static function replay(): array
    {
        $dir = self::corpusDir();
        if (!\extension_loaded('zlib')) {
            // gzopen() would be a fatal error mid-run; say what is missing.
            throw new \RuntimeException('the golden corpus replay needs ext-zlib (dev only) to read cases.jsonl.gz');
        }
        // Streamed line by line: the decompressed corpus is ~40 MB.
        $gz = gzopen($dir . '/cases.jsonl.gz', 'rb');
        if ($gz === false) {
            throw new \RuntimeException('could not open cases.jsonl.gz');
        }
        $casesHash = hash_init('sha256');
        $nextLine = static function () use ($gz, $casesHash): ?string {
            $line = gzgets($gz);
            if ($line === false) {
                return null;
            }
            hash_update($casesHash, $line);

            return rtrim($line, "\n");
        };

        $header = self::decodeAssoc($nextLine() ?? '');
        $savedEnv = self::prepareEnv($header);
        $sink = HttpStub::always(200);
        /** @var array<string, Client> $clients */
        $clients = [];
        $lines = [];
        $diffs = [];
        $reads = 0;
        $posts = 0;
        try {
            while (($row = $nextLine()) !== null) {
                if ($row === '') {
                    continue;
                }
                // Contexts decode to assoc arrays (what a caller passes);
                // expected outputs decode to objects, so {} stays distinct
                // from [].
                $case = self::decodeAssoc($row);
                $expectedCase = json_decode($row, false, 512, JSON_THROW_ON_ERROR);
                \assert($expectedCase instanceof \stdClass);
                $id = (string) $case['id'];
                $key = (string) $case['key'];
                $outputs = self::runCase($case, $header, $dir, $sink->url(), $clients);
                $stream = [$id];
                foreach ($expectedCase->reads as $i => $read) {
                    ++$reads;
                    $type = isset($read->type) ? (string) $read->type : null;
                    $label = $read->function === 'enabled' ? 'enabled' : "get {$type}";
                    $out = $outputs[$i];
                    if (isset($read->expected_one_of)) {
                        $allowed = array_map(static fn(mixed $e): string => self::renderExpected($type, $e), $read->expected_one_of);
                        if (\in_array($out, $allowed, true)) {
                            $stream[] = 'one_of';
                        } else {
                            $stream[] = $out;
                            $diffs[] = self::diff($id, $key, $label, $out, $allowed, true);
                        }
                    } else {
                        $stream[] = $out;
                        $expected = self::renderExpected($type, $read->expected);
                        if ($expected !== $out) {
                            $diffs[] = self::diff($id, $key, $label, $out, [$expected], false);
                        }
                    }
                }
                $lines[] = implode("\t", $stream);
            }
        } finally {
            foreach ($clients as $client) {
                $client->close(); // flushes telemetry synchronously
            }
            $posts = $sink->countRequests('POST');
            $sink->stop();
            gzclose($gz);
            self::restoreEnv($savedEnv);
        }

        return ['lines' => $lines, 'diffs' => $diffs, 'reads' => $reads, 'cases' => \count($lines), 'posts' => $posts, 'casesSha256' => hash_final($casesHash)];
    }

    /** @param list<string> $lines */
    public static function streamText(array $lines): string
    {
        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * Differences from the reference, grouped by shape (largest group first).
     *
     * @param array{diffs: list<array{id: string, key: string, read: string, shape: string, actual: string, expected: string}>, reads: int, cases: int} $result
     */
    public static function report(array $result): string
    {
        $out = \sprintf("sdk-php vs golden-v1 reference: %d differing reads out of %d (%d cases)\n", \count($result['diffs']), $result['reads'], $result['cases']);
        $groups = [];
        foreach ($result['diffs'] as $d) {
            $groups[$d['shape']][] = $d;
        }
        uksort($groups, static fn(string $a, string $b): int => [\count($groups[$b]), $a] <=> [\count($groups[$a]), $b]);
        foreach ($groups as $shape => $ds) {
            $out .= "\n## {$shape}: " . \count($ds) . " reads\n";
            foreach (\array_slice($ds, 0, 3) as $d) {
                $out .= "  example {$d['id']} key {$d['key']} {$d['read']}: sdk-php {$d['actual']} expected {$d['expected']}\n";
            }
            $out .= '  ids: ' . implode(' ', array_values(array_unique(array_column($ds, 'id')))) . "\n";
        }

        return $out;
    }

    /**
     * Header env vars set, unset_env_vars and every QUONFIG_* variable
     * cleared, for the whole replay. Returns what to restore.
     *
     * @param array<mixed> $header
     *
     * @return array<string, string|false>
     */
    private static function prepareEnv(array $header): array
    {
        $saved = [];
        $set = static function (string $name, ?string $value) use (&$saved): void {
            if (!\array_key_exists($name, $saved)) {
                $saved[$name] = getenv($name);
            }
            putenv($value === null ? $name : "{$name}={$value}");
        };
        foreach (array_keys(getenv()) as $name) {
            if (str_starts_with((string) $name, 'QUONFIG_')) {
                $set((string) $name, null);
            }
        }
        foreach ((array) ($header['env_vars'] ?? []) as $name => $value) {
            $set((string) $name, (string) $value);
        }
        foreach ((array) ($header['unset_env_vars'] ?? []) as $name) {
            $set((string) $name, null);
        }

        return $saved;
    }

    /** @param array<string, string|false> $saved */
    private static function restoreEnv(array $saved): void
    {
        foreach ($saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    /**
     * @param array<mixed> $case
     * @param array<mixed> $header
     * @param array<string, Client> $clients
     *
     * @return list<string> one canonical output per read
     */
    private static function runCase(array $case, array $header, string $dir, string $sinkUrl, array &$clients): array
    {
        $contexts = (array) ($case['contexts'] ?? []);
        $client = self::clientFor($contexts, $header, $dir, $sinkUrl, $clients);
        $key = (string) $case['key'];
        $local = \array_key_exists('local', $contexts) ? (array) $contexts['local'] : null;
        $reader = \array_key_exists('block', $contexts) ? $client->withContext((array) $contexts['block']) : $client;

        $outputs = [];
        foreach ((array) $case['reads'] as $read) {
            \assert(\is_array($read));
            if ($read['function'] === 'enabled') {
                $value = $local === null ? $reader->isEnabled($key) : $reader->isEnabled($key, $local);
                $outputs[] = '{"value":' . ($value ? 'true' : 'false') . '}';
            } else {
                $outputs[] = self::typedRead((string) $read['type'], $key, $reader, $local);
            }
        }

        return $outputs;
    }

    /**
     * @param array<mixed> $contexts
     * @param array<mixed> $header
     * @param array<string, Client> $clients
     */
    private static function clientFor(array $contexts, array $header, string $dir, string $sinkUrl, array &$clients): Client
    {
        $hasGlobal = \array_key_exists('global', $contexts);
        $cacheKey = $hasGlobal ? json_encode($contexts['global'], JSON_THROW_ON_ERROR) : '-';
        if (!isset($clients[$cacheKey])) {
            $options = [
                'datadir' => $dir . '/' . (string) $header['workspace'],
                'environment' => (string) $header['environment'],
                'sdkKey' => self::SDK_KEY,
                'telemetryUrl' => $sinkUrl,
                // Per-SDK warning text is not part of the canonical output.
                'logger' => new NullLogger(),
            ];
            if ($hasGlobal) {
                $options['globalContext'] = (array) $contexts['global'];
            }
            $clients[$cacheKey] = new Client($options);
        }

        return $clients[$cacheKey];
    }

    /** @param array<string, array<string, mixed>>|null $local */
    private static function typedRead(string $type, string $key, Client|BoundClient $reader, ?array $local): string
    {
        $getter = self::GETTERS[$type] ?? throw new \UnexpectedValueException("unknown read type {$type}");
        try {
            $value = $local === null ? $reader->{$getter}($key) : $reader->{$getter}($key, $local);
        } catch (\Throwable $e) {
            $class = 'exception:' . $e::class;
            foreach (self::ERROR_CLASSES as $exception => $name) {
                if ($e instanceof $exception) {
                    $class = $name;
                    break;
                }
            }

            return self::renderError($class);
        }

        return self::renderFound($type, $value);
    }

    /** The canonical text of an expected output, through the same renderer as the SDK's. */
    private static function renderExpected(?string $type, mixed $expected): string
    {
        if ($expected instanceof \stdClass) {
            if (property_exists($expected, 'found')) {
                if ($expected->found === true && property_exists($expected, 'value') && $type !== null) {
                    return self::renderFound($type, $expected->value);
                }
                if ($expected->found === false && isset($expected->error) && \is_string($expected->error)) {
                    return self::renderError($expected->error);
                }
            } elseif (property_exists($expected, 'value') && \is_bool($expected->value)) {
                return '{"value":' . ($expected->value ? 'true' : 'false') . '}';
            }
        }

        // A shape this replay does not know: never equal to an SDK output.
        return 'unrecognized expected ' . self::canonicalJson($expected);
    }

    private static function renderFound(string $type, mixed $value): string
    {
        $text = $type === 'DOUBLE' && (\is_float($value) || \is_int($value))
            ? self::canonicalDouble((float) $value)
            : self::canonicalJson($value);

        return '{"found":true,"value":' . $text . '}';
    }

    private static function renderError(string $class): string
    {
        return '{"found":false,"error":' . json_encode($class, JSON_THROW_ON_ERROR) . '}';
    }

    /**
     * Canonical JSON (corpus README, "JSON values"): keys sorted, no
     * whitespace, whole numbers within +/-2^53 as integers, other numbers
     * as canonical doubles. A PHP list is an array; any other array, and
     * any stdClass, is an object.
     */
    public static function canonicalJson(mixed $value): string
    {
        if ($value instanceof \stdClass) {
            return self::canonicalObject(get_object_vars($value));
        }
        if (\is_array($value)) {
            return array_is_list($value)
                ? '[' . implode(',', array_map(self::canonicalJson(...), $value)) . ']'
                : self::canonicalObject($value);
        }
        if (\is_float($value)) {
            if (is_finite($value) && $value === floor($value) && abs($value) <= self::MAX_SAFE) {
                return $value == 0.0 ? '0' : \sprintf('%.0f', $value);
            }

            return self::canonicalDouble($value);
        }

        return match (true) {
            $value === null => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value) => (string) $value,
            \is_string($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            default => 'unsupported ' . get_debug_type($value),
        };
    }

    /** @param array<mixed> $object */
    private static function canonicalObject(array $object): string
    {
        $members = [];
        foreach ($object as $k => $v) {
            $members[(string) $k] = $v;
        }
        uksort($members, static fn(string $a, string $b): int => strcmp($a, $b));
        $parts = [];
        foreach ($members as $k => $v) {
            $parts[] = json_encode((string) $k, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ':' . self::canonicalJson($v);
        }

        return '{' . implode(',', $parts) . '}';
    }

    /**
     * Shortest round-trip digits laid out as ECMAScript
     * Number.prototype.toString, with ".0" appended when that form has
     * neither "." nor "e": 3.0, 0.5, 1e+21, 1e-7, 0.000001, -2.5, 0.0.
     */
    public static function canonicalDouble(float $value): string
    {
        if (!is_finite($value)) {
            return 'non-finite ' . var_export($value, true);
        }
        if ($value == 0.0) {
            return '0.0';
        }
        $sign = $value < 0 ? '-' : '';
        [$digits, $n] = self::shortestDigits(abs($value));
        $k = \strlen($digits);
        if ($k <= $n && $n <= 21) {
            $s = $digits . str_repeat('0', $n - $k);
        } elseif (0 < $n && $n <= 21) {
            $s = substr($digits, 0, $n) . '.' . substr($digits, $n);
        } elseif (-6 < $n && $n <= 0) {
            $s = '0.' . str_repeat('0', -$n) . $digits;
        } else {
            $e = $n - 1;
            $exp = 'e' . ($e < 0 ? '-' : '+') . abs($e);
            $s = $k === 1 ? $digits . $exp : $digits[0] . '.' . substr($digits, 1) . $exp;
        }
        if (!str_contains($s, '.') && !str_contains($s, 'e')) {
            $s .= '.0';
        }

        return $sign . $s;
    }

    /**
     * [digits, n] with value = 0.digits x 10^n: the fewest significant
     * digits that parse back to the same binary64, no trailing zeros.
     *
     * @return array{string, int}
     */
    private static function shortestDigits(float $abs): array
    {
        for ($precision = 1; $precision <= 17; ++$precision) {
            $text = \sprintf('%.' . ($precision - 1) . 'e', $abs);
            if ((float) $text === $abs) {
                break;
            }
        }
        if (preg_match('/^(\d)(?:\.(\d+))?e([+-]\d+)$/', $text, $m) !== 1) {
            throw new \UnexpectedValueException("unexpected %e output {$text}");
        }
        $digits = rtrim($m[1] . ($m[2] ?? ''), '0');

        return [$digits === '' ? '0' : $digits, (int) $m[3] + 1];
    }

    /**
     * @param list<string> $expected
     *
     * @return array{id: string, key: string, read: string, shape: string, actual: string, expected: string}
     */
    private static function diff(string $id, string $key, string $label, string $actual, array $expected, bool $oneOf): array
    {
        $classes = array_values(array_unique(array_map(self::outcomeClass(...), $expected)));
        sort($classes);
        $shape = "{$label}: sdk-php " . self::outcomeClass($actual) . ' / expected ' . ($oneOf ? 'one_of ' : '') . implode('|', $classes);

        return ['id' => $id, 'key' => $key, 'read' => $label, 'shape' => $shape, 'actual' => $actual, 'expected' => ($oneOf ? 'one_of ' : '') . implode(' | ', $expected)];
    }

    private static function outcomeClass(string $rendered): string
    {
        $out = json_decode($rendered, true);
        if (!\is_array($out)) {
            return 'unparseable';
        }
        if (!\array_key_exists('found', $out)) {
            return 'value ' . json_encode($out['value'] ?? null);
        }

        return $out['found'] === true ? 'found' : (string) ($out['error'] ?? '?');
    }

    /** @return array<mixed> */
    private static function decodeAssoc(string $json): array
    {
        $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($value)) {
            throw new \UnexpectedValueException('corpus line is not a JSON object');
        }

        return $value;
    }
}
