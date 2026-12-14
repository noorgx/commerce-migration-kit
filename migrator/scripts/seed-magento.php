<?php

declare(strict_types=1);

/**
 * Seeds the Magento source with customers and orders through its own REST checkout
 * (customer cart -> items -> flat-rate shipping -> check/money order), so orders are real
 * Magento orders with totals Magento computed. Deterministic: same seed, same data.
 *
 *   php scripts/seed-magento.php [customers=150] [orders=300]
 */

require __DIR__ . '/../vendor/autoload.php';

use Cmk\Migrator\Factory;
use Cmk\Migrator\Http\HttpClient;

$customers = (int) ($argv[1] ?? 150);
$orders = (int) ($argv[2] ?? 300);
mt_srand(20261214);

$base = rtrim(Factory::env('MAGENTO_URL', 'http://localhost:8082'), '/');
$login = (new HttpClient($base . '/rest/V1', []))->send('POST', 'integration/admin/token',
    ['username' => Factory::env('MAGENTO_ADMIN_USER'), 'password' => Factory::env('MAGENTO_ADMIN_PASSWORD')]);
$api = new HttpClient($base . '/rest/V1', ['Authorization' => 'Bearer ' . $login['body']]);
$ok = static function (array $r, string $what): mixed {
    if ($r['status'] >= 300) {
        throw new RuntimeException("{$what}: HTTP {$r['status']} " . json_encode($r['body']));
    }
    return $r['body'];
};

$first = ['Ava', 'Ben', 'Chloe', 'Dan', 'Ella', 'Finn', 'Grace', 'Hugo', 'Isla', 'Jack', 'Kira', 'Leo', 'Maya', 'Noah', 'Olive', 'Paul'];
$last = ['Adams', 'Baker', 'Clark', 'Diaz', 'Evans', 'Foster', 'Garcia', 'Hughes', 'Ito', 'Jones', 'Khan', 'Lopez', 'Moore', 'Nguyen'];
$places = [['Austin', 'TX', 57, '78701'], ['Denver', 'CO', 13, '80202'], ['Seattle', 'WA', 62, '98101'], ['Boston', 'MA', 32, '02108'], ['Miami', 'FL', 18, '33130']];

// Simple, individually visible products only (configurables need option selection at checkout).
$skus = [];
$q = http_build_query(['searchCriteria[filterGroups][0][filters][0][field]' => 'type_id', 'searchCriteria[filterGroups][0][filters][0][value]' => 'simple',
    'searchCriteria[filterGroups][1][filters][0][field]' => 'visibility', 'searchCriteria[filterGroups][1][filters][0][value]' => '4',
    'searchCriteria[pageSize]' => 60]);
foreach ($ok($api->send('GET', "products?{$q}"), 'products')['items'] as $p) {
    $skus[] = $p['sku'];
}
fwrite(STDOUT, count($skus) . " simple SKUs available\n");

$ids = [];
for ($i = 1; $i <= $customers; $i++) {
    $fn = $first[$i % count($first)];
    $ln = $last[intdiv($i, count($first)) % count($last)];
    $email = strtolower("{$fn}.{$ln}.{$i}@example.com");
    [$city, $regionCode, $regionId, $zip] = $places[$i % count($places)];
    $existing = $ok($api->send('GET', 'customers/search?' . http_build_query(['searchCriteria[filterGroups][0][filters][0][field]' => 'email',
        'searchCriteria[filterGroups][0][filters][0][value]' => $email])), 'search')['items'][0]['id'] ?? null;
    if ($existing) {
        $ids[] = (int) $existing;
        continue;
    }
    $c = $ok($api->send('POST', 'customers', ['customer' => [
        'email' => $email, 'firstname' => $fn, 'lastname' => $ln, 'website_id' => 1, 'group_id' => $i % 7 === 0 ? 2 : 1,
        'extension_attributes' => ['is_subscribed' => $i % 3 === 0],
        'addresses' => [['firstname' => $fn, 'lastname' => $ln, 'street' => [(100 + $i) . ' Main St'], 'city' => $city,
            'region_id' => $regionId, 'region' => ['region_code' => $regionCode, 'region_id' => $regionId], 'postcode' => $zip,
            'country_id' => 'US', 'telephone' => sprintf('555-01%02d', $i % 100), 'default_shipping' => true, 'default_billing' => true]],
    ]]), "customer {$email}");
    $ids[] = (int) $c['id'];
}
fwrite(STDOUT, count($ids) . " customers\n");

$placed = 0;
$t = microtime(true);
for ($n = 1; $n <= $orders; $n++) {
    $cid = $ids[mt_rand(0, count($ids) - 1)];
    $cust = $ok($api->send('GET', "customers/{$cid}"), 'customer');
    $addr = $cust['addresses'][0];
    $address = ['firstname' => $addr['firstname'], 'lastname' => $addr['lastname'], 'street' => $addr['street'], 'city' => $addr['city'],
        'region_id' => $addr['region_id'], 'region_code' => $addr['region']['region_code'], 'postcode' => $addr['postcode'],
        'country_id' => 'US', 'telephone' => $addr['telephone'], 'email' => $cust['email']];
    $cart = $ok($api->send('POST', "customers/{$cid}/carts"), 'cart');
    $lines = mt_rand(1, 4);
    for ($l = 0; $l < $lines; $l++) {
        $ok($api->send('POST', "carts/{$cart}/items", ['cartItem' => ['sku' => $skus[mt_rand(0, count($skus) - 1)], 'qty' => mt_rand(1, 3), 'quote_id' => (string) $cart]]), 'item');
    }
    $ok($api->send('POST', "carts/{$cart}/shipping-information", ['addressInformation' => ['shipping_address' => $address, 'billing_address' => $address,
        'shipping_carrier_code' => 'flatrate', 'shipping_method_code' => 'flatrate']]), 'shipping');
    $ok($api->send('PUT', "carts/{$cart}/order", ['paymentMethod' => ['method' => 'checkmo']]), 'place order');
    $placed++;
    if ($n % 25 === 0) {
        fwrite(STDOUT, sprintf("%d orders, %.1f s\n", $n, microtime(true) - $t));
    }
}
fwrite(STDOUT, "placed {$placed} orders in " . round(microtime(true) - $t) . " s\n");
