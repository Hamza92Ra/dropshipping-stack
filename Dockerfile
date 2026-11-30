ARG PHP_BASE=php:8.3.37-apache@sha256:28e8ffe3a7265b554113c252d42f1367edcc7f2d4d925f87c31b8529e1e58fcd
FROM ${PHP_BASE}

RUN docker-php-ext-install -j1 pdo_mysql mysqli opcache \
    && a2enmod rewrite headers expires deflate \
    && printf '%s\n' 'ServerName localhost' 'ServerTokens Prod' 'ServerSignature Off' \
      '<Directory /var/www/html>' 'AllowOverride All' 'Require all granted' '</Directory>' \
      'LogFormat "%a %t \"%m %U %H\" %>s %b" dropshipping_safe' \
      > /etc/apache2/conf-available/dropshipping.conf \
    && a2enconf dropshipping \
    && sed -i 's@CustomLog .* combined@CustomLog /proc/self/fd/1 dropshipping_safe@' /etc/apache2/sites-available/000-default.conf \
    && install -d -o www-data -g www-data -m 0700 /var/cache/dropshipping /var/lib/dropshipping/rate

# Apply fixes available from the base distribution without changing suites.
RUN apt-get update \
    && apt-get install -y --no-install-recommends --only-upgrade libzstd1 login.defs passwd \
    && find /var/lib/apt/lists -maxdepth 1 -type f -delete

WORKDIR /var/www/html
COPY . .
ARG RELEASE_SHA
LABEL org.opencontainers.image.revision=${RELEASE_SHA}
RUN printf '%s' "$RELEASE_SHA" | grep -Eq '^[0-9a-f]{40}$' \
    && printf '%s\n' "$RELEASE_SHA" > assets/release.txt \
    && cp config.example.php config.php \
    && install -m 0644 php-security.ini /usr/local/etc/php/conf.d/99-dropshipping.ini \
    && rm php-security.ini

EXPOSE 80

# Apache workers need to traverse the image document root.
RUN find /var/www/html -type d -exec chmod 0755 {} + \
    && find /var/www/html -type f -exec chmod 0644 {} + \
    && apache2ctl -t \
    && su -s /bin/sh www-data -c "test -r /var/www/html/.htaccess && test -r /var/www/html/config.php"
