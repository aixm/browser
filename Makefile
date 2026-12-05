#!/usr/bin/make
# Makefile readme (en): <https://www.gnu.org/software/make/manual/html_node/index.html#SEC_Contents>
SHELL = /bin/sh

COM_COLOR   = \033[0;34m
OBJ_COLOR   = \033[0;36m
OK_COLOR    = \033[0;32m
ERROR_COLOR = \033[0;31m
WARN_COLOR  = \033[0;33m
NO_COLOR    = \033[m

docker_bin := $(shell command -v docker 2> /dev/null)

docker_compose_bin := $(docker_bin) compose

--------------------: ## --------------------

CONTAINER_NAME1 := aixm-server

--------------------: ## --------------------

.DEFAULT_GOAL := help

.PHONY: help release build pull up start migrate down ps logs

--------------------: ## --------------------

help: ## Show this help
	@awk 'BEGIN {FS = ":.*?## "} /^[a-zA-Z_-]+:.*?## / {printf "  \033[36m%-20s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

--------------------: ## --------------------


--------------------: ## ------------------------------
--------------------: ## *** RELEASE ***
--------------------: ## ------------------------------
release: ## Bump aixm-client/aixm-server version (patch by default, or `make release X.Y.Z`), commit and tag
	@VERSION="$(filter-out release,$(MAKECMDGOALS))"; \
	cd aixm-client && npm version "$${VERSION:-patch}" --no-git-tag-version --allow-same-version; \
	cd ..; \
	NEW_VERSION=$$(node -p "require('./aixm-client/package.json').version"); \
	cd aixm-server && composer config version "$$NEW_VERSION" && cd ..; \
	git add aixm-client/package.json aixm-client/package-lock.json aixm-server/composer.json; \
	git commit -m "v$$NEW_VERSION"; \
	git tag "v$$NEW_VERSION"; \
	echo "Tagged v$$NEW_VERSION — push with: git push origin main --tags"

%:
	@:

--------------------: ## ------------------------------
--------------------: ## *** DEPLOY ***
--------------------: ## ------------------------------
build: ## Build all images locally from source (no registry)
	$(docker_compose_bin) build

pull: ## Pull all images referenced by the root docker-compose.yml
	$(docker_compose_bin) pull

up: ## Create and start (foreground)
	$(docker_compose_bin) up

start: ## Start all containers (detached)
	$(docker_compose_bin) up -d

migrate: ## Run database migrations
	$(docker_bin) exec $(CONTAINER_NAME1) php artisan migrate --force

down: ## Stop and remove all containers
	$(docker_compose_bin) down

ps: ## Show container status
	$(docker_compose_bin) ps

logs: ## Tail logs for all containers
	$(docker_compose_bin) logs -f

--------------------: ## --------------------
--------------------: ## --------------------
--------------------: ## --------------------
