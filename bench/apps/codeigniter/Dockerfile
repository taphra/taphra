# CodeIgniter 4 in production mode, following the CodeIgniter deployment
# docs: CI_ENVIRONMENT=production and php spark optimize (config and file
# locator caching). spark optimize re-runs composer install, so the
# authoritative class map is dumped again afterwards.
#
# Config caching writes writable/cache/FactoriesCache_config at run time,
# adding each config class the first time a request needs it. With
# opcache.validate_timestamps=0, OPcache keeps the first version it compiles,
# so a page needing a config missing from that version rewrites the file on
# every request. The build therefore serves each bench page once, through
# nginx and php-fpm, so the image ships with a complete cache: the warm-up
# a deploy does before it takes traffic. See bench/README.md.
FROM taphra-bench/php:8.4
COPY . /app
RUN printf '%s\n' \
        'CI_ENVIRONMENT = production' \
        "app.baseURL = 'http://localhost:8080/'" \
        'database.default.DBDriver = SQLite3' \
        'database.default.database = /data/bench.sqlite' \
        > .env \
    && composer install --no-dev --classmap-authoritative --no-interaction --no-progress \
    && php spark optimize \
    && composer dump-autoload --no-dev --classmap-authoritative \
    && chown -R www-data:www-data writable \
    && FPM_WORKERS=1 php-fpm --pid /run/php-fpm.pid && nginx \
    && for page in hello json/bench db html; do curl -fsS -o /dev/null "http://127.0.0.1:8080/$page"; done \
    && nginx -s stop && kill "$(cat /run/php-fpm.pid)" \
    && ls -l writable/cache
