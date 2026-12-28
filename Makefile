.PHONY: setup up down test test-mysql test-pgsql lint demo

COMPOSE := docker compose
EXEC := $(COMPOSE) exec -T app

setup:
	@test -f .env || cp .env.example .env
	$(COMPOSE) up -d --build
	$(EXEC) composer install --no-interaction
	$(EXEC) php artisan key:generate --force
	$(EXEC) php artisan migrate --force
	$(EXEC) php artisan db:seed --force

up:
	$(COMPOSE) up -d

down:
	$(COMPOSE) down

test: test-mysql test-pgsql

test-mysql:
	$(EXEC) env DB_CONNECTION=mysql DB_HOST=mysql DB_PORT=3306 DB_DATABASE=event_ops_test DB_USERNAME=event_ops DB_PASSWORD=secret EXPECTED_DB_DRIVER=mysql php artisan tinker --execute='echo "Active DB driver: " . DB::getDriverName() . " (" . DB::selectOne("SELECT version() AS v")->v . ")\n";'
	$(EXEC) env DB_CONNECTION=mysql DB_HOST=mysql DB_PORT=3306 DB_DATABASE=event_ops_test DB_USERNAME=event_ops DB_PASSWORD=secret EXPECTED_DB_DRIVER=mysql vendor/bin/pest

test-pgsql:
	$(EXEC) env DB_CONNECTION=pgsql DB_HOST=postgres DB_PORT=5432 DB_DATABASE=event_ops_test DB_USERNAME=event_ops DB_PASSWORD=secret EXPECTED_DB_DRIVER=pgsql php artisan tinker --execute='echo "Active DB driver: " . DB::getDriverName() . " (" . DB::selectOne("SELECT version() AS v")->v . ")\n";'
	$(EXEC) env DB_CONNECTION=pgsql DB_HOST=postgres DB_PORT=5432 DB_DATABASE=event_ops_test DB_USERNAME=event_ops DB_PASSWORD=secret EXPECTED_DB_DRIVER=pgsql vendor/bin/pest

lint:
	$(EXEC) vendor/bin/pint --test
	$(EXEC) vendor/bin/phpstan analyse --memory-limit=512M

demo:
	$(EXEC) php artisan migrate:fresh --seed --force
