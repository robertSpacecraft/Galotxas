# Base común de PHP: la comparten la instalación de dependencias y el runtime.
# El digest corresponde al índice multiarquitectura de la etiqueta oficial.
FROM php:8.5.14-fpm-alpine3.25@sha256:5773ad51c021843cfb14c27c52b65ac090eb246ff49e46431379dee1b4cefe9c AS php-base

# mbstring, mysqlnd y OPcache ya están integrados en la imagen oficial.
RUN apk add --no-cache \
        freetype \
        icu-libs \
        libjpeg-turbo \
        libpng \
        libwebp \
        libzip \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        freetype-dev \
        icu-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libwebp-dev \
        libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install \
        bcmath \
        exif \
        gd \
        intl \
        pdo_mysql \
        zip \
    && apk del .build-deps

COPY docker/production/php.ini /usr/local/etc/php/conf.d/zz-production.ini

FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer

FROM php-base AS vendor

RUN apk add --no-cache unzip
COPY --from=composer /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer check-platform-reqs --lock --no-dev \
    && composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --no-scripts \
        --optimize-autoloader \
        --prefer-dist

COPY . .
RUN composer dump-autoload --no-dev --no-interaction --optimize

FROM php-base AS runtime

RUN apk add --no-cache \
        bash \
        gettext \
        nginx

WORKDIR /var/www

RUN addgroup -S laravel \
    && adduser -S -D -H -G laravel laravel \
    && addgroup nginx laravel \
    && sed -i 's/user = www-data/user = laravel/' /usr/local/etc/php-fpm.d/www.conf \
    && sed -i 's/group = www-data/group = laravel/' /usr/local/etc/php-fpm.d/www.conf

COPY --from=vendor --chown=root:root /app /var/www
COPY docker/production/nginx.conf.template /etc/nginx/http.d/default.conf.template
COPY docker/production/start.sh /usr/local/bin/start-galotxas

RUN chmod 0755 /usr/local/bin/start-galotxas \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && chmod -R go-w /var/www \
    && chown -R laravel:laravel storage bootstrap/cache \
    && chmod -R u+rwX storage bootstrap/cache

# Comprueba la plataforma sobre el filesystem definitivo, sin dejar Composer en la imagen.
FROM runtime AS platform-check

COPY --from=composer /usr/bin/composer /usr/bin/composer
RUN composer check-platform-reqs --lock --no-dev > /platform-reqs.txt \
    && composer check-platform-reqs --no-dev >> /platform-reqs.txt

FROM runtime

# Esta copia obliga a BuildKit a ejecutar platform-check en cada construcción.
COPY --from=platform-check /platform-reqs.txt /usr/local/share/galotxas/platform-reqs.txt

EXPOSE 8080

CMD ["start-galotxas"]
