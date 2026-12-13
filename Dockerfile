# syntax=docker/dockerfile:1

# ---------------------------------------------------------------------------------------------
# Stage 1: compila os crates Rust (std only, sem dependências externas: build offline)
# ---------------------------------------------------------------------------------------------
FROM rust:1.85-slim AS rust-builder

WORKDIR /build
COPY rust/ledger_engine ./ledger_engine
COPY rust/edge_gateway ./edge_gateway

RUN cargo build --release --offline --manifest-path ledger_engine/Cargo.toml \
 && cargo build --release --offline --manifest-path edge_gateway/Cargo.toml \
 && strip ledger_engine/target/release/libledger_engine.so edge_gateway/target/release/edge_gateway

# ---------------------------------------------------------------------------------------------
# Stage 2: runtime FrankenPHP + supervisord (Laravel, edge gateway, filas e scheduler)
# ---------------------------------------------------------------------------------------------
FROM dunglas/frankenphp:php8.4 AS runtime

# bcmath: câmbio em aritmética decimal exata (ExchangeCurrencyService).
# ffi.enable=true: o worker HTTP (SAPI FrankenPHP, não CLI) também usa o motor Rust do ledger.
# hadolint ignore=DL3008
RUN apt-get update \
 && apt-get install -y --no-install-recommends supervisor curl unzip \
 && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions pdo_pgsql pcntl ffi redis zip bcmath \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'ffi.enable=true\n' > "$PHP_INI_DIR/conf.d/zz-ledger-ffi.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Dependências primeiro: a camada só é refeita quando composer.json/lock mudam.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY . .
COPY --from=rust-builder /build/ledger_engine/target/release/libledger_engine.so rust/ledger_engine/target/release/libledger_engine.so
COPY --from=rust-builder /build/edge_gateway/target/release/edge_gateway rust/edge_gateway/target/release/edge_gateway

RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
 && php artisan package:discover --ansi \
 && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy

# Só a borda Rust é publicada; o Laravel escuta apenas em 127.0.0.1:8000.
EXPOSE 8080

HEALTHCHECK --interval=15s --timeout=3s --start-period=30s --retries=3 \
    CMD ["curl", "-fsS", "http://127.0.0.1:8080/up"]

ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]
CMD ["supervisord", "-c", "/var/www/html/docker/supervisord.conf"]
