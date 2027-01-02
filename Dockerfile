# Digest dipin 2027-01-01, php 8.4.29 apache trixie. Perbarui sadar:
# docker buildx imagetools inspect php:8.4-apache, ganti digest, build,
# smoke, catat di changelog. Paket apt di bawah masih mengikuti repo
# Debian saat build, jadi image belum sepenuhnya reproduksibel.
FROM php:8.4-apache@sha256:1811802e779f3f1926156ff8d1b299437cc161cd8272c2db0144bb79273fcff9
ARG GIT_COMMIT=tidak-tercatat
LABEL org.opencontainers.image.revision="$GIT_COMMIT" \
      org.opencontainers.image.title="mikhmon-vandiza"
ENV MIKHMON_GIT_COMMIT=$GIT_COMMIT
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
 && chmod -R a+rX /var/www/html/public /var/www/html/src /var/www/html/scripts && chmod a+r /var/www/html/VERSION && printf 'display_errors=Off\nlog_errors=On\nexpose_php=Off\nsession.cookie_httponly=1\nsession.cookie_samesite=Lax\nsession.use_strict_mode=1\nsession.use_only_cookies=1\nupload_max_filesize=5M\npost_max_size=6M\n' > /usr/local/etc/php/conf.d/mikhmon-production.ini \
 && sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' /etc/apache2/sites-available/000-default.conf \
 && sed -i 's|Listen 80|Listen 8080|' /etc/apache2/ports.conf \
 && sed -i 's|<VirtualHost \*:80>|<VirtualHost *:8080>|' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /var/www/html/public>\n AllowOverride All\n Require all granted\n</Directory>\nServerTokens Prod\nServerSignature Off\nTraceEnable Off\n' >> /etc/apache2/apache2.conf \
 && sed -i 's|CustomLog .*|CustomLog /dev/stdout "%h %t \\"%m %U %H\\" %>s %b"|' /etc/apache2/sites-available/000-default.conf \
 && a2enmod rewrite headers >/dev/null
USER www-data
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD curl -fsS http://127.0.0.1:8080/healthz >/dev/null || exit 1
