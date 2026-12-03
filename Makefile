.PHONY: setup check test up down shell

export UID := $(shell id -u)
export GID := $(shell id -g)

DC = docker compose run --rm -T app

setup:
	docker compose build app
	$(DC) composer install
	git config core.hooksPath .githooks

check:
	$(DC) composer check

test:
	$(DC) vendor/bin/phpunit $(ARGS)

up:
	$(DC) php artisan migrate
	docker compose --profile scheduler up -d

down:
	docker compose --profile scheduler down

shell:
	docker compose run --rm app bash
