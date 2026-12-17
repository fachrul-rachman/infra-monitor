FROM node:26.15.0-alpine AS node
FROM composer:2 AS composer

FROM php:8.6.0-fpm-alpine AS php-base
WORKDIR /app
RUN apk add --no-cache libpq libstdc++ libxml2 oniguruma \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS libpq-dev libxml2-dev oniguruma-dev \
    && docker-php-ext-install -j4 pdo_pgsql mbstring pcntl \
    && apk del .build-deps

FROM php-base AS development
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN apk add --no-cache libatomic \
    && ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY . .
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/views storage/framework/sessions storage/logs \
    && composer install --no-interaction --prefer-dist \
    && npm ci \
    && VITE_APP_NAME="Infra Monitor" npm run build \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data

FROM php-base AS production-app
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY . .
COPY --from=development /app/public/build /app/public/build
COPY docker/production/php-fpm.conf /usr/local/etc/php-fpm.d/zzzz-infra-monitor.conf
RUN mkdir -p bootstrap/cache storage/framework/views storage/logs /run/infra-monitor \
    && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && chown -R www-data:www-data storage bootstrap/cache /run/infra-monitor
USER www-data
CMD ["php-fpm", "-F"]

FROM nginx:1.30.9-alpine AS production-web
COPY --from=development /app/public /app/public
COPY docker/production/nginx.conf /etc/nginx/nginx.conf
USER nginx
ENTRYPOINT ["nginx"]
CMD ["-g", "daemon off;"]
