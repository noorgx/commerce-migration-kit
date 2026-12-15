#!/bin/bash
# Boots one WordPress instance: Docker, EFS for uploads, secrets from SSM, then the image.
set -euo pipefail
dnf install -y docker amazon-efs-utils
systemctl enable --now docker
mkdir -p /srv/uploads
mount -t efs -o tls ${efs_id}:/ /srv/uploads
echo "${efs_id}:/ /srv/uploads efs _netdev,tls 0 0" >> /etc/fstab
DB_PASSWORD=$(aws ssm get-parameter --region ${region} --name /woo/db_password --with-decryption --query Parameter.Value --output text)
docker run -d --restart unless-stopped --name wordpress -p 80:80 \
  -e WORDPRESS_DB_HOST=${db_host} -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_NAME=wordpress -e WORDPRESS_DB_PASSWORD="$DB_PASSWORD" \
  -e PERF_TUNING=1 -e WP_REDIS_DISABLED=0 \
  -e WORDPRESS_CONFIG_EXTRA="define('WP_REDIS_HOST','${redis_host}'); define('WP_HOME','https://${domain_name}'); define('WP_SITEURL','https://${domain_name}'); define('FORCE_SSL_ADMIN', true); if (isset(\$_SERVER['HTTP_X_FORWARDED_PROTO']) && \$_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') { \$_SERVER['HTTPS'] = 'on'; } define('DISABLE_WP_CRON', true);" \
  -v /srv/uploads:/var/www/html/wp-content/uploads \
  ${image}
# WP-Cron disabled per request; Action Scheduler (renewals) runs from a real cron every minute.
echo "* * * * * root docker exec wordpress wp --allow-root cron event run --due-now >/dev/null 2>&1" > /etc/cron.d/wp-cron
