//! The relay for a pretend call. It is put together as services/assist-relay/src/main.rs does it, from the same settings,
//! with one difference: a company that hears a line again, checks one or translates one is asked at
//! 127.0.0.1:`PRETEND_COMPANIES`, with a made-up key.
//! Its live answers run on the relay's own mocked models.

use std::error::Error;
use std::sync::Arc;

use assist_relay::checks::look::LogCosts;
use assist_relay::checks::run::Kit;
use assist_relay::config::{RelayConfig, Settings, Shared};
use assist_relay::hearing::Calls;
use assist_relay::hearing::translate::Translator;
use assist_relay::hearing::ears::SecondEars;
use assist_relay::internal::{InternalApi, ProviderKeys, Reporter, spawn_provider_refresh};
use assist_relay::pack::Pack;
use assist_relay::provider::{Providers, Rest};
use assist_relay::telemetry::LogSink;
use assist_relay::{Parts, app_state, logging, runtime, server};
use madad_engines::testing::{KEY, PretendVendor};
use madad_engines::{Key, Settings as EngineSettings, SetupError, Sound, registry};

fn main() -> Result<(), Box<dyn Error>> {
    let settings = Settings::from_env()?;
    logging::init(&settings.log);
    let port = std::env::var("PRETEND_COMPANIES")?.parse()?;
    runtime()?.block_on(run(settings, port))
}

async fn run(settings: Settings, port: u16) -> Result<(), Box<dyn Error>> {
    let companies = PretendVendor::at(port);
    let file = Arc::new(RelayConfig::load(settings.config_path.as_ref())?);
    let config = Arc::new(Shared::new((*file).clone()));
    let url = settings.server_url.ok_or("RELAY_SERVER_URL is not set")?;
    let server = Arc::new(InternalApi::new(&url, settings.secrets.clone())?);
    spawn_provider_refresh(server.clone(), file.clone(), config.clone(), Arc::new(ProviderKeys::default()));

    let reports = Arc::new(Reporter::spawn(server.clone()));
    let mut state = app_state(Parts {
        config: config.clone(),
        pack: Pack::built_in(),
        providers: Providers::mock_service(&file),
        telemetry: Arc::new(LogSink),
        reports: reports.clone(),
        secrets: settings.secrets.clone(),
        issuer: settings.token_issuer.clone(),
    });
    // The relay's own row, languages, patience and rests, and the real drivers. The server's key says which companies there
    // are, as always; what goes out is the made-up one, as nobody can read a key back.
    let judges = companies.clone();
    let make = move |id: &str, _: &Key, settings: &EngineSettings| {
        let info = registry::info(id).ok_or(SetupError::UnknownEngine)?;
        // OpenAI does not stand on our privacy page yet, so no customer's sound goes there. The sound here is invented.
        let sound = if id == "gpt-transcribe" { Sound::Test } else { settings.sound };
        Ok(companies.engine_of(info, KEY, &EngineSettings { sound, ..settings.clone() }))
    };
    let make_judge = move |id: &str, _: &Key, settings: &EngineSettings| {
        let info = registry::info(id).ok_or(SetupError::UnknownEngine)?;
        Ok(judges.judge_of(info, KEY, settings))
    };
    let ears = Arc::new(SecondEars::made_by(file.ears.clone(), file.again.clone(), Box::new(make), Box::new(make_judge)));
    let models = format!("http://127.0.0.1:{port}");
    // One pause for both while our account gets no answers, and the server is told, as the real relay does it.
    let rest = Rest::new(reports);
    let checks = Arc::new(Kit::at(&models, config.clone(), Arc::new(LogCosts)).sharing(rest.clone()));
    let translator = Arc::new(Translator::at(&models, config.clone(), Arc::new(LogCosts)).sharing(rest));
    state.calls = Calls::with_models(config, settings.token_issuer, ears, checks, translator);
    state.calls.fetch_keys(server.clone());
    state.calls.for_website(&url);
    state.calls.fetch_engine_rows(server.clone());
    state.calls.fetch_engine_keys(server.clone());
    state.calls.fetch_packs(server.clone());
    state.calls.save_agreements(server.clone());
    state.calls.ask_who_must_stop(server.clone());
    state.calls.send_numbers(server);
    // Otherwise the first line of the call waits for the lists of words, and the times of this call say so.
    if state.calls.enabled() {
        assist_relay::hearing::compare::get_ready();
    }

    // As the real relay does, before it takes a call.
    assist_relay::hearing::compare::get_ready();
    let listener = tokio::net::TcpListener::bind(settings.bind).await?;
    tracing::info!(event = "listening", addr = %settings.bind);
    server::serve(listener, state, stopped()).await?;
    Ok(())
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
