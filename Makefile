# Executables (local)
DOCKER_COMP = docker compose

# Docker containers
PHP_CONT = $(DOCKER_COMP) exec -w /srv/app/api php
CLI_CONT = $(DOCKER_COMP) exec -w /srv/app/cli php

# Executables
PHP      = $(PHP_CONT) php
COMPOSER = $(PHP_CONT) composer
NODE     = $(DOCKER_COMP) run --rm node

# the Playwright suite runs on a stack of its own (compose.e2e.yaml): another project, another database, no port
E2E_COMP = $(DOCKER_COMP) -p ada-e2e -f compose.yaml -f compose.e2e.yaml --profile e2e
E2E_PHP  = $(E2E_COMP) exec -T -w /srv/app/api php php
E2E_PW   = $(E2E_COMP) run --rm -T playwright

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
	$(PHP) bin/console doctrine:fixtures:load --no-interaction --group=demo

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

##@ End-to-end (e2e/, Playwright)
e2e-up: ## Build and start the isolated stack the Playwright suite runs on
	$(E2E_COMP) build php
	$(E2E_COMP) run --rm --no-deps -T php composer install --no-interaction --no-progress
	$(E2E_COMP) --profile build run --rm --no-deps -T node npm ci
	@$(MAKE) --no-print-directory e2e-build
	$(E2E_COMP) up --detach database mailer llm-mock php
	$(E2E_PHP) bin/console doctrine:migrations:migrate --no-interaction
	$(E2E_PHP) bin/console messenger:setup-transports --no-interaction
	$(E2E_COMP) up --detach worker-chat worker-scheduler
	$(E2E_PW) npm ci

# no vue-tsc here: front-quality typechecks, and it needs more memory than a small Docker machine has
e2e-build: ## Rebuild the SPA the e2e stack serves (after a change in frontend/)
	$(E2E_COMP) --profile build run --rm --no-deps -T node sh -c "npm run i18n && npx vite build"

e2e-reset: ## Load the e2e fixtures again and forget the rate limiters
	$(E2E_PHP) bin/console doctrine:fixtures:load --no-interaction --group=e2e
	$(E2E_PHP) bin/console cache:pool:clear cache.rate_limiter

e2e: e2e-reset ## Run the Playwright suite (args="tests/chat.spec.ts --project=desktop")
	$(E2E_PW) npx playwright test $(args)

e2e-update: e2e-reset ## Regenerate the reference screenshots (args= to narrow)
	$(E2E_PW) npx playwright test --project=visual-desktop --project=visual-mobile --update-snapshots $(args)

# on the development stack (stack=dev) the account is the demo one, or email= and password=
e2e-shot: ## Screenshot pages into e2e/shots: path=/profile/security[,/memory] [project=desktop|mobile] [theme=dark] [user=user|admin|empty|none] [click="text=New task"] [full=1] [stack=dev]
	$(if $(filter dev,$(stack)),$(DOCKER_COMP) --profile e2e run --rm -T -e SHOT_STACK=dev -e SHOT_EMAIL=$(email) -e SHOT_PASSWORD=$(password),$(E2E_COMP) run --rm -T) \
		-e 'SHOT_PATH=$(path)' -e SHOT_THEME=$(theme) -e SHOT_USER=$(user) -e 'SHOT_CLICK=$(click)' -e SHOT_FULL=$(full) \
		playwright sh -c "test -d node_modules/@playwright || npm ci --silent; npx playwright test --config=playwright.shot.config.ts --project=$(or $(project),desktop)"

e2e-quality: ## Typecheck and lint the e2e project
	$(E2E_PW) sh -c "npm run typecheck && npm run lint"

e2e-logs: ## Show the logs of the e2e stack
	$(E2E_COMP) logs --tail=200

e2e-down: ## Stop the e2e stack and drop its volumes
	$(E2E_COMP) --profile build down --volumes --remove-orphans

##@ All projects
quality: api-quality cli-quality front-quality ## Run every quality gate

test: api-test cli-test front-test ## Run every test suite

ci: quality test front-build front-size ## Run the full CI grid locally

# kept for muscle memory: the targets used to be unprefixed
install: api-install
fixtures: api-fixtures
