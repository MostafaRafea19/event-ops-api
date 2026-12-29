FROM php:8.4-fpm-alpine AS base

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/

RUN apk add --no-cache git unzip bash \
    && install-php-extensions \
        bcmath \
        intl \
        opcache \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        redis \
        sockets \
        zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-app.ini

WORKDIR /var/www/html

FROM base AS dev
ENV COMPOSER_ALLOW_SUPERUSER=1
CMD ["php-fpm"]

FROM base AS prod
RUN apk add --no-cache nginx \
    && addgroup -S appgroup \
    && adduser -S -G appgroup appuser

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts

COPY . .
COPY docker/nginx/prod.conf /etc/nginx/nginx.prod.conf
COPY docker/prod/start-api.sh /usr/local/bin/start-api.sh

RUN chmod +x /usr/local/bin/start-api.sh \
    && rm -rf /usr/bin/composer \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && php artisan package:discover --ansi \
    && chown -R appuser:appgroup /var/www/html/storage /var/www/html/bootstrap/cache \
    && sed -i 's/^user = .*/;user = appuser/' /usr/local/etc/php-fpm.d/www.conf \
    && sed -i 's/^group = .*/;group = appgroup/' /usr/local/etc/php-fpm.d/www.conf

EXPOSE 8080
USER appuser
CMD ["/usr/local/bin/start-api.sh"]
