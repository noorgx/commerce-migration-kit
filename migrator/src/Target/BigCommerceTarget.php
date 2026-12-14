<?php

declare(strict_types=1);

namespace Cmk\Migrator\Target;

use Cmk\Migrator\Http\HttpClient;
use Cmk\Migrator\Model\Address;
use Cmk\Migrator\Model\Customer;
use Cmk\Migrator\Model\Order;
use Cmk\Migrator\Model\Product;
use Cmk\Migrator\Model\Redirect;

/** BigCommerce REST: catalog v3, customers v3, orders v2, redirects v3. */
final class BigCommerceTarget implements Target
{
    /** @var array<string, int> category path => id */
    private array $categoryIds = [];

    public function __construct(private readonly HttpClient $http, private readonly int $siteId = 1)
    {
    }

    public function name(): string
    {
        return 'bigcommerce';
    }

    public function upsertProduct(Product $p): string
    {
        $base = $p->variants[0];
        $body = array_filter([
            'name' => $p->title,
            'type' => 'physical',
            'sku' => $p->sku,
            'description' => $p->descriptionHtml,
            'price' => (float) $base->price,
            'retail_price' => $base->compareAtPrice !== null ? (float) $base->compareAtPrice : null,
            'weight' => $base->weightKg ?? 0.0,
            'is_visible' => $p->active,
            'inventory_tracking' => $p->isSimple() ? 'product' : 'variant',
            'inventory_level' => $p->isSimple() ? $base->inventory : null,
            'categories' => array_values(array_filter(array_map($this->categoryId(...), $p->categoryPaths))),
            'page_title' => $p->seoTitle,
            'meta_description' => $p->seoDescription,
            'custom_url' => ['url' => $this->productPath($p), 'is_customized' => true],
            'images' => array_map(static fn (string $u, int $i): array => ['image_url' => $u, 'is_thumbnail' => $i === 0], array_slice($p->imageUrls, 0, 10), array_keys(array_slice($p->imageUrls, 0, 10))),
        ], static fn ($x) => $x !== null);
        // SKU is unique per store: look it up so a repeat run updates instead of failing on a duplicate.
        // id is always returned; include_fields only trims the rest (the spec's enum has no 'id').
        $existing = $this->get('v3/catalog/products?sku=' . rawurlencode($p->sku) . '&include_fields=sku')['data'][0]['id'] ?? null;
        if ($existing !== null) {
            unset($body['images']); // images are not re-uploaded on update
            $this->send('PUT', "v3/catalog/products/{$existing}", $body);
            $id = (int) $existing;
        } else {
            $id = (int) $this->send('POST', 'v3/catalog/products', $body)['data']['id'];
        }
        if (!$p->isSimple()) {
            $this->syncVariants($id, $p);
        }
        return (string) $id;
    }

    private function syncVariants(int $productId, Product $p): void
    {
        $existing = [];
        foreach ($this->get("v3/catalog/products/{$productId}/variants?limit=250")['data'] ?? [] as $v) {
            $existing[(string) $v['sku']] = (int) $v['id'];
        }
        foreach ($p->variants as $v) {
            $values = array_map(static fn (string $name, string $label): array => ['option_display_name' => $name, 'label' => $label], array_keys($v->options), $v->options);
            $body = ['sku' => $v->sku, 'price' => (float) $v->price, 'inventory_level' => $v->inventory, 'option_values' => $values];
            if (isset($existing[$v->sku])) {
                unset($body['option_values']);
                $this->send('PUT', "v3/catalog/products/{$productId}/variants/{$existing[$v->sku]}", $body);
            } else {
                $this->send('POST', "v3/catalog/products/{$productId}/variants", $body);
            }
        }
    }

    private function categoryId(string $path): ?int
    {
        if (isset($this->categoryIds[$path])) {
            return $this->categoryIds[$path];
        }
        $parent = 0;
        $built = '';
        foreach (explode('/', $path) as $name) {
            $built = ltrim($built . '/' . $name, '/');
            if (!isset($this->categoryIds[$built])) {
                $found = $this->get('v3/catalog/categories?name=' . rawurlencode($name) . '&parent_id=' . $parent)['data'][0]['id'] ?? null;
                // Explicit URL from the full path: "Men/Tops" and "Women/Tops" cannot collide.
                $this->categoryIds[$built] = (int) ($found ?? $this->send('POST', 'v3/catalog/categories', [
                    'name' => $name, 'parent_id' => $parent, 'custom_url' => ['url' => self::categoryUrl($built), 'is_customized' => true],
                ])['data']['id']);
            }
            $parent = $this->categoryIds[$built];
        }
        return $this->categoryIds[$path] ?? null;
    }

    public function upsertCustomer(Customer $c): string
    {
        $existing = $this->get('v3/customers?email:in=' . rawurlencode($c->email))['data'][0]['id'] ?? null;
        $body = array_filter([
            'email' => $c->email,
            'first_name' => $c->firstName,
            'last_name' => $c->lastName,
            'phone' => $c->phone,
            'notes' => 'migrated from magento ' . $c->group,
            'accepts_product_review_abandoned_cart_emails' => $c->acceptsMarketing,
            'addresses' => $c->defaultAddress && $existing === null ? [$this->customerAddress($c->defaultAddress)] : null,
        ], static fn ($x) => $x !== null);
        if ($existing !== null) {
            $this->send('PUT', 'v3/customers', [['id' => (int) $existing] + $body]);
            return (string) $existing;
        }
        return (string) $this->send('POST', 'v3/customers', [$body])['data'][0]['id'];
    }

    public function createOrder(Order $o, ?string $customerId, array $variantIds): string
    {
        // v2 orders have no external id field: the Magento number goes into staff_notes and is searched first.
        $found = $this->get('v2/orders?min_date_created=' . rawurlencode($o->placedAt->format(DATE_ATOM)) . '&max_date_created=' . rawurlencode($o->placedAt->modify('+1 second')->format(DATE_ATOM)));
        foreach ($found as $row) {
            if (str_contains((string) ($row['staff_notes'] ?? ''), "magento:{$o->number}")) {
                // Already migrated: only bring the totals in line (idempotent correction).
                $this->send('PUT', "v2/orders/{$row['id']}", $this->totals($o));
                return (string) $row['id'];
            }
        }
        $billing = $o->billing ?? $o->shippingAddress;
        $body = [
            'customer_id' => $customerId !== null ? (int) $customerId : 0,
            'status_id' => 10, // Completed: historical order
            'date_created' => $o->placedAt->format(DATE_RFC2822),
            'staff_notes' => "magento:{$o->number}",
            'billing_address' => $billing ? $this->orderAddress($billing, $o->email) : ['email' => $o->email],
            'products' => array_map(static fn ($l): array => [
                'name' => $l->title, 'sku' => $l->sku, 'quantity' => $l->quantity,
                'price_inc_tax' => (float) $l->unitPrice, 'price_ex_tax' => (float) $l->unitPrice,
            ], $o->lines),
            // v2 money fields on the order are decimal strings in the spec; line prices are numbers.
            'shipping_cost_inc_tax' => $o->shipping,
            'shipping_cost_ex_tax' => $o->shipping,
            'discount_amount' => $o->discount,
            'customer_message' => '',
        ] + $this->totals($o);
        if ($o->shippingAddress) {
            $body['shipping_addresses'] = [$this->orderAddress($o->shippingAddress, $o->email)];
        }
        return (string) $this->send('POST', 'v2/orders', $body)['id'];
    }

    public function upsertRedirect(Redirect $r): string
    {
        // PUT is an upsert keyed by from_path + site_id: natively idempotent.
        $res = $this->send('PUT', 'v3/storefront/redirects', [[
            'from_path' => $r->from, 'site_id' => $this->siteId, 'to' => ['type' => 'url', 'url' => $r->to],
        ]]);
        return (string) ($res['data'][0]['id'] ?? $r->from);
    }

    public function productPath(Product $p): string
    {
        return '/' . $p->handle . '/';
    }

    /**
     * Historical orders: Magento's own totals as overrides, so tax and rounding match to the cent.
     * @return array<string, string>
     */
    private function totals(Order $o): array
    {
        return [
            'subtotal_ex_tax' => self::linesTotal($o),
            'subtotal_inc_tax' => bcadd(self::linesTotal($o), $o->tax, 2),
            'total_ex_tax' => bcsub($o->grandTotal, $o->tax, 2),
            'total_inc_tax' => $o->grandTotal,
        ];
    }

    private static function linesTotal(Order $o): string
    {
        $sum = '0';
        foreach ($o->lines as $l) {
            $sum = bcadd($sum, bcmul($l->unitPrice, (string) $l->quantity, 4), 4);
        }
        return bcadd($sum, '0', 2);
    }

    public static function categoryUrl(string $path): string
    {
        return '/' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($path)), '-') . '/';
    }

    public function variantIds(string $productId): array
    {
        $out = [];
        foreach ($this->get("v3/catalog/products/{$productId}/variants?limit=250")['data'] ?? [] as $v) {
            $out[(string) $v['sku']] = (string) $v['id'];
        }
        return $out;
    }

    public function counts(): array
    {
        $total = fn (string $path): int => (int) ($this->get($path)['meta']['pagination']['total'] ?? 0);
        $orders = $this->get('v2/orders/count');
        return ['products' => $total('v3/catalog/products?limit=1'), 'customers' => $total('v3/customers?limit=1'),
            'orders' => (int) ($orders['count'] ?? 0), 'redirects' => $total('v3/storefront/redirects?limit=1')];
    }

    public function fetchProduct(string $productId): ?array
    {
        $p = $this->get("v3/catalog/products/{$productId}?include=variants")['data'] ?? null;
        if (!is_array($p)) {
            return null;
        }
        $v = [];
        foreach ($p['variants'] ?? [] as $row) {
            $price = $row['price'] ?? $row['calculated_price'] ?? $p['price'];
            $v[(string) $row['sku']] = number_format((float) $price, 2, '.', '');
        }
        return ['title' => (string) $p['name'], 'variants' => $v];
    }

    public function fetchOrderTotal(string $orderId): ?string
    {
        $o = $this->get("v2/orders/{$orderId}");
        return isset($o['total_inc_tax']) ? number_format((float) $o['total_inc_tax'], 2, '.', '') : null;
    }

    /** @return array<string, mixed> */
    private function customerAddress(Address $a): array
    {
        return array_filter(['first_name' => $a->firstName, 'last_name' => $a->lastName, 'address1' => $a->street1, 'address2' => $a->street2,
            'city' => $a->city, 'state_or_province' => $a->region ?? '', 'postal_code' => $a->postcode, 'country_code' => $a->countryCode,
            'phone' => $a->phone, 'company' => $a->company], static fn ($x) => $x !== null);
    }

    /** @return array<string, mixed> */
    private function orderAddress(Address $a, string $email): array
    {
        return array_filter(['first_name' => $a->firstName, 'last_name' => $a->lastName, 'street_1' => $a->street1, 'street_2' => $a->street2,
            'city' => $a->city, 'state' => $a->region ?? '', 'zip' => $a->postcode, 'country_iso2' => $a->countryCode,
            'phone' => $a->phone, 'company' => $a->company, 'email' => $email], static fn ($x) => $x !== null);
    }

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        $r = $this->http->send('GET', $path);
        if ($r['status'] === 204) {
            return [];
        }
        if ($r['status'] >= 400) {
            throw new TargetError("BigCommerce GET {$path}: HTTP {$r['status']} " . json_encode($r['body']));
        }
        return is_array($r['body']) ? $r['body'] : [];
    }

    /**
     * @param array<mixed> $body
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $body): array
    {
        $r = $this->http->send($method, $path, $body);
        if ($r['status'] >= 400) {
            $title = is_array($r['body']) ? ($r['body']['title'] ?? json_encode($r['body'])) : '';
            $errors = is_array($r['body']) && isset($r['body']['errors']) ? ' ' . json_encode($r['body']['errors']) : '';
            throw new TargetError("BigCommerce {$method} {$path}: HTTP {$r['status']} {$title}{$errors}");
        }
        return is_array($r['body']) ? $r['body'] : [];
    }
}
