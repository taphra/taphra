# Slim 4 with PHP-DI and Twig-View, production settings from the Slim docs
# (compiled container, route cache, Twig cache, no error details).
FROM taphra-bench/php:8.4
COPY . /app
RUN mkdir -p var/cache \
    && composer install --no-dev --classmap-authoritative --no-interaction --no-progress \
    && chown -R www-data:www-data var
