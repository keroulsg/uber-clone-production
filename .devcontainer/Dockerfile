FROM mcr.microsoft.com/devcontainers/php:1-8.4

# Extensions the app asks for: gd (freetype + jpeg), zip, intl, bcmath, exif,
# plus pdo_sqlite for the trial database and pdo_pgsql if a real Postgres is used.
RUN sudo apt-get update \
 && sudo apt-get install -y --no-install-recommends \
      libpq-dev libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
 && sudo docker-php-ext-configure gd --with-freetype --with-jpeg \
 && sudo docker-php-ext-install pdo_pgsql pdo_sqlite bcmath intl zip gd exif \
 && sudo apt-get clean && sudo rm -rf /var/lib/apt/lists/*
