FROM php:8.4-fpm

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git libicu-dev libonig-dev libzip-dev unzip \
    && docker-php-ext-install -j"$(nproc)" intl mbstring opcache pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
