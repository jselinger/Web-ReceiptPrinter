FROM composer:2 AS composer

FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libpng-dev libjpeg62-turbo-dev unzip \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install -j2 intl gd exif \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# The original USB device group can be overridden when building your image.
ARG PRINTER_GID=7
RUN set -eux; \
    printer_group="$(getent group "$PRINTER_GID" | cut -d: -f1)"; \
    if [ -z "$printer_group" ]; then \
        groupadd --gid "$PRINTER_GID" receiptprinter; \
        printer_group=receiptprinter; \
    fi; \
    usermod -aG "$printer_group" www-data

WORKDIR /var/www
COPY composer.json ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader

COPY config.php /var/www/config.php
COPY lib/ /var/www/lib/
COPY public/ /var/www/html/
COPY tests/ /var/www/tests/
COPY php-receipt.ini /usr/local/etc/php/conf.d/receipt.ini

# Run syntax checks and hardware-free functional checks during BOTH platform builds.
RUN php -l /var/www/config.php \
    && find /var/www/lib /var/www/html /var/www/tests -name '*.php' -print0 | xargs -0 -n1 php -l \
    && php /var/www/tests/smoke.php

ENV PRINTER_CONNECTION=usb \
    PRINTER_DEVICE=/dev/usb/lp0 \
    PRINTER_CUT=true \
    RES_OPTIONS="timeout:2 attempts:1"
EXPOSE 80
