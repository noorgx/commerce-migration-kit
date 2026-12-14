<?php

declare(strict_types=1);

namespace Cmk\Migrator\Target;

use Cmk\Migrator\Http\HttpClient;
use Cmk\Migrator\Model\Address;
use Cmk\Migrator\Model\Customer;
use Cmk\Migrator\Model\Order;
use Cmk\Migrator\Model\Product;
use Cmk\Migrator\Model\Redirect;

/** Shopify Admin GraphQL API, version 2026-07. */
final class ShopifyTarget implements Target
{
    public const API_VERSION = '2026-07';

    public function __construct(private readonly HttpClient $http, private readonly ShopifyThrottle $throttle = new ShopifyThrottle())
    {
    }

    public function name(): string
    {
        return 'shopify';
    }

    public function upsertProduct(Product $p): string
    {
        $input = [
            'title' => $p->title,
            'handle' => $p->handle,
            'descriptionHtml' => $p->descriptionHtml,
            'status' => $p->active ? 'ACTIVE' : 'DRAFT',
            'tags' => array_values(array_unique(array_merge(['migrated:magento'], array_map(static fn (string $c): string => 'cat:' . $c, $p->categoryPaths)))),
            'seo' => array_filter(['title' => $p->seoTitle, 'description' => $p->seoDescription]),
            'files' => array_map(static fn (string $u): array => ['originalSource' => $u, 'contentType' => 'IMAGE'], array_slice($p->imageUrls, 0, 10)),
        ];
        if ($p->isSimple()) {
            $v = $p->variants[0];
            $input['productOptions'] = [['name' => 'Title', 'values' => [['name' => 'Default Title']]]];
            $input['variants'] = [$this->variant($v->sku, $v->price, $v->compareAtPrice, ['Title' => 'Default Title'])];
        } else {
            $input['productOptions'] = array_map(function (string $name) use ($p): array {
                $values = array_values(array_unique(array_map(static fn ($v) => $v->options[$name] ?? '', $p->variants)));
                return ['name' => $name, 'values' => array_map(static fn (string $x): array => ['name' => $x], $values)];
            }, $p->optionNames);
            $input['variants'] = array_map(fn ($v): array => $this->variant($v->sku, $v->price, $v->compareAtPrice, $v->options), $p->variants);
        }
        // identifier.handle makes this an upsert: the same Magento product always lands on the same Shopify product.
        $data = $this->mutation('mutation($input: ProductSetInput!, $id: ProductSetIdentifiers) {
            productSet(input: $input, identifier: $id, synchronous: true) { product { id } userErrors { field message code } } }',
            ['input' => $input, 'id' => ['handle' => $p->handle]], 'productSet', 20);
        return (string) $data['product']['id'];
    }

    /**
     * @param array<string, string> $options
     * @return array<string, mixed>
     */
    private function variant(string $sku, string $price, ?string $compareAt, array $options): array
    {
        return array_filter([
            'sku' => $sku,
            'price' => $price,
            'compareAtPrice' => $compareAt,
            'optionValues' => array_map(static fn (string $n, string $v): array => ['optionName' => $n, 'name' => $v], array_keys($options), $options),
        ], static fn ($x) => $x !== null);
    }

    public function upsertCustomer(Customer $c): string
    {
        $existing = $this->query('query($q: String!) { customers(first: 1, query: $q) { nodes { id } } }', ['q' => 'email:' . $c->email]);
        $id = $existing['customers']['nodes'][0]['id'] ?? null;
        $input = array_filter([
            'id' => $id,
            'email' => $c->email,
            'firstName' => $c->firstName,
            'lastName' => $c->lastName,
            'phone' => null, // Magento phones are free text; Shopify rejects non-E.164, kept on the address instead
            'tags' => ['migrated:magento', $c->group],
            'emailMarketingConsent' => $c->acceptsMarketing ? ['marketingState' => 'SUBSCRIBED', 'marketingOptInLevel' => 'SINGLE_OPT_IN'] : null,
        ], static fn ($x) => $x !== null);
        if ($id !== null) {
            unset($input['emailMarketingConsent']);
            $data = $this->mutation('mutation($input: CustomerInput!) { customerUpdate(input: $input) { customer { id } userErrors { field message } } }',
                ['input' => $input], 'customerUpdate', 10);
        } else {
            $data = $this->mutation('mutation($input: CustomerInput!) { customerCreate(input: $input) { customer { id } userErrors { field message } } }',
                ['input' => $input], 'customerCreate', 10);
            // 2026-07: CustomerInput has no addresses; the default address is a separate mutation.
            if ($c->defaultAddress !== null) {
                $this->mutation('mutation($id: ID!, $a: MailingAddressInput!) { customerAddressCreate(customerId: $id, address: $a, setAsDefault: true) {
                    address { id } userErrors { field message } } }', ['id' => $data['customer']['id'], 'a' => $this->address($c->defaultAddress)], 'customerAddressCreate', 10);
            }
        }
        return (string) $data['customer']['id'];
    }

    public function createOrder(Order $o, ?string $customerId, array $variantIds): string
    {
        // Natural key: the Magento order number, stored as sourceIdentifier. Look it up first.
        $found = $this->query('query($q: String!) { orders(first: 1, query: $q) { nodes { id } } }', ['q' => 'source_identifier:' . $o->number]);
        if (isset($found['orders']['nodes'][0]['id'])) {
            return (string) $found['orders']['nodes'][0]['id'];
        }
        $money = static fn (string $a) => ['shopMoney' => ['amount' => $a, 'currencyCode' => $o->currency]];
        $lines = array_map(static fn ($l): array => array_filter([
            'variantId' => $variantIds[$l->sku] ?? null,
            'title' => isset($variantIds[$l->sku]) ? null : $l->title,
            'sku' => $l->sku,
            'quantity' => $l->quantity,
            'priceSet' => $money($l->unitPrice),
        ], static fn ($x) => $x !== null), $o->lines);
        $order = array_filter([
            'email' => $o->email,
            'customer' => $customerId ? ['toAssociate' => ['id' => $customerId]] : null,
            'currency' => $o->currency,
            'processedAt' => $o->placedAt->format(DATE_ATOM),
            'sourceIdentifier' => $o->number,
            'sourceName' => 'magento-migration',
            'name' => '#M' . $o->number,
            'lineItems' => $lines,
            'shippingLines' => (float) $o->shipping > 0 ? [['title' => 'Shipping', 'priceSet' => $money($o->shipping)]] : null,
            'taxLines' => (float) $o->tax > 0 ? [['title' => 'Tax', 'rate' => 0, 'priceSet' => $money($o->tax)]] : null,
            'discountCode' => (float) $o->discount > 0 ? ['itemFixedDiscountCode' => ['code' => 'MAGENTO', 'amountSet' => $money($o->discount)]] : null,
            'financialStatus' => 'PAID',
            'billingAddress' => $o->billing ? $this->address($o->billing) : null,
            'shippingAddress' => $o->shippingAddress ? $this->address($o->shippingAddress) : null,
            'tags' => ['migrated:magento', 'magento-status:' . $o->status],
        ], static fn ($x) => $x !== null);
        $data = $this->mutation('mutation($order: OrderCreateOrderInput!, $options: OrderCreateOptionsInput) {
            orderCreate(order: $order, options: $options) { order { id } userErrors { field message } } }',
            ['order' => $order, 'options' => ['sendReceipt' => false, 'sendFulfillmentReceipt' => false, 'inventoryBehaviour' => 'BYPASS']], 'orderCreate', 10);
        return (string) $data['order']['id'];
    }

    public function upsertRedirect(Redirect $r): string
    {
        $found = $this->query('query($q: String!) { urlRedirects(first: 1, query: $q) { nodes { id target } } }', ['q' => 'path:' . $r->from]);
        if (isset($found['urlRedirects']['nodes'][0]['id'])) {
            return (string) $found['urlRedirects']['nodes'][0]['id'];
        }
        $data = $this->mutation('mutation($r: UrlRedirectInput!) { urlRedirectCreate(urlRedirect: $r) { urlRedirect { id } userErrors { field message } } }',
            ['r' => ['path' => $r->from, 'target' => $r->to]], 'urlRedirectCreate', 10);
        return (string) $data['urlRedirect']['id'];
    }

    public function productPath(Product $p): string
    {
        return '/products/' . $p->handle;
    }

    public function variantIds(string $productId): array
    {
        $d = $this->query('query($id: ID!) { product(id: $id) { variants(first: 100) { nodes { id sku } } } }', ['id' => $productId]);
        $out = [];
        foreach ($d['product']['variants']['nodes'] ?? [] as $v) {
            $out[(string) $v['sku']] = (string) $v['id'];
        }
        return $out;
    }

    public function counts(): array
    {
        $d = $this->query('{ productsCount { count } customersCount { count } ordersCount { count } urlRedirects(first: 1) { pageInfo { hasNextPage } } }', []);
        return ['products' => (int) $d['productsCount']['count'], 'customers' => (int) $d['customersCount']['count'],
            'orders' => (int) $d['ordersCount']['count'], 'redirects' => -1];
    }

    public function fetchProduct(string $productId): ?array
    {
        $d = $this->query('query($id: ID!) { product(id: $id) { title variants(first: 100) { nodes { sku price } } } }', ['id' => $productId]);
        if (!isset($d['product'])) {
            return null;
        }
        $v = [];
        foreach ($d['product']['variants']['nodes'] as $n) {
            $v[(string) $n['sku']] = number_format((float) $n['price'], 2, '.', '');
        }
        return ['title' => (string) $d['product']['title'], 'variants' => $v];
    }

    public function fetchOrderTotal(string $orderId): ?string
    {
        $d = $this->query('query($id: ID!) { order(id: $id) { totalPriceSet { shopMoney { amount } } } }', ['id' => $orderId]);
        $a = $d['order']['totalPriceSet']['shopMoney']['amount'] ?? null;
        return $a === null ? null : number_format((float) $a, 2, '.', '');
    }

    /** @return array<string, mixed> */
    private function address(Address $a): array
    {
        return array_filter([
            'firstName' => $a->firstName, 'lastName' => $a->lastName, 'address1' => $a->street1, 'address2' => $a->street2,
            'city' => $a->city, 'provinceCode' => $a->regionCode, 'zip' => $a->postcode, 'countryCode' => $a->countryCode,
            'phone' => $a->phone, 'company' => $a->company,
        ], static fn ($x) => $x !== null && $x !== '');
    }

    /**
     * @param array<string, mixed> $vars
     * @return array<string, mixed>
     */
    private function query(string $q, array $vars, int $cost = 5): array
    {
        return $this->call($q, $vars, $cost);
    }

    /**
     * @param array<string, mixed> $vars
     * @return array<string, mixed>
     */
    private function mutation(string $q, array $vars, string $field, int $cost): array
    {
        $data = $this->call($q, $vars, $cost)[$field] ?? null;
        if (!is_array($data)) {
            throw new TargetError("{$field}: empty response");
        }
        if (!empty($data['userErrors'])) {
            throw new TargetError("{$field}: " . implode('; ', array_map(
                static fn (array $e): string => implode('.', (array) ($e['field'] ?? [])) . ' ' . $e['message'], $data['userErrors'])));
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $vars
     * @return array<string, mixed>
     */
    private function call(string $q, array $vars, int $cost): array
    {
        for ($attempt = 1; ; $attempt++) {
            $this->throttle->beforeRequest($cost);
            $r = $this->http->send('POST', 'admin/api/' . self::API_VERSION . '/graphql.json', ['query' => $q, 'variables' => (object) $vars]);
            $body = is_array($r['body']) ? $r['body'] : [];
            $this->throttle->observe($body['extensions'] ?? null);
            $throttled = array_filter($body['errors'] ?? [], static fn (array $e): bool => ($e['extensions']['code'] ?? '') === 'THROTTLED');
            if ($throttled !== [] && $attempt < 5) {
                continue; // bucket refilled by the wait in beforeRequest on the next loop
            }
            if (!empty($body['errors'])) {
                throw new TargetError('GraphQL: ' . implode('; ', array_map(static fn (array $e): string => (string) $e['message'], $body['errors'])));
            }
            if ($r['status'] >= 400) {
                throw new TargetError("Shopify HTTP {$r['status']}");
            }
            return (array) ($body['data'] ?? []);
        }
    }
}
