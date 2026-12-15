<?php

declare(strict_types=1);

namespace B2BSubs\Tests\Integration;

use B2BSubs\Domain\SubscriptionStatus;

final class SubscriptionFlowTest extends StoreTestCase
{
    public function testPaidOrderStartsOneSubscriptionEvenIfHooksFireTwice(): void
    {
        $user = $this->user('b2b_customer');
        $order = $this->paidOrder($user, $this->product('18.50', [], 'month'), 2);
        do_action('woocommerce_order_status_completed', $order->get_id()); // second hook for the same order
        $subs = b2bs_container()->repo()->forUser($user->ID);
        self::assertCount(1, $subs);
        self::assertSame(2, $subs[0]->quantity);
        self::assertSame(SubscriptionStatus::Active, $subs[0]->status);
    }

    public function testNonSubscriptionProductStartsNothing(): void
    {
        $user = $this->user('customer');
        $this->paidOrder($user, $this->product('5.00'), 1);
        self::assertSame([], b2bs_container()->repo()->forUser($user->ID));
    }

    public function testRenewalRunsTwiceButCreatesOneOrderPerPeriod(): void
    {
        global $wpdb;
        $user = $this->user('b2b_customer');
        $product = $this->product('18.50', [['min_qty' => 5, 'price' => '16.90']], 'month');
        $this->paidOrder($user, $product, 5);
        $sub = b2bs_container()->repo()->forUser($user->ID)[0];
        $wpdb->update($wpdb->prefix . 'b2bs_subscriptions', ['next_renewal' => gmdate('Y-m-d H:i:s', time() - 60)], ['id' => $sub->id]);
        $due = b2bs_container()->repo()->find((int) $sub->id);

        $first = b2bs_container()->renewals()->run();
        $second = b2bs_container()->renewals()->run();

        self::assertSame(1, $first['renewed']);
        self::assertSame(0, $second['renewed'], 'schedule moved forward, nothing is due any more');
        $renewals = b2bs_container()->repo()->renewals((int) $sub->id);
        self::assertCount(1, $renewals);
        $order = wc_get_order($renewals[0]['order_id']);
        self::assertSame('pending', $order->get_status());
        self::assertSame('84.50', wc_format_decimal($order->get_total(), 2), 'B2B tier price on the renewal (5 x 16.90)');
        $after = b2bs_container()->repo()->find((int) $sub->id);
        self::assertGreaterThan($due->nextRenewal, $after->nextRenewal);
    }
}
