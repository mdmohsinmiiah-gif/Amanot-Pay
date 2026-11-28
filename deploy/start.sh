#!/bin/sh
# আমানত পে: অ্যাপ কন্টেইনার চালু করার স্ক্রিপ্ট (Docker, php:8.3-apache)
set -e
APP=/opt/app
echo "[amanatpay] ফাইল যাচাই:"
(cd $APP && find . -type f | sort | xargs sha256sum | sed "s/^/[sha] /")
echo "[amanatpay] PHP MySQL এক্সটেনশন বসানো হচ্ছে..."
php -m | grep -q pdo_mysql || docker-php-ext-install pdo_mysql >/tmp/ext.log 2>&1
a2enmod rewrite headers >/dev/null
sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf
printf 'upload_max_filesize=110M\npost_max_size=120M\nmemory_limit=256M\nmax_execution_time=180\nexpose_php=Off\n' > /usr/local/etc/php/conf.d/amanatpay.ini
cp -a $APP/public_html/. /var/www/html/
if [ "$FORCE_HTTPS" != "1" ]; then sed -i '/RewriteCond %{HTTPS} off/,+1d' /var/www/html/.htaccess; fi
php $APP/deploy/write_config.php > /var/www/html/api/config.php
chmod 640 /var/www/html/api/config.php
chown -R www-data:www-data /var/www/html/api/uploads /var/www/html/api/config.php
echo "[amanatpay] ডাটাবেস প্রস্তুত করা হচ্ছে..."
php $APP/deploy/migrate.php
echo "[amanatpay] চালু হলো"
exec apache2-foreground
