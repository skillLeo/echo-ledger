//! The relay binary: settings from the environment (README, "Settings"), JSON logs on standard output.

use std::process::ExitCode;
use std::sync::Arc;

use assist_relay::config::{ProviderMode, RelayConfig, Settings, Shared};
use assist_relay::internal::{InternalApi, NoReports, ProviderKeys, ReportSink, Reporter, spawn_provider_refresh};
use assist_relay::pack::Pack;
use assist_relay::provider::{Endpoints, Providers, Retry};
use assist_relay::telemetry::LogSink;

fn main() -> ExitCode {
    if std::env::args().nth(1).as_deref() == Some("--check-health") {
        return assist_relay::health_check(std::env::var("RELAY_BIND").ok().as_deref());
    }
    // Before anything can fail, so a start failure or a panic is reported too (only with SENTRY_DSN set).
    let _error_reports = assist_relay::error_reports::init(std::env::var("SENTRY_DSN").ok().as_deref());
    let settings = match Settings::from_env() {
        Ok(settings) => settings,
        Err(error) => {
            // A JSON line like every other start failure (DEPLOY.md's journal check finds them all as one event), at
            // the level RELAY_LOG asks for even when another setting is the wrong one.
            begin_the_log(&std::env::var("RELAY_LOG").unwrap_or_default());
            tracing::error!(event = "startup_failed", reason = %error);
            return ExitCode::from(2);
        }
    };
    begin_the_log(&settings.log);
    let runtime = match assist_relay::runtime() {
        Ok(runtime) => runtime,
        Err(error) => {
            eprintln!("assist-relay: the runtime could not start: {error}");
            return ExitCode::FAILURE;
        }
    };
    runtime.block_on(run(settings))
}

/// The first line of all says when this relay is the owner's trial, so that nobody takes it for the one of our customers.
fn begin_the_log(level: &str) {
    assist_relay::logging::init(level);
    if assist_relay::IS_TRIAL {
        tracing::warn!(event = "trial_relay", note = "built with MADAD_ALL_ON: it shows cards that are not for customers, never use it for them");
    }
}

async fn run(settings: Settings) -> ExitCode {
    let file = match RelayConfig::load(settings.config_path.as_ref()) {
        Ok(config) => Arc::new(config),
        Err(error) => {
            tracing::error!(event = "startup_failed", reason = %error);
            return ExitCode::from(2);
        }
    };
    let pack = match &settings.pack_dir {
        None => Pack::built_in(),
        Some(dir) => match Pack::load_dir(dir) {
            Ok(pack) => pack,
            Err(error) => {
                tracing::error!(event = "startup_failed", reason = %error);
                return ExitCode::from(2);
            }
        },
    };
    let config = Arc::new(Shared::new((*file).clone()));
    // With a server, the provider keys and the model catalog come from it, and usage goes back to it. Without one,
    // there are no keys and every live provider answers "not configured".
    let keys = Arc::new(ProviderKeys::default());
    let reports: Arc<dyn ReportSink> = match &settings.server_url {
        None => Arc::new(NoReports),
        Some(url) => match InternalApi::new(url, settings.secrets.clone()) {
            Ok(api) => {
                let api = Arc::new(api);
                spawn_provider_refresh(api.clone(), file.clone(), config.clone(), keys.clone());
                Arc::new(Reporter::spawn(api))
            }
            Err(error) => {
                tracing::error!(event = "startup_failed", reason = %error);
                return ExitCode::FAILURE;
            }
        },
    };
    let providers = match settings.providers {
        ProviderMode::Live => Providers::live_telling(keys, &Endpoints::default(), Retry::default(), reports.clone()),
        ProviderMode::Mock => Providers::mock_service(&file),
    };
    let pack_version = pack.version.clone();
    let state = assist_relay::app_state(assist_relay::Parts {
        config,
        pack,
        providers,
        telemetry: Arc::new(LogSink),
        reports,
        secrets: settings.secrets.clone(),
        issuer: settings.token_issuer.clone(),
    });
    // For captioned calls the server also gives the keys of their tickets, and those of the companies that hear a line
    // again, and it says which of their engines are open and which call must stop. The checks of a call get the pack of its
    // file from it. Nothing is asked while calls are switched off. It gets what both sides agreed in a call, and what each
    // call counted and cost.
    if let Some(Ok(api)) = settings.server_url.as_ref().map(|url| InternalApi::new(url, settings.secrets.clone())) {
        let api = Arc::new(api);
        state.calls.fetch_keys(api.clone());
        // The website is where the server is: its page of a call reads along here.
        if let Some(address) = &settings.server_url {
            state.calls.for_website(address);
        }
        state.calls.fetch_engine_rows(api.clone());
        state.calls.fetch_engine_keys(api.clone());
        state.calls.fetch_packs(api.clone());
        state.calls.save_agreements(api.clone());
        state.calls.ask_who_must_stop(api.clone());
        state.calls.send_numbers(api);
    }
    if state.calls.enabled() {
        assist_relay::hearing::compare::get_ready();
    }
    let listener = match tokio::net::TcpListener::bind(settings.bind).await {
        Ok(listener) => listener,
        Err(error) => {
            tracing::error!(event = "startup_failed", reason = %error, addr = %settings.bind);
            return ExitCode::FAILURE;
        }
    };
    let providers = match settings.providers {
        ProviderMode::Live => "live",
        ProviderMode::Mock => "mock",
    };
    tracing::info!(
        event = "listening",
        addr = %settings.bind,
        providers,
        server = settings.server_url.is_some(),
        pack = %pack_version,
        version = env!("CARGO_PKG_VERSION")
    );
    match assist_relay::server::serve(listener, state, shutdown_signal()).await {
        Ok(()) => {
            tracing::info!(event = "stopped");
            ExitCode::SUCCESS
        }
        Err(error) => {
            tracing::error!(event = "server_failed", reason = %error);
            ExitCode::FAILURE
        }
    }
}

/// Ctrl-C, or SIGTERM from systemd or Docker.
async fn shutdown_signal() {
    #[cfg(unix)]
    {
        let mut terminate = match tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate()) {
            Ok(signal) => signal,
            Err(_) => {
                let _ = tokio::signal::ctrl_c().await;
                return;
            }
        };
        tokio::select! {
            _ = tokio::signal::ctrl_c() => {}
            _ = terminate.recv() => {}
        }
    }
    #[cfg(not(unix))]
    {
        let _ = tokio::signal::ctrl_c().await;
    }
}
