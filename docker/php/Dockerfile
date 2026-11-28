FROM php:8.5-fpm

# System libraries:
#   libicu-dev   -> intl extension (required by Symfony)
#   libzip-dev   -> zip extension (Composer downloads archives faster)
#   libfcgi-bin  -> cgi-fcgi, used by the container health check
#   git, unzip   -> Composer (source installs and dist archives)
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev libfcgi-bin \
    && docker-php-ext-install -j"$(nproc)" intl pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/*

# Composer comes from the official image (multi-stage COPY), no installer script needed.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/php.ini $PHP_INI_DIR/conf.d/zz-app.ini
COPY docker/php/php-fpm.conf /usr/local/etc/php-fpm.d/zz-app.conf

# The container runs as the host user (compose `user:`), which has no passwd entry,
# so Composer needs an explicit writable home.
ENV COMPOSER_HOME=/tmp/composer

WORKDIR /var/www/html
