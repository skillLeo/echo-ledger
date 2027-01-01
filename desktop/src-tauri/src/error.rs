//! App-wide error type. Serialized to the UI as a plain message (never secrets).

#[derive(Debug, thiserror::Error)]
pub enum AppError {
    #[error("{0}")]
    Message(String),
    /// A refusal the window acts on (`session_active`'s "End it and start this one"): shown as its `text`, sent to the
    /// window as an object with its `code`, its `message` and every field of `detail`.
    #[error("{}", .detail["text"].as_str().unwrap_or_default())]
    Coded { code: String, detail: serde_json::Value },
    #[error("This computer is not signed in to an EchoLedger server yet.")]
    NotPaired,
    /// A call's start that waits: the call window came with its question (`said_yes::gate`). Nothing failed and nothing
    /// started, so whoever asked for the recording does not go on as if one ran.
    #[error("Nothing is recorded yet. The call window asks first whether everybody said yes.")]
    WaitsForYes,
    /// A request that didn't reach the server, or whose answer didn't come back: said in the app's own words
    /// ([`Connection`]), its transport text logged once where it happened (DP-B8).
    #[error("{0}")]
    Network(NetworkFailure),
    /// A non-2xx answer other than 401. `code` is the machine-readable `code` of docs/API.md (since v1.1);
    /// `retry_after_secs` is the `Retry-After` header in seconds (always present on a 429).
    #[error("{}", server_text(*.status, .message, .code.as_deref(), .retry_after_secs))]
    Server { status: u16, message: String, code: Option<String>, retry_after_secs: Option<u64> },
    #[error("Audio error: {0}")]
    Audio(String),
    #[error("This computer's secure storage did not answer, so the sign-in could not be kept: {0}")]
    Keychain(String),
    #[error("I/O error: {0}")]
    Io(#[from] std::io::Error),
    #[error("Data error: {0}")]
    Json(#[from] serde_json::Error),
    #[error("Tauri error: {0}")]
    Tauri(#[from] tauri::Error),
}

fn retry_hint(retry_after_secs: &Option<u64>) -> String {
    retry_after_secs.map(|n| format!(" Try again in {n} s.")).unwrap_or_default()
}

/// Answers whose `message` is written for people and names no vendor or key (plan limits, roles, the client workspace's
/// AI budget, docs/API.md): shown as they are. Every other code reads in the app's own words (`CODE_TEXT`, `coded_text`).
/// `turned_off` (2.0.0-bv): the console's Turn off now stopped dictation, Live Translate or project AI for a while; the
/// server says which, in the person's language.
const PLAIN_CODES: [&str; 13] = [
    "budget_exceeded", "storage_limit_reached", "device_limit_reached", "not_allowed", "ai_budget_reached", "no_client",
    "suggestion_not_found", "feature_not_in_plan", "seat_limit_reached", "limit_reached", "promo_other_plan", "storage_full",
    "turned_off",
];

/// Projects, filing rules and sending (since v1.5): what the app says, whatever words the server chose. The commands
/// that know more (which project has the rule, which address has no account) say that instead.
const CODE_TEXT: [(&str, &str); 46] = [
    ("invalid_parent", "A project can't go inside itself or one of its own folders. Pick another folder."),
    ("too_deep", "A project can be nested 4 levels deep at most. Pick a folder higher up."),
    ("rule_exists", "Another project already has this rule. Remove it there first, or file these recordings by something else."),
    ("rule_not_found", "That filing rule is no longer there."),
    ("recipient_not_found", "One of these emails has no account on this server, so nothing was sent. Check the addresses."),
    // Signing in and the account (since v1.5).
    ("invalid_credentials", "The email or password is not right. Check both and try again."),
    ("invalid_otp", "That code did not work. Type the 6-digit code your authenticator app shows now, or one of your recovery codes."),
    ("email_not_verified", "Your email address is not verified yet. Open the link in the email EchoLedger sent you, then sign in again."),
    ("invalid_code", "The browser sign-in did not finish: its code was wrong, already used or expired. Choose “Sign in in the browser” to start again."),
    ("owner_of_team", "You own a workspace that has other members. Hand it over to one of them on the console's Workspace page first, then delete your account."),
    // Sign-up and email codes, your own key and upgrades (since v1.6).
    ("sign_up_closed", "New accounts are not open on this server. Ask its owner for an invitation."),
    ("email_not_allowed", "This email address can't be used for an account here. Use another address."),
    ("sign_up_limit", "Too many new accounts were made from this network today. Try again tomorrow."),
    ("code_expired", "This code has expired or was tried too often. Choose “Send a new code”."),
    ("turnstile_failed", "The sign-up check did not pass. Try again in a moment."),
    ("invalid_key", "Groq did not accept this key. Copy it again from console.groq.com → API Keys, then paste it here."),
    ("request_pending", "You already asked for an upgrade. It is waiting for the owner to confirm it."),
    // Promo codes (since v1.6.2).
    ("invalid_promo_code", INVALID_PROMO_TEXT),
    // The server holds this computer's work for now (v1.6, P2.7): nothing failed, everything waits.
    ("maintenance", MAINTENANCE_TEXT),
    ("update_required", UPDATE_REQUIRED_TEXT),
    // The live captions' and Live Translate's tokens (D-135): the server's text names the engine and its key.
    ("provider_not_configured", NO_SPEECH_ENGINE_TEXT),
    ("provider_error", SPEECH_ENGINE_UNREACHABLE_TEXT),
    // The server's text names the AI vendor and its key: the app's own words instead.
    ("views_unavailable", "The other views of this transcript aren't available yet: the transcript must be finished, and AI must be set up on the server."),
    ("ai_unavailable", "AI isn't set up on the server yet. Ask the person who runs the console."),
    // The other documented refusals (docs/API.md "Error codes"), so their meaning stays without the server's text.
    ("current_device", "This is the device you are using. Sign it out in its own settings instead."),
    ("nothing_to_export", "None of these recordings has a finished transcript."),
    ("restore_expired", "This recording can no longer be restored: its time in Trash is over."),
    ("too_many_open_uploads", "Too many recordings are still uploading from this computer. Let them finish, then try again."),
    ("too_many_open_sessions", "Too many recordings of this computer are still open on the server. Finish or discard them, then try again."),
    ("duplicate_recording", "This file is already in your Library."),
    ("design_not_available", "The new design isn't open to try yet."),
    ("not_audio_only", "This recording is already transcribed, or its audio is still uploading."),
    // Transcribe later on a plan that transcribes with the person's own key, before one is added (2.0.0-j). The app
    // shows "Add my Groq key" beside this sentence (desktop/src/v2/library/organise.tsx keeps the same words).
    ("needs_transcription_key", "This plan transcribes with your own Groq key. Add it in Settings › Transcription key."),
    ("cannot_retranscribe", "This recording's audio isn't on the server yet, so it can't be transcribed again. Try again once it has uploaded."),
    // Improve a transcript (2.0.0-ab, RTX-01).
    ("not_running", "The transcript isn't being improved any more."),
    ("cannot_cancel", "This is the recording's first transcript, so it can't be stopped."),
    ("busy", "The transcript is being improved. Try again when it is done."),
    ("improved_often", "You can improve a recording 3 times a day. Try again tomorrow."),
    // A line that another device changed, or a recording improved, before the person's words came (`api::edit_refusal`); for
    // what else a person presses there the version has other sentences (`FIX_CLOSED_TEXT`, `NEWER_VERSION_TEXT`).
    ("line_changed", "This line has a newer text now. What you typed wasn't saved."),
    ("transcript_replaced", "This recording has a newer version of its text now. What you typed wasn't saved."),
    ("too_large", "This file is too large for the server."),
    ("too_many_labels", "A recording can have 20 labels at most. Remove one first."),
    ("session_required", "Captions need a recording to belong to. Start the recording again."),
    // Live Assist's (TRANSLATED_CODES) are assist_code_text's.
    // Call rules (2.0.0-w): 500 a person at most.
    ("too_many_rules", "You have 500 call rules, the most there can be. Remove one first."),
    // Audio that Free up space sent to the Trash (2.0.0-al): the recording page offers Restore audio for the first.
    ("audio_in_trash", AUDIO_IN_TRASH_TEXT),
    ("audio_gone", AUDIO_GONE_TEXT),
];

/// The codes whose sentence is said in the window's language (Live Assist's refusals, shown as they come), with the
/// assistant's name as `ca_names` says: [`assist_code_text`].
pub const TRANSLATED_CODES: [&str; 3] = ["budget_exhausted", "session_active", "session_ended"];

/// Live Assist's refusals (docs/API_ASSIST.md), written in the new name and said in the name `names` gives
/// (`assist::stop::named`: "Live Assist" while `ca_names` is off), before the window's language is put in.
pub(crate) fn assist_code_text(code: &str, names: bool) -> Option<String> {
    Some(crate::assist::stop::named(
        match code {
            "budget_exhausted" => "This month's Call Assistant time is used up. Captions go on.",
            "session_active" => "Call Assistant is already running for you on another device.",
            "session_ended" => "This Call Assistant session has ended.",
            _ => return None,
        },
        names,
    ))
}

/// `409 audio_in_trash` (Transcribe again, a copy, an export of a recording whose audio is in the Trash), in the app's
/// words; the recording page shows Restore audio beside it.
pub const AUDIO_IN_TRASH_TEXT: &str = "Audio is in the Trash. The transcript stays.";
/// `409 audio_gone` from Restore audio: the Trash let go of it.
pub const AUDIO_GONE_TEXT: &str = "This audio was deleted for good. The transcript stays.";

/// `409 transcript_replaced` from Accept or Dismiss: each version of a recording's text has its own suggested fixes.
pub const FIX_CLOSED_TEXT: &str = "That suggestion is no longer open.";
/// The same from Find and replace and Restore original: an Improve, or an earlier version that was chosen, came between.
pub const NEWER_VERSION_TEXT: &str = "This recording has a newer version of its text now. Nothing was changed.";

/// `503 provider_not_configured` from `stt/token` and `live-translate/token` (docs/API.md), in the app's words.
pub const NO_SPEECH_ENGINE_TEXT: &str = "No speech engine is set up for this language yet.";
/// `502 provider_error` from the same tokens: the engine refused or could not be reached.
pub const SPEECH_ENGINE_UNREACHABLE_TEXT: &str = "The speech engine could not be reached. Try again in a moment.";

/// Any other coded answer (D-135): the server's own text is never shown, as it can name an engine or a key; the app says
/// what kind of refusal it was. `validation_failed` (field errors written for people) and the plain codes above are kept.
fn coded_text(status: u16) -> &'static str {
    match status {
        404 | 410 => "That is no longer on the server.",
        429 => "The server is busy.",
        500.. => "The server could not do this right now. Try again later.",
        _ => "The server did not accept this.",
    }
}

/// What the app says about a promo code the server does not take (`422 invalid_promo_code`).
pub const INVALID_PROMO_TEXT: &str = "This promo code does not work: it is not known, it has ended or been used up, or you have used it already.";

/// What the app says while the server is in maintenance (`503 maintenance`).
pub const MAINTENANCE_TEXT: &str = "The server is in maintenance for a while. Your recordings wait on this computer and upload when it is back.";
/// What the app says while the server refuses this version (`426 update_required`).
pub const UPDATE_REQUIRED_TEXT: &str = "This version of EchoLedger is no longer accepted by the server. Update it: your recordings wait on this computer and upload after the update.";

/// Why the server holds this computer's work for now (v1.6, P2.7): nothing failed, it waits.
#[derive(Clone, Copy, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ServerHold {
    /// `503 maintenance`: try again after `Retry-After`.
    Maintenance,
    /// `426 update_required`: try again after updating this app.
    UpdateRequired,
}

/// The app's own sentence for a v1.5 error code, when it has one.
pub fn code_text(code: &str) -> Option<&'static str> {
    CODE_TEXT.iter().find(|(c, _)| *c == code).map(|(_, text)| *text)
}

fn server_text(status: u16, message: &str, code: Option<&str>, retry_after_secs: &Option<u64>) -> String {
    let message = message.trim();
    if code == Some("rate_limited") {
        return format!("The server is busy.{}", retry_hint(retry_after_secs));
    }
    // The app's own sentence. Live Assist's in the window's language (its windows say them as they come); the others
    // stay English, as pages still match some of them by their words (src/lib/improve.ts).
    if let Some(line) = code.and_then(|c| assist_code_text(c, crate::words::new_names())) {
        return crate::words::tr(&line);
    }
    if let Some(text) = code.and_then(code_text) {
        return text.to_string();
    }
    if code == Some("too_many_attempts") {
        let wait = retry_after_secs.map(crate::account::wait_text).unwrap_or_else(|| "a few minutes".into());
        return format!("Too many sign-in attempts. Wait {wait}, then try again.");
    }
    match code {
        Some(c) if PLAIN_CODES.contains(&c) && !message.is_empty() => message.to_string(),
        // An answer without a message (a proxy's empty 502, say) gives the status, not "Server returned 502: ".
        _ if message.is_empty() => format!("Server returned {status}.{}", retry_hint(retry_after_secs)),
        // Field errors are written for people: the message alone (the status says nothing to them).
        Some("validation_failed") => format!("{message}{}", retry_hint(retry_after_secs)),
        None => format!("Server returned {status}: {message}{}", retry_hint(retry_after_secs)),
        Some(_) => format!("{}{}", coded_text(status), retry_hint(retry_after_secs)),
    }
}

impl AppError {
    pub fn msg(text: impl Into<String>) -> Self {
        Self::Message(text.into())
    }

    /// [`AppError::Coded`]: `detail` is an object whose `text` is what it says.
    pub fn coded(code: &str, detail: serde_json::Value) -> Self {
        Self::Coded { code: code.into(), detail }
    }

    /// The server's machine-readable error code (`session_not_found`, `budget_exceeded`, ...), when it sent one.
    pub fn code(&self) -> Option<&str> {
        match self {
            Self::Server { code, .. } => code.as_deref(),
            Self::Coded { code, .. } => Some(code),
            _ => None,
        }
    }

    /// HTTP status of a server answer (401 is `NotPaired` and has none here).
    pub fn status(&self) -> Option<u16> {
        match self {
            Self::Server { status, .. } => Some(*status),
            _ => None,
        }
    }

    pub fn retry_after_secs(&self) -> Option<u64> {
        match self {
            Self::Server { retry_after_secs, .. } => *retry_after_secs,
            _ => None,
        }
    }

    /// The server holds the request for now (v1.6, P2.7): `503` with `maintenance`, or any `426` (Upgrade Required;
    /// the server sends `update_required`). Such an answer is never a failure: the work waits and tries again.
    pub fn hold(&self) -> Option<ServerHold> {
        match self {
            Self::Server { status: 503, code: Some(code), .. } if code == "maintenance" => Some(ServerHold::Maintenance),
            Self::Server { status: 426, .. } => Some(ServerHold::UpdateRequired),
            _ => None,
        }
    }

    /// The person's storage is full (contract 2.0.0-al): `507` (`storage_full`, apps from 2.2.0), or what an older app
    /// is sent for it, `403 storage_limit_reached` or `403 limit_reached` with `limit: storage_bytes` (which the client
    /// reads as `storage_full`, `ApiClient::answer_error`). The recording stays on this computer; never a failure.
    pub fn is_storage_full(&self) -> bool {
        match self {
            Self::Server { status: 507, .. } => true,
            Self::Server { code: Some(code), .. } => matches!(code.as_str(), "storage_full" | "storage_limit_reached"),
            _ => false,
        }
    }

    /// The route is not on this server (`404 not_found` for an unknown route, `405 method_not_allowed` when only
    /// other methods exist): a server older than the feature. `404 client_not_found` and the like are real answers.
    pub fn is_missing_route(&self) -> bool {
        match self {
            Self::Server { status, code, .. } => match code.as_deref() {
                Some(code) => matches!(code, "not_found" | "method_not_allowed"),
                None => matches!(status, 404 | 405),
            },
            _ => false,
        }
    }

    /// Errors that the same request will never get past: retrying them only wastes time and quota (docs/API.md
    /// "Error codes"). `upload_incomplete` (resume) and `verification_failed` (send again) are 4xx but recoverable;
    /// 408 and 429 are transient like 5xx and network failures.
    pub fn is_permanent(&self) -> bool {
        match self {
            Self::NotPaired => true,
            Self::Server { status, code, .. } => {
                (400..500).contains(status)
                    && *status != 408
                    && *status != 429
                    // 426: this version is refused for now; the same request goes through after the update.
                    && *status != 426
                    && !matches!(code.as_deref(), Some("upload_incomplete" | "verification_failed"))
            }
            _ => false,
        }
    }
}

/// Why a request didn't get through, as people are told it (DP-B8): one calm sentence for each, never the transport's
/// own words ("error sending request for url …", in English in an Urdu window too). Each is a core line
/// (src/i18n/coreWords.json), said in the window's language.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Connection {
    /// The server's name could not be looked up, or this computer has no network: offline.
    Offline,
    /// The network is there and the server didn't take the connection (refused, reset, no route to it).
    Unreachable,
    /// The server took the connection and didn't answer in time.
    TimedOut,
    /// The server's certificate, or its pin, was refused (A6.DR12): a network that reads the traffic, as some hotel
    /// and office networks do.
    Certificate,
    /// The connection broke after it was made, or anything else on the way.
    Lost,
}

impl Connection {
    pub const ALL: [Connection; 5] = [Self::Offline, Self::Unreachable, Self::TimedOut, Self::Certificate, Self::Lost];

    /// The English sentence (desktop/src/lib/connection.ts CONNECTION_WORDS knows them too).
    pub const fn sentence(self) -> &'static str {
        match self {
            Self::Offline => "You're offline. Check your internet connection and try again.",
            Self::Unreachable => "EchoLedger couldn't reach the server. Try again in a moment.",
            Self::TimedOut => "The server took too long to answer. Try again in a moment.",
            Self::Certificate => "The server's security certificate wasn't accepted, so EchoLedger didn't connect. Try again on another network.",
            Self::Lost => "The connection to the server was lost. Try again.",
        }
    }
}

/// A transport failure: its kind, which is what people read, and the transport's own text, which only the log gets.
#[derive(Clone, Debug)]
pub struct NetworkFailure {
    pub kind: Connection,
    pub detail: String,
}

impl std::fmt::Display for NetworkFailure {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&crate::words::tr(self.kind.sentence()))
    }
}

/// Tests make one from a few words: a server that couldn't be reached.
#[cfg(test)]
impl From<&str> for NetworkFailure {
    fn from(detail: &str) -> Self {
        Self { kind: Connection::Unreachable, detail: detail.into() }
    }
}

impl From<reqwest::Error> for AppError {
    fn from(mut e: reqwest::Error) -> Self {
        // reqwest's text carries the URL, and some of ours are signed (a recording's playback, an avatar, the account
        // export: ?expires=…&signature=…): the log keeps where it went, never its query, fragment or sign-in.
        if let Some(url) = e.url_mut() {
            url.set_query(None);
            url.set_fragment(None);
            let _ = url.set_username("");
            let _ = url.set_password(None);
        }
        let failure = NetworkFailure { kind: connection_of(&e), detail: network_detail(&e) };
        eprintln!("[echoledger] network ({:?}): {}", failure.kind, failure.detail);
        Self::Network(failure)
    }
}

/// The kind of a transport failure, from what reqwest and the system say about it (pure).
fn connection_of(e: &reqwest::Error) -> Connection {
    use std::io::ErrorKind;
    if tls_failure(e).is_some() {
        return Connection::Certificate;
    }
    let io = io_kind(e);
    if e.is_timeout() || io == Some(ErrorKind::TimedOut) {
        return Connection::TimedOut;
    }
    if e.is_connect() {
        let offline = looked_up_in_vain(e) || matches!(io, Some(ErrorKind::NetworkUnreachable | ErrorKind::NetworkDown | ErrorKind::HostUnreachable));
        return if offline { Connection::Offline } else { Connection::Unreachable };
    }
    Connection::Lost
}

/// The kind of the first system error in the cause chain.
fn io_kind(e: &(dyn std::error::Error + 'static)) -> Option<std::io::ErrorKind> {
    let mut current = Some(e);
    while let Some(err) = current {
        if let Some(io) = err.downcast_ref::<std::io::Error>() {
            return Some(io.kind());
        }
        current = err.source();
    }
    None
}

/// Whether the server's name could not be looked up: hyper-util says "dns error" for every resolver failure, in its
/// own words (never the system's, which are in the system's language).
fn looked_up_in_vain(e: &(dyn std::error::Error + 'static)) -> bool {
    let mut current = Some(e);
    while let Some(err) = current {
        if err.to_string() == "dns error" {
            return true;
        }
        current = err.source();
    }
    false
}

/// The text of a transport failure with its causes. reqwest's own message ("error sending request for url ...")
/// hides why the request failed; a certificate or pin rejection must be visible as such (A6.DR12).
fn network_detail(e: &reqwest::Error) -> String {
    if let Some(tls) = tls_failure(e) {
        return format!("the server's TLS certificate was not accepted ({tls})");
    }
    let mut text = e.to_string();
    let mut source = std::error::Error::source(e);
    while let Some(cause) = source {
        let part = cause.to_string();
        if !part.is_empty() && !text.contains(&part) {
            text.push_str(": ");
            text.push_str(&part);
        }
        source = cause.source();
    }
    text
}

/// Finds a rustls error in the cause chain. `std::io::Error::source()` skips the error it wraps, so io errors are
/// unwrapped with `get_ref()` (the handshake failure reaches reqwest as an io error around a `rustls::Error`).
fn tls_failure(e: &(dyn std::error::Error + 'static)) -> Option<String> {
    let mut current = Some(e);
    while let Some(err) = current {
        // A system error's source() skips the error it wraps, and the TLS connector wraps rustls's in two of them
        // (Other around InvalidData): each layer is looked inside.
        let mut layer = Some(err);
        while let Some(inner) = layer {
            if let Some(tls) = inner.downcast_ref::<rustls::Error>() {
                return Some(tls.to_string());
            }
            layer = inner.downcast_ref::<std::io::Error>().and_then(|io| io.get_ref()).map(|wrapped| wrapped as &(dyn std::error::Error + 'static));
        }
        current = err.source();
    }
    None
}

impl serde::Serialize for AppError {
    fn serialize<S: serde::Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        if let Self::Coded { code, detail } = self {
            let mut object = detail.as_object().cloned().unwrap_or_default();
            object.insert("code".into(), code.as_str().into());
            object.insert("message".into(), self.to_string().into());
            return serde::Serialize::serialize(&object, serializer);
        }
        serializer.serialize_str(&self.to_string())
    }
}

pub type AppResult<T> = Result<T, AppError>;

#[cfg(test)]
mod server_text_tests {
    use super::AppError;

    fn server(status: u16, message: &str, code: Option<&str>) -> AppError {
        AppError::Server { status, message: message.into(), code: code.map(String::from), retry_after_secs: None }
    }

    #[test]
    fn only_live_assist_s_sentences_follow_the_window_s_language() {
        // Pages match other sentences by their English words (src/lib/improve.ts): those stay English.
        // Each one is a core line with its Urdu, so an Urdu window says it in Urdu.
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        for code in super::TRANSLATED_CODES {
            assert_eq!(super::code_text(code), None, "{code}: only assist_code_text says it");
            // In both names (ca_names on and off).
            for names in [true, false] {
                let sentence = super::assist_code_text(code, names).unwrap_or_else(|| panic!("{code} has a sentence"));
                assert!(crate::words::known().contains(&sentence), "in src/i18n/coreWords.json: {sentence}");
                assert!(catalogue.get(&sentence).is_some_and(|ur| !ur.chars().any(|c| c.is_ascii_alphabetic())), "Urdu, no Latin word: {sentence}");
            }
        }
        assert!(!super::TRANSLATED_CODES.contains(&"busy") && !super::TRANSLATED_CODES.contains(&"needs_transcription_key"));
        assert_eq!(server(409, "x", Some("busy")).to_string(), "The transcript is being improved. Try again when it is done.");
        assert_eq!(server(409, "x", Some("improved_often")).to_string(), "You can improve a recording 3 times a day. Try again tomorrow.");
    }

    #[test]
    fn plan_limit_answers_read_as_plain_sentences() {
        assert_eq!(server(403, "Storage limit reached — raise it in Settings", Some("storage_limit_reached")).to_string(), "Storage limit reached — raise it in Settings");
        assert_eq!(server(403, "Device limit reached — raise it in Settings", Some("device_limit_reached")).to_string(), "Device limit reached — raise it in Settings");
        assert_eq!(server(403, "Only the workspace owner can delete recordings made by someone else.", Some("not_allowed")).to_string(), "Only the workspace owner can delete recordings made by someone else.");
        assert_eq!(server(403, "This month's AI budget ($5.00) is used up. Raise it in Settings → AI.", Some("ai_budget_reached")).to_string(), "This month's AI budget ($5.00) is used up. Raise it in Settings → AI.");
        assert_eq!(server(409, "File this recording under a client first.", Some("no_client")).to_string(), "File this recording under a client first.");
        // Turn off now (2.0.0-bv): the server's sentence names the feature and no vendor.
        assert_eq!(server(403, "Dictation is turned off for now. Try again later.", Some("turned_off")).to_string(), "Dictation is turned off for now. Try again later.");
        assert!(server(403, "Live Translate is turned off for now. Try again later.", Some("turned_off")).is_permanent());
    }

    #[test]
    fn transcribing_without_the_plan_s_own_key_says_where_to_add_it() {
        assert_eq!(
            server(403, "Add your transcription key first.", Some("needs_transcription_key")).to_string(),
            "This plan transcribes with your own Groq key. Add it in Settings › Transcription key."
        );
    }

    #[test]
    fn other_answers_keep_the_status() {
        assert_eq!(server(422, "The pairing code is invalid.", Some("validation_failed")).to_string(), "The pairing code is invalid.");
        assert_eq!(server(403, "", Some("storage_limit_reached")).to_string(), "Server returned 403.");
    }

    #[test]
    fn project_and_sharing_errors_read_as_the_app_s_own_plain_words() {
        assert_eq!(server(422, "The parent is invalid.", Some("invalid_parent")).to_string(), "A project can't go inside itself or one of its own folders. Pick another folder.");
        assert_eq!(server(422, "", Some("too_deep")).to_string(), "A project can be nested 4 levels deep at most. Pick a folder higher up.");
        assert!(server(409, "Duplicate.", Some("rule_exists")).to_string().starts_with("Another project already has this rule."));
        assert_eq!(server(404, "No query results", Some("rule_not_found")).to_string(), "That filing rule is no longer there.");
        assert!(server(404, "Recipient missing", Some("recipient_not_found")).to_string().contains("nothing was sent"));
        // Any other code: the app's words, never the server's text (D-135).
        assert_eq!(server(404, "Not found", Some("client_not_found")).to_string(), "That is no longer on the server.");
    }

    #[test]
    fn a_coded_answer_never_shows_the_server_s_text_which_can_name_an_engine() {
        // D-135: the captions' and Live Translate's tokens without an engine set up.
        let none = server(503, "AssemblyAI is not configured. Add its API key on API Credentials.", Some("provider_not_configured"));
        assert_eq!(none.to_string(), "No speech engine is set up for this language yet.");
        let refused = server(502, "Soniox refused the request: invalid key", Some("provider_error"));
        assert_eq!(refused.to_string(), "The speech engine could not be reached. Try again in a moment.");
        // A code the app has no words for: what kind of refusal, never the text.
        for (status, said) in [(500, "The server could not do this right now. Try again later."), (409, "The server did not accept this."), (410, "That is no longer on the server.")] {
            let answer = server(status, "ElevenLabs (scribe_v1) said: quota", Some("something_new")).to_string();
            assert_eq!(answer, said);
        }
        assert_eq!(server(402, "Allowance used", Some("budget_exhausted")).to_string(), crate::words::old_name_now("This month's Live Assist time is used up. Captions go on."));
        assert_eq!(server(409, "Active", Some("session_active")).to_string(), crate::words::old_name_now("Live Assist is already running for you on another device."));
        assert_eq!(super::assist_code_text("session_ended", true).as_deref(), Some("This Call Assistant session has ended."), "with ca_names");
        assert_eq!(super::assist_code_text("session_ended", false).as_deref(), Some("This Live Assist session has ended."));
        assert_eq!(super::assist_code_text("busy", true), None);
        // The AI answers (the server's real sentences name the vendor and its key).
        let views = server(409, "Claude declined to write the views for this transcript.", Some("views_unavailable"));
        assert_eq!(views.to_string(), "The other views of this transcript aren't available yet: the transcript must be finished, and AI must be set up on the server.");
        let ai = server(409, "Add the Anthropic key under API Credentials to use client notes, the brief and Ask.", Some("ai_unavailable"));
        assert_eq!(ai.to_string(), "AI isn't set up on the server yet. Ask the person who runs the console.");
        for text in [views.to_string(), ai.to_string()] {
            assert!(!text.contains("Claude") && !text.contains("Anthropic") && !text.contains("API Credentials"), "{text}");
        }
        let busy = AppError::Server { status: 429, message: "Groq rate limit".into(), code: Some("rate_limited".into()), retry_after_secs: Some(30) };
        assert_eq!(busy.to_string(), "The server is busy. Try again in 30 s.");
        for text in [none.to_string(), refused.to_string(), busy.to_string()] {
            assert!(!text.contains("AssemblyAI") && !text.contains("Soniox") && !text.contains("Groq") && !text.contains("API Credentials"), "{text}");
        }
    }

    #[test]
    fn a_full_storage_is_told_apart_in_every_form() {
        assert!(server(507, "Storage full", Some("storage_full")).is_storage_full());
        assert!(server(507, "", None).is_storage_full());
        assert!(server(403, "Storage limit reached", Some("storage_limit_reached")).is_storage_full());
        assert!(server(403, "Storage full", Some("storage_full")).is_storage_full(), "403 limit_reached with limit storage_bytes, as read");
        assert!(!server(403, "Monthly limit", Some("limit_reached")).is_storage_full());
        assert!(!server(500, "", None).is_storage_full());
        assert!(!AppError::NotPaired.is_storage_full());
        // The server's sentence is written for people.
        let full = "Storage full: new recordings can't be saved to your account. Free up space or get more storage.";
        assert_eq!(server(507, full, Some("storage_full")).to_string(), full);
        assert_eq!(server(409, "Audio is in the trash.", Some("audio_in_trash")).to_string(), super::AUDIO_IN_TRASH_TEXT);
        assert_eq!(server(409, "Gone.", Some("audio_gone")).to_string(), super::AUDIO_GONE_TEXT);
    }

    #[test]
    fn only_an_unknown_route_counts_as_a_missing_feature() {
        assert!(server(404, "Not found.", Some("not_found")).is_missing_route());
        assert!(server(405, "The DELETE method is not supported.", Some("method_not_allowed")).is_missing_route());
        assert!(server(404, "", None).is_missing_route());
        assert!(!server(404, "Unknown client.", Some("client_not_found")).is_missing_route());
        assert!(!server(500, "", None).is_missing_route());
        assert!(!AppError::NotPaired.is_missing_route());
    }

    #[test]
    fn an_answer_without_a_message_never_ends_in_a_dangling_colon() {
        assert_eq!(server(502, "", None).to_string(), "Server returned 502.");
        assert_eq!(server(500, "  ", None).to_string(), "Server returned 500.");
        let limited = AppError::Server { status: 429, message: String::new(), code: None, retry_after_secs: Some(30) };
        assert_eq!(limited.to_string(), "Server returned 429. Try again in 30 s.");
        assert_eq!(server(404, " Not found ", None).to_string(), "Server returned 404: Not found");
    }

    #[test]
    fn sign_in_answers_read_as_plain_words() {
        assert_eq!(server(422, "These credentials do not match our records.", Some("invalid_credentials")).to_string(), "The email or password is not right. Check both and try again.");
        assert!(server(422, "Invalid code.", Some("invalid_otp")).to_string().starts_with("That code did not work."));
        assert!(server(403, "Verify your email.", Some("email_not_verified")).to_string().starts_with("Your email address is not verified yet."));
        assert!(server(422, "", Some("invalid_code")).to_string().contains("Sign in in the browser"));
        assert!(server(409, "", Some("owner_of_team")).to_string().contains("Workspace page"));
        let locked = |secs| AppError::Server { status: 429, message: "Too many attempts.".into(), code: Some("too_many_attempts".into()), retry_after_secs: secs };
        assert_eq!(locked(Some(900)).to_string(), "Too many sign-in attempts. Wait 15 minutes, then try again.");
        assert_eq!(locked(Some(30)).to_string(), "Too many sign-in attempts. Wait 30 seconds, then try again.");
        assert_eq!(locked(None).to_string(), "Too many sign-in attempts. Wait a few minutes, then try again.");
        assert_eq!(server(403, "Screen moments are not in your plan", Some("feature_not_in_plan")).to_string(), "Screen moments are not in your plan");
        assert_eq!(server(403, "Your plan has 3 seats.", Some("seat_limit_reached")).to_string(), "Your plan has 3 seats.");
    }
}

#[cfg(test)]
mod connection_tests {
    use super::{AppError, Connection, connection_of};
    use std::io::{Read, Write};
    use std::net::TcpListener;
    use std::time::Duration;

    /// What a request to `url` fails with, from a client that waits at most a second.
    async fn failure(url: &str, client: reqwest::ClientBuilder) -> reqwest::Error {
        failure_within(url, client, Duration::from_secs(1)).await
    }

    async fn failure_within(url: &str, client: reqwest::ClientBuilder, wait: Duration) -> reqwest::Error {
        let _ = rustls::crypto::ring::default_provider().install_default();
        client.timeout(wait).build().unwrap().get(url).send().await.expect_err("it can't succeed")
    }

    /// How long a client waits for a request to a closed port, so that the refusal ends it
    /// and not the client's own limit: Windows tries a refused local connection again for
    /// about two seconds before it gives up.
    const PAST_A_REFUSAL: Duration = Duration::from_secs(20);

    /// A port nothing listens on.
    fn closed_port() -> u16 {
        TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port()
    }

    struct NoNames;
    impl reqwest::dns::Resolve for NoNames {
        fn resolve(&self, _: reqwest::dns::Name) -> reqwest::dns::Resolving {
            Box::pin(async { Err("no network".into()) })
        }
    }

    #[tokio::test]
    async fn a_name_that_cannot_be_looked_up_is_offline() {
        let e = failure("http://server.example.test/api/config", reqwest::Client::builder().dns_resolver(NoNames)).await;
        assert_eq!(connection_of(&e), Connection::Offline, "{e:?}");
    }

    #[tokio::test]
    async fn a_refused_connection_is_a_server_out_of_reach() {
        let e = failure_within(&format!("http://127.0.0.1:{}/api/config", closed_port()), reqwest::Client::builder(), PAST_A_REFUSAL).await;
        assert_eq!(connection_of(&e), Connection::Unreachable, "{e:?}");
    }

    #[tokio::test]
    async fn a_server_that_never_answers_timed_out() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let port = listener.local_addr().unwrap().port();
        // Takes the connection and keeps it open without a word.
        std::thread::spawn(move || {
            if let Ok((socket, _)) = listener.accept() {
                std::thread::sleep(Duration::from_secs(3));
                drop(socket);
            }
        });
        let e = failure(&format!("http://127.0.0.1:{port}/api/config"), reqwest::Client::builder()).await;
        assert_eq!(connection_of(&e), Connection::TimedOut, "{e:?}");
    }

    #[tokio::test]
    async fn a_connection_closed_before_the_answer_is_lost() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let port = listener.local_addr().unwrap().port();
        // Reads the request, then hangs up without an answer.
        std::thread::spawn(move || {
            if let Ok((mut socket, _)) = listener.accept() {
                let mut request = [0u8; 1024];
                let _ = socket.read(&mut request);
                let _ = socket.flush();
            }
        });
        let e = failure(&format!("http://127.0.0.1:{port}/api/config"), reqwest::Client::builder()).await;
        assert_eq!(connection_of(&e), Connection::Lost, "{e:?}");
    }

    #[tokio::test]
    async fn the_log_never_keeps_a_signed_link_s_query_or_a_sign_in() {
        let url = format!("http://someone:hunter2@127.0.0.1:{}/api/recordings/rec-1/audio?expires=1&signature=SECRET#private", closed_port());
        let e: AppError = failure_within(&url, reqwest::Client::builder(), PAST_A_REFUSAL).await.into();
        let AppError::Network(failure) = &e else { panic!("{e:?}") };
        assert!(failure.detail.contains("127.0.0.1") && failure.detail.contains("/api/recordings/rec-1/audio"), "where it went: {}", failure.detail);
        for secret in ["SECRET", "signature", "expires", "private", "someone", "hunter2"] {
            assert!(!failure.detail.contains(secret), "{secret} in: {}", failure.detail);
            assert!(!e.to_string().contains(secret), "{secret} in: {e}");
            assert!(!format!("{e:?}").contains(secret), "{secret} in: {e:?}");
        }
    }

    #[tokio::test]
    async fn people_read_the_calm_sentence_and_never_the_transport_s_words() {
        let e: AppError = failure_within(&format!("http://127.0.0.1:{}/api/config", closed_port()), reqwest::Client::builder(), PAST_A_REFUSAL).await.into();
        let AppError::Network(failure) = &e else { panic!("{e:?}") };
        assert!(failure.detail.contains("127.0.0.1"), "the log keeps the transport's words: {}", failure.detail);
        // As the window gets it (a command's error) and as a toast shows it.
        let shown = serde_json::to_value(&e).unwrap();
        assert_eq!(shown, serde_json::json!("EchoLedger couldn't reach the server. Try again in a moment."));
        assert_eq!(e.to_string(), Connection::Unreachable.sentence());
        for word in ["Network error", "error sending request", "127.0.0.1", "tcp", "Connection refused"] {
            assert!(!e.to_string().contains(word), "{word} in {e}");
        }
    }

    #[test]
    fn each_sentence_is_a_core_line_with_its_urdu() {
        // The window sends the core its lines in its language (words.rs): each sentence must be one it knows, with an
        // Urdu line the core takes, so an Urdu window never reads English here.
        let known = crate::words::known();
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        for kind in Connection::ALL {
            let sentence = kind.sentence().to_string();
            assert!(known.contains(&sentence), "in src/i18n/coreWords.json: {sentence}");
            let urdu = catalogue.get(&sentence).unwrap_or_else(|| panic!("no Urdu in ur.json: {sentence}"));
            let words = crate::words::accept("ur", [(sentence.clone(), urdu.clone())].into());
            assert_eq!(words.lines.get(&sentence), Some(urdu), "the core takes its Urdu line");
        }
        let distinct: std::collections::HashSet<_> = Connection::ALL.iter().map(|k| k.sentence()).collect();
        assert_eq!(distinct.len(), Connection::ALL.len());
    }

    #[test]
    fn the_window_knows_each_sentence() {
        // desktop/src/lib/connection.ts tells a connection failure by these sentences (in English, or as its catalogue says them).
        let window = include_str!("../../src/lib/connection.ts");
        for kind in Connection::ALL {
            assert!(window.contains(&format!("{:?}", kind.sentence())), "CONNECTION_WORDS lacks: {}", kind.sentence());
        }
    }
}
