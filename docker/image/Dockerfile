# syntax=docker/dockerfile:1
# OpenPNE in one container: the web server with PHP inside, image conversion, queue, scheduler and live updates.
#   docker build -f docker/image/Dockerfile -t openpne .     from the top of the repository, changed or not
# The digest is what is fetched. The tag says its version, or what a new digest may bring: patches of PHP and of Debian, and FrankenPHP 1.
FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer
FROM node:26.15.1-bookworm-slim@sha256:91800df00693b328158b9ed5ed77eb28d63afdba500fed37789eed57dc17e214 AS node
FROM darthsim/imgproxy:v4.0.28@sha256:ad2742dd009b8b19d4056b0caa2299ca1f89151edb3a6a8060e2e59555470cae AS imgproxy
FROM axllent/mailpit:v1.35.1@sha256:1f1a10999bb1ff72519f4d2693b1e08d878dd90f3beeb6abb5ecf1889f960721 AS mailpit
FROM dunglas/frankenphp:1-php8.5-trixie@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb AS frankenphp
# The release of Debian that FrankenPHP's image is made on.
FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS debian

# The extensions docs/installing.md names that the base leaves out. pcntl is what ends a job at its timeout.
FROM frankenphp AS extensions
RUN apt-get update \
    && apt-get install -y --no-install-recommends libavif-dev libfreetype-dev libgmp-dev libicu-dev libjpeg-dev libpng-dev libwebp-dev libzip-dev \
    && docker-php-ext-configure gd --with-avif --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" exif gd gmp intl pcntl pdo_mysql zip \
    # With the capability it does not start under no-new-privileges.
    && setcap -r /usr/local/bin/frankenphp

FROM extensions AS tools
RUN apt-get install -y --no-install-recommends git unzip
COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# What docker-compose.yml runs: the site with the code of the checkout, which it finds at /app, and the tools to change it.
FROM tools AS development
COPY --from=node /usr/local/bin/ /usr/local/bin/
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
COPY --from=imgproxy /opt/imgproxy /opt/imgproxy
COPY --from=mailpit /mailpit /usr/local/bin/
COPY docker/image/Caddyfile /etc/openpne/
COPY --chmod=755 docker/image/openpne docker/image/develop /usr/local/bin/
# A change of the code shows at once: no worker keeps the application, and every request looks for changed files.
RUN echo 'opcache.revalidate_freq = 0' > "$PHP_INI_DIR/conf.d/openpne-development.ini"\
    && mkdir -p /data/caddy && chmod 1777 /data /data/caddy
ENV HOME=/tmp XDG_CONFIG_HOME=/tmp XDG_DATA_HOME=/tmp OPENPNE_PHP_PROCESSES=5 OPENPNE_WORKER_MODE=false
EXPOSE 8080 5173 8025
HEALTHCHECK --interval=1m --timeout=3s --start-period=15m --start-interval=1s CMD ["php", "-r", "exit(@fsockopen('127.0.0.1', 8080) && @fsockopen('127.0.0.1', 5173) ? 0 : 1);"]
ENTRYPOINT []
CMD ["develop"]

FROM tools AS dependencies
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /src
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress
COPY . .
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --no-dev --optimize --no-scripts \
    && php artisan package:discover

FROM node AS frontend
WORKDIR /src
COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-audit --no-fund
COPY --from=dependencies /src ./
RUN npm run build

FROM dependencies AS app
COPY --from=frontend /src/public/build public/build
# The version of a release, or a name such as 2027.01.01-site.1 for a changed source (docs/updating-with-an-agent.md).
ARG VERSION=source
ARG REVISION=
# The sha tells one build from another, for what a cache keeps of the last one: a source that is no commit has that of its files.
RUN [ -n "$REVISION" ] || REVISION=$(find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -c 1-40) \
    && printf 'version=%s\nsha=%s\n' "$VERSION" "$REVISION" > RELEASE \
    && rm -rf storage bootstrap/cache \
    && ln -s /tmp/openpne/cache bootstrap/cache \
    && chmod -R u=rwX,go=rX .

# What copies a MySQL database and puts it back. Their package brings Perl and a hundred megabytes.
FROM debian AS mariadb
RUN apt-get update && apt-get upgrade -y && apt-get install -y --no-install-recommends mariadb-client

# PHP and the web server alone, as built above. Their image has a compiler and the like, which a site has no use for.
FROM debian AS production
RUN apt-get update \
    && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends \
       ca-certificates libargon2-1 libavif16 libbrotli1 libcurl4t64 libfreetype6 libgmp10 libicu76 libjpeg62-turbo libonig5 \
       libpng16-16t64 libreadline8t64 libsodium23 libsqlite3-0 libssl3t64 libstdc++6 libwebp7 libxml2 libzip5 libedit2 libmariadb3 libncurses6 mailcap zlib1g \
    && rm -rf /var/lib/apt/lists/* /var/cache/apt/* /var/log/apt /var/log/dpkg.log \
    && useradd --uid 1000 --home-dir /data --no-create-home openpne \
    && install -d -o openpne -g openpne -m 700 /data
COPY --from=extensions /usr/local/bin/php /usr/local/bin/frankenphp /usr/local/bin/
COPY --from=extensions /usr/local/lib/libphp.so /usr/local/lib/libwatcher-c.so* /usr/local/lib/
COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=extensions /usr/local/etc/php/ /usr/local/etc/php/
COPY --from=mariadb /usr/bin/mariadb /usr/bin/mariadb-dump /usr/local/bin/
RUN ldconfig \
    && ! ldd /usr/local/bin/mariadb /usr/local/bin/mariadb-dump /usr/local/bin/php /usr/local/bin/frankenphp /usr/local/lib/php/extensions/*/*.so | grep 'not found' \
    && cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini \
    && echo "memory_limit = -1" > /usr/local/etc/php/conf.d/openpne-command-line.ini
COPY --from=imgproxy /opt/imgproxy /opt/imgproxy
COPY docker/image/Caddyfile /etc/openpne/
COPY --chmod=755 docker/image/openpne /usr/local/bin/openpne
COPY --from=app /src /app

# What `docker exec` has to see as well as the site. The secrets are made at the first start, in /data/.env.
# All that is derived from the code is in /tmp: a new image never meets what the last one compiled.
ENV GODEBUG=cgocheck=0 \
    APP_URL=http://localhost:8080 \
    OPENPNE_ENV_PATH=/data \
    LARAVEL_STORAGE_PATH=/data/storage \
    VIEW_COMPILED_PATH=/tmp/openpne/views \
    APP_ENV=production \
    APP_DEBUG=false \
    APP_NAME=OpenPNE \
    LOG_CHANNEL=stack \
    LOG_STACK=daily,stderr \
    LOG_LEVEL=warning \
    LOG_DEPRECATIONS_CHANNEL=null \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/data/database.sqlite \
    DB_JOURNAL_MODE=WAL \
    DB_SYNCHRONOUS=NORMAL \
    QUEUE_CONNECTION=database \
    OPENPNE_MAIL_ENABLED=false \
    OPENPNE_IMAGE_PROCESSOR=imgproxy \
    OPENPNE_IMGPROXY_URL=http://127.0.0.1:8081 \
    OPENPNE_LIVE_URL=http://127.0.0.1:7070 \
    OPENPNE_PHP_PROCESSES=5 \
    OPENPNE_WORKER_MODE=true

WORKDIR /app
USER 1000:1000
VOLUME /data
EXPOSE 8080 80 443
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=10s --start-period=10m --start-interval=2s CMD ["openpne", "health"]
ENTRYPOINT ["openpne"]
CMD ["serve"]
