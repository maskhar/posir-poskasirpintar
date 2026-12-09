FROM php:8.4-fpm-bookworm AS php-base

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates git gosu libfreetype6-dev libicu-dev libjpeg62-turbo-dev \
    libonig-dev libpng-dev libsqlite3-dev libzip-dev unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 bcmath gd intl opcache pdo_sqlite zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html

FROM php-base AS vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --optimize-autoloader

FROM php-base AS vendor-test
COPY composer.json composer.lock ./
RUN composer install --prefer-dist --no-interaction --no-progress --no-scripts --optimize-autoloader

FROM node:22-bookworm-slim AS assets
WORKDIR /var/www/html
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY vite.config.js tsconfig.json ./
COPY resources ./resources
COPY --from=vendor /var/www/html/vendor ./vendor
COPY public ./public
RUN npm run build

FROM php-base AS app
COPY . ./
COPY --from=vendor /var/www/html/vendor ./vendor
COPY --from=assets /var/www/html/public/build ./public/build
COPY deployment/php.ini /usr/local/etc/php/conf.d/carubra.ini
COPY deployment/php-fpm.conf /usr/local/etc/php-fpm.d/zz-carubra.conf
COPY deployment/entrypoint.sh /usr/local/bin/carubra-entrypoint
RUN composer dump-autoload --no-dev --optimize --no-interaction
RUN chmod +x /usr/local/bin/carubra-entrypoint \
    && mkdir -p database storage/app/public storage/app/private storage/app/runtime \
        storage/framework/cache/data storage/framework/sessions storage/framework/views \
        storage/logs bootstrap/cache \
    && chown -R www-data:www-data database storage bootstrap/cache
EXPOSE 9000
ENTRYPOINT ["/usr/local/bin/carubra-entrypoint"]
CMD ["php-fpm", "-F"]

FROM nginx:1.27-alpine AS web
COPY --from=assets /var/www/html/public /var/www/html/public
COPY deployment/nginx.conf /etc/nginx/conf.d/default.conf
RUN mkdir -p /var/www/html/storage/app/public
EXPOSE 80

FROM app AS app-test
COPY --from=vendor-test /var/www/html/vendor ./vendor
COPY .env.example ./.env
RUN composer dump-autoload --optimize --no-interaction
