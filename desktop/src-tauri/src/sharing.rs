//! Sharing (docs/API.md "Share links", "Sending to a teammate", "Request links", since v1.5): what the UI asks for is
//! checked here and turned into the documented request bodies, so nothing half-valid reaches the server.

use serde::Deserialize;
use serde_json::{Value, json};

use crate::error::{AppError, AppResult};

/// Who may open a share link: anyone with it, anyone with it and the password, or only the people named.
pub const AUDIENCES: [&str; 3] = ["public", "password", "people"];
/// The most emails one link or one send may name.
pub const MAX_PEOPLE: usize = 20;
/// The longest note sent with a recording or a project.
pub const MAX_NOTE_CHARS: usize = 500;
/// The longest title of a request link.
pub const MAX_REQUEST_TITLE_CHARS: usize = 200;
/// What one request link may take at most: files per link and megabytes per file (the server may allow less).
pub const MAX_REQUEST_FILES: u32 = 100;
pub const MAX_REQUEST_MB: u32 = 2048;
/// What a request link's message page may be set to (2.0.0-cc): characters per message and minutes per voice note.
pub const REQUEST_MESSAGE_CHARS: std::ops::RangeInclusive<u32> = 1000..=50_000;
pub const REQUEST_VOICE_MINUTES: std::ops::RangeInclusive<u32> = 1..=60;

/// A share link as the share dialog asks for it (camelCase from the UI). `expires_at` is an RFC 3339 time, none = no
/// expiry; `view` is a Show as view the page opens in.
#[derive(Clone, Debug, Default, PartialEq, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct ShareOptions {
    pub audience: String,
    pub password: Option<String>,
    pub people: Vec<String>,
    pub allow_download: bool,
    pub expires_at: Option<String>,
    pub view: Option<String>,
}

/// A request link as the Request files sheet asks for it; `client_id` none = the Inbox.
#[derive(Clone, Debug, Default, PartialEq, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct RequestLinkOptions {
    pub title: String,
    pub client_id: Option<String>,
    pub expires_at: Option<String>,
    pub max_files: Option<u32>,
    pub max_mb: Option<u32>,
    /// The message page's settings (2.0.0-cc, see [`RequestLinkSettings`]); none = the server's default.
    pub message_max_chars: Option<u32>,
    pub voice_note_max_minutes: Option<u32>,
    pub name_required: Option<bool>,
    pub email_required: Option<bool>,
}

/// What a request link's message page asks of the sender (2.0.0-cc, behind the `request_messages` flag). A setting
/// left out is the server's default when the link is made, and stays as it is when the link is changed.
#[derive(Clone, Debug, Default, PartialEq, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct RequestLinkSettings {
    pub message_max_chars: Option<u32>,
    pub voice_note_max_minutes: Option<u32>,
    pub name_required: Option<bool>,
    pub email_required: Option<bool>,
}

impl RequestLinkSettings {
    /// Adds the settings given to a request body, each one checked against the documented range.
    fn add_to(&self, body: &mut Value) -> AppResult<()> {
        if let Some(chars) = self.message_max_chars {
            if !REQUEST_MESSAGE_CHARS.contains(&chars) {
                return Err(AppError::msg(format!("Allow between {} and {} characters in a message.", REQUEST_MESSAGE_CHARS.start(), REQUEST_MESSAGE_CHARS.end())));
            }
            body["message_max_chars"] = json!(chars);
        }
        if let Some(minutes) = self.voice_note_max_minutes {
            if !REQUEST_VOICE_MINUTES.contains(&minutes) {
                return Err(AppError::msg(format!("Allow voice notes between {} and {} minutes long.", REQUEST_VOICE_MINUTES.start(), REQUEST_VOICE_MINUTES.end())));
            }
            body["voice_note_max_minutes"] = json!(minutes);
        }
        if let Some(name) = self.name_required {
            body["name_required"] = json!(name);
        }
        if let Some(email) = self.email_required {
            body["email_required"] = json!(email);
        }
        Ok(())
    }

    /// The body of `PATCH /api/request-links/{id}`: only the settings that change, at least one.
    pub fn change_body(&self) -> AppResult<Value> {
        let mut body = json!({});
        self.add_to(&mut body)?;
        if body.as_object().is_none_or(|keys| keys.is_empty()) {
            return Err(AppError::msg("Nothing to change on this request link."));
        }
        Ok(body)
    }
}

/// Whether an id from the window can go in a URL path: the server's ids are letters, digits, `-` and `_`.
fn server_id<'a>(id: &'a str, refusal: &str) -> AppResult<&'a str> {
    let ok = (1..=64).contains(&id.len()) && id.chars().all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_');
    if ok { Ok(id) } else { Err(AppError::msg(refusal)) }
}

/// A request link's id from the window, safe in a URL path.
pub fn request_link_id(id: &str) -> AppResult<&str> {
    server_id(id, "That request link is not one of yours.")
}

/// A submission's id (or one of its parts') from the window, safe in a URL path.
pub fn submission_id(id: &str) -> AppResult<&str> {
    server_id(id, "That message is not one of yours.")
}

/// The query of `GET /api/request-submissions` (2.0.0-cc): a project's submissions, `none` (the Library's Submissions,
/// no project) or all of them; one link's; the next page. Each value is checked before it is sent.
pub fn submissions_query(client_id: Option<&str>, request_link_id: Option<&str>, cursor: Option<&str>) -> AppResult<Vec<(&'static str, String)>> {
    let mut query = Vec::new();
    if let Some(client) = client_id.map(str::trim).filter(|c| !c.is_empty()) {
        let client = if client == "none" { client } else { server_id(client, "That project is not one of yours.")? };
        query.push(("client_id", client.to_string()));
    }
    if let Some(link) = request_link_id.map(str::trim).filter(|l| !l.is_empty()) {
        query.push(("request_link_id", self::request_link_id(link)?.to_string()));
    }
    if let Some(cursor) = cursor.filter(|c| !c.is_empty()) {
        if cursor.len() > 512 || cursor.chars().any(|c| c.is_control() || c.is_whitespace()) {
            return Err(AppError::msg("Start the list again."));
        }
        query.push(("cursor", cursor.to_string()));
    }
    Ok(query)
}

/// The body of `POST /api/request-submissions/{id}/move`: into a project (none: back to the submission, or the Inbox
/// for a recording), the whole submission, or only the parts named (at most 100).
pub fn submission_move_body(client_id: Option<&str>, part_ids: &[String]) -> AppResult<Value> {
    let client = match client_id.map(str::trim).filter(|c| !c.is_empty()) {
        Some(client) => Some(server_id(client, "That project is not one of yours.")?),
        None => None,
    };
    if part_ids.len() > 100 {
        return Err(AppError::msg("Move at most 100 parts at once."));
    }
    let mut body = json!({ "client_id": client });
    if !part_ids.is_empty() {
        let parts = part_ids.iter().map(|p| submission_id(p).map(str::to_string)).collect::<AppResult<Vec<_>>>()?;
        body["part_ids"] = json!(parts);
    }
    Ok(body)
}

/// A link in a request message the app may open outside (2.0.0-cc): http and https with a host, or mailto; never one
/// with a user name or password before its host ("https://bank.example@evil.example"), a control character or more
/// than 2,048 characters. The page shows the message from the server's cleaned HTML and asks the same; this is the
/// core's own check, so nothing else the window sends is opened.
pub fn message_link(url: &str) -> AppResult<reqwest::Url> {
    let refuse = || AppError::msg("That link can't be opened from a message.");
    let text = url.trim();
    if text.is_empty() || text.len() > 2048 || text.chars().any(char::is_control) {
        return Err(refuse());
    }
    let parsed = reqwest::Url::parse(text).map_err(|_| refuse())?;
    let ok = match parsed.scheme() {
        "http" | "https" => parsed.host_str().is_some_and(|h| !h.is_empty()) && parsed.username().is_empty() && parsed.password().is_none(),
        "mailto" => !parsed.path().is_empty(),
        _ => false,
    };
    if ok { Ok(parsed) } else { Err(refuse()) }
}

/// The name Download all offers for a submission's ZIP, as the server names it: the sender's name (or "Submission")
/// and the day it came, `.zip`. The name is a stranger's words: no character a file system refuses, no control or
/// direction character (so "invoice\u{202E}piz.exe" can't pass for something else), at most 100 characters.
pub fn submission_zip_name(submission: &Value) -> String {
    const DIRECTION: [char; 12] = ['\u{200E}', '\u{200F}', '\u{061C}', '\u{202A}', '\u{202B}', '\u{202C}', '\u{202D}', '\u{202E}', '\u{2066}', '\u{2067}', '\u{2068}', '\u{2069}'];
    let sender = submission.pointer("/sender/name").and_then(Value::as_str).unwrap_or_default();
    let plain: String = sender.chars().filter(|c| !DIRECTION.contains(c)).collect();
    let name: String = crate::files::safe_file_name(&plain, "Submission").chars().take(100).collect();
    // The cut can end on dots and spaces again: they go too, in any mix.
    let name = crate::files::trim_name_ends(&name).to_string();
    let name = if name.is_empty() { "Submission".to_string() } else { name };
    let day = submission.get("created_at").and_then(Value::as_str).and_then(|t| t.get(..10)).filter(|d| d.len() == 10 && d.chars().all(|c| c.is_ascii_digit() || c == '-'));
    match day {
        Some(day) => format!("{name} {day}.zip"),
        None => format!("{name}.zip"),
    }
}

/// An email address as typed, trimmed, when it looks like one (one `@`, a dotted domain, no spaces).
pub fn clean_email(text: &str) -> Option<String> {
    let email = text.trim().trim_matches(|c| c == '<' || c == '>').trim();
    let (local, domain) = email.split_once('@')?;
    let ok = email.chars().count() <= 254
        && !local.is_empty()
        && domain.len() >= 3
        && domain.contains('.')
        && !domain.starts_with('.')
        && !domain.ends_with('.')
        && !domain.contains('@')
        && !email.chars().any(|c| c.is_whitespace() || c.is_control() || c == ',' || c == ';');
    ok.then(|| email.to_string())
}

/// The emails of a share or a send: each one checked, duplicates (ignoring capitals) dropped, at most [`MAX_PEOPLE`].
pub fn clean_people(people: &[String]) -> AppResult<Vec<String>> {
    let mut out: Vec<String> = Vec::new();
    for raw in people.iter().map(|p| p.trim()).filter(|p| !p.is_empty()) {
        let email = clean_email(raw).ok_or_else(|| AppError::msg(format!("“{raw}” is not an email address.")))?;
        if !out.iter().any(|known| known.eq_ignore_ascii_case(&email)) {
            out.push(email);
        }
    }
    if out.is_empty() {
        return Err(AppError::msg("Add the email of at least one person."));
    }
    if out.len() > MAX_PEOPLE {
        return Err(AppError::msg(format!("Name {MAX_PEOPLE} people at most.")));
    }
    Ok(out)
}

/// An expiry time the UI chose: a valid RFC 3339 time that is still ahead of `now`.
fn check_expiry(expires_at: Option<&str>, now: chrono::DateTime<chrono::Utc>) -> AppResult<Option<String>> {
    let Some(text) = expires_at.map(str::trim).filter(|t| !t.is_empty()) else { return Ok(None) };
    let at = chrono::DateTime::parse_from_rfc3339(text).map_err(|_| AppError::msg("Pick when the link stops working."))?;
    if at.with_timezone(&chrono::Utc) <= now {
        return Err(AppError::msg("Pick a time in the future for the link to stop working."));
    }
    Ok(Some(text.to_string()))
}

impl ShareOptions {
    /// The body of `POST /api/sessions/{id}/shares` or `POST /api/clients/{id}/shares` (v1.5 fields only; keys that do
    /// not apply to the audience are left out).
    pub fn body(&self, now: chrono::DateTime<chrono::Utc>) -> AppResult<Value> {
        let audience = self.audience.trim();
        if !AUDIENCES.contains(&audience) {
            return Err(AppError::msg("Choose who can open the link."));
        }
        let mut body = json!({ "audience": audience, "allow_download": self.allow_download });
        match audience {
            "password" => {
                let password = self.password.as_deref().unwrap_or_default();
                if !(6..=100).contains(&password.chars().count()) {
                    return Err(AppError::msg("The password needs 6 to 100 characters."));
                }
                body["password"] = json!(password);
            }
            "people" => body["people"] = json!(clean_people(&self.people)?),
            _ => {}
        }
        if let Some(at) = check_expiry(self.expires_at.as_deref(), now)? {
            body["expires_at"] = json!(at);
        }
        if let Some(view) = self.view.as_deref().filter(|v| !v.is_empty()) {
            if !crate::commands::EXPORT_VIEWS.contains(&view) {
                return Err(AppError::msg("That view cannot be shared."));
            }
            body["view"] = json!(view);
        }
        Ok(body)
    }
}

impl RequestLinkOptions {
    /// The body of `POST /api/request-links`.
    pub fn body(&self, now: chrono::DateTime<chrono::Utc>) -> AppResult<Value> {
        let title = self.title.trim();
        if title.is_empty() {
            return Err(AppError::msg("Give the request a title, so people know what to send."));
        }
        if title.chars().count() > MAX_REQUEST_TITLE_CHARS {
            return Err(AppError::msg(format!("Keep the title under {MAX_REQUEST_TITLE_CHARS} characters.")));
        }
        if self.max_files.is_some_and(|n| !(1..=MAX_REQUEST_FILES).contains(&n)) {
            return Err(AppError::msg(format!("Allow between 1 and {MAX_REQUEST_FILES} files.")));
        }
        if self.max_mb.is_some_and(|n| !(1..=MAX_REQUEST_MB).contains(&n)) {
            return Err(AppError::msg(format!("Allow between 1 and {MAX_REQUEST_MB} MB per file.")));
        }
        let client_id = self.client_id.as_deref().map(str::trim).filter(|c| !c.is_empty());
        let mut body = json!({
            "title": title,
            "client_id": client_id,
            "expires_at": check_expiry(self.expires_at.as_deref(), now)?,
            "max_files": self.max_files,
            "max_mb": self.max_mb,
        });
        let settings = RequestLinkSettings {
            message_max_chars: self.message_max_chars,
            voice_note_max_minutes: self.voice_note_max_minutes,
            name_required: self.name_required,
            email_required: self.email_required,
        };
        settings.add_to(&mut body)?;
        Ok(body)
    }
}

/// Whether a link the server made is as closed as the one asked for. A server that did not understand the audience
/// would have made a link anyone can open; such a link is revoked at once instead of handed out.
pub fn link_as_asked(options: &ShareOptions, link: &Value) -> bool {
    match options.audience.trim() {
        "people" => link["audience"].as_str() == Some("people"),
        "password" => link["has_password"].as_bool() == Some(true) || link["audience"].as_str() == Some("password"),
        _ => true,
    }
}

/// What the app says when the server made a more open link than the one asked for (and the app revoked it).
pub const LINK_NOT_AS_ASKED: &str = "This server could not make a link only the people you chose can open, so no link was made. Ask the person who runs it to update.";

/// The body of `POST /api/sessions/{id}/send` or `POST /api/clients/{id}/send`: 1-20 emails and an optional note.
pub fn send_body(to: &[String], note: Option<&str>) -> AppResult<Value> {
    let to = clean_people(to)?;
    let note = note.map(str::trim).filter(|n| !n.is_empty());
    if note.is_some_and(|n| n.chars().count() > MAX_NOTE_CHARS) {
        return Err(AppError::msg(format!("Keep the note under {MAX_NOTE_CHARS} characters.")));
    }
    Ok(json!({ "to": to, "note": note }))
}

/// `404 recipient_not_found` in plain words: which address has no account when that is known (one address was sent,
/// or the server's message names one of them).
pub fn recipient_text(to: &[String], server_message: &str) -> String {
    let message = server_message.to_lowercase();
    let named = match to {
        [only] => Some(only.as_str()),
        _ => to.iter().map(String::as_str).find(|email| message.contains(&email.to_lowercase())),
    };
    match named {
        Some(email) => format!("There is no account for {email} on this server, so nothing was sent. Check the address."),
        None => crate::error::code_text("recipient_not_found").unwrap_or_default().to_string(),
    }
}

/// What a share or a send is for: a recording (`sessions/…`) or a project (`clients/…`).
pub fn target_path(kind: &str) -> AppResult<&'static str> {
    match kind {
        "session" => Ok("sessions"),
        "project" => Ok("clients"),
        _ => Err(AppError::msg("Share a recording or a project.")),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn now() -> chrono::DateTime<chrono::Utc> {
        chrono::DateTime::parse_from_rfc3339("2026-11-04T10:00:00Z").unwrap().with_timezone(&chrono::Utc)
    }

    fn options(audience: &str) -> ShareOptions {
        ShareOptions { audience: audience.into(), ..ShareOptions::default() }
    }

    #[test]
    fn a_public_link_sends_only_the_audience_and_downloads() {
        assert_eq!(options("public").body(now()).unwrap(), json!({"audience": "public", "allow_download": false}));
        let with_all = ShareOptions { allow_download: true, expires_at: Some("2026-11-11T10:00:00+00:00".into()), view: Some("roman".into()), ..options("public") };
        assert_eq!(with_all.body(now()).unwrap(), json!({"audience": "public", "allow_download": true, "expires_at": "2026-11-11T10:00:00+00:00", "view": "roman"}));
    }

    #[test]
    fn a_password_link_needs_six_to_a_hundred_characters() {
        let short = ShareOptions { password: Some("12345".into()), ..options("password") };
        assert!(short.body(now()).unwrap_err().to_string().contains("6 to 100"));
        let ok = ShareOptions { password: Some("sesame-42".into()), people: vec!["ana@example.com".into()], ..options("password") };
        assert_eq!(ok.body(now()).unwrap(), json!({"audience": "password", "allow_download": false, "password": "sesame-42"}), "people are left out");
    }

    #[test]
    fn a_people_link_names_cleaned_unique_emails() {
        let people = ShareOptions { people: vec![" ana@example.com ".into(), "ANA@example.com".into(), "bo@x.org".into(), "".into()], password: Some("ignored".into()), ..options("people") };
        assert_eq!(people.body(now()).unwrap(), json!({"audience": "people", "allow_download": false, "people": ["ana@example.com", "bo@x.org"]}));
        assert!(options("people").body(now()).unwrap_err().to_string().contains("at least one"));
        let bad = ShareOptions { people: vec!["ana at example".into()], ..options("people") };
        assert_eq!(bad.body(now()).unwrap_err().to_string(), "“ana at example” is not an email address.");
        let many = ShareOptions { people: (0..21).map(|i| format!("p{i}@example.com")).collect(), ..options("people") };
        assert!(many.body(now()).unwrap_err().to_string().contains("20 people"));
    }

    #[test]
    fn an_unknown_audience_a_past_expiry_or_an_unknown_view_is_refused() {
        assert!(options("everyone").body(now()).is_err());
        let past = ShareOptions { expires_at: Some("2026-11-04T09:59:00Z".into()), ..options("public") };
        assert!(past.body(now()).unwrap_err().to_string().contains("future"));
        let garbage = ShareOptions { expires_at: Some("next week".into()), ..options("public") };
        assert!(garbage.body(now()).is_err());
        let view = ShareOptions { view: Some("klingon".into()), ..options("public") };
        assert!(view.body(now()).is_err());
    }

    #[test]
    fn emails_are_checked_loosely_but_never_let_a_list_through() {
        assert_eq!(clean_email("<ana@example.com>").as_deref(), Some("ana@example.com"));
        for bad in ["ana", "@example.com", "ana@", "ana@localhost", "a b@x.org", "ana@x.org, bo@y.org", "ana@.org"] {
            assert_eq!(clean_email(bad), None, "{bad}");
        }
    }

    #[test]
    fn a_request_link_needs_a_title_and_sensible_limits() {
        let body = RequestLinkOptions { title: " Send me your voice notes ".into(), client_id: Some("".into()), max_files: Some(20), max_mb: Some(100), ..RequestLinkOptions::default() }.body(now()).unwrap();
        assert_eq!(body, json!({"title": "Send me your voice notes", "client_id": null, "expires_at": null, "max_files": 20, "max_mb": 100}));
        let project = RequestLinkOptions { title: "Files".into(), client_id: Some("01JB".into()), expires_at: Some("2026-12-01T00:00:00+05:00".into()), ..RequestLinkOptions::default() }.body(now()).unwrap();
        assert_eq!(project["client_id"], "01JB");
        assert_eq!(project["expires_at"], "2026-12-01T00:00:00+05:00");
        assert!(RequestLinkOptions::default().body(now()).is_err());
        assert!(RequestLinkOptions { title: "x".into(), max_files: Some(0), ..RequestLinkOptions::default() }.body(now()).is_err());
        assert!(RequestLinkOptions { title: "x".into(), max_mb: Some(4096), ..RequestLinkOptions::default() }.body(now()).is_err());
    }

    #[test]
    fn a_request_link_s_message_settings_go_in_only_when_given_and_in_range() {
        let options: RequestLinkOptions = serde_json::from_value(json!({"title": "Notes", "maxFiles": 5, "messageMaxChars": 30000, "voiceNoteMaxMinutes": 10, "nameRequired": true, "emailRequired": false})).unwrap();
        assert_eq!(
            options.body(now()).unwrap(),
            json!({"title": "Notes", "client_id": null, "expires_at": null, "max_files": 5, "max_mb": null, "message_max_chars": 30000, "voice_note_max_minutes": 10, "name_required": true, "email_required": false})
        );
        let plain = RequestLinkOptions { title: "Notes".into(), ..RequestLinkOptions::default() }.body(now()).unwrap();
        assert!(plain.get("message_max_chars").is_none() && plain.get("name_required").is_none());
        for (chars, minutes) in [(Some(999), None), (Some(50_001), None), (None, Some(0)), (None, Some(61))] {
            let settings = RequestLinkSettings { message_max_chars: chars, voice_note_max_minutes: minutes, ..RequestLinkSettings::default() };
            let options = RequestLinkOptions { title: "x".into(), message_max_chars: chars, voice_note_max_minutes: minutes, ..RequestLinkOptions::default() };
            assert!(options.body(now()).is_err(), "{settings:?}");
            assert!(settings.change_body().is_err(), "{settings:?}");
        }
        for (chars, minutes) in [(1000, 1), (50_000, 60)] {
            let settings = RequestLinkSettings { message_max_chars: Some(chars), voice_note_max_minutes: Some(minutes), ..RequestLinkSettings::default() };
            assert_eq!(settings.change_body().unwrap(), json!({"message_max_chars": chars, "voice_note_max_minutes": minutes}));
        }
    }

    #[test]
    fn a_submissions_list_asks_for_a_project_none_or_all_and_checks_each_value() {
        assert_eq!(submissions_query(None, None, None).unwrap(), vec![]);
        assert_eq!(submissions_query(Some("none"), None, None).unwrap(), vec![("client_id", "none".to_string())]);
        assert_eq!(
            submissions_query(Some("01JBACME"), Some("01JARQ"), Some("eyJpZCI6IjEifQ==")).unwrap(),
            vec![("client_id", "01JBACME".to_string()), ("request_link_id", "01JARQ".to_string()), ("cursor", "eyJpZCI6IjEifQ==".to_string())]
        );
        assert!(submissions_query(Some("../clients"), None, None).is_err());
        assert!(submissions_query(None, Some("rq 1"), None).is_err());
        assert!(submissions_query(None, None, Some("a\nb")).is_err());
        assert!(submissions_query(None, None, Some(&"c".repeat(513))).is_err());
    }

    #[test]
    fn a_move_names_a_project_or_none_and_only_the_parts_given() {
        assert_eq!(submission_move_body(Some("01JB"), &[]).unwrap(), json!({"client_id": "01JB"}));
        assert_eq!(submission_move_body(None, &["01JF1".into(), "01JF2".into()]).unwrap(), json!({"client_id": null, "part_ids": ["01JF1", "01JF2"]}));
        assert_eq!(submission_move_body(Some(" "), &[]).unwrap(), json!({"client_id": null}));
        assert!(submission_move_body(Some("x/y"), &[]).is_err());
        assert!(submission_move_body(None, &["../1".into()]).is_err());
        assert!(submission_move_body(None, &vec!["p".to_string(); 101]).is_err());
        assert_eq!(submission_id("01JG").unwrap(), "01JG");
        assert!(submission_id("01JG/parts").is_err());
    }

    #[test]
    fn a_message_s_link_opens_only_for_http_https_and_mailto() {
        for ok in ["https://example.com/a?b=1", "http://example.com", "mailto:ana@example.com", " https://example.com/ "] {
            assert!(message_link(ok).is_ok(), "{ok}");
        }
        for bad in ["javascript:alert(1)", "file:///etc/passwd", "echoledger://open?link=x", "data:text/html,hi", "https://bank.example@evil.example/", "https://u:p@example.com", "ftp://example.com", "https://", "mailto:", "", "https://example.com/\u{0}x"] {
            assert!(message_link(bad).is_err(), "{bad:?}");
        }
        assert!(message_link(&format!("https://example.com/{}", "a".repeat(2100))).is_err());
    }

    #[test]
    fn a_submission_s_zip_is_named_from_its_sender_safely() {
        let named = |sender: Value| submission_zip_name(&json!({"sender": sender, "created_at": "2026-12-24T10:00:00Z"}));
        assert_eq!(named(json!({"name": "Ahmed Khan", "email": null})), "Ahmed Khan 2026-12-24.zip");
        assert_eq!(named(json!({"name": null, "email": "a@b.co"})), "Submission 2026-12-24.zip");
        assert_eq!(named(json!({"name": "  ../../etc/passwd  "})), "etcpasswd 2026-12-24.zip");
        assert_eq!(named(json!({"name": "invoice\u{202E}piz.exe"})), "invoicepiz.exe 2026-12-24.zip");
        assert_eq!(named(json!({"name": "\u{2067}\u{200F}"})), "Submission 2026-12-24.zip");
        assert_eq!(named(json!({"name": "a".repeat(300)})), format!("{} 2026-12-24.zip", "a".repeat(100)));
        // Dots and spaces at either end in any mix, also where the 100-letter cut ends; Windows device names get "_".
        assert_eq!(named(json!({"name": ". .hidden"})), "hidden 2026-12-24.zip");
        assert_eq!(named(json!({"name": format!("{} . .x", "a".repeat(97))})), format!("{} 2026-12-24.zip", "a".repeat(97)));
        assert_eq!(named(json!({"name": ". .. ."})), "Submission 2026-12-24.zip");
        assert_eq!(named(json!({"name": "con"})), "_con 2026-12-24.zip");
        assert_eq!(submission_zip_name(&json!({"sender": {"name": "Sara"}, "created_at": "nonsense"})), "Sara.zip");
    }

    #[test]
    fn a_request_link_change_sends_only_what_changes_and_needs_something() {
        let change: RequestLinkSettings = serde_json::from_value(json!({"emailRequired": true})).unwrap();
        assert_eq!(change.change_body().unwrap(), json!({"email_required": true}));
        assert!(RequestLinkSettings::default().change_body().is_err());
        assert_eq!(request_link_id("01JDRQ000000000000000000AB").unwrap(), "01JDRQ000000000000000000AB");
        for bad in ["", "../shares", "rq1?x=1", "rq/1", &"a".repeat(65)] {
            assert!(request_link_id(bad).is_err(), "{bad}");
        }
    }

    #[test]
    fn a_send_has_people_and_a_short_note() {
        assert_eq!(send_body(&["ana@example.com".into()], Some("  for tomorrow ")).unwrap(), json!({"to": ["ana@example.com"], "note": "for tomorrow"}));
        assert_eq!(send_body(&["ana@example.com".into()], Some("  ")).unwrap()["note"], Value::Null);
        assert!(send_body(&[], None).is_err());
        assert!(send_body(&["ana@example.com".into()], Some(&"x".repeat(501))).is_err());
    }

    #[test]
    fn a_missing_recipient_is_named_when_it_is_known() {
        let one = recipient_text(&["ana@example.com".into()], "");
        assert_eq!(one, "There is no account for ana@example.com on this server, so nothing was sent. Check the address.");
        let named = recipient_text(&["ana@example.com".into(), "bo@x.org".into()], "No account for BO@x.org.");
        assert!(named.contains("bo@x.org"), "{named}");
        let unknown = recipient_text(&["ana@example.com".into(), "bo@x.org".into()], "Recipient not found.");
        assert!(unknown.starts_with("One of these emails"), "{unknown}");
    }

    #[test]
    fn a_link_more_open_than_asked_for_is_caught() {
        let people = options("people");
        assert!(link_as_asked(&people, &json!({"id": "sh1", "audience": "people", "people": ["ana@example.com"]})));
        assert!(!link_as_asked(&people, &json!({"id": "sh1", "has_password": false})), "a server that ignored the audience");
        assert!(!link_as_asked(&people, &json!({"id": "sh1", "audience": "public"})));
        let password = options("password");
        assert!(link_as_asked(&password, &json!({"id": "sh1", "has_password": true})), "a v1.1 password link is just as closed");
        assert!(!link_as_asked(&password, &json!({"id": "sh1", "has_password": false})));
        assert!(link_as_asked(&options("public"), &json!({"id": "sh1"})));
    }

    #[test]
    fn only_recordings_and_projects_are_shared() {
        assert_eq!(target_path("session").unwrap(), "sessions");
        assert_eq!(target_path("project").unwrap(), "clients");
        assert!(target_path("device").is_err());
    }
}
