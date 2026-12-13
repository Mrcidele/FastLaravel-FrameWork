//! Laço de aceitação (uma thread por conexão, com teto) e encaminhamento ao upstream.
//!
//! Cada conexão atende uma requisição (`Connection: close` nos dois lados): a resposta do upstream
//! é repassada byte a byte até o EOF, sem precisar interpretar `chunked`.

use crate::circuit_breaker::{CircuitBreaker, Permit, Settings};
use crate::config::Config;
use crate::http::{self, ParseError, Request};
use crate::idempotency::{InFlightGuard, InFlightRegistry, is_uuid_v4_or_v7};
use crate::metrics::{self, Metrics, UpstreamError};
use crate::rate_limit::{Decision, Limiter, RateKey, RateLimiter, SharedRateLimiter};
use crate::redis_store::RedisStore;
use crate::request_id::RequestIdGenerator;
use crate::tracing::Trace;
use std::io::{self, Read, Write};
use std::net::{IpAddr, Shutdown, SocketAddr, TcpListener, TcpStream};
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::{Duration, Instant};

const MAX_REQUEST_HEAD: usize = 16 * 1024;
const MAX_RESPONSE_HEAD: usize = 64 * 1024;
const TRANSFERS_PATH: &[u8] = b"/api/v1/transfers";
const METRICS_PATH: &[u8] = b"/edge/metrics";
const LISTEN_BACKLOG: i32 = 4096;

/// Cabeçalhos que não atravessam o proxy: hop-by-hop (RFC 9110 §7.6.1) e os que a borda define.
const STRIPPED_REQUEST_HEADERS: &[&str] = &[
    "connection", "keep-alive", "proxy-connection", "proxy-authorization", "te", "trailer", "upgrade",
    "transfer-encoding", "content-length", "expect", "forwarded", "x-forwarded-for", "x-forwarded-host",
    "x-forwarded-proto", "x-forwarded-port", "x-forwarded-prefix", "x-real-ip", "x-request-id", "traceparent",
];
const STRIPPED_RESPONSE_HEADERS: &[&str] =
    &["connection", "keep-alive", "proxy-connection", "x-request-id", "x-trace-id", "x-edge-latency-us"];

struct State {
    config: Config,
    limiter: Limiter,
    inflight: Arc<InFlightRegistry>,
    ids: RequestIdGenerator,
    breaker: Arc<CircuitBreaker>,
    metrics: Metrics,
    active: AtomicUsize,
}

/// Identificação da troca, devolvida em toda resposta (inclusive as geradas pela borda).
struct Meta {
    request_id: String,
    trace: Trace,
    started: Instant,
}

impl Meta {
    fn new(state: &State, traceparent: Option<&[u8]>) -> Self {
        Self {
            request_id: state.ids.next(),
            trace: Trace::from_header(traceparent, || state.ids.random_u64()),
            started: Instant::now(),
        }
    }
}

pub struct Gateway {
    listener: TcpListener,
    state: Arc<State>,
}

impl State {
    fn new(config: Config) -> Self {
        let inflight_ttl = config.client_timeout + config.upstream_timeout + Duration::from_secs(1);
        Self {
            limiter: Limiter::new(
                RateLimiter::new(config.rate_burst, config.rate_per_sec, 100_000),
                config.redis_url.clone().map(|url| {
                    let store = RedisStore::new(url, config.redis_timeout, config.redis_retry);
                    SharedRateLimiter::new(Arc::new(store), config.rate_burst, config.effective_rate_window())
                }),
            ),
            inflight: InFlightRegistry::new(config.inflight_capacity, inflight_ttl),
            ids: RequestIdGenerator::default(),
            breaker: CircuitBreaker::new(
                Settings {
                    failure_threshold: config.breaker_failure_threshold,
                    failure_rate: config.breaker_failure_rate,
                    window: config.breaker_window,
                    min_requests: config.breaker_min_requests,
                    open_for: config.breaker_open_for,
                },
                Instant::now(),
            ),
            metrics: Metrics::default(),
            active: AtomicUsize::new(0),
            config,
        }
    }
}

impl Gateway {
    pub fn bind(config: Config) -> io::Result<Self> {
        config.validate().map_err(io::Error::other)?;
        let listener = TcpListener::bind(config.listen)?;
        enlarge_backlog(&listener)?;
        Ok(Self { listener, state: Arc::new(State::new(config)) })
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
                respond(state, &mut client, &Reply::message(status, message), &Meta::new(state, None));
            }
            return;
        }
    };
    // X-Edge-Latency-Us mede do cabeçalho recebido até a resposta: exclui a lentidão do cliente.
    let meta = Meta::new(state, request.header("traceparent"));

    // Endpoint interno: fora do rate limit e do circuit breaker, e fora de `edge_requests_total`.
    if request.normalized_path() == METRICS_PATH {
        return write_reply(&mut client, &metrics_reply(state, &request, peer.ip()), &meta);
    }

    let _inflight = match admit(state, &request, peer.ip()) {
        Ok(guard) => guard,
        Err(reply) => return respond(state, &mut client, &reply, &meta),
    };

    // Circuito aberto: 503 imediato, sem ler o corpo nem tocar no PHP.
    let permit = match state.breaker.acquire(Instant::now()) {
        Ok(permit) => permit,
        Err(retry_after) => {
            let reply = Reply::message(503, "Serviço temporariamente indisponível. Tente novamente em instantes.")
                .with_header("Retry-After", ceil_seconds(retry_after).to_string());
            return respond(state, &mut client, &reply, &meta);
        }
    };

    if request.expects_continue() && body.len() < request.content_length {
        // Só agora o cliente envia o corpo: requisições barradas na borda nem chegam a transmiti-lo.
        if client.write_all(b"HTTP/1.1 100 Continue\r\n\r\n").is_err() {
            return;
        }
    }
    if let Err(error) = read_body(&mut client, &mut body, request.content_length) {
        if let Some((status, message)) = error.status() {
            respond(state, &mut client, &Reply::message(status, message), &meta);
        }
        return;
    }

    forward(state, &mut client, &request, &body, peer.ip(), &meta, permit);
}

/// `GET`/`HEAD /edge/metrics`: só para o par TCP em loopback (403 para os demais).
fn metrics_reply(state: &State, request: &Request, ip: IpAddr) -> Reply {
    if !metrics::is_loopback_peer(ip) {
        return Reply::message(403, "Acesso às métricas permitido apenas via loopback.");
    }
    if request.method != "GET" && request.method != "HEAD" {
        return Reply::message(405, "Método não permitido.").with_header("Allow", "GET, HEAD".into());
    }
    let mut reply = Reply::text(200, metrics::CONTENT_TYPE, state.metrics.render(state.breaker.state()));
    reply.omit_body = request.method == "HEAD";
    reply
}

fn ceil_seconds(duration: Duration) -> u64 {
    duration.as_secs_f64().ceil().max(1.0) as u64
}

/// Decisões da borda, antes de qualquer byte ir para o PHP. O rate limit consulta o Redis (uma ida,
/// timeout curto) quando configurado; todo o resto é em memória.
fn admit(state: &State, request: &Request, ip: IpAddr) -> Result<Option<InFlightGuard>, Reply> {
    let now = Instant::now();
    let credential = request.header("authorization");

    let keys: Vec<RateKey<'_>> = std::iter::once(RateKey::Ip(ip)).chain(credential.map(RateKey::Credential)).collect();
    if let Decision::Limited { retry_after } = state.limiter.check_all(&keys, now) {
        state.metrics.record_rate_limited();
        return Err(Reply::message(429, "Too Many Attempts.").with_header("Retry-After", ceil_seconds(retry_after).to_string()));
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

fn forward(state: &State, client: &mut TcpStream, request: &Request, body: &[u8], ip: IpAddr, meta: &Meta, permit: Permit) {
    let config = &state.config;
    let fail = |client: &mut TcpStream, permit: Permit, kind: UpstreamError, status: u16, message: &str| {
        permit.record(false, Instant::now());
        state.metrics.record_upstream_error(kind);
        respond(state, client, &Reply::message(status, message), meta);
    };
    let mut upstream = match TcpStream::connect_timeout(&config.upstream, config.upstream_connect_timeout) {
        Ok(stream) => stream,
        Err(_) => return fail(client, permit, UpstreamError::Connect, 502, "Upstream indisponível."),
    };
    let _ = upstream.set_read_timeout(Some(config.upstream_timeout));
    let _ = upstream.set_write_timeout(Some(config.upstream_timeout));
    let _ = upstream.set_nodelay(true);

    let connection_tokens = header_list(request.header("connection"));
    let mut out = Vec::with_capacity(512 + body.len());
    out.extend_from_slice(format!("{} {} HTTP/1.1\r\n", request.method, request.target).as_bytes());
    for header in &request.headers {
        let name = header.name.to_ascii_lowercase();
        let orphan_tracestate = name == "tracestate" && !meta.trace.inherited; // W3C: sem traceparent válido, descarta
        if orphan_tracestate || STRIPPED_REQUEST_HEADERS.contains(&name.as_str()) || connection_tokens.contains(&name) {
            continue;
        }
        push_header(&mut out, &header.name, &header.value);
    }
    if request.header("content-length").is_some() {
        push_header(&mut out, "Content-Length", body.len().to_string().as_bytes());
    }
    push_header(&mut out, "X-Forwarded-For", ip.to_string().as_bytes());
    push_header(&mut out, "X-Forwarded-Proto", b"http");
    push_header(&mut out, "X-Request-Id", meta.request_id.as_bytes());
    push_header(&mut out, "traceparent", meta.trace.traceparent().as_bytes());
    push_header(&mut out, "Connection", b"close");
    out.extend_from_slice(b"\r\n");
    out.extend_from_slice(body);

    if upstream.write_all(&out).is_err() {
        return fail(client, permit, UpstreamError::Send, 502, "Falha ao enviar a requisição ao upstream.");
    }

    let (head, rest) = match http::read_head(&mut upstream, MAX_RESPONSE_HEAD, Instant::now() + config.upstream_timeout) {
        Ok(ok) => ok,
        Err(ParseError::Timeout) => return fail(client, permit, UpstreamError::Timeout, 504, "Upstream não respondeu a tempo."),
        Err(_) => return fail(client, permit, UpstreamError::InvalidResponse, 502, "Resposta inválida do upstream."),
    };
    let Some((status, response_head)) = rewrite_response_head(&head, meta) else {
        return fail(client, permit, UpstreamError::InvalidResponse, 502, "Resposta inválida do upstream.");
    };
    permit.record(status < 500, Instant::now());
    if status >= 500 {
        state.metrics.record_upstream_error(UpstreamError::Status5xx);
    }
    state.metrics.record_response(status);

    if client.write_all(&response_head).and_then(|()| client.write_all(&rest)).is_ok() {
        let _ = io::copy(&mut upstream, client);
    }
    let _ = client.shutdown(Shutdown::Write);
}

/// Devolve o status do upstream e o cabeçalho reescrito para o cliente.
fn rewrite_response_head(head: &[u8], meta: &Meta) -> Option<(u16, Vec<u8>)> {
    let head = head.strip_suffix(b"\r\n\r\n")?;
    let mut lines = head.split(|&c| c == b'\n').map(|l| l.strip_suffix(b"\r").unwrap_or(l));
    let status_line = lines.next().filter(|l| l.starts_with(b"HTTP/1.") && l.len() >= 12)?;
    let status = std::str::from_utf8(&status_line[9..12]).ok()?.parse::<u16>().ok()?;

    let headers: Vec<(&[u8], &[u8])> = lines
        .filter_map(|line| line.iter().position(|&c| c == b':').map(|i| (&line[..i], line[i + 1..].trim_ascii())))
        .collect();
    let connection_tokens = header_list(
        headers.iter().find(|(n, _)| n.eq_ignore_ascii_case(b"connection")).map(|(_, v)| *v),
    );

    let mut out = Vec::with_capacity(head.len() + 160);
    out.extend_from_slice(status_line);
    out.extend_from_slice(b"\r\n");
    for (name, value) in headers {
        let lower = String::from_utf8_lossy(name).to_ascii_lowercase();
        if STRIPPED_RESPONSE_HEADERS.contains(&lower.as_str()) || connection_tokens.contains(&lower) {
            continue;
        }
        push_header(&mut out, &String::from_utf8_lossy(name), value);
    }
    push_edge_headers(&mut out, meta);
    out.extend_from_slice(b"Connection: close\r\n\r\n");
    Some((status, out))
}

struct Reply {
    status: u16,
    content_type: &'static str,
    body: String,
    headers: Vec<(&'static str, String)>,
    /// `HEAD`: mantém o `Content-Length` do corpo, mas não o envia.
    omit_body: bool,
}

impl Reply {
    fn json(status: u16, body: String) -> Self {
        Self { status, content_type: "application/json", body, headers: Vec::new(), omit_body: false }
    }

    fn text(status: u16, content_type: &'static str, body: String) -> Self {
        Self { content_type, ..Self::json(status, body) }
    }

    fn message(status: u16, message: &str) -> Self {
        Self::json(status, format!("{{\"message\":{}}}", json_string(message)))
    }

    fn validation(field: &str, message: &str) -> Self {
        let message = json_string(message);
        Self::json(422, format!("{{\"message\":{message},\"errors\":{{{}:[{message}]}}}}", json_string(field)))
    }

    fn with_header(mut self, name: &'static str, value: String) -> Self {
        self.headers.push((name, value));
        self
    }
}

/// Resposta gerada pela borda, contada em `edge_requests_total`.
fn respond(state: &State, client: &mut TcpStream, reply: &Reply, meta: &Meta) {
    state.metrics.record_response(reply.status);
    write_reply(client, reply, meta);
}

fn write_reply(client: &mut TcpStream, reply: &Reply, meta: &Meta) {
    let mut out = Vec::with_capacity(256 + reply.body.len());
    out.extend_from_slice(format!("HTTP/1.1 {} {}\r\n", reply.status, reason(reply.status)).as_bytes());
    push_header(&mut out, "Content-Type", reply.content_type.as_bytes());
    push_header(&mut out, "Content-Length", reply.body.len().to_string().as_bytes());
    push_header(&mut out, "Cache-Control", b"no-store");
    push_header(&mut out, "X-Content-Type-Options", b"nosniff");
    for (name, value) in &reply.headers {
        push_header(&mut out, name, value.as_bytes());
    }
    push_edge_headers(&mut out, meta);
    out.extend_from_slice(b"Connection: close\r\n\r\n");
    if !reply.omit_body {
        out.extend_from_slice(reply.body.as_bytes());
    }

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
    respond(state, &mut stream, &reply, &Meta::new(state, None));
}

fn push_edge_headers(out: &mut Vec<u8>, meta: &Meta) {
    push_header(out, "X-Request-Id", meta.request_id.as_bytes());
    push_header(out, "X-Trace-Id", meta.trace.trace_id_hex().as_bytes());
    push_header(out, "X-Edge-Latency-Us", meta.started.elapsed().as_micros().to_string().as_bytes());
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
        200 => "OK",
        400 => "Bad Request",
        408 => "Request Timeout",
        403 => "Forbidden",
        405 => "Method Not Allowed",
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
        let head = b"HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nConnection: keep-alive, X-Secret\r\nX-Secret: 1\r\nX-Request-Id: forged\r\nX-Trace-Id: forged\r\nContent-Length: 2\r\n\r\n";
        let meta = Meta { request_id: "rid".into(), trace: Trace::from_header(None, || 0xabcd), started: Instant::now() };
        let (status, out) = rewrite_response_head(head, &meta).unwrap();
        let out = String::from_utf8(out).unwrap();
        assert_eq!(status, 201);
        assert!(out.starts_with("HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nContent-Length: 2\r\n"));
        assert!(out.contains("X-Request-Id: rid\r\n") && !out.contains("forged") && !out.contains("X-Secret"));
        assert!(out.contains(&format!("X-Trace-Id: {}\r\n", meta.trace.trace_id_hex())));
        assert!(out.contains("X-Edge-Latency-Us: ") && out.ends_with("Connection: close\r\n\r\n"));
        assert!(rewrite_response_head(b"garbage\r\n\r\n", &meta).is_none());
        assert_eq!(rewrite_response_head(b"HTTP/1.1 503 Service Unavailable\r\n\r\n", &meta).map(|r| r.0), Some(503));
    }

    fn request(raw: &str) -> Request {
        http::parse_request(raw.as_bytes(), 1024).unwrap()
    }

    #[test]
    fn metrics_are_served_only_to_loopback_peers() {
        let state = State::new(Config::default());
        state.metrics.record_response(201);
        let get = request("GET /edge/metrics HTTP/1.1\r\nHost: edge\r\n\r\n");

        for ip in ["10.0.0.1", "192.0.2.2", "::ffff:172.17.0.1", "2001:db8::1"] {
            let reply = metrics_reply(&state, &get, ip.parse().unwrap());
            assert_eq!((reply.status, reply.content_type), (403, "application/json"), "{ip}");
            assert!(!reply.body.contains("edge_requests_total"));
        }
        for ip in ["127.0.0.1", "::1", "::ffff:127.0.0.1"] {
            let reply = metrics_reply(&state, &get, ip.parse().unwrap());
            assert_eq!((reply.status, reply.content_type), (200, metrics::CONTENT_TYPE), "{ip}");
            assert!(reply.body.contains("edge_requests_total{code=\"201\"} 1\n") && !reply.omit_body);
        }

        let localhost = "127.0.0.1".parse().unwrap();
        let head = metrics_reply(&state, &request("HEAD /edge/metrics HTTP/1.1\r\nHost: edge\r\n\r\n"), localhost);
        assert!(head.status == 200 && head.omit_body);
        let post = metrics_reply(&state, &request("POST /edge/metrics HTTP/1.1\r\nHost: edge\r\nContent-Length: 0\r\n\r\n"), localhost);
        assert_eq!(post.status, 405);
        assert_eq!(post.headers, vec![("Allow", "GET, HEAD".to_string())]);
        // Método inválido de fora continua 403: não revela o endpoint.
        assert_eq!(metrics_reply(&state, &request("POST /edge/metrics HTTP/1.1\r\nHost: edge\r\nContent-Length: 0\r\n\r\n"), "10.0.0.1".parse().unwrap()).status, 403);
    }

    #[test]
    fn builds_laravel_style_json_bodies() {
        assert_eq!(Reply::message(409, "a \"b\"").body, r#"{"message":"a \"b\""}"#);
        assert_eq!(Reply::validation("idempotency_key", "x").body, r#"{"message":"x","errors":{"idempotency_key":["x"]}}"#);
    }
}
