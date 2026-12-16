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

    public function testAnIntegerOutsideInt64StaysAString(): void
    {
        // Never a lossy float: the int reader reports it as malformed.
        self::assertSame(['n' => '92233720368547758070'], Json::decode('{"n":92233720368547758070}'));
    }

    public function testInvalidJsonThrows(): void
    {
        $this->expectException(\JsonException::class);
        Json::decode('{"a":');
    }
}
