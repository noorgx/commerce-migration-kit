<?php

declare(strict_types=1);

namespace B2BSubs\Integration;

use B2BSubs\Domain\Subscription;
use B2BSubs\Domain\SubscriptionStatus;
use B2BSubs\Infrastructure\SubscriptionRepository;

/**
 * Hourly job (Action Scheduler, shipped with WooCommerce): creates renewal orders for due
 * subscriptions and marks unpaid ones past due after the grace period. Safe to run twice
 * at once: a renewal period is claimed through a unique key before the schedule moves.
 */
final class Renewals
{
    public const HOOK = 'b2bs_process_renewals';

    public function __construct(private readonly SubscriptionRepository $repo)
    {
    }

    public function register(): void
    {
        add_action(self::HOOK, function (): void {
            $this->run();
        });
        add_action('init', static function (): void {
            if (function_exists('as_has_scheduled_action') && !as_has_scheduled_action(self::HOOK)) {
                as_schedule_recurring_action(time() + 60, HOUR_IN_SECONDS, self::HOOK, [], 'b2b-subscriptions');
            }
        });
        add_action('woocommerce_order_status_changed', [$this, 'onRenewalPaid'], 10, 3);
    }

    /** @return array{renewed: int, skipped: int, past_due: int} */
    public function run(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $stats = ['renewed' => 0, 'skipped' => 0, 'past_due' => 0];
        foreach ($this->repo->due($now) as $sub) {
            if ($this->repo->renewalClaimed($sub)) {
                $this->repo->save($sub->advance()); // order exists, schedule did not move (crash between steps)
                $stats['skipped']++;
                continue;
            }
            $order = $this->createRenewalOrder($sub);
            if ($order === null) {
                continue;
            }
            if (!$this->repo->claimRenewal($sub, $order->get_id())) {
                $order->delete(true); // another run won the race for this period
                $stats['skipped']++;
                continue;
            }
            $this->repo->save($sub->advance());
            $stats['renewed']++;
        }
        $stats['past_due'] = $this->markPastDue($now);
        return $stats;
    }

    private function createRenewalOrder(Subscription $sub): ?\WC_Order
    {
        $product = wc_get_product($sub->productId);
        $user = get_user_by('id', $sub->userId);
        if (!$product instanceof \WC_Product || !$user instanceof \WP_User) {
            return null;
        }
        $order = wc_create_order(['customer_id' => $sub->userId, 'created_via' => 'b2b-subscriptions']);
        if (is_wp_error($order)) {
            return null;
        }
        $base = (string) $product->get_regular_price('edit');
        $tiers = Pricing::tiersFor($product);
        $unit = $tiers && Pricing::isB2B($user) ? $tiers->unitPrice($base, $sub->quantity, true) : $base;
        $order->add_product($product, $sub->quantity, ['subtotal' => (float) bcmul($unit, (string) $sub->quantity, 2), 'total' => (float) bcmul($unit, (string) $sub->quantity, 2)]);
        $parent = wc_get_order($sub->parentOrderId);
        if ($parent instanceof \WC_Order) {
            $order->set_address($parent->get_address('billing'), 'billing');
            $order->set_address($parent->get_address('shipping'), 'shipping');
        }
        $order->update_meta_data('_b2bs_renewal_of', (string) $sub->id);
        $order->calculate_totals();
        $order->set_status('pending', __('Subscription renewal created.', 'b2b-subscriptions'));
        $order->save();
        // Customer invoice email: contains the pay link for the pending renewal.
        $mailer = WC()->mailer()->get_emails();
        $invoice = $mailer['WC_Email_Customer_Invoice'] ?? null;
        if ($invoice instanceof \WC_Email_Customer_Invoice) {
            $invoice->trigger($order->get_id(), $order);
        }
        return $order;
    }

    private function markPastDue(\DateTimeImmutable $now): int
    {
        global $wpdb;
        $renewals = $wpdb->prefix . 'b2bs_renewals';
        $rows = $wpdb->get_results("SELECT subscription_id, order_id, created_at FROM {$renewals} WHERE created_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)", ARRAY_A) ?: [];
        $n = 0;
        foreach ($rows as $r) {
            $order = wc_get_order((int) $r['order_id']);
            $sub = $this->repo->find((int) $r['subscription_id']);
            if (!$order instanceof \WC_Order || $sub === null || $order->is_paid() || $sub->status !== SubscriptionStatus::Active) {
                continue;
            }
            if ($sub->overdue(new \DateTimeImmutable($r['created_at'], new \DateTimeZone('UTC')), $now)) {
                $this->repo->save($sub->transition(SubscriptionStatus::PastDue));
                $n++;
            }
        }
        return $n;
    }

    /** Paying the overdue renewal reactivates a past-due subscription. */
    public function onRenewalPaid(int $orderId, string $from, string $to): void
    {
        if (!in_array($to, ['processing', 'completed'], true)) {
            return;
        }
        $order = wc_get_order($orderId);
        $subId = $order instanceof \WC_Order ? (int) $order->get_meta('_b2bs_renewal_of') : 0;
        $sub = $subId ? $this->repo->find($subId) : null;
        if ($sub !== null && $sub->status === SubscriptionStatus::PastDue) {
            $this->repo->save($sub->transition(SubscriptionStatus::Active));
        }
    }
}
