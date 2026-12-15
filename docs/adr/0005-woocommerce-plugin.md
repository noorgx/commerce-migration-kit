# 5. WooCommerce plugin: domain core, thin hooks, idempotent subscriptions

Date: 2026-12-14. Status: accepted.

## Decision
- **Domain classes without WordPress** (tier pricing, intervals, subscription state machine): unit tested in milliseconds. Money in decimal strings with bcmath.
- **B2B pricing**: role `b2b_customer`; per-product quantity breaks in post meta; applied in `woocommerce_before_calculate_totals`; a tier never raises the price; bad meta falls back to the regular price instead of breaking checkout.
- **Subscriptions**: custom tables (not post meta) with a unique key on the order item, so the "order paid" hook firing twice creates one subscription. Renewals run hourly in Action Scheduler (bundled with WooCommerce); a unique renewal key (subscription + period) means two concurrent runs create one order. Month-based schedules keep the anchor day (Jan 31 -> Feb 28 -> Mar 31).
- **REST** (`b2bs/v1`): customers manage only their own subscriptions; "not yours" returns 404 like "missing"; illegal transitions return 409; repeating a request is not an error.
- HPOS (custom order tables) compatible.

## Rejected
WooCommerce Subscriptions (paid extension) and full payment-token renewals: out of scope; renewals create pending orders with a pay link (invoice email).
