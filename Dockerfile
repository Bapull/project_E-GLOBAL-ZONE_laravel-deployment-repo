FROM php:8.6-fpm-alpine

RUN apk add --no-cache tzdata libzip-dev oniguruma-dev zip \
    && docker-php-ext-install zip pdo_mysql mbstring

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/scheduler_crontab.conf /etc/crontabs/root

WORKDIR /var/www/html/E_Global_Zone

CMD ["sh", "-c", "crond -b && exec php-fpm"]
