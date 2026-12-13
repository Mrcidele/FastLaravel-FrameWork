//! Rate limit da borda.
//!
//! - [`RateLimiter`]: token bucket em memória, particionado em shards `RwLock<HashMap>` para reduzir
//!   contenção. As chaves são resumidas com SipHash de chave aleatória por processo (`RandomState`):
//!   resiste a HashDoS e evita guardar tokens de acesso em claro na memória do gateway.
//! - [`SharedRateLimiter`]: janela deslizante aproximada sobre contadores atômicos no Redis
//!   (`edge:rl:{ip}:{janela}`), compartilhada entre instâncias do gateway.
//! - [`Limiter`]: usa o compartilhado quando há Redis e cai no local, na mesma requisição, se ele falhar.

use crate::redis_store::{RedisError, RedisStore, Resp};
use std::collections::HashMap;
use std::collections::hash_map::RandomState;
use std::hash::{BuildHasher, Hash, Hasher};
use std::net::IpAddr;
use std::sync::{Arc, RwLock};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

const SHARDS: usize = 64;

#[derive(Clone, Copy, Debug)]
pub enum RateKey<'a> {
    Ip(IpAddr),
    /// Valor do header `Authorization` (só o resumo é armazenado).
    Credential(&'a [u8]),
}

#[derive(Clone, Copy, Debug, PartialEq)]
pub enum Decision {
    Allowed,
    Limited { retry_after: Duration },
}

#[derive(Clone, Copy, Debug)]
struct Bucket {
    tokens: f64,
    updated: Instant,
}

pub struct RateLimiter {
    shards: Box<[RwLock<HashMap<u64, Bucket>>]>,
    capacity: f64,
    refill_per_sec: f64,
    max_keys_per_shard: usize,
    hasher: RandomState,
}

impl RateLimiter {
    pub fn new(burst: u32, refill_per_sec: f64, max_keys: usize) -> Self {
        assert!(burst > 0 && refill_per_sec > 0.0, "rate limit inválido");
        Self {
            shards: (0..SHARDS).map(|_| RwLock::new(HashMap::new())).collect(),
            capacity: f64::from(burst),
            refill_per_sec,
            max_keys_per_shard: max_keys.div_ceil(SHARDS).max(1),
            hasher: RandomState::new(),
        }
    }

    pub fn check(&self, key: RateKey<'_>, now: Instant) -> Decision {
        let digest = self.digest(key);
        let shard = &self.shards[(digest as usize) % SHARDS];
        let mut map = shard.write().unwrap_or_else(|poisoned| poisoned.into_inner());

        if !map.contains_key(&digest) && map.len() >= self.max_keys_per_shard {
            self.evict(&mut map, now);
        }

        let bucket = map.entry(digest).or_insert(Bucket { tokens: self.capacity, updated: now });
        let elapsed = now.saturating_duration_since(bucket.updated).as_secs_f64();
        bucket.tokens = (bucket.tokens + elapsed * self.refill_per_sec).min(self.capacity);
        bucket.updated = now;

        if bucket.tokens >= 1.0 {
            bucket.tokens -= 1.0;
            Decision::Allowed
        } else {
            Decision::Limited { retry_after: Duration::from_secs_f64((1.0 - bucket.tokens) / self.refill_per_sec) }
        }
    }

    /// Remove buckets que já estariam cheios: equivalem a uma chave nunca vista.
    pub fn purge_idle(&self, now: Instant) {
        for shard in &self.shards {
            let mut map = shard.write().unwrap_or_else(|poisoned| poisoned.into_inner());
            map.retain(|_, bucket| !self.is_full(bucket, now));
        }
    }

    pub fn len(&self) -> usize {
        self.shards.iter().map(|s| s.read().unwrap_or_else(|p| p.into_inner()).len()).sum()
    }

    pub fn is_empty(&self) -> bool {
        self.len() == 0
    }

    fn evict(&self, map: &mut HashMap<u64, Bucket>, now: Instant) {
        map.retain(|_, bucket| !self.is_full(bucket, now));
        if map.len() >= self.max_keys_per_shard {
            if let Some(oldest) = map.iter().min_by_key(|(_, b)| b.updated).map(|(k, _)| *k) {
                map.remove(&oldest);
            }
        }
    }

    fn is_full(&self, bucket: &Bucket, now: Instant) -> bool {
        bucket.tokens + now.saturating_duration_since(bucket.updated).as_secs_f64() * self.refill_per_sec >= self.capacity
    }

    fn digest(&self, key: RateKey<'_>) -> u64 {
        let mut h = self.hasher.build_hasher();
        match key {
            RateKey::Ip(ip) => (0u8, ip).hash(&mut h),
            RateKey::Credential(value) => (1u8, value).hash(&mut h),
        }
        h.finish()
    }
}

/// Janela deslizante aproximada (contador da janela atual + peso decrescente da anterior), com
/// `INCR` atômico: N instâncias do gateway somam no mesmo contador. Uma ida ao Redis por requisição
/// (pipeline com todas as chaves: IP e credencial).
pub struct SharedRateLimiter {
    store: Arc<RedisStore>,
    limit: u64,
    window: Duration,
}

impl SharedRateLimiter {
    pub fn new(store: Arc<RedisStore>, limit: u32, window: Duration) -> Self {
        assert!(limit > 0 && !window.is_zero(), "rate limit compartilhado inválido");
        Self { store, limit: u64::from(limit), window }
    }

    pub fn store(&self) -> &RedisStore {
        &self.store
    }

    /// Conta a requisição em todas as chaves e devolve a decisão mais restritiva.
    pub fn check_all(&self, keys: &[RateKey<'_>], now: SystemTime) -> Result<Decision, RedisError> {
        let window_ms = u64::try_from(self.window.as_millis()).unwrap_or(u64::MAX).max(1);
        let now_ms = u64::try_from(now.duration_since(UNIX_EPOCH).unwrap_or_default().as_millis()).unwrap_or(u64::MAX);
        let (index, elapsed_ms) = (now_ms / window_ms, now_ms % window_ms);
        // A chave vive por duas janelas: na seguinte ela é a "anterior" da conta deslizante.
        let ttl = (2 * window_ms).to_string();

        let names: Vec<(String, String)> =
            keys.iter().map(|key| (window_key(key, index), window_key(key, index.saturating_sub(1)))).collect();
        let mut commands: Vec<Vec<&[u8]>> = Vec::with_capacity(names.len() * 3);
        for (current, previous) in &names {
            commands.push(vec![b"INCR", current.as_bytes()]);
            commands.push(vec![b"PEXPIRE", current.as_bytes(), ttl.as_bytes()]);
            commands.push(vec![b"GET", previous.as_bytes()]);
        }
        let replies = self.store.pipeline(&commands)?;

        let mut decision = Decision::Allowed;
        for triple in replies.chunks(3) {
            let current = match triple.first() {
                Some(Resp::Integer(n)) => u64::try_from(*n).unwrap_or(0),
                other => return Err(reply_error(other)),
            };
            if let Some(Resp::Error(e)) = triple.get(1) {
                return Err(RedisError::Server(e.clone()));
            }
            let previous = match triple.get(2) {
                Some(Resp::Bulk(None)) => 0,
                Some(Resp::Bulk(Some(raw))) => std::str::from_utf8(raw).ok().and_then(|v| v.parse().ok()).unwrap_or(0),
                other => return Err(reply_error(other)),
            };
            if let Decision::Limited { retry_after } = sliding_window(previous, current, elapsed_ms, window_ms, self.limit) {
                decision = match decision {
                    Decision::Limited { retry_after: other } => Decision::Limited { retry_after: other.max(retry_after) },
                    Decision::Allowed => Decision::Limited { retry_after },
                };
            }
        }
        Ok(decision)
    }
}

fn reply_error(reply: Option<&Resp>) -> RedisError {
    match reply {
        Some(Resp::Error(e)) => RedisError::Server(e.clone()),
        other => RedisError::Protocol(format!("resposta inesperada no rate limit: {other:?}")),
    }
}

/// Chave Redis da janela. IP em claro (`edge:rl:{ip}:{janela}`); credencial só como FNV-1a de 64 bits
/// (estável entre instâncias e versões do binário; o token de acesso nunca vai para o Redis).
pub fn window_key(key: &RateKey<'_>, window: u64) -> String {
    match key {
        RateKey::Ip(ip) => format!("edge:rl:{ip}:{window}"),
        RateKey::Credential(value) => format!("edge:rl:cred:{:016x}:{window}", fnv1a(value)),
    }
}

fn fnv1a(bytes: &[u8]) -> u64 {
    bytes.iter().fold(0xcbf2_9ce4_8422_2325_u64, |hash, &b| (hash ^ u64::from(b)).wrapping_mul(0x0000_0100_0000_01b3))
}

/// `current` já inclui esta requisição. Estimativa = anterior × fração restante da janela + atual.
/// Limitada: calcula quando a próxima requisição caberia (nesta janela ou na seguinte).
pub fn sliding_window(previous: u64, current: u64, elapsed_ms: u64, window_ms: u64, limit: u64) -> Decision {
    let (w, e) = (window_ms as f64, elapsed_ms.min(window_ms) as f64);
    let (prev, curr, limit_f) = (previous as f64, current as f64, limit as f64);
    if prev * (1.0 - e / w) + curr <= limit_f {
        return Decision::Allowed;
    }

    // Ainda nesta janela: o peso da anterior cai até liberar espaço para mais uma.
    let mut wait_ms = f64::INFINITY;
    if curr + 1.0 <= limit_f && prev > 0.0 {
        let at = w * (1.0 - (limit_f - curr - 1.0) / prev);
        if at < w {
            wait_ms = (at - e).max(0.0);
        }
    }
    // Senão, na próxima janela, onde a atual vira a anterior.
    if !wait_ms.is_finite() {
        let at_next = if curr + 1.0 > limit_f { w * (1.0 - (limit_f - 1.0) / curr) } else { 0.0 };
        wait_ms = (w - e) + at_next.max(0.0);
    }
    Decision::Limited { retry_after: Duration::from_millis(wait_ms.ceil().max(1.0) as u64) }
}

/// Rate limit efetivo da borda: compartilhado (Redis) quando configurado e saudável; senão, ou se o
/// Redis falhar nesta requisição, o token bucket local da instância.
pub struct Limiter {
    local: RateLimiter,
    shared: Option<SharedRateLimiter>,
}

impl Limiter {
    pub fn new(local: RateLimiter, shared: Option<SharedRateLimiter>) -> Self {
        Self { local, shared }
    }

    pub fn shared(&self) -> Option<&SharedRateLimiter> {
        self.shared.as_ref()
    }

    /// Primeira chave limitada decide (IP antes da credencial, como no modo local).
    pub fn check_all(&self, keys: &[RateKey<'_>], now: Instant) -> Decision {
        if let Some(shared) = &self.shared {
            if let Ok(decision) = shared.check_all(keys, SystemTime::now()) {
                return decision;
            }
        }
        keys.iter()
            .map(|key| self.local.check(*key, now))
            .find(|decision| matches!(decision, Decision::Limited { .. }))
            .unwrap_or(Decision::Allowed)
    }

    pub fn purge_idle(&self, now: Instant) {
        self.local.purge_idle(now);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn ip(last: u8) -> RateKey<'static> {
        RateKey::Ip(IpAddr::from([10, 0, 0, last]))
    }

    #[test]
    fn allows_burst_then_limits_and_refills() {
        let limiter = RateLimiter::new(3, 2.0, 100);
        let t0 = Instant::now();
        for _ in 0..3 {
            assert_eq!(limiter.check(ip(1), t0), Decision::Allowed);
        }
        let Decision::Limited { retry_after } = limiter.check(ip(1), t0) else { panic!("deveria limitar") };
        assert!(retry_after > Duration::from_millis(490) && retry_after <= Duration::from_millis(500));

        assert_eq!(limiter.check(ip(2), t0), Decision::Allowed, "outra chave tem bucket próprio");
        assert_eq!(limiter.check(ip(1), t0 + Duration::from_millis(500)), Decision::Allowed);
        assert!(matches!(limiter.check(ip(1), t0 + Duration::from_millis(500)), Decision::Limited { .. }));
    }

    #[test]
    fn ip_and_credential_keys_are_independent() {
        let limiter = RateLimiter::new(1, 1.0, 100);
        let t0 = Instant::now();
        assert_eq!(limiter.check(ip(1), t0), Decision::Allowed);
        assert_eq!(limiter.check(RateKey::Credential(b"Bearer a"), t0), Decision::Allowed);
        assert!(matches!(limiter.check(RateKey::Credential(b"Bearer a"), t0), Decision::Limited { .. }));
        assert_eq!(limiter.check(RateKey::Credential(b"Bearer b"), t0), Decision::Allowed);
    }

    #[test]
    fn memory_is_bounded_and_idle_buckets_are_purged() {
        let limiter = RateLimiter::new(2, 1.0, SHARDS);
        let t0 = Instant::now();
        for i in 0..=255u8 {
            limiter.check(ip(i), t0);
        }
        assert!(limiter.len() <= SHARDS, "no máximo 1 chave por shard: {}", limiter.len());

        limiter.purge_idle(t0 + Duration::from_secs(5));
        assert!(limiter.is_empty());
    }

    #[test]
    fn is_thread_safe_and_exact_under_contention() {
        let limiter = std::sync::Arc::new(RateLimiter::new(1_000, 0.000_001, 100));
        let t0 = Instant::now();
        let allowed: usize = (0..8)
            .map(|_| {
                let limiter = limiter.clone();
                std::thread::spawn(move || (0..500).filter(|_| limiter.check(ip(9), t0) == Decision::Allowed).count())
            })
            .collect::<Vec<_>>()
            .into_iter()
            .map(|h| h.join().unwrap())
            .sum();
        assert_eq!(allowed, 1_000);
    }

    #[test]
    fn sliding_window_weights_the_previous_window() {
        let ms = Duration::from_millis;
        // Janela de 1 s, limite 10.
        assert_eq!(sliding_window(0, 10, 0, 1_000, 10), Decision::Allowed);
        assert_eq!(sliding_window(0, 11, 900, 1_000, 10), Decision::Limited { retry_after: ms(100 + 1_000 - 1_000 * 9 / 11) });
        // Anterior cheia: aos 50 ms ela ainda pesa 9,5; a 2ª requisição cabe quando pesar 8 (200 ms).
        assert_eq!(sliding_window(10, 1, 50, 1_000, 10), Decision::Limited { retry_after: ms(150) });
        // Na metade, metade do peso: 10 × 0,5 + 5 = 10 cabe; 6 não cabe; a 7ª cabe aos 700 ms.
        assert_eq!(sliding_window(10, 5, 500, 1_000, 10), Decision::Allowed);
        assert_eq!(sliding_window(10, 6, 500, 1_000, 10), Decision::Limited { retry_after: ms(200) });
        // Fim da janela: a anterior já não conta.
        assert_eq!(sliding_window(10, 10, 1_000, 1_000, 10), Decision::Allowed);
        // Retry-After nunca é zero.
        assert!(matches!(sliding_window(10, 10, 999, 1_000, 10), Decision::Limited { retry_after } if retry_after >= ms(1)));
    }

    #[test]
    fn redis_keys_follow_the_window_format_without_tokens() {
        assert_eq!(window_key(&RateKey::Ip(IpAddr::from([10, 1, 2, 3])), 42), "edge:rl:10.1.2.3:42");
        assert_eq!(window_key(&RateKey::Ip("::1".parse().unwrap()), 7), "edge:rl:::1:7");
        let key = window_key(&RateKey::Credential(b"Bearer 12|secret-token"), 42);
        assert!(key.starts_with("edge:rl:cred:") && key.ends_with(":42") && !key.contains("secret"));
        assert_eq!(key, window_key(&RateKey::Credential(b"Bearer 12|secret-token"), 42), "estável entre instâncias");
        assert_ne!(key, window_key(&RateKey::Credential(b"Bearer 12|secret-tokem"), 42));
        // Vetor oficial do FNV-1a 64: fnv1a("a").
        assert_eq!(fnv1a(b"a"), 0xaf63_dc4c_8601_ec8c);
    }

    #[test]
    fn limiter_without_redis_uses_the_local_bucket() {
        let limiter = Limiter::new(RateLimiter::new(1, 1.0, 100), None);
        let t0 = Instant::now();
        let keys = [ip(1), RateKey::Credential(b"Bearer a")];
        assert_eq!(limiter.check_all(&keys, t0), Decision::Allowed);
        assert!(matches!(limiter.check_all(&keys, t0), Decision::Limited { .. }));
        assert_eq!(limiter.check_all(&[ip(2)], t0), Decision::Allowed);
    }

    #[test]
    fn limiter_falls_back_to_local_when_redis_is_unreachable() {
        let dead = std::net::TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap();
        let store = Arc::new(RedisStore::new(format!("redis://{dead}").parse().unwrap(), Duration::from_millis(50), Duration::from_secs(60)));
        let limiter = Limiter::new(RateLimiter::new(2, 0.001, 100), Some(SharedRateLimiter::new(store, 1_000, Duration::from_secs(1))));
        let t0 = Instant::now();
        assert_eq!(limiter.check_all(&[ip(1)], t0), Decision::Allowed);
        assert_eq!(limiter.check_all(&[ip(1)], t0), Decision::Allowed);
        assert!(matches!(limiter.check_all(&[ip(1)], t0), Decision::Limited { .. }), "limite local (2), não o compartilhado (1000)");
    }
}
