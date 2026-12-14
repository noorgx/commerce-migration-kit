<?php

declare(strict_types=1);

namespace B2BSubs\Infrastructure;

/** Creates and upgrades the plugin tables (idempotent: dbDelta diffs the schema). */
final class Installer
{
    public const DB_VERSION = '1';

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $subs = $wpdb->prefix . 'b2bs_subscriptions';
        $renewals = $wpdb->prefix . 'b2bs_renewals';
        // order_item_id is unique: re-running the "order paid" hook never creates a second subscription.
        dbDelta("CREATE TABLE {$subs} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            quantity int(10) unsigned NOT NULL,
            billing_interval varchar(16) NOT NULL,
            anchor_day tinyint(3) unsigned NOT NULL,
            next_renewal datetime NOT NULL,
            status varchar(16) NOT NULL,
            parent_order_id bigint(20) unsigned NOT NULL,
            order_item_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY order_item (order_item_id),
            KEY due (status, next_renewal),
            KEY user (user_id)
        ) {$charset};");
        // renewal_key = subscription + period: one renewal order per period however often the job runs.
        dbDelta("CREATE TABLE {$renewals} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            subscription_id bigint(20) unsigned NOT NULL,
            renewal_key varchar(64) NOT NULL,
            order_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY renewal_key (renewal_key),
            KEY subscription (subscription_id)
        ) {$charset};");
        add_role('b2b_customer', 'B2B customer', ['read' => true]);
        update_option('b2bs_db_version', self::DB_VERSION);
    }
}
