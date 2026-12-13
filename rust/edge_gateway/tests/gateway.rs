//! Testes ponta a ponta: cliente TCP real → gateway → upstream falso.

use edge_gateway::idempotency::is_uuid_v4_or_v7;
use edge_gateway::{Config, Gateway};
use std::io::{Read, Write};
use std::net::{IpAddr, SocketAddr, TcpListener, TcpStream, UdpSocket};
use std::sync::atomic::{AtomicU16, Ordering};
use std::sync::{Arc, Barrier, Mutex};
use std::time::{Duration, Instant};

const KEY: &str = "0192f1c4-7b2a-7c3d-8e4f-5a6b7c8d9e0f";

struct Upstream {
    addr: SocketAddr,
    requests: Arc<Mutex<Vec<String>>>,
    status: Arc<AtomicU16>,
}

impl Upstream {
    fn start(delay: Duration) -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let requests = Arc::new(Mutex::new(Vec::new()));
        let status = Arc::new(AtomicU16::new(201));
        let (log, code) = (Arc::clone(&requests), Arc::clone(&status));
        std::thread::spawn(move || {
            for stream in listener.incoming().flatten() {
                let (log, code) = (Arc::clone(&log), Arc::clone(&code));
                std::thread::spawn(move || serve_one(stream, &log, delay, code.load(Ordering::SeqCst)));
            }
        });
        Self { addr, requests, status }
    }

    fn respond_with(&self, status: u16) {
        self.status.store(status, Ordering::SeqCst);
    }

    fn hits(&self) -> usize {
        self.requests.lock().unwrap().len()
    }
}

fn serve_one(mut stream: TcpStream, log: &Mutex<Vec<String>>, delay: Duration, status: u16) {
    let mut raw = Vec::new();
    let mut byte = [0u8; 1];
    while !raw.ends_with(b"\r\n\r\n") && stream.read(&mut byte).unwrap_or(0) == 1 {
        raw.push(byte[0]);
    }
    let head = String::from_utf8_lossy(&raw).to_string();
    let length = head
        .lines()
        .find_map(|l| l.to_ascii_lowercase().strip_prefix("content-length: ").map(|v| v.trim().parse::<usize>().unwrap()))
        .unwrap_or(0);
    let mut body = vec![0u8; length];
    stream.read_exact(&mut body).unwrap();
    log.lock().unwrap().push(format!("{head}{}", String::from_utf8_lossy(&body)));
    std::thread::sleep(delay);
    // Resposta chunked + keep-alive: o gateway deve repassar o corpo intacto e forçar Connection: close.
    let _ = stream.write_all(format!("HTTP/1.1 {status} Upstream\r\n").as_bytes()).and_then(|()| {
        stream.write_all(
            b"Content-Type: application/json\r\nTransfer-Encoding: chunked\r\nConnection: keep-alive\r\n\r\n7\r\n{\"ok\":1\r\n1\r\n}\r\n0\r\n\r\n",
        )
    });
}

fn gateway(upstream: SocketAddr, tune: impl FnOnce(&mut Config)) -> SocketAddr {
    let mut config = Config {
        listen: "127.0.0.1:0".parse().unwrap(),
        upstream,
        rate_burst: 1_000,
        rate_per_sec: 1_000.0,
        upstream_timeout: Duration::from_secs(5),
        ..Config::default()
    };
    tune(&mut config);
    let gateway = Gateway::bind(config).unwrap();
    let addr = gateway.local_addr().unwrap();
    std::thread::spawn(move || gateway.serve());
    addr
}

struct Response {
    status: u16,
    head: String,
    body: String,
}

impl Response {
    fn header(&self, name: &str) -> Option<&str> {
        self.head.lines().find_map(|l| {
            let (n, v) = l.split_once(':')?;
            n.eq_ignore_ascii_case(name).then(|| v.trim())
        })
    }
}

fn send(addr: SocketAddr, raw: &str) -> Response {
    let mut stream = TcpStream::connect(addr).unwrap();
    stream.set_read_timeout(Some(Duration::from_secs(10))).unwrap();
    stream.write_all(raw.as_bytes()).unwrap();
    let mut out = Vec::new();
    stream.read_to_end(&mut out).unwrap();
    let text = String::from_utf8_lossy(&out).to_string();
    let (head, body) = text.split_once("\r\n\r\n").unwrap_or((&text, ""));
    Response { status: head[9..12].parse().unwrap(), head: head.to_string(), body: body.to_string() }
}

fn transfer(key: Option<&str>, token: &str) -> String {
    let body = r#"{"to_user_id":2,"amount_cents":100,"description":"x"}"#;
    let key = key.map(|k| format!("Idempotency-Key: {k}\r\n")).unwrap_or_default();
    format!(
        "POST /api/v1/transfers HTTP/1.1\r\nHost: api\r\nAuthorization: Bearer {token}\r\nContent-Type: application/json\r\n{key}Content-Length: {}\r\n\r\n{body}",
        body.len()
    )
}

#[test]
fn proxies_and_injects_request_id_and_latency() {
    let upstream = Upstream::start(Duration::ZERO);
    let addr = gateway(upstream.addr, |_| {});

    let res = send(
        addr,
        "GET /api/ping?a=1 HTTP/1.1\r\nHost: api\r\nX-Request-Id: forged\r\nX-Forwarded-For: 6.6.6.6\r\nX-Forwarded-Host: evil\r\nConnection: keep-alive, X-Hop\r\nX-Hop: 1\r\n\r\n",
    );

    assert_eq!(res.status, 201);
    assert_eq!(res.body, "7\r\n{\"ok\":1\r\n1\r\n}\r\n0\r\n\r\n", "corpo chunked repassado intacto");
    assert_eq!(res.header("Connection"), Some("close"));
    let request_id = res.header("X-Request-Id").unwrap();
    assert!(is_uuid_v4_or_v7(request_id.as_bytes()) && request_id != "forged");
    assert!(res.header("X-Edge-Latency-Us").unwrap().parse::<u64>().is_ok());

    let seen = upstream.requests.lock().unwrap()[0].clone();
    assert!(seen.starts_with("GET /api/ping?a=1 HTTP/1.1\r\n"));
    assert!(seen.contains("X-Forwarded-For: 127.0.0.1\r\n") && !seen.contains("6.6.6.6"));
    assert!(seen.contains(&format!("X-Request-Id: {request_id}\r\n")) && !seen.contains("forged"));
    assert!(!seen.contains("evil") && !seen.contains("X-Hop") && seen.contains("Connection: close\r\n"));
}

#[test]
fn rejects_malformed_idempotency_keys_at_the_edge() {
    let upstream = Upstream::start(Duration::ZERO);
    let addr = gateway(upstream.addr, |_| {});

    for key in [Some("123"), Some("3f2504e0-4f89-11d3-9a0c-0305e82c3301"), None] {
        let res = send(addr, &transfer(key, "t"));
        assert_eq!(res.status, 422, "{key:?}");
        assert!(res.body.contains("\"errors\":{\"idempotency_key\":["));
        assert!(res.header("X-Request-Id").is_some() && res.header("X-Edge-Latency-Us").is_some());
    }
    let encoded = transfer(Some("x"), "t").replace("/api/v1/transfers", "/api/v1/%74ransfers/");
    assert_eq!(send(addr, &encoded).status, 422, "variações de caminho não contornam a borda");
    assert_eq!(upstream.hits(), 0, "nada chegou ao upstream");

    assert_eq!(send(addr, &transfer(Some(KEY), "t")).status, 201);
    assert!(upstream.requests.lock().unwrap()[0].ends_with(r#""description":"x"}"#), "corpo encaminhado");
}

#[test]
fn rate_limits_by_ip_and_by_credential() {
    let upstream = Upstream::start(Duration::ZERO);
    let addr = gateway(upstream.addr, |c| {
        c.rate_burst = 3;
        c.rate_per_sec = 0.5;
    });

    let statuses: Vec<u16> = (0..5).map(|_| send(addr, "GET / HTTP/1.1\r\nHost: a\r\n\r\n").status).collect();
    assert_eq!(statuses, [201, 201, 201, 429, 429]);
    let limited = send(addr, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
    assert_eq!(limited.header("Retry-After"), Some("2"));
    assert_eq!(limited.body, r#"{"message":"Too Many Attempts."}"#);
    assert_eq!(upstream.hits(), 3);
}

#[test]
fn blocks_concurrent_duplicates_in_flight() {
    let upstream = Upstream::start(Duration::from_millis(400));
    let addr = gateway(upstream.addr, |_| {});
    let barrier = Arc::new(Barrier::new(10));

    let statuses: Vec<u16> = (0..10)
        .map(|_| {
            let barrier = Arc::clone(&barrier);
            std::thread::spawn(move || {
                barrier.wait();
                send(addr, &transfer(Some(KEY), "same-user")).status
            })
        })
        .collect::<Vec<_>>()
        .into_iter()
        .map(|h| h.join().unwrap())
        .collect();

    assert_eq!(statuses.iter().filter(|&&s| s == 201).count(), 1, "{statuses:?}");
    assert_eq!(statuses.iter().filter(|&&s| s == 409).count(), 9, "{statuses:?}");
    assert_eq!(upstream.hits(), 1);

    assert_eq!(send(addr, &transfer(Some(KEY), "same-user")).status, 201, "após a resposta, o retry vai ao Laravel");
    assert_eq!(upstream.hits(), 2);
}

#[test]
fn rejected_requests_never_send_the_body_with_expect_continue() {
    let upstream = Upstream::start(Duration::ZERO);
    let addr = gateway(upstream.addr, |_| {});

    let mut stream = TcpStream::connect(addr).unwrap();
    stream.set_read_timeout(Some(Duration::from_secs(5))).unwrap();
    stream
        .write_all(b"POST /api/v1/transfers HTTP/1.1\r\nHost: a\r\nIdempotency-Key: bad\r\nExpect: 100-continue\r\nContent-Length: 500000\r\n\r\n")
        .unwrap();
    let mut out = String::new();
    stream.read_to_string(&mut out).unwrap();
    assert!(out.starts_with("HTTP/1.1 422 "), "{out}");

    let mut stream = TcpStream::connect(addr).unwrap();
    stream.set_read_timeout(Some(Duration::from_secs(5))).unwrap();
    stream
        .write_all(format!("POST /api/v1/transfers HTTP/1.1\r\nHost: a\r\nIdempotency-Key: {KEY}\r\nExpect: 100-continue\r\nContent-Length: 2\r\n\r\n").as_bytes())
        .unwrap();
    let mut interim = [0u8; 25];
    stream.read_exact(&mut interim).unwrap();
    assert_eq!(&interim, b"HTTP/1.1 100 Continue\r\n\r\n");
    stream.write_all(b"{}").unwrap();
    let mut out = String::new();
    stream.read_to_string(&mut out).unwrap();
    assert!(out.starts_with("HTTP/1.1 201 "));
    assert!(!upstream.requests.lock().unwrap()[0].to_ascii_lowercase().contains("expect:"));
}

#[test]
fn smuggling_attempts_and_dead_upstream_are_handled() {
    let upstream = Upstream::start(Duration::ZERO);
    let addr = gateway(upstream.addr, |_| {});
    let res = send(addr, "POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 4\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n");
    assert_eq!(res.status, 400);
    assert_eq!(upstream.hits(), 0);

    let dead = TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap(); // porta liberada ao sair do escopo
    let addr = gateway(dead, |_| {});
    assert_eq!(send(addr, "GET / HTTP/1.1\r\nHost: a\r\n\r\n").status, 502);
}

#[test]
fn upstream_timeout_returns_504() {
    let upstream = Upstream::start(Duration::from_secs(3));
    let addr = gateway(upstream.addr, |c| c.upstream_timeout = Duration::from_millis(300));
    assert_eq!(send(addr, "GET / HTTP/1.1\r\nHost: a\r\n\r\n").status, 504);
}

const GET: &str = "GET / HTTP/1.1\r\nHost: a\r\n\r\n";
const TRACEPARENT: &str = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01";

fn dead_address() -> SocketAddr {
    TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap() // porta liberada ao sair do escopo
}

#[test]
fn propagates_a_valid_traceparent_and_returns_the_trace_id() {
    let upstream = Upstream::start(Duration::ZERO);
    let addr = gateway(upstream.addr, |_| {});

    let res = send(addr, &format!("GET / HTTP/1.1\r\nHost: a\r\ntraceparent: {TRACEPARENT}\r\ntracestate: vendor=abc\r\n\r\n"));
    assert_eq!(res.header("X-Trace-Id"), Some("4bf92f3577b34da6a3ce929d0e0e4736"));

    let seen = upstream.requests.lock().unwrap()[0].clone();
    let forwarded = seen.lines().find_map(|l| l.strip_prefix("traceparent: ")).unwrap();
    assert!(forwarded.starts_with("00-4bf92f3577b34da6a3ce929d0e0e4736-") && forwarded.ends_with("-01"));
    assert_ne!(forwarded, TRACEPARENT, "a borda envia o próprio span como parent");
    assert_eq!(seen.matches("traceparent:").count(), 1);
    assert!(seen.contains("tracestate: vendor=abc\r\n"));
}

#[test]
fn starts_a_new_trace_when_traceparent_is_missing_or_invalid() {
    let upstream = Upstream::start(Duration::ZERO);
    let addr = gateway(upstream.addr, |_| {});

    let missing = send(addr, GET);
    let invalid = send(addr, "GET / HTTP/1.1\r\nHost: a\r\ntraceparent: 00-zz-yy-01\r\ntracestate: vendor=abc\r\n\r\n");
    for res in [&missing, &invalid] {
        let trace_id = res.header("X-Trace-Id").unwrap();
        assert!(trace_id.len() == 32 && trace_id.bytes().all(|c| c.is_ascii_hexdigit() && !c.is_ascii_uppercase()));
    }
    assert_ne!(missing.header("X-Trace-Id"), invalid.header("X-Trace-Id"));

    let seen = upstream.requests.lock().unwrap()[1].clone();
    let forwarded = seen.lines().find_map(|l| l.strip_prefix("traceparent: ")).unwrap();
    assert_eq!(&forwarded[3..35], invalid.header("X-Trace-Id").unwrap());
    assert!(!seen.contains("00-zz-yy-01") && !seen.contains("tracestate"), "tracestate órfão é descartado");

    let rejected = send(addr, "POST /api/v1/transfers HTTP/1.1\r\nHost: a\r\nIdempotency-Key: x\r\n\r\n");
    assert_eq!(rejected.status, 422);
    assert!(rejected.header("X-Trace-Id").is_some(), "respostas da borda também levam o trace");
}

#[test]
fn opens_the_circuit_after_consecutive_connection_failures() {
    let addr = gateway(dead_address(), |_| {});
    for _ in 0..5 {
        assert_eq!(send(addr, GET).status, 502);
    }

    let started = Instant::now();
    let res = send(addr, GET);
    assert_eq!(res.status, 503);
    assert_eq!(res.header("Retry-After"), Some("15"));
    assert!(res.header("X-Trace-Id").is_some() && res.body.contains("indisponível"));
    assert!(started.elapsed() < Duration::from_millis(500), "rejeição imediata, sem tentar conectar");
}

#[test]
fn upstream_5xx_opens_the_circuit_without_further_upstream_hits() {
    let upstream = Upstream::start(Duration::ZERO);
    upstream.respond_with(500);
    let addr = gateway(upstream.addr, |_| {});

    let statuses: Vec<u16> = (0..8).map(|_| send(addr, GET).status).collect();
    assert_eq!(statuses, [500, 500, 500, 500, 500, 503, 503, 503]);
    assert_eq!(upstream.hits(), 5, "com o circuito aberto o PHP não recebe nada");
}

#[test]
fn client_errors_do_not_count_as_upstream_failures() {
    let upstream = Upstream::start(Duration::ZERO);
    upstream.respond_with(404);
    let addr = gateway(upstream.addr, |_| {});
    assert!((0..8).all(|_| send(addr, GET).status == 404));
    assert_eq!(upstream.hits(), 8);
}

#[test]
fn half_open_probe_success_closes_the_circuit() {
    let upstream = Upstream::start(Duration::ZERO);
    upstream.respond_with(503);
    let addr = gateway(upstream.addr, |c| c.breaker_open_for = Duration::from_millis(300));
    for _ in 0..5 {
        send(addr, GET);
    }
    assert_eq!(send(addr, GET).status, 503);
    assert_eq!(upstream.hits(), 5);

    upstream.respond_with(201);
    std::thread::sleep(Duration::from_millis(350));
    assert_eq!(send(addr, GET).status, 201, "sonda chega ao upstream");
    assert_eq!(upstream.hits(), 6);
    assert!((0..5).all(|_| send(addr, GET).status == 201), "circuito fechado");
    assert_eq!(upstream.hits(), 11);
}

#[test]
fn half_open_probe_failure_reopens_the_circuit() {
    let upstream = Upstream::start(Duration::ZERO);
    upstream.respond_with(500);
    let addr = gateway(upstream.addr, |c| c.breaker_open_for = Duration::from_millis(300));
    for _ in 0..5 {
        send(addr, GET);
    }
    std::thread::sleep(Duration::from_millis(350));
    assert_eq!(send(addr, GET).status, 500, "a sonda falha");
    let res = send(addr, GET);
    assert_eq!((res.status, upstream.hits()), (503, 6), "reaberto: nova rejeição imediata");
}

#[test]
fn only_one_probe_is_sent_while_half_open() {
    let upstream = Upstream::start(Duration::from_millis(400));
    upstream.respond_with(500);
    let addr = gateway(upstream.addr, |c| c.breaker_open_for = Duration::from_millis(200));
    for _ in 0..5 {
        send(addr, GET);
    }
    std::thread::sleep(Duration::from_millis(250));
    upstream.respond_with(201);

    let barrier = Arc::new(Barrier::new(6));
    let statuses: Vec<u16> = (0..6)
        .map(|_| {
            let barrier = Arc::clone(&barrier);
            std::thread::spawn(move || {
                barrier.wait();
                send(addr, GET).status
            })
        })
        .collect::<Vec<_>>()
        .into_iter()
        .map(|h| h.join().unwrap())
        .collect();

    assert_eq!(statuses.iter().filter(|&&s| s == 201).count(), 1, "{statuses:?}");
    assert_eq!(statuses.iter().filter(|&&s| s == 503).count(), 5, "{statuses:?}");
    assert_eq!(upstream.hits(), 6);
}

const METRICS: &str = "GET /edge/metrics HTTP/1.1\r\nHost: a\r\n\r\n";

fn metric(body: &str, sample: &str) -> Option<u64> {
    body.lines().find_map(|l| l.strip_prefix(sample)?.strip_prefix(' ')?.parse().ok())
}

#[test]
fn metrics_count_responses_rate_limits_breaker_state_and_upstream_errors() {
    let upstream = Upstream::start(Duration::ZERO);
    let addr = gateway(upstream.addr, |c| {
        c.rate_burst = 5;
        c.rate_per_sec = 0.001;
        c.breaker_failure_threshold = 2;
    });

    let initial = send(addr, METRICS);
    assert!(initial.head.starts_with("HTTP/1.1 200 OK\r\n"));
    assert_eq!(initial.header("Content-Type"), Some("text/plain; version=0.0.4; charset=utf-8"));
    assert!(initial.header("X-Request-Id").is_some() && initial.header("X-Trace-Id").is_some());
    assert_eq!(metric(&initial.body, "edge_circuit_breaker_state"), Some(0));
    assert_eq!(metric(&initial.body, "edge_rate_limited_total"), Some(0));
    assert!(!initial.body.contains("edge_requests_total{"), "o próprio /edge/metrics não é contado");

    assert_eq!(send(addr, GET).status, 201);
    upstream.respond_with(500);
    let statuses: Vec<u16> = (0..5).map(|_| send(addr, GET).status).collect();
    assert_eq!(statuses, [500, 500, 503, 503, 429], "burst de 5: a sexta requisição é limitada");

    // As métricas não consomem o token bucket nem passam pelo circuito aberto.
    let res = send(addr, METRICS);
    assert_eq!(res.status, 200);
    let body = &res.body;
    assert_eq!(metric(body, "edge_requests_total{code=\"201\"}"), Some(1));
    assert_eq!(metric(body, "edge_requests_total{code=\"500\"}"), Some(2));
    assert_eq!(metric(body, "edge_requests_total{code=\"503\"}"), Some(2));
    assert_eq!(metric(body, "edge_requests_total{code=\"429\"}"), Some(1));
    assert_eq!(metric(body, "edge_rate_limited_total"), Some(1));
    assert_eq!(metric(body, "edge_circuit_breaker_state"), Some(1));
    assert_eq!(metric(body, "edge_upstream_errors_total{kind=\"status_5xx\"}"), Some(2));
    assert_eq!(metric(body, "edge_upstream_errors_total{kind=\"connect\"}"), Some(0));
    assert_eq!(upstream.hits(), 3, "/edge/metrics nunca chega ao upstream");

    let head = send(addr, "HEAD /edge/metrics HTTP/1.1\r\nHost: a\r\n\r\n");
    assert!(head.status == 200 && head.body.is_empty() && head.header("Content-Length").is_some());
    let post = send(addr, "POST /edge/metrics HTTP/1.1\r\nHost: a\r\nContent-Length: 0\r\n\r\n");
    assert_eq!((post.status, post.header("Allow")), (405, Some("GET, HEAD")));
}

#[test]
fn metrics_count_connection_failures() {
    let addr = gateway(dead_address(), |_| {});
    assert_eq!(send(addr, GET).status, 502);
    let body = send(addr, METRICS).body;
    assert_eq!(metric(&body, "edge_upstream_errors_total{kind=\"connect\"}"), Some(1));
    assert_eq!(metric(&body, "edge_requests_total{code=\"502\"}"), Some(1));
}

/// Endereço não-loopback desta máquina (o `connect` de UDP só escolhe a rota; nada é enviado).
fn local_non_loopback_ip() -> Option<IpAddr> {
    let socket = UdpSocket::bind("0.0.0.0:0").ok()?;
    socket.connect("192.0.2.1:9").ok()?;
    Some(socket.local_addr().ok()?.ip()).filter(|ip| !ip.is_loopback() && !ip.is_unspecified())
}

#[test]
fn metrics_reject_non_loopback_peers_with_403() {
    let upstream = Upstream::start(Duration::ZERO);
    let addr = gateway(upstream.addr, |c| c.listen = "0.0.0.0:0".parse().unwrap());
    let Some(ip) = local_non_loopback_ip() else {
        eprintln!("sem interface não-loopback: o 403 fica coberto pelo teste unitário de proxy::metrics_reply");
        return;
    };

    let external = SocketAddr::new(ip, addr.port());
    let forged = "GET /edge/metrics HTTP/1.1\r\nHost: a\r\nX-Forwarded-For: 127.0.0.1\r\nX-Real-IP: 127.0.0.1\r\n\r\n";
    let res = send(external, forged);
    assert_eq!(res.status, 403, "cabeçalhos não substituem o endereço TCP do par");
    assert!(!res.body.contains("edge_") && res.header("Content-Type") == Some("application/json"));
    assert_eq!(send(external, "GET /edge/metrics/ HTTP/1.1\r\nHost: a\r\n\r\n").status, 403);
    assert_eq!(send(external, "GET /edge/%6Detrics HTTP/1.1\r\nHost: a\r\n\r\n").status, 403);

    let local = SocketAddr::from(([127, 0, 0, 1], addr.port()));
    assert_eq!(send(local, METRICS).status, 200);
    assert_eq!(upstream.hits(), 0);
}
