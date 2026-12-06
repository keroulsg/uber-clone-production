# syntax=docker/dockerfile:1
# Test-only image for Render's Free plan: the Laravel API and the admin React app in ONE container.
# The repo's deploy/Dockerfile stays the php-fpm + Caddy stack for a real VPS; this one listens on
# $PORT with Apache and is built by Render at deploy time.
# NOT built or run by the author (no Docker in the dev sandbox): expect small fixes on the first build.

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist \
    --optimize-autoloader --ignore-platform-reqs

FROM node:20-alpine AS web
WORKDIR /web
COPY resources/react-app/package.json resources/react-app/package-lock.json ./
RUN npm ci
COPY resources/react-app ./
RUN npm run build

FROM php:8.4-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev libzip-dev libicu-dev libonig-dev \
        libfreetype6-dev libjpeg62-turbo-dev libpng-dev unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql mbstring pcntl bcmath intl zip gd opcache \
    && a2enmod rewrite headers expires \
    && rm -rf /var/lib/apt/lists/*

RUN { \
        echo 'memory_limit=256M'; \
        echo 'upload_max_filesize=12M'; \
        echo 'post_max_size=14M'; \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=96'; \
        echo 'opcache.validate_timestamps=0'; \
    } > /usr/local/etc/php/conf.d/zz-go.ini

WORKDIR /var/www/html
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=web /web/dist ./resources/react-app/dist
COPY deploy/render/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY deploy/render/entrypoint.sh /usr/local/bin/go-entrypoint
RUN chmod +x /usr/local/bin/go-entrypoint \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views \
       storage/logs storage/app/public bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && php artisan package:discover --ansi || true

EXPOSE 10000
CMD ["/usr/local/bin/go-entrypoint"]
