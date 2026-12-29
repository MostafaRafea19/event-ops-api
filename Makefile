.PHONY: setup up down test test-mysql test-pgsql test-notifications lint demo

COMPOSE := docker compose
EXEC := $(COMPOSE) exec -T app
EXEC_NOTIFICATIONS := $(COMPOSE) exec -T notifications

setup:
	@test -f .env || cp .env.example .env
	@test -f services/notifications/.env || cp services/notifications/.env.example services/notifications/.env
	$(COMPOSE) build
	$(COMPOSE) up -d app nginx mysql postgres redis rabbitmq
	$(EXEC) composer install --no-interaction
	$(EXEC) php artisan key:generate --force
	$(EXEC) php artisan migrate --force
	$(EXEC) php artisan db:seed --force
	$(COMPOSE) run --rm --no-deps notifications composer install --no-interaction
	$(COMPOSE) run --rm notifications php artisan migrate --force
	$(COMPOSE) up -d

up:
	$(COMPOSE) up -d

down:
	$(COMPOSE) down

test: test-mysql test-pgsql test-notifications

test-mysql:
	$(EXEC) env DB_CONNECTION=mysql DB_HOST=mysql DB_PORT=3306 DB_DATABASE=event_ops_test DB_USERNAME=event_ops DB_PASSWORD=secret EXPECTED_DB_DRIVER=mysql php artisan tinker --execute='echo "Active DB driver: " . DB::getDriverName() . " (" . DB::selectOne("SELECT version() AS v")->v . ")\n";'
	$(EXEC) env DB_CONNECTION=mysql DB_HOST=mysql DB_PORT=3306 DB_DATABASE=event_ops_test DB_USERNAME=event_ops DB_PASSWORD=secret EXPECTED_DB_DRIVER=mysql vendor/bin/pest

test-pgsql:
	$(EXEC) env DB_CONNECTION=pgsql DB_HOST=postgres DB_PORT=5432 DB_DATABASE=event_ops_test DB_USERNAME=event_ops DB_PASSWORD=secret EXPECTED_DB_DRIVER=pgsql php artisan tinker --execute='echo "Active DB driver: " . DB::getDriverName() . " (" . DB::selectOne("SELECT version() AS v")->v . ")\n";'
	$(EXEC) env DB_CONNECTION=pgsql DB_HOST=postgres DB_PORT=5432 DB_DATABASE=event_ops_test DB_USERNAME=event_ops DB_PASSWORD=secret EXPECTED_DB_DRIVER=pgsql vendor/bin/pest

test-notifications:
	$(EXEC_NOTIFICATIONS) env DB_CONNECTION=mysql DB_HOST=mysql DB_PORT=3306 DB_DATABASE=notifications_test DB_USERNAME=notifications DB_PASSWORD=secret RABBITMQ_HOST=rabbitmq vendor/bin/pest

lint:
	$(EXEC) vendor/bin/pint --test
	$(EXEC) vendor/bin/phpstan analyse --memory-limit=512M
	$(EXEC_NOTIFICATIONS) vendor/bin/pint --test
	$(EXEC_NOTIFICATIONS) vendor/bin/phpstan analyse --memory-limit=512M

demo:
	$(EXEC) php artisan migrate:fresh --seed --force
