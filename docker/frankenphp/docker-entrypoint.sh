#!/bin/sh
set -e

# Only the web server prepares the installation: the workers share its var/ volume and start once
# it is healthy, so the container is compiled and the schema migrated exactly once per start.
if [ "${1#-}" != "$1" ] || [ "$1" = 'frankenphp' ]; then
	# cache:clear boots the container left by the previous version, which may name classes this one no longer has
	rm -rf "var/cache/${APP_ENV:-prod}"
	php bin/console cache:clear --no-interaction
	php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
	php bin/console messenger:setup-transports --no-interaction
	# prints the address of the first account while there is none; never keeps the server from starting
	php bin/console ada:setup:token --no-interaction || true
fi

exec docker-php-entrypoint "$@"
