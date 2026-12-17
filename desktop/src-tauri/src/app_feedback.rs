//! Send feedback (Settings › Help): an idea, a problem or anything else about the app, written by the person and sent
//! as `POST /api/v1/feedback` with the same sign-in as the other v1 calls; the server answers `201 {"id": …}`. Only the
//! message, its kind and this app's version go: nothing about recordings, and nothing of it is logged.
//!
//! The support contact (`GET /api/config` `support`): the WhatsApp number to show and its `wa.me` link, kept only when
//! the link is a WhatsApp page on https, so the window never opens anything else from it.

use serde::{Deserialize, Serialize};
use serde_json::json;

use crate::error::{AppError, AppResult};
use crate::words::tr;

/// What the feedback is about.
pub const KINDS: [&str; 3] = ["idea", "problem", "other"];
/// The longest message, in characters.
pub const MESSAGE_MAX: usize = 2000;

/// The body of `POST /api/v1/feedback`.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct AppFeedback {
    pub message: String,
    pub kind: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub app_version: Option<String>,
}

/// The feedback as it is sent, or why it can't be: a known kind, and a message of 1 to 2 000 characters once trimmed
/// (counted in letters, never bytes).
pub fn feedback(message: &str, kind: &str, app_version: Option<&str>) -> AppResult<AppFeedback> {
    let kind = kind.trim();
    if !KINDS.contains(&kind) {
        return Err(AppError::msg(tr("Choose Idea, Problem or Other.")));
    }
    let message = message.trim();
    if message.is_empty() {
        return Err(AppError::msg(tr("Write a few words first.")));
    }
    if message.chars().count() > MESSAGE_MAX {
        return Err(AppError::msg(tr("Feedback can have up to 2,000 characters.")));
    }
    let app_version = app_version.map(str::trim).filter(|v| !v.is_empty()).map(str::to_string);
    Ok(AppFeedback { message: message.to_string(), kind: kind.to_string(), app_version })
}

/// What the window acts on when feedback isn't sent: `429` is `too_many_attempts` with the seconds to wait, no
/// connection is `offline` (the window keeps the text for another try); anything else as it is.
pub fn refusal(e: AppError) -> AppError {
    match e {
        AppError::Server { status: 429, retry_after_secs, .. } => AppError::coded(
            "too_many_attempts",
            json!({ "text": tr("You've sent a lot of feedback. Try again in a few minutes."), "retry_after": retry_after_secs }),
        ),
        AppError::Network(_) => AppError::coded("offline", json!({ "text": tr("You're offline. Your feedback wasn't sent.") })),
        other => other,
    }
}

/// `config.support` as sent (since the free meter): either part may be missing or null.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct SupportConfig {
    #[serde(default)]
    pub whatsapp: Option<String>,
    #[serde(default)]
    pub whatsapp_url: Option<String>,
}

/// What the window shows: the number, and its link (only a WhatsApp page on https).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct SupportContact {
    pub whatsapp: Option<String>,
    pub whatsapp_url: Option<String>,
}

/// The WhatsApp hosts a support link may point at.
const WHATSAPP_HOSTS: [&str; 3] = ["wa.me", "api.whatsapp.com", "whatsapp.com"];

/// `url` when it is a WhatsApp page on https with no sign-in in it; none otherwise.
pub fn whatsapp_link(url: &str) -> Option<String> {
    let url = url.trim();
    if url.is_empty() || url.len() > 512 {
        return None;
    }
    let parsed = reqwest::Url::parse(url).ok()?;
    let host = parsed.host_str()?.to_ascii_lowercase();
    let whatsapp = WHATSAPP_HOSTS.iter().any(|h| host == *h || host == format!("www.{h}"));
    (parsed.scheme() == "https" && whatsapp && parsed.username().is_empty() && parsed.password().is_none()).then(|| parsed.to_string())
}

/// The contact from the config: the link only when it is WhatsApp's, the number trimmed (none when blank); a contact
/// with neither is none, so Help hides WhatsApp support.
pub fn contact(support: Option<&SupportConfig>) -> Option<SupportContact> {
    let support = support?;
    let whatsapp_url = support.whatsapp_url.as_deref().and_then(whatsapp_link);
    let whatsapp = support.whatsapp.as_deref().map(str::trim).filter(|n| !n.is_empty() && n.chars().count() <= 40).map(str::to_string);
    whatsapp_url.map(|url| SupportContact { whatsapp, whatsapp_url: Some(url) })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_body_is_the_message_its_kind_and_the_app_version_and_nothing_else() {
        let f = feedback("  Please add a dark pill.  ", "idea", Some("2.4.0")).unwrap();
        assert_eq!(serde_json::to_value(&f).unwrap(), json!({"message": "Please add a dark pill.", "kind": "idea", "app_version": "2.4.0"}));
        let f = feedback("Upload stuck at 90%", " problem ", None).unwrap();
        assert_eq!(serde_json::to_value(&f).unwrap(), json!({"message": "Upload stuck at 90%", "kind": "problem"}), "no version is left out");
        assert!(feedback("hi", "other", Some("  ")).unwrap().app_version.is_none());
    }

    #[test]
    fn only_the_three_kinds_and_a_message_of_1_to_2000_letters_go() {
        for kind in KINDS {
            assert!(feedback("ok", kind, None).is_ok(), "{kind}");
        }
        assert!(feedback("ok", "bug", None).is_err());
        assert!(feedback("ok", "", None).is_err());
        assert!(feedback("   ", "idea", None).is_err());
        let urdu = "ج".repeat(MESSAGE_MAX);
        assert_eq!(feedback(&urdu, "idea", None).unwrap().message.chars().count(), MESSAGE_MAX, "counted in letters, not bytes");
        assert!(feedback(&"x".repeat(MESSAGE_MAX + 1), "idea", None).is_err());
    }

    #[test]
    fn too_many_and_offline_come_back_coded_for_the_window() {
        let busy = refusal(AppError::Server { status: 429, message: "Too many attempts.".into(), code: Some("too_many_attempts".into()), retry_after_secs: Some(120) });
        assert_eq!(busy.code(), Some("too_many_attempts"));
        let sent = serde_json::to_value(&busy).unwrap();
        assert_eq!(sent["retry_after"], 120);
        assert!(!sent["message"].as_str().unwrap().contains("sign-in"), "never the sign-in lock's words");
        assert_eq!(refusal(AppError::Network("timed out".into())).code(), Some("offline"));
        let other = refusal(AppError::Server { status: 422, message: "The message field is required.".into(), code: Some("validation_failed".into()), retry_after_secs: None });
        assert_eq!(other.code(), Some("validation_failed"));
    }

    #[test]
    fn the_support_link_is_kept_only_when_it_is_whatsapps_on_https() {
        let support = |n: Option<&str>, u: Option<&str>| SupportConfig { whatsapp: n.map(str::to_string), whatsapp_url: u.map(str::to_string) };
        assert_eq!(
            contact(Some(&support(Some(" +92 310 1111571 "), Some("https://wa.me/923101111571")))),
            Some(SupportContact { whatsapp: Some("+92 310 1111571".into()), whatsapp_url: Some("https://wa.me/923101111571".into()) })
        );
        assert!(contact(Some(&support(Some("+92 310 1111571"), Some("https://api.whatsapp.com/send?phone=923101111571")))).is_some());
        assert_eq!(contact(Some(&support(Some("+92 310 1111571"), None))), None, "no link: nothing to open");
        assert_eq!(contact(Some(&support(None, Some("http://wa.me/923101111571")))), None, "only https");
        assert_eq!(contact(Some(&support(None, Some("https://wa.me.example.com/1")))), None);
        assert_eq!(contact(Some(&support(None, Some("https://user:pw@wa.me/1")))), None);
        assert_eq!(contact(Some(&support(None, Some("javascript:alert(1)")))), None);
        assert_eq!(contact(None), None, "an older server");
        assert_eq!(contact(Some(&support(Some("  "), Some("https://wa.me/923101111571")))).unwrap().whatsapp, None);
    }

    #[test]
    fn the_config_reads_support_and_an_older_or_odd_one_still_reads() {
        let config = |extra: serde_json::Value| {
            let mut base = json!({
                "device": {"id": "d", "name": "Mac", "platform": "macos", "source_device": "desktop"},
                "server_time": "2026-12-18T09:00:00+00:00", "retention_days": 30,
                "upload": {"chunk_size_bytes": 5242880, "max_recording_bytes": 2147483648u64}
            });
            base.as_object_mut().unwrap().extend(extra.as_object().unwrap().clone());
            serde_json::from_value::<crate::net::models::ServerConfig>(base).unwrap()
        };
        let c = config(json!({"support": {"whatsapp": "+92 310 1111571", "whatsapp_url": "https://wa.me/923101111571"}}));
        assert_eq!(contact(c.support.as_ref()).unwrap().whatsapp_url.as_deref(), Some("https://wa.me/923101111571"));
        assert_eq!(contact(config(json!({"support": {"whatsapp": null, "whatsapp_url": null}})).support.as_ref()), None);
        assert_eq!(config(json!({})).support, None, "an older server");
        assert_eq!(config(json!({"support": "yes"})).support, None, "an odd one never breaks the config");
    }
}
