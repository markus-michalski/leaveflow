# LeaveFlow — unified command surface
# Same targets work locally (via Docker), inside the container, and in CI.
#
# Usage:
#   make help       — list all targets
#   make up         — start containers in background
#   make down       — stop containers
#   make install    — composer install inside the app container
#   make test       — run PHPUnit test suite
#   make stan       — run PHPStan static analysis
#   make cs         — run PHP-CS-Fixer (dry-run)
#   make cs-fix     — run PHP-CS-Fixer (apply fixes)
#   make deptrac    — check architecture boundaries
#   make audit      — composer audit against composer.lock
#   make smoke      — container, Twig, translation and mapping lint
#   make ci         — full CI pipeline locally (audit + stan + cs + test + deptrac + smoke)
#   make shell      — open a bash shell inside the app container
#
# Container detection: when run inside a container (/.dockerenv or /run/.containerenv),
# commands execute directly without docker compose. Host-only targets: build, up, down,
# restart, logs. Note: run make as the app user to avoid cache files owned by root.

SHELL := /bin/bash
DC    := docker compose

# Detect container context — works for Docker and Podman
IN_CONTAINER := $(shell [ -f /.dockerenv ] || [ -f /run/.containerenv ] && echo 1 || echo 0)
ifeq ($(IN_CONTAINER),1)
EXEC  :=
RUN   :=
else
EXEC  := $(DC) exec -u app app
RUN   := $(DC) run --rm -u app app
export USER_ID  ?= $(shell id -u)
export GROUP_ID ?= $(shell id -g)
endif

.DEFAULT_GOAL := help

.PHONY: help
help: ## Show this help
	@awk 'BEGIN {FS = ":.*##"; printf "\nUsage:\n  make \033[36m<target>\033[0m\n\nTargets:\n"} /^[a-zA-Z_-]+:.*?##/ { printf "  \033[36m%-15s\033[0m %s\n", $$1, $$2 }' $(MAKEFILE_LIST)

## -- Containers --------------------------------------------------------

.PHONY: build
build: ## Build the Docker images
	$(DC) build

.PHONY: up
up: ## Start containers in background
	$(DC) up -d --build

.PHONY: down
down: ## Stop and remove containers
	$(DC) down

.PHONY: restart
restart: down up ## Restart the stack

.PHONY: logs
logs: ## Tail application logs
	$(DC) logs -f app

.PHONY: shell
shell: ## Open a bash shell inside the app container
	$(EXEC) bash

## -- Dependencies -----------------------------------------------------

.PHONY: install
install: ## composer install inside the app container
	$(EXEC) composer install --prefer-dist --no-progress --no-interaction

.PHONY: update
update: ## composer update inside the app container
	$(EXEC) composer update --prefer-dist --no-progress --no-interaction

## -- Quality Gates ----------------------------------------------------

.PHONY: test
test: ## Run PHPUnit test suite
	$(EXEC) bin/phpunit

.PHONY: test-coverage
test-coverage: ## Run tests with Pcov coverage
	$(EXEC) bin/phpunit --coverage-text --coverage-clover=coverage.xml

.PHONY: stan
stan: ## Run PHPStan (Level 9)
	$(EXEC) vendor/bin/phpstan analyse --memory-limit=1G

.PHONY: cs
cs: ## PHP-CS-Fixer dry-run (no cache — matches CI)
	$(EXEC) vendor/bin/php-cs-fixer fix --dry-run --diff --using-cache=no

.PHONY: cs-fix
cs-fix: ## PHP-CS-Fixer apply fixes
	$(EXEC) vendor/bin/php-cs-fixer fix

.PHONY: deptrac
deptrac: ## Deptrac architecture check (fails on violations and uncovered dependencies)
	$(EXEC) vendor/bin/deptrac analyse --no-progress --report-uncovered --fail-on-uncovered

.PHONY: audit
audit: ## composer audit against the lock file
	$(EXEC) composer audit --locked

.PHONY: smoke
smoke: ## Smoke tests: container, Twig, translations, Doctrine mapping
	$(EXEC) bin/console lint:container
	@# The kernel refuses to boot without APP_SECRET; the prod lint needs no real one.
	$(EXEC) env APP_SECRET=lint-only bin/console lint:twig templates/ --env=prod
	$(EXEC) bin/console lint:translations
	$(EXEC) bin/console doctrine:schema:validate --skip-sync

.PHONY: ci
ci: audit stan cs test deptrac smoke ## Full CI pipeline (audit + stan + cs + test + deptrac + smoke)
	@echo "✓ CI pipeline passed"

.PHONY: install-hooks
install-hooks: ## Activate pre-commit hooks from .githooks/
	git config core.hooksPath .githooks
	@echo "✓ git hooks path set to .githooks/"

## -- Symfony ----------------------------------------------------------

.PHONY: console
console: ## Run a Symfony console command: make console CMD="about"
	$(EXEC) bin/console $(CMD)

.PHONY: cache-clear
cache-clear: ## Clear Symfony cache
	$(EXEC) bin/console cache:clear

.PHONY: tailwind
tailwind: ## Build Tailwind stylesheet once (dev)
	$(EXEC) bin/console tailwind:build

.PHONY: tailwind-watch
tailwind-watch: ## Run Tailwind in watch mode (keep open in a second terminal)
	$(EXEC) bin/console tailwind:build --watch

.PHONY: tw-watch
tw-watch: tailwind-watch ## Alias for tailwind-watch

.PHONY: db-reset
db-reset: ## Drop, create, migrate the database (DEV ONLY)
	$(EXEC) bin/console doctrine:database:drop --force --if-exists
	$(EXEC) bin/console doctrine:database:create
	$(EXEC) bin/console doctrine:migrations:migrate --no-interaction

.PHONY: fixtures
fixtures: ## Purge DB and (re)load the demo fixtures (DEV ONLY)
	$(EXEC) bin/console doctrine:fixtures:load --no-interaction
