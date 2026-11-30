# Taphra, built by bench/run.sh, which streams one build context made of:
#   taphra-src/  the framework package from TAPHRA_SRC, as Composer installs
#                it (files marked export-ignore in its .gitattributes left out)
#   skeleton/    the app skeleton from TAPHRA_SKELETON, unchanged
#   overlay/     the four benchmark pages (this folder)
FROM taphra-bench/php:8.4

COPY taphra-src /src/taphra
COPY skeleton /app
COPY overlay /app
COPY bench-nginx.conf /app/bench-nginx.conf

# false: a new database connection per request, like every other framework
# here (main table). true: Taphra's own default (persistent PDO handle).
ARG TAPHRA_DB_PERSISTENT=false

# The skeleton's composer.json gets one change: a path repository for
# taphra/taphra (copied into vendor/, not symlinked, as from Packagist).
# post-create-project-cmd is what composer create-project runs (secret key in
# .env, writable tmp folders). No APP_ENV: unset means production.
RUN sed -i "s/persistent: false/persistent: ${TAPHRA_DB_PERSISTENT}/" app/Config/databases.yml \
    && composer config repositories.taphra '{"type":"path","url":"/src/taphra","options":{"symlink":false}}' \
    && composer install --no-dev --classmap-authoritative --no-interaction --no-progress \
    && composer run-script post-create-project-cmd \
    && php taphra optimize \
    && chown -R www-data:www-data app/tmp app/Database
