# Build only from the clean Git archives produced by build-images.py.
FROM composer@sha256:69d57c07ed077bc22d6e584202b6d9160f636abdb6df25c7c437ded589b3fa6c AS composer
FROM node@sha256:4f77a690f2f8946ab16fe1e791a3ac0667ae1c3575c3e4d0d4589e9ed5bfaf3d AS node
FROM php@sha256:6b0e0ad94d91b919902dc541fe6a89d37fcb55debb2e7d1b90554480fc301c44 AS php-base

RUN apt-get update && apt-get install -y --no-install-recommends \
    libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    libsqlite3-dev libsodium-dev unzip git ca-certificates \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 pdo_mysql intl zip bcmath gd \
    && (php -m | grep -qi '^pdo_sqlite$' || docker-php-ext-install pdo_sqlite) \
    && (php -m | grep -qi '^sodium$' || docker-php-ext-install sodium) \
    && rm -rf /var/lib/apt/lists/*

FROM php-base AS build
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
ARG APP_KIND
WORKDIR /var/www/html
COPY . .
RUN set -eu; case "$APP_KIND" in core|presto) ;; *) exit 1 ;; esac; \
    mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; \
    export APP_ENV=testing APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' \
      DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= CACHE_STORE=array \
      SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array; \
    composer install --no-interaction --prefer-dist --no-scripts --no-plugins --no-progress; \
    php artisan package:discover --no-interaction; \
    if [ "$APP_KIND" = core ]; then php artisan wayfinder:generate --with-form --no-interaction; fi; \
    npm ci --no-audit --no-fund; \
    if [ "$APP_KIND" = core ]; then CAONA_SKIP_REMOTE_FONTS=true npm run build; else npm run build; fi; \
    composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-plugins --optimize-autoloader --no-progress; \
    rm -f bootstrap/cache/*.php; php artisan package:discover --no-interaction; \
    rm -rf node_modules

FROM php-base AS runtime
ARG APP_KIND
ARG SOURCE_SHA
LABEL org.opencontainers.image.revision=$SOURCE_SHA com.caona.app=$APP_KIND
WORKDIR /var/www/html
COPY --from=build /var/www/html /var/www/html
RUN a2enmod rewrite headers \
    && printf '%s\n' '<VirtualHost *:80>' 'DocumentRoot /var/www/html/public' \
      '<Directory /var/www/html/public>' 'AllowOverride All' 'Require all granted' '</Directory>' \
      'SetEnvIfNoCase X-Forwarded-Proto "^https$" HTTPS=on' \
      'CustomLog /dev/null combined' 'ErrorLog /proc/self/fd/2' '</VirtualHost>' \
      > /etc/apache2/sites-available/000-default.conf \
    && chown -R www-data:www-data storage bootstrap/cache
EXPOSE 80
