# 3. Migration tool: idempotent upserts, local state, reconciliation

Date: 2026-12-14. Status: accepted.

## Decision
- **Canonical model** (Product, Variant, Customer, Order, Redirect) between one source reader and one writer per target. Adding a target = one class.
- **Natural keys on the target**: Shopify `productSet(identifier: {handle})`, customers by email, orders by `sourceIdentifier` (Magento order number), redirects by path; BigCommerce products by SKU, customers by email, orders by a `magento:<number>` staff note, redirects by `PUT` (upsert by from_path). A lost local state cannot create duplicates (tested: state deleted, rerun, counts unchanged).
- **Local state** (SQLite): source id -> target id + content hash. Unchanged records are skipped; changed ones are updated (incremental reruns for cutover day). Refused records go to a failures table and the run continues; `--only-failed` retries them.
- **HTTP**: retries on 429/5xx/network errors with full-jitter backoff; honours `X-Rate-Limit-Time-Reset-Ms` (BigCommerce) and `Retry-After`; a timed-out POST is never repeated (it may have created the order). Shopify: a cost throttle reads `extensions.cost.throttleStatus` and waits before the bucket runs out.
- **Reconciliation** after each run: counts (source, id map, target), title and every variant price on a product sample, every order total to the cent.
- Orders migrate as historical, already paid records (no payments, no emails, inventory bypassed).

## Rejected
- Shopify Bulk Operations / BigCommerce batch imports: faster for very large catalogs but lose per-record error handling; worth it above ~50k products.
- Writing directly to target databases: not possible (SaaS) and not wanted.
