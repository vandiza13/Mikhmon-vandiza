FROM php:8.2-apache
RUN docker-php-ext-install pdo_sqlite >/dev/null 2>&1 || true
COPY . /var/www/html/
RUN chmod -R a+rX /var/www/html
RUN rm -rf /var/www/html/storage/* && mkdir -p /var/www/html/storage/tenants \
 && chown -R www-data:www-data /var/www/html/storage \
 && sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /var/www/html/public>\n AllowOverride All\n Require all granted\n</Directory>\n' >> /etc/apache2/apache2.conf \
 && a2enmod rewrite >/dev/null
