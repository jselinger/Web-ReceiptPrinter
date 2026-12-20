FROM composer:2 AS composer

FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev unzip \
    && docker-php-ext-install intl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# Linux USB printers commonly belong to GID 7 (lp).
# Override this at build time if the host device has a different GID.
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
COPY public/ /var/www/html/

RUN echo 'display_errors=Off' > /usr/local/etc/php/conf.d/receipt.ini
EXPOSE 80
