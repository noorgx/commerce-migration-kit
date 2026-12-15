#!/bin/sh
# Enables the tuned OPcache and Apache worker profile only when PERF_TUNING=1, then hands over to the stock entrypoint.
set -e
if [ "${PERF_TUNING:-0}" = "1" ]; then
  cp /opt/tuning/opcache-tuned.ini /usr/local/etc/php/conf.d/zz-opcache-tuned.ini
  cp /opt/tuning/prefork-tuned.conf /etc/apache2/conf-enabled/zz-prefork-tuned.conf
else
  rm -f /usr/local/etc/php/conf.d/zz-opcache-tuned.ini /etc/apache2/conf-enabled/zz-prefork-tuned.conf
fi
exec docker-entrypoint.sh "$@"
