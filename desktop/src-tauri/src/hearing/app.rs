//! What the second hearing of a call needs of this app (`madad::call::Here`), and a change of its languages
//! (`madad::languages::Around`).

use std::path::PathBuf;
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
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
use crate::audio::sleep::{Reading, SleepClock, SystemClock};
use crate::audio::types::Channel;
use crate::error::{AppError, AppResult};
use crate::madad::call::{Here, Person, Spoken};
use crate::madad::languages::{self, Around, By, Pair, Since};
use crate::my_account::AccountReply;
use crate::net::api::{ApiClient, EarSide};
use crate::smoke::stands::made_up_recording;
use crate::stt::heard::{Languages, ears};

/// The app itself, and what it knows of the file of the call at the server.
pub struct App(pub AppHandle, pub Arc<Mutex<Choice>>);

impl Here for App {
    fn recording(&self) -> Option<Arc<str>> {
        let info = self.0.state::<AppState>().capture.info()?;
        (info.mode == RecordingMode::Call).then(|| info.client_ref.into())
    }

    fn session(&self, recording: &str) -> Option<String> {
        self.0.state::<AppState>().session_link.lock().unwrap_or_else(|p| p.into_inner()).session_for(recording)
    }

    fn spoken(&self, recording: &str) -> Option<Spoken> {
        self.pair(recording).map(|pair| spoken(&pair, languages::heard_of_us(recording)))
    }

    fn names_language(&self, recording: &str) -> Option<bool> {
        // The made-up call has no stream: its lines come with their language.
        if made_up_recording().is_some() { Some(true) } else { self.0.state::<AppState>().live.names_languages(recording) }
    }

    fn ticket(&self, session: String, person: Person) -> BoxFuture<'static, Result<RelayGrant, NoTicket>> {
        let state = self.0.state::<AppState>();
        let pins = crate::assist::relay_pins(state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_ref());
        let api = state.api();
        let choice = self.1.clone();
        // As they are now: with the ticket after a change of language the server hears of it.
        let recording = self.recording();
        let now = recording.as_deref().and_then(|recording| self.spoken(recording));
        let names = recording.as_deref().and_then(|recording| self.names_language(recording)) == Some(true);
        {
            let mut choice = choice.lock().unwrap_or_else(PoisonError::into_inner);
            choice.speak(now);
            choice.names(names);
        }
        Box::pin(async move { ticket(&api.map_err(|_| NoTicket::Later)?, &session, &person, &choice, pins).await })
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
                .map(|languages| also_heard(languages, languages::heard_of_us(recording)))
        });
        ears().translate(languages);
    }

    fn opens_again(&self, recording: &str) {
        // The wait after the no is over for the streams after this one too.
        self.translate(Some(recording));
        let (app, recording) = (self.0.clone(), recording.to_string());
        tauri::async_runtime::spawn(async move {
            let state = app.state::<AppState>();
            state.live.translates_again(&recording).await;
        });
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
        && state.recording_language.of(recording).is_some_and(|language| language.is_some())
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
            // As [`languages::picked_now`] has it once the new ear hears.
            let ours = languages::heard_of_us(&recording).filter(|_| pair.ours().is_none());
            let languages = translated(&pair.reads, pair.speaks.as_deref(), is_picked).map(|languages| also_heard(languages, ours));
            let changed = state.live.speaks(&recording, pair.speaks, languages).await?;
            Ok(changed.map_or_else(Since::default, |changed| Since { at_ms: changed.at_ms.filter(|_| changed.hears()), waits: Some(Box::new(changed)) }))
        })
    }

    fn hears_us(&self, recording: &str, language: &str) {
        if languages::heard_of_us(recording).as_deref() == Some(language) {
            return;
        }
        languages::heard_of_us_now(recording, Some(language));
        // The state of the call shows nothing of it, so nobody else tells the server.
        self.translate(Some(recording));
        crate::madad::languages_known();
    }

    fn heard_of_us(&self, recording: &str) -> Option<String> {
        languages::heard_of_us(recording)
    }

    fn picks_again(&self, recording: &str, pair: &Pair) {
        if languages::picked_now(recording, pair) {
            self.translate(Some(recording));
            crate::madad::languages_known();
        }
    }

    fn keeps(&self, recording: &str, pair: &Pair, by: By, at_ms: Option<u64>) {
        let state = self.0.state::<AppState>();
        let before = self.pair(recording);
        languages::reads_now(recording, &pair.reads);
        languages::picked_now(recording, pair);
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
        // tells the live engine, nor the server.
        if before.is_some_and(|before| before.shown() == pair.shown()) {
            self.translate(Some(recording));
            crate::madad::languages_known();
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
    let side = |language: Option<&str>, into: String| EarSide { language: language.map(str::to_string), chosen: is_picked && language.is_some(), into, speaks: None };
    let pair = Pair { reads: reads.to_string(), speaks: speaks.map(str::to_string) };
    Some(Languages { me: side(pair.ours(), into(speaks.unwrap_or(reads))?), them: side(speaks, into(reads)?) })
}

/// What a ticket says about the two languages (pure): what our user was `heard` to speak, else what is known of him.
pub fn spoken(pair: &Pair, heard: Option<String>) -> Spoken {
    Spoken { me: heard.or_else(|| pair.ours().map(str::to_string)), them: pair.speaks.clone() }
}

/// `languages` with what our user was `heard` to speak, for the server's switch alone (pure).
fn also_heard(mut languages: Languages, heard: Option<String>) -> Languages {
    languages.me.speaks = heard;
    languages
}

/// The same for a call that is read only: its record has both sides exactly so (`madad::read_now`), and nobody picks a
/// language for it alone. Nobody listens for the language of such a call either, so the server is told that nobody knows it: it
/// can go on in another one than it is set to (docs/MADAD_API.md, MX-42).
pub fn read_only_translated(recording: &str, speaks: Option<&str>) -> Option<Languages> {
    translated(&languages::reads(recording), speaks, false).map(|languages| also_heard(languages, Some("auto".into())))
}

/// What the app knows of the choices of a file in one call. Our user may move the call on the website too, so a pick that is
/// told a second time, because its answer was lost, says on top of which choice it was made, and how long ago
/// (docs/MADAD_API.md, `file_v` and `file_ms`): of the pick and a move the server then keeps the newer one. The first time a
/// pick counts in any case: it is the newest.
#[derive(Default)]
pub struct Choice {
    session: String,
    /// The number of the choice in the server's last answer. `None`: this server names none.
    number: Option<u64>,
    /// The files that were told since then, in this order, without an answer. Any of them may count at the server.
    lost: Vec<Option<String>>,
    /// The pick that the server has to hear of.
    pick: Option<Pick>,
    /// `langs`: what each side speaks, `null` when nobody has said it. The server gives a ticket only for languages that are open.
    langs: Option<Value>,
    /// The captions don't name the language of a line ([`Here::names_language`]).
    is_unheard: bool,
}

struct Pick {
    file: Option<String>,
    since: Reading,
    /// It was told before, and no answer came.
    is_again: bool,
}

/// Which file the server has for the call, beside a ticket.
#[derive(Deserialize)]
struct Chosen {
    file_id: Option<String>,
    file_v: Option<u64>,
}

impl Choice {
    /// The two languages of the call as they are now.
    pub fn speak(&mut self, now: Option<Spoken>) {
        self.langs = now.map(|Spoken { me, them }| json!({"me": me, "them": them}));
    }

    /// Whether the captions name the language of each line now. If not, nobody knows what our user speaks, as on the phone.
    pub fn names(&mut self, names: bool) {
        self.is_unheard = !names;
    }

    /// `body` with the languages, when they are known at all.
    fn with_langs(&self, mut body: Value) -> Value {
        if let Some(langs) = &self.langs {
            body["langs"] = langs.clone();
            if self.is_unheard {
                body["langs"]["me"] = Value::Null;
            }
        }
        body
    }

    /// What the server is asked with for this person.
    fn asks(&mut self, session: &str, person: &Person, now: Reading) -> Value {
        if self.session != session {
            *self = Self { session: session.into(), number: Some(0), langs: self.langs.take(), is_unheard: self.is_unheard, ..Self::default() };
        }
        let Some(file) = file_of(person) else { return json!({}) };
        match &mut self.pick {
            Some(pick) if pick.file == file => pick.is_again = true,
            _ => self.pick = Some(Pick { file: file.clone(), since: now, is_again: false }),
        }
        self.tells(file, now)
    }

    /// The server does not have the person of this pick: nobody is told in their place. It is the same pick, so a move that
    /// came after it stays.
    fn nobody(&mut self, now: Reading) -> Value {
        // Told for the first time it can't count there. Before, that person was perhaps still there.
        if !self.pick.as_ref().is_some_and(|pick| pick.is_again) {
            self.lost.pop();
        }
        self.tells(None, now)
    }

    fn tells(&mut self, file: Option<String>, now: Reading) -> Value {
        let told = self.pick.as_ref().filter(|pick| pick.is_again).map(|pick| now.since(pick.since).as_millis() as u64);
        if self.lost.last() != Some(&file) && (told.is_none() || !self.lost.contains(&file)) {
            self.lost.push(file.clone());
        }
        match (told, self.number) {
            (Some(ago_ms), Some(number)) => json!({"file_id": file, "file_v": number, "file_ms": ago_ms}),
            _ => json!({"file_id": file}),
        }
    }

    /// The server gave a ticket for this person. `Some`: it left the pick alone for an older one of ours whose answer was
    /// lost, or for a move on the website to that same file. Then it has to be asked once more, with this: it names the choice
    /// that counts now, so a server that knows when that one was made says which it is, and any other lets the pick count.
    fn heard(&mut self, person: &Person, now: Chosen, at: Reading) -> Option<Value> {
        let most = self.number.map(|number| number + self.lost.len() as u64);
        let is_ours = self.lost.contains(&now.file_id) && now.file_v.is_some() && now.file_v <= most;
        let left = file_of(person).filter(|file| is_ours && *file != now.file_id);
        (self.number, self.lost) = (now.file_v, Vec::new());
        if left.is_none() {
            self.pick = None;
        }
        left.map(|file| self.tells(file, at))
    }
}

/// The file that is picked with this person; `None`: nothing was picked.
fn file_of(person: &Person) -> Option<Option<String>> {
    match person {
        Person::AsBefore => None,
        Person::Nobody => Some(None),
        Person::Is(id) => Some(Some(id.clone())),
    }
}

/// `POST /api/madad/calls/{session}/ticket` (docs/MADAD_API.md): the ticket with which this call goes to the relay, and with
/// it the file of the person our user picked. When the server does not have that person (deleted a moment ago, or shared
/// with him no more), the call goes on without a file: it never loses its second hearing for that.
pub async fn ticket(api: &ApiClient, session: &str, person: &Person, choice: &Mutex<Choice>, pins: Vec<String>) -> Result<RelayGrant, NoTicket> {
    let path = format!("madad/calls/{session}/ticket");
    let choice = || -> MutexGuard<'_, Choice> { choice.lock().unwrap_or_else(PoisonError::into_inner) };
    let is_unknown = |reply: &AccountReply| reply.status == 422 || reply.code.as_deref() == Some("file_not_found");
    let mut person = person.clone();
    let mut body = choice().asks(session, &person, SystemClock.read());
    loop {
        let (asks, is_unheard) = {
            let choice = choice();
            (choice.with_langs(body), choice.is_unheard)
        };
        let asked_at = Instant::now();
        let answer = api.account_request("POST", &path, &asks).await;
        if matches!(person, Person::Is(_)) && answer.as_ref().is_ok_and(is_unknown) {
            person = Person::Nobody;
            body = choice().nobody(SystemClock.read());
            continue;
        }
        match &answer {
            // Nobody knows the language because no translated stream hears the call: they are what it waits for.
            Ok(reply) if is_unheard && not_open(reply) == Some(NoTicket::NotKnown) => {}
            Ok(reply) if not_open(reply).is_some() => ears().not_open(asked_at),
            Ok(reply) if is_turned_off(reply) => ears().turned_off(Instant::now()),
            _ => {}
        }
        let now = answer.as_ref().ok().and_then(|reply| Chosen::deserialize(&reply.data).ok());
        let given = read(answer, pins.clone());
        // After that nothing is lost any more, so it is asked at most once again.
        if given.is_ok()
            && let Some(left) = now.and_then(|now| choice().heard(&person, now, SystemClock.read()))
        {
            body = left;
            continue;
        }
        return given;
    }
}

/// Whether Madad in calls is switched off (pure): for everybody, or for the language of this call. A part that is off for this
/// person or not in the plan ends no stream that runs.
fn is_turned_off(reply: &AccountReply) -> bool {
    (reply.status, reply.code.as_deref(), reply.feature.as_deref()) == (403, Some("turned_off"), Some("madad"))
}

/// The no for the language of this call alone (pure): it is not open, or nobody knows it yet.
fn not_open(reply: &AccountReply) -> Option<NoTicket> {
    match reply.reason.as_deref().filter(|_| is_turned_off(reply))? {
        "language" => Some(NoTicket::NotOpen),
        "language_unknown" => Some(NoTicket::NotKnown),
        _ => None,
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
    if let Ok(reply) = &answer
        && let Some(no) = not_open(reply)
    {
        return Err(no);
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
    fn a_call_that_is_only_read_never_says_that_its_language_is_known() {
        for speaks in [Some("en"), Some("ur"), None] {
            let reads = languages::reads("read-only-1");
            let (now, plain) = (read_only_translated("read-only-1", speaks).unwrap(), translated(&reads, speaks, false).unwrap());
            assert_eq!(now.me.speaks.as_deref(), Some("auto"), "{speaks:?}");
            assert_eq!((EarSide { speaks: None, ..now.me }, now.them), (plain.me, plain.them), "the engine is asked as before: {speaks:?}");
        }
    }

    /// The first time a pick says nothing of a number or a time. Told again, it says how long ago it was made, with the time
    /// the computer slept in between, also when nobody is told in place of a person who is gone.
    #[test]
    fn a_pick_told_again_says_how_long_ago_it_was_made() {
        let at = |awake_s: u64, asleep_s: u64| Reading { awake_ns: awake_s * 1_000_000_000, asleep_ns: asleep_s * 1_000_000_000 };
        let (mut choice, james) = (Choice::default(), Person::Is("p_james".into()));
        assert_eq!(choice.asks("s-1", &james, at(10, 0)), json!({"file_id": "p_james"}));
        assert_eq!(choice.asks("s-1", &james, at(12, 0)), json!({"file_id": "p_james", "file_v": 0, "file_ms": 2_000}));
        assert_eq!(choice.asks("s-1", &james, at(15, 600)), json!({"file_id": "p_james", "file_v": 0, "file_ms": 605_000}));
        assert_eq!(choice.nobody(at(16, 600)), json!({"file_id": null, "file_v": 0, "file_ms": 606_000}));
        // Another pick, and another call: each begins at its own moment.
        assert_eq!(choice.asks("s-1", &Person::Nobody, at(20, 600)), json!({"file_id": null}));
        assert_eq!(choice.asks("s-1", &Person::Nobody, at(21, 600)), json!({"file_id": null, "file_v": 0, "file_ms": 1_000}));
        assert_eq!(choice.asks("s-2", &Person::Nobody, at(30, 600)), json!({"file_id": null}));
    }

    /// What our user was heard to speak counts more than what follows from the languages of the call, and nothing at all is said
    /// when nobody knows it. The engine is asked as before.
    #[test]
    fn a_ticket_and_the_streams_say_what_our_user_was_heard_to_speak() {
        let pair = |reads: &str, speaks: Option<&str>| Pair { reads: reads.into(), speaks: speaks.map(str::to_string) };
        let says = |me: Option<&str>, them: Option<&str>| Spoken { me: me.map(str::to_string), them: them.map(str::to_string) };
        for (pair, heard, expected) in [
            (pair("ur", Some("en")), None, says(None, Some("en"))),
            (pair("ur", Some("en")), Some("en"), says(Some("en"), Some("en"))),
            (pair("en", Some("en")), None, says(Some("en"), Some("en"))),
            (pair("en", Some("en")), Some("ur"), says(Some("ur"), Some("en"))),
            (pair("en", None), Some("ur"), says(Some("ur"), None)),
        ] {
            assert_eq!(spoken(&pair, heard.map(str::to_string)), expected, "{pair:?}, heard: {heard:?}");
            let before = translated(&pair.reads, pair.speaks.as_deref(), true).expect("languages the engine writes");
            let now = also_heard(before.clone(), heard.map(str::to_string));
            assert_eq!(now.me.speaks.as_deref(), heard);
            assert_eq!((now.me.language, now.me.chosen, now.me.into, now.them), (before.me.language, before.me.chosen, before.me.into, before.them), "the engine is asked as before");
        }
    }

    #[test]
    fn each_side_is_translated_into_what_the_record_shows_it_in() {
        let side = |language: Option<&str>, chosen: bool, into: &str| EarSide { language: language.map(str::to_string), chosen, into: into.into(), speaks: None };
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
