FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd mysqli opcache \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers remoteip \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini "$PHP_INI_DIR/conf.d/eventsaas.ini"
COPY docker/apache.conf /etc/apache2/conf-enabled/eventsaas.conf
COPY docker/entrypoint.sh /usr/local/bin/eventsaas-entrypoint
COPY . /var/www/html
# Settings come from environment variables instead of the installer
COPY docker/config.php /var/www/html/includes/config.php

RUN chmod +x /usr/local/bin/eventsaas-entrypoint \
    && rm -rf docker setup.php \
    && mv storage /usr/local/share/eventsaas-storage \
    && mkdir storage && chown www-data:www-data storage

VOLUME /var/www/html/storage
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s \
    CMD php -r '$c = stream_context_create(["http" => ["user_agent" => "healthcheck"]]); exit(@file_get_contents("http://127.0.0.1/login.php", false, $c) === false ? 1 : 0);'
ENTRYPOINT ["eventsaas-entrypoint"]
CMD ["apache2-foreground"]
