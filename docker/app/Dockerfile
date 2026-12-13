FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libzip-dev unzip \
    && docker-php-ext-install pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/*

# The import accepts files up to 5 MB; PHP's default limit is 2 MB.
RUN printf 'upload_max_filesize=6M\npost_max_size=7M\ndisplay_errors=Off\n' > /usr/local/etc/php/conf.d/uploads.ini

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --chmod=755 entrypoint.sh /usr/local/bin/app-entrypoint

ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /var/www/html

ENTRYPOINT ["app-entrypoint"]
# --no-reload: without it `artisan serve` hides container variables (DB_*) from requests when .env exists.
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000", "--no-reload"]
