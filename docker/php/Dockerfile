FROM php:8.3-fpm-alpine

RUN docker-php-ext-install pdo_mysql opcache

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY docker/php/entrypoint.sh /usr/local/bin/app-entrypoint

COPY backend /var/www/backend

RUN chmod +x /usr/local/bin/app-entrypoint \
    && mkdir -p /var/www/storage/files /var/lib/php/sessions \
    && chown -R www-data:www-data /var/www/storage /var/lib/php/sessions \
    && chmod 750 /var/www/storage/files /var/lib/php/sessions

WORKDIR /var/www/backend

ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]
