# ═══════════════════════════════════════════════════════════════════════════
#  Olympo POS — copia de consulta en la nube (4-dic-2026)
#  PHP 8.5 con Apache, escuchando SOLO en 127.0.0.1:8450: el Nginx del VPS
#  le pasa las peticiones con HTTPS. El código es el mismo zip de la tienda.
# ═══════════════════════════════════════════════════════════════════════════
FROM php:8.5-apache

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql pgsql intl bcmath gd zip exif

RUN a2enmod rewrite headers expires \
    && sed -i 's/^Listen 80$/Listen 127.0.0.1:8450/' /etc/apache2/ports.conf \
    && sed -i 's#<VirtualHost \*:80>#<VirtualHost 127.0.0.1:8450>#' /etc/apache2/sites-available/000-default.conf \
    && sed -i 's#DocumentRoot /var/www/html#DocumentRoot /var/www/html/public#' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n    Require all granted\n</Directory>\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-enabled/olympo.conf

COPY php.ini /usr/local/etc/php/conf.d/olympo.ini
COPY app/ /var/www/html/

RUN mkdir -p /var/www/html/storage/framework/cache/data /var/www/html/storage/framework/sessions \
        /var/www/html/storage/framework/views /var/www/html/storage/logs /var/www/html/storage/app/public \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
