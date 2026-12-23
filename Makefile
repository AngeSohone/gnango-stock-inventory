SERVICES := account catalog inventory marketing sales
# PHP is not needed on the machine: everything runs in the dev image (PHP 8.3 + the PostgreSQL driver),
# built once by `make dev-image`. Set PHP_RUN= to use a local PHP that has pdo_pgsql.
IMAGE   ?= gnango-php-dev
PHP_RUN ?= podman run --rm -v $(CURDIR):/app -w /app $(IMAGE)
COMPOSE ?= podman compose
# throw-away PostgreSQL for the integration tests
PG_NAME ?= gnango-php-test-pg

.DEFAULT_GOAL := help
.PHONY: help dev-image install test test-integration stan cs cs-fix check up up-observability down migrate worker $(addprefix run-,$(SERVICES))

help: ## List targets
	@grep -hE '^[a-zA-Z_%-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'

dev-image: ## Build the PHP dev image (once)
	podman build -t $(IMAGE) -f Containerfile.dev .

install: ## Install dependencies (composer.lock is committed)
	$(PHP_RUN) composer install --no-interaction

test: ## PHPUnit: unit, API and architecture tests (no database)
	$(PHP_RUN) vendor/bin/phpunit

test-integration: ## Real PostgreSQL: migrations, repository, outbox, row-level security
	-podman rm -f $(PG_NAME) >/dev/null 2>&1
	podman run -d --name $(PG_NAME) --network host -e POSTGRES_PASSWORD=postgres postgres:16-alpine >/dev/null
	@until podman exec $(PG_NAME) pg_isready -U postgres >/dev/null 2>&1; do sleep 1; done
	@# the image starts a temporary server for its init, restarts it, then serves: retry until the role is created
	@until podman exec $(PG_NAME) psql -U postgres -c "CREATE ROLE tester LOGIN NOSUPERUSER NOBYPASSRLS CREATEDB PASSWORD 'tester'" >/dev/null 2>&1; do sleep 1; done
	podman run --rm --network host -v $(CURDIR):/app -w /app -e TEST_DATABASE_URL=postgresql://tester:tester@127.0.0.1:5432/postgres $(IMAGE) vendor/bin/phpunit --group integration; \
	  status=$$?; podman rm -f $(PG_NAME) >/dev/null; exit $$status

stan: ## PHPStan level 8
	$(PHP_RUN) vendor/bin/phpstan analyse --memory-limit=512M

cs: ## Code style check (PER-CS + Symfony)
	$(PHP_RUN) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Fix the code style
	$(PHP_RUN) vendor/bin/php-cs-fixer fix

check: cs stan test ## What CI runs first

up: ## Start PostgreSQL, migrate and start the five services and their workers
	$(COMPOSE) up --build -d

up-observability: ## Same as up, plus Grafana (http://localhost:3000) receiving the traces, metrics and logs
	OTEL_EXPORTER_OTLP_ENDPOINT=http://lgtm:4318 $(COMPOSE) --profile observability up --build -d

down: ## Stop everything
	$(COMPOSE) --profile observability down

migrate: ## Apply a service's migrations: make migrate SERVICE=catalog DATABASE_URL=postgresql://...
	$(PHP_RUN) php bin/migrate.php $(SERVICE)

worker: ## Run a service's worker (outbox relay + consumer): make worker SERVICE=catalog DATABASE_URL=... EVENTS_DATABASE_URL=...
	$(PHP_RUN) php bin/worker.php $(SERVICE)

run-%: ## Run one service on http://localhost:8000 (in memory unless DATABASE_URL is set for catalog)
	podman run --rm -it -p 8000:8000 -v $(CURDIR):/app -w /app -e APP_ENV=dev -e APP_DEBUG=1 -e APP_SECRET=dev $(if $(DATABASE_URL),-e DATABASE_URL=$(DATABASE_URL)) $(IMAGE) php -S 0.0.0.0:8000 -t services/$*/public
