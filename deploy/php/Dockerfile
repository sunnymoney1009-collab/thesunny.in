FROM php:8.3-fpm-alpine
RUN apk add --no-cache --virtual .build-deps libpng-dev libjpeg-turbo-dev libwebp-dev \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install gd \
 && apk add --no-cache libpng libjpeg-turbo libwebp \
 && apk del .build-deps
