//! Fast-path de idempotência: formato da chave na borda e registro LRU de chaves em voo.
//!
//! O Laravel continua sendo a fonte da verdade (lock + unique index); a borda só evita que
//! duplicatas simultâneas e chaves malformadas cheguem a um worker PHP.

use std::collections::hash_map::RandomState;
use std::collections::{HashMap, VecDeque};
use std::hash::BuildHasher;
use std::sync::{Arc, RwLock};
use std::time::{Duration, Instant};

/// UUID canônico (8-4-4-4-12, hexadecimal) com versão 4 ou 7 e variante RFC 9562.
pub fn is_uuid_v4_or_v7(value: &[u8]) -> bool {
    value.len() == 36
        && value.iter().enumerate().all(|(i, &c)| match i {
            8 | 13 | 18 | 23 => c == b'-',
            _ => c.is_ascii_hexdigit(),
        })
        && matches!(value[14], b'4' | b'7')
        && matches!(value[19], b'8' | b'9' | b'a' | b'b' | b'A' | b'B')
}

struct Slot {
    generation: u64,
    expires_at: Instant,
}

#[derive(Default)]
struct Lru {
    slots: HashMap<u64, Slot>,
    /// Ordem de inserção (= uso: uma chave em voo nunca é reutilizada, só rejeitada).
    order: VecDeque<(u64, u64)>,
    next_generation: u64,
}

pub struct InFlightRegistry {
    inner: RwLock<Lru>,
    capacity: usize,
    ttl: Duration,
    hasher: RandomState,
}

/// Libera a chave quando a resposta do upstream termina (ou em qualquer caminho de erro).
pub struct InFlightGuard {
    registry: Arc<InFlightRegistry>,
    digest: u64,
    generation: u64,
}

impl InFlightRegistry {
    pub fn new(capacity: usize, ttl: Duration) -> Arc<Self> {
        Arc::new(Self { inner: RwLock::new(Lru::default()), capacity: capacity.max(1), ttl, hasher: RandomState::new() })
    }

    /// `scope` isola as chaves por credencial: a mesma chave de outro usuário segue para o Laravel.
    pub fn try_acquire(self: &Arc<Self>, scope: &[u8], key: &[u8], now: Instant) -> Option<InFlightGuard> {
        let digest = self.digest(scope, key);

        // Caminho rápido sob lock de leitura: numa rajada de duplicatas todas são rejeitadas em paralelo.
        if self.read().slots.get(&digest).is_some_and(|slot| slot.expires_at > now) {
            return None;
        }

        let mut lru = self.inner.write().unwrap_or_else(|p| p.into_inner());
        if lru.slots.get(&digest).is_some_and(|slot| slot.expires_at > now) {
            return None;
        }

        while lru.slots.len() >= self.capacity {
            let Some((oldest, generation)) = lru.order.pop_front() else { break };
            if lru.slots.get(&oldest).is_some_and(|s| s.generation == generation) {
                lru.slots.remove(&oldest);
            }
        }

        lru.next_generation += 1;
        let generation = lru.next_generation;
        lru.slots.insert(digest, Slot { generation, expires_at: now + self.ttl });
        lru.order.push_back((digest, generation));
        if lru.order.len() > self.capacity.saturating_mul(2) {
            let Lru { slots, order, .. } = &mut *lru;
            order.retain(|(d, g)| slots.get(d).is_some_and(|s| s.generation == *g));
        }

        Some(InFlightGuard { registry: Arc::clone(self), digest, generation })
    }

    pub fn len(&self) -> usize {
        self.read().slots.len()
    }

    pub fn is_empty(&self) -> bool {
        self.len() == 0
    }

    fn read(&self) -> std::sync::RwLockReadGuard<'_, Lru> {
        self.inner.read().unwrap_or_else(|p| p.into_inner())
    }

    fn digest(&self, scope: &[u8], key: &[u8]) -> u64 {
        self.hasher.hash_one((scope, key))
    }
}

impl Drop for InFlightGuard {
    fn drop(&mut self) {
        let mut lru = self.registry.inner.write().unwrap_or_else(|p| p.into_inner());
        if lru.slots.get(&self.digest).is_some_and(|s| s.generation == self.generation) {
            lru.slots.remove(&self.digest);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn validates_uuid_v4_and_v7_only() {
        for ok in ["0192f1c4-7b2a-7c3d-8e4f-5a6b7c8d9e0f", "3F2504E0-4F89-41D3-9A0C-0305E82C3301"] {
            assert!(is_uuid_v4_or_v7(ok.as_bytes()), "{ok}");
        }
        for bad in [
            "",
            "not-a-uuid",
            "3f2504e0-4f89-11d3-9a0c-0305e82c3301", // v1
            "3f2504e0-4f89-41d3-ca0c-0305e82c3301", // variante inválida
            "3f2504e04f8941d39a0c0305e82c3301",     // sem hífens
            "3f2504e0-4f89-41d3-9a0c-0305e82c330g",
            "{3f2504e0-4f89-41d3-9a0c-0305e82c3301}",
            "3f2504e0-4f89-41d3-9a0c-0305e82c3301\n",
        ] {
            assert!(!is_uuid_v4_or_v7(bad.as_bytes()), "{bad:?}");
        }
    }

    #[test]
    fn rejects_duplicates_while_in_flight_and_releases_on_drop() {
        let registry = InFlightRegistry::new(10, Duration::from_secs(30));
        let now = Instant::now();
        let guard = registry.try_acquire(b"user-a", b"k1", now).expect("primeira passa");
        assert!(registry.try_acquire(b"user-a", b"k1", now).is_none(), "duplicata em voo");
        assert!(registry.try_acquire(b"user-b", b"k1", now).is_some(), "outra credencial é outro escopo");
        drop(guard);
        assert!(registry.try_acquire(b"user-a", b"k1", now).is_some(), "liberada após a resposta");
    }

    #[test]
    fn expired_entries_do_not_block_and_capacity_is_bounded() {
        let registry = InFlightRegistry::new(2, Duration::from_secs(1));
        let now = Instant::now();
        let _a = registry.try_acquire(b"", b"a", now).unwrap();
        assert!(registry.try_acquire(b"", b"a", now + Duration::from_secs(2)).is_some(), "TTL vencido");

        let _b = registry.try_acquire(b"", b"b", now).unwrap();
        let _c = registry.try_acquire(b"", b"c", now).unwrap();
        assert_eq!(registry.len(), 2, "a mais antiga é despejada");
    }

    #[test]
    fn stale_guard_does_not_release_a_newer_holder() {
        let registry = InFlightRegistry::new(1, Duration::from_secs(1));
        let now = Instant::now();
        let stale = registry.try_acquire(b"", b"k", now).unwrap();
        let fresh = registry.try_acquire(b"", b"k", now + Duration::from_secs(2)).unwrap();
        drop(stale);
        assert!(registry.try_acquire(b"", b"k", now + Duration::from_secs(2)).is_none());
        drop(fresh);
        assert!(registry.is_empty());
    }

    #[test]
    fn exactly_one_concurrent_request_wins() {
        let registry = InFlightRegistry::new(100, Duration::from_secs(30));
        let barrier = Arc::new(std::sync::Barrier::new(16));
        let now = Instant::now();
        let handles: Vec<_> = (0..16)
            .map(|_| {
                let (registry, barrier) = (registry.clone(), barrier.clone());
                std::thread::spawn(move || {
                    barrier.wait();
                    registry.try_acquire(b"u", b"same", now).map(std::mem::forget).is_some()
                })
            })
            .collect();
        assert_eq!(handles.into_iter().map(|h| h.join().unwrap()).filter(|&won| won).count(), 1);
    }
}
