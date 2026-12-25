//! What the second hearing of a call needs of this app (`madad::call::Here`), and a change of its languages
//! (`madad::languages::Around`).

use std::path::PathBuf;
use std::sync::Arc;
use std::time::Instant;

use chrono::{DateTime, Utc};
use futures_util::future::BoxFuture;
use serde::Deserialize;
use serde_json::{Value, json};
use tauri::{AppHandle, Manager};

use super::sender::NoTicket;
use crate::AppState;
use crate::assist::client::RelayGrant;
use crate::audio::RecordingMode;
use crate::audio::recorder::CheckSink;
use crate::audio::types::Channel;
use crate::error::{AppError, AppResult};
use crate::madad::call::{Here, Person};
use crate::madad::languages::{self, Around, By, Pair, Since};
use crate::my_account::AccountReply;
use crate::net::api::{ApiClient, EarSide};
use crate::smoke::stands::made_up_recording;
use crate::stt::heard::{Languages, ears};

pub struct App(pub AppHandle);

impl Here for App {
    fn recording(&self) -> Option<Arc<str>> {
        let info = self.0.state::<AppState>().capture.info()?;
        (info.mode == RecordingMode::Call).then(|| info.client_ref.into())
    }

    fn session(&self, recording: &str) -> Option<String> {
        self.0.state::<AppState>().session_link.lock().unwrap_or_else(|p| p.into_inner()).session_for(recording)
    }

    fn ticket(&self, session: String, person: Person) -> BoxFuture<'static, Result<RelayGrant, NoTicket>> {
        let state = self.0.state::<AppState>();
        let pins = crate::assist::relay_pins(state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_ref());
        let api = state.api();
        Box::pin(async move { ticket(&api.map_err(|_| NoTicket::Later)?, &session, &person, pins).await })
    }

    fn listen(&self, recording: &str, side: Channel, sink: Option<CheckSink>) {
        self.0.state::<AppState>().capture.set_check_sink(recording, side, sink);
    }

    fn quiet(&self, recording: &str, side: Channel, quiet: bool) {
        self.0.state::<AppState>().capture.set_quiet(recording, side, quiet);
    }

    fn translate(&self, recording: Option<&str>) {
        let state = self.0.state::<AppState>();
        let languages = recording.and_then(|recording| {
            let speaks = state.call_language(recording);
            translated(&languages::reads(recording), speaks.as_deref(), is_picked(&state, recording))
        });
        ears().translate(languages);
    }

    fn folder(&self, recording: &str) -> Option<PathBuf> {
        Some(self.0.state::<AppState>().data_dir.join("recordings").join(recording))
    }

    fn hears_older(&self, can: bool) {
        crate::madad::hears_older(&self.0, can);
    }
}

/// Whether the language of `recording` was picked for it itself: not once for all of them in the settings, and not heard.
fn is_picked(state: &AppState, recording: &str) -> bool {
    state.heard_language(recording).is_none()
        && state.recording_language.lock().unwrap_or_else(|p| p.into_inner()).as_ref().is_some_and(|(of, language)| of == recording && language.is_some())
}

impl Around for App {
    fn pair(&self, recording: &str) -> Option<Pair> {
        let speaks = match made_up_recording() {
            Some(made_up) => (*made_up.recording == *recording).then_some(made_up.speaks)?,
            None => (*self.recording()? == *recording).then(|| self.0.state::<AppState>().call_language(recording))?,
        };
        Some(Pair { reads: languages::reads(recording), speaks })
    }

    fn is_picked(&self, recording: &str) -> bool {
        is_picked(&self.0.state::<AppState>(), recording)
    }

    fn hears(&self, recording: String, pair: Pair, by: By) -> BoxFuture<'_, Result<Since, String>> {
        Box::pin(async move {
            let state = self.0.state::<AppState>();
            let is_new = state.call_language(&recording) != pair.speaks;
            let is_picked = by == By::Person && pair.speaks.is_some() && (is_new || is_picked(&state, &recording));
            let languages = translated(&pair.reads, pair.speaks.as_deref(), is_picked);
            let changed = state.live.speaks(&recording, pair.speaks, languages).await?;
            Ok(changed.map_or_else(Since::default, |changed| Since { at_ms: changed.at_ms.filter(|_| changed.hears()), waits: Some(Box::new(changed)) }))
        })
    }

    fn keeps(&self, recording: &str, pair: &Pair, by: By, at_ms: Option<u64>) {
        let state = self.0.state::<AppState>();
        let before = self.pair(recording);
        languages::reads_now(recording, &pair.reads);
        // The made-up call has its own news, once a second.
        if made_up_recording().is_some() {
            return crate::smoke::stands::speaks_now(pair.speaks.clone());
        }
        match (by, &pair.speaks) {
            (By::Heard { from_ms }, Some(speaks)) => crate::actions::heard_from(&state, recording, speaks, from_ms),
            (By::Person, speaks) if state.call_language(recording) != *speaks => {
                crate::actions::speaks_from(&state, recording, speaks.clone(), at_ms.unwrap_or_else(|| state.capture.elapsed_ms()));
            }
            // A language that stays as it is in the settings for all calls was not picked for this one.
            _ => {}
        }
        if at_ms.is_none() {
            state.stream.language_changed(&self.0);
        }
        crate::actions::emit_recording_state(&self.0);
        // The state of the call says nothing new when it already showed the language that is now picked, so nobody else
        // tells the live engine.
        if before.is_some_and(|before| before.shown() == pair.shown()) {
            self.translate(Some(recording));
        }
    }
}

/// The languages the live engine's own translations can be in (docs/MADAD_API.md, `ear1`).
const INTO: [&str; 3] = ["ar", "ur", "en"];

/// What ear 1 is asked for (pure): their words in the language our user `reads`, and ours in theirs. Theirs is the one the
/// call `speaks`, else the one our user reads: exactly as the record of the call has both sides (`madad::recorded`), because
/// the engine never says into which language it translated. `None`: it can't write one of the two, and the relay translates
/// every line. `is_picked`: for this call; a language that is only set for all recordings keeps no other one out.
fn translated(reads: &str, speaks: Option<&str>, is_picked: bool) -> Option<Languages> {
    let into = |language: &str| INTO.contains(&language).then(|| language.to_string());
    let side = |language: Option<&str>, into: String| EarSide { language: language.map(str::to_string), chosen: is_picked && language.is_some(), into };
    // Our user may speak his own language and have it translated, so the language of the call says nothing about him.
    let ours = speaks.filter(|speaks| *speaks == reads);
    Some(Languages { me: side(ours, into(speaks.unwrap_or(reads))?), them: side(speaks, into(reads)?) })
}

/// The same for a call that is read only: its record has both sides exactly so (`madad::read_now`), and nobody picks a
/// language for it alone.
pub fn read_only_translated(recording: &str, speaks: Option<&str>) -> Option<Languages> {
    translated(&languages::reads(recording), speaks, false)
}

/// `POST /api/madad/calls/{session}/ticket` (docs/MADAD_API.md): the ticket with which this call goes to the relay, and with
/// it the file of the person our user picked. When the server does not have that person (deleted a moment ago, or shared
/// with him no more), the call goes on without a file: it never loses its second hearing for that.
pub async fn ticket(api: &ApiClient, session: &str, person: &Person, pins: Vec<String>) -> Result<RelayGrant, NoTicket> {
    let path = format!("madad/calls/{session}/ticket");
    let mut answer = api.account_request("POST", &path, &asked(person)).await;
    let is_unknown = |reply: &AccountReply| reply.status == 422 || reply.code.as_deref() == Some("file_not_found");
    if matches!(person, Person::Is(_)) && answer.as_ref().is_ok_and(is_unknown) {
        answer = api.account_request("POST", &path, &asked(&Person::Nobody)).await;
    }
    if answer.as_ref().is_ok_and(is_turned_off) {
        ears().turned_off(Instant::now());
    }
    read(answer, pins)
}

/// Whether Madad in calls is switched off for everybody (pure). A part that is off for this person or not in the plan ends
/// no stream that runs.
fn is_turned_off(reply: &AccountReply) -> bool {
    (reply.status, reply.code.as_deref(), reply.feature.as_deref()) == (403, Some("turned_off"), Some("madad"))
}

fn asked(person: &Person) -> Value {
    match person {
        Person::AsBefore => json!({}),
        Person::Nobody => json!({"file_id": null}),
        Person::Is(id) => json!({"file_id": id}),
    }
}

/// What the server's answer means (pure). A no of the server is one for this call: the person, the plan, the money, or a
/// recording that is over. Everything else can be better in a moment.
fn read(answer: AppResult<AccountReply>, pins: Vec<String>) -> Result<RelayGrant, NoTicket> {
    #[derive(Deserialize)]
    struct Ticket {
        url: String,
        token: String,
        expires_at: DateTime<Utc>,
    }
    match answer {
        Ok(reply) if reply.ok => {
            let Ticket { url, token, expires_at } = serde_json::from_value(reply.data).map_err(|_| NoTicket::Later)?;
            Ok(RelayGrant { url, token, expires_at, pins })
        }
        Ok(reply) if matches!(reply.status, 402 | 403 | 404 | 409 | 422) => Err(NoTicket::Never),
        // Signed out in the middle of the call.
        Err(AppError::NotPaired) => Err(NoTicket::Never),
        _ => Err(NoTicket::Later),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_switch_for_everybody_ends_the_translated_streams() {
        let no = |status, code: &str, feature: &str| AccountReply::from_answer(status, serde_json::json!({"message": "Off.", "code": code, "feature": feature}), None);
        assert!(is_turned_off(&no(403, "turned_off", "madad")));
        for (status, code, feature) in [(403, "turned_off", "call_checks"), (403, "feature_not_in_plan", "madad"), (503, "turned_off", "madad"), (404, "not_found", "")] {
            assert!(!is_turned_off(&no(status, code, feature)), "{status} {code} {feature}");
        }
        assert!(!is_turned_off(&AccountReply::from_answer(200, serde_json::json!({"code": "turned_off", "feature": "madad"}), None)));
    }

    #[test]
    fn each_side_is_translated_into_what_the_record_shows_it_in() {
        let side = |language: Option<&str>, chosen: bool, into: &str| EarSide { language: language.map(str::to_string), chosen, into: into.into() };
        let rows = [
            // Our user reads Urdu and picked Arabic for the call: nobody knows what he speaks himself.
            (("ur", Some("ar"), true), Some((side(None, false, "ar"), side(Some("ar"), true, "ur")))),
            // The same from the settings for all recordings: a hint, other words are heard too.
            (("ur", Some("ar"), false), Some((side(None, false, "ar"), side(Some("ar"), false, "ur")))),
            (("en", Some("en"), true), Some((side(Some("en"), true, "en"), side(Some("en"), true, "en")))),
            // Nobody knows theirs: a line in another language than his is shown in his, on both sides.
            (("ur", None, false), Some((side(None, false, "ur"), side(None, false, "ur")))),
            // The engine's own translations are never in French, and never said to be.
            (("ur", Some("fr"), true), None),
            (("fr", Some("ur"), true), None),
        ];
        for ((reads, speaks, is_picked), expected) in rows {
            let got = translated(reads, speaks, is_picked).map(|languages| (languages.me, languages.them));
            assert_eq!(got, expected, "reads {reads}, the call speaks {speaks:?}, picked: {is_picked}");
        }
    }
}
