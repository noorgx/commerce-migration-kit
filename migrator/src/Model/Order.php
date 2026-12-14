<?php

declare(strict_types=1);

namespace Cmk\Migrator\Model;

/** A historical order. Migrated as already paid/fulfilled records, not re-charged. */
final readonly class Order
{
    /** @param list<OrderLine> $lines */
    public function __construct(
        public string $sourceId,
        public string $number,
        public string $email,
        public ?string $customerSourceId,
        public \DateTimeImmutable $placedAt,
        public string $currency,
        public array $lines,
        public string $shipping,
        public string $tax,
        public string $discount,
        public string $grandTotal,
        public string $status,
        public ?Address $billing,
        public ?Address $shippingAddress,
    ) {
    }

    /** Lines + shipping + tax - discount; reconciliation compares this with the target total. */
    public function computedTotal(): string
    {
        $sum = '0';
        foreach ($this->lines as $l) {
            $sum = bcadd($sum, bcmul($l->unitPrice, (string) $l->quantity, 4), 4);
        }
        return bcadd(bcsub(bcadd(bcadd($sum, $this->shipping, 4), $this->tax, 4), $this->discount, 4), '0', 2);
    }
}
