# A named stage, so that Dependabot updates the composer image too.
FROM composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS composer

FROM php:8.6.0-cli@sha256:9bc69093cdff73d2dcf12bc34f4c308b8496a27dc3e6a4d0c332877289c6bf13

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql pcntl \
    && pecl install redis-6.3.0 \
    && docker-php-ext-enable redis

# Exception traces must not carry argument values such as database passwords.
RUN echo 'zend.exception_ignore_args=On' > /usr/local/etc/php/conf.d/zz-exception-args.ini

COPY --from=composer /usr/bin/composer /usr/bin/composer

ENV COMPOSER_HOME=/tmp/composer
WORKDIR /app
