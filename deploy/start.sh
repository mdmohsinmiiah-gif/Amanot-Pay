#!/bin/sh
# ঢাকা কিচেন: অ্যাপ কন্টেইনার চালু করার স্ক্রিপ্ট (Docker, php:8.3-apache)
set -e
APP=/opt/app
echo "[dhakakitchen] PHP এক্সটেনশন বসানো হচ্ছে..."
php -m | grep -q pdo_mysql || docker-php-ext-install pdo_mysql >/tmp/ext.log 2>&1
a2enmod rewrite headers >/dev/null
sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf
printf 'upload_max_filesize=8M\npost_max_size=10M\nmemory_limit=256M\nexpose_php=Off\ndate.timezone=Asia/Kuala_Lumpur\n' > /usr/local/etc/php/conf.d/dk.ini
mkdir -p /var/www/html/uploads /var/www/html/api/uploads/private
cp -a $APP/public_html/. /var/www/html/
if [ "$FORCE_HTTPS" != "1" ]; then sed -i '/RewriteCond %{HTTPS} off/,+1d' /var/www/html/.htaccess; fi
php $APP/deploy/write_config.php > /var/www/html/api/config.php
chmod 640 /var/www/html/api/config.php
chown -R www-data:www-data /var/www/html/uploads /var/www/html/api/uploads /var/www/html/api/config.php
echo "[dhakakitchen] ডাটাবেস প্রস্তুত করা হচ্ছে..."
php $APP/deploy/migrate.php /var/www/html
echo "[dhakakitchen] চালু হলো ($(cd $APP && cat VERSION 2>/dev/null))"
exec apache2-foreground
