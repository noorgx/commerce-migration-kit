<?php

declare(strict_types=1);

namespace B2BSubs\Integration;

use B2BSubs\Domain\TierPricing;

/** Applies B2B tier prices in the cart and shows them on product pages. */
final class Pricing
{
    public const META_TIERS = '_b2bs_tiers';

    public function register(): void
    {
        add_action('woocommerce_before_calculate_totals', [$this, 'applyToCart'], 20);
        add_filter('woocommerce_get_price_html', [$this, 'priceHtml'], 20, 2);
    }

    public static function isB2B(?\WP_User $user = null): bool
    {
        $user ??= wp_get_current_user();
        return $user->exists() && in_array('b2b_customer', (array) $user->roles, true);
    }

    public static function tiersFor(\WC_Product $product): ?TierPricing
    {
        $id = $product->get_parent_id() ?: $product->get_id();
        $raw = get_post_meta($id, self::META_TIERS, true);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            /** @var list<array{min_qty: int, price: string}> $rows */
            $rows = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            return TierPricing::fromArray($rows);
        } catch (\JsonException|\InvalidArgumentException) {
            return null; // bad meta never breaks checkout: fall back to the normal price
        }
    }

    public function applyToCart(\WC_Cart $cart): void
    {
        if ((is_admin() && !wp_doing_ajax()) || !self::isB2B()) {
            return;
        }
        foreach ($cart->get_cart() as $item) {
            /** @var \WC_Product $product */
            $product = $item['data'];
            $tiers = self::tiersFor($product);
            if ($tiers === null) {
                continue;
            }
            $base = (string) $product->get_regular_price('edit');
            if ($base === '') {
                continue;
            }
            $product->set_price($tiers->unitPrice($base, (int) $item['quantity'], true));
        }
    }

    public function priceHtml(string $html, \WC_Product $product): string
    {
        if (!self::isB2B() || is_admin()) {
            return $html;
        }
        $tiers = self::tiersFor($product);
        if ($tiers === null) {
            return $html;
        }
        $rows = array_map(static fn (array $t): string => sprintf(
            '<li>%s+ : %s</li>', esc_html((string) $t['min_qty']), wp_kses_post(wc_price((float) $t['price']))), $tiers->toArray());
        return $html . '<ul class="b2bs-tiers" aria-label="' . esc_attr__('Volume prices', 'b2b-subscriptions') . '">' . implode('', $rows) . '</ul>';
    }
}
