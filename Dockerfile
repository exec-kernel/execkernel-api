# syntax=docker/dockerfile:1
# Pinned base images; update digests explicitly after security review.
# Empty default context; local builds may replace it with a locked package archive.
FROM scratch AS core_dist
COPY deploy/core-dist-default.txt /README

FROM composer:2@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac AS composer-bin
FROM php:8.3-fpm-bookworm@sha256:ad13a726ec26a35fef5a1a0e0002ebf37dae4f2a9c51f9744ebc046581e1f7c3 AS dependencies
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
COPY src ./src
# The normal build uses composer_auth. A verified local git archive can seed
# the private package's Composer dist cache without accessing credentials.
RUN --mount=type=secret,id=composer_auth \
    --mount=type=bind,from=core_dist,target=/tmp/core-dist,ro \
    set -eu; export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/composer COMPOSER_CACHE_DIR=/tmp/composer-cache; \
    if [ -f /run/secrets/composer_auth ]; then export COMPOSER_AUTH="$(cat /run/secrets/composer_auth)"; fi; \
    if [ -f /tmp/core-dist/core.zip ]; then \
      key="$(php -r '$d=json_decode(file_get_contents("composer.lock"),true,512,JSON_THROW_ON_ERROR); foreach($d["packages"] as $p){if($p["name"]==="execkernel/execkernel"){echo sha1($p["dist"]["url"]); exit(0);}} exit(1);')"; \
      mkdir -p "$COMPOSER_CACHE_DIR/files/execkernel/execkernel"; \
      cp /tmp/core-dist/core.zip "$COMPOSER_CACHE_DIR/files/execkernel/execkernel/$key.zip"; \
    fi; \
    test -f /run/secrets/composer_auth || test -f /tmp/core-dist/core.zip; \
    composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts --no-plugins --optimize-autoloader; \
    composer check-platform-reqs --no-dev; \
    rm -rf /tmp/composer /tmp/composer-cache

FROM php:8.3-fpm-bookworm@sha256:ad13a726ec26a35fef5a1a0e0002ebf37dae4f2a9c51f9744ebc046581e1f7c3 AS api
WORKDIR /app
RUN mkdir -p /var/lib/execkernel && chown www-data:www-data /var/lib/execkernel && chmod 0700 /var/lib/execkernel
COPY --from=dependencies /app/vendor ./vendor
COPY LICENSE THIRD_PARTY_NOTICES.md ./
COPY licenses ./licenses
COPY src ./src
COPY database ./database
COPY resources/graphs/*.json ./resources/graphs/
COPY deploy/preflight.php deploy/runtime.php ./deploy/
COPY deploy/php/zz-execkernel.conf /usr/local/etc/php-fpm.d/zz-execkernel.conf
COPY deploy/php/execkernel.ini /usr/local/etc/php/conf.d/execkernel.ini
COPY deploy/php/start.sh /usr/local/bin/execkernel-start
USER www-data
EXPOSE 9000
ENTRYPOINT ["/usr/local/bin/execkernel-start"]
CMD ["php-fpm", "-F"]

FROM nginx:1.29-alpine@sha256:5616878291a2eed594aee8db4dade5878cf7edcb475e59193904b198d9b830de AS web
COPY deploy/nginx/nginx.conf /etc/nginx/nginx.conf
COPY deploy/nginx/security-headers.conf /etc/nginx/execkernel-security-headers.conf
COPY deploy/nginx/demo-enabled.conf /etc/nginx/execkernel-demo-enabled.conf
COPY --chmod=0755 deploy/nginx/start.sh /usr/local/bin/execkernel-web-start
COPY deploy/demo/ /usr/share/nginx/html/
COPY LICENSE /usr/share/licenses/execkernel-api/LICENSE
USER nginx
EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/execkernel-web-start"]
CMD ["nginx", "-g", "daemon off;"]
