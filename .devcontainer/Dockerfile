FROM mcr.microsoft.com/devcontainers/php:1-8.4

# Build tools are here so docker-php-ext-install works even if the base image
# ships without them; the extensions are the ones the app asks for: gd
# (freetype + jpeg), zip, intl, bcmath, exif, pdo_sqlite for the trial database
# and pdo_pgsql if a real Postgres is used.
RUN sudo apt-get update \
 && sudo apt-get install -y --no-install-recommends \
      build-essential pkg-config unzip \
      libpq-dev libsqlite3-dev libzip-dev libicu-dev \
      libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
 && sudo docker-php-ext-configure gd --with-freetype --with-jpeg \
 && sudo docker-php-ext-install pdo_pgsql pdo_sqlite bcmath intl zip gd exif \
 && sudo apt-get clean && sudo rm -rf /var/lib/apt/lists/*
