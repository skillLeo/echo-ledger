//! Error reports to Sentry (docs/runbooks/MONITORING.md): panics and `error` log events, only when `SENTRY_DSN` is set.
//! A report carries what the JSON log line carries (event names, ids, numbers, fixed labels) plus the stack of a panic:
//! never words, prompts, answers, tokens or keys, and no breadcrumbs, user, request, extra data or host name.

use std::borrow::Cow;
use std::sync::Arc;

use sentry::integrations::tracing::ErrorLayer;
use sentry::protocol::{Context, Event};
use sentry::{ClientInitGuard, ClientOptions};
use tracing::{Level, Subscriber};
use tracing_subscriber::Layer;
use tracing_subscriber::layer::Context as LayerContext;
use tracing_subscriber::registry::LookupSpan;

/// Starts error reports when `dsn` is set (`SENTRY_DSN`); `None` (nothing is sent) without one or with a wrong one.
/// Keep the guard until the process ends: dropping it sends what is still queued.
pub fn init(dsn: Option<&str>) -> Option<ClientInitGuard> {
    let options = options(dsn)?;
    // reqwest is built without a TLS provider of its own: the relay's is ring (as for the server's internal API).
    let _ = rustls::crypto::ring::default_provider().install_default();
    Some(sentry::init(options))
}

/// The client's settings, `None` without a usable DSN.
pub fn options(dsn: Option<&str>) -> Option<ClientOptions> {
    let dsn = dsn.map(str::trim).filter(|dsn| !dsn.is_empty())?.parse().ok()?;
    let mut options = ClientOptions::default();
    options.dsn = Some(dsn);
    options.release = sentry::release_name!();
    let environment = std::env::var("SENTRY_ENVIRONMENT").ok().filter(|name| !name.trim().is_empty());
    options.environment = Some(Cow::Owned(environment.unwrap_or_else(|| "production".to_owned())));
    // A fixed name, so the machine's host name is never read.
    options.server_name = Some(Cow::Borrowed("assist-relay"));
    options.send_default_pii = false;
    options.max_breadcrumbs = 0;
    options.attach_stacktrace = false;
    options.auto_session_tracking = false;
    options.before_send = Some(Arc::new(|event| Some(scrub(event))));
    Some(options)
}

/// What leaves the relay: the error's kind, message and stack, the release and the OS name. Everything else goes.
pub fn scrub(mut event: Event<'static>) -> Event<'static> {
    event.user = None;
    event.request = None;
    event.server_name = None;
    event.breadcrumbs = Default::default();
    event.extra.clear();
    event.tags.clear();
    if let Some(Context::Os(os)) = event.contexts.get_mut("os") {
        os.kernel_version = None;
    }
    event
}

/// The log layer that turns `error` events into reports; it does nothing while error reports are off. Lower levels
/// never reach Sentry, not even as breadcrumbs. A per-layer filter is not used: it needs a bare registry, and the
/// relay's subscriber is fmt's (it would panic at start).
pub struct ErrorsOnly(ErrorLayer);

impl std::fmt::Debug for ErrorsOnly {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("ErrorsOnly")
    }
}

pub fn layer() -> ErrorsOnly {
    ErrorsOnly(ErrorLayer::new())
}

impl<S> Layer<S> for ErrorsOnly
where
    S: Subscriber + for<'a> LookupSpan<'a>,
{
    fn on_event(&self, event: &tracing::Event<'_>, ctx: LayerContext<'_, S>) {
        if *event.metadata().level() == Level::ERROR {
            self.0.on_event(event, ctx);
        }
    }
}

#[cfg(test)]
mod tests {
    use std::sync::Mutex;

    use sentry::protocol::{Breadcrumb, OsContext, Request, User};
    use sentry::{Client, Envelope, Hub, Scope, Transport};

    use super::*;

    const DSN: &str = "https://public@sentry.invalid/1";

    /// Keeps the reports instead of sending them.
    #[derive(Default)]
    struct Kept(Mutex<Vec<Envelope>>);

    impl Transport for Kept {
        fn send_envelope(&self, envelope: Envelope) {
            self.0.lock().unwrap().push(envelope);
        }
    }

    impl Kept {
        fn events(&self) -> Vec<String> {
            let kept = self.0.lock().unwrap();
            let events = kept.iter().filter_map(|envelope| envelope.event());
            events.map(|event| serde_json::to_string(event).unwrap()).collect()
        }
    }

    fn hub(kept: &Arc<Kept>) -> Arc<Hub> {
        let mut options = options(Some(DSN)).unwrap();
        options.transport = Some(Arc::new(kept.clone()));
        Arc::new(Hub::new(Some(Arc::new(Client::from(options))), Arc::new(Scope::default())))
    }

    #[test]
    fn off_without_a_dsn() {
        assert!(options(None).is_none());
        assert!(options(Some("  ")).is_none());
        assert!(options(Some("not a dsn")).is_none());
        assert!(init(None).is_none());
        assert!(Hub::current().client().is_none());
    }

    #[test]
    fn settings_send_no_personal_data() {
        let options = options(Some(DSN)).unwrap();
        assert!(!options.send_default_pii);
        assert_eq!(options.max_breadcrumbs, 0);
        assert!(!options.auto_session_tracking);
        assert_eq!(options.server_name.as_deref(), Some("assist-relay"));
        assert!(options.before_send.is_some());
    }

    #[test]
    fn a_report_keeps_no_person_request_host_breadcrumbs_or_extra_data() {
        let kept = Arc::new(Kept::default());
        let hub = hub(&kept);
        let mut event = Event { message: Some("provider_failed".to_owned()), ..Event::default() };
        event.user = Some(User { email: Some("ali.khan@example.com".to_owned()), ..User::default() });
        let url = "https://relay.invalid/v1/assist?token=query-secret".parse().ok();
        event.request = Some(Request { url, ..Request::default() });
        event.server_name = Some(Cow::Borrowed("vps-host-name"));
        let crumb = Breadcrumb { message: Some("breadcrumb words".to_owned()), ..Breadcrumb::default() };
        event.breadcrumbs.values.push(crumb);
        event.extra.insert("prompt".to_owned(), "extra words".into());
        event.tags.insert("answer".to_owned(), "tag words".to_owned());
        let os = OsContext { kernel_version: Some("kernel-of-vps-host-name".to_owned()), ..OsContext::default() };
        event.contexts.insert("os".to_owned(), Context::Os(Box::new(os)));

        hub.capture_event(event);

        let events = kept.events();
        assert_eq!(events.len(), 1);
        for secret in ["ali.khan", "query-secret", "vps-host-name", "breadcrumb words", "extra words", "tag words"] {
            assert!(!events[0].contains(secret), "{secret} was sent: {}", events[0]);
        }
        assert!(events[0].contains("provider_failed"));
    }

    #[test]
    fn only_error_log_events_become_reports() {
        let kept = Arc::new(Kept::default());
        let hub = hub(&kept);
        // The relay's own subscriber, as logging::init sets it up.
        let subscriber = crate::logging::with_reports("info", std::io::sink);
        tracing::subscriber::with_default(subscriber, || {
            Hub::run(hub.clone(), || {
                tracing::info!(event = "session_started", words = "info words");
                tracing::warn!(event = "provider_slow", words = "warn words");
                tracing::error!(event = "provider_failed", code = 503);
            });
        });

        let events = kept.events();
        assert_eq!(events.len(), 1, "{events:?}");
        assert!(events[0].contains("provider_failed"));
        assert!(!events[0].contains("info words") && !events[0].contains("warn words"));
    }
}
