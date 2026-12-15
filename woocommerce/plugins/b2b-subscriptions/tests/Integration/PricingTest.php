<?php

declare(strict_types=1);

namespace B2BSubs\Tests\Integration;

final class PricingTest extends StoreTestCase
{
    private function cartUnitPrice(\WP_User $user, \WC_Product $product, int $qty): string
    {
        wp_set_current_user($user->ID);
        wc_load_cart();
        WC()->cart->empty_cart();
        WC()->cart->add_to_cart($product->get_id(), $qty);
        WC()->cart->calculate_totals();
        $item = array_values(WC()->cart->get_cart())[0];
        return wc_format_decimal($item['line_subtotal'] / $qty, 2);
    }

    public function testB2BCustomerGetsTheTierPrice(): void
    {
        $p = $this->product('24.00', [['min_qty' => 10, 'price' => '21.50'], ['min_qty' => 50, 'price' => '19.75']]);
        $b2b = $this->user('b2b_customer');
        self::assertSame('24.00', $this->cartUnitPrice($b2b, $p, 9));
        self::assertSame('21.50', $this->cartUnitPrice($b2b, $p, 10));
        self::assertSame('19.75', $this->cartUnitPrice($b2b, $p, 60));
    }

    public function testRetailCustomerPaysTheRegularPrice(): void
    {
        $p = $this->product('24.00', [['min_qty' => 10, 'price' => '21.50']]);
        self::assertSame('24.00', $this->cartUnitPrice($this->user('customer'), $p, 100));
    }

    public function testBrokenTierMetaFallsBackToRegularPrice(): void
    {
        $p = $this->product('24.00');
        update_post_meta($p->get_id(), '_b2bs_tiers', '{not json');
        self::assertSame('24.00', $this->cartUnitPrice($this->user('b2b_customer'), $p, 100));
    }
}
