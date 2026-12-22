#!/bin/sh
set -eu

startup_step='Preparing container'
trap 'status=$?; if [ "$status" -ne 0 ]; then printf "%s\n" "[entrypoint] Failed: $startup_step (exit $status)" >&2; fi' EXIT

if [ "${LARAVEL_OPTIMIZE:-0}" = "1" ] || [ "${LARAVEL_MIGRATE:-0}" = "1" ]; then
    cd /var/www
    startup_step='Preparing writable directories'
    printf '%s\n' "[entrypoint] $startup_step"
    mkdir -p storage/app/public storage/app/private storage/logs \
        storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache
    # Existing data can be repaired once when needed; startup only touches directory roots.
    chown www-data:www-data \
        storage storage/app storage/app/public storage/app/private storage/logs \
        storage/framework storage/framework/cache storage/framework/cache/data \
        storage/framework/sessions storage/framework/views bootstrap/cache
    if [ "${LARAVEL_OPTIMIZE:-0}" = "1" ]; then
        startup_step='Caching configuration'
        printf '%s\n' "[entrypoint] $startup_step"
        php artisan config:cache --no-interaction
    fi
    # Only the app's normal startup migrates. One-off artisan commands keep their own behaviour.
    if [ "${LARAVEL_MIGRATE:-0}" = "1" ] && [ "${1:-}" = "php-fpm" ]; then
        startup_step='Applying pending database migrations'
        printf '%s\n' "[entrypoint] $startup_step"
        php artisan migrate --force --no-interaction
    fi
    if [ "${LARAVEL_OPTIMIZE:-0}" = "1" ]; then
        startup_step='Caching routes'
        printf '%s\n' "[entrypoint] $startup_step"
        php artisan route:cache --no-interaction
        if [ "${1:-}" = "php-fpm" ]; then
            startup_step='Caching views'
            printf '%s\n' "[entrypoint] $startup_step"
            php artisan view:cache --no-interaction
        fi
    fi
    startup_step='Setting generated cache permissions'
    printf '%s\n' "[entrypoint] $startup_step"
    # Artisan writes these files as root. Only generated cache files need adjustment.
    for cache_file in bootstrap/cache/*.php storage/framework/views/*.php; do
        if [ -f "$cache_file" ]; then
            chown www-data:www-data "$cache_file"
        fi
    done
fi

startup_step='Starting application process'
printf '%s\n' "[entrypoint] $startup_step: $*"
exec docker-php-entrypoint "$@"
