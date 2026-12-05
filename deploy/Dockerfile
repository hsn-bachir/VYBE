# syntax=docker/dockerfile:1
FROM composer:2.9 AS composer
FROM php:8.5-fpm-bookworm AS php-runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates libfcgi-bin libpq5 libicu72 libzip4 \
        libpq-dev libicu-dev libzip-dev libpng-dev libwebp-dev libjpeg62-turbo-dev \
    && docker-php-ext-configure gd --with-webp --with-jpeg \
    && docker-php-ext-install -j2 pdo_pgsql intl zip gd pcntl exif \
    && apt-get purge -y libpq-dev libicu-dev libzip-dev libpng-dev libwebp-dev libjpeg62-turbo-dev \
    && rm -rf /var/lib/apt/lists/*
COPY deploy/php/zz-vybe.conf /usr/local/etc/php-fpm.d/zz-vybe.conf
COPY deploy/php/production.ini /usr/local/etc/php/conf.d/zz-vybe.ini
COPY deploy/php/preflight.php /usr/local/lib/vybe/preflight.php
WORKDIR /app
ENV PHP_FPM_MAX_CHILDREN=4
USER www-data
HEALTHCHECK --interval=15s --timeout=4s --start-period=15s \
    CMD SCRIPT_NAME=/fpm-ping SCRIPT_FILENAME=/fpm-ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q 'vybe-ready'
CMD ["php-fpm", "-F"]

FROM php-runtime AS core-build
USER root
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY backend/ ./
RUN mkdir -p bootstrap/cache storage/framework/cache storage/framework/sessions storage/framework/views storage/logs storage/app/public \
    && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && php artisan storage:link \
    && chown -R www-data:www-data bootstrap/cache storage

FROM php-runtime AS core
COPY --from=core-build /app /app

FROM php-runtime AS catalog-build
USER root
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY services/movie-catalog/ ./
RUN mkdir -p bootstrap/cache storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && chown -R www-data:www-data bootstrap/cache storage

FROM php-runtime AS catalog
COPY --from=catalog-build /app /app

FROM node:22-bookworm-slim AS frontend-build
WORKDIR /build
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
ARG VITE_FIREBASE_API_KEY
ARG VITE_FIREBASE_AUTH_DOMAIN
ARG VITE_FIREBASE_PROJECT_ID
ARG VITE_FIREBASE_APP_ID
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST
ARG VITE_REVERB_PORT=443
ENV VITE_API_URL=/ VITE_AUTH_IDENTITY_PROVIDER=firebase VITE_REVERB_SCHEME=https
RUN npm run build

FROM nginx:1.28-alpine AS ingress
COPY deploy/nginx/*.conf /etc/nginx/vybe/
COPY deploy/nginx/vybe.conf.template /etc/nginx/templates/vybe.conf.template
COPY --from=frontend-build /build/dist/ /usr/share/nginx/html/
RUN rm /etc/nginx/conf.d/default.conf
