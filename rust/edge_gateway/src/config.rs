//! Configuração lida de variáveis de ambiente `EDGE_*`.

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
    pub max_connections: usize,
    pub max_body_bytes: usize,
    pub inflight_capacity: usize,
    pub client_timeout: Duration,
    pub upstream_connect_timeout: Duration,
    pub upstream_timeout: Duration,
}

impl Default for Config {
    fn default() -> Self {
        Self {
            listen: SocketAddr::from(([127, 0, 0, 1], 8080)),
            upstream: SocketAddr::from(([127, 0, 0, 1], 8000)),
            rate_burst: 100,
            rate_per_sec: 50.0,
            max_connections: 1024,
            max_body_bytes: 1024 * 1024,
            inflight_capacity: 10_000,
            client_timeout: Duration::from_secs(10),
            upstream_connect_timeout: Duration::from_secs(2),
            upstream_timeout: Duration::from_secs(30),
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
            max_connections: parse(&get, "EDGE_MAX_CONNECTIONS", d.max_connections)?,
            max_body_bytes: parse(&get, "EDGE_MAX_BODY_BYTES", d.max_body_bytes)?,
            inflight_capacity: parse(&get, "EDGE_INFLIGHT_CAPACITY", d.inflight_capacity)?,
            client_timeout: millis(&get, "EDGE_CLIENT_TIMEOUT_MS", d.client_timeout)?,
            upstream_connect_timeout: millis(&get, "EDGE_UPSTREAM_CONNECT_TIMEOUT_MS", d.upstream_connect_timeout)?,
            upstream_timeout: millis(&get, "EDGE_UPSTREAM_TIMEOUT_MS", d.upstream_timeout)?,
        };
        config.validate()?;
        Ok(config)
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
        for (name, value) in [
            ("EDGE_CLIENT_TIMEOUT_MS", self.client_timeout),
            ("EDGE_UPSTREAM_CONNECT_TIMEOUT_MS", self.upstream_connect_timeout),
            ("EDGE_UPSTREAM_TIMEOUT_MS", self.upstream_timeout),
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
    }
}
