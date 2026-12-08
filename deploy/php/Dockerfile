FROM php:8.4-fpm-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        default-mysql-client \
        git \
        libxml2-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" \
        opcache \
        pdo_mysql \
        zip \
    && php -r "foreach (['pdo_mysql','dom','libxml','fileinfo','json','mbstring'] as \$ext) { if (!extension_loaded(\$ext)) { fwrite(STDERR, \"Missing PHP extension: \$ext\\n\"); exit(1); } } if (!defined('PASSWORD_ARGON2ID')) { fwrite(STDERR, \"Missing PASSWORD_ARGON2ID support\\n\"); exit(1); }" \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY deploy/php/conf.d/uneg-security.ini /usr/local/etc/php/conf.d/uneg-security.ini
COPY deploy/php/health.php /var/www/health/health.php

RUN mkdir -p /mnt/acervo-archivos /var/www/html \
    && chown -R www-data:www-data /mnt/acervo-archivos /var/www/health \
    && chmod 0775 /mnt/acervo-archivos

WORKDIR /var/www/html
