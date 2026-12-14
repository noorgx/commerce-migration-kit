# PHP toolchain for tests, static analysis and the migrator CLI (no local PHP needed).
FROM php:8.4-cli-bookworm
RUN apt-get update && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev libsqlite3-dev mariadb-client subversion \
    && docker-php-ext-install -j"$(nproc)" bcmath intl zip pdo_sqlite pdo_mysql mysqli pcntl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN printf "memory_limit=1G\n" > /usr/local/etc/php/conf.d/tools.ini
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app
