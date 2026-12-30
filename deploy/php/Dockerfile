FROM php:8.3-fpm-alpine
RUN apk add --no-cache --virtual .build-deps libpng-dev libjpeg-turbo-dev libwebp-dev libzip-dev \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install gd zip \
 && apk add --no-cache libpng libjpeg-turbo libwebp libzip \
 && apk del .build-deps
