#!/bin/sh
set -e
cd /var/www/html

# First start on an empty volume: copy the default logo and settings
if [ ! -f storage/install.lock ]; then
    cp -Rn /usr/local/share/eventsaas-storage/. storage/
    date -u +%FT%TZ > storage/install.lock
    chown -R www-data:www-data storage
fi

tries=0
until php -r 'require "includes/db.php"; db();' >/dev/null 2>&1; do
    tries=$((tries + 1))
    if [ "$tries" -ge 30 ]; then
        echo "The database did not answer after 60 seconds." >&2
        exit 1
    fi
    sleep 2
done

php tools/migrate.php
exec "$@"
