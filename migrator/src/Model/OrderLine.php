<?php

declare(strict_types=1);

namespace Cmk\Migrator\Model;

final readonly class OrderLine
{
    public function __construct(public string $sku, public string $title, public int $quantity, public string $unitPrice)
    {
    }
}
