FROM php:8.2-apache

ENV TZ=UTC

RUN ln -snf /usr/share/zoneinfo/UTC /etc/localtime \
    && echo "UTC" > /etc/timezone

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates libcurl4-openssl-dev libpq-dev libsqlite3-dev \
    && (php -m | grep -qi '^curl$' || docker-php-ext-install curl) \
    && (php -m | grep -qi '^pdo_pgsql$' || docker-php-ext-install pdo_pgsql) \
    && (php -m | grep -qi '^pdo_sqlite$' || docker-php-ext-install pdo_sqlite) \
    && a2enmod rewrite \
    && php -r 'foreach (["curl", "pdo_pgsql", "pdo_sqlite", "openssl"] as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: {$extension}\n"); exit(1); } }' \
    && rm -rf /var/lib/apt/lists/*

RUN printf "display_errors=Off\nlog_errors=On\nerror_reporting=E_ALL\n" \
    > /usr/local/etc/php/conf.d/superdolar.ini

COPY . /var/www/html/

RUN chown -R www-data:www-data /var/www/html

EXPOSE 80
