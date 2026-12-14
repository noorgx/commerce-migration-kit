<?php

declare(strict_types=1);

namespace Cmk\Migrator\Tests\Contract;

use Cmk\Migrator\Http\HttpClient;
use Cmk\Migrator\Model\Address;
use Cmk\Migrator\Model\Customer;
use Cmk\Migrator\Model\Order;
use Cmk\Migrator\Model\OrderLine;
use Cmk\Migrator\Model\Product;
use Cmk\Migrator\Model\Redirect;
use Cmk\Migrator\Model\Variant;
use Cmk\Migrator\Target\ShopifyTarget;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Every GraphQL document the Shopify target sends, with its real variables, must be valid
 * against Shopify's published 2026-07 Admin schema.
 */
final class ShopifyContractTest extends TestCase
{
    /** @var list<array{query: string, variables: array<string, mixed>}> */
    private array $sent = [];

    private function target(array $responses): ShopifyTarget
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler(array_map(
            static fn (array $data): Response => new Response(200, [], json_encode(['data' => $data])), $responses)));
        $stack->push(Middleware::history($history));
        $http = new HttpClient('https://shop.example', ['X-Shopify-Access-Token' => 't'], guzzle: new Client(['handler' => $stack, 'http_errors' => false]));
        $this->history = &$history;
        return new ShopifyTarget($http);
    }

    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    private function assertValid(): void
    {
        self::assertNotEmpty($this->history);
        foreach ($this->history as $h) {
            $body = json_decode((string) $h['request']->getBody(), true);
            $errors = ShopifySchema::errors($body['query'], (array) $body['variables']);
            self::assertSame([], $errors, "invalid against Shopify 2026-07:\n" . $body['query']);
        }
    }

    private static function address(): Address
    {
        return new Address('Ava', 'Adams', '101 Main St', null, 'Austin', 'Texas', 'TX', '78701', 'US', '555-0101', null);
    }

    public function testConfigurableProductUpsert(): void
    {
        $p = new Product('1', 'MJ01', 'beaumont-summit-kit', 'Beaumont Summit Kit', '<p>Warm</p>', true,
            [new Variant('MJ01-S-Red', '42.00', '50.00', 5, 0.5, ['Color' => 'Red', 'Size' => 'S']),
             new Variant('MJ01-M-Blue', '42.00', null, 3, 0.5, ['Color' => 'Blue', 'Size' => 'M'])],
            ['Color', 'Size'], ['Men/Tops/Jackets'], ['https://img.example/a.jpg'], 'Beaumont', 'A jacket', 'beaumont-summit-kit.html');
        $this->target([['productSet' => ['product' => ['id' => 'gid://shopify/Product/1'], 'userErrors' => []]]])->upsertProduct($p);
        $this->assertValid();
    }

    public function testSimpleProductUpsert(): void
    {
        $p = new Product('2', '24-MB01', 'joust-duffle-bag', 'Joust Duffle Bag', '', true, [new Variant('24-MB01', '34.00', null, 100, null, [])],
            [], [], [], null, null, 'joust-duffle-bag.html');
        $this->target([['productSet' => ['product' => ['id' => 'gid://shopify/Product/2'], 'userErrors' => []]]])->upsertProduct($p);
        $this->assertValid();
    }

    public function testCustomerCreateAndUpdate(): void
    {
        $c = new Customer('7', 'ava@example.com', 'Ava', 'Adams', null, true, self::address(), 'group-1');
        $this->target([['customers' => ['nodes' => []]], ['customerCreate' => ['customer' => ['id' => 'gid://shopify/Customer/1'], 'userErrors' => []]],
            ['customerAddressCreate' => ['address' => ['id' => 'gid://shopify/MailingAddress/1'], 'userErrors' => []]]])->upsertCustomer($c);
        $this->assertValid();
        $this->target([['customers' => ['nodes' => [['id' => 'gid://shopify/Customer/1']]]], ['customerUpdate' => ['customer' => ['id' => 'gid://shopify/Customer/1'], 'userErrors' => []]]])->upsertCustomer($c);
        $this->assertValid();
    }

    public function testOrderCreate(): void
    {
        $o = new Order('9', '000000009', 'ava@example.com', '7', new \DateTimeImmutable('2026-12-01 10:00 UTC'), 'USD',
            [new OrderLine('24-MB01', 'Joust Duffle Bag', 2, '34.00'), new OrderLine('GONE-1', 'Deleted product', 1, '5.00')],
            '10.00', '0.00', '5.00', '78.00', 'complete', self::address(), self::address());
        $this->target([['orders' => ['nodes' => []]], ['orderCreate' => ['order' => ['id' => 'gid://shopify/Order/1'], 'userErrors' => []]]])
            ->createOrder($o, 'gid://shopify/Customer/1', ['24-MB01' => 'gid://shopify/ProductVariant/5']);
        $this->assertValid();
    }

    public function testRedirectAndReads(): void
    {
        $t = $this->target([
            ['urlRedirects' => ['nodes' => []]], ['urlRedirectCreate' => ['urlRedirect' => ['id' => 'gid://shopify/UrlRedirect/1'], 'userErrors' => []]],
            ['product' => ['variants' => ['nodes' => []]]],
            ['productsCount' => ['count' => 1], 'customersCount' => ['count' => 1], 'ordersCount' => ['count' => 1], 'urlRedirects' => ['pageInfo' => ['hasNextPage' => false]]],
            ['product' => ['title' => 'x', 'variants' => ['nodes' => []]]],
            ['order' => ['totalPriceSet' => ['shopMoney' => ['amount' => '1.00']]]],
        ]);
        $t->upsertRedirect(new Redirect('product:1', '/joust-duffle-bag.html', '/products/joust-duffle-bag'));
        $t->variantIds('gid://shopify/Product/1');
        $t->counts();
        $t->fetchProduct('gid://shopify/Product/1');
        $t->fetchOrderTotal('gid://shopify/Order/1');
        $this->assertValid();
    }
}
