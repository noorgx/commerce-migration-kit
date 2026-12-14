<?php

declare(strict_types=1);

/**
 * Local stand-in for the BigCommerce REST API (catalog v3, customers v3, orders v2,
 * redirects v3). Enforces the uniqueness rules the real API has (product SKU, customer email,
 * redirect from_path) and its rate limit headers: a request quota per 30 s window, then 429
 * with X-Rate-Limit-Time-Reset-Ms.
 */

require __DIR__ . '/../vendor/autoload.php';

use Cmk\Mocks\Db;

header('Content-Type: application/json');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_QUERY), $q);
$respond = static function (int $status, mixed $body = null): never {
    http_response_code($status);
    if ($body !== null) {
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
    }
    exit;
};
if ($uri === '/health') {
    $respond(200, ['ok' => true]);
}
if (($_SERVER['HTTP_X_AUTH_TOKEN'] ?? '') === '') {
    $respond(401, ['status' => 401, 'title' => 'No auth token provided']);
}

$db = Db::open(getenv('MOCK_DB') ?: '/data/bigcommerce.sqlite',
    ['products' => 'sku', 'variants' => 'sku', 'categories' => 'path', 'customers' => 'email', 'orders' => 'note', 'redirects' => 'from']);

// ---- rate limit: quota per window, persisted ---------------------------------------
$quota = (int) (getenv('MOCK_QUOTA') ?: 450);
$windowMs = 30_000;
$nowMs = (int) (microtime(true) * 1000);
$db->beginTransaction();
$w = ($r = $db->query("SELECT v FROM meta WHERE k = 'window'")->fetchColumn()) ? json_decode($r, true) : ['start' => $nowMs, 'used' => 0];
if ($nowMs - $w['start'] >= $windowMs) {
    $w = ['start' => $nowMs, 'used' => 0];
}
$w['used']++;
$db->prepare("INSERT INTO meta (k, v) VALUES ('window', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v")->execute([json_encode($w)]);
$db->commit();
$resetMs = max(0, $windowMs - ($nowMs - $w['start']));
header("X-Rate-Limit-Requests-Quota: {$quota}");
header('X-Rate-Limit-Requests-Left: ' . max(0, $quota - $w['used']));
header("X-Rate-Limit-Time-Window-Ms: {$windowMs}");
header("X-Rate-Limit-Time-Reset-Ms: {$resetMs}");
if ($w['used'] > $quota) {
    $respond(429, ['status' => 429, 'title' => 'Too many requests']);
}

$body = json_decode((string) file_get_contents('php://input'), true);
$path = preg_replace('#^/stores/[^/]+#', '', $uri);
$page = static fn (array $data) => ['data' => array_values($data), 'meta' => ['pagination' => ['total' => count($data), 'count' => count($data), 'per_page' => 50, 'current_page' => 1, 'total_pages' => 1]]];
$all = static function (string $table) use ($db): array {
    $out = [];
    foreach ($db->query("SELECT id, doc FROM {$table} ORDER BY id") as $r) {
        $out[] = ['id' => (int) $r['id']] + json_decode($r['doc'], true);
    }
    return $out;
};
$error422 = static fn (string $title, array $errors = []) => $respond(422, ['status' => 422, 'title' => $title, 'type' => 'https://developer.bigcommerce.com/api-docs/getting-started/api-status-codes', 'errors' => (object) $errors]);

switch (true) {
    // ---- catalog: products
    case $method === 'GET' && $path === '/v3/catalog/products':
        $rows = $all('products');
        if (isset($q['sku'])) {
            $rows = array_filter($rows, static fn ($p) => $p['sku'] === $q['sku']);
        }
        $out = $page(array_slice(array_values($rows), 0, (int) ($q['limit'] ?? 50)));
        $out['meta']['pagination']['total'] = count($rows); // total of all matches, not of this page
        $respond(200, $out);
    case $method === 'POST' && $path === '/v3/catalog/products':
        foreach (['name', 'type', 'weight', 'price'] as $f) {
            if (!isset($body[$f])) {
                $error422('The request payload is invalid', [$f => "{$f} is required"]);
            }
        }
        if (Db::byKey($db, 'products', (string) ($body['sku'] ?? '')) !== null) {
            $respond(409, ['status' => 409, 'title' => 'The product sku is a duplicate']);
        }
        $id = Db::upsert($db, 'products', $body['sku'] ?? null, $body);
        $respond(200, ['data' => ['id' => $id] + $body, 'meta' => (object) []]);
    case $method === 'PUT' && preg_match('#^/v3/catalog/products/(\d+)$#', $path, $m) === 1:
        $doc = Db::byId($db, 'products', (int) $m[1]) ?? $respond(404, ['status' => 404, 'title' => 'Product not found']);
        Db::update($db, 'products', (int) $m[1], array_merge($doc, $body));
        $respond(200, ['data' => ['id' => (int) $m[1]] + array_merge($doc, $body)]);
    case $method === 'GET' && preg_match('#^/v3/catalog/products/(\d+)$#', $path, $m) === 1:
        $doc = Db::byId($db, 'products', (int) $m[1]) ?? $respond(404, ['status' => 404, 'title' => 'Product not found']);
        $variants = array_values(array_filter($all('variants'), static fn ($v) => $v['product_id'] === (int) $m[1]));
        if ($variants === []) {
            $variants = [['id' => 0, 'sku' => $doc['sku'], 'price' => $doc['price']]];
        }
        $respond(200, ['data' => ['id' => (int) $m[1]] + $doc + ['variants' => $variants]]);
    // ---- catalog: variants
    case $method === 'GET' && preg_match('#^/v3/catalog/products/(\d+)/variants$#', $path, $m) === 1:
        $respond(200, $page(array_filter($all('variants'), static fn ($v) => $v['product_id'] === (int) $m[1])));
    case $method === 'POST' && preg_match('#^/v3/catalog/products/(\d+)/variants$#', $path, $m) === 1:
        if (Db::byKey($db, 'variants', (string) $body['sku']) !== null) {
            $error422('The variant sku is a duplicate', ['sku' => 'duplicate']);
        }
        $id = Db::upsert($db, 'variants', $body['sku'], $body + ['product_id' => (int) $m[1]]);
        $respond(200, ['data' => ['id' => $id] + $body]);
    case $method === 'PUT' && preg_match('#^/v3/catalog/products/(\d+)/variants/(\d+)$#', $path, $m) === 1:
        $doc = Db::byId($db, 'variants', (int) $m[2]) ?? $respond(404, ['status' => 404, 'title' => 'Variant not found']);
        Db::update($db, 'variants', (int) $m[2], array_merge($doc, $body));
        $respond(200, ['data' => ['id' => (int) $m[2]] + array_merge($doc, $body)]);
    // ---- catalog: categories
    case $method === 'GET' && $path === '/v3/catalog/categories':
        $respond(200, $page(array_filter($all('categories'), static fn ($c) => $c['name'] === ($q['name'] ?? null) && (int) $c['parent_id'] === (int) ($q['parent_id'] ?? 0))));
    case $method === 'POST' && $path === '/v3/catalog/categories':
        $id = Db::upsert($db, 'categories', ($body['parent_id'] ?? 0) . '/' . $body['name'], $body);
        $respond(200, ['data' => ['id' => $id] + $body]);
    // ---- customers v3 (batch arrays)
    case $method === 'GET' && $path === '/v3/customers':
        $rows = $all('customers');
        if (isset($q['email:in'])) {
            $want = explode(',', strtolower($q['email:in']));
            $rows = array_filter($rows, static fn ($c) => in_array($c['email'], $want, true));
        }
        $respond(200, $page($rows));
    case $method === 'POST' && $path === '/v3/customers':
        $out = [];
        foreach ((array) $body as $c) {
            if (Db::byKey($db, 'customers', strtolower((string) $c['email'])) !== null) {
                $error422('Error creating customers', ['.customer_create' => "Email address {$c['email']} already exists"]);
            }
            $out[] = ['id' => Db::upsert($db, 'customers', strtolower((string) $c['email']), $c)] + $c;
        }
        $respond(200, ['data' => $out, 'meta' => (object) []]);
    case $method === 'PUT' && $path === '/v3/customers':
        $out = [];
        foreach ((array) $body as $c) {
            $doc = Db::byId($db, 'customers', (int) $c['id']) ?? $error422('Error updating customers', ['.id' => 'not found']);
            Db::update($db, 'customers', (int) $c['id'], array_merge($doc, $c));
            $out[] = $c;
        }
        $respond(200, ['data' => $out, 'meta' => (object) []]);
    // ---- orders v2
    case $method === 'GET' && $path === '/v2/orders/count':
        $respond(200, ['count' => Db::count($db, 'orders'), 'statuses' => []]);
    case $method === 'GET' && $path === '/v2/orders':
        $rows = array_filter($all('orders'), static function ($o) use ($q): bool {
            $t = strtotime($o['date_created']);
            return (!isset($q['min_date_created']) || $t >= strtotime($q['min_date_created'])) && (!isset($q['max_date_created']) || $t <= strtotime($q['max_date_created']));
        });
        $rows === [] ? $respond(204) : $respond(200, array_values($rows));
    case $method === 'POST' && $path === '/v2/orders':
        if (empty($body['products']) || empty($body['billing_address'])) {
            $respond(400, [['status' => 400, 'message' => 'The field products/billing_address is required']]);
        }
        $sub = 0.0;
        foreach ($body['products'] as $p) {
            $sub += (float) $p['price_inc_tax'] * (int) $p['quantity'];
        }
        // Like BigCommerce: explicit total overrides win over the computed value.
        $total = isset($body['total_inc_tax']) ? (float) $body['total_inc_tax']
            : $sub + (float) ($body['shipping_cost_inc_tax'] ?? 0) - (float) ($body['discount_amount'] ?? 0);
        $doc = $body + ['subtotal_inc_tax' => number_format($sub, 4, '.', ''), 'total_inc_tax' => number_format($total, 4, '.', '')];
        $id = Db::upsert($db, 'orders', (string) ($body['staff_notes'] ?? uniqid('o', true)), $doc);
        $respond(201, ['id' => $id] + $doc);
    case $method === 'PUT' && preg_match('#^/v2/orders/(\d+)$#', $path, $m) === 1:
        $doc = Db::byId($db, 'orders', (int) $m[1]) ?? $respond(404, [['status' => 404, 'message' => 'The requested resource was not found.']]);
        $doc = array_merge($doc, $body);
        if (isset($body['total_inc_tax'])) {
            $doc['total_inc_tax'] = number_format((float) $body['total_inc_tax'], 4, '.', '');
        }
        Db::update($db, 'orders', (int) $m[1], $doc);
        $respond(200, ['id' => (int) $m[1]] + $doc);
    case $method === 'GET' && preg_match('#^/v2/orders/(\d+)$#', $path, $m) === 1:
        $doc = Db::byId($db, 'orders', (int) $m[1]) ?? $respond(404, [['status' => 404, 'message' => 'The requested resource was not found.']]);
        $respond(200, ['id' => (int) $m[1]] + $doc);
    // ---- redirects v3 (upsert by from_path + site)
    case $method === 'GET' && $path === '/v3/storefront/redirects':
        $respond(200, $page($all('redirects')));
    case $method === 'PUT' && $path === '/v3/storefront/redirects':
        $out = [];
        foreach ((array) $body as $r) {
            $out[] = ['id' => Db::upsert($db, 'redirects', $r['site_id'] . ':' . $r['from_path'], $r)] + $r;
        }
        $respond(201, ['data' => $out, 'meta' => (object) []]);
    default:
        $respond(404, ['status' => 404, 'title' => "mock does not implement {$method} {$path}"]);
}
