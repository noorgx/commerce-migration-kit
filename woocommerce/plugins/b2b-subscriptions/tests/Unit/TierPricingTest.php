<?php

declare(strict_types=1);

namespace B2BSubs\Tests\Unit;

use B2BSubs\Domain\TierPricing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TierPricingTest extends TestCase
{
    private TierPricing $tiers;

    protected function setUp(): void
    {
        $this->tiers = TierPricing::fromArray([
            ['min_qty' => 10, 'price' => '9.00'],
            ['min_qty' => 50, 'price' => '8.25'],
            ['min_qty' => 100, 'price' => '7.50'],
        ]);
    }

    /** @return iterable<string, array{int, bool, string}> */
    public static function cases(): iterable
    {
        yield 'retail ignores tiers' => [500, false, '10.00'];
        yield 'b2b below first tier' => [9, true, '10.00'];
        yield 'b2b exactly first tier' => [10, true, '9.00'];
        yield 'b2b between tiers' => [49, true, '9.00'];
        yield 'b2b second tier' => [50, true, '8.25'];
        yield 'b2b deepest tier' => [1000, true, '7.50'];
    }

    #[DataProvider('cases')]
    public function testUnitPrice(int $qty, bool $b2b, string $expected): void
    {
        self::assertSame($expected, $this->tiers->unitPrice('10.00', $qty, $b2b));
    }

    public function testLineTotalHasNoFloatDrift(): void
    {
        // 0.1 + 0.2 style errors would show here with floats.
        $t = TierPricing::fromArray([['min_qty' => 3, 'price' => '0.10']]);
        self::assertSame('0.30', $t->lineTotal('0.15', 3, true));
        self::assertSame('2250.00', $this->tiers->lineTotal('10.00', 300, true));
    }

    public function testTierNeverRaisesThePrice(): void
    {
        $t = TierPricing::fromArray([['min_qty' => 5, 'price' => '12.00']]);
        self::assertSame('10.00', $t->unitPrice('10.00', 5, true));
    }

    public function testUnitsToNextTier(): void
    {
        self::assertSame(1, $this->tiers->unitsToNextTier(9));
        self::assertSame(40, $this->tiers->unitsToNextTier(10));
        self::assertNull($this->tiers->unitsToNextTier(100));
    }

    public function testRejectsDuplicateTiers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TierPricing::fromArray([['min_qty' => 10, 'price' => '9'], ['min_qty' => 10, 'price' => '8']]);
    }

    public function testRejectsBadPriceAndQty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TierPricing::fromArray([['min_qty' => 10, 'price' => '9,00']]);
    }

    public function testZeroQtyRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tiers->unitPrice('10.00', 0, true);
    }

    public function testRoundTripKeepsAscendingOrder(): void
    {
        self::assertSame([10, 50, 100], array_column($this->tiers->toArray(), 'min_qty'));
    }
}
