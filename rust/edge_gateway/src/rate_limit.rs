//! Token bucket em memória, particionado em shards `RwLock<HashMap>` para reduzir contenção.
//!
//! As chaves são resumidas com SipHash de chave aleatória por processo (`RandomState`): resiste a
//! HashDoS e evita guardar tokens de acesso em claro na memória do gateway.

use std::collections::HashMap;
use std::collections::hash_map::RandomState;
use std::hash::{BuildHasher, Hash, Hasher};
use std::net::IpAddr;
use std::sync::RwLock;
use std::time::{Duration, Instant};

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
}
