//! ledger_engine — encadeamento HMAC-SHA256 tamper-evident dos lançamentos do ledger.
//!
//! Cada lançamento é assinado com `HMAC-SHA256(chave[key_version], mensagem_canônica)`, onde a
//! mensagem inclui o hash do lançamento anterior da mesma carteira. Alterar, remover ou reordenar
//! qualquer lançamento quebra todos os hashes seguintes, e forjar um hash válido exige a chave.
//!
//! Mensagem canônica (inteiros em big-endian):
//! `"LEDGERv2" | key_version u16 | wallet_id i64 | type u8 | amount_cents u64 |
//!  balance_after_cents i64 | len(reference_id) u16 | reference_id | previous_hash [32]`
//! O primeiro lançamento de uma carteira usa `previous_hash` = 32 bytes zero. `key_version` entra na
//! mensagem para que um lançamento não possa ser reetiquetado com outra versão de chave.
//!
//! A mesma mensagem é reproduzida em PHP (`RustLedgerBridge`) para o fallback sem FFI.

pub mod sha256;

use sha256::{DIGEST_LEN, constant_time_eq, hmac_sha256_parts};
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
pub const LE_ERR_INVALID_REFERENCE: i32 = -5;
pub const LE_ERR_INVALID_OFFSETS: i32 = -6;
pub const LE_ERR_PANIC: i32 = -99;

pub const ABI_VERSION: u32 = 2;
const DOMAIN_TAG: &[u8; 8] = b"LEDGERv2";
pub const MAX_REFERENCE_LEN: usize = u16::MAX as usize;
pub const GENESIS_HASH: [u8; DIGEST_LEN] = [0; DIGEST_LEN];

pub type Hash = [u8; DIGEST_LEN];

/// Campos assinados de um lançamento.
#[derive(Clone, Copy, Debug)]
pub struct Entry<'a> {
    pub entry_type: u8,
    pub amount_cents: u64,
    pub balance_after_cents: i64,
    pub reference_id: &'a [u8],
}

/// Cabeçalho fixo da mensagem (até o comprimento do reference_id, inclusive).
fn message_header(key_version: u16, wallet_id: i64, entry: &Entry<'_>) -> Result<[u8; 37], i32> {
    let reference_len = u16::try_from(entry.reference_id.len()).map_err(|_| LE_ERR_INVALID_REFERENCE)?;
    let mut header = [0u8; 37];
    header[0..8].copy_from_slice(DOMAIN_TAG);
    header[8..10].copy_from_slice(&key_version.to_be_bytes());
    header[10..18].copy_from_slice(&wallet_id.to_be_bytes());
    header[18] = entry.entry_type;
    header[19..27].copy_from_slice(&entry.amount_cents.to_be_bytes());
    header[27..35].copy_from_slice(&entry.balance_after_cents.to_be_bytes());
    header[35..37].copy_from_slice(&reference_len.to_be_bytes());
    Ok(header)
}

/// Mensagem canônica completa (a assinatura a calcula em partes, sem esta alocação).
pub fn canonical_message(key_version: u16, wallet_id: i64, entry: &Entry<'_>, previous_hash: &Hash) -> Result<Vec<u8>, i32> {
    let header = message_header(key_version, wallet_id, entry)?;
    Ok([&header[..], entry.reference_id, previous_hash].concat())
}

pub fn entry_hash(key: &[u8], key_version: u16, wallet_id: i64, entry: &Entry<'_>, previous_hash: &Hash) -> Result<Hash, i32> {
    if key.is_empty() {
        return Err(LE_ERR_EMPTY_KEY);
    }
    if entry.entry_type != ENTRY_TYPE_CREDIT && entry.entry_type != ENTRY_TYPE_DEBIT {
        return Err(LE_ERR_INVALID_TYPE);
    }
    let header = message_header(key_version, wallet_id, entry)?;
    Ok(hmac_sha256_parts(key, &[&header, entry.reference_id, previous_hash]))
}

pub fn apply_entry(balance: i64, entry_type: u8, amount_cents: u64) -> Result<i64, i32> {
    let amount = i64::try_from(amount_cents).map_err(|_| LE_ERR_OVERFLOW)?;
    match entry_type {
        ENTRY_TYPE_CREDIT => balance.checked_add(amount).ok_or(LE_ERR_OVERFLOW),
        ENTRY_TYPE_DEBIT => balance.checked_sub(amount).ok_or(LE_ERR_OVERFLOW),
        _ => Err(LE_ERR_INVALID_TYPE),
    }
}

#[derive(Debug, PartialEq, Eq)]
pub struct BatchOutcome {
    pub status: i32,
    /// Índice do primeiro lançamento inválido (só significativo quando `status != LE_OK`).
    pub failed_index: usize,
    pub final_balance: i64,
    pub last_hash: Hash,
}

/// Revalida um lote contíguo da cadeia de uma carteira, todo assinado com a mesma versão de chave,
/// a partir de `initial_balance` e `initial_previous_hash` (permite verificar em lotes).
pub fn verify_batch(
    key: &[u8],
    key_version: u16,
    wallet_id: i64,
    entries: &[Entry<'_>],
    hashes: &[Hash],
    initial_balance: i64,
    initial_previous_hash: &Hash,
) -> BatchOutcome {
    debug_assert_eq!(entries.len(), hashes.len());
    let mut balance = initial_balance;
    let mut previous = *initial_previous_hash;

    for (index, (entry, stored)) in entries.iter().zip(hashes).enumerate() {
        let fail = |status| BatchOutcome { status, failed_index: index, final_balance: balance, last_hash: previous };

        let expected_balance = match apply_entry(balance, entry.entry_type, entry.amount_cents) {
            Ok(b) => b,
            Err(code) => return fail(code),
        };
        if expected_balance != entry.balance_after_cents {
            return fail(LE_BALANCE_MISMATCH);
        }

        let expected_hash = match entry_hash(key, key_version, wallet_id, entry, &previous) {
            Ok(h) => h,
            Err(code) => return fail(code),
        };
        if !constant_time_eq(&expected_hash, stored) {
            return fail(LE_HASH_MISMATCH);
        }

        balance = expected_balance;
        previous = *stored;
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

fn read_ne<const N: usize>(slice: &[u8], index: usize) -> [u8; N] {
    let mut out = [0u8; N];
    out.copy_from_slice(&slice[index * N..(index + 1) * N]);
    out
}

/// Divide `references` segundo `offsets` (`count + 1` u32 crescentes, de 0 até `references.len()`).
fn split_references<'a>(references: &'a [u8], offsets: &[u8], count: usize) -> Result<Vec<&'a [u8]>, i32> {
    let offset = |i| u32::from_ne_bytes(read_ne::<4>(offsets, i)) as usize;
    if offset(0) != 0 || offset(count) != references.len() {
        return Err(LE_ERR_INVALID_OFFSETS);
    }
    (0..count)
        .map(|i| {
            let (start, end) = (offset(i), offset(i + 1));
            references.get(start..end).ok_or(LE_ERR_INVALID_OFFSETS)
        })
        .collect()
}

/// Calcula o hash encadeado de um lançamento e grava 32 bytes em `out_hash`.
/// `previous_hash` nulo significa o primeiro lançamento da carteira.
///
/// # Safety
/// `reference_id`: `reference_id_len` bytes; `previous_hash`: nulo ou 32 bytes;
/// `secret_key`: `secret_key_len` bytes; `out_hash`: 32 bytes graváveis.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn compute_entry_hash(
    wallet_id: i64,
    key_version: u16,
    amount_cents: u64,
    balance_after_cents: i64,
    entry_type: u8,
    reference_id: *const u8,
    reference_id_len: usize,
    previous_hash: *const u8,
    secret_key: *const u8,
    secret_key_len: usize,
    out_hash: *mut u8,
) -> i32 {
    guard(|| {
        if out_hash.is_null() {
            return LE_ERR_NULL_POINTER;
        }
        let (Some(key), Some(reference_id)) =
            (unsafe { (bytes(secret_key, secret_key_len), bytes(reference_id, reference_id_len)) })
        else {
            return LE_ERR_NULL_POINTER;
        };
        let previous = unsafe { optional_hash(previous_hash) };
        let entry = Entry { entry_type, amount_cents, balance_after_cents, reference_id };

        match entry_hash(key, key_version, wallet_id, &entry, &previous) {
            Ok(hash) => {
                // SAFETY: `out_hash` não é nulo e o chamador garante 32 bytes graváveis.
                unsafe { std::ptr::copy_nonoverlapping(hash.as_ptr(), out_hash, DIGEST_LEN) };
                LE_OK
            }
            Err(code) => code,
        }
    })
}

/// Revalida `count` lançamentos consecutivos de uma carteira, todos com a mesma `key_version`.
///
/// Os vetores chegam como bytes crus (sem exigência de alinhamento), na ordem nativa da máquina:
/// `amounts` e `balances_after` com `count * 8` bytes, `types` com `count` bytes, `hashes` com
/// `count * 32` bytes, `reference_ids` concatenados (`reference_ids_len` bytes) e
/// `reference_offsets` com `(count + 1) * 4` bytes (u32). Retorna `LE_OK`, `LE_BALANCE_MISMATCH`,
/// `LE_HASH_MISMATCH` ou um erro negativo; em `out_failed_index` grava o índice do primeiro
/// lançamento inválido.
///
/// # Safety
/// Todos os ponteiros devem cobrir os tamanhos descritos; `initial_previous_hash` pode ser nulo;
/// as saídas devem ser graváveis (`out_last_hash` com 32 bytes).
#[unsafe(no_mangle)]
pub unsafe extern "C" fn verify_ledger_batch(
    wallet_id: i64,
    key_version: u16,
    count: usize,
    amounts: *const u8,
    types: *const u8,
    balances_after: *const u8,
    reference_ids: *const u8,
    reference_ids_len: usize,
    reference_offsets: *const u8,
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
        let previous = unsafe { optional_hash(initial_previous_hash) };
        let write = |outcome: &BatchOutcome| {
            // SAFETY: saídas validadas como não nulas; `out_last_hash` cobre 32 bytes.
            unsafe {
                *out_final_balance = outcome.final_balance;
                *out_failed_index = outcome.failed_index;
                std::ptr::copy_nonoverlapping(outcome.last_hash.as_ptr(), out_last_hash, DIGEST_LEN);
            }
            outcome.status
        };
        if count == 0 {
            return write(&BatchOutcome { status: LE_OK, failed_index: 0, final_balance: initial_balance, last_hash: previous });
        }

        let (Some(eight), Some(thirty_two), Some(offsets_len)) =
            (count.checked_mul(8), count.checked_mul(DIGEST_LEN), count.checked_add(1).and_then(|c| c.checked_mul(4)))
        else {
            return LE_ERR_OVERFLOW;
        };
        let (Some(amounts), Some(types), Some(balances), Some(references), Some(offsets), Some(hashes), Some(key)) = (unsafe {
            (
                bytes(amounts, eight),
                bytes(types, count),
                bytes(balances_after, eight),
                bytes(reference_ids, reference_ids_len),
                bytes(reference_offsets, offsets_len),
                bytes(hashes, thirty_two),
                bytes(secret_key, secret_key_len),
            )
        }) else {
            return LE_ERR_NULL_POINTER;
        };

        let references = match split_references(references, offsets, count) {
            Ok(references) => references,
            Err(code) => return code,
        };
        let entries: Vec<Entry<'_>> = (0..count)
            .map(|i| Entry {
                entry_type: types[i],
                amount_cents: u64::from_ne_bytes(read_ne::<8>(amounts, i)),
                balance_after_cents: i64::from_ne_bytes(read_ne::<8>(balances, i)),
                reference_id: references[i],
            })
            .collect();
        let stored: Vec<Hash> = (0..count).map(|i| read_ne::<DIGEST_LEN>(hashes, i)).collect();

        write(&verify_batch(key, key_version, wallet_id, &entries, &stored, initial_balance, &previous))
    })
}

/// Versão da ABI, para a ponte PHP recusar uma biblioteca incompatível.
#[unsafe(no_mangle)]
pub extern "C" fn ledger_engine_abi_version() -> u32 {
    ABI_VERSION
}

#[cfg(test)]
mod tests {
    use super::*;

    const KEY: &[u8] = b"test-secret-key-0123456789abcdef";
    const V: u16 = 1;

    struct Op {
        entry_type: u8,
        amount: u64,
        reference: String,
    }

    fn ops() -> Vec<Op> {
        [(ENTRY_TYPE_CREDIT, 10_000), (ENTRY_TYPE_DEBIT, 2_500), (ENTRY_TYPE_CREDIT, 700), (ENTRY_TYPE_DEBIT, 8_200)]
            .into_iter()
            .enumerate()
            .map(|(i, (entry_type, amount))| Op { entry_type, amount, reference: format!("0192f1c4-7b2a-7c3d-8e4f-5a6b7c8d9e0{i}") })
            .collect()
    }

    fn chain(wallet_id: i64, ops: &[Op]) -> (Vec<Entry<'_>>, Vec<Hash>) {
        let mut balance = 0i64;
        let mut previous = GENESIS_HASH;
        ops.iter()
            .map(|op| {
                balance = apply_entry(balance, op.entry_type, op.amount).unwrap();
                let entry = Entry { entry_type: op.entry_type, amount_cents: op.amount, balance_after_cents: balance, reference_id: op.reference.as_bytes() };
                previous = entry_hash(KEY, V, wallet_id, &entry, &previous).unwrap();
                (entry, previous)
            })
            .unzip()
    }

    fn entry(reference: &[u8]) -> Entry<'_> {
        Entry { entry_type: ENTRY_TYPE_CREDIT, amount_cents: 100, balance_after_cents: 100, reference_id: reference }
    }

    #[test]
    fn canonical_message_layout_is_stable() {
        let e = Entry { entry_type: ENTRY_TYPE_DEBIT, amount_cents: 2_500, balance_after_cents: -1, reference_id: b"ref" };
        let msg = canonical_message(0x0102, 7, &e, &[0xab; 32]).unwrap();
        assert_eq!(msg.len(), 37 + 3 + 32);
        assert_eq!(&msg[0..8], b"LEDGERv2");
        assert_eq!(&msg[8..10], &[0x01, 0x02]);
        assert_eq!(&msg[10..18], &7i64.to_be_bytes());
        assert_eq!(msg[18], ENTRY_TYPE_DEBIT);
        assert_eq!(&msg[19..27], &2_500u64.to_be_bytes());
        assert_eq!(&msg[27..35], &[0xff; 8]);
        assert_eq!(&msg[35..37], &[0, 3]);
        assert_eq!(&msg[37..40], b"ref");
        assert_eq!(&msg[40..], &[0xab; 32]);
        assert_eq!(
            entry_hash(KEY, 0x0102, 7, &e, &[0xab; 32]).unwrap(),
            sha256::hmac_sha256(KEY, &msg),
            "assinatura em partes = HMAC da mensagem canônica",
        );
    }

    #[test]
    fn hash_is_deterministic_and_bound_to_every_field() {
        let base = entry_hash(KEY, V, 1, &entry(b"r1"), &GENESIS_HASH).unwrap();
        assert_eq!(base, entry_hash(KEY, V, 1, &entry(b"r1"), &GENESIS_HASH).unwrap());
        let mutate = |f: fn(&mut Entry<'static>)| {
            let mut e = entry(b"r1");
            f(&mut e);
            entry_hash(KEY, V, 1, &e, &GENESIS_HASH).unwrap()
        };
        for other in [
            entry_hash(KEY, V, 2, &entry(b"r1"), &GENESIS_HASH).unwrap(),
            entry_hash(KEY, 2, 1, &entry(b"r1"), &GENESIS_HASH).unwrap(),
            entry_hash(KEY, V, 1, &entry(b"r2"), &GENESIS_HASH).unwrap(),
            entry_hash(KEY, V, 1, &entry(b""), &GENESIS_HASH).unwrap(),
            entry_hash(KEY, V, 1, &entry(b"r1"), &[1; 32]).unwrap(),
            entry_hash(b"other-key", V, 1, &entry(b"r1"), &GENESIS_HASH).unwrap(),
            mutate(|e| e.entry_type = ENTRY_TYPE_DEBIT),
            mutate(|e| e.amount_cents = 101),
            mutate(|e| e.balance_after_cents = 101),
        ] {
            assert_ne!(base, other);
        }
    }

    #[test]
    fn length_prefix_prevents_field_boundary_ambiguity() {
        // Sem o prefixo, mover um byte do reference_id para o início do previous_hash poderia colidir.
        let a = canonical_message(V, 1, &entry(b"ab"), &GENESIS_HASH).unwrap();
        let b = canonical_message(V, 1, &entry(b"a"), &GENESIS_HASH).unwrap();
        assert_ne!(a[..a.len() - 32], b[..b.len() - 32]);
    }

    #[test]
    fn rejects_invalid_input() {
        assert_eq!(entry_hash(b"", V, 1, &entry(b"r"), &GENESIS_HASH), Err(LE_ERR_EMPTY_KEY));
        let mut bad = entry(b"r");
        bad.entry_type = 9;
        assert_eq!(entry_hash(KEY, V, 1, &bad, &GENESIS_HASH), Err(LE_ERR_INVALID_TYPE));
        let long = vec![b'x'; MAX_REFERENCE_LEN + 1];
        assert_eq!(entry_hash(KEY, V, 1, &entry(&long), &GENESIS_HASH), Err(LE_ERR_INVALID_REFERENCE));
        assert!(entry_hash(KEY, V, 1, &entry(&long[..MAX_REFERENCE_LEN]), &GENESIS_HASH).is_ok());
        assert_eq!(apply_entry(i64::MAX, ENTRY_TYPE_CREDIT, 1), Err(LE_ERR_OVERFLOW));
        assert_eq!(apply_entry(0, ENTRY_TYPE_CREDIT, u64::MAX), Err(LE_ERR_OVERFLOW));
    }

    #[test]
    fn valid_chain_verifies_and_chunks_match() {
        let ops = ops();
        let (entries, hashes) = chain(42, &ops);
        let full = verify_batch(KEY, V, 42, &entries, &hashes, 0, &GENESIS_HASH);
        assert_eq!((full.status, full.final_balance, full.last_hash), (LE_OK, 0, *hashes.last().unwrap()));

        let first = verify_batch(KEY, V, 42, &entries[..2], &hashes[..2], 0, &GENESIS_HASH);
        let second = verify_batch(KEY, V, 42, &entries[2..], &hashes[2..], first.final_balance, &first.last_hash);
        assert_eq!((second.status, second.final_balance, second.last_hash), (full.status, full.final_balance, full.last_hash));
    }

    #[test]
    fn rotated_keys_verify_segment_by_segment() {
        let ops = ops();
        let mut balance = 0i64;
        let mut previous = GENESIS_HASH;
        let mut signed = Vec::new();
        for (i, op) in ops.iter().enumerate() {
            let (key, version): (&[u8], u16) = if i < 2 { (KEY, 1) } else { (b"rotated-key", 2) };
            balance = apply_entry(balance, op.entry_type, op.amount).unwrap();
            let e = Entry { entry_type: op.entry_type, amount_cents: op.amount, balance_after_cents: balance, reference_id: op.reference.as_bytes() };
            previous = entry_hash(key, version, 9, &e, &previous).unwrap();
            signed.push((e, previous));
        }
        let (entries, hashes): (Vec<_>, Vec<_>) = signed.into_iter().unzip();

        let v1 = verify_batch(KEY, 1, 9, &entries[..2], &hashes[..2], 0, &GENESIS_HASH);
        let v2 = verify_batch(b"rotated-key", 2, 9, &entries[2..], &hashes[2..], v1.final_balance, &v1.last_hash);
        assert_eq!((v1.status, v2.status, v2.final_balance), (LE_OK, LE_OK, 0));

        let relabeled = verify_batch(KEY, 2, 9, &entries[..2], &hashes[..2], 0, &GENESIS_HASH);
        assert_eq!((relabeled.status, relabeled.failed_index), (LE_HASH_MISMATCH, 0), "versão faz parte da assinatura");
    }

    #[test]
    fn detects_tampering() {
        let ops = ops();
        let (entries, hashes) = chain(42, &ops);
        let check = |e: &[Entry<'_>], h: &[Hash]| {
            let out = verify_batch(KEY, V, 42, e, h, 0, &GENESIS_HASH);
            (out.status, out.failed_index)
        };

        let mut amount_and_balance = entries.clone(); // atacante ajusta valor e saldo de forma coerente
        amount_and_balance[1].amount_cents = 1;
        amount_and_balance[1].balance_after_cents = 9_999;
        assert_eq!(check(&amount_and_balance, &hashes), (LE_HASH_MISMATCH, 1));

        let mut reference = entries.clone();
        reference[2].reference_id = b"0192f1c4-7b2a-7c3d-8e4f-5a6b7c8d9eff";
        assert_eq!(check(&reference, &hashes), (LE_HASH_MISMATCH, 2));

        let mut balance_only = entries.clone();
        balance_only[2].balance_after_cents += 1;
        assert_eq!(check(&balance_only, &hashes), (LE_BALANCE_MISMATCH, 2));

        let (mut removed_e, mut removed_h) = (entries.clone(), hashes.clone());
        removed_e.remove(1);
        removed_h.remove(1);
        assert_ne!(check(&removed_e, &removed_h).0, LE_OK);

        let (mut swapped_e, mut swapped_h) = (entries.clone(), hashes.clone());
        swapped_e.swap(1, 2);
        swapped_h.swap(1, 2);
        assert_ne!(check(&swapped_e, &swapped_h).0, LE_OK);

        assert_eq!(verify_batch(KEY, V, 43, &entries, &hashes, 0, &GENESIS_HASH).status, LE_HASH_MISMATCH);
        assert_eq!(verify_batch(b"forged-key", V, 42, &entries, &hashes, 0, &GENESIS_HASH).status, LE_HASH_MISMATCH);
    }

    struct Packed {
        amounts: Vec<u8>,
        types: Vec<u8>,
        balances: Vec<u8>,
        references: Vec<u8>,
        offsets: Vec<u8>,
        hashes: Vec<u8>,
    }

    fn pack(entries: &[Entry<'_>], hashes: &[Hash]) -> Packed {
        let mut offsets = 0u32.to_ne_bytes().to_vec();
        let mut references = Vec::new();
        for e in entries {
            references.extend_from_slice(e.reference_id);
            offsets.extend_from_slice(&(references.len() as u32).to_ne_bytes());
        }
        Packed {
            amounts: entries.iter().flat_map(|e| e.amount_cents.to_ne_bytes()).collect(),
            types: entries.iter().map(|e| e.entry_type).collect(),
            balances: entries.iter().flat_map(|e| e.balance_after_cents.to_ne_bytes()).collect(),
            references,
            offsets,
            hashes: hashes.iter().flatten().copied().collect(),
        }
    }

    fn call_verify(count: usize, p: &Packed) -> (i32, i64, Hash, usize) {
        let (mut final_balance, mut last_hash, mut failed) = (-1i64, [0u8; 32], usize::MAX);
        let code = unsafe {
            verify_ledger_batch(
                42, V, count, p.amounts.as_ptr(), p.types.as_ptr(), p.balances.as_ptr(),
                p.references.as_ptr(), p.references.len(), p.offsets.as_ptr(), p.hashes.as_ptr(),
                KEY.as_ptr(), KEY.len(), 0, std::ptr::null(), &mut final_balance, last_hash.as_mut_ptr(), &mut failed,
            )
        };
        (code, final_balance, last_hash, failed)
    }

    #[test]
    fn extern_functions_match_safe_core() {
        let ops = ops();
        let (entries, hashes) = chain(42, &ops);
        let reference = entries[0].reference_id;
        let mut out = [0u8; 32];
        let code = unsafe {
            compute_entry_hash(
                42, V, 10_000, 10_000, ENTRY_TYPE_CREDIT, reference.as_ptr(), reference.len(),
                std::ptr::null(), KEY.as_ptr(), KEY.len(), out.as_mut_ptr(),
            )
        };
        assert_eq!((code, out), (LE_OK, hashes[0]));

        let packed = pack(&entries, &hashes);
        assert_eq!(call_verify(entries.len(), &packed), (LE_OK, 0, hashes[3], entries.len()));

        let mut tampered = pack(&entries, &hashes);
        tampered.references[40] ^= 1; // um byte do 2º reference_id
        let (code, _, _, failed) = call_verify(entries.len(), &tampered);
        assert_eq!((code, failed), (LE_HASH_MISMATCH, 1));
    }

    #[test]
    fn extern_functions_reject_invalid_buffers() {
        let ops = ops();
        let (entries, hashes) = chain(42, &ops);

        let mut bad_offsets = pack(&entries, &hashes);
        bad_offsets.offsets[4..8].copy_from_slice(&999u32.to_ne_bytes());
        assert_eq!(call_verify(entries.len(), &bad_offsets).0, LE_ERR_INVALID_OFFSETS);

        let mut wrong_total = pack(&entries, &hashes);
        wrong_total.references.pop();
        assert_eq!(call_verify(entries.len(), &wrong_total).0, LE_ERR_INVALID_OFFSETS);

        let code = unsafe {
            compute_entry_hash(1, V, 1, 1, ENTRY_TYPE_CREDIT, std::ptr::null(), 3, std::ptr::null(), KEY.as_ptr(), KEY.len(), [0u8; 32].as_mut_ptr())
        };
        assert_eq!(code, LE_ERR_NULL_POINTER);

        let (mut b, mut h, mut f) = (0i64, [0u8; 32], 0usize);
        let null = std::ptr::null();
        let code = unsafe {
            verify_ledger_batch(1, V, 1, null, null, null, null, 0, null, null, KEY.as_ptr(), KEY.len(), 0, null, &mut b, h.as_mut_ptr(), &mut f)
        };
        assert_eq!(code, LE_ERR_NULL_POINTER);

        let code = unsafe {
            verify_ledger_batch(1, V, 0, null, null, null, null, 0, null, null, KEY.as_ptr(), KEY.len(), 77, null, &mut b, h.as_mut_ptr(), &mut f)
        };
        assert_eq!((code, b, h), (LE_OK, 77, GENESIS_HASH), "lote vazio devolve o estado inicial");
    }
}
