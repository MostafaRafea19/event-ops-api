FROM php:8.4-cli-alpine AS base

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/

RUN apk add --no-cache git unzip bash \
    && install-php-extensions \
        bcmath \
        opcache \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        sockets \
        zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/notifications

FROM base AS dev
ENV COMPOSER_ALLOW_SUPERUSER=1
CMD ["php", "artisan", "notifications:consume"]
