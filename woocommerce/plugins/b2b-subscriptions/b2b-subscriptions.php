<?php
/**
 * Plugin Name:       B2B Pricing & Subscriptions for WooCommerce
 * Description:       Volume prices for B2B customers and simple recurring orders. Showcase project.
 * Version:           1.0.0
 * Requires at least: 7.0
 * Requires PHP:      8.3
 * Requires Plugins:  woocommerce
 * WC requires at least: 10.0
 * License:           GPL-2.0-or-later
 * Text Domain:       b2b-subscriptions
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/vendor/autoload.php';

function b2bs_container(): \B2BSubs\Container
{
    static $c = null;
    return $c ??= new \B2BSubs\Container();
}

register_activation_hook(__FILE__, [\B2BSubs\Infrastructure\Installer::class, 'install']);

// Works with WooCommerce's order tables (HPOS) as well as legacy post storage.
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', static function (): void {
    if (!class_exists('WooCommerce')) {
        return;
    }
    if (get_option('b2bs_db_version') !== \B2BSubs\Infrastructure\Installer::DB_VERSION) {
        \B2BSubs\Infrastructure\Installer::install();
    }
    b2bs_container()->boot();
});
