# 2. Scoped exception for two predis advisories in the source image

Date: 2026-12-14. Status: accepted.

## Context
Composer blocks installing packages with known security advisories. Mage-OS 4.1.0 requires `predis/predis ^2.0`, and every 2.x release is flagged:
- PKSA-f9j7-4qg7-xnh7 (critical): command injection through re-parsed buffers on Redis cluster/replication connections, <= 3.6.0
- PKSA-b567-hr8h-6y87 (medium): quadratic regex in MONITOR parsing, <= 3.7.0

## Decision
Ignore exactly these two advisory IDs, in the Magento source image only (`policy.advisories.ignore-id`). The gate stays on for every other package and advisory.

## Why it is safe here
The source store configures no Redis (file cache, database sessions), so predis is installed but never loaded. The image is a local test source, never exposed. Forcing predis 3.x would break Mage-OS's declared constraint.

## Revisit
When Mage-OS allows predis 3.8+, drop the exception.
