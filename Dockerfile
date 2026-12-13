FROM php:8.4-apache

# Productie-instellingen PHP en Apache
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-running-dinner.ini
RUN sed -ri 's/^ServerTokens .*/ServerTokens Prod/; s/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf

# Alleen public/ is webroot; code en data staan erbuiten
COPY public/ /var/www/html/
COPY lib/ /var/www/lib/
COPY docker/entrypoint.sh /usr/local/bin/rd-entrypoint
RUN chmod 755 /usr/local/bin/rd-entrypoint \
 && mkdir -p /var/www/data && chown www-data:www-data /var/www/data && chmod 700 /var/www/data \
 && chown -R root:root /var/www/html /var/www/lib && chmod -R a+rX,go-w /var/www/html /var/www/lib

ENV RD_DATA_DIR=/var/www/data \
    TZ=Europe/Amsterdam

VOLUME ["/var/www/data"]
EXPOSE 80
ENTRYPOINT ["rd-entrypoint"]
