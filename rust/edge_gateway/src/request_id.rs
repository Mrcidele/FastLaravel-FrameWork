//! Gerador de `X-Request-Id` no formato UUIDv7 (ordenável por tempo, RFC 9562).

use std::collections::hash_map::RandomState;
use std::hash::BuildHasher;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{SystemTime, UNIX_EPOCH};

pub struct RequestIdGenerator {
    counter: AtomicU64,
    random: RandomState,
}

impl Default for RequestIdGenerator {
    fn default() -> Self {
        Self { counter: AtomicU64::new(0), random: RandomState::new() }
    }
}

impl RequestIdGenerator {
    pub fn next(&self) -> String {
        let millis = SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_millis() as u64).unwrap_or(0);
        let n = self.counter.fetch_add(1, Ordering::Relaxed);
        // SipHash de chave aleatória por processo sobre um contador: bits imprevisíveis e sem repetição prática.
        let a = self.random.hash_one((n, 0u8));
        let b = self.random.hash_one((n, 1u8));
        Self::format(millis, a, b)
    }

    /// 64 bits imprevisíveis (ids de trace/span).
    pub fn random_u64(&self) -> u64 {
        let n = self.counter.fetch_add(1, Ordering::Relaxed);
        self.random.hash_one((n, 2u8))
    }

    fn format(millis: u64, a: u64, b: u64) -> String {
        let rand_a = (a >> 52) & 0x0fff;
        let rand_b = b & 0x3fff_ffff_ffff_ffff;
        let hi = ((millis & 0xffff_ffff_ffff) << 16) | 0x7000 | rand_a;
        let lo = 0x8000_0000_0000_0000 | rand_b;
        format!(
            "{:08x}-{:04x}-{:04x}-{:04x}-{:012x}",
            hi >> 32,
            (hi >> 16) & 0xffff,
            hi & 0xffff,
            lo >> 48,
            lo & 0xffff_ffff_ffff
        )
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::idempotency::is_uuid_v4_or_v7;
    use std::collections::HashSet;

    #[test]
    fn generates_unique_uuid_v7() {
        let generator = RequestIdGenerator::default();
        let ids: HashSet<String> = (0..10_000).map(|_| generator.next()).collect();
        assert_eq!(ids.len(), 10_000);
        assert!(ids.iter().all(|id| is_uuid_v4_or_v7(id.as_bytes()) && id.as_bytes()[14] == b'7'));
    }

    #[test]
    fn embeds_timestamp_in_the_first_48_bits() {
        let id = RequestIdGenerator::format(0x0192_f1c4_7b2a, u64::MAX, 0);
        assert_eq!(id, "0192f1c4-7b2a-7fff-8000-000000000000");
    }
}
