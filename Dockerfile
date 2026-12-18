# syntax=docker/dockerfile:1
# Image für die OSL-Website (Apache + PHP 8.2).
# Build-Kontext ist der Repo-Hauptordner, das Symfony-Projekt liegt in html/.

# --- Stufe 1: Abhängigkeiten im offiziellen Composer-Image laden (bringt git/unzip mit) ---
FROM composer:2 AS vendor
WORKDIR /app
COPY html/composer.json html/composer.lock html/symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress --no-interaction --ignore-platform-reqs

# --- Stufe 2: Laufzeit-Image ---
FROM php:8.2-apache

# PHP-Erweiterungen:
#   pdo_mysql  Datenbank (MariaDB)
#   opcache    Performance
#   intl       symfony/intl, Formulare, Länder
#   gd, zip    phpoffice/phpspreadsheet (Excel-Import/-Export)
# ctype, iconv, dom, xml*, mbstring, fileinfo, zlib und sodium sind im offiziellen Image bereits enthalten.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql opcache intl gd zip \
 && rm -rf /var/lib/apt/lists/* /tmp/* \
 && a2enmod rewrite headers

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/apache/vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache/security.conf /etc/apache2/conf-enabled/zz-security.conf
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/app-entrypoint && chmod +x /usr/local/bin/app-entrypoint

WORKDIR /var/www/app
ENV APP_ENV=prod \
    APP_DEBUG=0 \
    COMPOSER_ALLOW_SUPERUSER=1

COPY html/ .
COPY --from=vendor /app/vendor ./vendor
# post-install-cmd: cache:clear, assets:install, importmap:install (lädt Bootstrap/Turbo/Stimulus herunter)
# asset-map:compile: Assets für prod nach public/assets schreiben
RUN rm -f composer.phar .env.local \
 && composer check-platform-reqs --no-dev \
 && composer dump-autoload --no-dev --classmap-authoritative \
 && composer run-script --no-dev post-install-cmd \
 && php bin/console asset-map:compile \
 && rm -rf var/cache/* \
 && ln -sf /secrets/runtime.env .env.local \
 && mkdir -p var/cache var/log var/import var/share var/backup \
 && chown -R www-data:www-data var

ENTRYPOINT ["app-entrypoint"]
CMD ["apache2-foreground"]
