# Local stand-ins for Shopify (GraphQL, :8090) and BigCommerce (REST, :8091). Test use only.
FROM php:8.4-cli-bookworm
RUN apt-get update && apt-get upgrade -y --no-install-recommends && apt-get install -y --no-install-recommends unzip libsqlite3-dev \
    && docker-php-ext-install pdo_sqlite opcache && rm -rf /var/lib/apt/lists/* \
    && printf "opcache.enable_cli=1\nopcache.enable=1\nopcache.memory_consumption=256\nopcache.validate_timestamps=0\nmemory_limit=512M\n" > /usr/local/etc/php/conf.d/mock.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /mocks
COPY mocks/composer.json ./
RUN composer install --no-dev --no-interaction --no-progress
COPY mocks/ ./
COPY contracts/shopify/admin-2026-07.json /tmp/admin.json
RUN composer dump-autoload --no-dev && php shopify/build-schema.php /tmp/admin.json shopify/schema.ast.php && rm /tmp/admin.json && mkdir -p /data
EXPOSE 8090 8091
