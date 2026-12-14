<?php

declare(strict_types=1);

namespace B2BSubs\Integration;

use B2BSubs\Domain\Interval;
use B2BSubs\Domain\Subscription;
use B2BSubs\Infrastructure\SubscriptionRepository;

/** Starts a subscription for each subscription line once an order is paid. */
final class Subscriptions
{
    public function __construct(private readonly SubscriptionRepository $repo)
    {
    }

    public function register(): void
    {
        // Fires once per order when payment completes; also safe if fired again (unique order_item_id).
        add_action('woocommerce_payment_complete', [$this, 'startFromOrder']);
        add_action('woocommerce_order_status_completed', [$this, 'startFromOrder']);
    }

    public function startFromOrder(int $orderId): void
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof \WC_Order || $order->get_meta('_b2bs_renewal_of') || !$order->get_customer_id()) {
            return; // renewals do not start new subscriptions; guests cannot subscribe
        }
        $paidAt = $order->get_date_paid() ?? $order->get_date_created();
        $paid = new \DateTimeImmutable('@' . ($paidAt?->getTimestamp() ?? time()));
        foreach ($order->get_items() as $itemId => $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }
            $productId = $item->get_product_id();
            $interval = Interval::tryFrom((string) get_post_meta($productId, ProductFields::META_INTERVAL, true));
            if ($interval === null) {
                continue;
            }
            $this->repo->insertOnce(Subscription::start($order->get_customer_id(), $productId, $item->get_quantity(), $interval, $paid, $orderId, (int) $itemId));
        }
    }
}
