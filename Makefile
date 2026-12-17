# Executables (local)
DOCKER_COMP = docker compose

# Docker containers
PHP_CONT = $(DOCKER_COMP) exec -w /srv/app/api php
CLI_CONT = $(DOCKER_COMP) exec -w /srv/app/cli php

# Executables
PHP      = $(PHP_CONT) php
COMPOSER = $(PHP_CONT) composer
NODE     = $(DOCKER_COMP) run --rm node

.DEFAULT_GOAL= help

.PHONY: help
help:
	@awk 'BEGIN {FS = ":.*##"; printf "Usage: make \033[36m<target>\033[0m\n"} /^[a-z\/\.A-Z0-9_-]+:.*?##/ { printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2 } /^##@/ { printf "\n\033[1m%s\033[0m\n", substr($$0, 5) } ' $(MAKEFILE_LIST)

##@ Docker
build: ## Builds the Docker images
	@$(DOCKER_COMP) build --pull --no-cache

up: ## Start the docker hub in detached mode (no logs)
	@$(DOCKER_COMP) up --detach

down: ## Stop the docker hub
	@$(DOCKER_COMP) down --remove-orphans

logs: ## Show live logs
	@$(DOCKER_COMP) logs --tail=0 --follow

php: ## Connect to the PHP container
	$(PHP_CONT) sh

##@ API (api/)
api-install: ## Install the API dependencies
	$(COMPOSER) install

api-migrate: ## Apply the database migrations
	$(PHP_CONT) php bin/console doctrine:migrations:migrate --no-interaction

api-migration: ## Generate a migration from the entity changes
	$(PHP_CONT) php bin/console doctrine:migrations:diff

api-fixtures: ## Load the demo fixtures
	$(PHP) bin/console doctrine:fixtures:load --no-interaction

api-quality: ## Run php-cs-fixer, PHPStan, igor-php and the container and YAML lints on the API
	$(COMPOSER) quality

api-test: ## Run the API tests
	$(COMPOSER) tests

api-test-mattermost: ## Run the messaging app loop against a throwaway Mattermost server
	$(DOCKER_COMP) --profile mattermost up -d mattermost
	$(DOCKER_COMP) exec -e MATTERMOST_TEST_URL=http://mattermost:8065 -w /srv/app/api php vendor/bin/phpunit --group mattermost; \
		status=$$?; $(DOCKER_COMP) --profile mattermost rm -sf mattermost; exit $$status

api-openapi: ## Dump frontend/openapi.json and cli/openapi.json, then regenerate the client types
	$(COMPOSER) openapi:dump
	@$(MAKE) --no-print-directory front-types

##@ CLI (cli/)
cli-install: ## Install the CLI dependencies
	$(CLI_CONT) composer install

cli-quality: ## Run php-cs-fixer and PHPStan on the CLI
	$(CLI_CONT) composer quality

cli-test: ## Run the CLI tests
	$(CLI_CONT) composer tests

##@ Frontend (frontend/, Vue SPA)
front-install: ## Install the frontend dependencies
	$(NODE) npm install

front-build: ## Build the SPA into api/public/
	$(NODE) npm run build

front-size: ## Check the built SPA against the initial bundle budget (after front-build)
	$(NODE) npm run size

front-test: ## Run the frontend tests
	$(NODE) npm test

front-types: ## Regenerate the API client types from frontend/openapi.json
	$(NODE) npm run api:types

front-quality: ## Typecheck and lint the frontend
	$(NODE) sh -c "npm run typecheck && npm run lint"

##@ All projects
quality: api-quality cli-quality front-quality ## Run every quality gate

test: api-test cli-test front-test ## Run every test suite

ci: quality test front-build front-size ## Run the full CI grid locally

# kept for muscle memory: the targets used to be unprefixed
install: api-install
fixtures: api-fixtures
