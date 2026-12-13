#!/bin/sh
set -e
mkdir -p /var/www/data
chown -R www-data:www-data /var/www/data
chmod 700 /var/www/data
# installatiecode tonen zolang de app nog niet is ingericht
su -s /bin/sh www-data -c "php /var/www/lib/cli.php token" || true
exec apache2-foreground
