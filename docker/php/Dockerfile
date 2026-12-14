FROM php:8.5-fpm

# System libraries:
#   libicu-dev   -> intl extension (required by Symfony)
#   libzip-dev   -> zip extension (Composer downloads archives faster)
#   libfcgi-bin  -> cgi-fcgi, used by the container health check
#   git, unzip   -> Composer (source installs and dist archives)
#   librabbitmq-dev -> C client library for the AMQP protocol, needed to build the amqp extension
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev libfcgi-bin librabbitmq-dev \
    && docker-php-ext-install -j"$(nproc)" intl pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/*

# amqp: PHP extension that speaks AMQP (RabbitMQ's protocol). symfony/amqp-messenger requires it (Task 018).
# PECL compiles it from source; the version is pinned so every build gets the same code.
RUN pecl install amqp-2.3.0 \
    && docker-php-ext-enable amqp \
    && rm -rf /tmp/pear

# redis: phpredis, the C extension for Redis (Task 021): Symfony's Redis cache adapter, rate limiter and lock store
# use it. Pinned like amqp. (Predis would avoid the build but is slower.)
RUN pecl install redis-6.3.0 \
    && docker-php-ext-enable redis \
    && rm -rf /tmp/pear

# Composer comes from the official image (multi-stage COPY), no installer script needed.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/php.ini $PHP_INI_DIR/conf.d/zz-app.ini
COPY docker/php/php-fpm.conf /usr/local/etc/php-fpm.d/zz-app.conf

# The container runs as the host user (compose `user:`), which has no passwd entry,
# so Composer needs an explicit writable home.
ENV COMPOSER_HOME=/tmp/composer

WORKDIR /var/www/html
