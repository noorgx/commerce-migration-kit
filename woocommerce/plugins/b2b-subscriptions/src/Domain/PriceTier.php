<?php

declare(strict_types=1);

namespace B2BSubs\Domain;

/** One quantity break: from `minQty` units the unit price is `unitPrice`. */
final readonly class PriceTier
{
    public function __construct(public int $minQty, public string $unitPrice)
    {
        if ($minQty < 1) {
            throw new \InvalidArgumentException('minQty must be at least 1');
        }
        if (!preg_match('/^\d+(\.\d{1,4})?$/', $unitPrice)) {
            throw new \InvalidArgumentException("unitPrice must be a decimal string, got {$unitPrice}");
        }
    }

    /** @param array{min_qty: int|string, price: string|float|int} $row */
    public static function fromArray(array $row): self
    {
        return new self((int) $row['min_qty'], (string) $row['price']);
    }

    /** @return array{min_qty: int, price: string} */
    public function toArray(): array
    {
        return ['min_qty' => $this->minQty, 'price' => $this->unitPrice];
    }
}
