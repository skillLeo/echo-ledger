//! A Live Assist session's server side (docs/API_ASSIST.md 1.9.0-g "Sessions"): started with
//! `POST /api/assist/sessions`, its relay connection kept by [`super::client`] with tokens from
//! `POST /api/assist/sessions/{id}/token`, ended with `POST /api/assist/sessions/{id}/end`. The card's side is
//! [`super::card`] and [`super::live`].

use std::sync::Arc;

use serde::Serialize;

use super::client::{AssistEvent, EndReason, RelayGrant};
use crate::net::models::{AssistRelayDto, AssistStartAnswer};

/// What `assist_start` gives the window (the card's `AssistStarted`).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct AssistStarted {
    pub session_id: String,
    /// The session started from a prep: it gets no after-call card.
    pub auto_saved: bool,
    /// `fast` | `balanced` | `deep` | `max`, or `captions_only` when the allowance is used up.
    pub mode: String,
    pub allowed_modes: Vec<String>,
    pub seconds_left: Option<u64>,
    pub practice: bool,
}

impl AssistStarted {
    pub fn from_answer(answer: &AssistStartAnswer) -> Self {
        let plan = answer.plan.clone().unwrap_or_default();
        AssistStarted {
            session_id: answer.session.id.clone(),
            auto_saved: answer.session.auto_saved,
            mode: answer.session.mode.clone(),
            allowed_modes: plan.modes,
            seconds_left: plan.seconds_left,
            practice: answer.session.practice,
        }
    }
}

/// The relay grant of a session or token answer, with the device security list's pins.
pub fn grant(relay: &AssistRelayDto, pins: &[String]) -> RelayGrant {
    RelayGrant { url: relay.url.clone(), token: relay.token.clone(), expires_at: relay.expires_at, pins: pins.to_vec() }
}

/// The word for how a session ended (the card's `ended.reason`).
pub fn end_word(reason: &EndReason) -> &'static str {
    match reason {
        EndReason::Closed => "closed",
        EndReason::Replaced => "replaced",
        EndReason::WrongSession => "wrong_session",
        EndReason::Insecure => "insecure",
        EndReason::GaveUp(_) => "gave_up",
        EndReason::TokenRejected => "token_rejected",
        EndReason::AppUpdateRequired => "app_update_required",
    }
}

/// Why a session could not reach the server's HTTP mode (a reason for the log and the end's kind, never shown: the
/// window says `end_sentence`).
const NO_ADDRESS: &str = "The server sent no address for the session.";

/// What the window may say when a session ends by itself; none for an ordinary stop. With the assistant's name as
/// `ca_names` says (`words::named`).
pub fn end_sentence(reason: &EndReason) -> Option<String> {
    Some(crate::words::named(match reason {
        EndReason::Closed => return None,
        EndReason::Replaced => "Call Assistant moved to another window or device.",
        EndReason::WrongSession => "This Call Assistant session belongs to another account.",
        EndReason::Insecure => crate::net::pinning::RELAY_INSECURE,
        EndReason::GaveUp(_) => "Call Assistant lost its connection. Captions and the recording go on.",
        EndReason::TokenRejected => "Call Assistant could not renew its access. Captions and the recording go on.",
        EndReason::AppUpdateRequired => super::http::APP_UPDATE,
    }))
}

/// Hears the assist time left that a token refresh brings.
pub type OnPlan = Arc<dyn Fn(crate::net::models::AssistPlanDto) + Send + Sync>;

/// Hears the `captions` block a token refresh brings (1.9.0-w): the session's names for the recording's captions.
pub type OnCaptions = Arc<dyn Fn(Option<&serde_json::Value>) + Send + Sync>;

/// The relay connection's token refresh for session `id`: `POST …/token`, its relay grant pinned with `pins`; the plan
/// it may carry goes to `on_plan`, its captions block to `on_captions`.
pub fn refresh(api: Arc<crate::net::api::ApiClient>, id: String, pins: Vec<String>, on_plan: OnPlan, on_captions: OnCaptions) -> super::client::Refresh {
    Arc::new(move || {
        let (api, id, pins, on_plan, on_captions) = (api.clone(), id.clone(), pins.clone(), on_plan.clone(), on_captions.clone());
        Box::pin(async move {
            let answer = api.assist_token(&id).await.map_err(|e| e.to_string())?;
            if let Some(plan) = answer.plan.clone() {
                on_plan(plan);
            }
            on_captions(answer.captions.as_ref());
            let relay = answer.relay.as_ref().ok_or_else(|| "The server sent no relay address.".to_string())?;
            Ok(grant(relay, &pins))
        })
    })
}

/// Starts a session: the server first, then the relay, only while `live_assist` is on. What the relay connection
/// hears goes to `on_event`, the plan each token refresh brings to `on_plan` and its captions block to `on_captions`;
/// the answer comes back for the plan and the session's settings.
pub async fn start(
    api: Arc<crate::net::api::ApiClient>,
    flags: &crate::ui_flags::UiFlags,
    pins: Vec<String>,
    request: crate::net::models::AssistStartRequest,
    on_plan: OnPlan,
    on_captions: OnCaptions,
    on_event: impl Fn(AssistEvent) + Send + Sync + 'static,
) -> crate::error::AppResult<(AssistStartAnswer, super::client::AssistHandle)> {
    if !super::enabled(flags) {
        return Err(crate::error::AppError::msg(crate::words::named("Call Assistant isn't on for you yet.")));
    }
    let answer = api.assist_start(&request).await?;
    let handle = connect(api, &answer, pins, on_plan, on_captions, on_event);
    Ok((answer, handle))
}

/// HTTP mode's token refresh for session `id` (contract 1.9.0-q): `POST …/token` keeps the session on and brings a
/// fresh `http` block; the plan it may carry goes to `on_plan`, its captions block to `on_captions`.
pub fn http_refresh(api: Arc<crate::net::api::ApiClient>, id: String, on_plan: OnPlan, on_captions: OnCaptions) -> super::http::HttpRefresh {
    Arc::new(move || {
        let (api, id, on_plan, on_captions) = (api.clone(), id.clone(), on_plan.clone(), on_captions.clone());
        Box::pin(async move {
            let answer = api.assist_token(&id).await.map_err(|e| e.to_string())?;
            if let Some(plan) = answer.plan.clone() {
                on_plan(plan);
            }
            on_captions(answer.captions.as_ref());
            let http = answer.http.ok_or_else(|| NO_ADDRESS.to_string())?;
            Ok(super::http::HttpGrant { live_url: http.live_url, ready: http.ready })
        })
    })
}

/// The transport the server chose for the session (contract 1.9.0-q, pure): `http` when it said so and sent its
/// block, else the relay (a server before 1.9.0-q answers no `transport`).
pub fn uses_http(answer: &AssistStartAnswer) -> bool {
    answer.transport.as_deref() == Some("http") && answer.http.is_some()
}

/// The live connection of a session the server started, on the transport the server chose: HTTP mode, or the relay
/// pinned with `pins`; its tokens refreshed from the server either way (what each refresh brings to `on_plan` and
/// `on_captions`).
pub fn connect(
    api: Arc<crate::net::api::ApiClient>,
    answer: &AssistStartAnswer,
    pins: Vec<String>,
    on_plan: OnPlan,
    on_captions: OnCaptions,
    on_event: impl Fn(AssistEvent) + Send + Sync + 'static,
) -> super::client::AssistHandle {
    if uses_http(answer)
        && let Some(http) = &answer.http
    {
        let refresh = http_refresh(api.clone(), answer.session.id.clone(), on_plan, on_captions);
        let grant = super::http::HttpGrant { live_url: http.live_url.clone(), ready: http.ready.clone() };
        return super::http::spawn(api, grant, refresh, super::http::HttpPolicy::default(), on_event);
    }
    let refresh = refresh(api, answer.session.id.clone(), pins.clone(), on_plan, on_captions);
    match &answer.relay {
        Some(relay) => super::client::spawn(grant(relay, &pins), refresh, super::client::Policy::default(), on_event),
        // Neither block: nothing to connect to; the session ends in plain words.
        None => super::http::ended_at_once(on_event, EndReason::GaveUp(NO_ADDRESS.into())),
    }
}

/// "End it and start this one" (contract 1.9.0-k): the active session `active` ends (already ended or gone is
/// fine), then the start is tried once more; never a loop.
pub async fn end_then_start<T, E, S, EF, SF>(active: &str, end: E, start: S) -> crate::error::AppResult<T>
where
    E: FnOnce(String) -> EF,
    EF: std::future::Future<Output = crate::error::AppResult<()>>,
    S: FnOnce() -> SF,
    SF: std::future::Future<Output = crate::error::AppResult<T>>,
{
    match end(active.to_string()).await {
        Ok(()) => {}
        Err(e) if matches!(e.code(), Some("session_ended") | Some("not_found") | Some("session_not_found")) => {}
        Err(e) => return Err(e),
    }
    start().await
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_session_that_ends_by_itself_says_why_in_plain_words() {
        assert_eq!(end_sentence(&EndReason::Closed), None, "an ordinary stop says nothing");
        // Without ca_names, the old name (V23-34).
        assert_eq!(end_sentence(&EndReason::Insecure), Some(crate::words::old_name_now("Live Assist could not make a secure connection.")));
        assert_eq!(end_sentence(&EndReason::GaveUp("socket error 104".into())), Some(crate::words::old_name_now("Live Assist lost its connection. Captions and the recording go on.")), "never the technical reason");
        assert_eq!(end_sentence(&EndReason::AppUpdateRequired), Some(crate::words::old_name_now("Live Assist needs the latest version of the app.")));
        assert_eq!(crate::assist::stop::named(crate::net::pinning::RELAY_INSECURE, true), "Call Assistant could not make a secure connection.", "with it");
        assert_eq!(end_word(&EndReason::TokenRejected), "token_rejected");
        assert_eq!(end_word(&EndReason::Replaced), "replaced");
    }
}
