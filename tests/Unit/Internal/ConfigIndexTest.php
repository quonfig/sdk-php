<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Envelope\Config;
use Quonfig\Internal\Envelope\ConfigIndex;
use Quonfig\Tests\Support\FakeTransport;

/** The lazily decoded config index stored in the snapshot store. */
final class ConfigIndexTest extends TestCase
{
    private static function index(): ConfigIndex
    {
        $a = FakeTransport::envelope(1, 'v', 'a', 'A')->configs->get('a');
        $b = FakeTransport::envelope(1, 'v', 'b', 'B')->configs->get('b');
        self::assertNotNull($a);
        self::assertNotNull($b);

        return new ConfigIndex(['a' => $a, 'b' => $b]);
    }

    public function testRoundTripsThroughSerializeAndDecodesOnFirstUse(): void
    {
        $copy = unserialize(serialize(self::index()));
        self::assertInstanceOf(ConfigIndex::class, $copy);

        self::assertSame(['a', 'b'], $copy->keys());
        self::assertCount(2, $copy);
        self::assertTrue($copy->has('b'));
        self::assertFalse($copy->has('c'));
        self::assertNull($copy->get('c'));
        $b = $copy->get('b');
        self::assertInstanceOf(Config::class, $b);
        self::assertSame('B', $b->defaultRules[0]->value->value);
        self::assertSame($b, $copy['b'], 'decoded once, then cached');
        self::assertSame(['a', 'b'], array_keys(iterator_to_array($copy)));
    }

    public function testACorruptEntryReadsAsMissing(): void
    {
        $copy = new ConfigIndex();
        $copy->__unserialize(['blobs' => ['x' => 'garbage', 'y' => serialize(new \ArrayObject())]]);

        self::assertTrue($copy->has('x'));
        self::assertNull($copy->get('x'));
        self::assertNull($copy->get('y'), 'a class outside the allowlist is never instantiated');
    }

    public function testIsImmutable(): void
    {
        $this->expectException(\LogicException::class);
        $index = self::index();
        $index['c'] = $index['a'];
    }
}
