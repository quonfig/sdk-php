<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Evaluator\Regex;

/**
 * The PCRE dialect probe (plan section 7, D15): every pattern the Quonfig
 * regex dialect accepts (ITD tests/regex/dialect.yaml) must match exactly
 * the subjects Go's RE2 matches. regex-dialect-probe.json holds Go's
 * answers; this test runs the same patterns through the SDK's PCRE path.
 */
final class RegexDialectProbeTest extends TestCase
{
    public function testPcreAgreesWithRe2OnEveryAcceptedPattern(): void
    {
        $fixture = self::fixture();
        $mismatches = [];
        foreach ($fixture['results'] as $row) {
            foreach ($fixture['subjects'] as $i => $subject) {
                $got = Regex::matches($row['pattern'], $subject);
                if ($got !== $row['matches'][$i]) {
                    $mismatches[] = \sprintf('%s on %s: RE2 %s, PCRE %s', json_encode($row['pattern']), json_encode($subject), var_export($row['matches'][$i], true), var_export($got, true));
                }
            }
        }
        self::assertSame([], $mismatches);
    }

    public function testTheProbeCoversExactlyTheDialectAcceptList(): void
    {
        $root = getenv('QUONFIG_ITD_DIR');
        $root = \is_string($root) && $root !== '' ? $root : \dirname(__DIR__, 4) . '/integration-test-data';
        $yamlPath = $root . '/tests/regex/dialect.yaml';
        if (!is_file($yamlPath)) {
            self::fail("{$yamlPath} not found: check out integration-test-data next to sdk-php or set QUONFIG_ITD_DIR");
        }
        $yaml = (string) file_get_contents($yamlPath);
        $accept = explode("\nreject:\n", explode("\naccept:\n", $yaml, 2)[1] ?? '', 2)[0];
        preg_match_all("/^\\s*-\\s*\\{\\s*pattern:\\s*'((?:[^']|'')*)'/m", $accept, $m);
        $patterns = array_map(static fn(string $p): string => str_replace("''", "'", $p), $m[1]);

        self::assertNotEmpty($patterns);
        self::assertSame($patterns, array_column(self::fixture()['results'], 'pattern'));
    }

    /** @return array{subjects: list<string>, results: list<array{pattern: string, matches: list<bool>}>} */
    private static function fixture(): array
    {
        /** @var array{subjects: list<string>, results: list<array{pattern: string, matches: list<bool>}>} */
        return json_decode((string) file_get_contents(__DIR__ . '/regex-dialect-probe.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
