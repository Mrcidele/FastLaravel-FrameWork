//! edge_gateway — reverse proxy de borda na frente do Laravel, usando apenas `std`.
//!
//! Antes de acordar um worker PHP, a borda aplica: rate limit por IP e por credencial (429; local ou
//! compartilhado entre instâncias via Redis/RESP2 com `EDGE_REDIS_URL`),
//! formato do `Idempotency-Key` em `POST /api/v1/transfers` (422), bloqueio de duplicatas em voo
//! (409) e circuit breaker do upstream (503). Propaga W3C `traceparent` e toda resposta leva
//! `X-Request-Id` (UUIDv7), `X-Trace-Id` e `X-Edge-Latency-Us`. `GET /edge/metrics` (só loopback)
//! expõe os contadores no formato do Prometheus.

pub mod circuit_breaker;
pub mod config;
pub mod http;
pub mod idempotency;
pub mod metrics;
mod proxy;
pub mod rate_limit;
pub mod redis_store;
pub mod request_id;
pub mod tracing;

pub use config::Config;
pub use proxy::Gateway;
