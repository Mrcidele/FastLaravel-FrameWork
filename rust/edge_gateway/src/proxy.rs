//! Laço de aceitação (uma thread por conexão, com teto) e encaminhamento ao upstream.
//!
//! Cada conexão atende uma requisição (`Connection: close` nos dois lados): a resposta do upstream
//! é repassada byte a byte até o EOF, sem precisar interpretar `chunked`.

use crate::config::Config;
use crate::http::{self, ParseError, Request};
use crate::idempotency::{InFlightGuard, InFlightRegistry, is_uuid_v4_or_v7};
use crate::rate_limit::{Decision, RateKey, RateLimiter};
use crate::request_id::RequestIdGenerator;
use std::io::{self, Read, Write};
use std::net::{IpAddr, Shutdown, SocketAddr, TcpListener, TcpStream};
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::{Duration, Instant};

const MAX_REQUEST_HEAD: usize = 16 * 1024;
const MAX_RESPONSE_HEAD: usize = 64 * 1024;
const TRANSFERS_PATH: &[u8] = b"/api/v1/transfers";
const LISTEN_BACKLOG: i32 = 4096;

/// Cabeçalhos que não atravessam o proxy: hop-by-hop (RFC 9110 §7.6.1) e os que a borda define.
const STRIPPED_REQUEST_HEADERS: &[&str] = &[
    "connection", "keep-alive", "proxy-connection", "proxy-authorization", "te", "trailer", "upgrade",
    "transfer-encoding", "content-length", "expect", "forwarded", "x-forwarded-for", "x-forwarded-host",
    "x-forwarded-proto", "x-forwarded-port", "x-forwarded-prefix", "x-real-ip", "x-request-id",
];
const STRIPPED_RESPONSE_HEADERS: &[&str] =
    &["connection", "keep-alive", "proxy-connection", "x-request-id", "x-edge-latency-us"];

struct State {
    config: Config,
    limiter: RateLimiter,
    inflight: Arc<InFlightRegistry>,
    ids: RequestIdGenerator,
    active: AtomicUsize,
}

pub struct Gateway {
    listener: TcpListener,
    state: Arc<State>,
}

impl Gateway {
    pub fn bind(config: Config) -> io::Result<Self> {
        config.validate().map_err(io::Error::other)?;
        let listener = TcpListener::bind(config.listen)?;
        enlarge_backlog(&listener)?;
        let inflight_ttl = config.client_timeout + config.upstream_timeout + Duration::from_secs(1);
        let state = State {
            limiter: RateLimiter::new(config.rate_burst, config.rate_per_sec, 100_000),
            inflight: InFlightRegistry::new(config.inflight_capacity, inflight_ttl),
            ids: RequestIdGenerator::default(),
            active: AtomicUsize::new(0),
            config,
        };
        Ok(Self { listener, state: Arc::new(state) })
    }

    pub fn local_addr(&self) -> io::Result<SocketAddr> {
        self.listener.local_addr()
    }

    pub fn serve(self) -> io::Result<()> {
        let sweeper = Arc::clone(&self.state);
        std::thread::Builder::new().name("edge-sweeper".into()).spawn(move || {
            loop {
                std::thread::sleep(Duration::from_secs(30));
                sweeper.limiter.purge_idle(Instant::now());
            }
        })?;

        for stream in self.listener.incoming() {
            let Ok(stream) = stream else { continue };
            if self.state.active.fetch_add(1, Ordering::AcqRel) >= self.state.config.max_connections {
                self.state.active.fetch_sub(1, Ordering::AcqRel);
                reject_overloaded(stream, &self.state);
                continue;
            }
            let slot = ConnectionSlot(Arc::clone(&self.state));
            // Se o spawn falhar, a closure (e o slot) é descartada e o contador volta.
            let _ = std::thread::Builder::new().stack_size(256 * 1024).spawn(move || handle(&slot.0, stream));
        }
        Ok(())
    }
}

/// A `std` fixa `listen(fd, 128)`; numa rajada de centenas de conexões a fila de accept transborda e
/// o cliente só retransmite o SYN após ~1 s. Reemitir `listen()` num socket que já escuta só ajusta a
/// fila (limitada pelo kernel a `net.core.somaxconn`). Usa a libc que a própria `std` já linka.
#[cfg(unix)]
fn enlarge_backlog(listener: &TcpListener) -> io::Result<()> {
    use std::os::fd::AsRawFd;
    unsafe extern "C" {
        fn listen(fd: i32, backlog: i32) -> i32;
    }
    // SAFETY: descritor válido pertencente ao `listener`, que vive durante toda a chamada.
    match unsafe { listen(listener.as_raw_fd(), LISTEN_BACKLOG) } {
        0 => Ok(()),
        _ => Err(io::Error::last_os_error()),
    }
}

#[cfg(not(unix))]
fn enlarge_backlog(_: &TcpListener) -> io::Result<()> {
    Ok(())
}

struct ConnectionSlot(Arc<State>);

impl Drop for ConnectionSlot {
    fn drop(&mut self) {
        self.0.active.fetch_sub(1, Ordering::AcqRel);
    }
}

fn handle(state: &State, mut client: TcpStream) {
    let accepted = Instant::now();
    let request_id = state.ids.next();
    let config = &state.config;
    let Ok(peer) = client.peer_addr() else { return };
    let _ = client.set_read_timeout(Some(config.client_timeout));
    let _ = client.set_write_timeout(Some(config.client_timeout));
    let _ = client.set_nodelay(true);

    let parsed = http::read_head(&mut client, MAX_REQUEST_HEAD, accepted + config.client_timeout)
        .and_then(|(head, body)| Ok((http::parse_request(&head, config.max_body_bytes)?, body)));
    let (request, mut body) = match parsed {
        Ok(ok) => ok,
        Err(error) => {
            if let Some((status, message)) = error.status() {
                respond(&mut client, &Reply::message(status, message), &request_id, accepted);
            }
            return;
        }
    };
    // X-Edge-Latency-Us mede do cabeçalho recebido até a resposta: exclui a lentidão do cliente.
    let started = Instant::now();

    let _inflight = match admit(state, &request, peer.ip()) {
        Ok(guard) => guard,
        Err(reply) => return respond(&mut client, &reply, &request_id, started),
    };

    if request.expects_continue() && body.len() < request.content_length {
        // Só agora o cliente envia o corpo: requisições barradas na borda nem chegam a transmiti-lo.
        if client.write_all(b"HTTP/1.1 100 Continue\r\n\r\n").is_err() {
            return;
        }
    }
    if let Err(error) = read_body(&mut client, &mut body, request.content_length) {
        if let Some((status, message)) = error.status() {
            respond(&mut client, &Reply::message(status, message), &request_id, started);
        }
        return;
    }

    forward(config, &mut client, &request, &body, peer.ip(), &request_id, started);
}

/// Decisões da borda, todas em memória e antes de qualquer byte ir para o PHP.
fn admit(state: &State, request: &Request, ip: IpAddr) -> Result<Option<InFlightGuard>, Reply> {
    let now = Instant::now();
    let credential = request.header("authorization");

    for key in std::iter::once(RateKey::Ip(ip)).chain(credential.map(RateKey::Credential)) {
        if let Decision::Limited { retry_after } = state.limiter.check(key, now) {
            let seconds = retry_after.as_secs_f64().ceil().max(1.0) as u64;
            return Err(Reply::message(429, "Too Many Attempts.").with_header("Retry-After", seconds.to_string()));
        }
    }

    if request.method != "POST" || request.normalized_path() != TRANSFERS_PATH {
        return Ok(None);
    }

    let key = request.header("idempotency-key").unwrap_or_default();
    if !is_uuid_v4_or_v7(key) {
        let message = if key.is_empty() {
            "O cabeçalho Idempotency-Key é obrigatório."
        } else {
            "O cabeçalho Idempotency-Key deve ser um UUID v4 ou v7."
        };
        return Err(Reply::validation("idempotency_key", message));
    }

    state
        .inflight
        .try_acquire(credential.unwrap_or_default(), key, now)
        .map(Some)
        .ok_or_else(|| Reply::message(409, "Já existe uma requisição com este Idempotency-Key em processamento."))
}

fn read_body(client: &mut TcpStream, body: &mut Vec<u8>, length: usize) -> Result<(), ParseError> {
    body.truncate(length); // bytes além do Content-Length (pipelining) são descartados: a conexão fecha.
    body.reserve_exact(length - body.len());
    let mut limited = client.take((length - body.len()) as u64);
    match limited.read_to_end(body) {
        Ok(_) if body.len() == length => Ok(()),
        Ok(_) => Err(ParseError::Malformed("Corpo menor que o Content-Length.")),
        Err(e) if matches!(e.kind(), io::ErrorKind::WouldBlock | io::ErrorKind::TimedOut) => Err(ParseError::Timeout),
        Err(_) => Err(ParseError::Closed),
    }
}

fn forward(config: &Config, client: &mut TcpStream, request: &Request, body: &[u8], ip: IpAddr, request_id: &str, started: Instant) {
    let mut upstream = match TcpStream::connect_timeout(&config.upstream, config.upstream_connect_timeout) {
        Ok(stream) => stream,
        Err(_) => return respond(client, &Reply::message(502, "Upstream indisponível."), request_id, started),
    };
    let _ = upstream.set_read_timeout(Some(config.upstream_timeout));
    let _ = upstream.set_write_timeout(Some(config.upstream_timeout));
    let _ = upstream.set_nodelay(true);

    let connection_tokens = header_list(request.header("connection"));
    let mut out = Vec::with_capacity(512 + body.len());
    out.extend_from_slice(format!("{} {} HTTP/1.1\r\n", request.method, request.target).as_bytes());
    for header in &request.headers {
        let name = header.name.to_ascii_lowercase();
        if STRIPPED_REQUEST_HEADERS.contains(&name.as_str()) || connection_tokens.contains(&name) {
            continue;
        }
        push_header(&mut out, &header.name, &header.value);
    }
    if request.header("content-length").is_some() {
        push_header(&mut out, "Content-Length", body.len().to_string().as_bytes());
    }
    push_header(&mut out, "X-Forwarded-For", ip.to_string().as_bytes());
    push_header(&mut out, "X-Forwarded-Proto", b"http");
    push_header(&mut out, "X-Request-Id", request_id.as_bytes());
    push_header(&mut out, "Connection", b"close");
    out.extend_from_slice(b"\r\n");
    out.extend_from_slice(body);

    if upstream.write_all(&out).is_err() {
        return respond(client, &Reply::message(502, "Falha ao enviar a requisição ao upstream."), request_id, started);
    }

    let (head, rest) = match http::read_head(&mut upstream, MAX_RESPONSE_HEAD, Instant::now() + config.upstream_timeout) {
        Ok(ok) => ok,
        Err(ParseError::Timeout) => {
            return respond(client, &Reply::message(504, "Upstream não respondeu a tempo."), request_id, started);
        }
        Err(_) => return respond(client, &Reply::message(502, "Resposta inválida do upstream."), request_id, started),
    };
    let Some(response_head) = rewrite_response_head(&head, request_id, started) else {
        return respond(client, &Reply::message(502, "Resposta inválida do upstream."), request_id, started);
    };

    if client.write_all(&response_head).and_then(|()| client.write_all(&rest)).is_ok() {
        let _ = io::copy(&mut upstream, client);
    }
    let _ = client.shutdown(Shutdown::Write);
}

fn rewrite_response_head(head: &[u8], request_id: &str, started: Instant) -> Option<Vec<u8>> {
    let head = head.strip_suffix(b"\r\n\r\n")?;
    let mut lines = head.split(|&c| c == b'\n').map(|l| l.strip_suffix(b"\r").unwrap_or(l));
    let status_line = lines.next().filter(|l| l.starts_with(b"HTTP/1.") && l.len() >= 12)?;

    let headers: Vec<(&[u8], &[u8])> = lines
        .filter_map(|line| line.iter().position(|&c| c == b':').map(|i| (&line[..i], line[i + 1..].trim_ascii())))
        .collect();
    let connection_tokens = header_list(
        headers.iter().find(|(n, _)| n.eq_ignore_ascii_case(b"connection")).map(|(_, v)| *v),
    );

    let mut out = Vec::with_capacity(head.len() + 128);
    out.extend_from_slice(status_line);
    out.extend_from_slice(b"\r\n");
    for (name, value) in headers {
        let lower = String::from_utf8_lossy(name).to_ascii_lowercase();
        if STRIPPED_RESPONSE_HEADERS.contains(&lower.as_str()) || connection_tokens.contains(&lower) {
            continue;
        }
        push_header(&mut out, &String::from_utf8_lossy(name), value);
    }
    push_edge_headers(&mut out, request_id, started);
    out.extend_from_slice(b"Connection: close\r\n\r\n");
    Some(out)
}

struct Reply {
    status: u16,
    body: String,
    headers: Vec<(&'static str, String)>,
}

impl Reply {
    fn message(status: u16, message: &str) -> Self {
        Self { status, body: format!("{{\"message\":{}}}", json_string(message)), headers: Vec::new() }
    }

    fn validation(field: &str, message: &str) -> Self {
        let message = json_string(message);
        let body = format!("{{\"message\":{message},\"errors\":{{{}:[{message}]}}}}", json_string(field));
        Self { status: 422, body, headers: Vec::new() }
    }

    fn with_header(mut self, name: &'static str, value: String) -> Self {
        self.headers.push((name, value));
        self
    }
}

fn respond(client: &mut TcpStream, reply: &Reply, request_id: &str, started: Instant) {
    let mut out = Vec::with_capacity(256 + reply.body.len());
    out.extend_from_slice(format!("HTTP/1.1 {} {}\r\n", reply.status, reason(reply.status)).as_bytes());
    push_header(&mut out, "Content-Type", b"application/json");
    push_header(&mut out, "Content-Length", reply.body.len().to_string().as_bytes());
    push_header(&mut out, "Cache-Control", b"no-store");
    push_header(&mut out, "X-Content-Type-Options", b"nosniff");
    for (name, value) in &reply.headers {
        push_header(&mut out, name, value.as_bytes());
    }
    push_edge_headers(&mut out, request_id, started);
    out.extend_from_slice(b"Connection: close\r\n\r\n");
    out.extend_from_slice(reply.body.as_bytes());

    if client.write_all(&out).is_ok() {
        close_gracefully(client);
    }
}

/// Fecha só a escrita e descarta o que o cliente ainda enviar: fechar com dados não lidos no
/// buffer gera RST e o cliente pode perder a resposta.
fn close_gracefully(client: &mut TcpStream) {
    let _ = client.shutdown(Shutdown::Write);
    let _ = client.set_read_timeout(Some(Duration::from_millis(200)));
    let _ = io::copy(&mut client.take(256 * 1024), &mut io::sink());
}

fn reject_overloaded(mut stream: TcpStream, state: &State) {
    let _ = stream.set_write_timeout(Some(Duration::from_millis(100)));
    let reply = Reply::message(503, "Gateway sobrecarregado.").with_header("Retry-After", "1".into());
    respond(&mut stream, &reply, &state.ids.next(), Instant::now());
}

fn push_edge_headers(out: &mut Vec<u8>, request_id: &str, started: Instant) {
    push_header(out, "X-Request-Id", request_id.as_bytes());
    push_header(out, "X-Edge-Latency-Us", started.elapsed().as_micros().to_string().as_bytes());
}

fn push_header(out: &mut Vec<u8>, name: &str, value: &[u8]) {
    out.extend_from_slice(name.as_bytes());
    out.extend_from_slice(b": ");
    out.extend_from_slice(value);
    out.extend_from_slice(b"\r\n");
}

fn header_list(value: Option<&[u8]>) -> Vec<String> {
    value
        .map(|v| v.split(|&c| c == b',').map(|t| String::from_utf8_lossy(t.trim_ascii()).to_ascii_lowercase()).collect())
        .unwrap_or_default()
}

fn json_string(value: &str) -> String {
    let mut out = String::with_capacity(value.len() + 2);
    out.push('"');
    for c in value.chars() {
        match c {
            '"' => out.push_str("\\\""),
            '\\' => out.push_str("\\\\"),
            c if (c as u32) < 0x20 => out.push_str(&format!("\\u{:04x}", c as u32)),
            c => out.push(c),
        }
    }
    out.push('"');
    out
}

fn reason(status: u16) -> &'static str {
    match status {
        400 => "Bad Request",
        408 => "Request Timeout",
        409 => "Conflict",
        413 => "Content Too Large",
        422 => "Unprocessable Content",
        429 => "Too Many Requests",
        431 => "Request Header Fields Too Large",
        501 => "Not Implemented",
        502 => "Bad Gateway",
        503 => "Service Unavailable",
        504 => "Gateway Timeout",
        _ => "Error",
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn rewrites_upstream_head_with_edge_headers() {
        let head = b"HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nConnection: keep-alive, X-Secret\r\nX-Secret: 1\r\nX-Request-Id: forged\r\nContent-Length: 2\r\n\r\n";
        let out = String::from_utf8(rewrite_response_head(head, "rid", Instant::now()).unwrap()).unwrap();
        assert!(out.starts_with("HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nContent-Length: 2\r\n"));
        assert!(out.contains("X-Request-Id: rid\r\n") && !out.contains("forged") && !out.contains("X-Secret"));
        assert!(out.contains("X-Edge-Latency-Us: ") && out.ends_with("Connection: close\r\n\r\n"));
        assert!(rewrite_response_head(b"garbage\r\n\r\n", "rid", Instant::now()).is_none());
    }

    #[test]
    fn builds_laravel_style_json_bodies() {
        assert_eq!(Reply::message(409, "a \"b\"").body, r#"{"message":"a \"b\""}"#);
        assert_eq!(Reply::validation("idempotency_key", "x").body, r#"{"message":"x","errors":{"idempotency_key":["x"]}}"#);
    }
}
