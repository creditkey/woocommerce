ARG PHP_SERIES
FROM composer:2 AS composer
FROM php:${PHP_SERIES}-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        libjpeg-dev libpng-dev libfreetype6-dev subversion unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 gd mysqli \
    && a2enmod rewrite \
    && printf '<Directory /var/www/html>\nAllowOverride FileInfo\n</Directory>\n' > /etc/apache2/conf-available/ck-harness.conf \
    && a2enconf ck-harness \
    && rm -rf /var/lib/apt/lists/* \
    && printf 'error_reporting=E_ALL\n' > "$PHP_INI_DIR/conf.d/harness.ini"

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
RUN curl -qfSL --proto '=https' --retry 2 --max-time 90 \
    https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar \
    -o /usr/local/bin/wp && chmod +x /usr/local/bin/wp

WORKDIR /opt/ck-php
COPY composer.json composer.lock ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-scripts --no-plugins --prefer-dist --no-interaction --no-progress

ARG WP_RELEASE
ARG WC_RELEASE
RUN curl -qfSL --proto '=https' --retry 2 --max-time 90 \
        "https://wordpress.org/wordpress-${WP_RELEASE}.tar.gz" -o /tmp/wordpress.tar.gz \
    && tar -xzf /tmp/wordpress.tar.gz --strip-components=1 -C /var/www/html \
    && rm /tmp/wordpress.tar.gz \
    && svn export --non-interactive --quiet \
        "https://develop.svn.wordpress.org/tags/${WP_RELEASE}/tests/phpunit" /opt/wp-tests \
    && curl -qfSL --proto '=https' --retry 2 --max-time 90 \
        "https://downloads.wordpress.org/plugin/woocommerce.${WC_RELEASE}.zip" -o /tmp/woocommerce.zip \
    && unzip -q /tmp/woocommerce.zip -d /var/www/html/wp-content/plugins \
    && rm /tmp/woocommerce.zip

ARG CK_PLUGIN_SOURCE
ARG CK_ZIP_SHA256
RUN case "$CK_PLUGIN_SOURCE" in \
        worktree) ln -s /workspace /var/www/html/wp-content/plugins/credit-key-payment-gateway ;; \
        wporg:2.3.2) curl -qfSL --proto '=https' --retry 2 --max-time 90 \
            https://downloads.wordpress.org/plugin/credit-key-payment-gateway.2.3.2.zip -o /tmp/credit-key.zip \
            && printf '%s  /tmp/credit-key.zip\n' "$CK_ZIP_SHA256" | sha256sum -c - \
            && unzip -q /tmp/credit-key.zip -d /var/www/html/wp-content/plugins \
            && rm /tmp/credit-key.zip ;; \
        *) exit 1 ;; \
    esac

WORKDIR /var/www/html

ARG WC_UPGRADE_RELEASE=""
RUN if [ -n "$WC_UPGRADE_RELEASE" ]; then \
        curl -qfSL --proto '=https' --retry 2 --max-time 90 \
            "https://downloads.wordpress.org/plugin/woocommerce.${WC_UPGRADE_RELEASE}.zip" -o /tmp/woocommerce-upgrade.zip \
        && unzip -q /tmp/woocommerce-upgrade.zip -d /opt/wc-upgrade \
        && rm /tmp/woocommerce-upgrade.zip; \
    fi
