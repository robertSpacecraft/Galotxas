# Mismas referencias que backend/Dockerfile: cambiarlas siempre juntas.
FROM php:8.5.14-fpm-alpine3.25@sha256:5773ad51c021843cfb14c27c52b65ac090eb246ff49e46431379dee1b4cefe9c

RUN apk add --no-cache \
    bash \
    git \
    unzip \
    freetype-dev \
    libjpeg-turbo-dev \
    libpng-dev \
    libwebp-dev \
    libzip-dev \
    icu-dev

# mbstring, mysqlnd y OPcache ya están integrados en la imagen oficial.
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install \
    pdo_mysql \
    bcmath \
    exif \
    gd \
    intl \
    zip

COPY --from=composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/bin/composer
COPY docker/app/php.ini /usr/local/etc/php/conf.d/zz-media.ini

WORKDIR /var/www

# 👇 añadir esto
RUN addgroup -g 1000 laravel \
    && adduser -D -u 1000 -G laravel laravel

RUN sed -i 's/user = www-data/user = laravel/g' /usr/local/etc/php-fpm.d/www.conf \
    && sed -i 's/group = www-data/group = laravel/g' /usr/local/etc/php-fpm.d/www.conf
