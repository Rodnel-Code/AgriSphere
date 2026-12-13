FROM dunglas/frankenphp:1-php8.4 AS base
WORKDIR /app
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && install-php-extensions bcmath mbstring mongodb

FROM base AS dependencies
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN install-php-extensions zip
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-plugins --no-scripts --optimize-autoloader

FROM base AS runtime
ENV PORT=80 AIES_SECURE=1 AIES_SAMPLE_DATA=0
COPY --from=dependencies /app/vendor ./vendor
COPY Caddyfile /etc/caddy/Caddyfile
COPY app/ ./app/
COPY config/database.php ./config/
COPY database/migrations/mongo.json ./database/migrations/
COPY resources/home.html ./resources/
COPY resources/stitch/ ./resources/stitch/
COPY public/index.php deploy/cron.php ./public/
COPY public/assets/ ./public/assets/
COPY bin/scheduled.php bin/check-runtime.php ./bin/
RUN php bin/check-runtime.php
EXPOSE 80
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
