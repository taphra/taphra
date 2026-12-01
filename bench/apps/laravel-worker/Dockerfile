# Worker-mode variant: Laravel's worker mode is Octane. It is added to the finished /app of
# the php-fpm image (same code, same production build), as Octane's docs install it, then
# served by FrankenPHP through Octane's own start command (see bench-start).
ARG APP_IMAGE
ARG RUNTIME_IMAGE=taphra-bench/frankenphp:8.4
FROM ${APP_IMAGE} AS app
RUN composer require laravel/octane:2.26.0 --update-no-dev --no-interaction --no-progress \
    && printf '\nOCTANE_SERVER=frankenphp\n' >> .env \
    && composer dump-autoload --no-dev --classmap-authoritative \
    && php artisan optimize

FROM ${RUNTIME_IMAGE}
COPY --from=app /app /app
COPY bench-start /app/bench-start
RUN chmod 0755 /app/bench-start
