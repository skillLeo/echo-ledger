//! How the two people of a call are spoken to: as to a woman, as to a man, or not said. Arabic and Urdu need it: "I will do it" is
//! another word for each. Our user says it on their own page and on the person's, and nobody guesses it. It is asked for when a call
//! opens and when its person is picked, beside everything else: a call never waits for it, and without an answer nothing is said of it.

use std::time::Duration;

use madad_record::input::SpokenTo;
use serde_json::{Value, json};
use tauri::{AppHandle, Manager};

use super::{after, hear};
use crate::AppState;
use crate::error::AppResult;

/// Asked again after so long when the server could not be reached, and then not any more in this call.
const AGAIN: [Duration; 3] = [Duration::from_secs(3), Duration::from_secs(20), Duration::from_secs(60)];

/// Asks for the call that is recorded as `recording`. `file`: who it is with; without one only our user is asked about.
pub fn look(app: &AppHandle, recording: String, file: Option<String>) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        for wait in AGAIN.into_iter().map(Some).chain([None]) {
            let answer = ask(&app, file.as_deref()).await;
            // The call is over, or our user picked somebody else meanwhile: what was asked is about nobody of it.
            if hear::recorded_now(&app).as_deref() != Some(&recording) || (file.is_some() && after::person_of(&app, &recording) != file) {
                return;
            }
            match (answer, wait) {
                (Ok(answer), _) => return super::spoken_to(recording, said(file, &answer)),
                // An older server, or no right to it: it stays not said.
                (Err(e), _) if e.code() == Some("not_found") => return,
                (Err(_), Some(wait)) => tokio::time::sleep(wait).await,
                (Err(_), None) => {}
            }
        }
    });
}

async fn ask(app: &AppHandle, file: Option<&str>) -> AppResult<Value> {
    let api = app.state::<AppState>().api()?;
    match file {
        Some(file) => api.file_speak(file).await,
        None => Ok(json!({ "me": api.account().await?.and_then(|account| account.spoken_to_as) })),
    }
}

/// The server's answer as the record of the call takes it. One that cannot be read says nothing (pure).
fn said(file: Option<String>, answer: &Value) -> SpokenTo {
    let mut said: SpokenTo = serde_json::from_value(json!({ "me": answer["me"], "people": answer["people"].as_array().cloned().unwrap_or_default() })).unwrap_or_default();
    said.file_id = file;
    said
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn an_answer_is_about_its_own_file_and_what_cannot_be_read_says_nothing() {
        let of = |answer: Value| serde_json::to_value(said(Some("f-1".into()), &answer)).unwrap();
        let sara = json!({"me": "him", "people": [{"name": "Sara", "spoken_to_as": "her"}, {"name": "Omar", "spoken_to_as": null}]});
        assert_eq!(of(sara), json!({"file_id": "f-1", "me": "him", "people": [{"name": "Sara", "spoken_to_as": "her"}, {"name": "Omar", "spoken_to_as": null}]}));
        for nothing in [json!({}), json!({"me": 7, "people": "Sara"}), json!({"me": "both", "people": []}), json!("No.")] {
            assert_eq!(of(nothing), json!({"file_id": "f-1", "me": null, "people": []}));
        }
        assert_eq!(serde_json::to_value(said(None, &json!({"me": "her"}))).unwrap(), json!({"file_id": null, "me": "her", "people": []}));
    }
}
