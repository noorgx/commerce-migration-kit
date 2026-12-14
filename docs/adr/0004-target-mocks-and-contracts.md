# 4. Targets: contract tests against official specs, stateful local mocks

Date: 2026-12-14. Status: accepted.

## Context
Shopify and BigCommerce need accounts (a Shopify dev store, a BigCommerce sandbox). The tool must be testable without them, and must not drift from the real APIs.

## Decision
- **Contracts in the repo** (`contracts/`): Shopify Admin GraphQL 2026-07 introspection (from Shopify's public schema endpoint, 3,552 types) and 6 BigCommerce OpenAPI files (docs.bigcommerce.com).
- **Contract tests**: every GraphQL document the Shopify writer sends is executed with its real variables against the official schema; every BigCommerce request is validated against the official OpenAPI file. They found 3 real bugs before any mock existed: `CustomerInput.addresses` does not exist in 2026-07 (addresses now use `customerAddressCreate`); `include_fields=id` is not allowed; v2 order money fields are strings, not numbers.
- **BigCommerce spec quirks**: products.v3.yaml uses `required: [post]` inside property schemas and `maximum`/`minimum` on arrays. The test harness rewrites only those (verb-only `required` dropped; array `maximum`/`minimum` -> `maxItems`/`minItems`).
- **Mocks** (`mocks/`): Shopify mock executes requests against the official schema with resolvers for the operations used, SQLite state, and a simulated cost bucket; BigCommerce mock enforces the same uniqueness rules and rate-limit headers. Used for end-to-end runs and numbers.

## Consequences
Real stores need only `SHOPIFY_URL`/`SHOPIFY_TOKEN` or `BIGCOMMERCE_URL`/`BIGCOMMERCE_TOKEN`. The mocks do not model everything (images, inventory locations, taxes beyond a single line).
