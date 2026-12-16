<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/**
 * A strict reader for the YAML subset the integration-test-data chaos
 * scenarios use: block mappings and sequences, `- key: value` items, plain,
 * single- and double-quoted scalars, `|` literal blocks, `[]`, `{}`, and
 * comments.
 *
 * It exists so the failover-chaos harness needs no YAML package or PECL
 * extension (the SDK's dependencies are fixed by plan D7). Anything outside
 * the subset (anchors, aliases, tags, flow collections, folded blocks, tabs,
 * duplicate keys, a bad indent) throws YamlError rather than being guessed
 * at, so a scenario that grows a new construct fails the run loudly.
 * tests/Unit/Chaos/YamlTest.php parses every pinned scenario.
 */
final class Yaml
{
    /** @var array<int, string> */
    private array $lines;

    private int $i = 0;

    private function __construct(string $text, private readonly string $source)
    {
        $this->lines = explode("\n", str_replace("\r\n", "\n", $text));
    }

    /** @return array<mixed> */
    public static function parseFile(string $path): array
    {
        $text = @file_get_contents($path);
        if (!\is_string($text)) {
            throw new YamlError("cannot read {$path}");
        }

        return self::parse($text, $path);
    }

    /** @return array<mixed> */
    public static function parse(string $text, string $source = 'yaml'): array
    {
        $p = new self($text, $source);
        $line = $p->peek();
        if ($line === null) {
            return [];
        }
        if ($line[1] === '---') {
            ++$p->i;
            $line = $p->peek();
            if ($line === null) {
                return [];
            }
        }
        if ($line[0] !== 0) {
            $p->fail('the document must start at column 0');
        }
        $value = $p->node(0);
        if (($rest = $p->peek()) !== null) {
            $p->fail("unexpected content at indent {$rest[0]}: {$rest[1]}");
        }
        if (!\is_array($value)) {
            $p->fail('the document is not a mapping or sequence');
        }

        return $value;
    }

    /**
     * The next significant line, comments stripped: [indent, text], or null
     * at the end. Does not consume it.
     *
     * @return array{int, string}|null
     */
    private function peek(): ?array
    {
        while ($this->i < \count($this->lines)) {
            $raw = $this->lines[$this->i];
            if (preg_match('/^( *)\t/', $raw) === 1) {
                $this->fail('tab indentation is not supported');
            }
            $text = rtrim(self::stripComment($raw));
            if (trim($text) === '') {
                ++$this->i;

                continue;
            }
            $indent = \strlen($text) - \strlen(ltrim($text, ' '));

            return [$indent, ltrim($text, ' ')];
        }

        return null;
    }

    /** A block node (mapping or sequence) whose lines are at $indent. */
    private function node(int $indent): mixed
    {
        $line = $this->peek();
        if ($line === null) {
            return null;
        }
        if ($line[0] !== $indent) {
            $this->fail("bad indentation (expected {$indent}, got {$line[0]})");
        }

        return self::isItem($line[1]) ? $this->sequence($indent) : $this->mapping($indent);
    }

    /** @return list<mixed> */
    private function sequence(int $indent): array
    {
        $out = [];
        while (($line = $this->peek()) !== null && $line[0] === $indent && self::isItem($line[1])) {
            $rest = ltrim(substr($line[1], 1), ' ');
            if ($rest === '') {
                ++$this->i;
                $next = $this->peek();
                $out[] = $next !== null && $next[0] > $indent ? $this->node($next[0]) : null;

                continue;
            }
            $contentIndent = $indent + (\strlen($line[1]) - \strlen($rest));
            if (self::splitKey($rest) !== null) {
                // "- key: value": a mapping whose keys sit at the item's
                // content column. Re-read this line as its first key.
                $this->lines[$this->i] = str_repeat(' ', $contentIndent) . $rest;
                $out[] = $this->mapping($contentIndent);

                continue;
            }
            ++$this->i;
            $out[] = $this->value($rest, $indent);
        }
        if ($line !== null && $line[0] > $indent) {
            $this->fail("bad indentation (expected {$indent}, got {$line[0]}): {$line[1]}");
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function mapping(int $indent): array
    {
        $out = [];
        while (($line = $this->peek()) !== null && $line[0] === $indent && !self::isItem($line[1])) {
            $kv = self::splitKey($line[1]);
            if ($kv === null) {
                $this->fail("expected \"key: value\": {$line[1]}");
            }
            [$key, $rest] = $kv;
            if (\array_key_exists($key, $out)) {
                $this->fail("duplicate key \"{$key}\"");
            }
            ++$this->i;
            if ($rest === '') {
                $next = $this->peek();
                if ($next !== null && ($next[0] > $indent || ($next[0] === $indent && self::isItem($next[1])))) {
                    $out[$key] = $this->node($next[0]);
                } else {
                    $out[$key] = null;
                }

                continue;
            }
            $out[$key] = $this->value($rest, $indent);
        }
        if ($line !== null && $line[0] > $indent) {
            $this->fail("bad indentation (expected {$indent}, got {$line[0]}): {$line[1]}");
        }

        return $out;
    }

    /** An inline value (after "key: " or "- "); $parent is the owning line's indent. */
    private function value(string $text, int $parent): mixed
    {
        if ($text === '|' || $text === '|-') {
            return $this->literal($parent, $text === '|-');
        }
        if ($text === '[]' || $text === '{}') {
            return [];
        }

        return $this->scalar($text);
    }

    /** A `|` block: raw lines indented past $parent, comments kept. */
    private function literal(int $parent, bool $strip): string
    {
        $body = [];
        $blockIndent = null;
        while ($this->i < \count($this->lines)) {
            $raw = $this->lines[$this->i];
            if (trim($raw) === '') {
                $body[] = '';
                ++$this->i;

                continue;
            }
            $indent = \strlen($raw) - \strlen(ltrim($raw, ' '));
            if ($indent <= $parent) {
                break;
            }
            $blockIndent ??= $indent;
            if ($indent < $blockIndent) {
                $this->fail('a literal block line is less indented than its first line');
            }
            $body[] = rtrim(substr($raw, $blockIndent), "\r");
            ++$this->i;
        }
        while ($body !== [] && end($body) === '') {
            array_pop($body);
        }
        $text = implode("\n", $body);

        return $strip || $text === '' ? $text : $text . "\n";
    }

    private function scalar(string $text): mixed
    {
        $first = $text[0];
        if ($first === '"') {
            return $this->doubleQuoted($text);
        }
        if ($first === "'") {
            if (preg_match("/^'((?:[^']|'')*)'$/", $text, $m) !== 1) {
                $this->fail("bad single-quoted string: {$text}");
            }

            return str_replace("''", "'", $m[1]);
        }
        if (\in_array($first, ['&', '*', '!', '[', '{', '>', '|', '%', '@', '`', '?'], true)) {
            $this->fail("unsupported YAML construct: {$text}");
        }

        return match (true) {
            \in_array($text, ['~', 'null', 'Null', 'NULL'], true) => null,
            \in_array($text, ['true', 'True', 'TRUE'], true) => true,
            \in_array($text, ['false', 'False', 'FALSE'], true) => false,
            preg_match('/^[-+]?(0|[1-9][0-9]*)$/', $text) === 1 => (int) $text,
            preg_match('/^[-+]?([0-9]+\.[0-9]*|\.[0-9]+)([eE][-+]?[0-9]+)?$/', $text) === 1 => (float) $text,
            default => $text,
        };
    }

    private function doubleQuoted(string $text): string
    {
        $out = '';
        $n = \strlen($text);
        for ($k = 1; $k < $n; ++$k) {
            $c = $text[$k];
            if ($c === '"') {
                if ($k !== $n - 1) {
                    $this->fail("content after a closing quote: {$text}");
                }

                return $out;
            }
            if ($c !== '\\') {
                $out .= $c;

                continue;
            }
            $e = $text[++$k] ?? '';
            $out .= match ($e) {
                '\\' => '\\',
                '"' => '"',
                '/' => '/',
                'n' => "\n",
                't' => "\t",
                'r' => "\r",
                '0' => "\0",
                ' ' => ' ',
                default => $this->fail("unsupported escape \\{$e} in {$text}"),
            };
        }
        $this->fail("unterminated double-quoted string: {$text}");
    }

    private static function isItem(string $text): bool
    {
        return $text === '-' || str_starts_with($text, '- ');
    }

    /**
     * Split "key: rest" (a plain or quoted key). Null when the text is not a
     * mapping entry.
     *
     * @return array{string, string}|null
     */
    private static function splitKey(string $text): ?array
    {
        if (preg_match('/^("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|[^\'"#:\s][^:#]*?)\s*:(?:\s+(.*))?$/', $text, $m) !== 1) {
            return null;
        }
        $key = $m[1];
        if ($key[0] === '"' || $key[0] === "'") {
            $key = str_replace(['\\"', "''"], ['"', "'"], substr($key, 1, -1));
        }

        return [$key, trim($m[2] ?? '')];
    }

    /** Drop a `#` comment that starts a line or follows whitespace, outside quotes. */
    private static function stripComment(string $line): string
    {
        $quote = null;
        $n = \strlen($line);
        for ($k = 0; $k < $n; ++$k) {
            $c = $line[$k];
            if ($quote === '"') {
                if ($c === '\\') {
                    ++$k;
                } elseif ($c === '"') {
                    $quote = null;
                }
            } elseif ($quote === "'") {
                if ($c === "'") {
                    $quote = null;
                }
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '#' && ($k === 0 || $line[$k - 1] === ' ')) {
                return substr($line, 0, $k);
            }
        }

        return $line;
    }

    private function fail(string $why): never
    {
        throw new YamlError(\sprintf('%s:%d: %s', $this->source, $this->i + 1, $why));
    }
}
