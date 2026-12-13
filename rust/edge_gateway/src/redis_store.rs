//! Cliente Redis mínimo (RESP2 sobre `std::net::TcpStream`, sem dependências) para o estado compartilhado
//! entre instâncias do gateway.
//!
//! Projetado para nunca atrasar a borda: timeout curto (padrão 50 ms) em conexão, escrita e leitura, e um
//! disjuntor próprio. Na primeira falha de rede o Redis fica marcado como indisponível por `retry` e todas as
//! chamadas devolvem [`RedisError::Unavailable`] na hora (quem chama usa a memória local); passado o
//! intervalo, uma única chamada sonda o servidor e, se responder, o uso compartilhado volta.

use std::fmt;
use std::io::{self, Read, Write};
use std::net::{SocketAddr, TcpStream, ToSocketAddrs};
use std::str::FromStr;
use std::sync::Mutex;
use std::time::{Duration, Instant};

pub const DEFAULT_TIMEOUT: Duration = Duration::from_millis(50);
pub const DEFAULT_RETRY: Duration = Duration::from_secs(1);

/// Limites do parser: um servidor (ou intermediário) malicioso não força alocações grandes.
const MAX_BULK_LEN: usize = 512 * 1024;
const MAX_ARRAY_LEN: usize = 1024;
const MAX_DEPTH: usize = 4;
const MAX_LINE: usize = 4 * 1024;
const MAX_IDLE_CONNECTIONS: usize = 32;

// ---------------------------------------------------------------------------------------------------
// URL

/// `redis://[[usuário]:senha@]host[:porta][/db]`. O `Debug`/`Display` nunca mostram a senha.
#[derive(Clone, PartialEq, Eq)]
pub struct RedisUrl {
    pub host: String,
    pub port: u16,
    pub db: u32,
    username: Option<String>,
    password: Option<String>,
}

impl RedisUrl {
    pub fn has_password(&self) -> bool {
        self.password.is_some()
    }
}

impl FromStr for RedisUrl {
    type Err = String;

    fn from_str(raw: &str) -> Result<Self, String> {
        let rest = raw
            .strip_prefix("redis://")
            .ok_or_else(|| "EDGE_REDIS_URL deve começar com redis:// (TLS não é suportado)".to_string())?;
        let (authority, path) = rest.split_once('/').unwrap_or((rest, ""));
        let (userinfo, hostport) = match authority.rsplit_once('@') {
            Some((userinfo, hostport)) => (Some(userinfo), hostport),
            None => (None, authority),
        };
        let (username, password) = match userinfo {
            None => (None, None),
            Some(info) => {
                let (user, pass) = info.split_once(':').unwrap_or(("", info));
                let user = percent_decode(user)?;
                (Some(user).filter(|u| !u.is_empty()), Some(percent_decode(pass)?).filter(|p| !p.is_empty()))
            }
        };

        let (host, port) = if let Some(bracketed) = hostport.strip_prefix('[') {
            let (host, after) = bracketed.split_once(']').ok_or("EDGE_REDIS_URL: IPv6 sem ']'")?;
            (host, after.strip_prefix(':'))
        } else {
            match hostport.rsplit_once(':') {
                Some((host, port)) => (host, Some(port)),
                None => (hostport, None),
            }
        };
        if host.is_empty() {
            return Err("EDGE_REDIS_URL sem host".into());
        }
        let port = match port {
            None | Some("") => 6379,
            Some(p) => p.parse().map_err(|_| format!("EDGE_REDIS_URL: porta inválida {p:?}"))?,
        };
        let db = match path.split(['?', '#']).next().unwrap_or("") {
            "" => 0,
            d => d.parse().map_err(|_| format!("EDGE_REDIS_URL: banco inválido {d:?}"))?,
        };
        Ok(Self { host: host.to_string(), port, db, username, password })
    }
}

impl fmt::Display for RedisUrl {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        let auth = if self.password.is_some() { "***@" } else { "" };
        if self.host.contains(':') {
            write!(f, "redis://{auth}[{}]:{}/{}", self.host, self.port, self.db)
        } else {
            write!(f, "redis://{auth}{}:{}/{}", self.host, self.port, self.db)
        }
    }
}

impl fmt::Debug for RedisUrl {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "RedisUrl({self})")
    }
}

fn percent_decode(value: &str) -> Result<String, String> {
    let bytes = value.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'%' {
            let hex = value.get(i + 1..i + 3).ok_or("EDGE_REDIS_URL: escape % incompleto")?;
            out.push(u8::from_str_radix(hex, 16).map_err(|_| "EDGE_REDIS_URL: escape % inválido")?);
            i += 3;
        } else {
            out.push(bytes[i]);
            i += 1;
        }
    }
    String::from_utf8(out).map_err(|_| "EDGE_REDIS_URL: credencial não é UTF-8".into())
}

// ---------------------------------------------------------------------------------------------------
// RESP2

#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Resp {
    Simple(String),
    Error(String),
    Integer(i64),
    /// `None` = bulk string nula (`$-1`).
    Bulk(Option<Vec<u8>>),
    /// `None` = array nulo (`*-1`).
    Array(Option<Vec<Resp>>),
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum RespError {
    InvalidType(u8),
    InvalidLength,
    InvalidInteger,
    MissingCrlf,
    TooLarge,
    TooDeep,
}

impl fmt::Display for RespError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::InvalidType(b) => write!(f, "tipo RESP desconhecido 0x{b:02x}"),
            Self::InvalidLength => f.write_str("comprimento RESP inválido"),
            Self::InvalidInteger => f.write_str("inteiro RESP inválido"),
            Self::MissingCrlf => f.write_str("CRLF ausente"),
            Self::TooLarge => f.write_str("resposta RESP grande demais"),
            Self::TooDeep => f.write_str("aninhamento RESP profundo demais"),
        }
    }
}

/// Serializa um comando como array de bulk strings (`*N\r\n$len\r\narg\r\n...`), binary-safe.
pub fn encode_command(args: &[&[u8]], out: &mut Vec<u8>) {
    out.extend_from_slice(format!("*{}\r\n", args.len()).as_bytes());
    for arg in args {
        out.extend_from_slice(format!("${}\r\n", arg.len()).as_bytes());
        out.extend_from_slice(arg);
        out.extend_from_slice(b"\r\n");
    }
}

/// Decodifica um valor do início de `buf`. `Ok(None)` = dados incompletos (leia mais e tente de novo);
/// `Ok(Some((valor, bytes consumidos)))` caso contrário.
pub fn parse(buf: &[u8]) -> Result<Option<(Resp, usize)>, RespError> {
    parse_at(buf, 0, 0)
}

fn parse_at(buf: &[u8], start: usize, depth: usize) -> Result<Option<(Resp, usize)>, RespError> {
    if depth > MAX_DEPTH {
        return Err(RespError::TooDeep);
    }
    let Some(&kind) = buf.get(start) else { return Ok(None) };
    let Some((line, after_line)) = read_line(buf, start + 1)? else { return Ok(None) };

    match kind {
        b'+' => Ok(Some((Resp::Simple(String::from_utf8_lossy(line).into_owned()), after_line))),
        b'-' => Ok(Some((Resp::Error(String::from_utf8_lossy(line).into_owned()), after_line))),
        b':' => Ok(Some((Resp::Integer(parse_int(line)?), after_line))),
        b'$' => {
            let len = parse_int(line)?;
            if len == -1 {
                return Ok(Some((Resp::Bulk(None), after_line)));
            }
            let len = usize::try_from(len).map_err(|_| RespError::InvalidLength)?;
            if len > MAX_BULK_LEN {
                return Err(RespError::TooLarge);
            }
            let end = after_line + len;
            if buf.len() < end + 2 {
                return Ok(None);
            }
            if &buf[end..end + 2] != b"\r\n" {
                return Err(RespError::MissingCrlf);
            }
            Ok(Some((Resp::Bulk(Some(buf[after_line..end].to_vec())), end + 2)))
        }
        b'*' => {
            let len = parse_int(line)?;
            if len == -1 {
                return Ok(Some((Resp::Array(None), after_line)));
            }
            let len = usize::try_from(len).map_err(|_| RespError::InvalidLength)?;
            if len > MAX_ARRAY_LEN {
                return Err(RespError::TooLarge);
            }
            let mut items = Vec::with_capacity(len);
            let mut cursor = after_line;
            for _ in 0..len {
                let Some((item, next)) = parse_at(buf, cursor, depth + 1)? else { return Ok(None) };
                items.push(item);
                cursor = next;
            }
            Ok(Some((Resp::Array(Some(items)), cursor)))
        }
        other => Err(RespError::InvalidType(other)),
    }
}

fn read_line(buf: &[u8], start: usize) -> Result<Option<(&[u8], usize)>, RespError> {
    let window = &buf[start.min(buf.len())..];
    match window.iter().position(|&b| b == b'\r') {
        Some(cr) if cr > MAX_LINE => Err(RespError::TooLarge),
        Some(cr) => match window.get(cr + 1) {
            None => Ok(None),
            Some(b'\n') => Ok(Some((&window[..cr], start + cr + 2))),
            Some(_) => Err(RespError::MissingCrlf),
        },
        None if window.len() > MAX_LINE => Err(RespError::TooLarge),
        None => Ok(None),
    }
}

fn parse_int(line: &[u8]) -> Result<i64, RespError> {
    std::str::from_utf8(line).ok().and_then(|s| s.parse().ok()).ok_or(RespError::InvalidInteger)
}

// ---------------------------------------------------------------------------------------------------
// Cliente

#[derive(Debug)]
pub enum RedisError {
    /// Disjuntor aberto: nem tentou (use a memória local).
    Unavailable,
    Io(io::Error),
    Protocol(String),
    /// Resposta `-ERR ...` do servidor (a conexão continua válida).
    Server(String),
}

impl fmt::Display for RedisError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Unavailable => f.write_str("redis indisponível (aguardando nova tentativa)"),
            Self::Io(e) => write!(f, "falha de rede com o redis: {e}"),
            Self::Protocol(e) => write!(f, "resposta inválida do redis: {e}"),
            Self::Server(e) => write!(f, "redis respondeu erro: {e}"),
        }
    }
}

struct Connection {
    stream: TcpStream,
    buf: Vec<u8>,
}

impl Connection {
    fn open(url: &RedisUrl, timeout: Duration) -> Result<Self, RedisError> {
        let deadline = Instant::now() + timeout;
        let addrs: Vec<SocketAddr> = (url.host.as_str(), url.port).to_socket_addrs().map_err(RedisError::Io)?.collect();
        let mut last = io::Error::new(io::ErrorKind::NotFound, "host do redis sem endereço");
        let mut connected = None;
        for addr in addrs {
            let remaining = deadline.saturating_duration_since(Instant::now());
            if remaining.is_zero() {
                last = io::Error::new(io::ErrorKind::TimedOut, "timeout ao conectar no redis");
                break;
            }
            match TcpStream::connect_timeout(&addr, remaining) {
                Ok(stream) => {
                    connected = Some(stream);
                    break;
                }
                Err(e) => last = e,
            }
        }
        let stream = connected.ok_or(RedisError::Io(last))?;
        stream.set_nodelay(true).map_err(RedisError::Io)?;
        stream.set_read_timeout(Some(timeout)).map_err(RedisError::Io)?;
        stream.set_write_timeout(Some(timeout)).map_err(RedisError::Io)?;
        let mut conn = Self { stream, buf: Vec::with_capacity(256) };

        let mut handshake: Vec<Vec<&[u8]>> = Vec::new();
        if let Some(password) = url.password.as_deref() {
            match url.username.as_deref() {
                Some(user) => handshake.push(vec![b"AUTH", user.as_bytes(), password.as_bytes()]),
                None => handshake.push(vec![b"AUTH", password.as_bytes()]),
            }
        }
        let db = url.db.to_string();
        if url.db != 0 {
            handshake.push(vec![b"SELECT", db.as_bytes()]);
        }
        if !handshake.is_empty() {
            for reply in conn.pipeline(&handshake)? {
                if let Resp::Error(e) = reply {
                    // Senha errada ou banco inexistente: trate como indisponível até a próxima tentativa.
                    return Err(RedisError::Protocol(format!("handshake recusado: {e}")));
                }
            }
        }
        Ok(conn)
    }

    /// Envia todos os comandos numa única escrita e lê uma resposta por comando.
    fn pipeline(&mut self, commands: &[Vec<&[u8]>]) -> Result<Vec<Resp>, RedisError> {
        let mut out = Vec::with_capacity(64 * commands.len());
        for command in commands {
            encode_command(command, &mut out);
        }
        self.stream.write_all(&out).map_err(RedisError::Io)?;

        let mut replies = Vec::with_capacity(commands.len());
        let mut chunk = [0u8; 4096];
        while replies.len() < commands.len() {
            match parse(&self.buf).map_err(|e| RedisError::Protocol(e.to_string()))? {
                Some((value, used)) => {
                    self.buf.drain(..used);
                    replies.push(value);
                }
                None => match self.stream.read(&mut chunk) {
                    Ok(0) => return Err(RedisError::Io(io::ErrorKind::UnexpectedEof.into())),
                    Ok(n) => self.buf.extend_from_slice(&chunk[..n]),
                    Err(e) => return Err(RedisError::Io(e)),
                },
            }
        }
        Ok(replies)
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Health {
    Up,
    /// Indisponível até `until`; depois disso a próxima chamada é a sonda.
    Down { until: Instant },
}

fn is_closed(error: &io::Error) -> bool {
    matches!(
        error.kind(),
        io::ErrorKind::UnexpectedEof | io::ErrorKind::ConnectionReset | io::ErrorKind::ConnectionAborted | io::ErrorKind::BrokenPipe
    )
}

pub struct RedisStore {
    url: RedisUrl,
    timeout: Duration,
    retry: Duration,
    idle: Mutex<Vec<Connection>>,
    health: Mutex<Health>,
}

impl RedisStore {
    pub fn new(url: RedisUrl, timeout: Duration, retry: Duration) -> Self {
        Self { url, timeout, retry, idle: Mutex::new(Vec::new()), health: Mutex::new(Health::Up) }
    }

    pub fn url(&self) -> &RedisUrl {
        &self.url
    }

    /// `false` enquanto o disjuntor estiver aberto (as chamadas caem direto na memória local).
    pub fn is_available(&self) -> bool {
        match *self.health.lock().unwrap_or_else(|p| p.into_inner()) {
            Health::Up => true,
            Health::Down { until } => Instant::now() >= until,
        }
    }

    /// Executa os comandos num único round trip. Falha de rede ou de protocolo abre o disjuntor.
    pub fn pipeline(&self, commands: &[Vec<&[u8]>]) -> Result<Vec<Resp>, RedisError> {
        self.admit(Instant::now())?;
        let pooled = self.idle.lock().unwrap_or_else(|p| p.into_inner()).pop();
        let reused = pooled.is_some();
        let mut result = self.run(pooled, commands);
        // Conexão ociosa fechada pelo servidor (ex.: Redis reiniciou): uma nova tentativa numa conexão
        // nova. Timeout não entra aqui (dobraria a espera).
        if reused && matches!(&result, Err(RedisError::Io(e)) if is_closed(e)) {
            result = self.run(None, commands);
        }
        match &result {
            Ok(_) => self.mark_up(),
            Err(error) => self.mark_down(error),
        }
        result
    }

    pub fn incr(&self, key: &str) -> Result<i64, RedisError> {
        match self.single(vec![b"INCR", key.as_bytes()])? {
            Resp::Integer(n) => Ok(n),
            other => Err(unexpected(&other)),
        }
    }

    /// `true` se o TTL foi aplicado (a chave existe).
    pub fn pexpire(&self, key: &str, ttl: Duration) -> Result<bool, RedisError> {
        let ms = ttl.as_millis().max(1).to_string();
        match self.single(vec![b"PEXPIRE", key.as_bytes(), ms.as_bytes()])? {
            Resp::Integer(n) => Ok(n == 1),
            other => Err(unexpected(&other)),
        }
    }

    pub fn get(&self, key: &str) -> Result<Option<Vec<u8>>, RedisError> {
        match self.single(vec![b"GET", key.as_bytes()])? {
            Resp::Bulk(value) => Ok(value),
            other => Err(unexpected(&other)),
        }
    }

    pub fn set(&self, key: &str, value: &[u8], ttl: Option<Duration>) -> Result<(), RedisError> {
        let ms = ttl.map(|t| t.as_millis().max(1).to_string());
        let mut command: Vec<&[u8]> = vec![b"SET", key.as_bytes(), value];
        if let Some(ms) = ms.as_deref() {
            command.extend_from_slice(&[b"PX", ms.as_bytes()]);
        }
        match self.single(command)? {
            Resp::Simple(ok) if ok == "OK" => Ok(()),
            other => Err(unexpected(&other)),
        }
    }

    fn single(&self, command: Vec<&[u8]>) -> Result<Resp, RedisError> {
        let reply = self.pipeline(&[command])?.pop().ok_or_else(|| RedisError::Protocol("sem resposta".into()))?;
        match reply {
            Resp::Error(e) => Err(RedisError::Server(e)),
            other => Ok(other),
        }
    }

    fn admit(&self, now: Instant) -> Result<(), RedisError> {
        let mut health = self.health.lock().unwrap_or_else(|p| p.into_inner());
        match *health {
            Health::Up => Ok(()),
            Health::Down { until } if now < until => Err(RedisError::Unavailable),
            Health::Down { .. } => {
                // Esta chamada é a sonda; as concorrentes continuam na memória local até ela responder.
                *health = Health::Down { until: now + self.retry };
                Ok(())
            }
        }
    }

    fn mark_up(&self) {
        let mut health = self.health.lock().unwrap_or_else(|p| p.into_inner());
        if *health != Health::Up {
            *health = Health::Up;
            eprintln!("edge_gateway: redis {} restabelecido, rate limit compartilhado de novo", self.url);
        }
    }

    fn mark_down(&self, error: &RedisError) {
        if matches!(error, RedisError::Unavailable | RedisError::Server(_)) {
            return;
        }
        let mut health = self.health.lock().unwrap_or_else(|p| p.into_inner());
        if *health == Health::Up {
            eprintln!("edge_gateway: {error}; usando memória local por {:?} ({})", self.retry, self.url);
        }
        *health = Health::Down { until: Instant::now() + self.retry };
        drop(health);
        // As conexões ociosas provavelmente morreram junto.
        self.idle.lock().unwrap_or_else(|p| p.into_inner()).clear();
    }

    fn run(&self, pooled: Option<Connection>, commands: &[Vec<&[u8]>]) -> Result<Vec<Resp>, RedisError> {
        let mut conn = match pooled {
            Some(conn) => conn,
            None => Connection::open(&self.url, self.timeout)?,
        };
        let replies = conn.pipeline(commands)?;
        self.checkin(conn);
        Ok(replies)
    }

    fn checkin(&self, conn: Connection) {
        if !conn.buf.is_empty() {
            return; // bytes sobrando = conexão dessincronizada: descarta
        }
        let mut idle = self.idle.lock().unwrap_or_else(|p| p.into_inner());
        if idle.len() < MAX_IDLE_CONNECTIONS {
            idle.push(conn);
        }
    }
}

fn unexpected(reply: &Resp) -> RedisError {
    match reply {
        Resp::Error(e) => RedisError::Server(e.clone()),
        other => RedisError::Protocol(format!("tipo de resposta inesperado: {other:?}")),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn encoded(args: &[&[u8]]) -> Vec<u8> {
        let mut out = Vec::new();
        encode_command(args, &mut out);
        out
    }

    #[test]
    fn encodes_commands_as_binary_safe_bulk_arrays() {
        assert_eq!(encoded(&[b"INCR", b"edge:rl:127.0.0.1:42"]), b"*2\r\n$4\r\nINCR\r\n$20\r\nedge:rl:127.0.0.1:42\r\n");
        assert_eq!(encoded(&[b"SET", b"k", b"a\r\nb", b"PX", b"50"]), b"*5\r\n$3\r\nSET\r\n$1\r\nk\r\n$4\r\na\r\nb\r\n$2\r\nPX\r\n$2\r\n50\r\n");
        assert_eq!(encoded(&[b"GET", b""]), b"*2\r\n$3\r\nGET\r\n$0\r\n\r\n");
        // O que foi serializado é lido de volta pelo próprio parser.
        let (value, used) = parse(&encoded(&[b"PEXPIRE", b"k", b"2000"])).unwrap().unwrap();
        assert_eq!(used, encoded(&[b"PEXPIRE", b"k", b"2000"]).len());
        assert_eq!(value, Resp::Array(Some(vec![
            Resp::Bulk(Some(b"PEXPIRE".to_vec())),
            Resp::Bulk(Some(b"k".to_vec())),
            Resp::Bulk(Some(b"2000".to_vec())),
        ])));
    }

    #[test]
    fn parses_every_resp2_type() {
        let cases: &[(&[u8], Resp)] = &[
            (b"+OK\r\n", Resp::Simple("OK".into())),
            (b"-ERR wrong type\r\n", Resp::Error("ERR wrong type".into())),
            (b":42\r\n", Resp::Integer(42)),
            (b":-7\r\n", Resp::Integer(-7)),
            (b"$5\r\nhello\r\n", Resp::Bulk(Some(b"hello".to_vec()))),
            (b"$0\r\n\r\n", Resp::Bulk(Some(Vec::new()))),
            (b"$-1\r\n", Resp::Bulk(None)),
            (b"$4\r\na\r\nb\r\n", Resp::Bulk(Some(b"a\r\nb".to_vec()))),
            (b"*-1\r\n", Resp::Array(None)),
            (b"*0\r\n", Resp::Array(Some(Vec::new()))),
            (b"*3\r\n:1\r\n$-1\r\n*1\r\n+x\r\n", Resp::Array(Some(vec![
                Resp::Integer(1),
                Resp::Bulk(None),
                Resp::Array(Some(vec![Resp::Simple("x".into())])),
            ]))),
        ];
        for (raw, expected) in cases {
            assert_eq!(parse(raw), Ok(Some((expected.clone(), raw.len()))), "{}", String::from_utf8_lossy(raw));
        }
    }

    #[test]
    fn incomplete_input_asks_for_more_bytes_at_every_cut() {
        let full: &[u8] = b"*3\r\n:1\r\n$5\r\nhello\r\n+OK\r\n";
        for cut in 0..full.len() {
            assert_eq!(parse(&full[..cut]), Ok(None), "corte em {cut}");
        }
        // Pipeline: duas respostas coladas são lidas uma de cada vez.
        let two = b":1\r\n:1\r\n$-1\r\n";
        let (first, used) = parse(two).unwrap().unwrap();
        assert_eq!((first, used), (Resp::Integer(1), 4));
        assert_eq!(parse(&two[used..]).unwrap().unwrap().0, Resp::Integer(1));
    }

    #[test]
    fn rejects_malformed_or_oversized_replies() {
        assert_eq!(parse(b"!oops\r\n"), Err(RespError::InvalidType(b'!')));
        assert_eq!(parse(b":abc\r\n"), Err(RespError::InvalidInteger));
        assert_eq!(parse(b"$-2\r\n"), Err(RespError::InvalidLength));
        assert_eq!(parse(b"$3\r\nabcXY"), Err(RespError::MissingCrlf));
        assert_eq!(parse(b"+OK\rX"), Err(RespError::MissingCrlf));
        assert_eq!(parse(format!("${}\r\n", MAX_BULK_LEN + 1).as_bytes()), Err(RespError::TooLarge));
        assert_eq!(parse(format!("*{}\r\n", MAX_ARRAY_LEN + 1).as_bytes()), Err(RespError::TooLarge));
        assert_eq!(parse(b"*1\r\n*1\r\n*1\r\n*1\r\n*1\r\n*1\r\n:1\r\n"), Err(RespError::TooDeep));
        assert_eq!(parse(&[b'+'; MAX_LINE + 2]), Err(RespError::TooLarge));
    }

    #[test]
    fn parses_urls_and_never_prints_the_password() {
        let url: RedisUrl = "redis://:s3cr%40t@redis:6380/2".parse().unwrap();
        assert_eq!((url.host.as_str(), url.port, url.db, url.has_password()), ("redis", 6380, 2, true));
        assert_eq!(url.password.as_deref(), Some("s3cr@t"));
        assert_eq!(url.to_string(), "redis://***@redis:6380/2");
        assert!(!format!("{url:?}").contains("s3cr"));

        let acl: RedisUrl = "redis://edge:pw@10.0.0.5".parse().unwrap();
        assert_eq!((acl.username.as_deref(), acl.port, acl.db), (Some("edge"), 6379, 0));
        let v6: RedisUrl = "redis://[::1]:7000/1".parse().unwrap();
        assert_eq!((v6.host.as_str(), v6.port, v6.db), ("::1", 7000, 1));
        assert_eq!(v6.to_string(), "redis://[::1]:7000/1");

        for invalid in ["rediss://redis:6379", "http://redis", "redis://", "redis://h:porta", "redis://h:1/x", "redis://:%zz@h", "redis://[::1"] {
            assert!(invalid.parse::<RedisUrl>().is_err(), "{invalid}");
        }
    }

    #[test]
    fn unreachable_redis_opens_the_breaker_and_fails_fast() {
        let dead = std::net::TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap();
        let store = RedisStore::new(format!("redis://{dead}").parse().unwrap(), DEFAULT_TIMEOUT, Duration::from_secs(60));
        assert!(matches!(store.incr("k"), Err(RedisError::Io(_))));
        assert!(!store.is_available());

        let started = Instant::now();
        assert!(matches!(store.get("k"), Err(RedisError::Unavailable)));
        assert!(started.elapsed() < Duration::from_millis(5), "com o disjuntor aberto não há tentativa de rede");
    }

    #[test]
    fn idle_connection_closed_by_the_server_is_replaced_transparently() {
        use std::io::{Read as _, Write as _};
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let server = std::thread::spawn(move || {
            // Cada conexão responde um único INCR e fecha (como um Redis que reiniciou).
            for reply in [b":1\r\n", b":2\r\n"] {
                let (mut stream, _) = listener.accept().unwrap();
                let mut buf = [0u8; 256];
                let _ = stream.read(&mut buf).unwrap();
                stream.write_all(reply).unwrap();
            }
        });
        let store = RedisStore::new(format!("redis://{addr}").parse().unwrap(), Duration::from_secs(1), Duration::from_secs(60));
        assert_eq!(store.incr("k").unwrap(), 1);
        std::thread::sleep(Duration::from_millis(50)); // o servidor já fechou a conexão ociosa
        assert_eq!(store.incr("k").unwrap(), 2, "nova conexão, sem cair para a memória local");
        assert!(store.is_available());
        server.join().unwrap();
    }
}
