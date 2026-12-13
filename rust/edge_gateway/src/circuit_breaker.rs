//! Circuit breaker do upstream: `Closed` → `Open` → `Half-Open` → `Closed`.
//!
//! Abre com `failure_threshold` falhas consecutivas ou com taxa de falha acima de `failure_rate` na
//! janela deslizante (só a partir de `min_requests` requisições, para 1 falha em 1 não abrir o
//! circuito). Aberto, rejeita na hora por `open_for`; depois deixa passar uma única sonda: sucesso
//! (`< 500`) fecha, falha reabre. Falha = erro de conexão/envio/timeout ou status `>= 500`.

use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

const WINDOW_SLICES: u32 = 10;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum CircuitState {
    Closed,
    Open { until: Instant },
    HalfOpen { probe_in_flight: bool },
}

#[derive(Clone, Copy, Debug)]
pub struct Settings {
    pub failure_threshold: u32,
    pub failure_rate: f64,
    pub window: Duration,
    pub min_requests: u32,
    pub open_for: Duration,
}

/// Janela deslizante em `WINDOW_SLICES` fatias de `window / WINDOW_SLICES`.
struct Window {
    origin: Instant,
    slice: Duration,
    slots: [(u64, u32, u32); WINDOW_SLICES as usize], // (índice da fatia, sucessos, falhas)
}

impl Window {
    fn new(origin: Instant, window: Duration) -> Self {
        let slice = (window / WINDOW_SLICES).max(Duration::from_millis(1));
        Self { origin, slice, slots: [(u64::MAX, 0, 0); WINDOW_SLICES as usize] }
    }

    fn index(&self, now: Instant) -> u64 {
        (now.saturating_duration_since(self.origin).as_nanos() / self.slice.as_nanos()) as u64
    }

    fn record(&mut self, now: Instant, success: bool) {
        let index = self.index(now);
        let slot = &mut self.slots[(index % u64::from(WINDOW_SLICES)) as usize];
        if slot.0 != index {
            *slot = (index, 0, 0);
        }
        if success { slot.1 += 1 } else { slot.2 += 1 }
    }

    fn totals(&self, now: Instant) -> (u32, u32) {
        let current = self.index(now);
        self.slots
            .iter()
            .filter(|(index, ..)| *index != u64::MAX && current.saturating_sub(*index) < u64::from(WINDOW_SLICES))
            .fold((0, 0), |(ok, fail), (_, s, f)| (ok + s, fail + f))
    }

    fn reset(&mut self) {
        self.slots = [(u64::MAX, 0, 0); WINDOW_SLICES as usize];
    }
}

struct Inner {
    state: CircuitState,
    consecutive_failures: u32,
    window: Window,
}

pub struct CircuitBreaker {
    inner: Mutex<Inner>,
    settings: Settings,
}

/// Autorização para chamar o upstream. Registre o resultado com [`Permit::record`]; se for
/// descartada sem resultado (cliente desistiu antes), uma sonda libera a vaga para a próxima.
pub struct Permit {
    breaker: Arc<CircuitBreaker>,
    probe: bool,
    recorded: bool,
}

impl CircuitBreaker {
    pub fn new(settings: Settings, now: Instant) -> Arc<Self> {
        let inner = Inner { state: CircuitState::Closed, consecutive_failures: 0, window: Window::new(now, settings.window) };
        Arc::new(Self { inner: Mutex::new(inner), settings })
    }

    pub fn state(&self) -> CircuitState {
        self.lock().state
    }

    /// `Err(retry_after)` quando o upstream não deve ser chamado agora.
    pub fn acquire(self: &Arc<Self>, now: Instant) -> Result<Permit, Duration> {
        let mut inner = self.lock();
        let probe = match inner.state {
            CircuitState::Closed => false,
            CircuitState::Open { until } if now < until => return Err(until - now),
            CircuitState::Open { .. } | CircuitState::HalfOpen { probe_in_flight: false } => {
                inner.state = CircuitState::HalfOpen { probe_in_flight: true };
                eprintln!("edge_gateway: circuito half-open, enviando sonda ao upstream");
                true
            }
            CircuitState::HalfOpen { probe_in_flight: true } => return Err(Duration::from_secs(1)),
        };
        Ok(Permit { breaker: Arc::clone(self), probe, recorded: false })
    }

    fn on_result(&self, probe: bool, success: bool, now: Instant) {
        let mut inner = self.lock();
        if probe {
            if success {
                Self::close(&mut inner);
            } else {
                self.open(&mut inner, now, "sonda falhou");
            }
            return;
        }
        if inner.state != CircuitState::Closed {
            return; // resposta de uma requisição iniciada antes da abertura
        }

        inner.window.record(now, success);
        if success {
            inner.consecutive_failures = 0;
            return;
        }
        inner.consecutive_failures += 1;
        let (ok, failed) = inner.window.totals(now);
        let total = ok + failed;
        if inner.consecutive_failures >= self.settings.failure_threshold {
            self.open(&mut inner, now, "falhas consecutivas");
        } else if total >= self.settings.min_requests && f64::from(failed) / f64::from(total) > self.settings.failure_rate {
            self.open(&mut inner, now, "taxa de falhas na janela");
        }
    }

    fn open(&self, inner: &mut Inner, now: Instant, reason: &str) {
        inner.state = CircuitState::Open { until: now + self.settings.open_for };
        inner.consecutive_failures = 0;
        inner.window.reset();
        eprintln!("edge_gateway: circuito aberto por {:?} ({reason})", self.settings.open_for);
    }

    fn close(inner: &mut Inner) {
        inner.state = CircuitState::Closed;
        inner.consecutive_failures = 0;
        inner.window.reset();
        eprintln!("edge_gateway: circuito fechado, upstream recuperado");
    }

    fn lock(&self) -> MutexGuard<'_, Inner> {
        self.inner.lock().unwrap_or_else(|poisoned| poisoned.into_inner())
    }
}

impl Permit {
    pub fn is_probe(&self) -> bool {
        self.probe
    }

    pub fn record(mut self, success: bool, now: Instant) {
        self.recorded = true;
        self.breaker.on_result(self.probe, success, now);
    }
}

impl Drop for Permit {
    fn drop(&mut self) {
        if self.probe && !self.recorded {
            let mut inner = self.breaker.lock();
            if inner.state == (CircuitState::HalfOpen { probe_in_flight: true }) {
                inner.state = CircuitState::HalfOpen { probe_in_flight: false };
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn settings() -> Settings {
        Settings {
            failure_threshold: 5,
            failure_rate: 0.5,
            window: Duration::from_secs(10),
            min_requests: 10,
            open_for: Duration::from_secs(15),
        }
    }

    fn call(breaker: &Arc<CircuitBreaker>, now: Instant, success: bool) -> Result<bool, Duration> {
        breaker.acquire(now).map(|permit| {
            let probe = permit.is_probe();
            permit.record(success, now);
            probe
        })
    }

    #[test]
    fn opens_after_five_consecutive_failures_and_rejects_for_fifteen_seconds() {
        let t0 = Instant::now();
        let breaker = CircuitBreaker::new(settings(), t0);
        for _ in 0..4 {
            assert_eq!(call(&breaker, t0, false), Ok(false));
        }
        assert_eq!(breaker.state(), CircuitState::Closed);
        call(&breaker, t0, false).unwrap();
        assert!(matches!(breaker.state(), CircuitState::Open { .. }));

        assert_eq!(breaker.acquire(t0).err(), Some(Duration::from_secs(15)));
        assert_eq!(breaker.acquire(t0 + Duration::from_secs(10)).err(), Some(Duration::from_secs(5)));
    }

    #[test]
    fn successes_reset_the_consecutive_counter() {
        let t0 = Instant::now();
        let breaker = CircuitBreaker::new(settings(), t0);
        for _ in 0..4 {
            call(&breaker, t0, false).unwrap();
        }
        call(&breaker, t0, true).unwrap();
        for _ in 0..4 {
            call(&breaker, t0, false).unwrap();
        }
        // 8 falhas em 9 > 50%, mas abaixo do volume mínimo (10): continua fechado.
        assert_eq!(breaker.state(), CircuitState::Closed);
    }

    #[test]
    fn opens_on_failure_rate_above_half_within_the_window() {
        let t0 = Instant::now();
        let breaker = CircuitBreaker::new(settings(), t0);
        // Alterna sucesso/falha (nunca 5 seguidas): 5 ok + 5 falhas = 50%, ainda não "> 50%".
        for i in 0..10 {
            call(&breaker, t0, i % 2 == 0).unwrap();
        }
        assert_eq!(breaker.state(), CircuitState::Closed);
        call(&breaker, t0, false).unwrap(); // 6/11 > 50%
        assert!(matches!(breaker.state(), CircuitState::Open { .. }));
    }

    #[test]
    fn old_results_leave_the_window() {
        let t0 = Instant::now();
        let breaker = CircuitBreaker::new(settings(), t0);
        for i in 0..10 {
            call(&breaker, t0, i % 2 == 0).unwrap(); // 5 ok, 5 falhas (50%)
        }
        // Contando o passado seriam 6 ok / 7 falhas (> 50%): abriria. Na janela atual são só 3.
        let later = t0 + Duration::from_secs(11);
        for success in [false, true, false] {
            call(&breaker, later, success).unwrap();
        }
        assert_eq!(breaker.state(), CircuitState::Closed, "falhas antigas expiraram");
    }

    #[test]
    fn half_open_allows_a_single_probe_and_closes_on_success() {
        let t0 = Instant::now();
        let breaker = CircuitBreaker::new(settings(), t0);
        for _ in 0..5 {
            call(&breaker, t0, false).unwrap();
        }
        let after = t0 + Duration::from_secs(15);
        let probe = breaker.acquire(after).unwrap();
        assert!(probe.is_probe());
        assert_eq!(breaker.state(), CircuitState::HalfOpen { probe_in_flight: true });
        assert!(breaker.acquire(after).is_err(), "só uma sonda por vez");

        probe.record(true, after);
        assert_eq!(breaker.state(), CircuitState::Closed);
        assert_eq!(call(&breaker, after, true), Ok(false));
    }

    #[test]
    fn failed_probe_reopens_for_another_period() {
        let t0 = Instant::now();
        let breaker = CircuitBreaker::new(settings(), t0);
        for _ in 0..5 {
            call(&breaker, t0, false).unwrap();
        }
        let after = t0 + Duration::from_secs(16);
        assert_eq!(call(&breaker, after, false), Ok(true));
        assert_eq!(breaker.acquire(after).err(), Some(Duration::from_secs(15)));
    }

    #[test]
    fn abandoned_probe_frees_the_slot() {
        let t0 = Instant::now();
        let breaker = CircuitBreaker::new(settings(), t0);
        for _ in 0..5 {
            call(&breaker, t0, false).unwrap();
        }
        let after = t0 + Duration::from_secs(15);
        drop(breaker.acquire(after).unwrap());
        assert_eq!(breaker.state(), CircuitState::HalfOpen { probe_in_flight: false });
        assert!(breaker.acquire(after).unwrap().is_probe());
    }

    #[test]
    fn late_results_do_not_affect_an_open_circuit() {
        let t0 = Instant::now();
        let breaker = CircuitBreaker::new(settings(), t0);
        let slow = breaker.acquire(t0).unwrap(); // iniciada antes da abertura
        for _ in 0..5 {
            call(&breaker, t0, false).unwrap();
        }
        slow.record(true, t0);
        assert!(matches!(breaker.state(), CircuitState::Open { .. }));
    }
}
