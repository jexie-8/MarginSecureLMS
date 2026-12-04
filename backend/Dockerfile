FROM composer:2.11.3 AS dependencies

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --prefer-dist

COPY . .
RUN composer dump-autoload --classmap-authoritative --no-dev --no-interaction

FROM php:8.4.28-fpm-bookworm AS runtime

ENV APP_ENV=production \
    APP_DEBUG=false

# Debian security updates are applied at build time, and the compiler and -dev
# packages are removed once the PHP extensions are built (Trivy, 4 December
# 2026: they carried most of the image's reported vulnerabilities, including
# 249 in linux-libc-dev, and a production image needs no compiler).
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        clamav \
        clamav-freshclam \
        curl \
        libicu-dev \
        libpq-dev \
        libxml2-dev \
        libzip-dev \
        nginx \
        supervisor \
        unzip \
    && docker-php-ext-install -j"$(nproc)" intl opcache pcntl pdo_pgsql simplexml zip \
    && curl --fail --show-error --silent \
        https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem \
        --output /etc/ssl/certs/aws-rds-global-bundle.pem \
    && apt-mark manual libicu72 libpq5 libxml2 libzip4 \
    && apt-get purge -y --auto-remove \
        autoconf dpkg-dev g++ gcc libc6-dev make pkg-config re2c \
        libicu-dev libpq-dev libxml2-dev libzip-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY --from=dependencies /app /var/www/html
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/99-margin-production.ini
COPY docker/supervisord.conf /etc/supervisor/conf.d/margin.conf
COPY docker/start-container /usr/local/bin/start-container

RUN chmod +x /usr/local/bin/start-container \
    && mkdir -p \
        bootstrap/cache \
        storage/app/private \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
    && chown -R www-data:www-data bootstrap/cache storage

# Run every process as www-data, never root (Semgrep dockerfile rules
# missing-user / missing-user-entrypoint). nginx listens on 8080, so it needs no
# privileged port; php-fpm and freshclam simply run as the current user.
RUN chown -R www-data:www-data /var/lib/nginx /var/log/nginx /var/lib/clamav /var/log/clamav \
    && sed -i 's/^DatabaseOwner .*/DatabaseOwner www-data/; /^NotifyClamd/d' /etc/clamav/freshclam.conf \
    && sed -i '/^user = /d; /^group = /d' /usr/local/etc/php-fpm.d/www.conf

USER www-data

EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/start-container"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/margin.conf"]
