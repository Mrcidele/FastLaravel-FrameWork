//! edge_gateway — reverse proxy de borda na frente do Laravel, usando apenas `std`.
//!
//! Antes de acordar um worker PHP, a borda aplica: token bucket por IP e por credencial (429),
//! formato do `Idempotency-Key` em `POST /api/v1/transfers` (422) e bloqueio de duplicatas em voo
//! (409). Toda resposta leva `X-Request-Id` (UUIDv7) e `X-Edge-Latency-Us`.

pub mod config;
pub mod http;
pub mod idempotency;
mod proxy;
pub mod rate_limit;
pub mod request_id;

pub use config::Config;
pub use proxy::Gateway;
