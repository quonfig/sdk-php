<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Json;

final class JsonTest extends TestCase
{
    public function testObjectsDecodeToAssocArrays(): void
    {
        self::assertSame(['a' => 1, 'b' => ['c' => 'd']], Json::decode('{"a":1,"b":{"c":"d"}}'));
    }

    public function testAnEmptyObjectStaysDistinctFromAnEmptyArray(): void
    {
        // Plan D8.d: {} is new \stdClass(), [] is [], at any depth.
        self::assertEquals(new \stdClass(), Json::decode('{}'));
        self::assertSame([], Json::decode('[]'));

        $nested = Json::decode('{"o":{},"l":[],"x":[{}]}');
        self::assertIsArray($nested);
        self::assertInstanceOf(\stdClass::class, $nested['o']);
        self::assertSame([], $nested['l']);
        self::assertIsArray($nested['x']);
        self::assertInstanceOf(\stdClass::class, $nested['x'][0]);
    }

    public function testScalars(): void
    {
        self::assertSame(1, Json::decode('1'));
        self::assertSame(1.5, Json::decode('1.5'));
        self::assertNull(Json::decode('null'));
        self::assertSame('s', Json::decode('"s"'));
    }

    public function testAnIntegerOutsideInt64IsAFloatLikeGoAndNode(): void
    {
        self::assertSame(['n' => 9.223372036854776e19], Json::decode('{"n":92233720368547758070}'));
    }

    public function testAnObjectWhoseKeysWouldFormAListStaysAnObject(): void
    {
        // PHP turns "0","1" keys into ints, so an assoc array would be
        // indistinguishable from the JSON array ["a","b"] (plan D8.d).
        $o = Json::decode('{"0":"a","1":"b"}');
        self::assertInstanceOf(\stdClass::class, $o);
        self::assertEquals((object) ['0' => 'a', '1' => 'b'], $o);
        self::assertSame(['1' => 'a'], Json::decode('{"1":"a"}'));
        self::assertSame(['a', 'b'], Json::decode('["a","b"]'));
    }

    public function testInvalidJsonThrows(): void
    {
        $this->expectException(\JsonException::class);
        Json::decode('{"a":');
    }
}
