<?php

declare(strict_types=1);

namespace Cmk\Migrator\Target;

use Cmk\Migrator\Model\Customer;
use Cmk\Migrator\Model\Order;
use Cmk\Migrator\Model\Product;
use Cmk\Migrator\Model\Redirect;

/**
 * A destination store. Every write is an upsert keyed by a natural key (handle, SKU, email,
 * order number, redirect path) so a crashed or repeated run never creates duplicates, even
 * when the local id map is lost.
 */
interface Target
{
    public function name(): string;

    /** @return string target product id */
    public function upsertProduct(Product $p): string;

    /** @return string target customer id */
    public function upsertCustomer(Customer $c): string;

    /**
     * @param array<string, string> $variantIds SKU => target variant id
     * @return string target order id
     */
    public function createOrder(Order $o, ?string $customerId, array $variantIds): string;

    public function upsertRedirect(Redirect $r): string;

    /** URL path of a migrated product on the new store, for redirects. */
    public function productPath(Product $p): string;

    /** @return array<string, string> SKU => variant id for a migrated product */
    public function variantIds(string $productId): array;

    /** @return array{products: int, customers: int, orders: int, redirects: int} */
    public function counts(): array;

    /** @return array{title: string, variants: array<string, string>}|null price by SKU, for reconciliation */
    public function fetchProduct(string $productId): ?array;

    /** @return string|null order total as a decimal string */
    public function fetchOrderTotal(string $orderId): ?string;
}
