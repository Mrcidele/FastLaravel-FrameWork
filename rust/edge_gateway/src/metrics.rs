//! Contadores da borda expostos em `GET /edge/metrics` (formato de texto do Prometheus 0.0.4).
//!
//! Tudo em memória e sem dependências: atômicos para os contadores fixos e um `BTreeMap` (status →
//! total) atrás de um `Mutex`, travado só para um incremento por resposta.

use crate::circuit_breaker::CircuitState;
use std::collections::BTreeMap;
use std::fmt::Write as _;
use std::net::IpAddr;
use std::sync::Mutex;
use std::sync::atomic::{AtomicU64, Ordering};

pub const CONTENT_TYPE: &str = "text/plain; version=0.0.4; charset=utf-8";

/// Motivo de uma falha do upstream, rótulo `kind` de `edge_upstream_errors_total`.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum UpstreamError {
    /// Conexão recusada ou sem resposta dentro de `EDGE_UPSTREAM_CONNECT_TIMEOUT_MS`.
    Connect,
    /// Falha ao enviar a requisição.
    Send,
    /// Cabeçalho da resposta não chegou dentro de `EDGE_UPSTREAM_TIMEOUT_MS`.
    Timeout,
    /// Resposta que não é HTTP/1.x válido.
    InvalidResponse,
    /// O upstream respondeu com status ≥ 500.
    Status5xx,
}

impl UpstreamError {
    const ALL: [Self; 5] = [Self::Connect, Self::Send, Self::Timeout, Self::InvalidResponse, Self::Status5xx];

    fn label(self) -> &'static str {
        match self {
            Self::Connect => "connect",
            Self::Send => "send",
            Self::Timeout => "timeout",
            Self::InvalidResponse => "invalid_response",
            Self::Status5xx => "status_5xx",
        }
    }
}

#[derive(Default)]
pub struct Metrics {
    responses: Mutex<BTreeMap<u16, u64>>,
    rate_limited: AtomicU64,
    upstream_errors: [AtomicU64; UpstreamError::ALL.len()],
}

impl Metrics {
    /// Uma resposta enviada ao cliente, gerada pela borda ou repassada do upstream.
    pub fn record_response(&self, status: u16) {
        *self.responses.lock().unwrap_or_else(|e| e.into_inner()).entry(status).or_insert(0) += 1;
    }

    pub fn record_rate_limited(&self) {
        self.rate_limited.fetch_add(1, Ordering::Relaxed);
    }

    pub fn record_upstream_error(&self, kind: UpstreamError) {
        self.upstream_errors[kind as usize].fetch_add(1, Ordering::Relaxed);
    }

    pub fn render(&self, breaker: CircuitState) -> String {
        let mut out = String::with_capacity(1024);
        out.push_str("# HELP edge_requests_total Respostas enviadas pela borda (geradas nela ou repassadas do upstream), por status HTTP.\n");
        out.push_str("# TYPE edge_requests_total counter\n");
        for (code, total) in self.responses.lock().unwrap_or_else(|e| e.into_inner()).iter() {
            let _ = writeln!(out, "edge_requests_total{{code=\"{code}\"}} {total}");
        }
        out.push_str("# HELP edge_rate_limited_total Requisições recusadas com 429 pelo token bucket (por IP ou por credencial).\n");
        out.push_str("# TYPE edge_rate_limited_total counter\n");
        let _ = writeln!(out, "edge_rate_limited_total {}", self.rate_limited.load(Ordering::Relaxed));
        out.push_str("# HELP edge_circuit_breaker_state Estado do circuit breaker do upstream: 0 = closed, 1 = open, 2 = half_open.\n");
        out.push_str("# TYPE edge_circuit_breaker_state gauge\n");
        let _ = writeln!(out, "edge_circuit_breaker_state {}", breaker_gauge(breaker));
        out.push_str("# HELP edge_upstream_errors_total Falhas do upstream que contam para o circuit breaker, por motivo.\n");
        out.push_str("# TYPE edge_upstream_errors_total counter\n");
        for kind in UpstreamError::ALL {
            let total = self.upstream_errors[kind as usize].load(Ordering::Relaxed);
            let _ = writeln!(out, "edge_upstream_errors_total{{kind=\"{}\"}} {total}", kind.label());
        }
        out
    }
}

fn breaker_gauge(state: CircuitState) -> u8 {
    match state {
        CircuitState::Closed => 0,
        CircuitState::Open { .. } => 1,
        CircuitState::HalfOpen { .. } => 2,
    }
}

/// Só a própria máquina lê as métricas. Decide pelo endereço TCP do par, nunca por cabeçalho
/// (`X-Forwarded-For` é do cliente). Aceita IPv4 mapeado em IPv6 (`::ffff:127.0.0.1`).
pub fn is_loopback_peer(ip: IpAddr) -> bool {
    match ip {
        IpAddr::V4(v4) => v4.is_loopback(),
        IpAddr::V6(v6) => v6.to_ipv4_mapped().map_or(v6.is_loopback(), |v4| v4.is_loopback()),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::Instant;

    #[test]
    fn renders_prometheus_text_with_every_family() {
        let metrics = Metrics::default();
        metrics.record_response(201);
        metrics.record_response(201);
        metrics.record_response(429);
        metrics.record_rate_limited();
        metrics.record_upstream_error(UpstreamError::Connect);
        metrics.record_upstream_error(UpstreamError::Status5xx);
        metrics.record_upstream_error(UpstreamError::Status5xx);

        let text = metrics.render(CircuitState::Closed);
        for line in [
            "# TYPE edge_requests_total counter",
            "edge_requests_total{code=\"201\"} 2",
            "edge_requests_total{code=\"429\"} 1",
            "# TYPE edge_rate_limited_total counter",
            "edge_rate_limited_total 1",
            "# TYPE edge_circuit_breaker_state gauge",
            "edge_circuit_breaker_state 0",
            "# TYPE edge_upstream_errors_total counter",
            "edge_upstream_errors_total{kind=\"connect\"} 1",
            "edge_upstream_errors_total{kind=\"send\"} 0",
            "edge_upstream_errors_total{kind=\"timeout\"} 0",
            "edge_upstream_errors_total{kind=\"invalid_response\"} 0",
            "edge_upstream_errors_total{kind=\"status_5xx\"} 2",
        ] {
            assert!(text.lines().any(|l| l == line), "falta {line:?} em:\n{text}");
        }
        assert!(text.ends_with('\n'));
    }

    #[test]
    fn maps_breaker_states_to_the_gauge() {
        let metrics = Metrics::default();
        let open = metrics.render(CircuitState::Open { until: Instant::now() });
        let half = metrics.render(CircuitState::HalfOpen { probe_in_flight: true });
        assert!(open.contains("\nedge_circuit_breaker_state 1\n"));
        assert!(half.contains("\nedge_circuit_breaker_state 2\n"));
    }

    #[test]
    fn only_loopback_peers_are_allowed() {
        for ip in ["127.0.0.1", "127.8.9.10", "::1", "::ffff:127.0.0.1"] {
            assert!(is_loopback_peer(ip.parse().unwrap()), "{ip}");
        }
        for ip in ["10.0.0.1", "192.0.2.2", "172.17.0.1", "0.0.0.0", "::", "::ffff:10.0.0.1", "fe80::1"] {
            assert!(!is_loopback_peer(ip.parse().unwrap()), "{ip}");
        }
    }
}
