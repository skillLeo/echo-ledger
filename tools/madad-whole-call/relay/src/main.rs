//! The relay for a pretend call. It is put together as services/assist-relay/src/main.rs does it, from the same settings,
//! with one difference: a company that hears a line again is asked at 127.0.0.1:`PRETEND_COMPANIES`, with a made-up key.
//! Its live answers run on the relay's own mocked models.

use std::error::Error;
use std::sync::Arc;

use assist_relay::config::{RelayConfig, Settings, Shared};
use assist_relay::hearing::Calls;
use assist_relay::hearing::ears::SecondEars;
use assist_relay::internal::{InternalApi, ProviderKeys, Reporter, spawn_provider_refresh};
use assist_relay::pack::Pack;
use assist_relay::provider::{MockStats, Providers};
use assist_relay::telemetry::LogSink;
use assist_relay::{Parts, app_state, logging, runtime, server};
use madad_engines::testing::{KEY, PretendVendor};
use madad_engines::quota::Quota;
use madad_engines::{Info, Key, Settings as EngineSettings, SetupError, registry};

fn main() -> Result<(), Box<dyn Error>> {
    let settings = Settings::from_env()?;
    logging::init(&settings.log);
    let companies = PretendVendor::at(std::env::var("PRETEND_COMPANIES")?.parse()?);
    runtime()?.block_on(run(settings, companies))
}

async fn run(settings: Settings, companies: PretendVendor) -> Result<(), Box<dyn Error>> {
    let file = Arc::new(RelayConfig::load(settings.config_path.as_ref())?);
    let config = Arc::new(Shared::new((*file).clone()));
    let url = settings.server_url.ok_or("RELAY_SERVER_URL is not set")?;
    let server = Arc::new(InternalApi::new(&url, settings.secrets.clone())?);
    spawn_provider_refresh(server.clone(), file.clone(), config.clone(), Arc::new(ProviderKeys::default()));

    let mut state = app_state(Parts {
        config: config.clone(),
        pack: Pack::built_in(),
        providers: Providers::mock(&file, Arc::new(MockStats::default())).0,
        telemetry: Arc::new(LogSink),
        reports: Arc::new(Reporter::spawn(server.clone())),
        secrets: settings.secrets.clone(),
        issuer: settings.token_issuer.clone(),
    });
    // The relay's own row, languages, patience and rests, and the real drivers. The server's key says which companies there
    // are, as always; what goes out is the made-up one, as nobody can read a key back.
    let judges = companies.clone();
    let make = move |id: &str, _: &Key, settings: &EngineSettings| {
        let info = paid(registry::info(id).ok_or(SetupError::UnknownEngine)?);
        Ok(companies.engine_of(info, KEY, settings))
    };
    let make_judge = move |id: &str, _: &Key, settings: &EngineSettings| {
        let info = registry::info(id).ok_or(SetupError::UnknownEngine)?;
        Ok(judges.judge_of(info, KEY, settings))
    };
    let ears = Arc::new(SecondEars::made_by(file.ears.clone(), file.again.clone(), Box::new(make), Box::new(make_judge)));
    state.calls = Calls::new(config, settings.token_issuer, ears);
    state.calls.fetch_keys(server.clone());
    state.calls.fetch_engine_rows(server.clone());
    state.calls.fetch_engine_keys(server.clone());
    state.calls.ask_who_must_stop(server.clone());
    state.calls.send_numbers(server);

    let listener = tokio::net::TcpListener::bind(settings.bind).await?;
    tracing::info!(event = "listening", addr = %settings.bind);
    server::serve(listener, state, stopped()).await?;
    Ok(())
}

/// Groq with a paid plan, as server/start.php has it. The driver keeps to the limit of the free one, 4 clips a minute for us,
/// whatever the server says: that is a fault of its own, and here it would leave the second half of the call with one ear.
fn paid(info: &'static Info) -> &'static Info {
    if info.id != "groq-whisper" {
        return info;
    }
    let quota = Quota { a_minute: Some(400), a_day: Some(20_000), ..info.quota };
    Box::leak(Box::new(Info { quota, ..*info }))
}

/// SIGTERM, as the real relay gets it.
async fn stopped() {
    use tokio::signal::unix::{SignalKind, signal};
    match signal(SignalKind::terminate()) {
        Ok(mut stop) => {
            stop.recv().await;
        }
        Err(_) => std::future::pending().await,
    }
}
