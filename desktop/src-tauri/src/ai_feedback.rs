//! What a person says about an AI answer (Ask's, the Live Assist card's, a practice session's): thumbs up or down, or
//! "Report this answer" with its reason and an optional note. Sent as `POST /api/v1/ai-feedback` with the same sign-in
//! as the other v1 calls; the server answers `201 {"id": …}`. Only what the person chose and the answer itself (cut to
//! its first 2 000 characters) go: never the conversation around it, and nothing of it is logged.

use serde::Serialize;

use crate::error::{AppError, AppResult};

/// Where the answer was shown.
pub const SURFACES: [&str; 3] = ["ask", "live_assist", "practice"];
/// Thumbs up or down.
pub const RATINGS: [&str; 2] = ["up", "down"];
/// Why an answer is reported.
pub const REASONS: [&str; 4] = ["wrong", "harmful", "offensive", "other"];
/// The longest note, in characters.
pub const NOTE_MAX: usize = 500;
/// The most of the answer sent with it, in characters.
pub const EXCERPT_MAX: usize = 2000;
/// Which app sent it.
pub const CLIENT: &str = "desktop";

/// The body of `POST /api/v1/ai-feedback`: what is not said is left out.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct AiFeedback {
    pub surface: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub rating: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub reason: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub note: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub answer_excerpt: Option<String>,
    pub client: &'static str,
}

fn one_of(value: Option<&str>, allowed: &[&str], what: &str) -> AppResult<Option<String>> {
    match value.map(str::trim).filter(|v| !v.is_empty()) {
        None => Ok(None),
        Some(v) if allowed.contains(&v) => Ok(Some(v.to_string())),
        Some(_) => Err(AppError::msg(format!("This {what} can't be sent."))),
    }
}

/// The first `max` characters of `text` (never a byte count, so a letter is never split).
fn first_chars(text: &str, max: usize) -> String {
    text.chars().take(max).collect()
}

/// The report as it is sent, or why it can't be: a known place, a rating or a reason (at least one), a note of at most
/// 500 characters, and the answer cut to its first 2 000. Blank parts are left out.
pub fn report(surface: &str, rating: Option<&str>, reason: Option<&str>, note: Option<&str>, answer_excerpt: Option<&str>) -> AppResult<AiFeedback> {
    let surface = one_of(Some(surface), &SURFACES, "place")?.ok_or_else(|| AppError::msg("This place can't be sent."))?;
    let rating = one_of(rating, &RATINGS, "rating")?;
    let reason = one_of(reason, &REASONS, "reason")?;
    if rating.is_none() && reason.is_none() {
        return Err(AppError::msg("Choose thumbs up or down, or a reason."));
    }
    let note = note.map(str::trim).filter(|n| !n.is_empty()).map(str::to_string);
    if note.as_ref().is_some_and(|n| n.chars().count() > NOTE_MAX) {
        return Err(AppError::msg("A note can have up to 500 characters."));
    }
    let answer_excerpt = answer_excerpt.map(str::trim).filter(|a| !a.is_empty()).map(|a| first_chars(a, EXCERPT_MAX));
    Ok(AiFeedback { surface, rating, reason, note, answer_excerpt, client: CLIENT })
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn a_thumb_is_sent_with_its_place_the_answer_and_the_app_and_nothing_else() {
        let r = report("ask", Some("up"), None, None, Some("  Bilal agreed to 40% in advance. ")).unwrap();
        assert_eq!(serde_json::to_value(&r).unwrap(), json!({"surface": "ask", "rating": "up", "answer_excerpt": "Bilal agreed to 40% in advance.", "client": "desktop"}));
    }

    #[test]
    fn a_report_carries_its_reason_and_note_and_may_come_with_a_thumb_down() {
        let r = report("live_assist", Some("down"), Some("harmful"), Some(" It told me to lie. "), None).unwrap();
        assert_eq!(serde_json::to_value(&r).unwrap(), json!({"surface": "live_assist", "rating": "down", "reason": "harmful", "note": "It told me to lie.", "client": "desktop"}));
        let r = report("practice", None, Some("other"), Some("   "), Some("")).unwrap();
        assert_eq!(serde_json::to_value(&r).unwrap(), json!({"surface": "practice", "reason": "other", "client": "desktop"}), "blank parts are left out");
    }

    #[test]
    fn only_the_known_places_ratings_and_reasons_go() {
        for surface in SURFACES {
            assert!(report(surface, Some("up"), None, None, None).is_ok(), "{surface}");
        }
        for reason in REASONS {
            assert!(report("ask", None, Some(reason), None, None).is_ok(), "{reason}");
        }
        assert!(report("library", Some("up"), None, None, None).is_err());
        assert!(report("", Some("up"), None, None, None).is_err());
        assert!(report("ask", Some("sideways"), None, None, None).is_err());
        assert!(report("ask", None, Some("unsafe"), None, None).is_err());
        assert!(report("ask", None, None, Some("just a note"), None).is_err(), "a rating or a reason is needed");
    }

    #[test]
    fn a_note_is_at_most_500_characters_and_the_answer_is_cut_to_its_first_2000() {
        let urdu_note = "ج".repeat(NOTE_MAX);
        assert_eq!(report("ask", None, Some("wrong"), Some(&urdu_note), None).unwrap().note.unwrap().chars().count(), NOTE_MAX, "counted in letters, not bytes");
        assert!(report("ask", None, Some("wrong"), Some(&"x".repeat(NOTE_MAX + 1)), None).is_err());
        let answer = "ب".repeat(EXCERPT_MAX + 50);
        let sent = report("ask", Some("down"), None, None, Some(&answer)).unwrap().answer_excerpt.unwrap();
        assert_eq!(sent.chars().count(), EXCERPT_MAX);
        assert!(answer.starts_with(&sent));
    }
}
