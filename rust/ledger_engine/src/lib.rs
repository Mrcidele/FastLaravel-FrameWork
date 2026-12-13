//! ledger_engine — encadeamento HMAC-SHA256 tamper-evident dos lançamentos do ledger.
//!
//! Cada lançamento é assinado com `HMAC-SHA256(chave, mensagem_canônica)`, onde a mensagem inclui o
//! hash do lançamento anterior da mesma carteira. Alterar, remover ou reordenar qualquer lançamento
//! quebra todos os hashes seguintes, e forjar um hash válido exige a chave secreta.
//!
//! Mensagem canônica (65 bytes, inteiros em big-endian):
//! `"LEDGERv1" | wallet_id i64 | type u8 | amount_cents u64 | balance_after_cents i64 | previous_hash [32]`
//! O primeiro lançamento de uma carteira usa `previous_hash` = 32 bytes zero.
//!
//! A mesma mensagem é reproduzida em PHP (`RustLedgerBridge`) para o fallback sem FFI.

pub mod sha256;

use sha256::{DIGEST_LEN, constant_time_eq, hmac_sha256};
use std::panic::{AssertUnwindSafe, catch_unwind};

pub const ENTRY_TYPE_CREDIT: u8 = 1;
pub const ENTRY_TYPE_DEBIT: u8 = 2;

pub const LE_OK: i32 = 0;
pub const LE_BALANCE_MISMATCH: i32 = 1;
pub const LE_HASH_MISMATCH: i32 = 2;
pub const LE_ERR_NULL_POINTER: i32 = -1;
pub const LE_ERR_INVALID_TYPE: i32 = -2;
pub const LE_ERR_OVERFLOW: i32 = -3;
pub const LE_ERR_EMPTY_KEY: i32 = -4;
pub const LE_ERR_PANIC: i32 = -99;

const DOMAIN_TAG: &[u8; 8] = b"LEDGERv1";
pub const MESSAGE_LEN: usize = 8 + 8 + 1 + 8 + 8 + DIGEST_LEN;
pub const GENESIS_HASH: [u8; DIGEST_LEN] = [0; DIGEST_LEN];

pub type Hash = [u8; DIGEST_LEN];

pub fn canonical_message(
    wallet_id: i64,
    entry_type: u8,
    amount_cents: u64,
    balance_after_cents: i64,
    previous_hash: &Hash,
) -> [u8; MESSAGE_LEN] {
    let mut msg = [0u8; MESSAGE_LEN];
    msg[0..8].copy_from_slice(DOMAIN_TAG);
    msg[8..16].copy_from_slice(&wallet_id.to_be_bytes());
    msg[16] = entry_type;
    msg[17..25].copy_from_slice(&amount_cents.to_be_bytes());
    msg[25..33].copy_from_slice(&balance_after_cents.to_be_bytes());
    msg[33..].copy_from_slice(previous_hash);
    msg
}

pub fn entry_hash(
    key: &[u8],
    wallet_id: i64,
    entry_type: u8,
    amount_cents: u64,
    balance_after_cents: i64,
    previous_hash: &Hash,
) -> Result<Hash, i32> {
    if key.is_empty() {
        return Err(LE_ERR_EMPTY_KEY);
    }
    if entry_type != ENTRY_TYPE_CREDIT && entry_type != ENTRY_TYPE_DEBIT {
        return Err(LE_ERR_INVALID_TYPE);
    }
    let msg = canonical_message(wallet_id, entry_type, amount_cents, balance_after_cents, previous_hash);
    Ok(hmac_sha256(key, &msg))
}

pub fn apply_entry(balance: i64, entry_type: u8, amount_cents: u64) -> Result<i64, i32> {
    let amount = i64::try_from(amount_cents).map_err(|_| LE_ERR_OVERFLOW)?;
    match entry_type {
        ENTRY_TYPE_CREDIT => balance.checked_add(amount).ok_or(LE_ERR_OVERFLOW),
        ENTRY_TYPE_DEBIT => balance.checked_sub(amount).ok_or(LE_ERR_OVERFLOW),
        _ => Err(LE_ERR_INVALID_TYPE),
    }
}

/// Lançamento já decodificado para verificação.
#[derive(Clone, Copy, Debug)]
pub struct Entry {
    pub entry_type: u8,
    pub amount_cents: u64,
    pub balance_after_cents: i64,
    pub hash: Hash,
}

#[derive(Debug, PartialEq, Eq)]
pub struct BatchOutcome {
    pub status: i32,
    /// Índice do primeiro lançamento inválido (só significativo quando `status != LE_OK`).
    pub failed_index: usize,
    pub final_balance: i64,
    pub last_hash: Hash,
}

/// Revalida um lote contíguo da cadeia de uma carteira, a partir de `initial_balance` e
/// `initial_previous_hash` (permite processar a cadeia em lotes, carregando o estado).
pub fn verify_batch(
    key: &[u8],
    wallet_id: i64,
    entries: &[Entry],
    initial_balance: i64,
    initial_previous_hash: &Hash,
) -> BatchOutcome {
    let mut balance = initial_balance;
    let mut previous = *initial_previous_hash;

    for (index, entry) in entries.iter().enumerate() {
        let fail = |status| BatchOutcome { status, failed_index: index, final_balance: balance, last_hash: previous };

        let expected_balance = match apply_entry(balance, entry.entry_type, entry.amount_cents) {
            Ok(b) => b,
            Err(code) => return fail(code),
        };
        if expected_balance != entry.balance_after_cents {
            return fail(LE_BALANCE_MISMATCH);
        }

        let expected_hash = match entry_hash(
            key, wallet_id, entry.entry_type, entry.amount_cents, entry.balance_after_cents, &previous,
        ) {
            Ok(h) => h,
            Err(code) => return fail(code),
        };
        if !constant_time_eq(&expected_hash, &entry.hash) {
            return fail(LE_HASH_MISMATCH);
        }

        balance = expected_balance;
        previous = entry.hash;
    }

    BatchOutcome { status: LE_OK, failed_index: entries.len(), final_balance: balance, last_hash: previous }
}

// ---------------------------------------------------------------------------------------------
// C ABI
// ---------------------------------------------------------------------------------------------

fn guard(f: impl FnOnce() -> i32) -> i32 {
    // Nunca deixa um panic atravessar a fronteira FFI (seria comportamento indefinido).
    catch_unwind(AssertUnwindSafe(f)).unwrap_or(LE_ERR_PANIC)
}

/// # Safety
/// `ptr` deve ser nulo (somente com `len == 0`) ou apontar para `len` bytes legíveis.
unsafe fn bytes<'a>(ptr: *const u8, len: usize) -> Option<&'a [u8]> {
    if len == 0 {
        return Some(&[]);
    }
    if ptr.is_null() {
        return None;
    }
    // SAFETY: garantido pelo chamador.
    Some(unsafe { std::slice::from_raw_parts(ptr, len) })
}

/// # Safety
/// `ptr` deve ser nulo ou apontar para 32 bytes legíveis.
unsafe fn optional_hash(ptr: *const u8) -> Hash {
    match unsafe { bytes(ptr, DIGEST_LEN) } {
        Some(slice) if !ptr.is_null() => {
            let mut h = [0u8; DIGEST_LEN];
            h.copy_from_slice(slice);
            h
        }
        _ => GENESIS_HASH,
    }
}

/// Calcula o hash encadeado de um lançamento e grava 32 bytes em `out_hash`.
/// `previous_hash` nulo significa o primeiro lançamento da carteira.
///
/// # Safety
/// `previous_hash`: nulo ou 32 bytes; `secret_key`: `secret_key_len` bytes; `out_hash`: 32 bytes graváveis.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn compute_entry_hash(
    wallet_id: i64,
    amount_cents: u64,
    balance_after_cents: i64,
    entry_type: u8,
    previous_hash: *const u8,
    secret_key: *const u8,
    secret_key_len: usize,
    out_hash: *mut u8,
) -> i32 {
    guard(|| {
        if out_hash.is_null() {
            return LE_ERR_NULL_POINTER;
        }
        let Some(key) = (unsafe { bytes(secret_key, secret_key_len) }) else {
            return LE_ERR_NULL_POINTER;
        };
        let previous = unsafe { optional_hash(previous_hash) };

        match entry_hash(key, wallet_id, entry_type, amount_cents, balance_after_cents, &previous) {
            Ok(hash) => {
                // SAFETY: `out_hash` não é nulo e o chamador garante 32 bytes graváveis.
                unsafe { std::ptr::copy_nonoverlapping(hash.as_ptr(), out_hash, DIGEST_LEN) };
                LE_OK
            }
            Err(code) => code,
        }
    })
}

/// Revalida `count` lançamentos consecutivos de uma carteira.
///
/// Os vetores chegam como bytes crus (sem exigência de alinhamento): `amounts` e `balances_after`
/// com `count * 8` bytes na ordem nativa da máquina, `types` com `count` bytes e `hashes` com
/// `count * 32` bytes. Retorna `LE_OK`, `LE_BALANCE_MISMATCH`, `LE_HASH_MISMATCH` ou um erro
/// negativo; em `out_failed_index` grava o índice do primeiro lançamento inválido.
///
/// # Safety
/// Todos os ponteiros devem cobrir os tamanhos descritos; `initial_previous_hash` pode ser nulo;
/// as saídas devem ser graváveis (`out_last_hash` com 32 bytes).
#[unsafe(no_mangle)]
pub unsafe extern "C" fn verify_ledger_batch(
    wallet_id: i64,
    count: usize,
    amounts: *const u8,
    types: *const u8,
    balances_after: *const u8,
    hashes: *const u8,
    secret_key: *const u8,
    secret_key_len: usize,
    initial_balance: i64,
    initial_previous_hash: *const u8,
    out_final_balance: *mut i64,
    out_last_hash: *mut u8,
    out_failed_index: *mut usize,
) -> i32 {
    guard(|| {
        if out_final_balance.is_null() || out_last_hash.is_null() || out_failed_index.is_null() {
            return LE_ERR_NULL_POINTER;
        }
        let (Some(eight), Some(thirty_two)) = (count.checked_mul(8), count.checked_mul(DIGEST_LEN)) else {
            return LE_ERR_OVERFLOW;
        };
        let (Some(amounts), Some(types), Some(balances), Some(hashes), Some(key)) = (unsafe {
            (
                bytes(amounts, eight),
                bytes(types, count),
                bytes(balances_after, eight),
                bytes(hashes, thirty_two),
                bytes(secret_key, secret_key_len),
            )
        }) else {
            return LE_ERR_NULL_POINTER;
        };

        let entries: Vec<Entry> = (0..count)
            .map(|i| {
                let mut amount = [0u8; 8];
                amount.copy_from_slice(&amounts[i * 8..i * 8 + 8]);
                let mut balance = [0u8; 8];
                balance.copy_from_slice(&balances[i * 8..i * 8 + 8]);
                let mut hash = [0u8; DIGEST_LEN];
                hash.copy_from_slice(&hashes[i * DIGEST_LEN..(i + 1) * DIGEST_LEN]);
                Entry {
                    entry_type: types[i],
                    amount_cents: u64::from_ne_bytes(amount),
                    balance_after_cents: i64::from_ne_bytes(balance),
                    hash,
                }
            })
            .collect();

        let previous = unsafe { optional_hash(initial_previous_hash) };
        let outcome = verify_batch(key, wallet_id, &entries, initial_balance, &previous);

        // SAFETY: saídas validadas como não nulas; `out_last_hash` cobre 32 bytes.
        unsafe {
            *out_final_balance = outcome.final_balance;
            *out_failed_index = outcome.failed_index;
            std::ptr::copy_nonoverlapping(outcome.last_hash.as_ptr(), out_last_hash, DIGEST_LEN);
        }
        outcome.status
    })
}

/// Versão da ABI, para a ponte PHP recusar uma biblioteca incompatível.
#[unsafe(no_mangle)]
pub extern "C" fn ledger_engine_abi_version() -> u32 {
    1
}

#[cfg(test)]
mod tests {
    use super::*;

    const KEY: &[u8] = b"test-secret-key-0123456789abcdef";

    fn chain(wallet_id: i64, ops: &[(u8, u64)]) -> Vec<Entry> {
        let mut balance = 0i64;
        let mut previous = GENESIS_HASH;
        ops.iter()
            .map(|&(entry_type, amount)| {
                balance = apply_entry(balance, entry_type, amount).unwrap();
                let hash = entry_hash(KEY, wallet_id, entry_type, amount, balance, &previous).unwrap();
                previous = hash;
                Entry { entry_type, amount_cents: amount, balance_after_cents: balance, hash }
            })
            .collect()
    }

    fn ops() -> Vec<(u8, u64)> {
        vec![(ENTRY_TYPE_CREDIT, 10_000), (ENTRY_TYPE_DEBIT, 2_500), (ENTRY_TYPE_CREDIT, 700), (ENTRY_TYPE_DEBIT, 8_200)]
    }

    #[test]
    fn canonical_message_layout_is_stable() {
        let msg = canonical_message(7, ENTRY_TYPE_DEBIT, 2_500, -1, &[0xab; 32]);
        assert_eq!(&msg[0..8], b"LEDGERv1");
        assert_eq!(&msg[8..16], &7i64.to_be_bytes());
        assert_eq!(msg[16], ENTRY_TYPE_DEBIT);
        assert_eq!(&msg[17..25], &2_500u64.to_be_bytes());
        assert_eq!(&msg[25..33], &[0xff; 8]);
        assert_eq!(&msg[33..], &[0xab; 32]);
    }

    #[test]
    fn hash_is_deterministic_and_bound_to_every_field() {
        let base = entry_hash(KEY, 1, ENTRY_TYPE_CREDIT, 100, 100, &GENESIS_HASH).unwrap();
        assert_eq!(base, entry_hash(KEY, 1, ENTRY_TYPE_CREDIT, 100, 100, &GENESIS_HASH).unwrap());
        for other in [
            entry_hash(KEY, 2, ENTRY_TYPE_CREDIT, 100, 100, &GENESIS_HASH).unwrap(),
            entry_hash(KEY, 1, ENTRY_TYPE_DEBIT, 100, 100, &GENESIS_HASH).unwrap(),
            entry_hash(KEY, 1, ENTRY_TYPE_CREDIT, 101, 100, &GENESIS_HASH).unwrap(),
            entry_hash(KEY, 1, ENTRY_TYPE_CREDIT, 100, 101, &GENESIS_HASH).unwrap(),
            entry_hash(KEY, 1, ENTRY_TYPE_CREDIT, 100, 100, &[1; 32]).unwrap(),
            entry_hash(b"other-key", 1, ENTRY_TYPE_CREDIT, 100, 100, &GENESIS_HASH).unwrap(),
        ] {
            assert_ne!(base, other);
        }
    }

    #[test]
    fn rejects_invalid_input() {
        assert_eq!(entry_hash(b"", 1, ENTRY_TYPE_CREDIT, 1, 1, &GENESIS_HASH), Err(LE_ERR_EMPTY_KEY));
        assert_eq!(entry_hash(KEY, 1, 9, 1, 1, &GENESIS_HASH), Err(LE_ERR_INVALID_TYPE));
        assert_eq!(apply_entry(i64::MAX, ENTRY_TYPE_CREDIT, 1), Err(LE_ERR_OVERFLOW));
        assert_eq!(apply_entry(0, ENTRY_TYPE_CREDIT, u64::MAX), Err(LE_ERR_OVERFLOW));
    }

    #[test]
    fn valid_chain_verifies() {
        let entries = chain(42, &ops());
        let out = verify_batch(KEY, 42, &entries, 0, &GENESIS_HASH);
        assert_eq!(out.status, LE_OK);
        assert_eq!(out.final_balance, 0);
        assert_eq!(out.last_hash, entries.last().unwrap().hash);
    }

    #[test]
    fn chunked_verification_matches_full_verification() {
        let entries = chain(42, &ops());
        let first = verify_batch(KEY, 42, &entries[..2], 0, &GENESIS_HASH);
        let second = verify_batch(KEY, 42, &entries[2..], first.final_balance, &first.last_hash);
        let full = verify_batch(KEY, 42, &entries, 0, &GENESIS_HASH);
        assert_eq!((second.status, second.final_balance, second.last_hash), (full.status, full.final_balance, full.last_hash));
    }

    #[test]
    fn detects_tampering() {
        let entries = chain(42, &ops());

        let mut amount_and_balance = entries.clone(); // atacante ajusta valor e saldo de forma coerente
        amount_and_balance[1].amount_cents = 1;
        amount_and_balance[1].balance_after_cents = 9_999;
        let out = verify_batch(KEY, 42, &amount_and_balance, 0, &GENESIS_HASH);
        assert_eq!((out.status, out.failed_index), (LE_HASH_MISMATCH, 1));

        let mut balance_only = entries.clone();
        balance_only[2].balance_after_cents += 1;
        let out = verify_batch(KEY, 42, &balance_only, 0, &GENESIS_HASH);
        assert_eq!((out.status, out.failed_index), (LE_BALANCE_MISMATCH, 2));

        let mut removed = entries.clone();
        removed.remove(1);
        assert_ne!(verify_batch(KEY, 42, &removed, 0, &GENESIS_HASH).status, LE_OK);

        let mut swapped = entries.clone();
        swapped.swap(1, 2);
        assert_ne!(verify_batch(KEY, 42, &swapped, 0, &GENESIS_HASH).status, LE_OK);

        let other_wallet = verify_batch(KEY, 43, &entries, 0, &GENESIS_HASH);
        assert_eq!((other_wallet.status, other_wallet.failed_index), (LE_HASH_MISMATCH, 0));

        let wrong_key = verify_batch(b"forged-key", 42, &entries, 0, &GENESIS_HASH);
        assert_eq!((wrong_key.status, wrong_key.failed_index), (LE_HASH_MISMATCH, 0));
    }

    #[test]
    fn extern_functions_match_safe_core() {
        let entries = chain(42, &ops());
        let mut out = [0u8; 32];
        let code = unsafe {
            compute_entry_hash(42, 10_000, 10_000, ENTRY_TYPE_CREDIT, std::ptr::null(), KEY.as_ptr(), KEY.len(), out.as_mut_ptr())
        };
        assert_eq!(code, LE_OK);
        assert_eq!(out, entries[0].hash);

        let amounts: Vec<u8> = entries.iter().flat_map(|e| e.amount_cents.to_ne_bytes()).collect();
        let types: Vec<u8> = entries.iter().map(|e| e.entry_type).collect();
        let balances: Vec<u8> = entries.iter().flat_map(|e| e.balance_after_cents.to_ne_bytes()).collect();
        let hashes: Vec<u8> = entries.iter().flat_map(|e| e.hash).collect();
        let (mut final_balance, mut last_hash, mut failed) = (-1i64, [0u8; 32], usize::MAX);

        let code = unsafe {
            verify_ledger_batch(
                42, entries.len(), amounts.as_ptr(), types.as_ptr(), balances.as_ptr(), hashes.as_ptr(),
                KEY.as_ptr(), KEY.len(), 0, std::ptr::null(), &mut final_balance, last_hash.as_mut_ptr(), &mut failed,
            )
        };
        assert_eq!((code, final_balance, failed), (LE_OK, 0, entries.len()));
        assert_eq!(last_hash, entries.last().unwrap().hash);
    }

    #[test]
    fn extern_functions_reject_null_pointers() {
        let code = unsafe { compute_entry_hash(1, 1, 1, ENTRY_TYPE_CREDIT, std::ptr::null(), KEY.as_ptr(), KEY.len(), std::ptr::null_mut()) };
        assert_eq!(code, LE_ERR_NULL_POINTER);

        let (mut b, mut h, mut f) = (0i64, [0u8; 32], 0usize);
        let code = unsafe {
            verify_ledger_batch(1, 1, std::ptr::null(), std::ptr::null(), std::ptr::null(), std::ptr::null(),
                KEY.as_ptr(), KEY.len(), 0, std::ptr::null(), &mut b, h.as_mut_ptr(), &mut f)
        };
        assert_eq!(code, LE_ERR_NULL_POINTER);

        let code = unsafe {
            verify_ledger_batch(1, 0, std::ptr::null(), std::ptr::null(), std::ptr::null(), std::ptr::null(),
                KEY.as_ptr(), KEY.len(), 77, std::ptr::null(), &mut b, h.as_mut_ptr(), &mut f)
        };
        assert_eq!((code, b, h), (LE_OK, 77, GENESIS_HASH), "lote vazio devolve o estado inicial");
    }
}
