<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Quonfig\Exception\QuonfigException;

final class ExceptionTest extends TestCase
{
    public function testBaseExceptionIsARuntimeException(): void
    {
        $e = new QuonfigException('boom');

        self::assertInstanceOf(\RuntimeException::class, $e);
        self::assertSame('boom', $e->getMessage());
    }

    public function testCallersCanCatchEverySdkErrorWithOneClass(): void
    {
        $this->expectException(QuonfigException::class);

        throw new QuonfigException('any SDK error');
    }
}
