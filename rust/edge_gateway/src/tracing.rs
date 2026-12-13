//! W3C Trace Context (`traceparent`): continua o trace recebido ou inicia um novo.
//!
//! Formato: `00-<trace-id 32 hex>-<parent-id 16 hex>-<flags 2 hex>`, hex minúsculo, ids não nulos.
//! O gateway participa do trace: mantém o `trace-id` e envia ao upstream um `parent-id` próprio
//! (o span da borda). `tracestate` só é repassado quando o `traceparent` recebido é válido.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct TraceParent {
    pub version: u8,
    pub trace_id: [u8; 16],
    pub parent_id: [u8; 8],
    pub flags: u8,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Trace {
    pub trace_id: [u8; 16],
    pub span_id: [u8; 8],
    pub flags: u8,
    /// `true` quando o trace veio de um `traceparent` válido do cliente.
    pub inherited: bool,
}

const SAMPLED: u8 = 0x01;

pub fn parse_traceparent(value: &[u8]) -> Option<TraceParent> {
    if value.len() < 55 || value[2] != b'-' || value[35] != b'-' || value[52] != b'-' {
        return None;
    }
    let version = hex_array::<1>(&value[0..2])?[0];
    // Versão 0xff é inválida; a 00 tem tamanho fixo; versões futuras só podem acrescentar campos.
    if version == 0xff || (version == 0 && value.len() != 55) || (value.len() > 55 && value[55] != b'-') {
        return None;
    }
    let trace_id = hex_array::<16>(&value[3..35])?;
    let parent_id = hex_array::<8>(&value[36..52])?;
    let flags = hex_array::<1>(&value[53..55])?[0];
    if trace_id == [0; 16] || parent_id == [0; 8] {
        return None;
    }
    Some(TraceParent { version, trace_id, parent_id, flags })
}

impl Trace {
    /// `random` fornece bits aleatórios (64 por chamada) para ids novos.
    pub fn from_header(header: Option<&[u8]>, mut random: impl FnMut() -> u64) -> Self {
        let span_id = non_zero::<8>(&mut random);
        match header.and_then(parse_traceparent) {
            Some(parent) => Self { trace_id: parent.trace_id, span_id, flags: parent.flags, inherited: true },
            None => Self { trace_id: non_zero::<16>(&mut random), span_id, flags: SAMPLED, inherited: false },
        }
    }

    pub fn trace_id_hex(&self) -> String {
        hex(&self.trace_id)
    }

    /// `traceparent` a enviar ao upstream (sempre na versão 00, que é a que este gateway emite).
    pub fn traceparent(&self) -> String {
        format!("00-{}-{}-{:02x}", hex(&self.trace_id), hex(&self.span_id), self.flags)
    }
}

fn non_zero<const N: usize>(random: &mut impl FnMut() -> u64) -> [u8; N] {
    loop {
        let mut out = [0u8; N];
        for chunk in out.chunks_mut(8) {
            chunk.copy_from_slice(&random().to_be_bytes()[..chunk.len()]);
        }
        if out != [0; N] {
            return out;
        }
    }
}

fn hex_array<const N: usize>(text: &[u8]) -> Option<[u8; N]> {
    let nibble = |c: u8| match c {
        b'0'..=b'9' => Some(c - b'0'),
        b'a'..=b'f' => Some(c - b'a' + 10),
        _ => None, // W3C exige hex minúsculo
    };
    if text.len() != N * 2 {
        return None;
    }
    let mut out = [0u8; N];
    for (i, pair) in text.chunks_exact(2).enumerate() {
        out[i] = (nibble(pair[0])? << 4) | nibble(pair[1])?;
    }
    Some(out)
}

fn hex(bytes: &[u8]) -> String {
    const DIGITS: &[u8; 16] = b"0123456789abcdef";
    bytes.iter().flat_map(|b| [DIGITS[usize::from(b >> 4)], DIGITS[usize::from(b & 0x0f)]]).map(char::from).collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    const VALID: &str = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01";

    fn counter() -> impl FnMut() -> u64 {
        let mut n = 0u64;
        move || {
            n += 1;
            n
        }
    }

    #[test]
    fn parses_the_w3c_example() {
        let parsed = parse_traceparent(VALID.as_bytes()).unwrap();
        assert_eq!(hex(&parsed.trace_id), "4bf92f3577b34da6a3ce929d0e0e4736");
        assert_eq!(hex(&parsed.parent_id), "00f067aa0ba902b7");
        assert_eq!((parsed.version, parsed.flags), (0, 1));
    }

    #[test]
    fn rejects_invalid_values() {
        for bad in [
            "",
            "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7",
            "00-4BF92F3577B34DA6A3CE929D0E0E4736-00f067aa0ba902b7-01", // maiúsculas
            "00-00000000000000000000000000000000-00f067aa0ba902b7-01", // trace-id nulo
            "00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01", // parent-id nulo
            "ff-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01", // versão proibida
            "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-extra", // v00 com campos extras
            "00_4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01",
            "00-4bf92f3577b34da6a3ce929d0e0e473g-00f067aa0ba902b7-01",
        ] {
            assert!(parse_traceparent(bad.as_bytes()).is_none(), "{bad:?}");
        }
        assert!(parse_traceparent(b"01-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-futuro").is_some());
    }

    #[test]
    fn continues_a_valid_trace_with_a_new_span() {
        let trace = Trace::from_header(Some(VALID.as_bytes()), counter());
        assert!(trace.inherited);
        assert_eq!(trace.trace_id_hex(), "4bf92f3577b34da6a3ce929d0e0e4736");
        let out = trace.traceparent();
        assert!(out.starts_with("00-4bf92f3577b34da6a3ce929d0e0e4736-") && out.ends_with("-01"));
        assert_ne!(&out[36..52], "00f067aa0ba902b7", "a borda é o novo parent do upstream");
        assert!(parse_traceparent(out.as_bytes()).is_some());
    }

    #[test]
    fn starts_a_new_sampled_trace_when_missing_or_invalid() {
        for header in [None, Some(&b"lixo"[..])] {
            let trace = Trace::from_header(header, counter());
            assert!(!trace.inherited);
            assert_eq!(trace.flags, SAMPLED);
            let out = trace.traceparent();
            assert_eq!(out.len(), 55);
            assert!(parse_traceparent(out.as_bytes()).is_some(), "{out}");
        }
    }

    #[test]
    fn never_emits_all_zero_ids() {
        let mut calls = 0;
        let trace = Trace::from_header(None, || {
            calls += 1;
            if calls <= 3 { 0 } else { 7 }
        });
        assert_ne!(trace.span_id, [0; 8]);
        assert_ne!(trace.trace_id, [0; 16]);
    }
}
