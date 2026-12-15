<?php

declare(strict_types=1);

namespace B2BSubs\Tests\Integration;

use PHPUnit\Framework\TestCase;

/** Creates its own users and products with a unique suffix and deletes them afterwards. */
abstract class StoreTestCase extends TestCase
{
    /** @var list<int> */
    private array $users = [];
    /** @var list<int> */
    private array $posts = [];
    protected string $suffix;

    protected function setUp(): void
    {
        $this->suffix = bin2hex(random_bytes(3));
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        foreach ($this->posts as $id) {
            $p = wc_get_product($id);
            $p?->delete(true);
        }
        foreach ($this->users as $id) {
            $wpdb->delete($wpdb->prefix . 'b2bs_subscriptions', ['user_id' => $id]);
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($id);
        }
        wp_set_current_user(0);
    }

    protected function user(string $role): \WP_User
    {
        $id = wp_insert_user(['user_login' => "it-{$role}-{$this->suffix}", 'user_email' => "it-{$role}-{$this->suffix}@example.com",
            'user_pass' => wp_generate_password(), 'role' => $role]);
        self::assertIsInt($id);
        $this->users[] = $id;
        return get_user_by('id', $id);
    }

    /** @param list<array{min_qty: int, price: string}> $tiers */
    protected function product(string $price, array $tiers = [], string $interval = ''): \WC_Product_Simple
    {
        $p = new \WC_Product_Simple();
        $p->set_name("IT product {$this->suffix}");
        $p->set_regular_price($price);
        $p->set_sku("IT-{$this->suffix}-" . count($this->posts));
        $p->update_meta_data('_b2bs_tiers', $tiers === [] ? '' : wp_json_encode($tiers));
        $p->update_meta_data('_b2bs_interval', $interval);
        $p->save();
        $this->posts[] = $p->get_id();
        return $p;
    }

    protected function paidOrder(\WP_User $user, \WC_Product $product, int $qty): \WC_Order
    {
        $order = wc_create_order(['customer_id' => $user->ID]);
        $order->add_product($product, $qty);
        $order->set_billing_email($user->user_email);
        $order->set_payment_method('cod');
        $order->calculate_totals();
        $order->save();
        $order->payment_complete();
        return wc_get_order($order->get_id());
    }
}
