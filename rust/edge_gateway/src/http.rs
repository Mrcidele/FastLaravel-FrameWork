//! Parser mínimo e estrito de requisições HTTP/1.x (somente o necessário para um proxy reverso).
//!
//! Rejeita tudo que é ambíguo entre proxy e upstream (request smuggling): `Transfer-Encoding` no
//! pedido, `Content-Length` divergente, obs-fold, caracteres de controle e target fora do origin-form.

use std::io::{self, Read};
use std::time::Instant;

#[derive(Debug)]
pub struct Header {
    pub name: String,
    pub value: Vec<u8>,
}

#[derive(Debug)]
pub struct Request {
    pub method: String,
    pub target: String,
    pub minor_version: u8,
    pub headers: Vec<Header>,
    pub content_length: usize,
}

#[derive(Debug, PartialEq, Eq)]
pub enum ParseError {
    /// Conexão fechada antes de qualquer byte (não gera resposta).
    Closed,
    Timeout,
    HeadTooLarge,
    BodyTooLarge,
    Malformed(&'static str),
    UnsupportedTransferEncoding,
}

impl ParseError {
    pub fn status(&self) -> Option<(u16, &'static str)> {
        match self {
            Self::Closed => None,
            Self::Timeout => Some((408, "Tempo limite para envio da requisição excedido.")),
            Self::HeadTooLarge => Some((431, "Cabeçalhos da requisição muito grandes.")),
            Self::BodyTooLarge => Some((413, "Corpo da requisição muito grande.")),
            Self::Malformed(reason) => Some((400, reason)),
            Self::UnsupportedTransferEncoding => Some((501, "Transfer-Encoding não suportado; envie Content-Length.")),
        }
    }
}

impl Request {
    pub fn header(&self, name: &str) -> Option<&[u8]> {
        self.headers.iter().find(|h| h.name.eq_ignore_ascii_case(name)).map(|h| h.value.as_slice())
    }

    pub fn path(&self) -> &str {
        self.target.split_once('?').map_or(self.target.as_str(), |(path, _)| path)
    }

    /// Caminho decodificado e sem barras finais, como o roteador do Laravel o compara.
    pub fn normalized_path(&self) -> Vec<u8> {
        let mut decoded = percent_decode(self.path().as_bytes());
        while decoded.len() > 1 && decoded.last() == Some(&b'/') {
            decoded.pop();
        }
        decoded
    }

    pub fn expects_continue(&self) -> bool {
        self.header("expect").is_some_and(|v| v.eq_ignore_ascii_case(b"100-continue"))
    }
}

/// Lê até o fim do cabeçalho (`\r\n\r\n`). Devolve o cabeçalho e os bytes do corpo já lidos.
pub fn read_head(stream: &mut impl Read, max: usize, deadline: Instant) -> Result<(Vec<u8>, Vec<u8>), ParseError> {
    let mut buf = Vec::with_capacity(1024);
    let mut chunk = [0u8; 4096];
    loop {
        if Instant::now() >= deadline {
            return Err(ParseError::Timeout);
        }
        let n = match stream.read(&mut chunk) {
            Ok(0) if buf.is_empty() => return Err(ParseError::Closed),
            Ok(0) => return Err(ParseError::Malformed("Requisição incompleta.")),
            Ok(n) => n,
            Err(e) if e.kind() == io::ErrorKind::Interrupted => continue,
            Err(e) if matches!(e.kind(), io::ErrorKind::WouldBlock | io::ErrorKind::TimedOut) => {
                return Err(ParseError::Timeout);
            }
            Err(_) => return Err(ParseError::Closed),
        };
        let search_from = buf.len().saturating_sub(3);
        buf.extend_from_slice(&chunk[..n]);
        if let Some(pos) = find(&buf[search_from..], b"\r\n\r\n") {
            let end = search_from + pos + 4;
            if end > max {
                return Err(ParseError::HeadTooLarge);
            }
            let rest = buf.split_off(end);
            return Ok((buf, rest));
        }
        if buf.len() > max {
            return Err(ParseError::HeadTooLarge);
        }
    }
}

pub fn parse_request(head: &[u8], max_body: usize) -> Result<Request, ParseError> {
    let head = head.strip_suffix(b"\r\n\r\n").ok_or(ParseError::Malformed("Cabeçalho sem terminador."))?;
    let mut lines = split_crlf(head);

    let line = lines.next().ok_or(ParseError::Malformed("Linha de requisição ausente."))?;
    let mut parts = line.split(|&c| c == b' ');
    let (Some(method), Some(target), Some(version), None) = (parts.next(), parts.next(), parts.next(), parts.next()) else {
        return Err(ParseError::Malformed("Linha de requisição inválida."));
    };
    if method.is_empty() || !method.iter().all(|&c| is_tchar(c)) {
        return Err(ParseError::Malformed("Método inválido."));
    }
    if target.first() != Some(&b'/') || !target.iter().all(|&c| (0x21..=0x7e).contains(&c)) {
        return Err(ParseError::Malformed("Alvo da requisição inválido."));
    }
    let minor_version = match version {
        b"HTTP/1.1" => 1,
        b"HTTP/1.0" => 0,
        _ => return Err(ParseError::Malformed("Versão HTTP não suportada.")),
    };

    let mut headers = Vec::new();
    for line in lines {
        let colon = line.iter().position(|&c| c == b':').ok_or(ParseError::Malformed("Cabeçalho inválido."))?;
        let (name, value) = (&line[..colon], &line[colon + 1..]);
        if name.is_empty() || !name.iter().all(|&c| is_tchar(c)) {
            return Err(ParseError::Malformed("Nome de cabeçalho inválido."));
        }
        let value = value.trim_ascii();
        if value.iter().any(|&c| (c < 0x20 && c != b'\t') || c == 0x7f) {
            return Err(ParseError::Malformed("Valor de cabeçalho inválido."));
        }
        headers.push(Header { name: String::from_utf8_lossy(name).into_owned(), value: value.to_vec() });
    }

    let has = |n: &str| headers.iter().any(|h| h.name.eq_ignore_ascii_case(n));
    let mut lengths = headers.iter().filter(|h| h.name.eq_ignore_ascii_case("content-length")).map(|h| h.value.as_slice());

    let content_length = match lengths.next() {
        None => 0,
        Some(first) => {
            if lengths.any(|other| other != first) {
                return Err(ParseError::Malformed("Content-Length divergente."));
            }
            parse_length(first)?
        }
    };
    if has("transfer-encoding") {
        return Err(if has("content-length") {
            ParseError::Malformed("Content-Length e Transfer-Encoding juntos.")
        } else {
            ParseError::UnsupportedTransferEncoding
        });
    }
    if minor_version == 1 && headers.iter().filter(|h| h.name.eq_ignore_ascii_case("host")).count() != 1 {
        return Err(ParseError::Malformed("Cabeçalho Host ausente ou duplicado."));
    }
    if content_length > max_body {
        return Err(ParseError::BodyTooLarge);
    }

    Ok(Request {
        method: String::from_utf8_lossy(method).into_owned(),
        target: String::from_utf8_lossy(target).into_owned(),
        minor_version,
        headers,
        content_length,
    })
}

fn parse_length(value: &[u8]) -> Result<usize, ParseError> {
    if value.is_empty() || value.len() > 18 || !value.iter().all(u8::is_ascii_digit) {
        return Err(ParseError::Malformed("Content-Length inválido."));
    }
    value.iter().try_fold(0usize, |acc, &d| acc.checked_mul(10)?.checked_add(usize::from(d - b'0')))
        .ok_or(ParseError::Malformed("Content-Length inválido."))
}

fn split_crlf(data: &[u8]) -> impl Iterator<Item = &[u8]> {
    let mut rest = Some(data);
    std::iter::from_fn(move || {
        let current = rest?;
        match find(current, b"\r\n") {
            Some(pos) => {
                rest = Some(&current[pos + 2..]);
                Some(&current[..pos])
            }
            None => {
                rest = None;
                Some(current)
            }
        }
    })
}

pub fn find(haystack: &[u8], needle: &[u8]) -> Option<usize> {
    haystack.windows(needle.len()).position(|w| w == needle)
}

fn is_tchar(c: u8) -> bool {
    c.is_ascii_alphanumeric() || b"!#$%&'*+-.^_`|~".contains(&c)
}

fn percent_decode(input: &[u8]) -> Vec<u8> {
    let hex = |c: u8| (c as char).to_digit(16).map(|d| d as u8);
    let mut out = Vec::with_capacity(input.len());
    let mut i = 0;
    while i < input.len() {
        if input[i] == b'%' {
            if let (Some(h), Some(l)) = (input.get(i + 1).copied().and_then(hex), input.get(i + 2).copied().and_then(hex)) {
                out.push((h << 4) | l);
                i += 3;
                continue;
            }
        }
        out.push(input[i]);
        i += 1;
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::Duration;

    fn parse(raw: &str) -> Result<Request, ParseError> {
        parse_request(raw.as_bytes(), 1024)
    }

    #[test]
    fn parses_a_valid_request() {
        let req = parse("POST /api/v1/transfers/?x=1 HTTP/1.1\r\nHost: a\r\nIdempotency-Key:  abc \r\nContent-Length: 12\r\n\r\n").unwrap();
        assert_eq!((req.method.as_str(), req.path(), req.content_length), ("POST", "/api/v1/transfers/", 12));
        assert_eq!(req.header("idempotency-key"), Some(&b"abc"[..]));
        assert_eq!(req.normalized_path(), b"/api/v1/transfers");
    }

    #[test]
    fn decodes_percent_encoded_paths() {
        let req = parse("POST /api/v1/%74ransfers HTTP/1.1\r\nHost: a\r\n\r\n").unwrap();
        assert_eq!(req.normalized_path(), b"/api/v1/transfers");
    }

    #[test]
    fn rejects_smuggling_vectors_and_malformed_input() {
        let cases = [
            ("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 1\r\nTransfer-Encoding: chunked\r\n\r\n", 400),
            ("POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n", 501),
            ("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\n", 400),
            ("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: +1\r\n\r\n", 400),
            ("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 4096\r\n\r\n", 413),
            ("GET / HTTP/1.1\r\nHost: a\r\nX: a\r\n b\r\n\r\n", 400),
            ("GET / HTTP/1.1\r\nHost: a\r\nX : a\r\n\r\n", 400),
            ("GET / HTTP/1.1\r\nHost: a\r\nX: a\nY: b\r\n\r\n", 400),
            ("GET / HTTP/1.1\r\n\r\n", 400),
            ("GET / HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n", 400),
            ("GET http://evil/ HTTP/1.1\r\nHost: a\r\n\r\n", 400),
            ("GET / HTTP/2.0\r\nHost: a\r\n\r\n", 400),
            ("GET  / HTTP/1.1\r\nHost: a\r\n\r\n", 400),
        ];
        for (raw, status) in cases {
            let err = parse(raw).expect_err(raw);
            assert_eq!(err.status().map(|s| s.0), Some(status), "{raw:?}");
        }
    }

    #[test]
    fn reads_head_and_keeps_body_prefix() {
        let raw = b"POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 4\r\n\r\nbody";
        let (head, rest) = read_head(&mut &raw[..], 1024, Instant::now() + Duration::from_secs(1)).unwrap();
        assert!(head.ends_with(b"\r\n\r\n"));
        assert_eq!(rest, b"body");

        let big = [b'a'; 2048];
        assert_eq!(read_head(&mut &big[..], 1024, Instant::now() + Duration::from_secs(1)), Err(ParseError::HeadTooLarge));
        assert_eq!(read_head(&mut &b""[..], 1024, Instant::now() + Duration::from_secs(1)), Err(ParseError::Closed));
    }
}
