# Symfony in production mode, following the Symfony deployment docs:
# APP_ENV=prod, composer install --no-dev with an authoritative class map,
# composer dump-env prod (.env.local.php), and a warmed prod cache.
FROM taphra-bench/php:8.4
COPY . /app
RUN printf '%s\n' \
        'APP_ENV=prod' \
        "APP_SECRET=$(php -r 'echo bin2hex(random_bytes(16));')" \
        'APP_SHARE_DIR=var/share' \
        'DEFAULT_URI=http://localhost:8080' \
        'DATABASE_URL="sqlite:////data/bench.sqlite"' \
        > .env \
    && APP_ENV=prod APP_DEBUG=0 composer install --no-dev --classmap-authoritative --no-interaction --no-progress \
    && composer dump-env prod \
    && APP_ENV=prod APP_DEBUG=0 php bin/console cache:clear \
    && chown -R www-data:www-data var
