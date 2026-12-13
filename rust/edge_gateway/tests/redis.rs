//! Rate limit distribuído: gateways reais → servidor RESP2 falso (parser próprio, independente do
//! `redis_store`) → upstream falso. Cobre o contador compartilhado e o fallback para a memória local.

use edge_gateway::{Config, Gateway};
use std::collections::HashMap;
use std::io::{BufRead, BufReader, Read, Write};
use std::net::{SocketAddr, TcpListener, TcpStream};
use std::sync::atomic::{AtomicU8, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

const UP: u8 = 0;
/// Derruba conexões abertas e novas sem responder (Redis caiu/reiniciou).
const DOWN: u8 = 1;
/// Aceita e lê, mas nunca responde (Redis travado).
const HANG: u8 = 2;

const HOUR_MS: u64 = 3_600_000;

#[derive(Default)]
struct Data {
    values: HashMap<Vec<u8>, Vec<u8>>,
    ttls: HashMap<Vec<u8>, u64>,
    commands: Vec<Vec<String>>,
}

struct FakeRedis {
    addr: SocketAddr,
    data: Arc<Mutex<Data>>,
    mode: Arc<AtomicU8>,
}

impl FakeRedis {
    fn start(password: Option<&'static str>) -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let data = Arc::new(Mutex::new(Data::default()));
        let mode = Arc::new(AtomicU8::new(UP));
        let (shared, state) = (Arc::clone(&data), Arc::clone(&mode));
        std::thread::spawn(move || {
            for stream in listener.incoming().flatten() {
                if state.load(Ordering::SeqCst) == DOWN {
                    continue; // fecha na hora
                }
                let (shared, state) = (Arc::clone(&shared), Arc::clone(&state));
                std::thread::spawn(move || serve(stream, &shared, &state, password));
            }
        });
        Self { addr, data, mode }
    }

    fn set_mode(&self, mode: u8) {
        self.mode.store(mode, Ordering::SeqCst);
    }

    fn keys(&self) -> Vec<String> {
        self.data.lock().unwrap().values.keys().map(|k| String::from_utf8_lossy(k).into_owned()).collect()
    }

    fn commands(&self) -> Vec<Vec<String>> {
        self.data.lock().unwrap().commands.clone()
    }
}

/// Lê um comando RESP (array de bulk strings) por vez e responde em ordem: aceita pipelines.
fn serve(stream: TcpStream, data: &Mutex<Data>, mode: &AtomicU8, password: Option<&str>) {
    let mut writer = stream.try_clone().unwrap();
    let mut reader = BufReader::new(stream);
    let mut authenticated = password.is_none();
    while let Some(args) = read_command(&mut reader) {
        match mode.load(Ordering::SeqCst) {
            DOWN => return,
            HANG => continue,
            _ => {}
        }
        let name = String::from_utf8_lossy(&args[0]).to_ascii_uppercase();
        let mut guard = data.lock().unwrap();
        guard.commands.push(args.iter().map(|a| String::from_utf8_lossy(a).into_owned()).collect());
        let reply = match (name.as_str(), args.len()) {
            ("AUTH", 2 | 3) => {
                authenticated = password == Some(String::from_utf8_lossy(&args[args.len() - 1]).as_ref());
                if authenticated { "+OK\r\n".to_string() } else { "-WRONGPASS invalid password\r\n".to_string() }
            }
            _ if !authenticated => "-NOAUTH Authentication required.\r\n".to_string(),
            ("PING", 1) => "+PONG\r\n".to_string(),
            ("SELECT", 2) => "+OK\r\n".to_string(),
            ("INCR", 2) => {
                let next = guard.values.get(&args[1]).map_or(0, |v| String::from_utf8_lossy(v).parse::<i64>().unwrap()) + 1;
                guard.values.insert(args[1].clone(), next.to_string().into_bytes());
                format!(":{next}\r\n")
            }
            ("PEXPIRE", 3) => {
                if guard.values.contains_key(&args[1]) {
                    let ttl = String::from_utf8_lossy(&args[2]).parse().unwrap();
                    guard.ttls.insert(args[1].clone(), ttl);
                    ":1\r\n".to_string()
                } else {
                    ":0\r\n".to_string()
                }
            }
            ("GET", 2) => match guard.values.get(&args[1]) {
                Some(v) => format!("${}\r\n{}\r\n", v.len(), String::from_utf8_lossy(v)),
                None => "$-1\r\n".to_string(),
            },
            ("SET", 3) => {
                guard.values.insert(args[1].clone(), args[2].clone());
                "+OK\r\n".to_string()
            }
            _ => format!("-ERR unknown command '{name}'\r\n"),
        };
        drop(guard);
        if writer.write_all(reply.as_bytes()).is_err() {
            return;
        }
    }
}

fn read_command(reader: &mut BufReader<TcpStream>) -> Option<Vec<Vec<u8>>> {
    let header = read_line(reader)?;
    let count: usize = header.strip_prefix('*')?.parse().ok()?;
    let mut args = Vec::with_capacity(count);
    for _ in 0..count {
        let len: usize = read_line(reader)?.strip_prefix('$')?.parse().ok()?;
        let mut arg = vec![0u8; len + 2];
        reader.read_exact(&mut arg).ok()?;
        arg.truncate(len);
        args.push(arg);
    }
    (!args.is_empty()).then_some(args)
}

fn read_line(reader: &mut BufReader<TcpStream>) -> Option<String> {
    let mut line = String::new();
    (reader.read_line(&mut line).ok()? > 0).then(|| line.trim_end().to_string())
}

/// Upstream que responde 200 a tudo e conta os acessos.
fn upstream() -> (SocketAddr, Arc<AtomicUsize>) {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    let addr = listener.local_addr().unwrap();
    let hits = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&hits);
    std::thread::spawn(move || {
        for mut stream in listener.incoming().flatten() {
            let counter = Arc::clone(&counter);
            std::thread::spawn(move || {
                let mut raw = Vec::new();
                let mut byte = [0u8; 1];
                while !raw.ends_with(b"\r\n\r\n") && stream.read(&mut byte).unwrap_or(0) == 1 {
                    raw.push(byte[0]);
                }
                counter.fetch_add(1, Ordering::SeqCst);
                let _ = stream.write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
            });
        }
    });
    (addr, hits)
}

fn gateway(upstream: SocketAddr, tune: impl FnOnce(&mut Config)) -> SocketAddr {
    let mut config = Config {
        listen: "127.0.0.1:0".parse().unwrap(),
        upstream,
        rate_burst: 1_000,
        rate_per_sec: 1_000.0,
        ..Config::default()
    };
    tune(&mut config);
    let gateway = Gateway::bind(config).unwrap();
    let addr = gateway.local_addr().unwrap();
    std::thread::spawn(move || gateway.serve());
    addr
}

/// Ajuste comum: limite `burst`, bucket local sem reposição relevante e janela de 1 h (sem virada
/// de janela durante o teste).
fn limited(burst: u32, redis: Option<String>) -> impl FnOnce(&mut Config) {
    move |config| {
        config.rate_burst = burst;
        config.rate_per_sec = 0.0001;
        config.rate_window = Some(Duration::from_millis(HOUR_MS));
        config.redis_url = redis.map(|url| url.parse().unwrap());
    }
}

/// (status, Retry-After)
fn get(addr: SocketAddr, authorization: Option<&str>) -> (u16, Option<u64>) {
    let mut stream = TcpStream::connect(addr).unwrap();
    stream.set_read_timeout(Some(Duration::from_secs(10))).unwrap();
    let auth = authorization.map(|a| format!("Authorization: {a}\r\n")).unwrap_or_default();
    stream.write_all(format!("GET /api/v1/wallet HTTP/1.1\r\nHost: api\r\n{auth}\r\n").as_bytes()).unwrap();
    let mut out = String::new();
    stream.read_to_string(&mut out).unwrap();
    let retry_after = out
        .lines()
        .take_while(|l| !l.is_empty())
        .find_map(|l| l.strip_prefix("Retry-After: ").map(|v| v.trim().parse().unwrap()));
    (out[9..12].parse().unwrap(), retry_after)
}

fn current_window() -> u64 {
    u64::try_from(SystemTime::now().duration_since(UNIX_EPOCH).unwrap().as_millis()).unwrap() / HOUR_MS
}

#[test]
fn gateways_share_one_counter_through_redis() {
    let redis = FakeRedis::start(Some("s3cret"));
    let (up, hits) = upstream();
    let url = format!("redis://:s3cret@{}/3", redis.addr);
    let a = gateway(up, limited(4, Some(url.clone())));
    let b = gateway(up, limited(4, Some(url)));
    let window = current_window();

    // Sozinho, cada gateway deixaria passar 4 (bucket local); juntos, o contador é um só.
    let mut statuses = vec![get(a, Some("Bearer 7|secret-token"))];
    for i in 0..7 {
        statuses.push(get(if i % 2 == 0 { b } else { a }, None));
    }
    let ok = statuses.iter().filter(|(s, _)| *s == 200).count();
    assert_eq!(ok, 4, "limite global de 4 entre as duas instâncias: {statuses:?}");
    assert!(statuses[..4].iter().all(|(s, _)| *s == 200));
    for (status, retry_after) in &statuses[4..] {
        assert_eq!(*status, 429);
        assert!(retry_after.is_some_and(|s| s >= 1), "429 com Retry-After");
    }
    assert_eq!(hits.load(Ordering::SeqCst), 4, "429 não chega ao upstream");

    // Chave por IP no formato edge:rl:{ip}:{janela}; credencial só como hash.
    let keys = redis.keys();
    let ip_key = keys.iter().find(|k| k.starts_with("edge:rl:127.0.0.1:")).expect("chave do IP");
    let index: u64 = ip_key.rsplit(':').next().unwrap().parse().unwrap();
    assert!(index == window || index == window + 1, "janela {index} (esperada {window})");
    assert!(keys.iter().any(|k| k.starts_with("edge:rl:cred:")), "chave da credencial: {keys:?}");
    assert!(keys.iter().all(|k| !k.contains("secret")), "o token nunca vai para o Redis: {keys:?}");

    let commands = redis.commands();
    assert!(commands.iter().any(|c| c == &["AUTH", "s3cret"]), "AUTH com a senha da URL");
    assert!(commands.iter().any(|c| c == &["SELECT", "3"]), "SELECT do banco da URL");
    let incr = commands.iter().filter(|c| c[0] == "INCR" && c[1] == *ip_key).count();
    assert_eq!(incr, 8, "toda requisição conta no contador atômico");
    assert!(commands.iter().any(|c| c[0] == "PEXPIRE" && c[1] == *ip_key && c[2] == (2 * HOUR_MS).to_string()));
    assert!(commands.iter().any(|c| c[0] == "GET" && c[1] == format!("edge:rl:127.0.0.1:{}", index - 1)));
}

#[test]
fn falls_back_to_local_memory_when_redis_is_unreachable() {
    let dead = TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap(); // porta liberada no drop
    let (up, hits) = upstream();
    let url = format!("redis://{dead}");
    let a = gateway(up, limited(2, Some(url.clone())));
    let b = gateway(up, limited(2, Some(url)));

    let started = Instant::now();
    let on_a: Vec<u16> = (0..3).map(|_| get(a, None).0).collect();
    let on_b: Vec<u16> = (0..3).map(|_| get(b, None).0).collect();
    // Sem Redis, cada instância aplica o próprio bucket: 2 por gateway, sem 5xx.
    assert_eq!(on_a, [200, 200, 429]);
    assert_eq!(on_b, [200, 200, 429]);
    assert_eq!(hits.load(Ordering::SeqCst), 4);
    assert!(started.elapsed() < Duration::from_secs(2), "fallback rápido: {:?}", started.elapsed());
}

#[test]
fn survives_a_redis_outage_and_resumes_sharing() {
    let redis = FakeRedis::start(None);
    let (up, _) = upstream();
    let url = format!("redis://{}", redis.addr);
    let tune = |url: String| {
        move |config: &mut Config| {
            limited(3, Some(url))(config);
            config.redis_retry = Duration::from_millis(200);
        }
    };
    let a = gateway(up, tune(url.clone()));
    let b = gateway(up, tune(url));

    assert_eq!(get(a, None).0, 200);
    assert_eq!(get(b, None).0, 200); // contador compartilhado = 2

    // Redis cai: o gateway A segue servindo pelo próprio bucket (intacto: 3) e nunca responde 5xx.
    redis.set_mode(DOWN);
    let during: Vec<u16> = (0..4).map(|_| get(a, None).0).collect();
    assert_eq!(during, [200, 200, 200, 429], "limite local durante a queda");

    // Redis volta: após o intervalo de nova tentativa, o contador compartilhado é usado de novo.
    redis.set_mode(UP);
    std::thread::sleep(Duration::from_millis(300));
    let before = redis.commands().len();
    assert_eq!(get(b, None).0, 200, "contador compartilhado = 3");
    // O bucket local de B ainda tem 2 tokens: o 429 só pode vir do contador compartilhado.
    assert_eq!(get(b, None).0, 429, "limite compartilhado retomado");
    assert!(redis.commands().len() > before, "o gateway voltou a falar com o Redis");
}

#[test]
fn hanging_redis_fails_fast_within_the_timeout() {
    let redis = FakeRedis::start(None);
    redis.set_mode(HANG);
    let (up, _) = upstream();
    let url = format!("redis://{}", redis.addr);
    let addr = gateway(up, move |config| {
        config.redis_url = Some(url.parse().unwrap());
        config.redis_timeout = Duration::from_millis(50);
        config.redis_retry = Duration::from_secs(60);
    });

    let started = Instant::now();
    let first = get(addr, None).0;
    let first_took = started.elapsed();
    let rest: Vec<u16> = (0..10).map(|_| get(addr, None).0).collect();
    let total = started.elapsed();

    assert_eq!(first, 200);
    assert!(rest.iter().all(|s| *s == 200), "{rest:?}");
    // 1ª: espera o timeout (50 ms) e cai para a memória; demais: Redis marcado fora, sem espera.
    assert!(first_took >= Duration::from_millis(45) && first_took < Duration::from_millis(500), "{first_took:?}");
    assert!(total - first_took < Duration::from_millis(500), "sem novas esperas: {:?}", total - first_took);
}
