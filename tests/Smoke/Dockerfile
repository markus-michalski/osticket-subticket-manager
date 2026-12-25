# osTicket from its official release ZIP, for the smoke test (tests/Smoke).
# The plugin is not copied in: compose.yml mounts the working tree.
ARG PHP_VERSION=8.2
FROM php:${PHP_VERSION}-apache

# chromium and its driver are for BrowserSmokeTest
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates chromium chromium-driver curl unzip \
        libfreetype6-dev libicu-dev libjpeg62-turbo-dev libpng-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd intl mysqli zip \
    && a2enmod rewrite \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && rm -rf /var/lib/apt/lists/*

ARG OSTICKET_VERSION
ARG OSTICKET_SHA256
RUN curl -fsSL --retry 3 --retry-connrefused -o /tmp/osticket.zip \
        "https://github.com/osTicket/osTicket/releases/download/v${OSTICKET_VERSION}/osTicket-v${OSTICKET_VERSION}.zip" \
    && echo "${OSTICKET_SHA256}  /tmp/osticket.zip" | sha256sum -c - \
    && unzip -q /tmp/osticket.zip 'upload/*' -d /tmp/osticket \
    && cp -a /tmp/osticket/upload/. /var/www/html/ \
    && cp /var/www/html/include/ost-sampleconfig.php /var/www/html/include/ost-config.php \
    && chown -R www-data:www-data /var/www/html \
    && rm -rf /tmp/osticket /tmp/osticket.zip

COPY apache-osticket.conf /etc/apache2/conf-enabled/osticket.conf

WORKDIR /var/www/html
