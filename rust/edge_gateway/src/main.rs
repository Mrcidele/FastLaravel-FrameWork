use edge_gateway::{Config, Gateway};
use std::process::ExitCode;

fn main() -> ExitCode {
    let config = match Config::from_env() {
        Ok(config) => config,
        Err(error) => {
            eprintln!("edge_gateway: {error}");
            return ExitCode::from(2);
        }
    };
    let (listen, upstream, redis) = (config.listen, config.upstream, config.redis_url.clone());
    let gateway = match Gateway::bind(config) {
        Ok(gateway) => gateway,
        Err(error) => {
            eprintln!("edge_gateway: não foi possível escutar em {listen}: {error}");
            return ExitCode::FAILURE;
        }
    };
    eprintln!("edge_gateway: escutando em {listen}, upstream {upstream}");
    match &redis {
        Some(url) => eprintln!("edge_gateway: rate limit compartilhado via {url} (fallback: memória local)"),
        None => eprintln!("edge_gateway: rate limit em memória local (EDGE_REDIS_URL não definido)"),
    }
    match gateway.serve() {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("edge_gateway: {error}");
            ExitCode::FAILURE
        }
    }
}
