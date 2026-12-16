<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Chaos;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quonfig\Chaos\Yaml;
use Quonfig\Chaos\YamlError;
use Quonfig\Tests\Support\Itd;

final class YamlTest extends TestCase
{
    public function testParsesTheScenarioSubset(): void
    {
        $doc = Yaml::parse(<<<'YAML'
            # a comment line
            function: failover
            tests:
              - name: "f01 primary refused — fails over"
                description: |
                  Line one: has a colon.
                  # not a comment inside a block

                  Line three.
                setup:
                  sdk: any
                  wall_clock_seconds: 15
                  ratio: 1.5
                  flag: true
                  nothing: ~
                  upstreams:
                    - role: primary
                      generation: 41
                    - role: secondary
                      generation: -2
                chaos:
                  - at_ms: 0
                    inject:
                      name: primary_dead   # trailing comment
                      primary_refused_ms: 15000
                expectations:
                  - within_ms: 4000
                    assert: "client.sdkLog('warn', /\\[quonfig\\] init/) == 0"
                  - within_ms: 9
                    assert: 'it''s # not a comment'
                empty_list: []
                empty_map: {}
            YAML);

        self::assertSame('failover', $doc['function']);
        $t = $doc['tests'][0];
        self::assertSame('f01 primary refused — fails over', $t['name']);
        self::assertSame("Line one: has a colon.\n# not a comment inside a block\n\nLine three.\n", $t['description']);
        self::assertSame(['sdk' => 'any', 'wall_clock_seconds' => 15, 'ratio' => 1.5, 'flag' => true, 'nothing' => null, 'upstreams' => [
            ['role' => 'primary', 'generation' => 41],
            ['role' => 'secondary', 'generation' => -2],
        ]], $t['setup']);
        self::assertSame([['at_ms' => 0, 'inject' => ['name' => 'primary_dead', 'primary_refused_ms' => 15000]]], $t['chaos']);
        self::assertSame("client.sdkLog('warn', /\\[quonfig\\] init/) == 0", $t['expectations'][0]['assert']);
        self::assertSame("it's # not a comment", $t['expectations'][1]['assert']);
        self::assertSame([], $t['empty_list']);
        self::assertSame([], $t['empty_map']);
    }

    public function testSequenceAtTheSameIndentAsItsKey(): void
    {
        self::assertSame(['a' => ['x', 'y'], 'b' => 1], Yaml::parse("a:\n- x\n- y\nb: 1\n"));
    }

    /** @return iterable<string, array{string}> */
    public static function unsupported(): iterable
    {
        yield 'anchor' => ["a: &x 1\n"];
        yield 'alias' => ["a: *x\n"];
        yield 'tag' => ["a: !!str 1\n"];
        yield 'flow list' => ["a: [1, 2]\n"];
        yield 'flow map' => ["a: {b: 1}\n"];
        yield 'tab indent' => ["a:\n\tb: 1\n"];
        yield 'duplicate key' => ["a: 1\na: 2\n"];
        yield 'bad indent' => ["a:\n    b: 1\n  c: 2\n"];
        yield 'folded block' => ["a: >\n  x\n"];
        yield 'unterminated quote' => ["a: \"x\n"];
    }

    #[DataProvider('unsupported')]
    public function testRejectsWhatItDoesNotImplement(string $yaml): void
    {
        $this->expectException(YamlError::class);
        Yaml::parse($yaml);
    }

    /** @return iterable<string, array{string}> */
    public static function scenarioFiles(): iterable
    {
        foreach (['f01-primary-refused', 'f02-primary-hang', 'f03-primary-slow', 'f04-recover', 'f05-sse-no-failover'] as $f) {
            yield $f => ["chaos/scenarios-failover/{$f}.yaml"];
        }
        foreach (['o01-secondary-newer', 'o02-secondary-older', 'o03-late-primary-heals', 'o04-same-gen-noop', 'o05-secondary-newer-heals'] as $f) {
            yield $f => ["chaos/scenarios-ordering/{$f}.yaml"];
        }
    }

    #[DataProvider('scenarioFiles')]
    public function testParsesEveryPinnedFailoverAndOrderingScenario(string $relative): void
    {
        $doc = Yaml::parseFile(Itd::path($relative));
        self::assertContains($doc['function'], ['failover', 'ordering']);
        self::assertNotEmpty($doc['tests']);
        foreach ($doc['tests'] as $run) {
            self::assertIsString($run['name']);
            self::assertIsString($run['description']);
            self::assertIsInt($run['setup']['wall_clock_seconds']);
            self::assertNotEmpty($run['expectations']);
            foreach ($run['expectations'] as $exp) {
                self::assertIsInt($exp['within_ms']);
                self::assertIsString($exp['assert']);
                self::assertStringStartsWith('client.', $exp['assert']);
            }
            foreach ($run['chaos'] ?? [] as $ev) {
                self::assertIsInt($ev['at_ms']);
                self::assertIsArray($ev['inject']);
            }
        }
    }

    public function testPinnedScenarioValuesSpotCheck(): void
    {
        $f01 = Yaml::parseFile(Itd::path('chaos/scenarios-failover/f01-primary-refused.yaml'))['tests'][0];
        self::assertSame(['name' => 'primary_dead', 'primary_refused_ms' => 15000], $f01['chaos'][0]['inject']);
        self::assertSame(
            "client.sdkLog('warn', /\\[quonfig\\] init/) == 0 AND client.sdkLog('error', /\\[quonfig\\] init/) == 0",
            $f01['expectations'][2]['assert'],
        );
        self::assertSame(['within_ms' => 15000, 'after_ms' => 4000, 'must_hold_for_ms' => 10000, 'assert' => 'client.ready() == true'], $f01['expectations'][1]);

        $o01 = Yaml::parseFile(Itd::path('chaos/scenarios-ordering/o01-secondary-newer.yaml'))['tests'][0];
        self::assertSame([['role' => 'primary', 'generation' => 41], ['role' => 'secondary', 'generation' => 42]], $o01['setup']['upstreams']);
    }
}
