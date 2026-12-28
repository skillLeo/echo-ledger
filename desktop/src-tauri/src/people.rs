//! People & projects (flag `md_people`, docs/MADAD_API.md: MM-04a, MM-04b, MM-05, MM-15a, MM-15b and MM-15c): the
//! list of everybody, one person's page and label, where they are, the private rules, a sentence to try, earlier calls and
//! what reading them costs, and the answers to what was found. The page gets the server's answer as it came.
//!
//! What the person typed (a rule, a correction, a sentence) and what is known about somebody are private: nothing here is logged, and
//! an error goes to the page as the server's code alone, never with a sentence that could repeat a word of it.

use base64::Engine as _;
use reqwest::Method;
use serde_json::{Map, Value, json};
use tauri::State;

use crate::AppState;
use crate::error::{AppError, AppResult};
use crate::my_account::safe_id;

/// What the page may say about a rule; everything else it sends is left out.
pub const RULE_KEYS: [&str; 6] = ["text", "op", "kind", "topic_id", "language", "updated_at"];

/// The address of one project's part (pure): `projects/{id}` and what comes after it. An id that is none is never sent.
pub fn project_path(id: &str, rest: &str) -> AppResult<String> {
    path("projects", id, rest)
}

/// `{of}/{id}{rest}` (pure).
pub fn path(of: &str, id: &str, rest: &str) -> AppResult<String> {
    if !safe_id(id) {
        return Err(AppError::coded("not_found", json!({})));
    }
    Ok(format!("{of}/{id}{rest}"))
}

/// The address of one page of a paper (pure): its picture. A paper begins at page 1.
pub fn page_path(id: &str, file: &str, page: u32) -> AppResult<String> {
    if page == 0 {
        return Err(AppError::coded("not_found", json!({})));
    }
    project_path(id, &path("/files", file, &format!("/pages/{page}"))?)
}

/// The answer to a fact (pure): `right`, `not_important`, or `fix` with what is right.
pub fn fact_body(answer: &str, text: Option<&str>) -> Value {
    match text {
        Some(text) if answer == "fix" => json!({ "answer": answer, "text": text }),
        _ => json!({ "answer": answer }),
    }
}

/// Where a person is (pure): a country, with its city when it is one of the list; no country takes the answer away.
pub fn place_body(country: Option<&str>, city: Option<&str>) -> Value {
    match (country, city) {
        (Some(country), Some(city)) => json!({ "country": country, "city": city }),
        (country, _) => json!({ "country": country }),
    }
}

/// A rule as it is sent (pure): only [`RULE_KEYS`].
pub fn rule_body(fields: &Map<String, Value>) -> Value {
    Value::Object(fields.iter().filter(|(key, _)| RULE_KEYS.contains(&key.as_str())).map(|(key, value)| (key.clone(), value.clone())).collect())
}

/// What the page acts on (pure): no connection is `offline`, a refusal the server's code, everything else `failed`.
pub fn refusal(e: AppError) -> AppError {
    let code = match &e {
        AppError::Network(_) => "offline".to_string(),
        AppError::NotPaired => return e,
        other => other.code().unwrap_or("failed").to_string(),
    };
    AppError::coded(&code, json!({}))
}

/// Every command here goes this way: while EchoLedger is locked nothing is read or changed.
async fn ask(state: &State<'_, AppState>, method: Method, path: AppResult<String>, body: Option<Value>) -> AppResult<Value> {
    crate::commands::ensure_unlocked(state)?;
    state.api()?.people(method, &path?, body.as_ref()).await.map_err(refusal)
}

/// The same way for a picture: first the lock, then the server.
async fn ask_picture(state: &State<'_, AppState>, path: AppResult<String>) -> AppResult<String> {
    crate::commands::ensure_unlocked(state)?;
    let png = state.api()?.people_picture(&path?).await.map_err(refusal)?;
    Ok(format!("data:image/png;base64,{}", base64::engine::general_purpose::STANDARD.encode(png)))
}

/// Everybody, the calls in no file, and one suggestion for them.
#[tauri::command]
pub async fn people_list(state: State<'_, AppState>) -> AppResult<Value> {
    ask(&state, Method::GET, Ok("projects".into()), None).await
}

/// "Send a summary" beside a call: its page opens in the browser, where it waits for its owner. Nothing is sent by that.
#[tauri::command]
pub fn person_call_page(app: tauri::AppHandle, state: State<'_, AppState>, call: String, lang: String) -> AppResult<()> {
    crate::commands::ensure_unlocked(&state)?;
    crate::madad::what_now::open_page(&app, &call, &lang, false)
}

/// One person or project: what is known with its proof, the calls and the documents.
#[tauri::command]
pub async fn person_get(state: State<'_, AppState>, id: String) -> AppResult<Value> {
    ask(&state, Method::GET, project_path(&id, ""), None).await
}

/// The label (`client`, `supplier`, …); none takes it away.
#[tauri::command]
pub async fn person_label(state: State<'_, AppState>, id: String, kind: Option<String>) -> AppResult<Value> {
    ask(&state, Method::PATCH, project_path(&id, ""), Some(json!({ "kind": kind }))).await
}

/// Where the person is, the question for it, and every place there is to choose.
#[tauri::command]
pub async fn person_where(state: State<'_, AppState>, id: String) -> AppResult<Value> {
    ask(&state, Method::GET, project_path(&id, "/where"), None).await
}

/// Says where the person is; no country takes the answer away.
#[tauri::command]
pub async fn person_where_set(state: State<'_, AppState>, id: String, country: Option<String>, city: Option<String>) -> AppResult<Value> {
    ask(&state, Method::PUT, project_path(&id, "/where"), Some(place_body(country.as_deref(), city.as_deref()))).await
}

/// How each person of the file is spoken to in Arabic and Urdu, and our user.
#[tauri::command]
pub async fn person_speak(state: State<'_, AppState>, id: String) -> AppResult<Value> {
    ask(&state, Method::GET, project_path(&id, "/speak"), None).await
}

/// Says it of one of them, `her` or `him`; without a form it is not said.
#[tauri::command]
pub async fn person_speak_set(state: State<'_, AppState>, id: String, name: String, form: Option<String>) -> AppResult<Value> {
    ask(&state, Method::PUT, project_path(&id, "/speak"), Some(json!({ "name": name, "spoken_to_as": form }))).await
}

/// The private rules for one person, in their order.
#[tauri::command]
pub async fn person_rules(state: State<'_, AppState>, id: String) -> AppResult<Value> {
    ask(&state, Method::GET, project_path(&id, "/rules"), None).await
}

/// What the typed words of a rule mean, before anything is saved.
#[tauri::command]
pub async fn person_rule_read(state: State<'_, AppState>, id: String, text: String) -> AppResult<Value> {
    ask(&state, Method::POST, project_path(&id, "/rules/read-back"), Some(json!({ "text": text }))).await
}

/// Adds a rule, or saves `rule` again as a whole.
#[tauri::command]
pub async fn person_rule_save(state: State<'_, AppState>, id: String, rule: Option<String>, fields: Map<String, Value>) -> AppResult<Value> {
    let (method, path) = match rule {
        Some(rule) => (Method::PUT, path("/rules", &rule, "").and_then(|rest| project_path(&id, &rest))),
        None => (Method::POST, project_path(&id, "/rules")),
    };
    ask(&state, method, path, Some(rule_body(&fields))).await
}

/// Deletes a rule for good.
#[tauri::command]
pub async fn person_rule_delete(state: State<'_, AppState>, id: String, rule: String) -> AppResult<Value> {
    ask(&state, Method::DELETE, path("/rules", &rule, "").and_then(|rest| project_path(&id, &rest)), None).await
}

/// "Try a sentence": the card a call would show if they said this, or that it stays quiet.
#[tauri::command]
pub async fn person_try(state: State<'_, AppState>, id: String, text: String) -> AppResult<Value> {
    ask(&state, Method::POST, project_path(&id, "/try"), Some(json!({ "text": text }))).await
}

/// Whether the answer to a tried sentence was good. Only the number of the check that spoke (0: none did), and no word of it.
#[tauri::command]
pub async fn person_try_rate(state: State<'_, AppState>, id: String, check: u8, good: bool) -> AppResult<Value> {
    ask(&state, Method::POST, project_path(&id, "/try/rating"), Some(json!({ "check": check, "good": good }))).await
}

/// Pasted text, or what is right after a tried sentence: one more text that is read for this person, as a document is.
#[tauri::command]
pub async fn person_text_add(state: State<'_, AppState>, id: String, text: String) -> AppResult<Value> {
    ask(&state, Method::POST, project_path(&id, "/sources/text"), Some(json!({ "text": text }))).await
}

/// One page of a paper as a picture (`data:`), for the page to show. It is in memory only, as the server asks (`no-store`).
#[tauri::command]
pub async fn person_page_picture(state: State<'_, AppState>, id: String, file: String, page: u32) -> AppResult<String> {
    ask_picture(&state, page_path(&id, &file, page)).await
}

/// Earlier calls that nobody read for facts yet: what reading them costs, how far it is, and whose voice is whose.
#[tauri::command]
pub async fn old_calls(state: State<'_, AppState>, id: String) -> AppResult<Value> {
    ask(&state, Method::GET, project_path(&id, "/old-calls"), None).await
}

/// The yes to one offer: so many calls for that sum. When they cost more by now the server reads none of them.
#[tauri::command]
pub async fn old_calls_read(state: State<'_, AppState>, id: String, calls: u32, usd: f64) -> AppResult<Value> {
    ask(&state, Method::POST, project_path(&id, "/old-calls/read"), Some(json!({ "calls": calls, "usd": usd }))).await
}

/// Those that wait do so no more; what was read stays.
#[tauri::command]
pub async fn old_calls_stop(state: State<'_, AppState>, id: String) -> AppResult<Value> {
    ask(&state, Method::POST, project_path(&id, "/old-calls/stop"), Some(json!({}))).await
}

/// "Which one is you?": one of the two voices, or none for "Not sure", for the sum that stood beside the question.
#[tauri::command]
pub async fn old_calls_voice(state: State<'_, AppState>, id: String, recording: String, voice: Option<String>, usd: f64) -> AppResult<Value> {
    ask(&state, Method::POST, project_path(&id, "/old-calls/voice"), Some(json!({ "recording_id": recording, "voice": voice, "usd": usd }))).await
}

/// Right, Fix or Not important, for one fact.
#[tauri::command]
pub async fn fact_answer(state: State<'_, AppState>, fact: String, answer: String, text: Option<String>) -> AppResult<Value> {
    ask(&state, Method::POST, path("facts", &fact, "/answer"), Some(fact_body(&answer, text.as_deref()))).await
}

/// Which of two values stands for a topic; without a fact it is asked again another day.
#[tauri::command]
pub async fn topic_answer(state: State<'_, AppState>, topic: String, fact: Option<String>) -> AppResult<Value> {
    let body = fact.map_or_else(|| json!({ "later": true }), |fact| json!({ "fact_id": fact }));
    ask(&state, Method::POST, path("topics", &topic, "/answer"), Some(body)).await
}
