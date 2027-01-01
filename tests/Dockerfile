# The bench runs on what WHMCS is made of: MariaDB, the database library of Laravel and Smarty.
ARG PHP=8.1
FROM php:${PHP}-cli-alpine
RUN apk add --no-cache mariadb mariadb-client && docker-php-ext-install pdo_mysql \
 && mariadb-install-db --user=mysql --datadir=/var/lib/mysql --auth-root-authentication-method=normal --skip-test-db >/dev/null
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /libraries
# WHMCS 8 has Laravel 7 and Smarty 3.1: https://developers.whmcs.com/advanced/upgrade-to-whmcs-8/
ARG LIBRARIES="illuminate/database:^7.30 smarty/smarty:^3.1"
RUN echo '{"config":{"audit":{"block-insecure":false}}}' > composer.json && composer require --no-interaction --quiet $LIBRARIES
