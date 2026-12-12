FROM dunglas/frankenphp:1.14.1-php8.6-alpine AS base

# persistent / runtime deps
RUN apk add --no-cache \
		acl \
		file \
		gettext \
	;

RUN set -eux; \
	install-php-extensions \
        curl \
        gd \
		intl \
		mbstring \
		opcache \
        pdo \
        pdo_pgsql \
        pdo_sqlite \
        simplexml \
        tidy \
		zip \
	;

COPY --link docker/frankenphp/conf.d/symfony.ini $PHP_INI_DIR/conf.d/
COPY --link docker/frankenphp/Caddyfile /etc/frankenphp/Caddyfile

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1

COPY --from=composer/composer:2-bin --link /composer /usr/bin/composer

WORKDIR /srv/app/api


# the development image: the repository is bind-mounted over /srv/app (compose.yaml)
FROM base AS dev

RUN apk add --no-cache git
RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"
ENV PATH="${PATH}:/root/.composer/vendor/bin"


# the web interface, built into api/public
FROM node:26-alpine AS frontend

# the heap Node derives from a small build container is about what vue-tsc uses: give it room
ENV NODE_OPTIONS=--max-old-space-size=2048

WORKDIR /srv/app/frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci

COPY translations /srv/app/translations
COPY frontend ./
# the release the browser reports (the build is where Vite reads it)
ARG ADA_VERSION=dev
ENV VITE_APP_RELEASE=${ADA_VERSION}
RUN mkdir -p /srv/app/api/public && npm run build


# the source maps of the web interface and the bundles whose debug ids they carry: never part of the
# image, exported by the release (`docker build --target sourcemaps --output type=local,dest=<dir>`)
FROM scratch AS sourcemaps
COPY --from=frontend /srv/app/frontend/dist-maps /


# the production image: the code and the built interface, no development dependency
FROM base AS prod

ARG ADA_VERSION=dev
ENV APP_ENV=prod \
    APP_DEBUG=0 \
    ADA_VERSION=${ADA_VERSION} \
    ADA_MEDIA_DIR=/srv/app/media

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY --link docker/frankenphp/conf.d/prod.ini $PHP_INI_DIR/conf.d/

COPY api/composer.json api/composer.lock api/symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist

COPY api ./
COPY skills /srv/app/skills
COPY translations /srv/app/translations
COPY --from=frontend /srv/app/api/public ./public

RUN set -eux; \
	composer dump-autoload --no-dev --classmap-authoritative; \
	mkdir -p var /srv/app/media

COPY --chmod=755 docker/frankenphp/docker-entrypoint.sh /usr/local/bin/ada-entrypoint

VOLUME /srv/app/api/var
VOLUME /srv/app/media

ENTRYPOINT ["ada-entrypoint"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
