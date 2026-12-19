# syntax=docker/dockerfile:1
#
# Go backend for a container host that swaps containers (Render, Railway, Koyeb, Fly, a VPS).
# One image serves the API, the admin web page, the queue worker and the scheduler,
# and optionally Reverb for live push. See docs/DEPLOY.md.
#
# The single-server stack (php-fpm + Caddy + Postgres + Redis) stays in deploy/.

# --- 1. PHP dependencies -----------------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist \
      --optimize-autoloader --ignore-platform-reqs

# --- 2. Admin web page (React) ----------------------------------------------
FROM node:22-alpine AS web
WORKDIR /web
COPY resources/react-app/package.json resources/react-app/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY resources/react-app/ ./
RUN npm run build

# --- 3. Runtime --------------------------------------------------------------
FROM php:8.4-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
      libpq-dev libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
      supervisor \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql pdo_mysql pcntl bcmath intl zip gd exif opcache \
 && apt-get clean && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite headers expires proxy proxy_http proxy_wstunnel remoteip

COPY docker/php-production.ini /usr/local/etc/php/conf.d/zz-go-production.ini
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/go.conf
COPY docker/entrypoint.sh /usr/local/bin/go-entrypoint
RUN chmod +x /usr/local/bin/go-entrypoint

WORKDIR /var/www/html
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=web /web/dist ./resources/react-app/dist

RUN rm -rf .git node_modules resources/react-app/node_modules \
 && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views \
      storage/logs storage/app/public bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache

# The host decides the port. 8080 is only the fallback when you run it yourself.
ENV PORT=8080
EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/go-entrypoint"]
