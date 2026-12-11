FROM php:8.4-cli-bookworm

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer

# Keep runtime libraries, but remove compiler toolchains and development headers.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        unzip \
        libcurl4 \
        libicu72 \
        libonig5 \
        libpq5 \
        libsqlite3-0 \
        libxml2 \
        libzip4 \
        \${PHPIZE_DEPS} \
        libcurl4-openssl-dev \
        libicu-dev \
        libonig-dev \
        libpq-dev \
        libsqlite3-dev \
        libxml2-dev \
        libzip-dev; \
    docker-php-ext-install -j"$(nproc)" \
        bcmath \
        curl \
        dom \
        intl \
        mbstring \
        opcache \
        pcntl \
        pdo_pgsql \
        pdo_sqlite \
        pgsql \
        simplexml \
        sockets \
        xml \
        xmlreader \
        xmlwriter \
        zip; \
    pecl install redis; \
    docker-php-ext-enable redis; \
    apt-get purge -y --auto-remove \
        \${PHPIZE_DEPS} \
        libcurl4-openssl-dev \
        libicu-dev \
        libonig-dev \
        libpq-dev \
        libsqlite3-dev \
        libxml2-dev \
        libzip-dev; \
    rm -rf /tmp/pear /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html

RUN { \
    echo "date.timezone=Europe/Paris"; \
    echo "memory_limit=512M"; \
    echo "upload_max_filesize=20M"; \
    echo "post_max_size=20M"; \
    echo "opcache.enable=1"; \
    } > /usr/local/etc/php/conf.d/market.ini

EXPOSE 8000

# Development server only. Use PHP-FPM + a production web server in production.
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
