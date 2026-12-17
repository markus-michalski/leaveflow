#!/bin/sh
set -e

# When running as the app user with mounted project sources (dev mode),
# Symfony needs cache/log dirs writable. Create them if missing.
if [ "$APP_ENV" != "prod" ] && [ "$1" = "frankenphp" ]; then
	if [ -f composer.json ]; then
		# Ensure vendor is installed in dev (helpful after a fresh checkout)
		if [ ! -d vendor ] || [ ! -f vendor/autoload.php ]; then
			composer install --prefer-dist --no-progress --no-interaction
		fi

		# Standard Symfony cache/log layout
		mkdir -p var/cache var/log var/share

		# Build Tailwind stylesheet on first boot so templates render
		# correctly without a manual `make tailwind` step. Safe to
		# re-run; symfonycasts/tailwind-bundle caches intermediate
		# state in var/tailwind. Skipped when compiled assets exist
		# (stage image): Asset Mapper serves those and ignores a fresh
		# Tailwind build anyway.
		if [ -f bin/console ] && [ ! -f public/assets/manifest.json ]; then
			php bin/console tailwind:build || true
		fi
	fi
fi

# Boot the kernel once before the web server starts, so a missing APP_SECRET
# stops the container right away (AppSecretGuard) instead of failing every
# request. This covers the prod image and the stage image, which runs with
# APP_ENV=dev but does not contain .env.dev. The bind-mounted dev stack has
# .env.dev and skips the check: a broken working tree must show the Symfony
# error page instead of restarting the container. Console commands, such as
# the workers, boot the kernel themselves and fail the same way.
if [ "$1" = "frankenphp" ] && [ ! -f .env.dev ]; then
	php bin/console list --raw > /dev/null
fi

exec "$@"
