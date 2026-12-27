//! The call pack of the open file: what is known about a person before the call (docs/MADAD_PACK.md). The server makes it
//! (`POST /api/internal/madad/calls/pack`, docs/MADAD_API.md), and it never leaves the relay: it holds our user's own rules.
//!
//! It is asked for through [`crate::hearing::file::CallFile::ask`], in the step in which the file is opened. So a pack that
//! comes after our user has picked somebody else is dropped before anybody reads it. And it has to say itself that it is of
//! the person, the workspace and the file of this call.

use std::sync::Arc;
use std::time::Duration;

use madad_checks::{NoPack, Pack};
use madad_core::names::NameIn;
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::time::sleep;

use super::say::SayPack;
use crate::internal::{InternalApi, InternalError};

pub const PATH: &str = "/api/internal/madad/calls/pack";
/// Between two tries when the server cannot be reached or is busy: the first wait, then twice as long each time.
const FIRST_WAIT: Duration = Duration::from_secs(1);
pub(crate) const LONGEST_WAIT: Duration = Duration::from_secs(30);

/// Whose call it is, as its ticket says.
#[derive(Clone)]
pub(crate) struct Whose {
    pub call: String,
    pub person: String,
    pub workspace: String,
}

/// What the server said about the file.
pub(crate) enum Brought {
    /// For the rules, for the sentences, and its text for the answers: each takes only what it needs. Without the second one no
    /// model writes a sentence: nobody would know what it may not say.
    Pack(Box<Pack>, Option<Arc<SayPack>>, Box<str>),
    /// It gives this file no more: the file was deleted, or our user may not see it now.
    Gone,
    /// Nobody can read it. The call goes on without it, and the server is asked again now and then.
    Unreadable,
    /// The server cannot be reached, or is busy.
    Failed,
}

/// How long nobody asks again after so many tries in a row that brought nothing.
pub(crate) fn wait(failed: u32) -> Duration {
    FIRST_WAIT.saturating_mul(1 << failed.saturating_sub(1).min(8)).min(LONGEST_WAIT)
}

/// Asks once. `after`: the server is not asked before. `failed`: how many tries for this file brought nothing until now. Only the
/// first of them is in the log, and not two a minute.
pub(crate) async fn fetch(server: Arc<InternalApi>, whose: Whose, file_id: String, after: Duration, failed: u32) -> Brought {
    sleep(after).await;
    let body = json!({"call": whose.call, "file_id": file_id}).to_string().into_bytes();
    match server.ask(PATH, body).await {
        Ok(answer) => read(&answer, &whose, &file_id).unwrap_or_else(|reason| {
            if failed == 0 {
                tracing::warn!(event = "pack_not_read", call = %whose.call, reason);
            }
            Brought::Unreadable
        }),
        Err(InternalError::Status(404)) => Brought::Gone,
        Err(error) => {
            if failed == 0 {
                tracing::warn!(event = "pack_not_fetched", call = %whose.call, reason = %error);
            }
            Brought::Failed
        }
    }
}

/// The error is a fixed word: nothing of a pack is ever in a log.
fn read(answer: &[u8], whose: &Whose, file_id: &str) -> Result<Brought, &'static str> {
    #[derive(Deserialize)]
    struct Of {
        workspace_id: Value,
        user_id: Value,
    }
    let is = |id: &Value, other: &str| match id {
        Value::String(id) => id == other,
        Value::Number(id) => id.to_string() == other,
        _ => false,
    };
    let text = std::str::from_utf8(answer).map_err(|_| "not_json")?;
    let pack = Pack::read(text).map_err(|no| match no {
        NoPack::TooLarge => "too_large",
        NoPack::NotJson => "not_json",
        NoPack::OtherVersion => "other_version",
        NoPack::NoFile => "no_file",
    })?;
    let of: Of = serde_json::from_str(text).map_err(|_| "of_nobody")?;
    if pack.file_id() != file_id || !is(&of.user_id, &whose.person) || !is(&of.workspace_id, &whose.workspace) {
        return Err("of_somebody_else");
    }
    Ok(Brought::Pack(Box::new(pack), SayPack::read(text), text.into()))
}

/// The people, companies and products of the file, the likeliest first, each with its spelling in the letters of `first` in
/// front. They help an ear to write a name; no fact is among them. A name that cannot be read is left out, and stops no other.
/// `None`: this is no pack.
pub(crate) fn names(pack: &str, first: &str) -> Option<Vec<NameIn>> {
    #[derive(Deserialize)]
    struct Named {
        #[serde(default)]
        names: Vec<Value>,
    }
    let read = |name: &Value| {
        let word = |field: &str| name.get(field).and_then(Value::as_str).filter(|word| !word.is_empty()).map(str::to_owned);
        let mut forms: Vec<String> = Vec::new();
        for form in [first, "en", "ar", "ur"].into_iter().filter_map(word) {
            if !forms.contains(&form) {
                forms.push(form);
            }
        }
        Some(NameIn { id: word("id")?, kind: word("kind"), forms }).filter(|name| !name.forms.is_empty())
    };
    let named: Named = serde_json::from_str(pack).ok()?;
    Some(named.names.iter().filter_map(read).collect())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn whose() -> Whose {
        Whose { call: "c-1".into(), person: "31".into(), workspace: "12".into() }
    }

    fn pack() -> Value {
        json!({"pack": "1.0", "version": 3, "workspace_id": 12, "user_id": 31, "file_id": "p_james", "kind": "client", "topics": []})
    }

    fn reason(pack: &Value) -> Option<&'static str> {
        read(pack.to_string().as_bytes(), &whose(), "p_james").err()
    }

    #[test]
    fn only_the_pack_of_this_person_this_workspace_and_this_file_is_taken() {
        assert_eq!(reason(&pack()), None);
        let mut words = pack();
        (words["workspace_id"], words["user_id"]) = (json!("12"), json!("31"));
        assert_eq!(reason(&words), None, "an id may be a word");
        for (field, other) in [("workspace_id", json!(13)), ("user_id", json!(3)), ("user_id", json!(null)), ("file_id", json!("p_sara"))] {
            let mut pack = pack();
            pack[field] = other;
            assert_eq!(reason(&pack), Some("of_somebody_else"), "{field}");
        }
        for field in ["workspace_id", "user_id"] {
            let mut pack = pack();
            pack.as_object_mut().expect("a pack").remove(field);
            assert_eq!(reason(&pack), Some("of_nobody"), "without {field}");
        }
    }

    #[test]
    fn each_try_waits_twice_as_long_as_the_one_before() {
        let waits: Vec<u64> = [1, 2, 3, 4, 5, 6, 7, 400, u32::MAX].map(|failed| wait(failed).as_secs()).to_vec();
        assert_eq!(waits, [1, 2, 4, 8, 16, 30, 30, 30, 30]);
    }

    #[test]
    fn what_is_no_pack_is_said_in_a_fixed_word() {
        let mut later = pack();
        later["pack"] = json!("2.0");
        assert_eq!(reason(&later), Some("other_version"));
        assert_eq!(read(b"<html>", &whose(), "p_james").err(), Some("not_json"));
        assert_eq!(read(&[0xff, 0xfe], &whose(), "p_james").err(), Some("not_json"));
    }
}
