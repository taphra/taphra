# Base image for the worker-mode runs: FrankenPHP (Caddy with PHP embedded) instead of
# nginx and php-fpm. Same PHP version and the same php.ini settings as the php-fpm base,
# and the same SQLite file, copied from it. Build context: bench/docker.
ARG FRANKENPHP_IMAGE=dunglas/frankenphp:1-php8.4-trixie
ARG PHP_BASE=taphra-bench/php:8.4
FROM ${PHP_BASE} AS fpmbase

FROM ${FRANKENPHP_IMAGE}
# intl: CodeIgniter needs it, and the php-fpm base has it too. pcntl: Laravel Octane needs it.
RUN install-php-extensions intl pcntl \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY php/php.ini /usr/local/etc/php/conf.d/zz-bench.ini
COPY --from=fpmbase /data /data
COPY frankenphp/Caddyfile.common /bench/Caddyfile.common
COPY frankenphp/entrypoint.sh /usr/local/bin/bench-entrypoint
RUN chmod 0755 /usr/local/bin/bench-entrypoint
WORKDIR /app
EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/bench-entrypoint"]
