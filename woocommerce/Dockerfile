# WordPress 7.2 + WooCommerce test store, with WP-CLI and phpredis for the Redis object cache.
# Speed tuning is switchable for before/after measurements:
#   PERF_TUNING=1      -> tuned OPcache (no timestamp checks, larger cache) and Apache workers
#                         forked ahead of traffic (stock prefork starts 5 and adds them slowly)
#   WP_REDIS_DISABLED=1 -> no persistent object cache
FROM wordpress:7.2.0-php8.4-apache
RUN apt-get update && apt-get upgrade -y --no-install-recommends && rm -rf /var/lib/apt/lists/* \
    && pecl install redis && docker-php-ext-enable redis \
    && curl -fsSL -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar \
    && chmod +x /usr/local/bin/wp \
    && printf "memory_limit=512M\n" > /usr/local/etc/php/conf.d/memory.ini \
    && mkdir -p /opt/tuning \
    && printf "opcache.enable=1\nopcache.memory_consumption=256\nopcache.interned_strings_buffer=32\nopcache.max_accelerated_files=20000\nopcache.validate_timestamps=0\nrealpath_cache_size=4096K\nrealpath_cache_ttl=600\n" > /opt/tuning/opcache-tuned.ini \
    && printf "<IfModule mpm_prefork_module>\n StartServers 32\n MinSpareServers 32\n MaxSpareServers 64\n MaxRequestWorkers 96\n MaxConnectionsPerChild 2000\n</IfModule>\nKeepAliveTimeout 2\n" > /opt/tuning/prefork-tuned.conf
COPY woocommerce/setup.sh /usr/local/bin/woo-setup
COPY woocommerce/entrypoint.sh /usr/local/bin/tuned-entrypoint
RUN chmod +x /usr/local/bin/woo-setup /usr/local/bin/tuned-entrypoint
ENTRYPOINT ["tuned-entrypoint"]
CMD ["apache2-foreground"]
