.PHONY: dev prod up start down restart restart-prod build rebuild rebuild-prod logs ps console migrate test sh firewall-fix prune status

# Development adds compose.override.yaml: bind mounts, debug pages and
# loopback-only ports.
COMPOSE_DEV = docker compose
# Production uses only compose.yaml: the baked image and public 80/443.
COMPOSE_PROD = docker compose -f compose.yaml

define wait_for_app
	@bin/fix-docker-firewall
	@echo "Waiting for http://localhost/healthz ..."
	@for i in $$(seq 1 90); do \
		if curl -sf http://localhost/healthz >/dev/null; then \
			echo "Application is up: http://localhost"; \
			break; \
		fi; \
		if [ $$i -eq 90 ]; then \
			echo "Timed out waiting for the app:"; $(1) ps; exit 1; \
		fi; \
		sleep 2; \
	done
endef

dev: ## Start the development stack (debug, bind mounts, loopback ports)
	APP_ENV=dev APP_DEBUG=1 $(COMPOSE_DEV) up -d
	$(call wait_for_app,$(COMPOSE_DEV))

prod: ## Start the production stack (compose.yaml only; requires APP_SECRET and a non-default POSTGRES_PASSWORD)
	APP_ENV=prod APP_DEBUG=0 $(COMPOSE_PROD) up -d --remove-orphans
	$(call wait_for_app,$(COMPOSE_PROD))

up: dev ## Alias for dev
start: dev ## Alias for dev

down: ## Stop the application (keeps volumes)
	docker compose down

restart: down dev ## Restart the development stack
restart-prod: down prod ## Restart the production stack

firewall-fix: ## Remove firewall rules left behind by retired Docker networks (also runs during `make dev` and `make prod`)
	@bin/fix-docker-firewall

build: ## Build the app image without starting (used by both stacks)
	$(COMPOSE_PROD) build app

rebuild: build dev ## Rebuild the image and restart the development stack
rebuild-prod: build prod ## Rebuild the image and restart the production stack

logs: ## Tail logs of all services (SVC=name to filter)
	docker compose logs -f $(SVC)

ps: ## Show container status
	docker compose ps

console: ## Run a console command inside the app container, e.g. make console CMD="doctrine:migrations:migrate"
	docker compose exec app php bin/console $(CMD)

migrate: ## Run pending Doctrine migrations inside the app container
	docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction

test: ## Reset the test DB, migrate it and run PHPUnit inside the app container
	docker compose exec app php bin/console doctrine:database:drop --force --env=test || true
	docker compose exec app php bin/console doctrine:database:create --env=test
	docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test
	docker compose exec -e APP_ENV=test app php bin/phpunit

sh: ## Open a shell inside the app container
	docker compose exec app sh

prune:
	docker container prune -f
	docker image prune -a -f
	docker network prune -f
	docker volume prune -f
	docker builder prune -f
	docker system prune -a -f

status:
	@docker ps -a --format 'table {{.ID}}\t{{.Image}}\t{{.RunningFor}}\t{{.Status}}\t{{.Names}}\t{{.State}}\t{{.Size}}\t{{.Mounts}}\t{{.Networks}}'
