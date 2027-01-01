//! Typed client for docs/API.md. All requests go through the pinned reqwest client.

use std::future::Future;
use std::sync::Mutex;
use std::sync::atomic::{AtomicUsize, Ordering};

use serde::de::DeserializeOwned;
use serde_json::json;

use super::models::*;
use super::pinning::build_http_client;
use crate::error::{AppError, AppResult, FIX_CLOSED_TEXT, NEWER_VERSION_TEXT};
use crate::madad::share_card::{Link, Page, Saved};
use crate::storage::{FreeUp, FreeUpRequest, StorageAddons, StorageSpace};

/// Ids per `POST` / `DELETE /api/sessions/opened` request (contract 2.0.0-y: 1 to 200).
pub const OPENED_IDS_PER_REQUEST: usize = 200;

/// The language an Improve runs in (contract 2.0.0-ab): the recording's own (no `language` sent, so never English by
/// itself), Auto, or one the person picked.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum ImproveLanguage {
    Own,
    Auto,
    Picked(String),
}

impl ImproveLanguage {
    /// From the app's choice: `None` is the recording's own language, `"auto"` (or empty) Auto, else a language code.
    pub fn from_choice(choice: Option<&str>) -> Self {
        match choice.map(str::trim) {
            None => Self::Own,
            Some("" | "auto") => Self::Auto,
            Some(code) => Self::Picked(code.to_string()),
        }
    }
}

#[derive(Clone)]
pub struct ApiClient {
    base: String,
    http: reqwest::Client,
    /// For Live Assist's streams: no total timeout, no redirects ([`super::pinning::build_live_client`]).
    live: reqwest::Client,
    token: Option<String>,
    /// This install's id (since v1.6, P3), sent by every sign-in route so the same computer keeps its row.
    install_id: Option<String>,
}

/// How long a person's picture may take to come (the live client has no total timeout of its own).
const AVATAR_TIMEOUT: std::time::Duration = std::time::Duration::from_secs(30);

/// How long the server may take to answer that a sign-in is over: it is asked again later.
const SIGN_OUT_TIMEOUT: std::time::Duration = std::time::Duration::from_secs(15);

/// Where a provider's refusals are counted (`POST /api/v1/stt/refusals`, same auth and ability as `stt/token`).
pub const STT_REFUSALS: &str = "v1/stt/refusals";

/// Where what a person says about an AI answer goes (`POST /api/v1/ai-feedback`, same auth as the other v1 calls).
pub const AI_FEEDBACK: &str = "v1/ai-feedback";
/// Send feedback (Settings › Help).
pub const APP_FEEDBACK: &str = "v1/feedback";

/// The `code` of an error answer. `403 limit_reached` with `limit: storage_bytes` is what the server sends an app before
/// 2.2.0 when the person's storage is full (contract 2.0.0-al): it is read as `storage_full`, so the recording is kept
/// here and waits for room like a `507`, never shown as a failure with Retry.
pub fn answer_code(body: &serde_json::Value) -> Option<String> {
    let code = body.get("code").and_then(|c| c.as_str())?;
    if code == "limit_reached" && body.get("limit").and_then(|l| l.as_str()) == Some("storage_bytes") {
        return Some("storage_full".into());
    }
    Some(code.to_string())
}

/// A transcript the month's minutes can't cover (`budget_exceeded` with `minutes_needed` and `minutes_left`), in the
/// person's words (pure).
pub fn budget_sentence(needed: u64, left: u64) -> String {
    let needs = if needed == 1 { "1 minute".to_string() } else { format!("{needed} minutes") };
    match left {
        0 => format!("This needs {needs} and no minutes are left this month."),
        1 => format!("This needs {needs}, and 1 minute is left this month."),
        _ => format!("This needs {needs}, and {left} minutes are left this month."),
    }
}

/// A `403` from `POST /api/stt/token` (pure). `feature_not_in_plan` (API 2.0.0-ch: live captions or dictation are not in
/// the person's plan) comes back as that code with the app's sentence, its `feature` and its `lowest_plan` key, so the
/// windows can offer the plan that has it; anything else as the server's error.
pub fn stt_token_refusal(body: &serde_json::Value) -> AppError {
    if body["code"].as_str() != Some("feature_not_in_plan") {
        return ApiClient::error_of(403, None, body);
    }
    let text = |key: &str| body[key].as_str().map(str::trim).filter(|v| !v.is_empty() && v.len() <= 64).map(str::to_string);
    let feature = text("feature");
    let lowest = text("lowest_plan").filter(|p| crate::plan::is_plan_key(p));
    let detail = json!({"text": crate::plan::feature_text_with(feature.as_deref(), lowest.as_deref()), "feature": feature, "lowest_plan": lowest});
    AppError::coded("feature_not_in_plan", detail)
}

impl ApiClient {
    pub fn new(base_url: &str, pins: &[String], token: Option<String>) -> AppResult<Self> {
        let base = base_url.trim().trim_end_matches('/').to_string();
        if !(base.starts_with("https://") || super::pinning::is_local_dev(&base)) {
            return Err(AppError::msg("The server URL must start with https:// (http is only allowed for localhost)."));
        }
        let http = build_http_client(&base, pins).map_err(AppError::Message)?;
        let live = super::pinning::build_live_client(&base, pins).map_err(AppError::Message)?;
        Ok(Self { base, http, live, token, install_id: None })
    }

    /// The same client sending `install_id` with every sign-in (v1.6, P3); none leaves it out (an older app's body).
    pub fn with_install_id(mut self, install_id: Option<String>) -> Self {
        self.install_id = install_id.filter(|id| !id.trim().is_empty());
        self
    }

    /// A sign-in body with this install's id, when there is one.
    fn signing_in(&self, mut body: serde_json::Value) -> serde_json::Value {
        if let (Some(id), Some(map)) = (&self.install_id, body.as_object_mut()) {
            map.insert("install_id".into(), json!(id));
        }
        body
    }

    pub fn base_url(&self) -> &str {
        &self.base
    }

    fn url(&self, path: &str) -> String {
        format!("{}/api/{}", self.base, path.trim_start_matches('/'))
    }

    fn authed(&self, req: reqwest::RequestBuilder) -> AppResult<reqwest::RequestBuilder> {
        let token = self.token.as_deref().ok_or(AppError::NotPaired)?;
        Ok(req.bearer_auth(token).header("Accept", "application/json"))
    }

    async fn parse<T: DeserializeOwned>(resp: reqwest::Response) -> AppResult<T> {
        if resp.status().is_success() {
            return Ok(resp.json::<T>().await?);
        }
        Err(Self::error(resp).await)
    }

    /// The answer to a change of a transcript: as `parse`, and a `409` has what the page shows then ([`edit_refusal`]).
    async fn parse_change(resp: reqwest::Response, replaced: Option<&str>) -> AppResult<serde_json::Value> {
        if resp.status().as_u16() == 409 {
            return Err(edit_refusal(resp.json().await.unwrap_or_default(), replaced));
        }
        Self::parse(resp).await
    }

    /// A successful answer's body as it came (to read it in the server's own order), else the error.
    async fn parse_text(resp: reqwest::Response) -> AppResult<String> {
        if resp.status().is_success() {
            return Ok(resp.text().await?);
        }
        Err(Self::error(resp).await)
    }

    async fn ok_empty(resp: reqwest::Response) -> AppResult<()> {
        if resp.status().is_success() {
            return Ok(());
        }
        Err(Self::error(resp).await)
    }

    /// Maps a non-2xx answer: `401` → `NotPaired`; otherwise the body's `message` and `code` plus the
    /// `Retry-After` header (integer seconds; an HTTP-date is ignored).
    async fn error(resp: reqwest::Response) -> AppError {
        if resp.status().as_u16() == 401 {
            return AppError::NotPaired;
        }
        Self::answer_error(resp).await
    }

    /// The error of an answer as the server sent it, a `401` included (the sign-in routes answer `401 otp_required`,
    /// which says nothing about this computer's token). `403 feature_not_in_plan` gets the app's sentence for its
    /// `feature`.
    async fn answer_error(resp: reqwest::Response) -> AppError {
        let status = resp.status().as_u16();
        let retry_after_secs = resp
            .headers()
            .get(reqwest::header::RETRY_AFTER)
            .and_then(|v| v.to_str().ok())
            .and_then(|v| v.trim().parse::<u64>().ok());
        let body: serde_json::Value = resp.json().await.unwrap_or_default();
        Self::error_of(status, retry_after_secs, &body)
    }

    /// [`ApiClient::answer_error`] for an answer whose body was read already.
    fn error_of(status: u16, retry_after_secs: Option<u64>, body: &serde_json::Value) -> AppError {
        let body = body.clone();
        let code = answer_code(&body);
        // Full storage: what the refusal says of the storage, for the upload that got it (crate::storage).
        if status == 507 || matches!(code.as_deref(), Some("storage_full" | "storage_limit_reached")) {
            crate::storage::stash_refusal(crate::storage::refusal_from(&body));
        }
        let minutes = |key: &str| body.get(key).and_then(serde_json::Value::as_u64);
        let message = if code.as_deref() == Some("feature_not_in_plan") {
            crate::plan::feature_text_with(body.get("feature").and_then(|f| f.as_str()), body.get("lowest_plan").and_then(|f| f.as_str()))
        } else if let (Some("budget_exceeded"), Some(needed), Some(left)) = (code.as_deref(), minutes("minutes_needed"), minutes("minutes_left")) {
            budget_sentence(needed, left)
        } else {
            body.get("message").and_then(|m| m.as_str()).unwrap_or("request failed").to_string()
        };
        // A wait the body says when the header doesn't (CA-A9's `429 streaming_busy` carries `retry_after_ms` too).
        let retry_after_secs = retry_after_secs.or_else(|| body.get("retry_after_ms").and_then(serde_json::Value::as_u64).map(|ms| ms.div_ceil(1000)));
        AppError::Server { status, message, code, retry_after_secs }
    }

    /// Any `429` from a sign-in route reads as the sign-in lock: the route's own throttle (5 a minute from one address,
    /// `rate_limited`) comes before the lock per email (`too_many_attempts`), and both send `Retry-After`.
    fn sign_in_throttled(e: AppError) -> AppError {
        match e {
            AppError::Server { status: 429, message, retry_after_secs, .. } => {
                AppError::Server { status: 429, message, code: Some("too_many_attempts".into()), retry_after_secs }
            }
            e => e,
        }
    }

    pub async fn register(&self, code: &str, name: &str, platform: &str, os_version: &str) -> AppResult<RegisterResponse> {
        let resp = self
            .http
            .post(self.url("devices/register"))
            .header("Accept", "application/json")
            .json(&self.signing_in(json!({ "pairing_code": code, "name": name, "platform": platform, "app_version": env!("CARGO_PKG_VERSION"), "os_version": os_version })))
            .send()
            .await?;
        Self::parse(resp).await.map_err(Self::sign_in_throttled)
    }

    /// `POST /api/auth/password` (since v1.5): signs this computer in to the person's account, like pairing. An account
    /// with two-factor sign-in answers `401 otp_required` until `otp` (a TOTP or recovery code) is sent.
    pub async fn sign_in_password(&self, sign_in: &PasswordSignIn<'_>, platform: &str, os_version: &str) -> AppResult<PasswordAnswer> {
        let resp = self
            .http
            .post(self.url("auth/password"))
            .header("Accept", "application/json")
            .json(&self.signing_in(json!({
                "email": sign_in.email, "password": sign_in.password, "otp": sign_in.otp, "name": sign_in.name,
                "platform": platform, "app_version": env!("CARGO_PKG_VERSION"), "os_version": os_version,
            })))
            .send()
            .await?;
        if !resp.status().is_success() {
            let e = Self::answer_error(resp).await;
            return if e.code() == Some("otp_required") { Ok(PasswordAnswer::OtpRequired) } else { Err(Self::sign_in_throttled(e)) };
        }
        Ok(PasswordAnswer::SignedIn(Box::new(resp.json::<RegisterResponse>().await?)))
    }

    /// `POST /api/auth/device/token` (since v1.5): the browser sign-in's one-time code and its PKCE verifier for this
    /// computer's token. A wrong, used or expired code, or another verifier, is `422 invalid_code`.
    pub async fn device_token(&self, code: &str, verifier: &str, name: &str, platform: &str, os_version: &str) -> AppResult<RegisterResponse> {
        let resp = self
            .http
            .post(self.url("auth/device/token"))
            .header("Accept", "application/json")
            .json(&self.signing_in(json!({ "code": code, "code_verifier": verifier, "name": name, "platform": platform, "app_version": env!("CARGO_PKG_VERSION"), "os_version": os_version })))
            .send()
            .await?;
        if !resp.status().is_success() {
            return Err(Self::sign_in_throttled(Self::answer_error(resp).await));
        }
        Ok(resp.json::<RegisterResponse>().await?)
    }

    /// Whether the server signs devices in with accounts (since v1.5): an empty `POST /api/auth/device/token` is refused
    /// for its missing fields by a server that has the route, and answers `404 not_found` on an older one.
    pub async fn offers_account_sign_in(&self) -> AppResult<bool> {
        let resp = self.http.post(self.url("auth/device/token")).header("Accept", "application/json").json(&json!({})).send().await?;
        if resp.status().is_success() {
            return Ok(true);
        }
        Ok(!Self::answer_error(resp).await.is_missing_route())
    }

    /// `GET /api/auth/options` (Phase 1C, public); none from an older server, which answers 404.
    pub async fn auth_options(&self) -> AppResult<Option<crate::net::models::AuthOptions>> {
        let resp = self.http.get(self.url("auth/options")).header("Accept", "application/json").send().await?;
        match Self::parse(resp).await {
            Ok(options) => Ok(Some(options)),
            Err(e) if e.is_missing_route() => Ok(None),
            Err(e) => Err(e),
        }
    }

    /// `POST /api/auth/start` (since v1.6): whether the email has an account and how it can sign in; none from an
    /// older server (404), which keeps the v1.5 sign-in.
    pub async fn auth_start(&self, email: &str) -> AppResult<Option<AuthStart>> {
        let resp = self.http.post(self.url("auth/start")).header("Accept", "application/json").json(&json!({ "email": email })).send().await?;
        if !resp.status().is_success() {
            let e = Self::sign_in_throttled(Self::answer_error(resp).await);
            return if e.is_missing_route() { Ok(None) } else { Err(e) };
        }
        Ok(Some(resp.json::<AuthStart>().await?))
    }

    /// `POST /api/auth/code` (since v1.6): a 6-digit code to the email. Asked again within a minute, the server answers
    /// `429 resend_too_soon`, read as "not sent, ask again in `Retry-After` seconds".
    pub async fn send_code(&self, email: &str, purpose: &str) -> AppResult<CodeSent> {
        let resp = self
            .http
            .post(self.url("auth/code"))
            .header("Accept", "application/json")
            .json(&json!({ "email": email, "purpose": purpose, "turnstile": null }))
            .send()
            .await?;
        if !resp.status().is_success() {
            let e = Self::answer_error(resp).await;
            if e.code() == Some("resend_too_soon") {
                return Ok(CodeSent { resend_after: e.retry_after_secs().unwrap_or(60).max(1), expires_in: None, sent: false });
            }
            return Err(e);
        }
        Ok(CodeSent { sent: true, ..resp.json::<CodeSent>().await? })
    }

    /// `POST /api/auth/code/verify` (since v1.6): the emailed code (and the two-factor code once asked for). A wrong
    /// code says how many tries are left (`422 invalid_code` with `attempts_left`).
    pub async fn verify_code(&self, email: &str, code: &str, otp: Option<&str>, device: &ThisDevice) -> AppResult<CodeAnswer> {
        let resp = self
            .http
            .post(self.url("auth/code/verify"))
            .header("Accept", "application/json")
            .json(&self.signing_in(json!({
                "email": email, "code": code, "otp": otp, "name": device.name, "platform": device.platform,
                "app_version": env!("CARGO_PKG_VERSION"), "os_version": device.os_version,
            })))
            .send()
            .await?;
        let status = resp.status().as_u16();
        if status == 201 {
            return Ok(CodeAnswer::SignedIn(Box::new(resp.json::<RegisterResponse>().await?)));
        }
        if resp.status().is_success() {
            let body: serde_json::Value = resp.json().await?;
            return match body.get("sign_up_token").and_then(|t| t.as_str()).filter(|t| !t.is_empty()) {
                Some(token) => Ok(CodeAnswer::Profile { sign_up_token: token.to_string() }),
                // A 200 with a token instead (a server that answers sign-ins with 200).
                None => Ok(CodeAnswer::SignedIn(Box::new(serde_json::from_value::<RegisterResponse>(body)?))),
            };
        }
        let retry_after_secs = resp.headers().get(reqwest::header::RETRY_AFTER).and_then(|v| v.to_str().ok()).and_then(|v| v.trim().parse::<u64>().ok());
        let body: serde_json::Value = resp.json().await.unwrap_or_default();
        let code = body.get("code").and_then(|c| c.as_str()).map(str::to_string);
        if code.as_deref() == Some("otp_required") {
            return Ok(CodeAnswer::OtpRequired);
        }
        if code.as_deref() == Some("invalid_code") {
            let left = body.get("attempts_left").and_then(|n| n.as_u64());
            return Err(AppError::Message(crate::account::wrong_code_text(left)));
        }
        let message = body.get("message").and_then(|m| m.as_str()).unwrap_or("request failed").to_string();
        Err(Self::sign_in_throttled(AppError::Server { status, message, code, retry_after_secs }))
    }

    /// `POST /api/auth/sign-up` (since v1.6): the new account, its personal workspace on the default plan and this
    /// computer's token. A used or old sign-up token is `422 invalid_code`. The form offers Create account only with both
    /// ticks, the Terms and "I am 18 or older" (`adult`; an older server does not read it).
    pub async fn sign_up(&self, sign_up_token: &str, name: &str, device: &ThisDevice) -> AppResult<RegisterResponse> {
        let resp = self
            .http
            .post(self.url("auth/sign-up"))
            .header("Accept", "application/json")
            .json(&self.signing_in(json!({
                "sign_up_token": sign_up_token, "name": name, "accept_terms": true, "adult": true, "platform": device.platform,
                "app_version": env!("CARGO_PKG_VERSION"), "os_version": device.os_version,
            })))
            .send()
            .await?;
        if !resp.status().is_success() {
            let e = Self::sign_in_throttled(Self::answer_error(resp).await);
            return Err(if e.code() == Some("invalid_code") { AppError::msg(crate::account::SIGN_UP_EXPIRED) } else { e });
        }
        Ok(resp.json::<RegisterResponse>().await?)
    }

    /// `GET /api/me/entitlements` (since v1.6): what this person may use; none from an older server (everything on).
    pub async fn entitlements(&self) -> AppResult<Option<Entitlements>> {
        let resp = self.authed(self.http.get(self.url("me/entitlements")))?.send().await?;
        match Self::parse_text(resp).await.and_then(|text| Entitlements::from_answer(&text)) {
            Ok(e) => Ok(Some(e.checked())),
            Err(e) if e.is_missing_route() => Ok(None),
            Err(e) => Err(e),
        }
    }

    /// `PUT /api/me/transcription-key` (since v1.6): the person's own Groq key, checked by the server once. The key is
    /// never logged and never comes back (only its last four characters).
    pub async fn set_transcription_key(&self, provider: &str, key: &str) -> AppResult<TranscriptionKeyState> {
        let resp = self.authed(self.http.put(self.url("me/transcription-key")))?.json(&json!({ "provider": provider, "key": key })).send().await?;
        match Self::parse::<TranscriptionKeyState>(resp).await {
            Err(e) if e.is_missing_route() => Err(AppError::msg("This server does not take your own transcription key yet.")),
            other => other,
        }
    }

    /// `DELETE /api/me/transcription-key` (since v1.6).
    pub async fn delete_transcription_key(&self) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url("me/transcription-key")))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/upgrade-requests` (since v1.6). One pending request at a time: `409 request_pending` answers with the
    /// pending one, which is returned as if it had just been made.
    /// Since v1.6.2 it carries an applied promo code; a 100 % code answers `approved` at once.
    pub async fn request_upgrade(&self, plan: &str, message: Option<&str>, promo_code: Option<&str>) -> AppResult<UpgradeRequest> {
        let mut body = json!({ "plan": plan, "message": message });
        if let Some(code) = promo_code {
            body["promo_code"] = json!(code);
        }
        let resp = self.authed(self.http.post(self.url("upgrade-requests")))?.json(&body).send().await?;
        if resp.status().as_u16() == 409 {
            let body: serde_json::Value = resp.json().await.unwrap_or_default();
            // Since 2.0.0-ap: a plan change already waits to start; the server's sentence says to which plan and when.
            if body.get("code").and_then(|c| c.as_str()) == Some("plan_change_waiting") {
                return Err(AppError::msg(waiting_text(&body)));
            }
            let pending = ["request", "upgrade_request", "data"].iter().find_map(|k| body.get(*k)).cloned().unwrap_or_else(|| body.clone());
            return match serde_json::from_value::<UpgradeRequest>(pending.clone()).ok().filter(|r| !r.id.is_empty()) {
                Some(request) => Ok(request),
                None => Err(AppError::msg(teammate_request_text(&pending))),
            };
        }
        let status = resp.status().as_u16();
        if matches!(status, 403 | 422 | 429) {
            let retry = Self::retry_after(&resp);
            let body: serde_json::Value = resp.json().await.unwrap_or_default();
            if body.get("code").and_then(|c| c.as_str()) == Some("promo_other_plan") {
                let message = body.get("message").and_then(|m| m.as_str()).unwrap_or("This code is for another plan.").to_string();
                return Err(AppError::Server { status, message, code: Some("promo_other_plan".into()), retry_after_secs: retry });
            }
            if body.get("code").and_then(|c| c.as_str()) == Some("invalid_promo_code") {
                return Err(AppError::msg(crate::error::INVALID_PROMO_TEXT));
            }
            return Err(AppError::msg(crate::receipts::refusal_text(status, &body, retry)));
        }
        match Self::parse::<UpgradeRequest>(resp).await {
            Err(e) if e.is_missing_route() => Err(AppError::msg("This server does not take upgrade requests yet.")),
            other => other,
        }
    }

    /// `GET /api/v1/plan-change?plan=` (since 2.0.0-ap): what moving to `plan` would do; nothing changes. None from an
    /// older server (the route is missing), which keeps the old flow.
    pub async fn plan_change_preview(&self, plan: &str) -> AppResult<Option<PlanChangePreview>> {
        if !crate::plan::is_plan_key(plan) {
            return Err(AppError::msg("That plan is not one of the server's."));
        }
        let resp = self.authed(self.http.get(self.url("v1/plan-change")).query(&[("plan", plan)]))?.send().await?;
        match Self::parse::<serde_json::Value>(resp).await {
            Ok(body) => Ok(Some(serde_json::from_value(body.get("data").cloned().unwrap_or(body))?)),
            Err(e) if e.is_missing_route() => Ok(None),
            Err(e) => Err(e),
        }
    }

    /// Asks for a plan, higher or lower (since 2.0.0-ap), with `confirm_retention` once the person ticked that older
    /// recordings move to Trash. The refusals the window acts on come back as answers; the request already on its way
    /// (`409 request_pending`) is the one made.
    pub async fn request_plan_change(&self, plan: &str, confirm_retention: bool) -> AppResult<PlanChangeAnswer> {
        let mut body = json!({ "plan": plan });
        if confirm_retention {
            body["confirm_retention"] = json!(true);
        }
        let resp = self.authed(self.http.post(self.url("upgrade-requests")))?.json(&body).send().await?;
        let status = resp.status().as_u16();
        if matches!(status, 403 | 409 | 422) {
            let retry = Self::retry_after(&resp);
            let body: serde_json::Value = resp.json().await.unwrap_or_default();
            let message = || body.get("message").and_then(|m| m.as_str()).map(str::trim).filter(|m| !m.is_empty()).map(str::to_string);
            match (status, body.get("code").and_then(|c| c.as_str())) {
                (403, Some("not_allowed")) => {
                    return Ok(PlanChangeAnswer::NotAllowed { message: message().unwrap_or_else(|| crate::receipts::refusal_text(status, &body, retry)) })
                }
                (422, Some("needs_confirm")) => {
                    let retention_days = body.get("retention_days").cloned().and_then(|r| serde_json::from_value(r).ok());
                    return Ok(PlanChangeAnswer::NeedsConfirm { message: message().unwrap_or_default(), retention_days });
                }
                (409, Some("plan_change_waiting")) => {
                    let text = |key: &str| body.get(key).and_then(|v| v.as_str()).map(str::trim).filter(|v| !v.is_empty()).map(str::to_string);
                    return Ok(PlanChangeAnswer::Waiting { plan: text("plan"), starts_at: text("starts_at"), message: waiting_text(&body) });
                }
                (409, _) => {
                    let pending = ["request", "upgrade_request", "data"].iter().find_map(|k| body.get(*k)).cloned().unwrap_or_else(|| body.clone());
                    return match serde_json::from_value::<UpgradeRequest>(pending.clone()).ok().filter(|r| !r.id.is_empty()) {
                        Some(request) => Ok(PlanChangeAnswer::Made { request: Box::new(request) }),
                        None => Err(AppError::msg(teammate_request_text(&pending))),
                    };
                }
                _ => return Err(AppError::msg(crate::receipts::refusal_text(status, &body, retry))),
            }
        }
        match Self::parse::<UpgradeRequest>(resp).await {
            Ok(request) => Ok(PlanChangeAnswer::Made { request: Box::new(request) }),
            Err(e) if e.is_missing_route() => Err(AppError::msg("This server does not take upgrade requests yet.")),
            Err(e) => Err(e),
        }
    }

    /// `POST /api/v1/plan-change/cancel` (since 2.0.0-ap): cancels the plan change waiting to start in this workspace.
    pub async fn cancel_plan_change(&self) -> AppResult<PlanCancelAnswer> {
        let resp = self.authed(self.http.post(self.url("v1/plan-change/cancel")))?.send().await?;
        let status = resp.status().as_u16();
        if matches!(status, 403 | 404 | 405 | 409) {
            let retry = Self::retry_after(&resp);
            let body: serde_json::Value = resp.json().await.unwrap_or_default();
            let code = body.get("code").and_then(|c| c.as_str());
            return match (status, code) {
                (403, Some("not_allowed")) => Ok(PlanCancelAnswer::NotAllowed {
                    message: body.get("message").and_then(|m| m.as_str()).map(str::trim).filter(|m| !m.is_empty()).map(str::to_string)
                        .unwrap_or_else(|| crate::receipts::refusal_text(status, &body, retry)),
                }),
                (404 | 405, _) => Ok(PlanCancelAnswer::NoneWaiting),
                (409, Some("plan_change_started")) => Ok(PlanCancelAnswer::Started),
                _ => Err(AppError::msg(crate::receipts::refusal_text(status, &body, retry))),
            };
        }
        let body: serde_json::Value = Self::parse(resp).await?;
        let request: UpgradeRequest = serde_json::from_value(body.get("data").cloned().unwrap_or(body))?;
        Ok(PlanCancelAnswer::Cancelled { request: Box::new(request) })
    }

    /// The `Retry-After` header in whole seconds.
    fn retry_after(resp: &reqwest::Response) -> Option<u64> {
        resp.headers().get(reqwest::header::RETRY_AFTER).and_then(|v| v.to_str().ok()).and_then(|v| v.trim().parse::<u64>().ok())
    }

    /// A refusal of a payment route in the app's calm words (docs/API.md "Payment receipts"); `401` still signs out.
    async fn payment_refusal(resp: reqwest::Response) -> AppError {
        let status = resp.status().as_u16();
        if status == 401 {
            return AppError::NotPaired;
        }
        let retry = Self::retry_after(&resp);
        let body: serde_json::Value = resp.json().await.unwrap_or_default();
        if status == 404 {
            return AppError::Server { status, message: "This request is no longer there.".into(), code: body.get("code").and_then(|c| c.as_str()).map(str::to_string), retry_after_secs: retry };
        }
        AppError::msg(crate::receipts::refusal_text(status, &body, retry))
    }

    /// `POST /api/upgrade-requests/{id}/proofs` (since v1.7): one receipt, already checked and stripped of metadata
    /// here. The same file sent again answers `200` with the receipt the server already has.
    pub async fn upload_proof(&self, id: &str, receipt: crate::receipts::Receipt) -> AppResult<Proof> {
        let boundary = format!("echoledger-{}", uuid::Uuid::new_v4().simple());
        let body = multipart_file(&boundary, "file", &receipt.name, receipt.mime, &receipt.bytes);
        drop(receipt);
        let resp = self
            .authed(self.http.post(self.url(&format!("upgrade-requests/{id}/proofs"))))?
            .header("Content-Type", format!("multipart/form-data; boundary={boundary}"))
            .timeout(std::time::Duration::from_secs(180))
            .body(body)
            .send()
            .await?;
        if !resp.status().is_success() {
            return Err(Self::payment_refusal(resp).await);
        }
        let value: serde_json::Value = resp.json().await?;
        let proof = value.get("data").cloned().unwrap_or(value);
        serde_json::from_value::<Proof>(proof).ok().filter(|p| !p.id.is_empty()).ok_or_else(|| AppError::msg(crate::receipts::SERVER_TROUBLE))
    }

    /// `DELETE /api/upgrade-requests/{id}/proofs/{proof}` (since v1.7): a receipt not sent yet. One that is gone
    /// already counts as removed.
    pub async fn delete_proof(&self, id: &str, proof: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("upgrade-requests/{id}/proofs/{proof}"))))?.send().await?;
        if resp.status().is_success() {
            return Ok(());
        }
        match Self::payment_refusal(resp).await {
            AppError::Server { status: 404, code, .. } if code.as_deref() == Some("proof_not_found") => Ok(()),
            e => Err(e),
        }
    }

    /// `GET /api/upgrade-requests/{id}/proofs/{proof}?variant=thumb|full` (since v1.7): the receipt's bytes and type,
    /// read into memory only (the server answers `no-store`, and nothing is written here).
    pub async fn proof_file(&self, id: &str, proof: &str, variant: &str) -> AppResult<(String, Vec<u8>)> {
        let resp = self.authed(self.http.get(self.url(&format!("upgrade-requests/{id}/proofs/{proof}"))))?.query(&[("variant", variant)]).send().await?;
        if !resp.status().is_success() {
            return Err(Self::payment_refusal(resp).await);
        }
        let mime = resp.headers().get(reqwest::header::CONTENT_TYPE).and_then(|v| v.to_str().ok()).unwrap_or("").split(';').next().unwrap_or("").trim().to_ascii_lowercase();
        let bytes = resp.bytes().await?.to_vec();
        let mime = match crate::receipts::sniff(&bytes) {
            Some(kind) => kind.mime().to_string(),
            None if mime.starts_with("image/") || mime == "application/pdf" => mime,
            None => return Err(AppError::msg(crate::receipts::UNREADABLE)),
        };
        Ok((mime, bytes))
    }

    /// `POST /api/upgrade-requests/{id}/paid` (since v1.7): "Send receipt", with the bank's transaction ID and the
    /// payer's name when given. The files sent so far are locked.
    pub async fn mark_paid(&self, id: &str, reference: Option<&str>, payer_name: Option<&str>) -> AppResult<UpgradeRequest> {
        let resp = self
            .authed(self.http.post(self.url(&format!("upgrade-requests/{id}/paid"))))?
            .json(&json!({ "payment_reference": reference, "payer_name": payer_name }))
            .send()
            .await?;
        if !resp.status().is_success() {
            return Err(Self::payment_refusal(resp).await);
        }
        Ok(resp.json::<UpgradeRequest>().await?)
    }

    /// `POST /api/upgrade-requests/{id}/cancel` (since v1.7).
    pub async fn cancel_request(&self, id: &str) -> AppResult<UpgradeRequest> {
        let resp = self.authed(self.http.post(self.url(&format!("upgrade-requests/{id}/cancel"))))?.send().await?;
        if !resp.status().is_success() {
            return Err(Self::payment_refusal(resp).await);
        }
        Ok(resp.json::<UpgradeRequest>().await?)
    }

    /// `POST /api/promo-codes/check` (since v1.6.2) for the plan the sheet shows. The server's two refusals are answers
    /// the sheet shows (not errors); an older server without the route is `Unsupported`.
    pub async fn check_promo(&self, code: &str, plan: Option<&str>) -> AppResult<PromoAnswer> {
        let resp = self.authed(self.http.post(self.url("promo-codes/check")))?.json(&json!({ "code": code, "plan": plan })).send().await?;
        match resp.status().as_u16() {
            422 => {
                let body: serde_json::Value = resp.json().await.unwrap_or_default();
                let message = body.get("message").and_then(|m| m.as_str()).map(str::trim).filter(|m| !m.is_empty()).map(str::to_string);
                let other = body.get("plan").and_then(|p| p.as_str()).map(str::trim).filter(|p| crate::plan::is_plan_key(p));
                match (body.get("code").and_then(|c| c.as_str()), other) {
                    (Some("promo_other_plan"), Some(plan)) => Ok(PromoAnswer::OtherPlan {
                        message: message.unwrap_or_else(|| format!("This code is for {plan}.")),
                        plan: plan.to_string(),
                    }),
                    _ => Ok(PromoAnswer::Invalid { message: crate::error::INVALID_PROMO_TEXT.to_string() }),
                }
            }
            429 => Err(AppError::msg("Too many promo codes tried. Wait a minute, then try again.")),
            _ => match Self::parse::<PromoCheck>(resp).await {
                Ok(check) if crate::plan::is_plan_key(&check.plan) => Ok(PromoAnswer::Valid { check }),
                Ok(_) => Ok(PromoAnswer::Invalid { message: crate::error::INVALID_PROMO_TEXT.to_string() }),
                Err(e) if e.is_missing_route() => Ok(PromoAnswer::Unsupported),
                Err(e) => Err(e),
            },
        }
    }

    /// `GET /api/upgrade-requests/latest` (since v1.6); none when there is none (or on an older server).
    pub async fn latest_upgrade_request(&self) -> AppResult<Option<UpgradeRequest>> {
        let resp = self.authed(self.http.get(self.url("upgrade-requests/latest")))?.send().await?;
        match Self::parse::<UpgradeRequest>(resp).await {
            Ok(request) => Ok(Some(request)),
            Err(e) if e.status() == Some(404) => Ok(None),
            Err(e) => Err(e),
        }
    }

    /// `PATCH /api/devices/{id}` (v1.6, P3, proposed): a new name for one of the account's devices.
    pub async fn rename_device(&self, id: &str, name: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.patch(self.url(&format!("devices/{id}"))))?.json(&json!({ "name": name })).send().await?;
        match Self::parse::<serde_json::Value>(resp).await {
            Err(e) if e.is_missing_route() => Err(AppError::msg("This server cannot rename devices yet. Rename it on the console's Devices page.")),
            other => other,
        }
    }

    /// `GET /api/account` (since v1.5); none from a server without accounts.
    pub async fn account(&self) -> AppResult<Option<AccountDto>> {
        let resp = self.authed(self.http.get(self.url("account")))?.send().await?;
        match Self::parse(resp).await {
            Ok(account) => Ok(Some(account)),
            Err(e) if e.is_missing_route() => Ok(None),
            Err(e) => Err(e),
        }
    }

    /// `GET /api/help/guides?q=` (2.0.0-d): the user guide's sections; with `q`, those that match, best first.
    pub async fn help_guides(&self, q: Option<&str>) -> AppResult<DataList<HelpGuideHit>> {
        let mut request = self.http.get(self.url("help/guides"));
        if let Some(q) = q {
            request = request.query(&[("q", q)]);
        }
        let resp = self.authed(request)?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/help/guides/{id}` (2.0.0-d): one section in full; `404` for an unknown id.
    pub async fn help_guide(&self, id: &str) -> AppResult<HelpGuide> {
        let resp = self.authed(self.http.get(self.url(&format!("help/guides/{id}"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/help/whats-new?platform=` (2.0.0-d): the platform's last releases with notes, newest first.
    pub async fn help_whats_new(&self, platform: &str) -> AppResult<DataList<WhatsNewRelease>> {
        let resp = self.authed(self.http.get(self.url("help/whats-new")).query(&[("platform", platform)]))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/support/messages` (2.0.0-d): `202` with nothing in it; 5 an hour per person.
    pub async fn support_message(&self, subject: &str, message: &str, include_device_report: bool) -> AppResult<()> {
        let body = json!({ "subject": subject, "message": message, "include_device_report": include_device_report });
        let resp = self.authed(self.http.post(self.url("support/messages")))?.json(&body).send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/devices/report` (since v1.5): a device check the person chose to send; returns when the server took it.
    pub async fn device_report(&self, report: &DeviceReport) -> AppResult<String> {
        let resp = self.authed(self.http.post(self.url("devices/report")))?.json(report).send().await?;
        match Self::parse::<DeviceReportAnswer>(resp).await {
            Ok(answer) => Ok(answer.data.reported_at),
            Err(e) if e.is_missing_route() => Err(AppError::msg("This server does not take device reports yet. Copy the report instead.")),
            Err(e) => Err(e),
        }
    }

    /// One of the account routes of 2.0.0-l (`my_account::ACTIONS`), answered whole: the status, the body and
    /// `Retry-After`, refusals included, so the window can say each in its own words. Only `401` is an error (this
    /// computer is signed out). `body` is sent as JSON when it is not `null` (a proof goes with a `DELETE` too).
    pub async fn account_request(&self, method: &str, path: &str, body: &serde_json::Value) -> AppResult<crate::my_account::AccountReply> {
        let method = reqwest::Method::from_bytes(method.as_bytes()).map_err(|_| AppError::msg("That is not something this app can change."))?;
        let mut request = self.http.request(method, self.url(path));
        if !body.is_null() {
            request = request.json(body);
        }
        let resp = self.authed(request)?.send().await?;
        Self::account_reply(resp).await
    }

    async fn account_reply(resp: reqwest::Response) -> AppResult<crate::my_account::AccountReply> {
        let status = resp.status().as_u16();
        if status == 401 {
            return Err(AppError::NotPaired);
        }
        let retry_after = resp.headers().get(reqwest::header::RETRY_AFTER).and_then(|v| v.to_str().ok()).and_then(|v| v.trim().parse::<u64>().ok());
        let text = resp.text().await.unwrap_or_default();
        let body = if text.trim().is_empty() { serde_json::Value::Null } else { serde_json::from_str(&text).unwrap_or(serde_json::Value::Null) };
        Ok(crate::my_account::AccountReply::from_answer(status, body, retry_after))
    }

    /// `POST /api/account/avatar` (since 2.0.0-l): the picture as multipart `image`, already made ready here.
    pub async fn upload_avatar(&self, picture: &crate::my_account::AvatarFile) -> AppResult<crate::my_account::AccountReply> {
        let boundary = format!("echoledger-{}", uuid::Uuid::new_v4().simple());
        let body = multipart_file(&boundary, "image", picture.name, picture.mime, &picture.bytes);
        let resp = self
            .authed(self.http.post(self.url("account/avatar")))?
            .header("Content-Type", format!("multipart/form-data; boundary={boundary}"))
            .body(body)
            .send()
            .await?;
        Self::account_reply(resp).await
    }

    /// A person's picture from its signed link (no token: the signature is the key). `None` only when there is no picture
    /// to have: an expired, replaced or removed link (`403`, `404`, `410`), or a redirect, which is refused (the live
    /// client follows none: a picture comes from the link the server signed, never from where it points); the window
    /// answers it with the initials and may keep that answer. Offline, a timeout, a 5xx, a 429 or any other answer is an
    /// error, so the window asks again later.
    pub async fn avatar_bytes(&self, url: &str) -> AppResult<Option<Vec<u8>>> {
        let resp = self.live.get(url).timeout(AVATAR_TIMEOUT).send().await?;
        let status = resp.status();
        if status.is_success() {
            return Ok(Some(resp.bytes().await?.to_vec()));
        }
        if status.is_redirection() || matches!(status.as_u16(), 403 | 404 | 410) {
            return Ok(None);
        }
        Err(Self::error(resp).await)
    }

    /// `POST /api/account/sign-out-everywhere` (since v1.5): every device and console session of the account, this
    /// computer's token included.
    pub async fn sign_out_everywhere(&self) -> AppResult<()> {
        let resp = self.authed(self.http.post(self.url("account/sign-out-everywhere")))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/devices/sign-out`: this client's key stops working, and nothing else of the account does. True when the
    /// server says that it is over (`204`, or its own `401`: it was before). Any other answer may be a firewall's, an older
    /// server's or a server's that is down: false.
    pub async fn sign_out_here(&self) -> AppResult<bool> {
        let resp = self.authed(self.live.post(self.url("devices/sign-out")))?.timeout(SIGN_OUT_TIMEOUT).send().await?;
        match resp.status().as_u16() {
            204 => Ok(true),
            401 => Ok(resp.json::<serde_json::Value>().await.is_ok_and(|body| body["code"] == "unauthenticated")),
            _ => Ok(false),
        }
    }

    /// `DELETE /api/account` (since v1.5) with the password or a two-factor code: the account goes after 7 days. Returns
    /// when (`deletes_at`).
    pub async fn delete_account(&self, password: Option<&str>, otp: Option<&str>) -> AppResult<Option<String>> {
        let body = match (password, otp) {
            (Some(password), _) => json!({ "password": password }),
            (None, Some(otp)) => json!({ "otp": otp }),
            (None, None) => return Err(AppError::msg("Type your password or a two-factor code to confirm it is you.")),
        };
        let resp = self.authed(self.http.delete(self.url("account")))?.json(&body).send().await?;
        let answer: serde_json::Value = Self::parse(resp).await?;
        Ok(answer.get("deletes_at").and_then(|d| d.as_str()).map(str::to_string))
    }

    /// `POST /api/account/export` (since v1.5): starts the ZIP of everything the account owns.
    pub async fn start_export(&self) -> AppResult<AccountExport> {
        let resp = self.authed(self.http.post(self.url("account/export")))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/account/export/{id}` (since v1.5): `making`, `ready` (with its link) or `failed`.
    pub async fn export_status(&self, id: &str) -> AppResult<AccountExport> {
        let resp = self.authed(self.http.get(self.url(&format!("account/export/{id}"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/config/share-bars` (since v1.8.1): the sharing-bar patterns as the server sends them (the body is kept as
    /// it came), with their `ETag`; `If-None-Match` with the kept tag answers `304`, which is none here, and so is a
    /// server without the route.
    pub async fn share_bars(&self, etag: Option<&str>) -> AppResult<Option<(String, Option<String>)>> {
        let mut req = self.authed(self.http.get(self.url("config/share-bars")))?;
        if let Some(tag) = etag {
            req = req.header("If-None-Match", tag);
        }
        let resp = req.send().await?;
        if resp.status().as_u16() == 304 {
            return Ok(None);
        }
        if !resp.status().is_success() {
            let e = Self::error(resp).await;
            return if e.is_missing_route() { Ok(None) } else { Err(e) };
        }
        let tag = resp.headers().get(reqwest::header::ETAG).and_then(|v| v.to_str().ok()).map(str::to_string);
        Ok(Some((resp.text().await?, tag)))
    }

    /// `GET /api/config/call-sites` (CA-A6): the web calling sites the "Record?" prompt names, as the server sends them,
    /// with their `ETag`, as [`Self::share_bars`]; a server without the list answers none.
    pub async fn call_sites(&self, etag: Option<&str>) -> AppResult<Option<(String, Option<String>)>> {
        let mut req = self.authed(self.http.get(self.url("config/call-sites")))?;
        if let Some(tag) = etag {
            req = req.header("If-None-Match", tag);
        }
        let resp = req.send().await?;
        if resp.status().as_u16() == 304 {
            return Ok(None);
        }
        if !resp.status().is_success() {
            let e = Self::error(resp).await;
            return if e.is_missing_route() { Ok(None) } else { Err(e) };
        }
        let tag = resp.headers().get(reqwest::header::ETAG).and_then(|v| v.to_str().ok()).map(str::to_string);
        Ok(Some((resp.text().await?, tag)))
    }

    /// `POST /api/diagnostics/share-checks` (since v1.8.1): one Share Check result, sent only when the person allows
    /// diagnostics. No pictures, titles or window contents: only the fields of [`ShareCheckReport`].
    pub async fn share_check_report(&self, report: &ShareCheckReport) -> AppResult<()> {
        let resp = self.authed(self.http.post(self.url("diagnostics/share-checks")))?.json(report).send().await?;
        Self::ok_empty(resp).await
    }

    /// `PUT /api/account/ui` (contract 2.0.0-a): "Switch back to classic" on or off for this person.
    pub async fn set_ui_classic(&self, classic: bool) -> AppResult<crate::net::models::UiAnswer> {
        let resp = self.authed(self.http.put(self.url("account/ui")))?.json(&json!({ "classic": classic })).send().await?;
        Self::parse(resp).await
    }

    /// `PUT /api/account/ui` (contract 2.0.0-g): the design switch, `v2` (Try the new design), `classic` (Switch back
    /// to classic) or none (back to the default). `422 design_not_available` when there is nothing to try.
    pub async fn set_ui_design(&self, design: Option<&str>) -> AppResult<crate::net::models::UiAnswer> {
        let resp = self.authed(self.http.put(self.url("account/ui")))?.json(&json!({ "design": design })).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/assist/sessions` (Live Assist 1.9.0-e): starts a session; the relay and speech tokens come back.
    pub async fn assist_start(&self, request: &AssistStartRequest) -> AppResult<AssistStartAnswer> {
        let resp = self.authed(self.http.post(self.url("assist/sessions")))?.json(request).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/assist/sessions`, where `409 session_active` (contract 1.9.0-k) comes back as the session that is
    /// active, so the person can end it and start this one.
    /// A refusal for the plan (`403 feature_not_in_plan`) comes back as that code with the app's sentence (no plan
    /// named yet), its `feature` and its `lowest_plan` key, so the caller can name the plan as people read it.
    pub async fn assist_start_or_active(&self, request: &AssistStartRequest) -> AppResult<Result<AssistStartAnswer, ActiveAssist>> {
        let resp = self.authed(self.http.post(self.url("assist/sessions")))?.json(request).send().await?;
        if resp.status().as_u16() == 403 {
            let body: serde_json::Value = resp.json().await.unwrap_or_default();
            let text = |key: &str| body[key].as_str().map(str::trim).filter(|v| !v.is_empty() && v.len() <= 64).map(str::to_string);
            let code = body["code"].as_str().unwrap_or_default();
            if code == "feature_not_in_plan" {
                let feature = text("feature");
                let detail = serde_json::json!({"text": crate::plan::assist_refusal(feature.as_deref(), None), "feature": feature, "lowest_plan": text("lowest_plan")});
                return Err(AppError::coded("feature_not_in_plan", detail));
            }
            return Err(Self::error_of(403, None, &body));
        }
        if resp.status().as_u16() != 409 {
            return Self::parse(resp).await.map(Ok);
        }
        let body: serde_json::Value = resp.json().await.unwrap_or_default();
        match (body["code"].as_str(), serde_json::from_value::<ActiveAssist>(body.clone())) {
            (Some("session_active"), Ok(active)) if !active.session_id.is_empty() => Ok(Err(active)),
            (code, _) => Err(AppError::Server { status: 409, message: body["message"].as_str().unwrap_or("request failed").to_string(), code: code.map(str::to_string), retry_after_secs: None }),
        }
    }

    /// `POST /api/assist/sessions/{id}/token`: new tokens before the old ones expire.
    pub async fn assist_token(&self, session_id: &str) -> AppResult<AssistTokenAnswer> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/sessions/{session_id}/token"))))?.send().await?;
        Self::parse(resp).await
    }

    /// HTTP mode (contract 1.9.0-q): one app message posted to the session's `live_url`, whose answer is a stream of
    /// server-sent events. Only an address on this server gets the device token. A refusal before the stream starts
    /// comes back as the usual error (`426`, `409 session_ended`, `429`, `503` …).
    pub async fn assist_live(&self, live_url: &str, body: String) -> AppResult<reqwest::Response> {
        if !live_url.starts_with(&format!("{}/api/", self.base)) {
            return Err(AppError::msg(crate::words::named("Call Assistant's address is not on this server.")));
        }
        let token = self.token.as_deref().ok_or(AppError::NotPaired)?;
        let resp = self
            .live
            .post(live_url)
            .bearer_auth(token)
            .header("Accept", "text/event-stream")
            .header("Content-Type", "application/json")
            .body(body)
            .send()
            .await?;
        // A redirect is a refusal (the client follows none): the meeting's words are posted to this address only.
        if resp.status().is_success() {
            return Ok(resp);
        }
        Err(Self::error(resp).await)
    }

    /// `POST /api/assist/sessions/{id}/end`: the session ends and its report is made.
    pub async fn assist_end(&self, session_id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/sessions/{session_id}/end"))))?.send().await?;
        Self::parse::<serde_json::Value>(resp).await.map(|_| ())
    }

    /// `GET /api/assist/preps?status=`: with no `status`, what is coming up (armed, scheduled, drafts with something in
    /// them, then meetings that are over; since 1.10.2); with one, that status's preps.
    pub async fn assist_preps(&self, status: Option<&str>) -> AppResult<Vec<Prep>> {
        let mut request = self.http.get(self.url("assist/preps"));
        if let Some(status) = status {
            request = request.query(&[("status", status)]);
        }
        let resp = self.authed(request)?.send().await?;
        Self::parse::<serde_json::Value>(resp).await.map(Prep::list_from_answer)
    }

    /// `GET /api/assist/preps/{id}`.
    pub async fn assist_prep(&self, id: &str) -> AppResult<Prep> {
        let resp = self.authed(self.http.get(self.url(&format!("assist/preps/{id}"))))?.send().await?;
        Prep::from_answer(Self::parse(resp).await?)
    }

    /// `POST /api/assist/preps`, or `PATCH /api/assist/preps/{id}` when the draft has an id.
    pub async fn assist_prep_save(&self, draft: &PrepDraft) -> AppResult<Prep> {
        let request = match &draft.id {
            Some(id) => self.http.patch(self.url(&format!("assist/preps/{id}"))),
            None => self.http.post(self.url("assist/preps")),
        };
        let resp = self.authed(request)?.json(draft).send().await?;
        Prep::from_answer(Self::parse(resp).await?)
    }

    /// `PATCH /api/assist/preps/{id}` with only the given fields (scheduling).
    pub async fn assist_prep_patch(&self, id: &str, fields: &serde_json::Value) -> AppResult<Prep> {
        let resp = self.authed(self.http.patch(self.url(&format!("assist/preps/{id}"))))?.json(fields).send().await?;
        Prep::from_answer(Self::parse(resp).await?)
    }

    /// `DELETE /api/assist/preps/{id}` (soft deleted on the server).
    pub async fn assist_prep_delete(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("assist/preps/{id}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/assist/preps/{id}/documents`: project files join the prep; the prep as it is now.
    pub async fn assist_prep_documents_add(&self, id: &str, file_ids: &[String]) -> AppResult<Prep> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/preps/{id}/documents"))))?.json(&json!({ "file_ids": file_ids })).send().await?;
        Self::ok_empty(resp).await?;
        self.assist_prep(id).await
    }

    /// `DELETE /api/assist/preps/{id}/documents/{fileId}`; the prep as it is now.
    pub async fn assist_prep_document_remove(&self, id: &str, file_id: &str) -> AppResult<Prep> {
        let resp = self.authed(self.http.delete(self.url(&format!("assist/preps/{id}/documents/{file_id}"))))?.send().await?;
        Self::ok_empty(resp).await?;
        self.assist_prep(id).await
    }

    /// An answer of Get ready's routes (1.9.0-t): their refusals are codes with the server's numbers (`limit`, `value`,
    /// `lowest_plan`), which the composer words itself and never guesses; so they reach the window as a coded refusal.
    async fn prep_answer(resp: reqwest::Response) -> AppResult<serde_json::Value> {
        if resp.status().is_success() {
            // 204 and an empty body read as nothing.
            let bytes = resp.bytes().await?;
            return Ok(if bytes.is_empty() { serde_json::Value::Null } else { serde_json::from_slice(&bytes)? });
        }
        if resp.status().as_u16() == 401 {
            return Err(AppError::NotPaired);
        }
        let status = resp.status().as_u16();
        let retry_after_secs = resp.headers().get(reqwest::header::RETRY_AFTER).and_then(|v| v.to_str().ok()).and_then(|v| v.trim().parse::<u64>().ok());
        let body: serde_json::Value = resp.json().await.unwrap_or_default();
        Err(prep_refusal(status, retry_after_secs, &body, Self::error_of(status, retry_after_secs, &body)))
    }

    /// `POST /api/assist/preps/{id}/items` `{"section", "text"}`: a typed bubble.
    pub async fn assist_prep_item_text(&self, id: &str, section: &str, text: &str) -> AppResult<PrepItem> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/preps/{id}/items"))))?.json(&json!({ "section": section, "text": text })).send().await?;
        PrepItem::from_answer(Self::prep_answer(resp).await?)
    }

    /// `POST /api/assist/preps/{id}/items/file` multipart `{section, file}`: a document or a photo in a box.
    pub async fn assist_prep_item_file(&self, id: &str, section: &str, name: &str, mime: &str, bytes: Vec<u8>) -> AppResult<PrepItem> {
        let boundary = format!("echoledger-{}", uuid::Uuid::new_v4().simple());
        let body = multipart_form(&boundary, &[("section", section.to_string())], "file", name, mime, &bytes);
        drop(bytes);
        let resp = self
            .authed(self.http.post(self.url(&format!("assist/preps/{id}/items/file"))))?
            .header("Content-Type", format!("multipart/form-data; boundary={boundary}"))
            .timeout(std::time::Duration::from_secs(300))
            .body(body)
            .send()
            .await?;
        PrepItem::from_answer(Self::prep_answer(resp).await?)
    }

    /// `POST /api/assist/preps/{id}/items/voice` multipart `{section, audio}`: a voice note, answered with its words.
    pub async fn assist_prep_item_voice(&self, id: &str, section: &str, audio: Vec<u8>) -> AppResult<PrepItem> {
        let boundary = format!("echoledger-{}", uuid::Uuid::new_v4().simple());
        let body = multipart_form(&boundary, &[("section", section.to_string())], "audio", "voice-note.wav", "audio/wav", &audio);
        drop(audio);
        let resp = self
            .authed(self.http.post(self.url(&format!("assist/preps/{id}/items/voice"))))?
            .header("Content-Type", format!("multipart/form-data; boundary={boundary}"))
            .timeout(std::time::Duration::from_secs(300))
            .body(body)
            .send()
            .await?;
        PrepItem::from_answer(Self::prep_answer(resp).await?)
    }

    /// `POST /api/assist/preps/{id}/voice-words` multipart `{audio}` (1.10.2): the words spoken into a field (a quick
    /// question's answer), `{"text"}`, empty when nothing was heard. Nothing is added to the prep; it takes one of the
    /// month's voice notes, never one of the prep's. Its refusals are a voice note's (`503 voice_not_set_up` …).
    pub async fn assist_prep_voice_words(&self, id: &str, audio: Vec<u8>) -> AppResult<String> {
        let boundary = format!("echoledger-{}", uuid::Uuid::new_v4().simple());
        let body = multipart_form(&boundary, &[], "audio", "voice-note.wav", "audio/wav", &audio);
        drop(audio);
        let resp = self
            .authed(self.http.post(self.url(&format!("assist/preps/{id}/voice-words"))))?
            .header("Content-Type", format!("multipart/form-data; boundary={boundary}"))
            .timeout(std::time::Duration::from_secs(300))
            .body(body)
            .send()
            .await?;
        Ok(spoken_words(&Self::prep_answer(resp).await?))
    }

    /// `POST /api/assist/preps/{id}/items/saved` `{"section": "cv", "library_file_id"}`: a copy of the saved CV's words.
    pub async fn assist_prep_item_saved(&self, id: &str, section: &str, library_file_id: &str) -> AppResult<PrepItem> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/preps/{id}/items/saved"))))?.json(&json!({ "section": section, "library_file_id": library_file_id })).send().await?;
        PrepItem::from_answer(Self::prep_answer(resp).await?)
    }

    /// `PATCH /api/assist/preps/{id}/items/{item}`: `{"text"}` (a fixed transcript), `{"section"}` or `{"position"}`.
    pub async fn assist_prep_item_patch(&self, id: &str, item: &str, fields: &serde_json::Value) -> AppResult<PrepItem> {
        let resp = self.authed(self.http.patch(self.url(&format!("assist/preps/{id}/items/{item}"))))?.json(fields).send().await?;
        PrepItem::from_answer(Self::prep_answer(resp).await?)
    }

    /// `DELETE /api/assist/preps/{id}/items/{item}`, with its original.
    pub async fn assist_prep_item_delete(&self, id: &str, item: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("assist/preps/{id}/items/{item}"))))?.send().await?;
        Self::prep_answer(resp).await.map(|_| ())
    }

    /// `POST /api/assist/preps/{id}/prepare` `{"tier"?}`: Get ready, on the server's own queue; the prep as it is now.
    pub async fn assist_prep_prepare(&self, id: &str, tier: Option<&str>) -> AppResult<Prep> {
        let body = match tier {
            Some(tier) => json!({ "tier": tier }),
            None => json!({}),
        };
        let resp = self.authed(self.http.post(self.url(&format!("assist/preps/{id}/prepare"))))?.json(&body).send().await?;
        Self::prep_answer(resp).await?;
        self.assist_prep(id).await
    }

    /// `POST /api/assist/preps/{id}/correct` `{"text"}`: "Something wrong? Tell me"; the prep as it is now.
    pub async fn assist_prep_correct(&self, id: &str, text: &str) -> AppResult<Prep> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/preps/{id}/correct"))))?.json(&json!({ "text": text })).send().await?;
        Self::prep_answer(resp).await?;
        self.assist_prep(id).await
    }

    /// `POST /api/assist/preps/{id}/answers/{n}` `{"text"}`: prepared answer `n` in the person's own words.
    pub async fn assist_prep_answer(&self, id: &str, n: u32, text: &str) -> AppResult<Prep> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/preps/{id}/answers/{n}"))))?.json(&json!({ "text": text })).send().await?;
        Self::prep_answer(resp).await?;
        self.assist_prep(id).await
    }

    /// `PATCH /api/assist/preps/{id}` with Get ready's own fields (`my_name`, `use_project`, `keep`); refusals coded.
    pub async fn assist_prep_fields(&self, id: &str, fields: &serde_json::Value) -> AppResult<Prep> {
        let resp = self.authed(self.http.patch(self.url(&format!("assist/preps/{id}"))))?.json(fields).send().await?;
        Prep::from_answer(Self::prep_answer(resp).await?)
    }

    /// `GET /api/assist/library`: the saved CVs.
    pub async fn assist_library(&self) -> AppResult<Vec<LibraryFile>> {
        let resp = self.authed(self.http.get(self.url("assist/library")))?.send().await?;
        Ok(LibraryFile::list_from_answer(Self::prep_answer(resp).await?))
    }

    /// `POST /api/assist/library` multipart `{file}`: a CV saved for next time.
    pub async fn assist_library_add(&self, name: &str, mime: &str, bytes: Vec<u8>) -> AppResult<LibraryFile> {
        let boundary = format!("echoledger-{}", uuid::Uuid::new_v4().simple());
        let body = multipart_file(&boundary, "file", name, mime, &bytes);
        drop(bytes);
        let resp = self
            .authed(self.http.post(self.url("assist/library")))?
            .header("Content-Type", format!("multipart/form-data; boundary={boundary}"))
            .timeout(std::time::Duration::from_secs(300))
            .body(body)
            .send()
            .await?;
        LibraryFile::from_answer(Self::prep_answer(resp).await?)
    }

    /// `DELETE /api/assist/library/{id}`.
    pub async fn assist_library_delete(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("assist/library/{id}"))))?.send().await?;
        Self::prep_answer(resp).await.map(|_| ())
    }

    /// `POST /api/assist/preps/{id}/arm`: the prep waits for its meeting until the answer's `armed_until`.
    pub async fn assist_prep_arm(&self, id: &str) -> AppResult<Option<String>> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/preps/{id}/arm"))))?.send().await?;
        let answer: serde_json::Value = Self::parse(resp).await?;
        Ok(answer["armed_until"].as_str().map(str::to_string))
    }

    /// `POST /api/assist/sessions/{id}/turns`: final turns in a batch; how many the server took (a repeated
    /// `client_ref` is ignored there).
    pub async fn assist_turns(&self, session_id: &str, turns: &[crate::assist::card::TurnRow]) -> AppResult<u64> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/sessions/{session_id}/turns"))))?.json(&json!({ "turns": turns })).send().await?;
        let answer: serde_json::Value = Self::parse(resp).await?;
        Ok(answer["accepted"].as_u64().unwrap_or(0))
    }

    /// `POST /api/assist/sessions/{id}/suggestions/{suggestionId}/action`: what the person did with a suggestion.
    pub async fn assist_suggestion_action(&self, session_id: &str, suggestion_id: &str, action: &str) -> AppResult<()> {
        let resp = self.authed(self.http.post(self.url(&format!("assist/sessions/{session_id}/suggestions/{suggestion_id}/action"))))?.json(&json!({ "action": action })).send().await?;
        Self::ok_empty(resp).await
    }

    /// The same, `shown` (contract 1.9.0-n): the suggestion was first drawn `render_ms` after its `suggestion_start`.
    pub async fn assist_suggestion_shown(&self, session_id: &str, suggestion_id: &str, render_ms: u64, e2e_ms: Option<u64>) -> AppResult<()> {
        let mut body = json!({ "action": "shown", "render_ms": render_ms });
        // V23-25: the other side's last voiced moment to the first word painted, when known.
        if let Some(e2e) = e2e_ms {
            body["e2e_ms"] = e2e.into();
        }
        let resp = self.authed(self.http.post(self.url(&format!("assist/sessions/{session_id}/suggestions/{suggestion_id}/action"))))?.json(&body).send().await?;
        Self::ok_empty(resp).await
    }

    pub async fn config(&self) -> AppResult<ServerConfig> {
        let resp = self.authed(self.http.get(self.url("config")))?.send().await?;
        Self::parse(resp).await
    }

    pub async fn clients(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("clients")))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/clients?archived=1` (since 2.0.0-ai): every project, the archived ones included (their `archived_at`
    /// set). An older server answers its usual list.
    pub async fn clients_with_archived(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("clients")).query(&[("archived", "1")]))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/clients/{id}/archive` or `…/unarchive` (since 2.0.0-ai), with every subproject in it: `{"data": <client>}`.
    pub async fn archive_client(&self, id: &str, archived: bool) -> AppResult<serde_json::Value> {
        let action = if archived { "archive" } else { "unarchive" };
        let resp = self.authed(self.http.post(self.url(&format!("clients/{id}/{action}"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/stt/token`. `session_id` (the open session, since v1.1) is required by v1.1 servers for
    /// `live_captions` and is only sent when `Some`, so v1 servers see the v1 body. `language` (since v1.1.2) is the
    /// recording's language chip; none lets the server use the session's, the client's or the console default.
    pub async fn stt_token(
        &self,
        use_case: &str,
        channels: &[&str],
        client_id: Option<&str>,
        session_id: Option<&str>,
        language: Option<&str>,
    ) -> AppResult<SttTokenResponse> {
        self.stt_token_with(use_case, channels, client_id, session_id, language, false, None).await
    }

    /// [`Self::stt_token`], saying the protocols this app streams (CA-A9: `protocols` [`STT_PROTOCOLS`], so the server may
    /// grant Soniox) and, with `fallback`, asking for Soniox (`fallback: "soniox"`) after AssemblyAI refused a start of
    /// this device as busy and its two retries too (the server honours it within 2 minutes of that start, once). `refused`
    /// is the engine that turned this device's last stream away as full: the server gives another one.
    #[allow(clippy::too_many_arguments)]
    pub async fn stt_token_with(
        &self,
        use_case: &str,
        channels: &[&str],
        client_id: Option<&str>,
        session_id: Option<&str>,
        language: Option<&str>,
        fallback: bool,
        refused: Option<&str>,
    ) -> AppResult<SttTokenResponse> {
        let body = stt_token_body(use_case, channels, client_id, session_id, language, fallback, refused);
        let resp = self.authed(self.http.post(self.url("stt/token")))?.json(&body).send().await?;
        if resp.status().as_u16() == 403 {
            let body: serde_json::Value = resp.json().await.unwrap_or_default();
            return Err(stt_token_refusal(&body));
        }
        Self::parse(resp).await
    }

    /// `POST /api/madad/calls/{session}/ear1` (docs/MADAD_API.md): the live streams of the call `session`, which translate
    /// what they hear ([`call_ear_body`]). The answer is `POST /api/stt/token`'s; one without a stream is an error too, so
    /// whoever asks always goes on with [`Self::stt_token_with`]: a call never waits for its translation.
    pub async fn call_ear(&self, session: &str, sides: &[(&str, EarSide)], file_id: Option<&str>) -> AppResult<SttTokenResponse> {
        let body = call_ear_body(sides, file_id);
        let resp = self.authed(self.http.post(self.url(&format!("madad/calls/{session}/ear1"))))?.json(&body).send().await?;
        let token: SttTokenResponse = Self::parse(resp).await?;
        if token.mode != "cloud" || token.grants.is_empty() {
            return Err(AppError::msg("No translated streams were returned."));
        }
        Ok(token)
    }

    /// `GET /api/madad/calls/{recording}/after` (docs/MADAD_API.md, MM-04a): what a call left. `recording` is its session, or
    /// the `client_ref` of a call that was only read.
    pub async fn call_after(&self, recording: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("madad/calls/{recording}/after"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/madad/facts/{fact}/answer`: Right, Fix or Not important; the fact as it stands then.
    pub async fn answer_fact(&self, fact: &str, answer: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("madad/facts/{fact}/answer"))))?.json(answer).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/madad/topics/{topic}/answer`: which of two values is the deal, or later.
    pub async fn answer_topic(&self, topic: &str, answer: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("madad/topics/{topic}/answer"))))?.json(answer).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/madad/projects/{project}/before` (MM-05): what a file knows, for the page before a call.
    pub async fn file_before(&self, file: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("madad/projects/{file}/before"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/madad/projects/{project}/where`: where the person of a file is, or the question for it.
    pub async fn file_where(&self, file: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("madad/projects/{file}/where"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `PUT /api/madad/projects/{project}/where`: `country` with or without `city`, or `country: null` for Skip.
    pub async fn set_file_where(&self, file: &str, place: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.put(self.url(&format!("madad/projects/{file}/where"))))?.json(place).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/madad/projects/{project}/speak`: how the people of a file are spoken to, and our user.
    pub async fn file_speak(&self, file: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("madad/projects/{file}/speak"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/madad/calls/who` (MM-16b): who may be on the call, by its `app`, `name` and `number`. A question, never an
    /// answer; a POST, so neither stands in an address.
    pub async fn who_may_be_on_the_call(&self, known: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url("madad/calls/who")))?.json(known).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/madad/projects/{project}/names` (MX-44): a name for the words of this project.
    pub async fn add_name(&self, file: &str, name: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("madad/projects/{file}/names"))))?.json(&serde_json::json!({ "name": name })).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/madad/calls/{session}/agreement` (docs/MADAD_API.md): which saved agreement is the one of this call. None
    /// while there is none.
    pub async fn agreement_of_call(&self, session: &str) -> AppResult<Option<Saved>> {
        let resp = self.authed(self.http.get(self.url(&format!("madad/calls/{session}/agreement"))))?.send().await?;
        if resp.status().as_u16() == 404 {
            return Ok(None);
        }
        Ok(Some(Self::parse::<Data<Saved>>(resp).await?.data))
    }

    /// `GET /api/madad/agreements/{agreement}/links`: whether its client's page opens, and what came back from there.
    pub async fn agreement_page(&self, agreement: &str) -> AppResult<Page> {
        let resp = self.authed(self.http.get(self.url(&format!("madad/agreements/{agreement}/links"))))?.send().await?;
        Ok(Self::parse::<Data<Page>>(resp).await?.data)
    }

    /// `POST /api/madad/agreements/{agreement}/links`: this version is sent from now on, with a new address. The same `press`
    /// gets the same address again for 15 minutes.
    pub async fn agreement_link(&self, agreement: &str, press: &str) -> AppResult<Link> {
        let resp = self.authed(self.http.post(self.url(&format!("madad/agreements/{agreement}/links"))))?.json(&json!({ "client_ref": press })).send().await?;
        Ok(Self::parse::<Data<Link>>(resp).await?.data)
    }

    /// `DELETE /api/madad/agreements/{agreement}/links`: none of its links opens from now on.
    pub async fn agreement_take_back(&self, agreement: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("madad/agreements/{agreement}/links"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/v1/stt/refusals`: the kind of a provider's refusal (`no_credit`, `bad_key`, `too_many`, `other`) and the
    /// feature it hit (`captions`, `assist`, `dictation`; never Live Translate, which runs on Soniox), for the admin's
    /// view; `204`. Never the provider's words. A report the server turns down is dropped quietly, never sent again: a
    /// role that cannot record (`403`), a server without the route yet (`404`), a kind or source it does not take
    /// (`422`), its limit (`429`).
    pub async fn stt_refusal(&self, kind: &str, source: &str) -> AppResult<()> {
        let body = json!({ "kind": kind, "source": source });
        let resp = self.authed(self.http.post(self.url(STT_REFUSALS)))?.json(&body).send().await?;
        match Self::ok_empty(resp).await {
            Err(e) if matches!(e.status(), Some(403 | 404 | 422 | 429)) => Ok(()),
            other => other,
        }
    }

    /// `POST /api/v1/ai-feedback`: thumbs up or down, or a report, on an AI answer (`crate::ai_feedback`); `201 {"id"}`.
    pub async fn ai_feedback(&self, report: &crate::ai_feedback::AiFeedback) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(AI_FEEDBACK)))?.json(report).send().await?;
        Self::parse(resp).await
    }

    /// One address of People & projects (docs/MADAD_API.md); [`crate::people`] makes the path after `madad/` and the body.
    /// An answer without a body (`204`) is `null`.
    pub async fn people(&self, method: reqwest::Method, path: &str, body: Option<&serde_json::Value>) -> AppResult<serde_json::Value> {
        let request = self.authed(self.http.request(method, self.url(&format!("madad/{path}"))))?;
        let resp = match body {
            Some(body) => request.json(body),
            None => request,
        }
        .send()
        .await?;
        if resp.status() == reqwest::StatusCode::NO_CONTENT {
            return Ok(serde_json::Value::Null);
        }
        Self::parse(resp).await
    }

    /// A page of a paper as a PNG (docs/MADAD_API.md, `…/files/{file}/pages/{page}`), read into memory only. Anything that is no
    /// PNG is no page.
    pub async fn people_picture(&self, path: &str) -> AppResult<Vec<u8>> {
        let resp = self.authed(self.http.get(self.url(&format!("madad/{path}"))))?.send().await?;
        if !resp.status().is_success() {
            return Err(Self::error(resp).await);
        }
        let png = resp.bytes().await?.to_vec();
        if png.starts_with(b"\x89PNG\r\n\x1a\n") { Ok(png) } else { Err(AppError::coded("not_available", json!({}))) }
    }

    /// `POST /api/v1/feedback`: an idea, a problem or anything else about the app (`crate::app_feedback`); `201 {"id"}`,
    /// `429 too_many_attempts` with `Retry-After`.
    pub async fn app_feedback(&self, feedback: &crate::app_feedback::AppFeedback) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(APP_FEEDBACK)))?.json(feedback).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/live-translate/token` (since v1.3): a 10-minute Soniox key for Live Translate ([`live_translate_token_body`]).
    pub async fn live_translate_token(&self, mode: &str, target_language: &str, language_hints: &[String]) -> AppResult<crate::translate::protocol::LiveTranslateToken> {
        let body = live_translate_token_body(mode, target_language, language_hints);
        let resp = self.authed(self.http.post(self.url("live-translate/token")))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    /// One-shot create (with artifacts) of docs/API.md "POST /api/sessions".
    pub async fn create_session(&self, req: &CreateSessionRequest) -> AppResult<CreateSessionResponse> {
        let resp = self.authed(self.http.post(self.url("sessions")))?.json(req).send().await?;
        Self::parse(resp).await
    }

    /// The one-shot create of an imported file (since v1.4): `"skip_duplicate": true` makes the server refuse a file it
    /// already holds with `409 duplicate_recording` instead of storing it again.
    pub async fn create_session_skipping_duplicate(&self, req: &CreateSessionRequest) -> AppResult<CreateSessionResponse> {
        let mut body = serde_json::to_value(req)?;
        body["skip_duplicate"] = json!(true);
        let resp = self.authed(self.http.post(self.url("sessions")))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    /// Open session (since v1.1): `POST /api/sessions` without `artifacts`; status `recording`, no upload slots.
    pub async fn open_session(&self, req: &OpenSessionRequest) -> AppResult<CreateSessionResponse> {
        let resp = self.authed(self.http.post(self.url("sessions")))?.json(req).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions` with `keep: "nothing"` (`read_only::server`): a call the server keeps nothing of but its minutes.
    pub async fn open_read_only(&self, request: &serde_json::Value) -> AppResult<crate::read_only::server::Opened> {
        let resp = self.authed(self.http.post(self.url("sessions")))?.json(request).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/{id}/finish` (since v1.1): attaches the artifacts to an open session and returns the
    /// upload slots. Idempotent; `404 session_not_found` when the session is gone.
    pub async fn finish_session(&self, id: &str, req: &FinishSessionRequest) -> AppResult<CreateSessionResponse> {
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{id}/finish"))))?.json(req).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/usage` (since v1.1): one streaming period. `201` new, `200` duplicate; both are success.
    pub async fn report_usage(&self, report: &UsageReport) -> AppResult<UsageAnswer> {
        let resp = self.authed(self.http.post(self.url("usage")))?.json(report).send().await?;
        Self::parse(resp).await
    }

    pub async fn recording_status(&self, id: &str) -> AppResult<RecordingUpload> {
        let resp = self.authed(self.http.get(self.url(&format!("recordings/{id}"))))?.send().await?;
        Self::parse(resp).await
    }

    pub async fn upload_chunk(&self, recording_id: &str, index: u64, bytes: Vec<u8>, sha256_hex: &str) -> AppResult<UploadState> {
        let resp = self
            .authed(self.http.post(self.url(&format!("recordings/{recording_id}/chunks"))))?
            .header("Content-Type", "application/octet-stream")
            .header("Upload-Chunk-Index", index.to_string())
            .header("Upload-Chunk-Sha256", sha256_hex)
            .body(bytes)
            .send()
            .await?;
        #[derive(serde::Deserialize)]
        struct ChunkResp {
            received_chunks: Vec<u64>,
            total_chunks: u64,
            status: String,
        }
        let r: ChunkResp = Self::parse(resp).await?;
        Ok(UploadState { chunk_size_bytes: 0, total_chunks: r.total_chunks, received_chunks: r.received_chunks, status: r.status, error: None })
    }

    /// `202 {"status": "assembling" | "ready"}`. An answer without a readable status counts as `assembling`, so
    /// the caller polls `GET /api/recordings/{id}` instead of assuming the file is safe on the server.
    pub async fn complete(&self, recording_id: &str) -> AppResult<CompleteResponse> {
        let resp = self.authed(self.http.post(self.url(&format!("recordings/{recording_id}/complete"))))?.send().await?;
        if !resp.status().is_success() {
            return Err(Self::error(resp).await);
        }
        let bytes = resp.bytes().await?;
        let mut answer: CompleteResponse = serde_json::from_slice(&bytes).unwrap_or_default();
        if answer.status.is_empty() {
            answer.status = "assembling".into();
        }
        Ok(answer)
    }

    pub async fn post_transcript(&self, session_id: &str, transcript: &DeviceTranscript) -> AppResult<()> {
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{session_id}/transcripts"))))?.json(transcript).send().await?;
        Self::ok_empty(resp).await
    }

    pub async fn library(&self, since: Option<&str>, cursor: Option<&str>) -> AppResult<LibraryResponse> {
        let mut query: Vec<(&str, &str)> = vec![("limit", "100")];
        if let Some(s) = since {
            query.push(("since", s));
        }
        if let Some(c) = cursor {
            query.push(("cursor", c));
        }
        let resp = self.authed(self.http.get(self.url("library")).query(&query))?.send().await?;
        Self::parse(resp).await
    }

    pub async fn session(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("sessions/{id}"))))?.send().await?;
        Self::parse(resp).await
    }

    pub async fn transcript(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("transcripts/{id}"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/search` (since v1.1): `params` are the documented query parameters (`q`, filters, `page`).
    pub async fn search(&self, params: &[(String, String)]) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("search")).query(params))?.send().await?;
        Self::parse(resp).await
    }

    /// `PATCH /api/transcripts/{id}`: new text for one line (timings stay). `was` is the text the person changed: nothing is
    /// saved when the line has another one by now, or the recording another version ([`edit_refusal`]).
    pub async fn edit_transcript(&self, id: &str, index: usize, text: &str, was: &str) -> AppResult<serde_json::Value> {
        let body = json!({ "edits": [{ "index": index, "text": text, "was": was }] });
        let resp = self.authed(self.http.patch(self.url(&format!("transcripts/{id}"))))?.json(&body).send().await?;
        Self::parse_change(resp, None).await
    }

    /// `POST /api/transcripts/{id}/replace`: `{replaced, transcript}`. Nothing is changed when the recording shows another
    /// version by now.
    pub async fn replace_in_transcript(&self, id: &str, find: &str, replace: &str, match_case: bool, whole_word: bool) -> AppResult<serde_json::Value> {
        let body = json!({ "find": find, "replace": replace, "match_case": match_case, "whole_word": whole_word });
        let resp = self.authed(self.http.post(self.url(&format!("transcripts/{id}/replace"))))?.json(&body).send().await?;
        Self::parse_change(resp, Some(NEWER_VERSION_TEXT)).await
    }

    /// `POST /api/transcripts/{id}/restore`: back to the engine's original text; of the version the recording shows, as above.
    pub async fn restore_transcript(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("transcripts/{id}/restore"))))?.send().await?;
        Self::parse_change(resp, Some(NEWER_VERSION_TEXT)).await
    }

    /// `GET /api/transcripts/{id}/revisions`.
    pub async fn transcript_revisions(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("transcripts/{id}/revisions"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `PUT /api/sessions/{id}/speakers`: `{speaker_names}`. The names are for the voices of `transcript_id`, the version in front of
    /// the person: nothing is saved when the recording shows another one by now, which can count them the other way round.
    pub async fn rename_speakers(&self, session_id: &str, transcript_id: &str, names: &serde_json::Map<String, serde_json::Value>, remember_for_client: bool) -> AppResult<serde_json::Value> {
        let body = json!({ "transcript_id": transcript_id, "names": names, "remember_for_client": remember_for_client });
        let resp = self.authed(self.http.put(self.url(&format!("sessions/{session_id}/speakers"))))?.json(&body).send().await?;
        Self::parse_change(resp, Some(NEWER_VERSION_TEXT)).await
    }

    /// `GET /api/transcripts/{id}/export`: the file and the name the server gives it; `view` (since v1.2) exports a
    /// Show as view (`roman` or `english`) instead of the original words.
    pub async fn export_transcript(&self, id: &str, format: &str, timestamps: bool, speakers: bool, view: Option<&str>) -> AppResult<(Vec<u8>, String)> {
        let mut query = vec![("format", format.to_string()), ("timestamps", u8::from(timestamps).to_string()), ("speakers", u8::from(speakers).to_string())];
        if let Some(view) = view {
            query.push(("view", view.to_string()));
        }
        let resp = self.authed(self.http.get(self.url(&format!("transcripts/{id}/export"))).query(&query))?.send().await?;
        if !resp.status().is_success() {
            return Err(Self::error(resp).await);
        }
        let disposition = resp.headers().get(reqwest::header::CONTENT_DISPOSITION).and_then(|v| v.to_str().ok()).unwrap_or_default().to_string();
        let bytes = resp.bytes().await?.to_vec();
        Ok((bytes, filename_from_disposition(&disposition).unwrap_or_else(|| format!("transcript.{format}"))))
    }

    /// `GET /api/transcripts/{id}/views` (since v1.2): the Show as views (Roman Urdu, English) and their state.
    pub async fn transcript_views(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("transcripts/{id}/views"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/transcripts/{id}/views` (since v1.2): starts making the Show as views.
    pub async fn make_transcript_views(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("transcripts/{id}/views"))))?.json(&json!({})).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/{id}/shares`: the link (with its URL, shown once).
    pub async fn create_share(&self, session_id: &str, expires_in: u64, password: Option<&str>, include_audio: bool) -> AppResult<serde_json::Value> {
        let body = json!({ "expires_in": expires_in, "password": password, "include_audio": include_audio });
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{session_id}/shares"))))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    /// `PATCH /api/sessions/{id}` (since v1.1): title, client folder, pin or labels; returns the library item.
    /// `POST /api/sessions/{id}/retranscribe` (since v1.2): "Re-transcribe as <language>" (none = Auto); 202 with the run.
    pub async fn retranscribe(&self, id: &str, language: Option<&str>) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{id}/retranscribe"))))?.json(&json!({ "language": language })).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/{id}/improve` (contract 2.0.0-ab, RTX-01): transcribe the recording again for a better
    /// transcript; the current one stays until the new one is done. `202` with the job, or `200` with the one already
    /// waiting or running. `speakers`: `None` is Auto, else 2 or 3 ("3 or more").
    pub async fn improve(&self, id: &str, language: ImproveLanguage, speakers: Option<u8>) -> AppResult<serde_json::Value> {
        let mut body = json!({ "speakers": speakers.map_or(json!("auto"), |n| json!(n)) });
        match language {
            ImproveLanguage::Own => {}
            ImproveLanguage::Auto => body["language"] = json!("auto"),
            ImproveLanguage::Picked(code) => body["language"] = json!(code),
        }
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{id}/improve"))))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/sessions/{id}/improve` (2.0.0-ab): `{"job": …}`, the one waiting or running, else the newest, else null;
    /// since 2.0.0-ac with `estimate_minutes` (null when it bills nothing) and `speakers_supported` for the sheet.
    pub async fn improve_job(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("sessions/{id}/improve"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/sessions/{id}/improve` (2.0.0-ab): stops the job; the transcript stays as it was.
    pub async fn cancel_improve(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.delete(self.url(&format!("sessions/{id}/improve"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/sessions/{id}/versions` (2.0.0-ab): the transcript first, then the earlier versions newest first.
    pub async fn transcript_versions(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("sessions/{id}/versions"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/{id}/versions/{transcript}/use` (2.0.0-ab): that version becomes the transcript again.
    pub async fn use_transcript_version(&self, id: &str, transcript_id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{id}/versions/{transcript_id}/use"))))?.json(&json!({})).send().await?;
        Self::parse(resp).await
    }

    /// `PATCH /api/sessions/{id}` with the end of a call (contract 2.0.0-z): when it ended and how long it lasted, so
    /// every device shows it waiting for a choice. The server keeps the first one; an older server answers `200` and
    /// stores nothing. Not an organise action (`update_session` stays as it is).
    pub async fn end_call(&self, session_id: &str, ended_at: &str, duration_ms: u64) -> AppResult<()> {
        let body = json!({ "ended_at": ended_at, "duration_ms": duration_ms });
        let resp = self.authed(self.http.patch(self.url(&format!("sessions/{session_id}"))))?.json(&body).send().await?;
        Self::parse::<serde_json::Value>(resp).await.map(|_| ())
    }

    pub async fn update_session(&self, id: &str, patch: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.patch(self.url(&format!("sessions/{id}"))))?.json(patch).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/bulk` (since v1.1): one action for many recordings; returns `{"changed": n}`.
    pub async fn bulk_sessions(&self, ids: &[String], action: &str, client_id: Option<&str>, label: Option<&str>) -> AppResult<serde_json::Value> {
        let body = json!({ "ids": ids, "action": action, "client_id": client_id, "label": label });
        let resp = self.authed(self.http.post(self.url("sessions/bulk")))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/export` (since v1.1): the finished transcripts of many recordings in one zip file.
    pub async fn export_sessions(&self, ids: &[String], format: &str) -> AppResult<(Vec<u8>, String)> {
        self.export_sessions_as(ids, format, None).await
    }

    /// The same in a Show as view (`roman` | `english` | `urdu`, since v1.4): each transcript whose view is ready is
    /// exported in it, the others in their own words.
    pub async fn export_sessions_as(&self, ids: &[String], format: &str, view: Option<&str>) -> AppResult<(Vec<u8>, String)> {
        let mut body = json!({ "ids": ids, "format": format });
        if let Some(view) = view {
            body["view"] = json!(view);
        }
        let resp = self.authed(self.http.post(self.url("sessions/export")))?.json(&body).send().await?;
        if !resp.status().is_success() {
            return Err(Self::error(resp).await);
        }
        let disposition = resp.headers().get(reqwest::header::CONTENT_DISPOSITION).and_then(|v| v.to_str().ok()).unwrap_or_default().to_string();
        let bytes = resp.bytes().await?.to_vec();
        Ok((bytes, filename_from_disposition(&disposition).unwrap_or_else(|| "EchoLedger transcripts.zip".to_string())))
    }

    /// `POST /api/sessions/{id}/transcribe` (since v1.8): the transcript of an audio-only recording starts now; `202`
    /// with the session and its transcript.
    pub async fn transcribe_session(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{id}/transcribe"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/transcribe` (since v1.8): "Transcribe selected" for 1 to 50 recordings; `202` with the ones
    /// that `started`, the ones `skipped` (each with its `code`) and the `minutes`. All or nothing for the budget.
    pub async fn transcribe_sessions(&self, ids: &[String]) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url("sessions/transcribe")))?.json(&json!({ "ids": ids })).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/transcribe-estimate` (since v1.8): the minutes transcribing these would use and the minutes
    /// left this month (`null` = no limit), with each recording's minutes; nothing starts.
    pub async fn transcribe_estimate(&self, ids: &[String]) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url("sessions/transcribe-estimate")))?.json(&json!({ "ids": ids })).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/clients` (since v1.1): a new client folder.
    pub async fn create_client(&self, body: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url("clients")))?.json(body).send().await?;
        Self::parse(resp).await
    }

    /// `PATCH /api/clients/{id}` (since v1.1): rename, colour, avatar or pin a client folder; since v1.5 also
    /// `parent_id` (move a project into another one, `null` = the top level).
    pub async fn update_client(&self, id: &str, body: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.patch(self.url(&format!("clients/{id}"))))?.json(body).send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/clients/{id}` (since v1.5): its recordings go to the Inbox and its subfolders up a level;
    /// `{"moved_sessions", "moved_projects"}`.
    pub async fn delete_client(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.delete(self.url(&format!("clients/{id}"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/{id}/opened` (since v1.3): the person opened the recording; `204`.
    pub async fn session_opened(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{id}/opened"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `DELETE /api/sessions/{id}/opened` (since 2.0.0-t): Mark as unread, the person's own open taken back; `204`.
    pub async fn session_unopen(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("sessions/{id}/opened"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/sessions/opened` (since 2.0.0-y): Mark as read for many recordings, one request per
    /// [`OPENED_IDS_PER_REQUEST`] ids. See [`Self::opened_many`].
    pub async fn sessions_opened(&self, ids: &[String]) -> AppResult<Option<OpenedMany>> {
        self.opened_many(ids, true).await
    }

    /// `DELETE /api/sessions/opened` (since 2.0.0-y): Mark as unread for many recordings, the person's own opens taken
    /// back, one request per [`OPENED_IDS_PER_REQUEST`] ids. See [`Self::opened_many`].
    pub async fn sessions_unopened(&self, ids: &[String]) -> AppResult<Option<OpenedMany>> {
        self.opened_many(ids, false).await
    }

    /// The ids in chunks of [`OPENED_IDS_PER_REQUEST`], their answers joined. `None` only when the first answer says the
    /// server is older than the route: `405`, `404` (its `DELETE` reaches `DELETE /api/sessions/{id}` with the id
    /// "opened" and deletes nothing), `403` for a `DELETE` (that route's answer to someone who may not record), or a
    /// success without a `done` list; the caller then marks them one by one. Anything else (a 5xx, 408, 429, the network)
    /// is an error, so a server that is down is never asked once per recording. A later chunk that fails ends the run
    /// with what was done: its ids are in neither list.
    async fn opened_many(&self, ids: &[String], opened: bool) -> AppResult<Option<OpenedMany>> {
        let mut all = OpenedMany::default();
        for (n, chunk) in ids.chunks(OPENED_IDS_PER_REQUEST).enumerate() {
            let url = self.url("sessions/opened");
            let request = if opened { self.http.post(url) } else { self.http.delete(url) };
            let answer = match self.authed(request)?.json(&json!({ "ids": chunk })).send().await {
                Err(e) => Err(e.into()),
                Ok(resp) if resp.status().is_success() => Ok(resp.json::<OpenedMany>().await.ok()),
                Ok(resp) if matches!(resp.status().as_u16(), 404 | 405) || (resp.status().as_u16() == 403 && !opened) => Ok(None),
                Ok(resp) => Err(Self::error(resp).await),
            };
            match answer {
                Ok(Some(answer)) => {
                    all.done.extend(answer.done);
                    all.not_found.extend(answer.not_found);
                }
                Ok(None) if n == 0 => return Ok(None),
                Err(e) if n == 0 => return Err(e),
                _ => break,
            }
        }
        Ok(Some(all))
    }

    /// `GET /api/call-rules` (since 2.0.0-w, behind the `call_rules` flag; `404 not_found` while it is off).
    pub async fn call_rules(&self) -> AppResult<CallRules> {
        let resp = self.authed(self.http.get(self.url("call-rules")))?.send().await?;
        Self::parse(resp).await
    }

    /// `PUT /api/call-rules/settings`: any of `after_call`, `ask_when` and `short_calls`; the whole answer back.
    pub async fn put_call_rule_settings(&self, settings: &serde_json::Value) -> AppResult<CallRules> {
        let resp = self.authed(self.http.put(self.url("call-rules/settings")))?.json(settings).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/call-rules`: one rule, `201` when new, `200` when it replaced the one for the same contact or Source.
    pub async fn create_call_rule(&self, rule: &serde_json::Value) -> AppResult<CallRule> {
        let resp = self.authed(self.http.post(self.url("call-rules")))?.json(rule).send().await?;
        Self::parse(resp).await
    }

    /// `PATCH /api/call-rules/{id}`: its `action` and/or `name`.
    pub async fn update_call_rule(&self, id: &str, patch: &serde_json::Value) -> AppResult<CallRule> {
        let resp = self.authed(self.http.patch(self.call_rule_url(id)?))?.json(patch).send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/call-rules/{id}`: `204`.
    pub async fn delete_call_rule(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.call_rule_url(id)?))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `PATCH /api/call-rules/preferences` (since 2.0.0-x): one key on its own (`{"hint_seen": true}`); the whole answer.
    pub async fn patch_call_preferences(&self, key: &serde_json::Value) -> AppResult<CallRules> {
        let resp = self.authed(self.http.patch(self.url("call-rules/preferences")))?.json(key).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/call-rules/declined` (since 2.0.0-x): an offer turned down, `201` new or `200` already there.
    pub async fn add_declined(&self, item: &serde_json::Value) -> AppResult<()> {
        let resp = self.authed(self.http.post(self.url("call-rules/declined")))?.json(item).send().await?;
        Self::ok_empty(resp).await
    }

    /// `DELETE /api/call-rules/declined` (since 2.0.0-x): "Show these offers again", `204`.
    pub async fn clear_declined(&self) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url("call-rules/declined")))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `api/call-rules/<id>` with the id as one path segment.
    fn call_rule_url(&self, id: &str) -> AppResult<reqwest::Url> {
        let mut url = reqwest::Url::parse(&self.url("call-rules")).map_err(|e| AppError::msg(format!("Bad server address: {e}")))?;
        url.path_segments_mut().map_err(|()| AppError::msg("Bad server address"))?.push(id);
        Ok(url)
    }

    /// `api/lists[/<key>]` with the key as one path segment (spaces, Urdu letters and "/" encoded).
    fn list_url(&self, key: Option<&str>) -> AppResult<reqwest::Url> {
        let mut url = reqwest::Url::parse(&self.url("lists")).map_err(|e| AppError::msg(format!("Bad server address: {e}")))?;
        if let Some(key) = key {
            url.path_segments_mut().map_err(|()| AppError::msg("Bad server address"))?.push(key);
        }
        Ok(url)
    }

    /// `GET /api/lists` (since 2.0.0-m): the person's lists in their order, with counts.
    pub async fn lists(&self) -> AppResult<ListsResponse> {
        let resp = self.authed(self.http.get(self.list_url(None)?))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/lists` (since 2.0.0-m): a new, empty list at the end; without a colour the server picks the one
    /// fewest lists have. `icon` (since 2.0.0-ce) is sent only when given, so an older server sees what it knows.
    pub async fn create_list(&self, name: &str, color: Option<&str>, icon: Option<&str>) -> AppResult<ListResponse> {
        let mut body = json!({ "name": name, "color": color });
        if let Some(icon) = icon {
            body["icon"] = json!(icon);
        }
        let resp = self.authed(self.http.post(self.list_url(None)?))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    /// `PATCH /api/lists/{key}` (since 2.0.0-m): `name` and/or `color`; a rename relabels every recording in it.
    pub async fn update_list(&self, key: &str, patch: &serde_json::Value) -> AppResult<ListResponse> {
        let resp = self.authed(self.http.patch(self.list_url(Some(key))?))?.json(patch).send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/lists/{key}` (since 2.0.0-m): the label comes off its recordings, which stay.
    pub async fn delete_list(&self, key: &str) -> AppResult<ListDeleted> {
        let resp = self.authed(self.http.delete(self.list_url(Some(key))?))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/lists/{key}/restore` (contract 2.0.0-ce): within the minute after a delete, from any device, the list
    /// comes back with its name, colour, icon and place, and its label goes back on the recordings that lost it.
    pub async fn restore_list(&self, key: &str) -> AppResult<ListRestored> {
        let url = format!("{}/restore", self.list_url(Some(key))?);
        let resp = self.authed(self.http.post(url))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/lists/defaults` (contract 2.0.0-ce, while labels_v2 is on): adds the default labels the person lacks,
    /// in their language, at the end of the row.
    pub async fn add_default_lists(&self) -> AppResult<ListDefaults> {
        let url = format!("{}/defaults", self.list_url(None)?);
        let resp = self.authed(self.http.post(url))?.send().await?;
        Self::parse(resp).await
    }

    /// `PUT /api/lists/order` (since 2.0.0-m): every list's key once, in the new order.
    pub async fn order_lists(&self, keys: &[String]) -> AppResult<ListsResponse> {
        let url = format!("{}/order", self.list_url(None)?);
        let resp = self.authed(self.http.put(url))?.json(&json!({ "keys": keys })).send().await?;
        Self::parse(resp).await
    }

    fn views_url(&self, tail: Option<&str>) -> AppResult<reqwest::Url> {
        let mut url = reqwest::Url::parse(&self.url("views")).map_err(|e| AppError::msg(format!("Bad server address: {e}")))?;
        if let Some(tail) = tail {
            url.path_segments_mut().map_err(|()| AppError::msg("Bad server address"))?.push(tail);
        }
        Ok(url)
    }

    /// `GET /api/views` (since 2.0.0-p): the person's saved views in their order, with `views_version` and `limit`.
    pub async fn views(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.views_url(None)?))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/views` (since 2.0.0-p): a view at the end; its `client_ref` sent again answers the view it made.
    pub async fn create_view(&self, body: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.views_url(None)?))?.json(body).send().await?;
        Self::parse(resp).await
    }

    /// `PATCH /api/views/{id}` (since 2.0.0-p): any of name, filters, search, sort, group, density.
    pub async fn update_view(&self, id: &str, patch: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.patch(self.views_url(Some(id))?))?.json(patch).send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/views/{id}` (since 2.0.0-p).
    pub async fn delete_view(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.delete(self.views_url(Some(id))?))?.send().await?;
        Self::parse(resp).await
    }

    /// `PUT /api/views/order` (since 2.0.0-p): every view's id once, in the new order.
    pub async fn order_views(&self, ids: &[String]) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.put(self.views_url(Some("order"))?))?.json(&json!({ "ids": ids })).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/library/views?tz=` (since v1.1): the smart views' counts and the labels; since v1.5 `folders`, the
    /// smart folders' counts.
    pub async fn library_views(&self, tz: Option<&str>) -> AppResult<serde_json::Value> {
        let mut req = self.http.get(self.url("library/views"));
        if let Some(tz) = tz {
            req = req.query(&[("tz", tz)]);
        }
        let resp = self.authed(req)?.send().await?;
        Self::parse(resp).await
    }

    /// One page of a smart folder (`GET /api/library?folder=`, since v1.5).
    pub async fn library_folder(&self, folder: &str, cursor: Option<&str>) -> AppResult<LibraryResponse> {
        let mut query: Vec<(&str, &str)> = vec![("folder", folder), ("limit", "100")];
        if let Some(c) = cursor {
            query.push(("cursor", c));
        }
        let resp = self.authed(self.http.get(self.url("library")).query(&query))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/clients/{id}/rules` (since v1.5): the project's filing rules.
    pub async fn client_rules(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("clients/{id}/rules"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/clients/{id}/members` (since 2.0.0-bp): who can open one of the person's projects, the sends and open
    /// links of the projects it sits in included; `404 not_found` on an older server.
    pub async fn project_members(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("clients/{id}/members"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/clients/{id}/rules` (since v1.5): `title`, `app` or `contact`; `409 rule_exists` when another
    /// project has the same one.
    pub async fn add_client_rule(&self, id: &str, kind: &str, value: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("clients/{id}/rules"))))?.json(&json!({ "kind": kind, "value": value })).send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/clients/{id}/rules/{rule}` (since v1.5).
    pub async fn delete_client_rule(&self, id: &str, rule: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("clients/{id}/rules/{rule}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/{sessions|clients}/{id}/shares` with the v1.5 fields (audience, people, downloads, expiry); the
    /// answer is the link with its URL, shown once.
    pub async fn create_link_share(&self, target: &str, id: &str, body: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("{target}/{id}/shares"))))?.json(body).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/shares` (since v1.5): the workspace's share links, newest first, narrowed to one recording or project.
    pub async fn shares(&self, session_id: Option<&str>, client_id: Option<&str>) -> AppResult<serde_json::Value> {
        let mut query: Vec<(&str, &str)> = Vec::new();
        if let Some(id) = session_id {
            query.push(("session_id", id));
        }
        if let Some(id) = client_id {
            query.push(("client_id", id));
        }
        let resp = self.authed(self.http.get(self.url("shares")).query(&query))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/{sessions|clients}/{id}/send` (since v1.5): to teammates with an account; `{"sent": n}`.
    pub async fn send_to(&self, target: &str, id: &str, body: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("{target}/{id}/send"))))?.json(body).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/sent` (since v1.5): what this person sent of a recording or a project.
    pub async fn sent(&self, session_id: Option<&str>, client_id: Option<&str>) -> AppResult<serde_json::Value> {
        let mut query = Vec::new();
        if let Some(id) = session_id {
            query.push(("session_id", id));
        }
        if let Some(id) = client_id {
            query.push(("client_id", id));
        }
        let resp = self.authed(self.http.get(self.url("sent")).query(&query))?.send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/sent/{id}` (since v1.5): stop sharing what was sent; a copy they saved stays theirs.
    pub async fn stop_sharing(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("sent/{id}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `GET /api/shared-with-me` (since v1.5): recordings and projects teammates sent.
    pub async fn shared_with_me(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("shared-with-me")))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/shared-with-me/{id}/save` (since v1.5): a copy in this workspace; `{"session_id"}` or `{"client_id"}`.
    pub async fn save_shared(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("shared-with-me/{id}/save"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/shared-with-me/{id}` (since v1.5): off the list; the sender's recording stays.
    pub async fn remove_shared(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("shared-with-me/{id}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/request-links` (since v1.5): a public upload page into a project or the Inbox (`url` shown once).
    pub async fn create_request_link(&self, body: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url("request-links")))?.json(body).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/request-links` (since v1.5).
    pub async fn request_links(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("request-links")))?.send().await?;
        Self::parse(resp).await
    }

    /// `PATCH /api/request-links/{id}` (since 2.0.0-cc): changes a link's message settings; `200 {"data": link}`.
    pub async fn update_request_link(&self, id: &str, body: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.patch(self.url(&format!("request-links/{id}"))))?.json(body).send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/request-links/{id}` (since v1.5): the upload page stops working.
    pub async fn revoke_request_link(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("request-links/{id}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `GET /api/request-submissions` (since 2.0.0-cc): a page of submissions, newest first (`data`, `next_cursor`).
    pub async fn request_submissions(&self, query: &[(&str, String)]) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("request-submissions")).query(query))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/request-submissions/{id}` (since 2.0.0-cc).
    pub async fn request_submission(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("request-submissions/{id}"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/request-submissions/{id}/move` (since 2.0.0-cc): the whole submission, or some of its parts.
    pub async fn move_request_submission(&self, id: &str, body: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("request-submissions/{id}/move"))))?.json(body).send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/request-submissions/{id}/parts/{part}` (since 2.0.0-cc): one part out to Trash for 7 days.
    pub async fn remove_submission_part(&self, id: &str, part: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.delete(self.url(&format!("request-submissions/{id}/parts/{part}"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/request-submissions/{id}/parts/{part}/restore` (since 2.0.0-cc): a removed part back.
    pub async fn restore_submission_part(&self, id: &str, part: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("request-submissions/{id}/parts/{part}/restore"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/request-submissions/{id}` (since 2.0.0-cc): its recordings to Trash, the rest erased.
    pub async fn delete_request_submission(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("request-submissions/{id}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `GET /api/request-submissions/{id}/zip` (since 2.0.0-cc): the submission's ZIP, streamed into `path` (the place
    /// the save dialog gave) through `<name>.part` beside it, renamed once complete. Through the client that follows no
    /// redirect and has no total timeout (a large ZIP is made as it is sent): an answer that points anywhere else is a
    /// refusal, and nothing is written.
    pub async fn save_request_submission_zip(&self, id: &str, path: &std::path::Path) -> AppResult<u64> {
        let resp = self.authed(self.live.get(self.url(&format!("request-submissions/{id}/zip"))))?.send().await?;
        if resp.status().is_redirection() {
            return Err(AppError::msg("The server sent the download somewhere else, so nothing was saved."));
        }
        if !resp.status().is_success() {
            return Err(Self::error(resp).await);
        }
        stream_to_file(resp, path).await
    }

    /// `GET /api/links/resolve?url=` (since v1.5): what a share, project or request link of this server is for the
    /// caller; `404 not_found` for anything it may not open in place.
    pub async fn resolve_link(&self, link: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("links/resolve")).query(&[("url", link)]))?.send().await?;
        Self::parse(resp).await
    }
    /// `GET /api/security` (since v1.1): paired devices and the recent audit log.
    pub async fn security(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("security")))?.send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/devices/{id}` (since v1.1): revokes another paired device.
    pub async fn revoke_device(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("devices/{id}"))))?.send().await?;
        Self::ok_empty(resp).await
    }
    /// `GET /api/bin` (since v1.1): recordings deleted within the server's Trash hours.
    pub async fn bin(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("bin")))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/{id}/restore` (since v1.1): out of the undo bin.
    pub async fn restore_session(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{id}/restore"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/bin/{id}` (since v1.1): erase now instead of after the server's Trash hours.
    pub async fn erase_from_bin(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("bin/{id}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `GET /api/v1/storage` (since 2.0.0-al): the person's storage, its level and what uses it. None from an older
    /// server (the route is missing), which shows nothing new.
    pub async fn storage_space(&self) -> AppResult<Option<StorageSpace>> {
        let resp = self.authed(self.http.get(self.url("v1/storage")))?.send().await?;
        match Self::parse::<serde_json::Value>(resp).await {
            Ok(body) => Ok(Some(serde_json::from_value(body.get("data").cloned().unwrap_or(body))?)),
            Err(e) if e.is_missing_route() => Ok(None),
            Err(e) => Err(e),
        }
    }

    /// `GET /api/v1/storage/addons` (since 2.0.0-an): the add-ons counting now and the renewals that start later; none
    /// from an older server.
    pub async fn storage_addons(&self) -> AppResult<Option<StorageAddons>> {
        let resp = self.authed(self.http.get(self.url("v1/storage/addons")))?.send().await?;
        match Self::parse::<serde_json::Value>(resp).await {
            Ok(body) => Ok(Some(serde_json::from_value(body.get("data").cloned().unwrap_or(body))?)),
            Err(e) if e.is_missing_route() => Ok(None),
            Err(e) => Err(e),
        }
    }

    /// `POST /api/v1/storage/free-up` (since 2.0.0-al): what each choice frees (`preview`), or frees it.
    pub async fn free_up(&self, request: &FreeUpRequest) -> AppResult<FreeUp> {
        let resp = self.authed(self.http.post(self.url("v1/storage/free-up")))?.json(request).send().await?;
        let body: serde_json::Value = Self::parse(resp).await?;
        Ok(serde_json::from_value(body.get("data").cloned().unwrap_or(body))?)
    }

    /// `POST /api/sessions/{id}/audio/restore` (since 2.0.0-al): the recording's audio back from the Trash. The session
    /// (as in the library) and the new storage; `409 audio_gone` once the Trash let go of it.
    pub async fn restore_audio(&self, id: &str) -> AppResult<(serde_json::Value, Option<StorageSpace>)> {
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{id}/audio/restore"))))?.send().await?;
        let body: serde_json::Value = Self::parse(resp).await?;
        let storage = body.get("storage").cloned().and_then(|s| serde_json::from_value(s).ok());
        Ok((body.get("data").cloned().unwrap_or(serde_json::Value::Null), storage))
    }

    /// `GET /api/storage` (since v1.1): the storage meter and the retention in days.
    pub async fn storage(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("storage")))?.send().await?;
        Self::parse(resp).await
    }
    /// `GET /api/settings/retention/preview?days=&scope=` (2.0.0-am): what that choice would move to Trash at the next run.
    pub async fn retention_preview(&self, days: u32, scope: &str) -> AppResult<crate::net::models::RetentionPreview> {
        let request = self.http.get(self.url("settings/retention/preview")).query(&[("days", days.to_string()), ("scope", scope.to_string())]);
        let resp = self.authed(request)?.send().await?;
        Self::parse(resp).await
    }
    /// `GET /api/activity?limit=` (since v1.1): the activity centre, newest first.
    pub async fn activity(&self, limit: u32) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("activity")).query(&[("limit", limit.to_string())]))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/activity?group=&limit=` (2.0.0-r): only that group's items (`upload_failed`), newest first.
    pub async fn activity_in_group(&self, group: &str, limit: u32) -> AppResult<serde_json::Value> {
        let query = [("group", group.to_string()), ("limit", limit.to_string())];
        let resp = self.authed(self.http.get(self.url("activity")).query(&query))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/activity/groups` (2.0.0-r): the groups that hold an unresolved item, with how many.
    pub async fn activity_groups(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("activity/groups")))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/activity/retry-all` (2.0.0-r): asks every device of the person to retry that group's uploads.
    pub async fn activity_retry_all(&self, group: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url("activity/retry-all")))?.json(&json!({ "group": group })).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/badge` (2.0.0-r): the one Activity number every app shows, `{count, label, tone}`.
    pub async fn badge(&self) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url("badge")))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/activity/read` (since v1.1): those ids, or everything when `None`.
    pub async fn mark_activity_read(&self, ids: Option<&[String]>) -> AppResult<serde_json::Value> {
        let body = ids.map_or_else(|| json!({}), |ids| json!({ "ids": ids }));
        let resp = self.authed(self.http.post(self.url("activity/read")))?.json(&body).send().await?;
        Self::parse(resp).await
    }
    /// `GET /api/sessions/{id}/shares`.
    pub async fn list_shares(&self, session_id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("sessions/{session_id}/shares"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/shares/{id}`.
    pub async fn revoke_share(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("shares/{id}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/vocabulary/keyterms`: "Add to vocabulary" (for the client, or for every recording).
    pub async fn add_keyterm(&self, term: &str, client_id: Option<&str>) -> AppResult<serde_json::Value> {
        let body = json!({ "term": term, "client_id": client_id });
        let resp = self.authed(self.http.post(self.url("vocabulary/keyterms")))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/vocabulary/replacements`: "Always write X as Y" (for the client, or for every recording), as whole
    /// words in any case.
    pub async fn add_replacement(&self, from: &str, to: &str, client_id: Option<&str>) -> AppResult<serde_json::Value> {
        let body = json!({ "from": from, "to": to, "match_case": false, "whole_word": true, "client_id": client_id });
        let resp = self.authed(self.http.post(self.url("vocabulary/replacements")))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/transcripts/{id}/suggestions/{suggestion}` (since v1.4): accepts or dismisses a suggested fix;
    /// returns the transcript. Nothing is decided when the recording shows another version by now: each counts its own.
    pub async fn decide_suggestion(&self, transcript_id: &str, suggestion: u64, accept: bool) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("transcripts/{transcript_id}/suggestions/{suggestion}"))))?.json(&json!({ "accept": accept })).send().await?;
        Self::parse_change(resp, Some(FIX_CLOSED_TEXT)).await
    }

    /// `GET /api/clients/{id}/workspace` (since v1.4): the brief, memory, call notes and files of a client.
    pub async fn client_workspace(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("clients/{id}/workspace"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `PUT /api/clients/{id}/brief` (since v1.4): a person's edit of the brief, never rewritten by itself after.
    pub async fn save_client_brief(&self, id: &str, sections: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.put(self.url(&format!("clients/{id}/brief"))))?.json(&json!({ "sections": sections })).send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/clients/{id}/brief/refresh` (since v1.4): writes the brief again on the server's queue.
    pub async fn refresh_client_brief(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("clients/{id}/brief/refresh"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/clients/{id}/memory` (since v1.4): a memory line; `happened_on` (YYYY-MM-DD) defaults to today.
    pub async fn add_client_memory(&self, id: &str, kind: &str, text: &str, happened_on: Option<&str>) -> AppResult<serde_json::Value> {
        let mut body = json!({ "kind": kind, "text": text });
        if let Some(day) = happened_on {
            body["happened_on"] = json!(day);
        }
        let resp = self.authed(self.http.post(self.url(&format!("clients/{id}/memory"))))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    /// `PATCH /api/clients/{id}/memory/{item}` (since v1.4): new text or pin of a memory line.
    pub async fn update_client_memory(&self, id: &str, item: &str, patch: &serde_json::Value) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.patch(self.url(&format!("clients/{id}/memory/{item}"))))?.json(patch).send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/clients/{id}/memory/{item}` (since v1.4).
    pub async fn delete_client_memory(&self, id: &str, item: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("clients/{id}/memory/{item}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/clients/{id}/files` (since v1.4): a PDF, Word, text or Markdown file of at most 20 MB, sent as
    /// `multipart/form-data`. The server reads its text on its queue.
    pub async fn upload_client_file(&self, id: &str, name: &str, mime: &str, bytes: Vec<u8>) -> AppResult<serde_json::Value> {
        let boundary = format!("echoledger-{}", uuid::Uuid::new_v4().simple());
        let body = multipart_file(&boundary, "file", name, mime, &bytes);
        drop(bytes);
        // 20 MB on a slow line takes longer than the client's usual 120 s.
        let resp = self
            .authed(self.http.post(self.url(&format!("clients/{id}/files"))))?
            .header("Content-Type", format!("multipart/form-data; boundary={boundary}"))
            .timeout(std::time::Duration::from_secs(300))
            .body(body)
            .send()
            .await?;
        Self::parse(resp).await
    }

    /// `POST /api/clients/{id}/files` (since v1.4) with JSON: pasted instructions, kept like a file.
    pub async fn add_client_instructions(&self, id: &str, name: Option<&str>, text: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("clients/{id}/files"))))?.json(&json!({ "text": text, "name": name })).send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/clients/{id}/files/{file}` (since v1.4): the file and its encrypted original.
    pub async fn delete_client_file(&self, id: &str, file: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("clients/{id}/files/{file}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/clients/{id}/ask` (since v1.4): an answer from the client's calls and files, with citations.
    pub async fn ask_client(&self, id: &str, question: &str, language: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.post(self.url(&format!("clients/{id}/ask"))))?.json(&json!({ "question": question, "language": language })).send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/clients/{id}/bundle?notes=` (since v1.4): "Copy for AI"; without `notes` the server takes the last 5.
    pub async fn client_bundle(&self, id: &str, notes: Option<u32>) -> AppResult<serde_json::Value> {
        let mut req = self.http.get(self.url(&format!("clients/{id}/bundle")));
        if let Some(notes) = notes {
            req = req.query(&[("notes", notes.to_string())]);
        }
        let resp = self.authed(req)?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/sessions/{id}/notes` (since v1.4): the call notes; `404 notes_not_found` when none were written.
    pub async fn session_notes(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("sessions/{id}/notes"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `POST /api/sessions/{id}/notes` (since v1.4): writes the call notes again, in `language` when given.
    pub async fn write_session_notes(&self, id: &str, language: Option<&str>) -> AppResult<serde_json::Value> {
        let body = language.map_or_else(|| json!({}), |language| json!({ "language": language }));
        let resp = self.authed(self.http.post(self.url(&format!("sessions/{id}/notes"))))?.json(&body).send().await?;
        Self::parse(resp).await
    }

    pub async fn delete_session(&self, id: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("sessions/{id}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `POST /api/sessions/{id}/screens` (since v1.5): one screen moment as `multipart/form-data`, the WebP `image`
    /// with its moment, size, trigger and SHA-256. The same image again is `200` with the screen the server has.
    pub async fn upload_screen(&self, session_id: &str, screen: &ScreenUpload, image: &[u8]) -> AppResult<ScreenMoment> {
        let boundary = format!("echoledger-{}", uuid::Uuid::new_v4().simple());
        let fields = [
            ("at_ms", screen.at_ms.to_string()),
            ("width", screen.width.to_string()),
            ("height", screen.height.to_string()),
            ("trigger", screen.trigger.clone()),
            ("sha256", screen.sha256.clone()),
        ];
        let mut body = Vec::new();
        for (name, text) in [("ocr_text", &screen.ocr_text), ("app", &screen.app), ("window_title", &screen.window_title)] {
            if let Some(text) = text.as_deref() {
                body.extend(multipart_text(&boundary, name, text));
            }
        }
        body.extend(multipart_form(&boundary, &fields, "image", "screen.webp", "image/webp", image));
        let resp = self
            .authed(self.http.post(self.url(&format!("sessions/{session_id}/screens"))))?
            .header("Content-Type", format!("multipart/form-data; boundary={boundary}"))
            .body(body)
            .send()
            .await?;
        // 201 with the new screen or 200 with the one the server kept already: either way the server holds it.
        Ok(Self::parse::<UploadedScreen>(resp).await?.data)
    }

    /// `GET /api/sessions/{id}/screens` (since v1.5): the recording's screens in time order, with signed image links.
    pub async fn session_screens(&self, id: &str) -> AppResult<serde_json::Value> {
        let resp = self.authed(self.http.get(self.url(&format!("sessions/{id}/screens"))))?.send().await?;
        Self::parse(resp).await
    }

    /// `DELETE /api/sessions/{id}/screens/{screen}` (since v1.5).
    pub async fn delete_screen(&self, session_id: &str, screen: &str) -> AppResult<()> {
        let resp = self.authed(self.http.delete(self.url(&format!("sessions/{session_id}/screens/{screen}"))))?.send().await?;
        Self::ok_empty(resp).await
    }

    /// `GET /api/clients/{id}/screens` (since v1.5): a page of the project's screens, newest recording first.
    pub async fn client_screens(&self, id: &str, include_subfolders: bool, cursor: Option<&str>) -> AppResult<serde_json::Value> {
        let mut query = vec![("include_subfolders", u8::from(include_subfolders).to_string())];
        if let Some(cursor) = cursor.filter(|c| !c.is_empty()) {
            query.push(("cursor", cursor.to_string()));
        }
        let resp = self.authed(self.http.get(self.url(&format!("clients/{id}/screens"))).query(&query))?.send().await?;
        Self::parse(resp).await
    }

    /// `GET /api/sessions/{id}/pack` (since v1.5): the meeting pack (`html` to print, or `zip`) and the name the server
    /// gives it.
    pub async fn meeting_pack(&self, id: &str, format: &str, view: Option<&str>, include_audio: bool) -> AppResult<(Vec<u8>, String)> {
        let mut query = vec![("format", format.to_string()), ("include_audio", u8::from(include_audio).to_string())];
        if let Some(view) = view {
            query.push(("view", view.to_string()));
        }
        // A pack with the audio takes longer than the client's usual 120 s.
        let resp = self.authed(self.http.get(self.url(&format!("sessions/{id}/pack"))).query(&query))?.timeout(std::time::Duration::from_secs(600)).send().await?;
        if !resp.status().is_success() {
            return Err(Self::error(resp).await);
        }
        let disposition = resp.headers().get(reqwest::header::CONTENT_DISPOSITION).and_then(|v| v.to_str().ok()).unwrap_or_default().to_string();
        let bytes = resp.bytes().await?.to_vec();
        Ok((bytes, filename_from_disposition(&disposition).unwrap_or_else(|| format!("meeting-pack.{format}"))))
    }

    /// Export ▸ For AI, with screens (since 2.1, AIX-01, docs/API.md "For AI, with screens"):
    /// `GET /api/transcripts/{id}/export?format=ai_zip|ai_pdf`. A small recording answers with the file; a large one is
    /// made on the server's queue (`202`), asked after every 2 s for up to 15 minutes, then fetched from its signed link.
    pub async fn export_for_ai(&self, id: &str, format: &str) -> AppResult<AiExportReady> {
        self.export_for_ai_paced(id, format, AI_EXPORT_POLL, AI_EXPORT_WAIT).await
    }

    /// [`Self::export_for_ai`] with its own pace (the tests ask quicker).
    pub async fn export_for_ai_paced(&self, id: &str, format: &str, poll: std::time::Duration, max_wait: std::time::Duration) -> AppResult<AiExportReady> {
        if !AI_EXPORT_FORMATS.contains(&format) {
            return Err(AppError::msg("That export format is not available."));
        }
        let fallback = ai_export_fallback_name(format);
        // A package with many screens takes longer than the client's usual 120 s.
        let resp = self
            .authed(self.http.get(self.url(&format!("transcripts/{id}/export"))).query(&[("format", format)]))?
            .timeout(std::time::Duration::from_secs(600))
            .send()
            .await?;
        if !resp.status().is_success() {
            return Err(Self::error(resp).await);
        }
        if resp.status() != reqwest::StatusCode::ACCEPTED {
            let disposition = resp.headers().get(reqwest::header::CONTENT_DISPOSITION).and_then(|v| v.to_str().ok()).unwrap_or_default().to_string();
            let filename = filename_from_disposition(&disposition).unwrap_or(fallback);
            return Ok(AiExportReady { file: AiExportFile::Body(resp), filename });
        }
        let mut export: AiExport = Self::parse(resp).await?;
        let started = std::time::Instant::now();
        loop {
            match ai_export_step(&self.base, &export) {
                AiExportStep::Ready(url) => {
                    let filename = export.filename.filter(|n| !n.trim().is_empty()).unwrap_or(fallback);
                    return Ok(AiExportReady { file: AiExportFile::Link(url), filename });
                }
                AiExportStep::Failed(message) => return Err(AppError::msg(message)),
                AiExportStep::Wait if started.elapsed() >= max_wait => {
                    return Err(AppError::msg("The export for AI is taking too long. Try again in a few minutes."));
                }
                AiExportStep::Wait => {}
            }
            tokio::time::sleep(poll).await;
            export = self.ai_export_status(&export.id).await?;
        }
    }

    /// [`Self::export_for_ai`] and the file saved complete in `dir` under a name of its own: done before the save
    /// dialog opens, so no answer is held open while the person picks a place ([`keep_where_chosen`]).
    pub async fn download_ai_export(&self, id: &str, format: &str, dir: &std::path::Path) -> AppResult<AiExportDownloaded> {
        self.download_ai_export_paced(id, format, dir, AI_EXPORT_POLL, AI_EXPORT_WAIT).await
    }

    /// [`Self::download_ai_export`] with its own pace (the tests ask quicker).
    pub async fn download_ai_export_paced(
        &self,
        id: &str,
        format: &str,
        dir: &std::path::Path,
        poll: std::time::Duration,
        max_wait: std::time::Duration,
    ) -> AppResult<AiExportDownloaded> {
        let ready = self.export_for_ai_paced(id, format, poll, max_wait).await?;
        std::fs::create_dir_all(dir)?;
        let path = dir.join(format!("ai-export-{}.download", uuid::Uuid::new_v4().simple()));
        self.save_ai_export(ready.file, &path).await?;
        Ok(AiExportDownloaded { path, filename: ready.filename })
    }

    /// `GET /api/ai-exports/{id}` (since 2.1): `making`, `ready` (with its link) or `failed`.
    pub async fn ai_export_status(&self, id: &str) -> AppResult<AiExport> {
        let resp = self.authed(self.http.get(self.url(&format!("ai-exports/{id}"))))?.send().await?;
        Self::parse(resp).await
    }

    /// Writes an export for AI into `path`: the answer's body, or the file behind its signed link (no bearer; the link
    /// was checked to be this server's). The file appears only once it is complete.
    pub async fn save_ai_export(&self, file: AiExportFile, path: &std::path::Path) -> AppResult<u64> {
        let resp = match file {
            AiExportFile::Body(resp) => resp,
            AiExportFile::Link(url) => {
                if !crate::account::export_link_ok(&self.base, &url) {
                    return Err(AppError::msg("The server sent an export link of another site."));
                }
                let resp = self.http.get(&url).timeout(std::time::Duration::from_secs(1800)).send().await?;
                if !resp.status().is_success() {
                    return Err(Self::error(resp).await);
                }
                resp
            }
        };
        stream_to_file(resp, path).await
    }

    /// A screen's signed `image_url` or `thumb_url` (no bearer), fetched through the pinned client so the picture never
    /// comes from anywhere but this server. Images only, at most 4 MB.
    pub async fn screen_image(&self, url: &str) -> AppResult<(Vec<u8>, String)> {
        if !same_server(&self.base, url) {
            return Err(AppError::msg("The server sent a screen link of another site."));
        }
        let resp = self.http.get(url).send().await?;
        if !resp.status().is_success() {
            return Err(Self::error(resp).await);
        }
        let mime = resp.headers().get(reqwest::header::CONTENT_TYPE).and_then(|v| v.to_str().ok()).unwrap_or_default().split(';').next().unwrap_or_default().trim().to_ascii_lowercase();
        if !matches!(mime.as_str(), "image/webp" | "image/png" | "image/jpeg") {
            return Err(AppError::msg("The server did not send an image."));
        }
        let bytes = resp.bytes().await?;
        if bytes.len() > 4 * 1024 * 1024 {
            return Err(AppError::msg("The screen is too large to show."));
        }
        Ok((bytes.to_vec(), mime))
    }

    /// Streams a recording's signed `playback_url` (no bearer) into `path`. The file appears only once it is complete,
    /// so a cut-off download leaves nothing half-written behind.
    pub async fn download_audio(&self, url: &str, path: &std::path::Path) -> AppResult<u64> {
        if !(url.starts_with("https://") || super::pinning::is_local_dev(url)) {
            return Err(AppError::msg("The server sent an audio link that is not secure."));
        }
        // A long recording takes longer than the client's usual 120 s.
        let resp = self.http.get(url).timeout(std::time::Duration::from_secs(1800)).send().await?;
        if !resp.status().is_success() {
            return Err(Self::error(resp).await);
        }
        stream_to_file(resp, path).await
    }
}

/// Streams an answer's body into `path` through `<name>.part`, renamed once complete, so a cut-off download leaves
/// nothing half-written behind.
async fn stream_to_file(resp: reqwest::Response, path: &std::path::Path) -> AppResult<u64> {
    use futures_util::StreamExt;
    use std::io::Write;
    let name = path.file_name().map(|n| n.to_string_lossy().into_owned()).unwrap_or_default();
    let part = path.with_file_name(format!("{name}.part"));
    let written = async {
        let mut file = std::fs::File::create(&part)?;
        let mut size = 0u64;
        let mut body = resp.bytes_stream();
        while let Some(chunk) = body.next().await {
            let chunk = chunk?;
            file.write_all(&chunk)?;
            size += chunk.len() as u64;
        }
        file.sync_all()?;
        AppResult::Ok(size)
    }
    .await;
    match written {
        Ok(size) => {
            std::fs::rename(&part, path)?;
            Ok(size)
        }
        Err(e) => {
            let _ = std::fs::remove_file(&part);
            Err(e)
        }
    }
}

/// The formats of Export ▸ For AI, with screens (since 2.1, AIX-01).
pub const AI_EXPORT_FORMATS: [&str; 2] = ["ai_zip", "ai_pdf"];
/// How often a queued export for AI is asked after.
pub const AI_EXPORT_POLL: std::time::Duration = std::time::Duration::from_secs(2);
/// How long the app waits for one before it gives up.
pub const AI_EXPORT_WAIT: std::time::Duration = std::time::Duration::from_secs(15 * 60);

/// An export for AI, ready to be saved: the answer that carries it, or the signed link of one the queue made.
pub enum AiExportFile {
    Body(reqwest::Response),
    Link(String),
}

/// An export for AI and the name the server gives it.
pub struct AiExportReady {
    pub file: AiExportFile,
    pub filename: String,
}

/// An export for AI downloaded complete into a temporary file, and the name the server gives it.
pub struct AiExportDownloaded {
    pub path: std::path::PathBuf,
    pub filename: String,
}

/// Asks where to keep the finished download `downloaded` (`ask`: the save dialog) and moves it there; on cancel it is
/// deleted. Returns where it went. The download is over before `ask` runs, so the dialog never holds a request open.
pub async fn keep_where_chosen<F, Fut>(downloaded: &std::path::Path, ask: F) -> AppResult<Option<std::path::PathBuf>>
where
    F: FnOnce() -> Fut,
    Fut: Future<Output = Option<std::path::PathBuf>>,
{
    let Some(target) = ask().await else {
        let _ = std::fs::remove_file(downloaded);
        return Ok(None);
    };
    let moved = move_file(downloaded, &target);
    if moved.is_err() {
        let _ = std::fs::remove_file(downloaded);
    }
    moved.map(|()| Some(target))
}

/// Moves `from` to `to`: a rename, else (another disk) a copy through `<name>.part`, so `to` appears only complete.
fn move_file(from: &std::path::Path, to: &std::path::Path) -> AppResult<()> {
    if std::fs::rename(from, to).is_ok() {
        return Ok(());
    }
    let name = to.file_name().map(|n| n.to_string_lossy().into_owned()).unwrap_or_default();
    let part = to.with_file_name(format!("{name}.part"));
    let copied = std::fs::copy(from, &part).and_then(|_| std::fs::rename(&part, to));
    if copied.is_err() {
        let _ = std::fs::remove_file(&part);
    }
    copied?;
    std::fs::remove_file(from)?;
    Ok(())
}

/// What a queued export for AI says to do next (pure).
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum AiExportStep {
    /// Still being made: ask again.
    Wait,
    /// Ready at this link of the server.
    Ready(String),
    /// It failed, or its link is not the server's: the sentence to show.
    Failed(String),
}

/// The next step for `export` of the server at `base` (pure). A ready export's link must be an https (or local
/// development) page of the same server, since it is fetched without the token's protection of the API routes.
pub fn ai_export_step(base: &str, export: &AiExport) -> AiExportStep {
    match export.status.as_str() {
        "ready" => match export.url.as_deref().map(str::trim).filter(|u| !u.is_empty()) {
            Some(url) if crate::account::export_link_ok(base, url) => AiExportStep::Ready(url.to_string()),
            Some(_) => AiExportStep::Failed("The server sent an export link of another site.".to_string()),
            None => AiExportStep::Failed("The server said the export is ready but sent no link. Try again.".to_string()),
        },
        "failed" => AiExportStep::Failed(
            export.error.as_deref().map(str::trim).filter(|e| !e.is_empty()).unwrap_or("The export for AI could not be made. Try again.").to_string(),
        ),
        _ => AiExportStep::Wait,
    }
}

/// The name an export for AI is saved under when the server gives none (pure).
pub fn ai_export_fallback_name(format: &str) -> String {
    if format == "ai_pdf" { "transcript (for AI).pdf".to_string() } else { "transcript (for AI).zip".to_string() }
}

/// Runs `call` with the selected client and, when the server answers `404 client_not_found` (the client was
/// deleted in the console), once more without a client (A6.DR7, docs/API.md "Error codes"). Returns the answer
/// and, when the fallback was used, the client id the caller must forget.
pub async fn with_client_fallback<T, F, Fut>(client_id: Option<String>, mut call: F) -> AppResult<(T, Option<String>)>
where
    F: FnMut(Option<String>) -> Fut,
    Fut: Future<Output = AppResult<T>>,
{
    match call(client_id.clone()).await {
        Err(e) if client_id.is_some() && e.code() == Some("client_not_found") => call(None).await.map(|v| (v, client_id)),
        other => other.map(|v| (v, None)),
    }
}

type ClientKey = (String, Vec<String>, String);

/// One HTTP client for the whole app (A6.DR15): rebuilt only when the server URL, the pin set or the token
/// changes, so connections and TLS sessions are reused instead of re-handshaking on every command.
#[derive(Default)]
pub struct ApiClientCache {
    current: Mutex<Option<(ClientKey, ApiClient)>>,
    builds: AtomicUsize,
}

impl ApiClientCache {
    pub fn get(&self, server_url: &str, pins: &[String], token: &str) -> AppResult<ApiClient> {
        let key: ClientKey = (server_url.to_string(), pins.to_vec(), token.to_string());
        let mut current = self.current.lock().unwrap_or_else(|p| p.into_inner());
        if let Some((cached, client)) = current.as_ref()
            && *cached == key
        {
            return Ok(client.clone());
        }
        let client = ApiClient::new(server_url, pins, Some(token.to_string()))?;
        self.builds.fetch_add(1, Ordering::Relaxed);
        *current = Some((key, client.clone()));
        Ok(client)
    }

    /// Drops the cached client (unpairing).
    pub fn clear(&self) {
        *self.current.lock().unwrap_or_else(|p| p.into_inner()) = None;
    }

    /// How many clients were built so far.
    pub fn builds(&self) -> usize {
        self.builds.load(Ordering::Relaxed)
    }
}

/// The file name of a `Content-Disposition` header: the UTF-8 `filename*` when present, else `filename`. Path
/// separators and other characters file systems refuse are removed.
pub fn filename_from_disposition(header: &str) -> Option<String> {
    let mut plain = None;
    let mut extended = None;
    for part in header.split(';').map(str::trim) {
        if let Some(value) = part.strip_prefix("filename*=") {
            let value = value.trim_matches('"');
            let encoded = value.split_once("''").map_or(value, |(_, v)| v);
            extended = Some(percent_decode(encoded));
        } else if let Some(value) = part.strip_prefix("filename=") {
            plain = Some(value.trim_matches('"').to_string());
        }
    }
    let name: String = extended.or(plain)?.chars().filter(|c| !matches!(c, '/' | '\\' | ':' | '*' | '?' | '"' | '<' | '>' | '|') && !c.is_control()).collect();
    let name = name.trim().trim_start_matches('.').to_string();
    (!name.is_empty()).then_some(name)
}

/// A `multipart/form-data` body with one file part (reqwest is built here without its multipart support). Quotes and
/// line breaks are taken out of the file name, so it cannot end the part's header early.
pub fn multipart_file(boundary: &str, field: &str, filename: &str, mime: &str, bytes: &[u8]) -> Vec<u8> {
    let filename: String = filename.chars().filter(|c| !matches!(c, '"' | '\r' | '\n')).collect();
    let head = format!("--{boundary}\r\nContent-Disposition: form-data; name=\"{field}\"; filename=\"{filename}\"\r\nContent-Type: {mime}\r\n\r\n");
    let tail = format!("\r\n--{boundary}--\r\n");
    let mut body = Vec::with_capacity(head.len() + bytes.len() + tail.len());
    body.extend_from_slice(head.as_bytes());
    body.extend_from_slice(bytes);
    body.extend_from_slice(tail.as_bytes());
    body
}

/// One text part of a multipart form that keeps its line breaks (a screen's text, line by line), as `\n`.
pub fn multipart_text(boundary: &str, name: &str, text: &str) -> Vec<u8> {
    let text = text.replace("\r\n", "\n").replace('\r', "\n");
    format!("--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{text}\r\n").into_bytes()
}

/// A `multipart/form-data` body with text `fields` before one file part. Values are numbers, hex and plain words;
/// line breaks are taken out all the same.
pub fn multipart_form(boundary: &str, fields: &[(&str, String)], field: &str, filename: &str, mime: &str, bytes: &[u8]) -> Vec<u8> {
    let mut body = Vec::with_capacity(bytes.len() + 512);
    for (name, value) in fields {
        let value: String = value.chars().filter(|c| !matches!(c, '\r' | '\n')).collect();
        body.extend_from_slice(format!("--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"\r\n\r\n{value}\r\n").as_bytes());
    }
    body.extend_from_slice(&multipart_file(boundary, field, filename, mime, bytes));
    body
}

/// The words of a `voice-words` answer (pure): its `text`, trimmed; nothing when it has none (nothing was heard).
pub fn spoken_words(answer: &serde_json::Value) -> String {
    answer.get("text").and_then(serde_json::Value::as_str).map(str::trim).unwrap_or_default().to_string()
}

/// A refusal of Get ready's routes as the window gets it (pure): its code with the server's numbers (`limit`, `value`,
/// `lowest_plan`, `feature`), the status and the app's sentence (`plain`'s) as its text; a refusal without a code stays
/// `plain`.
pub fn prep_refusal(status: u16, retry_after_secs: Option<u64>, body: &serde_json::Value, plain: AppError) -> AppError {
    let Some(code) = body.get("code").and_then(serde_json::Value::as_str).filter(|c| !c.is_empty()).map(str::to_string) else { return plain };
    let mut detail = serde_json::Map::new();
    detail.insert("text".into(), plain.to_string().into());
    detail.insert("status".into(), status.into());
    for key in ["limit", "value", "lowest_plan", "feature"] {
        if let Some(v) = body.get(key).filter(|v| v.is_string() || v.is_number()) {
            detail.insert(key.into(), v.clone());
        }
    }
    if let Some(secs) = retry_after_secs {
        detail.insert("retry_after".into(), secs.into());
    }
    AppError::Coded { code, detail: serde_json::Value::Object(detail) }
}

/// A `409` of a change to a transcript (pure): with the `transcript` as it is now when the line or the recording's version has
/// changed. `replaced` is what the person reads then; without it the code's own sentence, a typed line's.
pub fn edit_refusal(mut body: serde_json::Value, replaced: Option<&str>) -> AppError {
    let plain = ApiClient::error_of(409, None, &body);
    match plain.code() {
        Some(code @ ("line_changed" | "transcript_replaced")) => {
            let text = replaced.map_or_else(|| plain.to_string(), str::to_string);
            AppError::coded(code, json!({ "text": text, "transcript": body["transcript"].take() }))
        }
        _ => plain,
    }
}

/// Does `url` point at the server `base` (same scheme, host and port)?
pub fn same_server(base: &str, url: &str) -> bool {
    let origin = |u: &str| -> Option<String> {
        let (scheme, rest) = u.trim().split_once("://")?;
        let authority = rest.split(['/', '?', '#']).next()?;
        (!authority.is_empty() && !authority.contains('@')).then(|| format!("{}://{}", scheme.to_ascii_lowercase(), authority.to_ascii_lowercase()))
    };
    matches!((origin(base), origin(url)), (Some(a), Some(b)) if a == b)
}

fn percent_decode(text: &str) -> String {
    let bytes = text.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'%'
            && i + 2 < bytes.len()
            && let Some(byte) = text.get(i + 1..i + 3).and_then(|hex| u8::from_str_radix(hex, 16).ok())
        {
            out.push(byte);
            i += 3;
            continue;
        }
        out.push(bytes[i]);
        i += 1;
    }
    String::from_utf8_lossy(&out).into_owned()
}

/// A teammate's open request in the same workspace (`409 request_pending` with only its plan, stage and owner).
/// `409 plan_change_waiting` in words: the server's sentence, else one made from the plan.
pub fn waiting_text(body: &serde_json::Value) -> String {
    if let Some(message) = body.get("message").and_then(|m| m.as_str()).map(str::trim).filter(|m| !m.is_empty()) {
        return message.to_string();
    }
    match body.get("plan").and_then(|p| p.as_str()).map(str::trim).filter(|p| !p.is_empty()) {
        Some(plan) => format!("A change to {plan} is already set. To change that, write to us."),
        None => "A plan change is already set. To change that, write to us.".to_string(),
    }
}

pub fn teammate_request_text(body: &serde_json::Value) -> String {
    let owner = body.get("owner_name").and_then(|v| v.as_str()).map(str::trim).filter(|v| !v.is_empty());
    let plan = body.get("plan_name").and_then(|v| v.as_str()).map(str::trim).filter(|v| !v.is_empty());
    match (owner, plan) {
        (Some(owner), Some(plan)) => format!("{owner} has already asked to upgrade this workspace to {plan}. We'll let everyone know when it's decided."),
        _ => "You already asked for an upgrade. It is waiting for the EchoLedger team.".to_string(),
    }
}

/// Says this app sends Soniox's key with the connection (`Authorization: Bearer`), never in a message (API 2.0.0-ck,
/// MA-01): from 15 January 2027 Soniox refuses a key sent only in the first message. Listed in `protocols` of both token
/// requests: captions' Soniox grants then carry their key as `api_key`, and Live Translate's key is still given after
/// the server's cutoff.
pub const SONIOX_KEY_ON_CONNECT: &str = "soniox_rt_header";

/// The protocols this app streams in (CA-A9): the server may grant one of them instead of AssemblyAI's. `soniox_rt` (the
/// key in the grant's first message, which the app moves to the connection) stays for a server before API 2.0.0-ck.
pub const STT_PROTOCOLS: [&str; 2] = [SONIOX_KEY_ON_CONNECT, "soniox_rt"];

/// `POST /api/stt/token`'s body (pure): the use, the channels, this computer's id, 16 kHz, the open session and the
/// language when known, the protocols it streams ([`STT_PROTOCOLS`]), and `fallback: "soniox"` when asked. Always
/// `reports_all: true` (API 2.0.0-bx): every grant this app is given gets a usage report, 0 ms for one it never used, and
/// a run a crash cut short is reported once the app starts again (`crate::actions::recover_usage_checkpoints`). Always
/// `changes_engine: true`: it goes to another engine when one is full, and says so in plain words when all are.
pub fn stt_token_body(use_case: &str, channels: &[&str], client_id: Option<&str>, session_id: Option<&str>, language: Option<&str>, fallback: bool, refused: Option<&str>) -> serde_json::Value {
    let mut body = json!({ "use_case": use_case, "channels": channels, "client_id": client_id, "sample_rate": 16000, "protocols": STT_PROTOCOLS, "reports_all": true, "changes_engine": true });
    if let Some(id) = session_id {
        body["session_id"] = json!(id);
    }
    if let Some(language) = language {
        body["language"] = json!(language);
    }
    if fallback {
        body["fallback"] = json!("soniox");
    }
    if let Some(engine) = refused {
        body["refused"] = json!(engine);
    }
    body
}

/// One side of a call, as its translated stream is asked for.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct EarSide {
    /// What this side speaks. None: nobody knows yet, and the engine listens for all of ours.
    pub language: Option<String>,
    /// The person picked that language. Never true of one that was guessed: the engine then loses words in another.
    pub chosen: bool,
    /// What it is translated into: `ar`, `ur` or `en`.
    pub into: String,
    /// What this side was heard to speak, when that is not in `language`. Only the server's switch for one language looks at it
    /// (docs/MADAD_API.md, MX-42); the engine is never asked with it.
    pub speaks: Option<String>,
}

/// An answer that stands under `data`.
#[derive(serde::Deserialize)]
struct Data<T> {
    data: T,
}

/// `POST /api/madad/calls/{session}/ear1`'s body (pure): each side under its name in [`stt_token_body`] (`me`, `client`),
/// the project of the call, 16 kHz, and `reports_all: true` as there.
pub fn call_ear_body(sides: &[(&str, EarSide)], file_id: Option<&str>) -> serde_json::Value {
    let mut body = json!({ "sides": {}, "sample_rate": 16000, "reports_all": true });
    for (name, side) in sides {
        body["sides"][*name] = json!({ "language": side.language, "into": side.into });
        if side.chosen && side.language.is_some() {
            body["sides"][*name]["chosen"] = json!(true);
        }
        // Only when there is one: a server from before it refuses a name it does not know.
        if let Some(speaks) = &side.speaks {
            body["sides"][*name]["speaks"] = json!(speaks);
        }
    }
    if let Some(id) = file_id {
        body["file_id"] = json!(id);
    }
    body
}

/// `POST /api/live-translate/token`'s body (pure): Game or Watch, the language to write in, the languages people speak,
/// `reports_all: true` (API 2.0.0-bx): every key gets a usage report (`crate::translate`), as captions' grants do, and
/// [`SONIOX_KEY_ON_CONNECT`] (API 2.0.0-ck): the key goes with the connection.
pub fn live_translate_token_body(mode: &str, target_language: &str, language_hints: &[String]) -> serde_json::Value {
    json!({ "mode": mode, "target_language": target_language, "language_hints": language_hints, "reports_all": true, "protocols": [SONIOX_KEY_ON_CONNECT] })
}
