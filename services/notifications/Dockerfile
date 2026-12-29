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

FROM base AS prod
RUN addgroup -S appgroup \
    && adduser -S -G appgroup appuser

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts

COPY . .

RUN rm -rf /usr/bin/composer \
    && mkdir -p storage/framework/cache storage/logs bootstrap/cache \
    && php artisan package:discover --ansi \
    && chown -R appuser:appgroup /var/www/notifications/storage /var/www/notifications/bootstrap/cache

USER appuser
CMD ["php", "artisan", "notifications:consume"]
