# Go backend image. NOT built or run by the author (no Docker in the dev sandbox): treat as a starting point and test it.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader --ignore-platform-reqs

FROM node:20-alpine AS web
WORKDIR /web
COPY resources/react-app/package*.json ./
RUN npm ci
COPY resources/react-app ./
RUN npm run build

FROM php:8.4-fpm-alpine
RUN apk add --no-cache postgresql-dev libzip-dev icu-dev freetype-dev libjpeg-turbo-dev libpng-dev postgresql-client \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install pdo_pgsql pcntl bcmath intl zip gd opcache \
 && apk add --no-cache --virtual .build $PHPIZE_DEPS && pecl install redis && docker-php-ext-enable redis && apk del .build
WORKDIR /var/www/html
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=web /web/dist ./resources/react-app/dist
RUN php artisan package:discover --ansi || true \
 && mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache
