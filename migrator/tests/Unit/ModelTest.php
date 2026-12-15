<?php

declare(strict_types=1);

namespace Cmk\Migrator\Tests\Unit;

use Cmk\Migrator\Model\Order;
use Cmk\Migrator\Model\OrderLine;
use Cmk\Migrator\Model\Product;
use Cmk\Migrator\Model\Redirect;
use PHPUnit\Framework\TestCase;

final class ModelTest extends TestCase
{
    public function testOrderTotalHasNoFloatDrift(): void
    {
        $o = new Order('1', '1', 'a@b.c', null, new \DateTimeImmutable(), 'USD',
            [new OrderLine('A', 'A', 3, '0.10'), new OrderLine('B', 'B', 1, '0.20')], '5.00', '0.41', '0.05', '5.86', 'complete', null, null);
        self::assertSame('5.86', $o->computedTotal());
    }

    public function testRedirectPathsMustBeAbsolute(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Redirect('x', 'old.html', '/new');
    }

    public function testProductNeedsAVariant(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Product('1', 'S', 'h', 't', '', true, [], [], [], [], null, null, 'h.html');
    }
}
