<?php

declare(strict_types=1);

namespace Cmk\Migrator\Model;

final readonly class Variant
{
    /** @param array<string, string> $options option name => value, e.g. ["Color" => "Blue", "Size" => "M"] */
    public function __construct(
        public string $sku,
        public string $price,
        public ?string $compareAtPrice,
        public int $inventory,
        public ?float $weightKg,
        public array $options,
    ) {
    }
}
