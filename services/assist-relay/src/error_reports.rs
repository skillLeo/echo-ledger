//! Error reports to Sentry (docs/runbooks/MONITORING.md): panics and `error` log events, only when `SENTRY_DSN` is set.
//! A report carries the kind of error, its stack and place, a log event's fixed `event` label, the OS and the Rust
//! version: never the text of a panic or an error (it can quote what it was working on), other log fields,
//! breadcrumbs, user, request, extra data or the host name.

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

/// The log fields' context the tracing layer adds to a report.
const FIELDS: &str = "Rust Tracing Fields";

/// The contexts that go out: the OS, the Rust version and the log call's place in the code (module, file, line).
const KEPT_CONTEXTS: [&str; 3] = ["os", "rust", "Rust Tracing Location"];

/// What leaves the relay: the error's kind and stack, a log event's `event` label, the release, the OS and the Rust
/// version. Everything else goes.
pub fn scrub(mut event: Event<'static>) -> Event<'static> {
    // A panic's text can quote its data (slicing a string prints the string), and so can an error's Display.
    for exception in &mut event.exception.values {
        exception.value = None;
    }
    // A log event's message and fields can be free text: only its fixed `event` label stays, as the message.
    let label = match event.contexts.get(FIELDS) {
        Some(Context::Other(fields)) => fields.get("event").and_then(|value| value.as_str()).map(str::to_owned),
        _ => None,
    };
    event.message = label;
    event.contexts.retain(|name, _| KEPT_CONTEXTS.contains(&name.as_str()));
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
        // The id of a report is chance and may hold any three digits: here it always holds the code.
        let event_id = "5035035035034503a503503503503503".parse().unwrap();
        let mut event = Event { event_id, message: Some("message words".to_owned()), ..Event::default() };
        let fields = [("event", "provider_failed".into()), ("reason", "reason words".into()), ("code", 503.into())];
        let fields = fields.into_iter().map(|(name, value)| (name.to_owned(), value)).collect();
        event.contexts.insert(FIELDS.to_owned(), Context::Other(fields));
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
        let secrets = ["ali.khan", "query-secret", "vps-host-name", "breadcrumb words", "extra words", "tag words"];
        for secret in secrets.into_iter().chain(["message words", "reason words"]) {
            assert!(!events[0].contains(secret), "{secret} was sent: {}", events[0]);
        }
        assert!(events[0].contains("\"message\":\"provider_failed\""));
        // The code as a value, a number or a text.
        assert!(!events[0].contains(FIELDS) && !events[0].contains(":503") && !events[0].contains("\"503\""));
    }

    #[test]
    fn a_panic_is_sent_without_its_text() {
        let kept = Arc::new(Kept::default());
        let hub = hub(&kept);
        let caught = Arc::new(Mutex::new(None));
        let previous = std::panic::take_hook();
        let into = caught.clone();
        std::panic::set_hook(Box::new(move |info| {
            let event = sentry::integrations::panic::PanicIntegration::new().event_from_panic_info(info);
            *into.lock().unwrap() = Some(event);
        }));
        // `unwrap` on an error that carries data: the panic message quotes it.
        let failed: Result<(), String> = Err("panic words of a person".to_owned());
        let _ = std::panic::catch_unwind(|| failed.clone().unwrap());
        std::panic::set_hook(previous);

        let event = caught.lock().unwrap().take().expect("the panic was seen");
        assert!(event.exception.values[0].value.as_deref().unwrap_or_default().contains("panic words"));
        hub.capture_event(event);

        let events = kept.events();
        assert_eq!(events.len(), 1);
        assert!(!events[0].contains("panic words") && !events[0].contains("person"), "{}", events[0]);
        assert!(events[0].contains("\"type\":\"panic\""));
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
                tracing::error!(event = "provider_failed", code = 503, reason = "reason words", "message words {}", 1);
            });
        });

        let events = kept.events();
        assert_eq!(events.len(), 1, "{events:?}");
        assert!(events[0].contains("\"message\":\"provider_failed\""), "{}", events[0]);
        for words in ["info words", "warn words", "reason words", "message words"] {
            assert!(!events[0].contains(words), "{words} was sent: {}", events[0]);
        }
    }
}
