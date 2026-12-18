# A named stage, so that Dependabot updates the composer image too.
FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer

FROM php:8.5.13-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618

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
