# Laravel in production mode, following the Laravel deployment docs:
# composer install --no-dev with an optimized (here authoritative) class map,
# APP_ENV=production, APP_DEBUG=false, then php artisan optimize (config,
# event, route and view caches).
FROM taphra-bench/php:8.4
COPY . /app
RUN printf '%s\n' \
        'APP_NAME=Laravel' \
        'APP_ENV=production' \
        'APP_KEY=' \
        'APP_DEBUG=false' \
        'APP_URL=http://localhost:8080' \
        'DB_CONNECTION=sqlite' \
        'DB_DATABASE=/data/bench.sqlite' \
        > .env \
    && composer install --no-dev --classmap-authoritative --no-interaction --no-progress \
    && php artisan key:generate --force \
    && php artisan optimize \
    && chown -R www-data:www-data storage bootstrap/cache
