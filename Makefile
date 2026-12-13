# kurrentdb-php — developer harness shortcuts.
# The docker-compose stack is kurrentdb (insecure mode) + php (8.4, composer).
# Run `make up` once before any container-exec target in a fresh session.

COMPOSER := docker compose exec -T php composer

.DEFAULT_GOAL := help

.PHONY: help up install test down reset wipe lock validate tap tap-test render

help:
	@echo "──────────────────────────────────────────────────────────"
	@echo " 🐘 kurrentdb-php · developer harness"
	@echo "──────────────────────────────────────────────────────────"
	@echo "  🚀 make up        build + start the kurrentdb & php containers"
	@echo "  📦 make install   composer install inside the php container"
	@echo "  🧪 make test      run the acceptance suite against the real server"
	@echo "  ─── wire debugging (see .opencode/skills/wire-debug) ───"
	@echo "  🕵️ make tap       start the wire-tap (netdump) on the compose network"
	@echo "  📡 make tap-test  run the suite through the wire-tap"
	@echo "  📜 make render    render captured raw HTTP/2 frames with h2dump"
	@echo "  ─── housekeeping ───"
	@echo "  🧹 make down      stop the stack (data persists! see reset)"
	@echo "  🔁 make reset     stop + wipe all volumes + fresh empty database"
	@echo "  🧽 make wipe      delete every stream, keep the stack running"
	@echo "  🔒 make lock      refresh composer.lock content-hash after composer.json edits"
	@echo "  ✅ make validate  validate composer.json"
	@echo "  🚀 make quickstart  run the append/read/subscribe/close demo (examples/)"
	@echo "  🔍 make stan        PHPStan level max (contracts + client + examples)"
	@echo "  🏛️ make rector      Rector dry-run validator (any diff = a finding)"
	@echo "──────────────────────────────────────────────────────────"

up:
	docker compose up -d --build

install:
	$(COMPOSER) install

test:
	docker compose exec -T php vendor/bin/phpunit

## quickstart: run the v1.0 DoD demo (append / read / subscribe / close)
quickstart:
	docker compose exec -T php php examples/quickstart.php

## stan: PHPStan level max over contracts + client + examples (Generated excluded)
stan:
	docker compose exec -T php vendor/bin/phpstan analyse --no-progress

## rector: Rector dry-run — the architecture validator (any diff = a finding)
rector:
	docker compose exec -T php vendor/bin/rector process --dry-run --no-progress-bar

## rector-fix: apply Rector's rules for real (follow with make test + make stan)
rector-fix:
	docker compose exec -T php vendor/bin/rector process --no-progress-bar

down:
	docker compose down

## reset: full data wipe. down alone keeps data because the kurrentdb image
## declares anonymous volumes (/var/lib/kurrentdb) that compose reuses.
reset:
	docker compose down -v
	docker compose up -d

## wipe: remove every user stream without tearing down the stack. Recreates
## only the kurrentdb container with a fresh anonymous data volume
## (--renew-anon-volumes, else compose reuses the old one and nothing is
## wiped). System $-streams from --run-projections=All regenerate instantly;
## user streams are gone.
wipe:
	docker compose up -d --force-recreate --renew-anon-volumes kurrentdb
	@ok=0; for i in $$(seq 1 60); do \
		[ "$$(curl -s -o /dev/null -w "%{http_code}" http://localhost:2113/health/live 2>/dev/null)" = "204" ] && ok=1 && break; sleep 1; done; \
	[ "$$ok" = "1" ] || (echo "kurrentdb did not become healthy on localhost:2113 within 60s" && exit 1)
	@echo "kurrentdb recreated with an empty database"

lock:
	$(COMPOSER) update --lock

validate:
	$(COMPOSER) validate --no-check-publish

## tap: netdump listens on :2114 inside the compose network, forwards to
## kurrentdb:2113, mirrors both directions into spike/dump/*.bin.
tap:
	@net=$$(docker compose ps -q kurrentdb | xargs docker inspect -f '{{range $$k,$$_ := .NetworkSettings.Networks}}{{$$k}}{{end}}'); \
	docker rm -f netdump >/dev/null 2>&1; \
	docker run -d --name netdump --network $$net \
	  -v "$$PWD/spike/dump":/dump -v "$$PWD/spike/netdump":/app \
	  golang@sha256:1ae0735f00daffa3aaf1363a5184c0d2dc55c78e3db4ec70241cdac97bf84b59 /app/netdump

tap-test: tap
	docker compose exec -T -e KURRENTDB_URI=kurrentdb://netdump:2114?Tls=false php vendor/bin/phpunit

render:
	python3 spike/dump/h2dump.py spike/dump/client2server-conn*.bin
	@echo "-- response side:"
	python3 spike/dump/h2dump.py spike/dump/server2client-conn*.bin
