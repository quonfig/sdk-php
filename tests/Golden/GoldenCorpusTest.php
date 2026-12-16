<?php

declare(strict_types=1);

namespace Quonfig\Tests\Golden;

use PHPUnit\Framework\TestCase;

/**
 * Golden corpus replay (plan row .3l): integration-test-data
 * corpus/golden-v1, 20,000 cases x 8 reads, through the public client with
 * telemetry at default settings (see GoldenCorpus).
 *
 * The test pins the SHA-256 of sdk-php's OWN canonical output stream in
 * golden-v1.sha256. A change that alters any output of any read fails here.
 * If a change is meant to alter behaviour, run with QUONFIG_GOLDEN_DUMP
 * before and after, review the diff, and update the pin in the same PR.
 *
 * Differences from the corpus's expected outputs (sdk-go v2.2.1's answers)
 * are written to a report and never fail this test: they are triaged on
 * bead qfg-gqdob, with no exception list here.
 *
 * Env (read before the replay clears QUONFIG_* from the process):
 *   QUONFIG_GOLDEN_DUMP=path    write the full canonical stream to path
 *   QUONFIG_GOLDEN_REPORT=path  where the difference report goes
 *                               (default: <tmp>/sdk-php-golden-v1-report.txt)
 */
final class GoldenCorpusTest extends TestCase
{
    private const PIN_FILE = __DIR__ . '/golden-v1.sha256';

    public function testCanonicalDoubleLayout(): void
    {
        $cases = [
            [3.0, '3.0'], [0.5, '0.5'], [125.875, '125.875'], [9007199254740992.0, '9007199254740992.0'],
            [1e20, '100000000000000000000.0'], [1e21, '1e+21'], [1e300, '1e+300'], [1e-7, '1e-7'],
            [0.000001, '0.000001'], [-2.5, '-2.5'], [0.0, '0.0'], [0.1, '0.1'], [1.5e-10, '1.5e-10'],
            [123456789.125, '123456789.125'], [5e-324, '5e-324'], [1.7976931348623157e308, '1.7976931348623157e+308'],
        ];
        foreach ($cases as [$value, $text]) {
            self::assertSame($text, GoldenCorpus::canonicalDouble($value), var_export($value, true));
        }
    }

    public function testCanonicalJsonKeepsObjectsAndArraysApart(): void
    {
        self::assertSame('{}', GoldenCorpus::canonicalJson(new \stdClass()));
        self::assertSame('[]', GoldenCorpus::canonicalJson([]));
        self::assertSame('{"a":[1,2.5,{}],"b":3}', GoldenCorpus::canonicalJson(['b' => 3.0, 'a' => [1, 2.5, new \stdClass()]]));
        self::assertSame('"a/b<é>"', GoldenCorpus::canonicalJson('a/b<é>'));
    }

    public function testGoldenV1ReplayMatchesOwnPin(): void
    {
        $dumpPath = getenv('QUONFIG_GOLDEN_DUMP');
        $reportPath = getenv('QUONFIG_GOLDEN_REPORT');
        $reportPath = \is_string($reportPath) && $reportPath !== '' ? $reportPath : sys_get_temp_dir() . '/sdk-php-golden-v1-report.txt';

        // The replay holds three clients, each with a full 60s telemetry
        // window for 20,000 distinct contexts: ~100 MB at peak, over the
        // 128M CLI default once the other suites have run. Raised for this
        // test only, so the rest of the run keeps the default as a canary.
        $memoryLimit = ini_get('memory_limit');
        ini_set('memory_limit', '512M');
        try {
            $result = GoldenCorpus::replay();
        } finally {
            if (\is_string($memoryLimit)) {
                ini_set('memory_limit', $memoryLimit);
            }
        }
        $stream = GoldenCorpus::streamText($result['lines']);
        $hash = hash('sha256', $stream);

        if (\is_string($dumpPath) && $dumpPath !== '') {
            file_put_contents($dumpPath, $stream);
        }
        file_put_contents($reportPath, GoldenCorpus::report($result));
        fwrite(STDERR, \sprintf(
            "\n[golden-v1] %d cases, %d reads, %d telemetry POSTs, sha256 %s; %d reads differ from the reference (report: %s); peak memory %d MB\n",
            $result['cases'],
            $result['reads'],
            $result['posts'],
            $hash,
            \count($result['diffs']),
            $reportPath,
            intdiv(memory_get_peak_usage(), 1 << 20),
        ));

        // The data the pin was made on.
        self::assertSame(GoldenCorpus::CASES_SHA256, $result['casesSha256'], 'cases.jsonl changed: check out the integration-test-data tag pinned in .github/workflows/test.yaml');
        self::assertSame(20_000, $result['cases'], 'every corpus case replayed');
        self::assertSame(160_000, $result['reads'], 'every read replayed');
        self::assertGreaterThanOrEqual(1, $result['posts'], 'the telemetry sink received no POST: the replay did not run with telemetry on');

        self::assertFileExists(self::PIN_FILE, 'no pinned hash: record this run\'s sha256 in tests/Golden/golden-v1.sha256');
        $pinned = trim((string) file_get_contents(self::PIN_FILE));
        self::assertSame($pinned, $hash, 'sdk-php golden-v1 output stream changed (set QUONFIG_GOLDEN_DUMP to diff it)');
    }
}
