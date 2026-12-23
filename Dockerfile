FROM php:8.4-apache
RUN apt-get update \
 && apt-get install -y --no-install-recommends libsqlite3-dev libcurl4-openssl-dev curl ca-certificates \
 && docker-php-ext-install pdo_sqlite curl \
 && apt-get clean \
 && rm -rf /var/lib/apt/lists/*
COPY public /var/www/html/public
COPY src /var/www/html/src
COPY scripts /var/www/html/scripts
COPY VERSION /var/www/html/VERSION
RUN mkdir -p /var/www/html/storage/tenants \
 && chown -R www-data:www-data /var/www/html/storage \
 && chmod -R a+rX /var/www/html/public /var/www/html/src /var/www/html/scripts && chmod a+r /var/www/html/VERSION && printf 'display_errors=Off\nlog_errors=On\nexpose_php=Off\nsession.cookie_httponly=1\nsession.cookie_samesite=Lax\nupload_max_filesize=5M\npost_max_size=6M\n' > /usr/local/etc/php/conf.d/mikhmon-production.ini \
 && sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' /etc/apache2/sites-available/000-default.conf \
 && sed -i 's|Listen 80|Listen 8080|' /etc/apache2/ports.conf \
 && sed -i 's|<VirtualHost \*:80>|<VirtualHost *:8080>|' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /var/www/html/public>\n AllowOverride All\n Require all granted\n</Directory>\nServerTokens Prod\nServerSignature Off\nTraceEnable Off\n' >> /etc/apache2/apache2.conf \
 && a2enmod rewrite headers >/dev/null
USER www-data
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD curl -fsS http://127.0.0.1:8080/healthz >/dev/null || exit 1
