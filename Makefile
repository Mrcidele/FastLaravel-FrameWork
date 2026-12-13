.PHONY: help build-rust test-all lint-all dev prod-up reconcile

EDGE_LISTEN ?= 127.0.0.1:8080
LARAVEL_UPSTREAM ?= 127.0.0.1:8000

help: ## Lista todos os comandos disponíveis
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-18s\033[0m %s\n", $$1, $$2}'

build-rust: ## Compila os crates Rust (ledger_engine FFI e edge_gateway) em modo release
	cargo build --release --manifest-path rust/ledger_engine/Cargo.toml
	cargo build --release --manifest-path rust/edge_gateway/Cargo.toml

lint-all: ## Roda Clippy (Rust), Pint e PHPStan nível 8 (Laravel)
	cargo clippy --all-targets --manifest-path rust/ledger_engine/Cargo.toml -- -D warnings
	cargo clippy --all-targets --manifest-path rust/edge_gateway/Cargo.toml -- -D warnings
	./vendor/bin/pint --test
	./vendor/bin/phpstan analyse --memory-limit=512M

test-all: build-rust ## Executa a suíte completa (Rust unit/integration + PHPUnit)
	cargo test --manifest-path rust/ledger_engine/Cargo.toml
	cargo test --manifest-path rust/edge_gateway/Cargo.toml
	php artisan test

dev: build-rust ## Sobe Laravel + Edge Gateway Rust + Queue Worker localmente com graceful shutdown
	@chmod +x scripts/dev.sh
	@EDGE_LISTEN=$(EDGE_LISTEN) LARAVEL_UPSTREAM=$(LARAVEL_UPSTREAM) ./scripts/dev.sh

reconcile: ## Roda auditoria contábil e verificação da cadeia HMAC do Ledger
	php artisan finance:reconcile-wallets --sync

prod-up: build-rust ## Inicia todos os processos via Supervisor (Produção)
	php artisan config:cache
	php artisan route:cache
	php artisan event:cache
	supervisord -c docker/supervisord.conf
