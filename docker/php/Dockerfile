FROM php:8.2-fpm

# System dependencies for the PHP extensions we build below.
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libzip-dev \
        libpng-dev \
        libonig-dev \
        libicu-dev \
    && rm -rf /var/lib/apt/lists/*

# Core PHP extensions required by the app (see composer.json).
RUN docker-php-ext-install -j"$(nproc)" pdo pdo_mysql mbstring gd zip bcmath intl

# Redis extension via PECL.
RUN pecl install redis \
    && docker-php-ext-enable redis

# Composer (copied from the official image).
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install PHP dependencies first for better layer caching.
COPY composer.json ./
RUN composer install --no-interaction --no-scripts --no-autoloader --prefer-dist || true

COPY . .
RUN composer install --no-interaction --optimize-autoloader || true

EXPOSE 9000
CMD ["php-fpm"]
