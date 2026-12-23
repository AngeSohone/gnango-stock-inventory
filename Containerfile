# One image per service, like the Python monorepo: `--build-arg SERVICE=catalog`.
FROM composer:2 AS deps
WORKDIR /app
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-req=ext-pdo_pgsql --ignore-platform-req=ext-gd --ignore-platform-req=ext-zip --ignore-platform-req=ext-exif

FROM php:8.3-cli-alpine
RUN apk add --no-cache libpq libpng libjpeg-turbo libwebp libzip ffmpeg \
 && apk add --no-cache --virtual .build libpq-dev libpng-dev libjpeg-turbo-dev libwebp-dev libzip-dev $PHPIZE_DEPS \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install pdo_pgsql gd zip exif \
 && apk del .build
ARG SERVICE
ENV SERVICE=${SERVICE} APP_ENV=prod APP_DEBUG=0
WORKDIR /app
COPY --from=deps /app/vendor ./vendor
COPY --from=deps /usr/bin/composer /usr/bin/composer
COPY composer.json .env ./
COPY libs ./libs
COPY services ./services
RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts \
 && addgroup -S app && adduser -S app -G app && mkdir -p var && chown -R app:app var
USER app
EXPOSE 8000
# The PHP built-in server is for dev. In production put FrankenPHP or PHP-FPM + Caddy in front of
# services/<service>/public (see README, "Going to production").
COPY bin ./bin
CMD ["sh", "-c", "php -S 0.0.0.0:8000 -t services/${SERVICE}/public"]
