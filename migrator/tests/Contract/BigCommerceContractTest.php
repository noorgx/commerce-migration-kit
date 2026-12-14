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
use Cmk\Migrator\Target\BigCommerceTarget;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** Every request the BigCommerce target sends must match BigCommerce's published OpenAPI specs. */
final class BigCommerceContractTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    /** @param list<array<mixed>> $bodies */
    private function target(array $bodies): BigCommerceTarget
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler(array_map(static fn (array $b): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode($b)), $bodies)));
        $stack->push(Middleware::history($this->history));
        return new BigCommerceTarget(new HttpClient(BigCommerceSpecs::BASE, ['X-Auth-Token' => 't'], guzzle: new Client(['handler' => $stack, 'http_errors' => false])));
    }

    private function assertValid(): void
    {
        self::assertNotEmpty($this->history);
        foreach ($this->history as $h) {
            $req = $h['request'];
            $req->getBody()->rewind();
            $error = BigCommerceSpecs::validate($req);
            self::assertNull($error, $req->getMethod() . ' ' . $req->getUri() . "\n" . (string) $req->getBody() . "\n" . $error);
        }
    }

    private static function address(): Address
    {
        return new Address('Ava', 'Adams', '101 Main St', null, 'Austin', 'Texas', 'TX', '78701', 'US', '555-0101', null);
    }

    public function testNewConfigurableProductWithCategoriesAndVariants(): void
    {
        $p = new Product('1', 'MJ01', 'beaumont-summit-kit', 'Beaumont Summit Kit', '<p>Warm</p>', true,
            [new Variant('MJ01-S-Red', '42.00', null, 5, 0.5, ['Color' => 'Red', 'Size' => 'S'])], ['Color', 'Size'], ['Men/Tops'], ['https://img.example/a.jpg'],
            'Beaumont', 'A jacket', 'beaumont-summit-kit.html');
        $this->target([
            ['data' => []], ['data' => ['id' => 10]],   // category "Men": search, create
            ['data' => []], ['data' => ['id' => 11]],   // category "Men/Tops": search, create
            ['data' => []],                              // product by SKU: not found
            ['data' => ['id' => 99]],                    // create product
            ['data' => []],                              // existing variants
            ['data' => ['id' => 500]],                   // create variant
        ])->upsertProduct($p);
        $this->assertValid();
    }

    public function testExistingSimpleProductIsUpdated(): void
    {
        $p = new Product('2', '24-MB01', 'joust-duffle-bag', 'Joust Duffle Bag', '', true, [new Variant('24-MB01', '34.00', '40.00', 100, 1.0, [])],
            [], [], [], null, null, 'joust-duffle-bag.html');
        $this->target([['data' => [['id' => 99]]], ['data' => ['id' => 99]]])->upsertProduct($p);
        $this->assertValid();
    }

    public function testCustomerCreateAndUpdate(): void
    {
        $c = new Customer('7', 'ava@example.com', 'Ava', 'Adams', '555-0101', true, self::address(), 'group-1');
        $this->target([['data' => []], ['data' => [['id' => 5]]]])->upsertCustomer($c);
        $this->assertValid();
        $this->target([['data' => [['id' => 5]]], ['data' => [['id' => 5]]]])->upsertCustomer($c);
        $this->assertValid();
    }

    public function testOrderCreate(): void
    {
        $o = new Order('9', '000000009', 'ava@example.com', '7', new \DateTimeImmutable('2026-12-01 10:00 UTC'), 'USD',
            [new OrderLine('24-MB01', 'Joust Duffle Bag', 2, '34.00')], '10.00', '0.00', '0.00', '78.00', 'complete', self::address(), self::address());
        $this->target([[], ['id' => 120]])->createOrder($o, '5', []);
        $this->assertValid();
    }

    public function testExistingOrderOnlyGetsTotalsCorrected(): void
    {
        $o = new Order('9', '000000009', 'ava@example.com', '7', new \DateTimeImmutable('2026-12-01 10:00 UTC'), 'USD',
            [new OrderLine('24-MB01', 'Joust Duffle Bag', 2, '34.00')], '10.00', '6.29', '0.00', '84.29', 'complete', self::address(), self::address());
        $this->target([[['id' => 120, 'staff_notes' => 'magento:000000009']], ['id' => 120]])->createOrder($o, '5', []);
        $this->assertValid();
        self::assertSame('PUT', $this->history[1]['request']->getMethod());
    }

    public function testRedirectAndReads(): void
    {
        $t = $this->target([
            ['data' => [['id' => 1]]],
            ['data' => []],
            ['data' => [], 'meta' => ['pagination' => ['total' => 1]]], ['data' => [], 'meta' => ['pagination' => ['total' => 1]]], ['count' => 1],
            ['data' => [], 'meta' => ['pagination' => ['total' => 1]]],
            ['data' => ['name' => 'x', 'price' => 1, 'variants' => []]],
            ['total_inc_tax' => '1.00'],
        ]);
        $t->upsertRedirect(new Redirect('product:1', '/joust-duffle-bag.html', '/joust-duffle-bag/'));
        $t->variantIds('99');
        $t->counts();
        $t->fetchProduct('99');
        $t->fetchOrderTotal('120');
        $this->assertValid();
    }
}
