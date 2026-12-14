# Source store for the migration: Mage-OS 4.1.0 (open-source Magento 2 distribution,
# public Composer repo, no Adobe keys) with the official Luma sample data.
# Test-only: served by Magento's bundled PHP router, not for production.
FROM php:8.4-cli-bookworm
RUN apt-get update && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends git unzip libicu-dev libxml2-dev libxslt1-dev libzip-dev \
       libpng-dev libjpeg62-turbo-dev libfreetype6-dev mariadb-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" bcmath gd intl pdo_mysql soap xsl zip sockets opcache \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN printf "memory_limit=4G\nmax_execution_time=0\nopcache.enable_cli=1\nopcache.memory_consumption=512\nrealpath_cache_size=10M\n" > /usr/local/etc/php/conf.d/magento.ini
WORKDIR /var/www/magento
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1
# Mage-OS 4.1.0 requires predis/predis ^2.0; Composer blocks every 2.x release for two advisories
# (PKSA-f9j7-4qg7-xnh7: command injection on Redis cluster/replication connections;
# PKSA-b567-hr8h-6y87: MONITOR regex CPU use). This test-only source store configures no Redis,
# so predis is installed but never loaded. Only these two IDs are ignored (ADR 2); the
# advisory gate stays on for everything else.
RUN composer config --global policy.advisories.ignore-id --json '["PKSA-f9j7-4qg7-xnh7","PKSA-b567-hr8h-6y87"]'
RUN composer create-project --no-interaction --no-progress --repository-url=https://repo.mage-os.org/ \
      mage-os/project-community-edition:4.1.0 . \
    && composer require --no-interaction --no-progress --update-with-dependencies \
      mage-os/module-catalog-sample-data mage-os/module-configurable-sample-data mage-os/module-customer-sample-data \
      mage-os/module-sales-sample-data mage-os/module-tax-sample-data mage-os/module-msrp-sample-data \
      mage-os/module-product-links-sample-data mage-os/module-cms-sample-data mage-os/module-theme-sample-data \
      mage-os/module-sample-data mage-os/sample-data-media \
    && composer clear-cache
COPY install.sh /usr/local/bin/magento-install
RUN chmod +x /usr/local/bin/magento-install
EXPOSE 8082
CMD ["magento-install"]
