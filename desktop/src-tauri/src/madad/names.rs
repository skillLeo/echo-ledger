//! "Add this name" on a word of the captions (docs/MADAD_API.md, MX-44). The server puts the name among the words of the project
//! the call is with. Then the call asks for a new ticket: it says that the server knows more of this file, the relay reads the
//! file again, and both ears and the captions know the name from the next line on. No line that is there already is written anew.
//!
//! Nothing here waits for the recording or holds it, and no name is ever written into a log.

use serde::Serialize;
use serde_json::Value;
use tauri::{Manager, WebviewWindow};

use super::after::{asks, for_page, person_of, refused};
use super::{hear, runs};
use crate::AppState;
use crate::error::AppResult;
use crate::my_account::safe_id;

/// Whether a name may go to `file` now. `recorded`: the call this computer records. `of`: the recording of the call the word was
/// pressed in. `with`: who that one is with at this moment; our user may have changed it since the word was pressed.
fn may_add(recorded: Option<&str>, of: Option<&str>, with: Option<&str>, file: &str) -> AppResult<()> {
    if of.is_none() || of != recorded {
        return Err(refused("call_over", "This call is over."));
    }
    if !safe_id(file) || with != Some(file) {
        return Err(refused("not_picked", "Choose who the call is with first."));
    }
    Ok(())
}

/// The name as it stands in the list now, and whether a call that runs reads that list: only then it is known from the next line on.
#[derive(Debug, PartialEq, Serialize)]
pub struct Added {
    name: String,
    in_call: bool,
}

fn name_in(answer: &Value) -> AppResult<Added> {
    let name = answer.get("name").and_then(Value::as_str).filter(|name| !name.is_empty());
    let name = name.map(str::to_owned).ok_or_else(|| refused("not_understood", "The answer could not be read."))?;
    Ok(Added { name, in_call: answer.get("in_call") == Some(&Value::Bool(true)) })
}

/// `call` and `file` are those the page showed when the word was pressed.
#[tauri::command]
pub async fn madad_name_add(window: WebviewWindow, call: String, file: String, name: String) -> AppResult<Added> {
    asks(&window)?;
    let app = window.app_handle();
    let of = hear::recording_of(&call);
    let with = of.as_deref().and_then(|recording| person_of(app, recording));
    may_add(hear::recorded_now(app).as_deref(), of.as_deref(), with.as_deref(), &file)?;
    let kept = name_in(&window.state::<AppState>().api()?.add_name(&file, &name).await.map_err(for_page)?);
    // The server has it, whatever its answer looks like. Who the call is with by now stands in the ticket.
    let calls = runs().as_ref().map(|runs| runs.calls.clone());
    if let (Some(calls), Some(recording)) = (calls, of) {
        calls.knows_more(&recording);
    }
    kept
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    fn code(answer: AppResult<impl Sized>) -> String {
        answer.err().and_then(|e| e.code().map(str::to_owned)).unwrap_or_default()
    }

    #[test]
    fn a_name_goes_only_to_the_person_the_running_call_is_with_at_this_moment() {
        let may = |recorded, of, with| code(may_add(recorded, of, with, "p_james"));
        assert_eq!(may(Some("rec-1"), Some("rec-1"), Some("p_james")), "");
        // Picked somebody else, or nobody, between the press on the word and "Add".
        assert_eq!(may(Some("rec-1"), Some("rec-1"), Some("p_sara")), "not_picked");
        assert_eq!(may(Some("rec-1"), Some("rec-1"), None), "not_picked");
        // The call is over, or the next one is recorded.
        assert_eq!(may(None, Some("rec-1"), Some("p_james")), "call_over");
        assert_eq!(may(Some("rec-2"), Some("rec-1"), Some("p_james")), "call_over");
        assert_eq!(may(None, None, None), "call_over");
        // It goes into an address: nothing but an id.
        assert_eq!(code(may_add(Some("r"), Some("r"), Some("../x"), "../x")), "not_picked");
    }

    #[test]
    fn it_says_the_name_as_the_list_has_it() {
        let added = |in_call| Added { name: "Zentrix".into(), in_call };
        assert_eq!(name_in(&json!({"name": "Zentrix", "in_call": true})).unwrap(), added(true));
        // Nobody is told that a call knows it unless the server says so.
        for silent in [json!({"name": "Zentrix"}), json!({"name": "Zentrix", "in_call": false}), json!({"name": "Zentrix", "in_call": "yes"})] {
            assert_eq!(name_in(&silent).unwrap(), added(false));
        }
        for wrong in [json!({"name": ""}), json!({"name": 5}), json!({}), Value::Null] {
            assert_eq!(code(name_in(&wrong)), "not_understood");
        }
    }

    #[test]
    fn it_asks_first_whether_this_window_may() {
        let source = include_str!("names.rs").split("#[cfg(test)]").next().unwrap();
        let commands: Vec<&str> = source.split("#[tauri::command]").skip(1).collect();
        assert_eq!(commands.len(), 1);
        assert!(commands[0].split_once("{\n").unwrap().1.trim_start().starts_with("asks(&window)?;"));
    }
}
