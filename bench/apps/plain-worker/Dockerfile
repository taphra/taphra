# Worker-mode variant: the finished /app of this framework's php-fpm image (same code,
# same Composer install, same production build), served by FrankenPHP in worker mode.
ARG APP_IMAGE
ARG RUNTIME_IMAGE=taphra-bench/frankenphp:8.4
FROM ${APP_IMAGE} AS app

FROM ${RUNTIME_IMAGE}
COPY --from=app /app /app
COPY Caddyfile.bench /app/Caddyfile.bench
COPY worker.php /app/public/worker.php
