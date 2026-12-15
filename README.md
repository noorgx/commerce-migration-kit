# Commerce Migration Kit

Showcase project (not client work). Two parts:

- **WooCommerce B2B plugin**: tier prices for B2B customers, product subscriptions with renewals, REST API.
- **Magento 2 migration tool**: moves products, customers, orders and SEO redirects to Shopify or BigCommerce. Idempotent, resumable, reconciled.

![Containers](docs/diagrams/02-containers.png)

## Results

| What | Number |
|---|---|
| Source store | Mage-OS 4.1.0 + Luma sample data: 2,038 products (179 parents, 1,859 variants), 151 customers, 302 orders placed through real checkout |
| Shopify run | 179 products, 151 customers, 302 orders, 215 redirects in 85 s, 0 failures |
| BigCommerce run | same records in 217 s, 0 failures (rate limit 450 req / 30 s honored from reset headers) |
| Reconciliation | both targets OK: counts match, 100 products checked (title + every variant price), 302 of 302 order totals match to the cent |
| Second run | 0 written, all records skipped by content hash |
| State lost | rerun writes again but target counts stay the same: upserts by natural key (handle, SKU, email, order number) |
| Tests | plugin: 24 unit + 9 integration (real WordPress 7.2 + WooCommerce 11.3.2); migrator: 27 unit + 11 contract |
| Contract bugs caught | 3 request shapes rejected by the official Shopify 2026-07 schema and BigCommerce OpenAPI specs before any live call |

Reports: [docs/results/](docs/results/).

## Screenshots
Local stack: WordPress 7.2 + WooCommerce 11.3.2 with the plugin, and the Mage-OS source store with Luma sample data.

| | |
|---|---|
| ![Guest](docs/screenshots/01-guest-product.png) **Guest:** list price only | ![B2B](docs/screenshots/02-b2b-product.png) **Signed-in B2B buyer:** the volume tiers |
| ![Cart](docs/screenshots/03-b2b-cart.png) **B2B cart:** 60 boxes at the 50+ tier ($255 saved), subscription item at its tier | ![Admin](docs/screenshots/04-admin-tier-fields.png) **Plugin fields** in the WooCommerce product editor: tiers and renewal interval |
| ![Magento](docs/screenshots/05-magento-source.png) **Migration source:** Mage-OS storefront with 2,038 products | ![Orders](docs/screenshots/06-magento-orders.png) **302 source orders** placed through checkout, all migrated and reconciled to the cent |

Shopify and BigCommerce were contract-checked mocks locally; live stores need the owner's accounts.

### WooCommerce speed (k6, 40 req/s, 60 s, 2,401 requests, 0 errors)

| Page | Stock p95 | Tuned p95 |
|---|---|---|
| Shop | 3.63 s | 118 ms |
| Product | 99 ms | 94 ms |
| Search | 105 ms | 111 ms |
| Store API | 62 ms | 61 ms |
| All pages p99 | 3.81 s | 380 ms |

- Cause found: stock Apache prefork starts 5 workers and adds them slowly, so first requests on new connections waited 3-4 s.
- Fix: workers forked ahead of traffic, short keep-alive, OPcache without timestamp checks.
- Redis object cache: no measurable change at 303 products with a local database. It matters with a remote database (RDS in the AWS layout) and larger catalogs.
- Switch: `PERF_TUNING=1`, `WP_REDIS_DISABLED=0`. Raw output in `docs/results/k6-woo-*.txt`.

## How the migration works

![Data flow](docs/diagrams/04-data-flow.png)

- Read Magento REST V1 in pages of 100. Configurable products come with their children and option labels.
- Map to one canonical model (`Product`, `Variant`, `Customer`, `Order`, `Redirect`).
- Skip records whose content hash has not changed since the last run.
- Upsert on the target by natural key, so a lost state file never creates duplicates.
- Retries: 429/408/5xx with full jitter, `X-Rate-Limit-Time-Reset-Ms` and `Retry-After` honored, Shopify cost bucket tracked. A timed-out POST is never repeated blindly.
- Failures go to a dead-letter table; `--only-failed` retries just those.
- Reconcile after each run, Markdown + JSON report.

```
php bin/migrate migrate --target=shopify --limit=20      # pilot
php bin/migrate migrate --target=shopify --dry-run
php bin/migrate migrate --target=bigcommerce             # full or delta
php bin/migrate migrate --target=bigcommerce --only-failed
php bin/migrate migrate --target=bigcommerce --entities=orders --force   # re-apply after a mapping fix
php bin/migrate reconcile --target=bigcommerce --sample=100
php bin/migrate status
```

## WooCommerce plugin

- Tiers per product (`10 = 9.00` lines), shown and applied only to the `b2b_customer` role. Money in bcmath, a tier never raises the price.
- Subscriptions: week, month, quarter, year, month-end safe. States: active, paused, past_due (7-day grace), cancelled.
- Renewals hourly via Action Scheduler. A unique renewal key per period means a double run never bills twice.
- REST: `b2bs/v1/subscriptions` list, get, pause, resume, cancel. Other users' subscriptions return 404.
- HPOS compatible. Domain classes have no WordPress imports, so they are unit tested in milliseconds.

## Targets: stand-ins, not live stores

- Shopify and BigCommerce need accounts, so CI and local runs use stand-ins in `mocks/`.
- The Shopify stand-in validates every request against the official Admin GraphQL 2026-07 schema (introspection in `contracts/`).
- The BigCommerce stand-in follows the official OpenAPI files and their rate-limit headers.
- Real store: set `SHOPIFY_URL` + `SHOPIFY_TOKEN` or `BIGCOMMERCE_URL` + `BIGCOMMERCE_TOKEN`. No code change.

## Run it

```
docker compose --profile woo up -d --build && docker compose exec wordpress woo-setup   # http://localhost:8080
docker compose --profile magento up -d --build      # first start installs Magento, about 10 min
docker compose --profile targets up -d --build
docker compose run --rm tools composer install
docker compose run --rm tools php scripts/seed-magento.php 150 300
docker compose run --rm tools php bin/migrate migrate --target=shopify
```

Local passwords are test defaults in `compose.yaml`; override them with env vars.

## Deployment and cost

![AWS](docs/diagrams/03-deployment.png)

- `deploy/terraform`: WooCommerce on AWS (ALB, Auto Scaling t4g.small, RDS MariaDB, ElastiCache Valkey, EFS, SSM). Validated in CI, not applied.
- Monthly estimate, eu-central-1, on-demand: ALB ~$20, 1x t4g.small ~$14, RDS db.t4g.small ~$30, Valkey t4g.micro ~$13, NAT ~$37, EFS + logs ~$5. About **$120/month** at 1 instance.
- Local run: free. Shopify dev stores and BigCommerce sandboxes are free.

## Design docs

- ADRs: [docs/adr](docs/adr) (source store, composer advisory exception, migration design, target stand-ins, plugin design).
- Diagrams: [docs/diagrams/architecture.drawio](docs/diagrams/architecture.drawio), 9 pages: context, containers, AWS, data flow, sequence with failure paths, use cases, modules, ERD, state machines.

## Stack

WordPress 7.2, WooCommerce 11.3.2, PHP 8.4, MariaDB 11.4, Redis 8.6, Mage-OS 4.1.0, OpenSearch 2.19, Symfony Console 7, Guzzle 7, PHPUnit 12, PHPStan, k6, Terraform (AWS provider 6.75), GitHub Actions, Trivy.
