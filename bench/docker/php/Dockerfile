# Shared base image for every framework in the benchmark.
#
# nginx and php-fpm run in the same container and talk over a unix socket,
# which is the usual layout on a single production host. Every framework
# image is built FROM this one, so PHP, extensions, php.ini, the FPM pool
# and nginx are byte for byte the same for all of them.

ARG PHP_IMAGE=php:8.4.28-fpm-trixie
FROM ${PHP_IMAGE}

# intl is required by CodeIgniter 4; it is installed for everyone so the
# runtime is identical. git and unzip let Composer fetch dist archives.
RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx curl git unzip libicu-dev \
    && docker-php-ext-install -j"$(nproc)" intl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1

# php.ini-production is the PHP project's own production profile; the bench
# file only adds OPcache sizing and turns JIT off.
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && rm -f /usr/local/etc/php-fpm.d/www.conf /usr/local/etc/php-fpm.d/www.conf.default \
             /usr/local/etc/php-fpm.d/docker.conf /usr/local/etc/php-fpm.d/zz-docker.conf
COPY php.ini /usr/local/etc/php/conf.d/zz-bench.ini
COPY fpm-pool.conf /usr/local/etc/php-fpm.d/bench.conf
COPY nginx.conf /etc/nginx/nginx.conf
COPY fastcgi-php.conf /etc/nginx/bench-fastcgi-php.conf

# The SQLite database every framework reads from (10,000 rows, fixed seed).
# The harness scripts (verify.php, probe.php, sizes.php) are mounted at run
# time, so changing them does not rebuild the framework images.
COPY make-db.php /bench/
RUN mkdir -p /data && php /bench/make-db.php /data/bench.sqlite \
    && chown -R www-data:www-data /data

COPY entrypoint.sh /usr/local/bin/bench-entrypoint
RUN chmod 0755 /usr/local/bin/bench-entrypoint

WORKDIR /app
EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/bench-entrypoint"]
