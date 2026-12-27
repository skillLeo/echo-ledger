//! What "Read only" says to the server and how it reads the answer: `POST /api/sessions` with `keep: "nothing"`
//! (docs/API.md). Pure: the request itself is sent by `net::api`.

use serde::Deserialize;
use serde_json::{Value, json};

use super::Why;
use crate::error::AppError;

/// The whole request. Nothing about the call: not its app, its people, its title or its time. `client_ref` is made for this
/// start alone; sent once more after an answer that never came, it opens no second call.
pub fn request(client_ref: &str) -> Value {
    json!({ "keep": "nothing", "client_ref": client_ref })
}

/// The answer, as far as it is needed.
#[derive(Debug, Deserialize)]
pub struct Opened {
    session: Session,
}

#[derive(Debug, Deserialize)]
struct Session {
    id: String,
    #[serde(default)]
    keep: Option<String>,
}

impl Opened {
    /// The call's id, and whether the server says itself that it keeps nothing of it.
    pub fn call(self) -> (String, bool) {
        (self.session.id, self.session.keep.as_deref() == Some("nothing"))
    }
}

/// Why it did not start, from the answer to [`request`].
pub fn why(e: &AppError) -> Why {
    match e {
        AppError::Network(_) => Why::NoConnection,
        AppError::Coded { code, .. } => refused(0, Some(code)),
        AppError::Server { status, code, .. } => refused(*status, code.as_deref()),
        _ => Why::Refused,
    }
}

fn refused(status: u16, code: Option<&str>) -> Why {
    match (status, code) {
        (_, Some("session_active")) => Why::AssistantOn,
        (_, Some("turned_off" | "feature_not_in_plan" | "not_allowed")) | (403, _) => Why::TurnedOff,
        // A server that does not know `keep` wants to hear what app the call is in, and is not told.
        (422, _) => Why::ServerTooOld,
        _ => Why::Refused,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn answer(status: u16, code: Option<&str>) -> AppError {
        AppError::Server { status, message: "words of the server".into(), code: code.map(Into::into), retry_after_secs: None }
    }

    #[test]
    fn the_request_says_nothing_about_the_call() {
        assert_eq!(request("r1"), json!({ "keep": "nothing", "client_ref": "r1" }));
    }

    #[test]
    fn only_the_server_s_own_word_counts_as_keeping_nothing() {
        let read = |answer: Value| serde_json::from_value::<Opened>(answer).unwrap().call();
        assert_eq!(read(json!({ "session": { "id": "c1", "keep": "nothing", "status": "recording" }, "recordings": [], "required_artifacts": [] })), ("c1".into(), true));
        for keep in [json!({ "id": "c1" }), json!({ "id": "c1", "keep": null }), json!({ "id": "c1", "keep": "" }), json!({ "id": "c1", "keep": "audio" })] {
            assert_eq!(read(json!({ "session": keep.clone() })), ("c1".into(), false), "{keep}");
        }
    }

    #[test]
    fn each_refusal_has_its_reason() {
        for (e, reason) in [
            (answer(409, Some("session_active")), Why::AssistantOn),
            (AppError::Coded { code: "session_active".into(), detail: json!({}) }, Why::AssistantOn),
            (answer(403, Some("turned_off")), Why::TurnedOff),
            (answer(403, Some("feature_not_in_plan")), Why::TurnedOff),
            (answer(403, None), Why::TurnedOff),
            (answer(422, None), Why::ServerTooOld),
            (answer(422, Some("validation_failed")), Why::ServerTooOld),
            (answer(500, None), Why::Refused),
            (answer(429, Some("too_many_open_sessions")), Why::Refused),
            (AppError::NotPaired, Why::Refused),
            (AppError::Network("the server is not there".into()), Why::NoConnection),
        ] {
            assert_eq!(why(&e), reason, "{e:?}");
        }
    }
}
