FROM php:8.3-fpm-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ffmpeg \
        libcurl4-openssl-dev \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libsqlite3-dev \
        libxml2-dev \
        libzip-dev \
        mariadb-client \
        poppler-utils \
        python3-venv \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" curl dom gd mbstring opcache pdo_mysql zip \
    && (php -r 'exit(in_array("sqlite", PDO::getAvailableDrivers(), true) ? 0 : 1);' || docker-php-ext-install pdo_sqlite) \
    && php -r 'if (!extension_loaded("pdo_mysql")) { fwrite(STDERR, "FATAL: pdo_mysql fehlt im neu gebauten PHP-Image\n"); exit(1); }' \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY docker/php/coreui.ini /usr/local/etc/php/conf.d/zz-ember-coreui.ini

COPY tools/requirements-origin.txt /tmp/requirements-origin.txt
RUN python3 -m venv /opt/coreai-origin \
    && /opt/coreai-origin/bin/pip install --no-cache-dir --only-binary=:all: -r /tmp/requirements-origin.txt \
    && rm /tmp/requirements-origin.txt

WORKDIR /var/www/coreui
