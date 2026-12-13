//! Configuração lida de variáveis de ambiente `EDGE_*`.

use crate::redis_store::RedisUrl;
use std::net::SocketAddr;
use std::time::Duration;

#[derive(Clone, Debug)]
pub struct Config {
    pub listen: SocketAddr,
    pub upstream: SocketAddr,
    /// Rajada máxima do token bucket (por IP e por token de acesso).
    pub rate_burst: u32,
    /// Reposição de tokens por segundo.
    pub rate_per_sec: f64,
    /// Janela do rate limit compartilhado (`EDGE_RATE_WINDOW_MS`); `None` = [`Config::effective_rate_window`].
    pub rate_window: Option<Duration>,
    /// Redis do rate limit compartilhado entre instâncias (`EDGE_REDIS_URL`); `None` = só memória local.
    pub redis_url: Option<RedisUrl>,
    /// Timeout de conexão, escrita e leitura de cada operação no Redis.
    pub redis_timeout: Duration,
    /// Tempo em memória local após uma falha do Redis, antes de testá-lo de novo.
    pub redis_retry: Duration,
    pub max_connections: usize,
    pub max_body_bytes: usize,
    pub inflight_capacity: usize,
    pub client_timeout: Duration,
    pub upstream_connect_timeout: Duration,
    pub upstream_timeout: Duration,
    /// Circuit breaker: falhas consecutivas que abrem o circuito.
    pub breaker_failure_threshold: u32,
    /// Circuit breaker: taxa de falhas (0–1] na janela acima da qual o circuito abre.
    pub breaker_failure_rate: f64,
    pub breaker_window: Duration,
    /// Volume mínimo na janela para a taxa valer.
    pub breaker_min_requests: u32,
    pub breaker_open_for: Duration,
}

impl Default for Config {
    fn default() -> Self {
        Self {
            listen: SocketAddr::from(([127, 0, 0, 1], 8080)),
            upstream: SocketAddr::from(([127, 0, 0, 1], 8000)),
            rate_burst: 100,
            rate_per_sec: 50.0,
            rate_window: None,
            redis_url: None,
            redis_timeout: Duration::from_millis(50),
            redis_retry: Duration::from_secs(1),
            max_connections: 1024,
            max_body_bytes: 1024 * 1024,
            inflight_capacity: 10_000,
            client_timeout: Duration::from_secs(10),
            upstream_connect_timeout: Duration::from_secs(2),
            upstream_timeout: Duration::from_secs(30),
            breaker_failure_threshold: 5,
            breaker_failure_rate: 0.5,
            breaker_window: Duration::from_secs(10),
            breaker_min_requests: 10,
            breaker_open_for: Duration::from_secs(15),
        }
    }
}

impl Config {
    pub fn from_env() -> Result<Self, String> {
        Self::from_lookup(|name| std::env::var(name).ok())
    }

    pub fn from_lookup(get: impl Fn(&str) -> Option<String>) -> Result<Self, String> {
        let d = Self::default();
        let config = Self {
            listen: parse(&get, "EDGE_LISTEN", d.listen)?,
            upstream: parse(&get, "EDGE_UPSTREAM", d.upstream)?,
            rate_burst: parse(&get, "EDGE_RATE_BURST", d.rate_burst)?,
            rate_per_sec: parse(&get, "EDGE_RATE_PER_SEC", d.rate_per_sec)?,
            rate_window: match get("EDGE_RATE_WINDOW_MS") {
                None => None,
                Some(_) => Some(millis(&get, "EDGE_RATE_WINDOW_MS", Duration::ZERO)?),
            },
            redis_url: match get("EDGE_REDIS_URL") {
                Some(raw) if !raw.trim().is_empty() => {
                    Some(raw.trim().parse().map_err(|error| format!("EDGE_REDIS_URL inválido: {error}"))?)
                }
                _ => None,
            },
            redis_timeout: millis(&get, "EDGE_REDIS_TIMEOUT_MS", d.redis_timeout)?,
            redis_retry: millis(&get, "EDGE_REDIS_RETRY_MS", d.redis_retry)?,
            max_connections: parse(&get, "EDGE_MAX_CONNECTIONS", d.max_connections)?,
            max_body_bytes: parse(&get, "EDGE_MAX_BODY_BYTES", d.max_body_bytes)?,
            inflight_capacity: parse(&get, "EDGE_INFLIGHT_CAPACITY", d.inflight_capacity)?,
            client_timeout: millis(&get, "EDGE_CLIENT_TIMEOUT_MS", d.client_timeout)?,
            upstream_connect_timeout: millis(&get, "EDGE_UPSTREAM_CONNECT_TIMEOUT_MS", d.upstream_connect_timeout)?,
            upstream_timeout: millis(&get, "EDGE_UPSTREAM_TIMEOUT_MS", d.upstream_timeout)?,
            breaker_failure_threshold: parse(&get, "EDGE_CB_FAILURE_THRESHOLD", d.breaker_failure_threshold)?,
            breaker_failure_rate: parse(&get, "EDGE_CB_FAILURE_RATE", d.breaker_failure_rate)?,
            breaker_window: millis(&get, "EDGE_CB_WINDOW_MS", d.breaker_window)?,
            breaker_min_requests: parse(&get, "EDGE_CB_MIN_REQUESTS", d.breaker_min_requests)?,
            breaker_open_for: millis(&get, "EDGE_CB_OPEN_MS", d.breaker_open_for)?,
        };
        config.validate()?;
        Ok(config)
    }

    /// Janela do rate limit compartilhado: a configurada ou o tempo de reposição do bucket inteiro
    /// (`burst / rate_per_sec`, mínimo 1 s), que mantém a mesma vazão sustentada do modo local.
    pub fn effective_rate_window(&self) -> Duration {
        self.rate_window.unwrap_or_else(|| {
            let seconds = f64::from(self.rate_burst) / self.rate_per_sec;
            Duration::try_from_secs_f64(seconds).unwrap_or(Duration::from_secs(1)).max(Duration::from_secs(1))
        })
    }

    pub fn validate(&self) -> Result<(), String> {
        if self.rate_burst == 0 {
            return Err("EDGE_RATE_BURST deve ser >= 1".into());
        }
        if !(self.rate_per_sec.is_finite() && self.rate_per_sec > 0.0) {
            return Err("EDGE_RATE_PER_SEC deve ser > 0".into());
        }
        if self.max_connections == 0 || self.inflight_capacity == 0 {
            return Err("EDGE_MAX_CONNECTIONS e EDGE_INFLIGHT_CAPACITY devem ser >= 1".into());
        }
        if self.breaker_failure_threshold == 0 || self.breaker_min_requests == 0 {
            return Err("EDGE_CB_FAILURE_THRESHOLD e EDGE_CB_MIN_REQUESTS devem ser >= 1".into());
        }
        if !(self.breaker_failure_rate > 0.0 && self.breaker_failure_rate <= 1.0) {
            return Err("EDGE_CB_FAILURE_RATE deve estar em (0, 1]".into());
        }
        for (name, value) in [
            ("EDGE_CLIENT_TIMEOUT_MS", self.client_timeout),
            ("EDGE_UPSTREAM_CONNECT_TIMEOUT_MS", self.upstream_connect_timeout),
            ("EDGE_UPSTREAM_TIMEOUT_MS", self.upstream_timeout),
            ("EDGE_CB_WINDOW_MS", self.breaker_window),
            ("EDGE_CB_OPEN_MS", self.breaker_open_for),
            ("EDGE_RATE_WINDOW_MS", self.rate_window.unwrap_or(Duration::MAX)),
            ("EDGE_REDIS_TIMEOUT_MS", self.redis_timeout),
            ("EDGE_REDIS_RETRY_MS", self.redis_retry),
        ] {
            if value.is_zero() {
                return Err(format!("{name} deve ser > 0"));
            }
        }
        Ok(())
    }
}

fn parse<T: std::str::FromStr>(get: &impl Fn(&str) -> Option<String>, name: &str, default: T) -> Result<T, String> {
    match get(name) {
        None => Ok(default),
        Some(raw) => raw.trim().parse().map_err(|_| format!("{name} inválido: {raw:?}")),
    }
}

fn millis(get: &impl Fn(&str) -> Option<String>, name: &str, default: Duration) -> Result<Duration, String> {
    parse(get, name, u64::try_from(default.as_millis()).unwrap_or(u64::MAX)).map(Duration::from_millis)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn reads_overrides_and_rejects_invalid_values() {
        let config = Config::from_lookup(|name| match name {
            "EDGE_LISTEN" => Some("0.0.0.0:9000".into()),
            "EDGE_RATE_BURST" => Some("5".into()),
            "EDGE_UPSTREAM_TIMEOUT_MS" => Some("1500".into()),
            _ => None,
        })
        .unwrap();
        assert_eq!(config.listen, "0.0.0.0:9000".parse().unwrap());
        assert_eq!(config.rate_burst, 5);
        assert_eq!(config.upstream_timeout, Duration::from_millis(1500));
        assert_eq!(config.upstream, Config::default().upstream);

        assert!(Config::from_lookup(|n| (n == "EDGE_RATE_BURST").then(|| "0".into())).is_err());
        assert!(Config::from_lookup(|n| (n == "EDGE_RATE_PER_SEC").then(|| "NaN".into())).is_err());
        assert!(Config::from_lookup(|n| (n == "EDGE_UPSTREAM").then(|| "localhost".into())).is_err());
        assert!(Config::from_lookup(|n| (n == "EDGE_CB_FAILURE_RATE").then(|| "1.5".into())).is_err());
        assert!(Config::from_lookup(|n| (n == "EDGE_CB_FAILURE_THRESHOLD").then(|| "0".into())).is_err());
        assert_eq!(Config::default().breaker_open_for, Duration::from_secs(15));
    }

    #[test]
    fn redis_settings_are_optional_and_validated() {
        let d = Config::default();
        assert!(d.redis_url.is_none());
        assert_eq!((d.redis_timeout, d.redis_retry), (Duration::from_millis(50), Duration::from_secs(1)));
        // 100 / 50 por segundo = 2 s; nunca abaixo de 1 s.
        assert_eq!(d.effective_rate_window(), Duration::from_secs(2));
        let fast = Config { rate_burst: 10, rate_per_sec: 1_000.0, ..Config::default() };
        assert_eq!(fast.effective_rate_window(), Duration::from_secs(1));

        let config = Config::from_lookup(|name| match name {
            "EDGE_REDIS_URL" => Some(" redis://:s3cret@redis:6380/2 ".into()),
            "EDGE_REDIS_TIMEOUT_MS" => Some("20".into()),
            "EDGE_RATE_WINDOW_MS" => Some("500".into()),
            _ => None,
        })
        .unwrap();
        let url = config.redis_url.as_ref().unwrap();
        assert_eq!((url.host.as_str(), url.port, url.db), ("redis", 6380, 2));
        assert!(!format!("{config:?}").contains("s3cret"), "a senha não aparece no Debug da config");
        assert_eq!(config.redis_timeout, Duration::from_millis(20));
        assert_eq!(config.effective_rate_window(), Duration::from_millis(500));

        assert!(Config::from_lookup(|n| (n == "EDGE_REDIS_URL").then(|| "  ".into())).unwrap().redis_url.is_none());
        assert!(Config::from_lookup(|n| (n == "EDGE_REDIS_URL").then(|| "http://redis".into())).is_err());
        assert!(Config::from_lookup(|n| (n == "EDGE_REDIS_TIMEOUT_MS").then(|| "0".into())).is_err());
        assert!(Config::from_lookup(|n| (n == "EDGE_REDIS_RETRY_MS").then(|| "0".into())).is_err());
        assert!(Config::from_lookup(|n| (n == "EDGE_RATE_WINDOW_MS").then(|| "0".into())).is_err());
    }
}
