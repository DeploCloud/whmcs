# The bench runs on what WHMCS is made of: MariaDB, the database library of Laravel, Smarty and the official themes.
ARG PHP=8.4
FROM php:${PHP}-cli-alpine
RUN apk add --no-cache mariadb mariadb-client && docker-php-ext-install pdo_mysql \
 && mariadb-install-db --user=mysql --datadir=/var/lib/mysql --auth-root-authentication-method=normal --skip-test-db >/dev/null
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /libraries
ARG LIBRARIES
# WHMCS 8.13 runs libraries that do not say they work on PHP 8.
RUN echo '{"config":{"audit":{"block-insecure":false}}}' > composer.json \
 && composer require --no-interaction --quiet --ignore-platform-req=php $LIBRARIES
# The themes have no licence: they stay in this image and never enter the repository.
ARG THEMES_TAG
ARG THEMES
RUN for theme in $THEMES; do mkdir -p "/themes/$theme" \
 && curl -sfL "https://codeload.github.com/WHMCS/templates-$theme/tar.gz/refs/tags/$THEMES_TAG" | tar xz -C "/themes/$theme" --strip-components=1 \
 && test -f "/themes/$theme/clientareaproductdetails.tpl" || exit 1; done \
 && find /themes -type f ! -name '*.tpl' -delete
