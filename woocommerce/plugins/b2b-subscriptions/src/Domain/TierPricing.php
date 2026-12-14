<?php

declare(strict_types=1);

namespace B2BSubs\Domain;

/**
 * B2B unit price for a quantity. Money stays in decimal strings (bcmath) end to end:
 * no float rounding on prices.
 */
final class TierPricing
{
    /** @var list<PriceTier> sorted by minQty descending */
    private array $tiers;

    /** @param list<PriceTier> $tiers */
    public function __construct(array $tiers)
    {
        $seen = [];
        foreach ($tiers as $t) {
            if (isset($seen[$t->minQty])) {
                throw new \InvalidArgumentException("duplicate tier for {$t->minQty} units");
            }
            $seen[$t->minQty] = true;
        }
        usort($tiers, static fn (PriceTier $a, PriceTier $b): int => $b->minQty <=> $a->minQty);
        $this->tiers = $tiers;
    }

    /** @param list<array{min_qty: int|string, price: string|float|int}> $rows */
    public static function fromArray(array $rows): self
    {
        return new self(array_map(PriceTier::fromArray(...), $rows));
    }

    /**
     * Unit price for `qty` units. Retail customers always pay the base price; B2B customers
     * get the deepest tier they qualify for, never more than the base price.
     */
    public function unitPrice(string $basePrice, int $qty, bool $isB2B): string
    {
        if ($qty < 1) {
            throw new \InvalidArgumentException('qty must be at least 1');
        }
        if (!$isB2B) {
            return $this->normalise($basePrice);
        }
        foreach ($this->tiers as $tier) {
            if ($qty >= $tier->minQty) {
                return bccomp($tier->unitPrice, $basePrice, 4) < 0 ? $this->normalise($tier->unitPrice) : $this->normalise($basePrice);
            }
        }
        return $this->normalise($basePrice);
    }

    public function lineTotal(string $basePrice, int $qty, bool $isB2B): string
    {
        return bcmul($this->unitPrice($basePrice, $qty, $isB2B), (string) $qty, 2);
    }

    /** Units still needed to reach the next cheaper tier, or null if already at the deepest. */
    public function unitsToNextTier(int $qty): ?int
    {
        foreach (array_reverse($this->tiers) as $tier) {
            if ($tier->minQty > $qty) {
                return $tier->minQty - $qty;
            }
        }
        return null;
    }

    /** @return list<array{min_qty: int, price: string}> ascending, for storage and display */
    public function toArray(): array
    {
        return array_map(static fn (PriceTier $t): array => $t->toArray(), array_reverse($this->tiers));
    }

    private function normalise(string $amount): string
    {
        return bcadd($amount, '0', 2);
    }
}
