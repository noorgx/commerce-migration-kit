#!/bin/sh
# Installs WordPress + WooCommerce + Redis object cache and seeds a small B2B catalog.
# Idempotent: safe to run again. Usage: docker compose exec wordpress woo-setup
set -e
WP="wp --allow-root --path=/var/www/html"
URL="${SITE_URL:-http://localhost:8080}"

if ! $WP core is-installed 2>/dev/null; then
  $WP core install --url="$URL" --title="B2B Demo Store" --admin_user=admin --admin_password="${WP_ADMIN_PASSWORD:-admin-local-only}" \
    --admin_email=admin@example.com --skip-email
fi
$WP plugin is-installed woocommerce || $WP plugin install woocommerce --version=11.3.2
$WP plugin is-installed redis-cache || $WP plugin install redis-cache --version=3.1.1
$WP plugin activate woocommerce redis-cache b2b-subscriptions
$WP option update woocommerce_currency USD
$WP option update woocommerce_default_country US:CA
$WP option update woocommerce_coming_soon no
$WP option update woocommerce_onboarding_profile '{"skipped":true}' --format=json
$WP option update woocommerce_enable_guest_checkout yes
$WP rewrite structure '/%postname%/' --hard
# Cash on delivery: lets renewal and checkout tests complete without a payment provider.
$WP option update woocommerce_cod_settings '{"enabled":"yes","title":"Invoice","description":"Pay by invoice"}' --format=json

if [ "${WP_REDIS_DISABLED:-0}" != "1" ]; then $WP redis enable --force || true; else $WP redis disable || true; fi

# Seed once: 3 products (one subscription), a B2B buyer and a retail buyer.
if [ -z "$($WP option get b2bs_seeded 2>/dev/null || true)" ]; then
  mk() { $WP wc product create --user=admin --porcelain --name="$1" --regular_price="$2" --sku="$3" --manage_stock=true --stock_quantity=10000; }
  P1=$(mk "Copy paper A4, box of 5 reams" 24.00 PAPER-A4-5)
  P2=$(mk "Toner cartridge 85A" 59.90 TONER-85A)
  P3=$(mk "Coffee beans 1 kg, monthly" 18.50 COFFEE-1KG)
  $WP post meta update "$P1" _b2bs_tiers '[{"min_qty":10,"price":"21.50"},{"min_qty":50,"price":"19.75"},{"min_qty":200,"price":"18.00"}]'
  $WP post meta update "$P2" _b2bs_tiers '[{"min_qty":5,"price":"54.00"},{"min_qty":20,"price":"49.00"}]'
  $WP post meta update "$P3" _b2bs_tiers '[{"min_qty":5,"price":"16.90"}]'
  $WP post meta update "$P3" _b2bs_interval month
  $WP user create buyer-b2b b2b@example.com --role=b2b_customer --user_pass="${WP_TEST_PASSWORD:-test-local-only}" --first_name=Bea --last_name=Buyer
  $WP user create buyer-retail retail@example.com --role=customer --user_pass="${WP_TEST_PASSWORD:-test-local-only}" --first_name=Rae --last_name=Retail
  # 300 extra simple products so page timing measures a real catalog query, not an empty shop
  $WP eval 'for ($i = 1; $i <= 300; $i++) { $p = new WC_Product_Simple(); $p->set_name("Office item $i"); $p->set_regular_price(sprintf("%.2f", $i % 90 + 4.99)); $p->set_sku("OFFICE-$i"); $p->save(); }'
  $WP option update b2bs_seeded 1
fi
echo "store ready at $URL"
