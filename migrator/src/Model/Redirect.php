<?php

declare(strict_types=1);

namespace Cmk\Migrator\Model;

/** Old Magento URL -> new storefront URL (301). Paths start with "/". */
final readonly class Redirect
{
    public function __construct(public string $sourceId, public string $from, public string $to)
    {
        if (!str_starts_with($from, '/') || !str_starts_with($to, '/')) {
            throw new \InvalidArgumentException("redirect paths must start with '/': {$from} -> {$to}");
        }
    }
}
