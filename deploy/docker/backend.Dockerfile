FROM php:8.3-fpm-alpine

RUN apk add --no-cache \
    libzip-dev libpng-dev libjpeg-turbo-dev libwebp-dev freetype-dev oniguruma-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) pdo_mysql mbstring zip gd bcmath opcache \
    && rm -rf /var/cache/apk/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY backend/composer.json ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader || true

COPY backend/ ./
RUN mkdir -p runtime storage/uploads \
    && chown -R www-data:www-data runtime storage

EXPOSE 9000
CMD ["php-fpm"]
