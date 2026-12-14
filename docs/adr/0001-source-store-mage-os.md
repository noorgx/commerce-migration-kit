# 1. Source store: Mage-OS 4.1.0 with the official sample data

Date: 2026-12-14. Status: accepted.

## Options compared
| Option | Why not / why |
|---|---|
| Adobe Magento Open Source via repo.magento.com | needs Adobe marketplace keys (an account) to install |
| bitnami/magento image | deprecated by Bitnami; moving to an archive repo |
| Community images (alexcheng, mappia) | third-party provenance, often behind on versions |
| **Mage-OS 4.1.0** (open-source Magento 2 distribution) | public Composer repo, no keys; same modules and REST V1 API; PHP 8.3-8.5 |

## Decision
- Image built from `php:8.4-cli` with the extensions Mage-OS lists, `composer create-project` from repo.mage-os.org, plus the official Luma sample data (2,038 catalog rows: 147 configurable, 32 simple visible, 1,859 child variants).
- Served by Magento's bundled PHP router (`phpserver/router.php`): enough for a test source; not a production setup.
- Seeded on top with 150 customers and 300 orders through Magento's own REST checkout (`scripts/seed-magento.php`), so totals are Magento's.

## Consequences
- 2FA and Mage-OS passkeys are disabled in this local store so the migrator can get an admin token. A real migration uses an Integration token instead (`MAGENTO_TOKEN`).
