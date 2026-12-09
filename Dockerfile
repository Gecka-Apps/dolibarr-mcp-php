# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Image of the server laid out like a site extracted from the release zip:
# /app is the site root, /app/public the document root of Apache, and
# /app/storage the only folder the application writes to. The release code
# under /app/releases belongs to root and stays read-only at runtime.

FROM php:8.4-apache-trixie AS base

# gmp keeps the RSA key generation of the installation step fast; pdo_mysql
# serves the SQL and accounting tools, which read the Dolibarr database.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends libgmp-dev; \
    docker-php-ext-install -j"$(nproc)" gmp pdo_mysql; \
    apt-mark manual libgmp10; \
    apt-get purge -y libgmp-dev; \
    rm -rf /var/lib/apt/lists/*; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"


FROM base AS vendor

COPY --from=composer:2.9 /usr/bin/composer /usr/local/bin/composer

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends unzip; \
    rm -rf /var/lib/apt/lists/*

WORKDIR /src

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress

COPY . .

# Booting the console fills bootstrap/cache with the package and service
# manifests, so the read-only release never has to write them.
RUN set -eux; \
    mkdir -p storage/framework/cache storage/framework/views storage/logs; \
    composer install --no-dev --optimize-autoloader --no-interaction --no-progress; \
    php artisan --version > /dev/null; \
    test -f bootstrap/cache/packages.php; \
    test -f bootstrap/cache/services.php


FROM node:24-trixie-slim AS assets

WORKDIR /src

COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-fund

COPY vite.config.js ./
COPY resources ./resources
RUN npm run build


# Same layout and checksums as bin/build-release, which the front controller
# and App\Support\Release\IntegrityCheck expect.
FROM vendor AS release

SHELL ["/bin/bash", "-euo", "pipefail", "-c"]

COPY --from=assets /src/public/build public/build

RUN version=$(tr -d '[:space:]' < VERSION); \
    release=/site/releases/$version; \
    mkdir -p "$release/database" "$release/resources" /site/public; \
    cp -R app bootstrap config lang routes vendor "$release/"; \
    cp -R database/migrations "$release/database/"; \
    cp -R resources/views "$release/resources/"; \
    cp VERSION composer.json LICENSE "$release/"; \
    cp -R public/. /site/public/; \
    rm -f /site/public/hot; \
    cp deploy/index.php /site/public/index.php; \
    mv /site/public/build/manifest.json "/site/public/build/manifest-$version.json"; \
    cd /site; \
    checksums="releases/$version/checksums.txt"; \
    mapfile -d '' files < <( \
        find -L "releases/$version" public -type f \
            ! -path public/.htaccess ! -path public/robots.txt ! -path public/favicon.ico -print0 \
            | LC_ALL=C sort -z); \
    { \
        echo "${#files[@]}"; \
        paste <(printf '%s\0' "${files[@]}" | xargs -0 sha256sum | cut -c1-64) \
            <(printf '%s\0' "${files[@]}" | xargs -0 stat -L -c %s) \
            <(printf '%s\n' "${files[@]}"); \
    } > "$checksums"; \
    test "$(grep -cE $'^[0-9a-f]{64}\t[0-9]+\t.' "$checksums")" -eq "${#files[@]}"; \
    printf "<?php return '%s';\n" "$version" > current.php

# Every setting comes from the environment. An existing .env keeps the
# provisioner from writing one with a key of its own.
RUN : > /site/.env


FROM base

ENV APP_NAME="Dolibarr MCP" \
    APP_ENV=production \
    APP_DEBUG=false \
    APP_URL= \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=warning \
    DB_CONNECTION=sqlite \
    SESSION_DRIVER=database \
    CACHE_STORE=database \
    QUEUE_CONNECTION=sync \
    TRUSTED_PROXIES="10.0.0.0/8 172.16.0.0/12 192.168.0.0/16"

RUN a2enmod rewrite remoteip

# The client address of a request relayed by one of TRUSTED_PROXIES is read
# from X-Forwarded-For, which the rate limits of the application rely on.
COPY <<'EOF' /etc/apache2/sites-available/000-default.conf
ServerName localhost

<VirtualHost *:80>
    DocumentRoot /app/public

    <Directory /app/public>
        AllowOverride All
        Require all granted
    </Directory>

    RemoteIPHeader X-Forwarded-For
    RemoteIPInternalProxy ${TRUSTED_PROXIES}

    LogFormat "%a %l %u %t \"%r\" %>s %O \"%{Referer}i\" \"%{User-Agent}i\"" client
    ErrorLog ${APACHE_LOG_DIR}/error.log
    CustomLog ${APACHE_LOG_DIR}/access.log client
</VirtualHost>
EOF

COPY --from=release /site /app

RUN install -d -o www-data -g www-data -m 0750 /app/storage

WORKDIR /app

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s \
    CMD curl -fsS -o /dev/null http://127.0.0.1/up || exit 1
