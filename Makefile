.PHONY: help build-rust test-all lint-all release-check production-audit dev prod-up reconcile feature signed-curl load-test

EDGE_LISTEN ?= 127.0.0.1:8080
LARAVEL_UPSTREAM ?= 127.0.0.1:8000

help: ## Lista todos os comandos disponíveis
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-18s\033[0m %s\n", $$1, $$2}'

build-rust: ## Compila os crates Rust (ledger_engine FFI e edge_gateway) em modo release
	cargo build --release --manifest-path rust/ledger_engine/Cargo.toml
	cargo build --release --manifest-path rust/edge_gateway/Cargo.toml

lint-all: ## Roda Clippy (Rust), Pint, PHPStan nível 8 (Laravel + SDK PHP) e tsc do SDK TS (se instalado)
	cargo clippy --all-targets --manifest-path rust/ledger_engine/Cargo.toml -- -D warnings
	cargo clippy --all-targets --manifest-path rust/edge_gateway/Cargo.toml -- -D warnings
	./vendor/bin/pint --test
	./vendor/bin/phpstan analyse --memory-limit=512M
	@if [ -x sdk/typescript/node_modules/.bin/tsc ]; then echo "tsc --noEmit (sdk/typescript)"; cd sdk/typescript && ./node_modules/.bin/tsc --noEmit; \
	else echo "sdk/typescript: tsc não instalado (opcional: npm ci em sdk/typescript); checagem de tipos pulada"; fi

test-all: build-rust ## Executa a suíte completa (Rust unit/integration + PHPUnit + SDK TypeScript via node --test)
	cargo test --manifest-path rust/ledger_engine/Cargo.toml
	cargo test --manifest-path rust/edge_gateway/Cargo.toml
	php artisan test
	cd sdk/typescript && node --test 'test/*.test.ts'

release-check: ## Auditoria de release: lint-all, test-all, git sem .env/chaves/binários, sintaxe de compose, supervisord e OpenAPI
	@chmod +x scripts/release-check.sh
	./scripts/release-check.sh

production-audit: build-rust ## Gate de produção: Red Team + suíte, hot-wallet (100 concorrentes, p50/p95/p99, reconciliação) e caos no breaker
	@chmod +x scripts/production-audit.sh
	./scripts/production-audit.sh

dev: build-rust ## Sobe Laravel + Edge Gateway Rust + Queue Worker localmente com graceful shutdown
	@chmod +x scripts/dev.sh
	@EDGE_LISTEN=$(EDGE_LISTEN) LARAVEL_UPSTREAM=$(LARAVEL_UPSTREAM) ./scripts/dev.sh

load-test: build-rust ## Smoke de carga e caos contra a stack no ar (make dev): curl paralelo, borda, circuit breaker e reconciliação
	@chmod +x scripts/load-smoke.sh
	./scripts/load-smoke.sh

reconcile: ## Roda auditoria contábil e verificação da cadeia HMAC do Ledger
	php artisan finance:reconcile-wallets --sync

feature: ## Gera Request/DTO/Service/Resource/teste: make feature name=Order/CreateOrder
	@test -n "$(name)" || { echo "Uso: make feature name=Dominio/Acao"; exit 2; }
	php artisan make:domain-feature $(name)

signed-curl: ## Curl assinado (60s): make signed-curl method=POST path=/api/v1/transfers payload='{"to_user_id":2}' token=1|...
	@test -n "$(method)" -a -n "$(path)" || { echo "Uso: make signed-curl method=POST path=/api/v1/... [payload='{...}'] [token=...]"; exit 2; }
	@php artisan dev:signed-curl $(method) '$(path)' '$(payload)' $(if $(token),--token='$(token)')

prod-up: build-rust ## Inicia todos os processos via Supervisor (Produção)
	php artisan config:cache
	php artisan route:cache
	php artisan event:cache
	supervisord -c docker/supervisord.conf
