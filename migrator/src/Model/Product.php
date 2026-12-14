<?php

declare(strict_types=1);

namespace Cmk\Migrator\Model;

/** Platform-neutral product. Money stays as decimal strings. */
final readonly class Product
{
    /**
     * @param list<Variant> $variants      at least one; a simple product has exactly one
     * @param list<string>  $optionNames   e.g. ["Color", "Size"]; empty for simple products
     * @param list<string>  $categoryPaths e.g. ["Men/Tops/Jackets"]
     * @param list<string>  $imageUrls
     */
    public function __construct(
        public string $sourceId,
        public string $sku,
        public string $handle,
        public string $title,
        public string $descriptionHtml,
        public bool $active,
        public array $variants,
        public array $optionNames,
        public array $categoryPaths,
        public array $imageUrls,
        public ?string $seoTitle,
        public ?string $seoDescription,
        public string $sourceUrlPath,
    ) {
        if ($variants === []) {
            throw new \InvalidArgumentException("product {$sku} has no variants");
        }
    }

    public function isSimple(): bool
    {
        return $this->optionNames === [];
    }
}
