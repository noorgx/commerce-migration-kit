#!/bin/sh
# First start: install against MariaDB + OpenSearch, load sample data, create an integration
# token for the migrator. Later starts: just serve.
set -e
cd /var/www/magento
if [ ! -f app/etc/env.php ]; then
  until mysqladmin ping -h "$DB_HOST" -u magento -pmagento --silent; do sleep 2; done
  until curl -s "http://$SEARCH_HOST:9200" >/dev/null; do sleep 2; done
  bin/magento setup:install --no-interaction \
    --base-url="$BASE_URL" --db-host="$DB_HOST" --db-name=magento --db-user=magento --db-password=magento \
    --admin-firstname=Test --admin-lastname=Admin --admin-email=admin@example.com \
    --admin-user="$ADMIN_USER" --admin-password="$ADMIN_PASSWORD" \
    --language=en_US --currency=USD --timezone=UTC --use-rewrites=1 \
    --search-engine=opensearch --opensearch-host="$SEARCH_HOST" --opensearch-port=9200 \
    --backend-frontname=admin --cleanup-database
  bin/magento deploy:mode:set developer
  bin/magento config:set oauth/consumer/enable_integration_as_bearer 1
  # Local test store only: 2FA would block API tokens for the migrator. One module per call, so a
  # module missing from this distribution cannot make the whole command fail silently.
  bin/magento module:disable MageOS_PasskeyAuth Magento_TwoFactorAuth  # Mage-OS passkeys depend on 2FA
  bin/magento module:status Magento_AdminAdobeImsTwoFactorAuth >/dev/null 2>&1 && bin/magento module:disable Magento_AdminAdobeImsTwoFactorAuth || true
  bin/magento setup:upgrade --keep-generated
  bin/magento indexer:reindex || true
  bin/magento cache:flush
fi
exec php -S 0.0.0.0:8082 -t ./pub/ ./phpserver/router.php
