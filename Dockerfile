# Named stages (not COPY --from=image) so dependabot's docker ecosystem, which only reads FROM
# lines, keeps these pins updated too. The digest is what is fetched; the tag says its version.
FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer
FROM mlocati/php-extension-installer:2.13.4@sha256:584fcc217b94a10187367552f6571cd8680ee4bf22bd752f1087a7d55e35e7de AS extension-installer

FROM php:8.5.14-fpm-bookworm@sha256:7ee47e005c25ffcc7df2d82b3fd6f9f49dd37abadfda293d6550d5a654f45330

# git + unzip let `composer install` fall back to a git source checkout (and extract dist
# archives) when GitHub's dist zipballs are temporarily unavailable (504). The slim php-fpm
# base ships neither, so without them a flaky dist download aborts the entrypoint install and
# the container exits before php-fpm starts.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

# Use install-php-extensions to install Laravel-required extensions. exif is load-bearing for
# thumbnails: intervention/image reads EXIF Orientation only when exif_read_data exists, and
# silently skips auto-rotation otherwise (phone photos would render sideways). curl is
# load-bearing for outbound safety: without it Guzzle falls back to the PHP stream handler,
# where SafeHttpFetcher's CURLOPT_* connection pinning silently does nothing. The base image
# happens to ship curl, but naming it here keeps that from being a base-image accident.
COPY --from=extension-installer /usr/bin/install-php-extensions /usr/local/bin/
# pcntl is what makes a queue worker's job timeout real: without it the worker never arms the alarm
# it would interrupt a long send with, and WebPushNudge::$timeout is a number nothing enforces.
RUN install-php-extensions intl bcmath gmp zip curl exif gd pdo_mysql pdo_sqlite opcache pcntl

# composer
COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# Drop the default www pool; the compose file runs the whole container as the bind-mount
# uid, so the replacement pool sets no user/group (a non-root master cannot setuid anyway).
# The official php:*-fpm image inlines a [www] pool inside docker.conf, so it must be removed too.
RUN rm -f /usr/local/etc/php-fpm.d/www.conf \
          /usr/local/etc/php-fpm.d/www.conf.default \
          /usr/local/etc/php-fpm.d/docker.conf \
          /usr/local/etc/php-fpm.d/zz-docker.conf

WORKDIR /var/www/html

COPY docker/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY docker/php-fpm-pool.conf /usr/local/etc/php-fpm.d/app.conf
COPY docker/php-upload.ini /usr/local/etc/php/conf.d/openpne-upload.ini

COPY docker/entrypoint.sh /usr/local/bin/openpne-entrypoint
RUN chmod 0755 /usr/local/bin/openpne-entrypoint

EXPOSE 9000

ENTRYPOINT ["openpne-entrypoint"]
CMD ["php-fpm"]
