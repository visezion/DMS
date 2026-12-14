#!/bin/sh
# Entrypoint of the DMS app image (php-fpm, queue, scheduler and agent-backend all use this image).
#
# The server .env is mounted read-only and is readable by root only (mode 600). The php-fpm workers run as www-data,
# so the dashboard runs from the configuration cache (bootstrap/cache/config.php). That cache lives in the container,
# not in a volume: a new container (every upgrade) starts without it. Before this script, php-fpm started first and
# dmsctl built the cache only after the health wait and the migrations; every request in that gap (an open browser
# tab, the nginx health check) failed with "No application encryption key" or "database.sqlite does not exist".
#
# So, only for php-fpm: build the cache as root BEFORE php-fpm accepts a request. A failure is reported and php-fpm
# starts anyway (dmsctl builds the cache again after the migrations, as before). Other commands start unchanged.
set -eu

if [ "${1:-}" = "php-fpm" ] && [ -r /var/www/html/.env ]; then
    if php /var/www/html/artisan config:cache --no-interaction >/dev/null 2>&1; then
        echo "dms-app-entrypoint: configuration cache built" >&2
    else
        echo "dms-app-entrypoint: could not build the configuration cache; dmsctl builds it after the upgrade steps" >&2
    fi
    # artisan ran as root: give back anything it created to the web user, so php-fpm can still write logs and cache.
    chown -R 82:82 /var/www/html/bootstrap/cache 2>/dev/null || true
    find /var/www/html/storage \( ! -user 82 -o ! -group 82 \) -exec chown 82:82 {} + 2>/dev/null || true
fi

exec docker-php-entrypoint "$@"
