# Development image: `php taphra serve` (PHP's built-in server) runs the app in
# development mode, with debug error pages. Do not expose it to the internet;
# in production serve app/Static/ with Apache, nginx + PHP-FPM or FrankenPHP.
FROM php:8.2-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip git \
    && rm -rf /var/lib/apt/lists/*
# MySQL or PostgreSQL instead of SQLite: add
#   RUN docker-php-ext-install pdo_mysql      (needs no extra packages)

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY . /app
RUN composer install --no-interaction --no-progress --prefer-dist

EXPOSE 8080

CMD ["php", "taphra", "serve", "--host=0.0.0.0", "--port=8080"]
