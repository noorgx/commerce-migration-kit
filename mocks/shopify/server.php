<?php

declare(strict_types=1);

/**
 * Local stand-in for the Shopify Admin GraphQL API (2026-07). Every request is executed
 * against Shopify's published schema, so unknown fields or wrong types fail like they would
 * on Shopify. Implements the operations the migrator uses, keeps state in SQLite, and
 * simulates the cost-based throttle (2000-point bucket, 100 points/s).
 */

require __DIR__ . '/../vendor/autoload.php';

use Cmk\Mocks\Db;
use GraphQL\Error\DebugFlag;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Utils\AST;
use GraphQL\Utils\BuildSchema;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');
if ($path === '/health') {
    echo '{"ok":true}';
    return;
}
if (!preg_match('#^/admin/api/2026-07/graphql\.json$#', (string) $path)) {
    http_response_code(404);
    echo '{"errors":"Not Found"}';
    return;
}
if (($_SERVER['HTTP_X_SHOPIFY_ACCESS_TOKEN'] ?? '') === '') {
    http_response_code(401);
    echo '{"errors":"[API] Invalid API key or access token (unrecognized login or wrong password)"}';
    return;
}

$db = Db::open(getenv('MOCK_DB') ?: '/data/shopify.sqlite', ['products' => 'handle', 'customers' => 'email', 'orders' => 'source', 'redirects' => 'path']);
$input = json_decode((string) file_get_contents('php://input'), true) ?? [];
$query = (string) ($input['query'] ?? '');
$isMutation = (bool) preg_match('/^\s*mutation\b/', $query);
$cost = $isMutation ? 10 : 2;

// ---- throttle: leaky bucket persisted in SQLite ----------------------------------
$max = (float) (getenv('MOCK_BUCKET') ?: 2000);
$rate = (float) (getenv('MOCK_RESTORE_RATE') ?: 100);
$db->beginTransaction();
$st = $db->query("SELECT v FROM meta WHERE k = 'bucket'");
[$avail, $at] = ($row = $st->fetchColumn()) ? json_decode($row, true) : [$max, microtime(true)];
$now = microtime(true);
$avail = min($max, $avail + ($now - $at) * $rate);
$throttled = $avail < $cost;
if (!$throttled) {
    $avail -= $cost;
}
$db->prepare("INSERT INTO meta (k, v) VALUES ('bucket', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v")->execute([json_encode([$avail, $now])]);
$db->commit();
$extensions = ['cost' => ['requestedQueryCost' => $cost, 'actualQueryCost' => $throttled ? 0 : $cost,
    'throttleStatus' => ['maximumAvailable' => $max, 'currentlyAvailable' => (int) $avail, 'restoreRate' => $rate]]];
if ($throttled) {
    echo json_encode(['errors' => [['message' => 'Throttled', 'extensions' => ['code' => 'THROTTLED', 'documentation' => 'https://shopify.dev/api/usage/rate-limits']]], 'extensions' => $extensions]);
    return;
}

// ---- schema (cached AST) -----------------------------------------------------------
$schema = BuildSchema::build(AST::fromArray(require __DIR__ . '/schema.ast.php'), null, ['assumeValid' => true, 'assumeValidSDL' => true]);

$gid = static fn (string $type, int $id): string => "gid://shopify/{$type}/{$id}";
$idOf = static fn (string $gid): int => (int) substr($gid, strrpos($gid, '/') + 1);
$money = static fn (string $amount, string $cur = 'USD'): array => ['shopMoney' => ['amount' => $amount, 'currencyCode' => $cur]];
$searchValue = static fn (?string $q, string $field): ?string => $q !== null && preg_match('/' . $field . ':"?([^"\s]+)"?/', $q, $m) ? $m[1] : null;

$productView = static function (int $id, array $p) use ($gid): array {
    return ['id' => $gid('Product', $id), 'title' => $p['title'], 'handle' => $p['handle'],
        'variants' => ['nodes' => array_map(static fn (array $v, int $i) => ['id' => $gid('ProductVariant', $id * 1000 + $i), 'sku' => $v['sku'], 'price' => $v['price']],
            $p['variants'], array_keys($p['variants']))]];
};

$handlers = [
    'productSet' => function (array $a) use ($db, $productView): array {
        $in = $a['input'];
        $handle = $a['identifier']['handle'] ?? $in['handle'] ?? null;
        $errors = [];
        if (empty($in['title'])) {
            $errors[] = ['field' => ['input', 'title'], 'message' => "Title can't be blank", 'code' => 'BLANK'];
        }
        foreach ($in['variants'] ?? [] as $i => $v) {
            if (!isset($v['price']) || !is_numeric($v['price'])) {
                $errors[] = ['field' => ['input', 'variants', (string) $i, 'price'], 'message' => 'Price is invalid', 'code' => 'INVALID'];
            }
        }
        if ($errors) {
            return ['product' => null, 'userErrors' => $errors];
        }
        $doc = ['title' => $in['title'], 'handle' => $handle, 'status' => $in['status'] ?? 'ACTIVE',
            'variants' => array_map(static fn (array $v) => ['sku' => $v['sku'] ?? '', 'price' => number_format((float) $v['price'], 2, '.', '')], $in['variants'] ?? [])];
        $id = Db::upsert($db, 'products', $handle, $doc);
        return ['product' => $productView($id, $doc), 'userErrors' => []];
    },
    'customerCreate' => function (array $a) use ($db, $gid): array {
        $email = strtolower((string) ($a['input']['email'] ?? ''));
        if (Db::byKey($db, 'customers', $email) !== null) {
            return ['customer' => null, 'userErrors' => [['field' => ['email'], 'message' => 'Email has already been taken']]];
        }
        $id = Db::upsert($db, 'customers', $email, $a['input'] + ['addresses' => []]);
        return ['customer' => ['id' => $gid('Customer', $id)], 'userErrors' => []];
    },
    'customerUpdate' => function (array $a) use ($db, $gid, $idOf): array {
        $id = $idOf((string) $a['input']['id']);
        $doc = Db::byId($db, 'customers', $id);
        if ($doc === null) {
            return ['customer' => null, 'userErrors' => [['field' => ['id'], 'message' => 'Customer does not exist']]];
        }
        Db::update($db, 'customers', $id, array_merge($doc, $a['input']));
        return ['customer' => ['id' => $gid('Customer', $id)], 'userErrors' => []];
    },
    'customerAddressCreate' => function (array $a) use ($db, $gid, $idOf): array {
        $id = $idOf((string) $a['customerId']);
        $doc = Db::byId($db, 'customers', $id);
        if ($doc === null) {
            return ['address' => null, 'userErrors' => [['field' => ['customerId'], 'message' => 'Customer does not exist']]];
        }
        $doc['addresses'][] = $a['address'];
        Db::update($db, 'customers', $id, $doc);
        return ['address' => ['id' => $gid('MailingAddress', $id * 100 + count($doc['addresses']))], 'userErrors' => []];
    },
    'orderCreate' => function (array $a) use ($db, $gid): array {
        $o = $a['order'];
        $sum = 0.0;
        foreach ($o['lineItems'] ?? [] as $l) {
            $sum += (float) ($l['priceSet']['shopMoney']['amount'] ?? 0) * (int) $l['quantity'];
        }
        foreach ($o['shippingLines'] ?? [] as $s) {
            $sum += (float) $s['priceSet']['shopMoney']['amount'];
        }
        foreach ($o['taxLines'] ?? [] as $t) {
            $sum += (float) $t['priceSet']['shopMoney']['amount'];
        }
        $sum -= (float) ($o['discountCode']['itemFixedDiscountCode']['amountSet']['shopMoney']['amount'] ?? 0);
        $doc = $o + ['total' => number_format($sum, 2, '.', '')];
        $id = Db::upsert($db, 'orders', $o['sourceIdentifier'] ?? null, $doc);
        return ['order' => ['id' => $gid('Order', $id)], 'userErrors' => []];
    },
    'urlRedirectCreate' => function (array $a) use ($db, $gid): array {
        $r = $a['urlRedirect'];
        if (Db::byKey($db, 'redirects', $r['path']) !== null) {
            return ['urlRedirect' => null, 'userErrors' => [['field' => ['urlRedirect', 'path'], 'message' => 'Path has already been taken']]];
        }
        $id = Db::upsert($db, 'redirects', $r['path'], $r);
        return ['urlRedirect' => ['id' => $gid('UrlRedirect', $id), 'path' => $r['path'], 'target' => $r['target']], 'userErrors' => []];
    },
    // ---- queries
    'customers' => function (array $a) use ($db, $gid, $searchValue): array {
        $email = $searchValue($a['query'] ?? null, 'email');
        $found = $email ? Db::byKey($db, 'customers', strtolower($email)) : null;
        return ['nodes' => $found ? [['id' => $gid('Customer', $found[0])]] : []];
    },
    'orders' => function (array $a) use ($db, $gid, $searchValue): array {
        $src = $searchValue($a['query'] ?? null, 'source_identifier');
        $found = $src ? Db::byKey($db, 'orders', $src) : null;
        return ['nodes' => $found ? [['id' => $gid('Order', $found[0])]] : []];
    },
    'urlRedirects' => function (array $a) use ($db, $gid, $searchValue): array {
        $p = $searchValue($a['query'] ?? null, 'path');
        $found = $p ? Db::byKey($db, 'redirects', $p) : null;
        return ['nodes' => $found ? [['id' => $gid('UrlRedirect', $found[0]), 'target' => $found[1]['target']]] : [], 'pageInfo' => ['hasNextPage' => false]];
    },
    'product' => function (array $a) use ($db, $idOf, $productView): ?array {
        $doc = Db::byId($db, 'products', $idOf((string) $a['id']));
        return $doc === null ? null : $productView($idOf((string) $a['id']), $doc);
    },
    'order' => function (array $a) use ($db, $idOf, $money): ?array {
        $doc = Db::byId($db, 'orders', $idOf((string) $a['id']));
        return $doc === null ? null : ['totalPriceSet' => $money($doc['total'], $doc['currency'] ?? 'USD')];
    },
    'productsCount' => static fn () => ['count' => Db::count($db, 'products'), 'precision' => 'EXACT'],
    'customersCount' => static fn () => ['count' => Db::count($db, 'customers'), 'precision' => 'EXACT'],
    'ordersCount' => static fn () => ['count' => Db::count($db, 'orders'), 'precision' => 'EXACT'],
];

$resolver = static function (mixed $root, array $args, mixed $ctx, ResolveInfo $info) use ($handlers): mixed {
    if ($root === null) { // root Query/Mutation field
        $h = $handlers[$info->fieldName] ?? null;
        if ($h === null) {
            throw new \GraphQL\Error\UserError("mock does not implement {$info->fieldName}");
        }
        return $h($args);
    }
    return is_array($root) ? ($root[$info->fieldName] ?? null) : null;
};

$result = GraphQL::executeQuery($schema, $query, null, null, $input['variables'] ?? null, $input['operationName'] ?? null, $resolver);
$out = $result->toArray(DebugFlag::NONE);
$out['extensions'] = $extensions;
echo json_encode($out);
