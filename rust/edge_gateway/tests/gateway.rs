//! Testes ponta a ponta: cliente TCP real → gateway → upstream falso.

use edge_gateway::idempotency::is_uuid_v4_or_v7;
use edge_gateway::{Config, Gateway};
use std::io::{Read, Write};
use std::net::{SocketAddr, TcpListener, TcpStream};
use std::sync::{Arc, Barrier, Mutex};
use std::time::Duration;

const KEY: &str = "0192f1c4-7b2a-7c3d-8e4f-5a6b7c8d9e0f";

struct Upstream {
    addr: SocketAddr,
    requests: Arc<Mutex<Vec<String>>>,
}

impl Upstream {
    fn start(delay: Duration) -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let requests = Arc::new(Mutex::new(Vec::new()));
        let log = Arc::clone(&requests);
        std::thread::spawn(move || {
            for stream in listener.incoming().flatten() {
                let log = Arc::clone(&log);
                std::thread::spawn(move || serve_one(stream, &log, delay));
            }
        });
        Self { addr, requests }
    }

    fn hits(&self) -> usize {
        self.requests.lock().unwrap().len()
    }
}

fn serve_one(mut stream: TcpStream, log: &Mutex<Vec<String>>, delay: Duration) {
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
    let _ = stream.write_all(
        b"HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nTransfer-Encoding: chunked\r\nConnection: keep-alive\r\n\r\n7\r\n{\"ok\":1\r\n1\r\n}\r\n0\r\n\r\n",
    );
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
