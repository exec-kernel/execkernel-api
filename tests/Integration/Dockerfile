# Public PHP CLI images provide PDO SQLite, DOM, mbstring and curl.
ARG PHP_VERSION=8.2
FROM composer:2 AS composer
FROM php:${PHP_VERSION}-cli-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends git unzip openssh-client && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
