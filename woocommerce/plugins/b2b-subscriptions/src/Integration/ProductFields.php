<?php

declare(strict_types=1);

namespace B2BSubs\Integration;

use B2BSubs\Domain\Interval;
use B2BSubs\Domain\TierPricing;

/** Product edit screen: B2B tiers and subscription interval. */
final class ProductFields
{
    public const META_INTERVAL = '_b2bs_interval';

    public function register(): void
    {
        add_action('woocommerce_product_options_pricing', [$this, 'render']);
        add_action('woocommerce_admin_process_product_object', [$this, 'save']);
    }

    public function render(): void
    {
        global $post;
        $tiers = (string) get_post_meta($post->ID, Pricing::META_TIERS, true);
        woocommerce_wp_textarea_input([
            'id' => 'b2bs_tiers',
            'label' => __('B2B volume prices', 'b2b-subscriptions'),
            'description' => __('One per line: minimum quantity = unit price, e.g. 10 = 9.00', 'b2b-subscriptions'),
            'desc_tip' => true,
            'value' => self::tiersToText($tiers),
        ]);
        woocommerce_wp_select([
            'id' => 'b2bs_interval',
            'label' => __('Subscription', 'b2b-subscriptions'),
            'options' => ['' => __('Not a subscription', 'b2b-subscriptions')] + array_combine(
                array_map(static fn (Interval $i): string => $i->value, Interval::cases()),
                array_map(static fn (Interval $i): string => ucfirst($i->value) . 'ly', Interval::cases())),
            'value' => (string) get_post_meta($post->ID, self::META_INTERVAL, true),
        ]);
        wp_nonce_field('b2bs_save', 'b2bs_nonce');
    }

    public function save(\WC_Product $product): void
    {
        if (!isset($_POST['b2bs_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['b2bs_nonce'])), 'b2bs_save')) {
            return;
        }
        $text = isset($_POST['b2bs_tiers']) ? sanitize_textarea_field(wp_unslash($_POST['b2bs_tiers'])) : '';
        try {
            $tiers = self::textToTiers($text);
            $product->update_meta_data(Pricing::META_TIERS, $tiers === null ? '' : wp_json_encode($tiers->toArray()));
        } catch (\InvalidArgumentException $e) {
            \WC_Admin_Meta_Boxes::add_error(sprintf(__('B2B prices not saved: %s', 'b2b-subscriptions'), $e->getMessage()));
        }
        $interval = isset($_POST['b2bs_interval']) ? sanitize_key(wp_unslash($_POST['b2bs_interval'])) : '';
        $product->update_meta_data(self::META_INTERVAL, Interval::tryFrom($interval)->value ?? '');
    }

    /** "10 = 9.00\n50 = 8.25" -> tiers; empty text -> null. */
    public static function textToTiers(string $text): ?TierPricing
    {
        $rows = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^\s*(\d+)\s*=\s*(\d+(?:\.\d{1,4})?)\s*$/', $line, $m)) {
                throw new \InvalidArgumentException("cannot read line \"{$line}\"");
            }
            $rows[] = ['min_qty' => (int) $m[1], 'price' => $m[2]];
        }
        return $rows === [] ? null : TierPricing::fromArray($rows);
    }

    private static function tiersToText(string $json): string
    {
        $rows = json_decode($json, true);
        return is_array($rows) ? implode("\n", array_map(static fn (array $r): string => "{$r['min_qty']} = {$r['price']}", $rows)) : '';
    }
}
