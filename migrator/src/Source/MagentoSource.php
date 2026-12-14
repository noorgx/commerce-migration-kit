<?php

declare(strict_types=1);

namespace Cmk\Migrator\Source;

use Cmk\Migrator\Http\HttpClient;
use Cmk\Migrator\Http\HttpError;
use Cmk\Migrator\Model\Address;
use Cmk\Migrator\Model\Customer;
use Cmk\Migrator\Model\Order;
use Cmk\Migrator\Model\OrderLine;
use Cmk\Migrator\Model\Product;
use Cmk\Migrator\Model\Redirect;
use Cmk\Migrator\Model\Variant;

/**
 * Reads Magento 2 (and Mage-OS) through REST V1. Paginates with searchCriteria; configurable
 * products are returned with their child variants, children are not exported on their own.
 */
final class MagentoSource
{
    /** @var array<int, string> category id => "Men/Tops/Jackets" */
    private array $categoryPaths = [];
    /** @var array<string, array<int, string>> attribute code => option id => label */
    private array $optionLabels = [];

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $mediaBaseUrl,
        private readonly string $urlSuffix = '.html',
        private readonly int $pageSize = 100,
    ) {
    }

    /** @return \Generator<Product> */
    public function products(?int $limit = null): \Generator
    {
        $this->loadCategories();
        $n = 0;
        // Children of configurables are visible "not individually" (1); export visible products only.
        foreach ($this->paged('products', [['visibility', '1', 'neq']]) as $p) {
            if ($p['type_id'] === 'configurable') {
                $product = $this->configurable($p);
            } elseif ($p['type_id'] === 'simple' || $p['type_id'] === 'virtual') {
                $product = $this->simple($p);
            } else {
                continue; // bundle/grouped/downloadable: reported as skipped by the caller
            }
            yield $product;
            if ($limit !== null && ++$n >= $limit) {
                return;
            }
        }
    }

    /** @return \Generator<Customer> */
    public function customers(?int $limit = null): \Generator
    {
        $n = 0;
        foreach ($this->paged('customers/search', []) as $c) {
            $addr = null;
            foreach ($c['addresses'] ?? [] as $a) {
                if (($a['default_shipping'] ?? false) || $addr === null) {
                    $addr = $this->address($a);
                }
            }
            yield new Customer((string) $c['id'], strtolower(trim($c['email'])), (string) $c['firstname'], (string) $c['lastname'],
                $addr?->phone, (bool) ($c['extension_attributes']['is_subscribed'] ?? false), $addr, 'group-' . ($c['group_id'] ?? 1));
            if ($limit !== null && ++$n >= $limit) {
                return;
            }
        }
    }

    /** @return \Generator<Order> */
    public function orders(?int $limit = null): \Generator
    {
        $n = 0;
        foreach ($this->paged('orders', []) as $o) {
            $lines = [];
            foreach ($o['items'] as $i) {
                if (!empty($i['parent_item_id'])) {
                    continue; // configurable child rows duplicate the parent line
                }
                $lines[] = new OrderLine((string) $i['sku'], (string) $i['name'], (int) $i['qty_ordered'], $this->money($i['price']));
            }
            $ship = $o['extension_attributes']['shipping_assignments'][0]['shipping']['address'] ?? null;
            yield new Order((string) $o['entity_id'], (string) $o['increment_id'], strtolower((string) $o['customer_email']),
                isset($o['customer_id']) ? (string) $o['customer_id'] : null, new \DateTimeImmutable($o['created_at'] . ' UTC'),
                (string) $o['order_currency_code'], $lines, $this->money($o['shipping_amount'] ?? 0), $this->money($o['tax_amount'] ?? 0),
                $this->money(abs((float) ($o['discount_amount'] ?? 0))), $this->money($o['grand_total']), (string) $o['status'],
                isset($o['billing_address']) ? $this->address($o['billing_address']) : null, $ship ? $this->address($ship) : null);
            if ($limit !== null && ++$n >= $limit) {
                return;
            }
        }
    }

    /**
     * Old URLs to keep: product pages (url_key + suffix) and category pages (url path + suffix).
     * @param callable(string): ?string $newProductPath maps a SKU to its new path, null when not migrated
     * @param iterable<Product> $products
     * @return \Generator<Redirect>
     */
    public function redirects(iterable $products, callable $newProductPath, callable $newCategoryPath): \Generator
    {
        foreach ($products as $p) {
            $to = $newProductPath($p->sku);
            if ($to !== null) {
                yield new Redirect('product:' . $p->sourceId, '/' . $p->sourceUrlPath, $to);
            }
        }
        $this->loadCategories();
        foreach ($this->categoryUrls as $id => $path) {
            $to = $newCategoryPath($id);
            if ($to !== null) {
                yield new Redirect('category:' . $id, '/' . $path . $this->urlSuffix, $to);
            }
        }
    }

    /** @var array<int, string> category id => url path without suffix */
    private array $categoryUrls = [];

    /** @return array<int, string> */
    public function categoryPaths(): array
    {
        $this->loadCategories();
        return $this->categoryPaths;
    }

    // ---- internals -------------------------------------------------------------

    /**
     * @param list<array{0: string, 1: string, 2: string}> $filters field, value, condition
     * @return \Generator<array<string, mixed>>
     */
    private function paged(string $path, array $filters): \Generator
    {
        for ($page = 1; ; $page++) {
            $q = ['searchCriteria[pageSize]' => $this->pageSize, 'searchCriteria[currentPage]' => $page,
                'searchCriteria[sortOrders][0][field]' => 'entity_id', 'searchCriteria[sortOrders][0][direction]' => 'ASC'];
            foreach ($filters as $i => [$field, $value, $cond]) {
                $q["searchCriteria[filterGroups][{$i}][filters][0][field]"] = $field;
                $q["searchCriteria[filterGroups][{$i}][filters][0][value]"] = $value;
                $q["searchCriteria[filterGroups][{$i}][filters][0][conditionType]"] = $cond;
            }
            $res = $this->get($path . '?' . http_build_query($q));
            $items = $res['items'] ?? [];
            yield from $items;
            // Magento repeats the last page when currentPage runs past the end: stop on the count.
            if (count($items) < $this->pageSize || $page * $this->pageSize >= (int) ($res['total_count'] ?? 0)) {
                return;
            }
        }
    }

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        $r = $this->http->send('GET', $path);
        if ($r['status'] !== 200 || !is_array($r['body'])) {
            throw new HttpError("Magento GET {$path}: HTTP {$r['status']} " . json_encode($r['body']));
        }
        return $r['body'];
    }

    /** @param array<string, mixed> $p */
    private function simple(array $p): Product
    {
        $attrs = $this->customAttributes($p);
        $variant = new Variant((string) $p['sku'], $this->money($p['price'] ?? 0), $this->specialPrice($attrs, $p), $this->qty($p),
            isset($p['weight']) ? (float) $p['weight'] * 0.4536 : null, []);
        return $this->product($p, $attrs, [$variant], []);
    }

    /** @param array<string, mixed> $p */
    private function configurable(array $p): Product
    {
        $attrs = $this->customAttributes($p);
        $options = $p['extension_attributes']['configurable_product_options'] ?? [];
        $codes = [];
        foreach ($options as $opt) {
            $code = $this->attributeCode((int) $opt['attribute_id']);
            $codes[$code] = (string) $opt['label'];
        }
        $variants = [];
        foreach ($this->get('configurable-products/' . rawurlencode((string) $p['sku']) . '/children') as $child) {
            $childAttrs = $this->customAttributes($child);
            $values = [];
            foreach ($codes as $code => $label) {
                $values[$label] = $this->optionLabel($code, (string) ($childAttrs[$code] ?? ''));
            }
            $variants[] = new Variant((string) $child['sku'], $this->money($child['price'] ?? 0), null, $this->qty($child),
                isset($child['weight']) ? (float) $child['weight'] * 0.4536 : null, $values);
        }
        if ($variants === []) {
            return $this->simple($p);
        }
        return $this->product($p, $attrs, $variants, array_values($codes));
    }

    /**
     * @param array<string, mixed> $p
     * @param array<string, string> $attrs
     * @param list<Variant> $variants
     * @param list<string> $optionNames
     */
    private function product(array $p, array $attrs, array $variants, array $optionNames): Product
    {
        $urlKey = $attrs['url_key'] ?? strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $p['name']) ?? (string) $p['sku']);
        $cats = [];
        foreach ((array) ($p['extension_attributes']['category_links'] ?? []) as $link) {
            $path = $this->categoryPaths[(int) $link['category_id']] ?? null;
            if ($path !== null) {
                $cats[] = $path;
            }
        }
        $images = [];
        foreach ((array) ($p['media_gallery_entries'] ?? []) as $m) {
            if (($m['media_type'] ?? '') === 'image' && empty($m['disabled'])) {
                $images[] = rtrim($this->mediaBaseUrl, '/') . '/catalog/product' . $m['file'];
            }
        }
        return new Product((string) $p['id'], (string) $p['sku'], $urlKey, (string) $p['name'],
            (string) ($attrs['description'] ?? ''), (int) ($p['status'] ?? 1) === 1, $variants, $optionNames, $cats, $images,
            $attrs['meta_title'] ?? null, $attrs['meta_description'] ?? null, $urlKey . $this->urlSuffix);
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, string>
     */
    private function customAttributes(array $p): array
    {
        $out = [];
        foreach ((array) ($p['custom_attributes'] ?? []) as $a) {
            $out[(string) $a['attribute_code']] = is_array($a['value']) ? implode(',', $a['value']) : (string) $a['value'];
        }
        return $out;
    }

    /**
     * @param array<string, string> $attrs
     * @param array<string, mixed> $p
     */
    private function specialPrice(array $attrs, array $p): ?string
    {
        // Magento special_price is the sale price; the regular price becomes compare-at.
        return isset($attrs['special_price']) && (float) $attrs['special_price'] < (float) ($p['price'] ?? 0) ? $this->money($p['price']) : null;
    }

    /** @param array<string, mixed> $p */
    private function qty(array $p): int
    {
        return (int) ($p['extension_attributes']['stock_item']['qty'] ?? 0);
    }

    private function attributeCode(int $attributeId): string
    {
        static $cache = [];
        return $cache[$attributeId] ??= (string) $this->get("products/attributes/{$attributeId}")['attribute_code'];
    }

    private function optionLabel(string $code, string $optionId): string
    {
        if (!isset($this->optionLabels[$code])) {
            $this->optionLabels[$code] = [];
            foreach ($this->get('products/attributes/' . rawurlencode($code) . '/options') as $o) {
                $this->optionLabels[$code][(int) $o['value']] = (string) $o['label'];
            }
        }
        return $this->optionLabels[$code][(int) $optionId] ?? $optionId;
    }

    private function loadCategories(): void
    {
        if ($this->categoryPaths !== []) {
            return;
        }
        $walk = function (array $node, string $prefix, string $urlPrefix) use (&$walk): void {
            foreach ($node['children_data'] ?? [] as $child) {
                $path = ltrim($prefix . '/' . $child['name'], '/');
                $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', (string) $child['name']) ?? '', '-'));
                $url = ltrim($urlPrefix . '/' . $slug, '/');
                if ((int) $child['level'] >= 2) {
                    $this->categoryPaths[(int) $child['id']] = $path;
                    $this->categoryUrls[(int) $child['id']] = $url;
                }
                $walk($child, (int) $child['level'] >= 2 ? $path : '', (int) $child['level'] >= 2 ? $url : '');
            }
        };
        $walk($this->get('categories'), '', '');
    }

    /** @param array<string, mixed> $a */
    private function address(array $a): Address
    {
        $street = (array) ($a['street'] ?? []);
        $region = $a['region'] ?? null;
        return new Address((string) ($a['firstname'] ?? ''), (string) ($a['lastname'] ?? ''), (string) ($street[0] ?? ''), $street[1] ?? null,
            (string) ($a['city'] ?? ''), is_array($region) ? ($region['region'] ?? null) : $region,
            is_array($region) ? ($region['region_code'] ?? null) : ($a['region_code'] ?? null), (string) ($a['postcode'] ?? ''),
            (string) ($a['country_id'] ?? ''), $a['telephone'] ?? null, $a['company'] ?? null);
    }

    private function money(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }
}
