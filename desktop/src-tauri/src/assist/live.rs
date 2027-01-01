//! A Live Assist session as the app runs it (docs/API_ASSIST.md 1.9.0-g, L4): `assist_start` starts the recording
//! first (with captions, whose turns feed the relay), then the server session linked to it, then the relay connection
//! pinned with `relay_pins`; it sends the prep as the first `context_update` and opens the `assist` card window. What
//! the relay sends reaches the card as `assist:message` ([`super::card`]); final turns go to the server every 5 s or
//! 10 at a time. `assist_end` ends the server session and stops the recording. A scheduled prep is armed 2 minutes
//! before its time and waits up to 10 minutes: a call recording that starts meanwhile starts its session.

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::time::{Duration, Instant};

use chrono::{DateTime, Utc};
use serde::Deserialize;
use tauri::{AppHandle, Emitter, Manager};

use super::card::{self, Budget, Card, Snapshot, TurnBatch};
use super::client::{AssistEvent, EndReason};
use super::protocol::{Brief, ClientMessage, ContextUpdate, Document, ServerMessage, Settings};
use super::session::{self, AssistStarted};
use super::turns::TurnFeeder;
use super::{Running, Taken};
use crate::error::{AppError, AppResult};
use crate::net::models::{AssistStartAnswer, AssistStartRequest, Prep};

/// The card window (built like the other floating panels, hidden from screen sharing by the privacy service).
pub const WINDOW: &str = crate::privacy::ASSIST;
/// A scheduled prep is armed this long before its time.
pub const ARM_EARLY: Duration = Duration::from_secs(120);
/// How often the card hears the assist time left.
const BUDGET_EVERY: Duration = Duration::from_secs(60);

/// A prep armed for its meeting: from `armed_at` until `until` (the server's `armed_until`, else 10 minutes after its
/// time), with the app and the person it names, if any.
#[derive(Clone, PartialEq, Eq)]
pub struct Armed {
    pub prep_id: String,
    pub title: String,
    pub at: DateTime<Utc>,
    pub armed_at: DateTime<Utc>,
    pub until: DateTime<Utc>,
    /// A meeting app the prep names (`zoom`, `google_meet`, `whatsapp`…).
    pub app: Option<&'static str>,
    /// The person the prep is with (`counterpart`).
    pub person: Option<String>,
}

/// What people wrote stays out of logs.
impl std::fmt::Debug for Armed {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Armed").field("prep_id", &self.prep_id).field("until", &self.until).field("app", &self.app).finish_non_exhaustive()
    }
}

/// The meeting apps a prep can name, as the recording's source app reads (WhatsApp's three apps are one).
const APPS: [(&str, &[&str]); 9] = [
    ("google_meet", &["google meet", "meet.google"]),
    ("zoom", &["zoom"]),
    ("microsoft_teams", &["microsoft teams", "teams"]),
    ("whatsapp", &["whatsapp"]),
    ("skype", &["skype"]),
    ("slack", &["slack"]),
    ("telegram", &["telegram"]),
    ("signal", &["signal"]),
    ("discord", &["discord"]),
];

fn words(text: &str) -> Vec<String> {
    text.to_lowercase().split(|c: char| !c.is_alphanumeric() && c != '.').filter(|w| !w.is_empty()).map(str::to_string).collect()
}

/// The meeting app a prep names in its title, company, counterpart or instructions, if exactly one (pure).
pub fn named_app(prep: &Prep) -> Option<&'static str> {
    let text = format!(" {} ", words(&[prep.title.as_str(), &prep.company, &prep.counterpart, &prep.instructions].join(" ")).join(" "));
    let named: Vec<&'static str> = APPS.iter().filter(|(_, names)| names.iter().any(|n| text.contains(&format!(" {n} ")))).map(|(key, _)| *key).collect();
    (named.len() == 1).then(|| named[0])
}

fn same_app(named: &str, source_app: &str) -> bool {
    if named == "whatsapp" { source_app.starts_with("whatsapp") } else { named == source_app }
}

/// Honorifics and titles that say nothing about who someone is.
const HONORIFICS: [&str; 22] = [
    "mr", "mrs", "ms", "miss", "mx", "dr", "sir", "madam", "madame", "prof", "professor", "engr", "eng", "sahib", "sahab", "saab", "sb", "mian", "janab", "begum", "hafiz", "haji",
];

/// The name words of a name (pure): no honorifics or titles, only words of 3 letters or more.
pub fn name_words(name: &str) -> Vec<String> {
    words(name).into_iter().map(|w| w.trim_end_matches('.').to_string()).filter(|w| w.chars().count() >= 3 && !HONORIFICS.contains(&w.as_str())).collect()
}

/// The caller is the prep's person (pure): the prep's name word is the caller's; with two name words or more, all of
/// them (the full name), so a shared family or company word is never enough.
pub fn same_person(person: &str, caller: &str) -> bool {
    let (wanted, heard) = (name_words(person), name_words(caller));
    !wanted.is_empty() && wanted.iter().all(|w| heard.contains(w))
}

impl Armed {
    pub fn from_prep(prep: &Prep, at: DateTime<Utc>, armed_at: DateTime<Utc>, until: DateTime<Utc>) -> Self {
        let person = Some(prep.counterpart.trim().to_string()).filter(|p| !p.is_empty());
        Armed { prep_id: prep.id.clone(), title: prep.title.clone(), at, armed_at, until, app: named_app(prep), person }
    }
}

/// A recording that just started, as arming sees it.
#[derive(Clone, Copy, Debug)]
pub struct CallStart<'a> {
    pub mode: crate::audio::RecordingMode,
    pub started_at: DateTime<Utc>,
    pub source_app: &'a str,
    /// Who it is with, once its window's title says.
    pub caller: Option<&'a str>,
}

/// What the armed preps do with a recording that started (pure). Live Assist never starts by itself: a call that
/// may be a prep's meeting gets the card's question; matching only chooses which prep it offers.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Arming {
    /// No prep's meeting: a voice note, or a call that began before any prep was armed or after its time.
    Nothing,
    /// The card asks about this prep.
    Offer(String),
    /// A prep names a person and the caller is not known yet: asked again in a moment, to offer the right prep.
    Wait,
}

/// A recording a prep's window holds: a call that started while it was armed.
fn in_window(armed: &Armed, call: &CallStart<'_>) -> bool {
    call.mode == crate::audio::RecordingMode::Call && call.started_at >= armed.armed_at && call.started_at <= armed.until
}

/// How well a prep matches the call (pure): its app and its person count; one that does not match counts against it.
fn score(armed: &Armed, call: &CallStart<'_>) -> i32 {
    let app = armed.app.map_or(0, |a| if same_app(a, call.source_app) { 2 } else { -2 });
    let person = match (armed.person.as_deref(), call.caller) {
        (Some(p), Some(c)) => {
            if same_person(p, c) { 3 } else { -3 }
        }
        _ => 0,
    };
    app + person
}

/// Which prep the card offers for a recording that started (pure): the best match among the preps whose window holds
/// it, the one scheduled nearest the call on a tie. While a prep names a person and the caller is not known, it waits
/// (`late` ends the wait: the offer goes with what is known).
pub fn decide(armed: &[Armed], call: &CallStart<'_>, late: bool) -> Arming {
    let candidates: Vec<&Armed> = armed.iter().filter(|a| in_window(a, call)).collect();
    if candidates.is_empty() {
        return Arming::Nothing;
    }
    if !late && call.caller.is_none() && candidates.iter().any(|a| a.person.is_some()) {
        return Arming::Wait;
    }
    let best = candidates.iter().max_by_key(|a| (score(a, call), -(a.at - call.started_at).num_seconds().abs()));
    best.map_or(Arming::Nothing, |a| Arming::Offer(a.prep_id.clone()))
}

/// The card's question for a prep (it starts nothing by itself): "Start Live Assist for <prep title>?", naming the
/// caller when known, with the recording it is about.
pub fn offer_message(armed: &Armed, caller: Option<&str>, client_ref: &str) -> serde_json::Value {
    let title = armed.title.trim();
    // The name in the line, never in the prep's title: named first, then the title put in.
    let question = if title.is_empty() { crate::words::named("Start Call Assistant for this call?") } else { crate::words::named("Start Call Assistant for :title?").replacen(":title", title, 1) };
    serde_json::json!({"type": "offer", "prep_id": armed.prep_id, "title": armed.title, "caller": caller, "question": question, "client_ref": client_ref})
}

/// When a prep scheduled for `at` is armed (pure).
pub fn arm_at(at: DateTime<Utc>) -> DateTime<Utc> {
    at - chrono::Duration::from_std(ARM_EARLY).unwrap_or_default()
}

/// Ids in paths are the server's ids: letters, digits, `-` and `_`, at most 64 (pure).
pub fn valid_id(id: &str) -> bool {
    !id.is_empty() && id.len() <= 64 && id.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_')
}

/// `id` when it is one ([`valid_id`]); else the line that it can't be found, in the assistant's name now.
pub(super) fn checked(id: &str) -> AppResult<&str> {
    if valid_id(id) { Ok(id) } else { Err(AppError::msg(crate::words::named("That Call Assistant item can't be found."))) }
}

/// Live Assist lets the words go: a call's session releases the recording's stream (it lingers for captions); a
/// practice's run ends at once, its microphone with it.
/// Session `id` stops listening: the stream goes on only for what else wants it, and the recording's captions get their
/// own terms and turn silence back (V23-32).
fn release_stream(app: &AppHandle, id: &str) {
    let state = app.state::<crate::AppState>();
    state.stream.release(app, crate::stt::one_stream::Feature::Assist);
    state.stream.end_practice(app);
    state.live.terms.session_ended(id);
}

/// The server answered session `id`'s end (`result`; already ended there counts too): a captions token asked for from
/// now on has the recording's plain terms (V23-32). Until then, and for good when the server couldn't be told, a
/// captions stream asked for meanwhile still gets the restore when it begins.
fn end_answered(app: &AppHandle, id: &str, result: &AppResult<()>) {
    let answered = match result {
        Ok(()) => true,
        Err(e) => e.code() == Some("session_ended"),
    };
    if answered {
        app.state::<crate::AppState>().live.terms.end_answered(id);
    }
}

/// Whether a captions stream may ask the session `answer` started for its names (pure): only one beside a recording
/// (its start's `captions` an object; one that can never bring names never asks, each ask being a whole token with a
/// new speech key), and only on the relay (in HTTP mode a token's `http` block is the connection's own, its address and
/// mode, which only its own refresh takes).
pub fn asks_for_names(answer: &AssistStartAnswer) -> bool {
    answer.captions.as_ref().is_some_and(|captions| captions.is_object()) && !session::uses_http(answer)
}

/// Asks session `id` for its names for the recording's captions (V23-32): a fresh session token, whose plan goes to
/// `on_plan` and whose `captions` block to `on_captions`, in the background. A captions stream of its recording that
/// begins on AssemblyAI before the session brought any asks ([`asks_for_names`]), so the restore is known however soon
/// the session ends.
fn names_asker(app: &AppHandle, id: &str, on_plan: session::OnPlan, on_captions: session::OnCaptions) -> crate::stt::terms::AskNames {
    let (app, id) = (app.clone(), id.to_string());
    Arc::new(move || {
        let (app, id, on_plan, on_captions) = (app.clone(), id.clone(), on_plan.clone(), on_captions.clone());
        tauri::async_runtime::spawn(async move {
            let answer = match app.state::<crate::AppState>().api() {
                Ok(api) => api.assist_token(&id).await,
                Err(e) => Err(e),
            };
            match answer {
                Ok(answer) => {
                    if let Some(plan) = answer.plan.clone() {
                        on_plan(plan);
                    }
                    on_captions(answer.captions.as_ref());
                }
                Err(e) => eprintln!("[echoledger] asking a Live Assist session for its names for the captions: {}", e.code().unwrap_or("error")),
            }
        });
    })
}

/// Practice can't start while a call records (it hears the microphone alone) or without the microphone.
pub const PRACTICE_DURING_RECORDING: &str = "Practice starts when nothing is recording. Stop the recording first.";
pub const PRACTICE_NO_MICROPHONE: &str = "The microphone is off for EchoLedger, so practice can't hear you. Allow it in your computer's privacy settings.";

/// Why a practice can't start now (pure); none for a call's session.
pub fn practice_refusal(practice: bool, recording: bool, microphone_denied: bool) -> Option<&'static str> {
    if !practice {
        None
    } else if recording {
        Some(PRACTICE_DURING_RECORDING)
    } else if microphone_denied {
        Some(PRACTICE_NO_MICROPHONE)
    } else {
        None
    }
}

/// Whether a relay error answers the practice's `practice_next` that waits (`asked`, its `seq`) (pure): a question
/// already on its way (`practice_busy`), one naming its `seq`, or one naming nothing and no suggestion while a question
/// is awaited (the relay couldn't write it). A suggestion's error never does.
pub fn answers_practice_next(error: &super::protocol::RelayError, asked: Option<u64>) -> bool {
    if error.code == "practice_busy" {
        return true;
    }
    let Some(asked) = asked else { return false };
    match error.in_reply_to {
        Some(seq) => seq == asked,
        None => error.suggestion_id.is_none(),
    }
}

/// Whether the relay's `ready` asks a practice's first question now (pure): a practice that hasn't asked yet.
pub fn practice_asks_first(practice: bool, begun: bool, kinds: bool) -> bool {
    // A relay that takes the beginner practice (V23-23) waits for the card: the person picks the level first.
    practice && !begun && !kinds
}

/// How the relay asks in a practice (V23-23, `settings.practice_level`): Gentle (the default the first time), Real,
/// Tough.
pub const PRACTICE_LEVELS: [&str; 3] = ["gentle", "real", "tough"];

/// The relay takes the beginner practice (pure): its `ready.features` lists `prep` and `practice_feedback` (it is sent
/// the prep and the practice messages only then).
pub fn takes_practice_kinds(features: Option<&[String]>) -> bool {
    features.is_some_and(|f| f.iter().any(|x| x == "prep") && f.iter().any(|x| x == "practice_feedback"))
}

/// Show on my phone's flag (V23-33): the card's ⋯ menu offers it, and Settings has Let my phone press Help me now.
pub const PHONE_FLAG: &str = "ca_phone_view";

/// The relay takes Show on my phone (pure, 1.10.4): its `ready.features` lists `companion`.
pub fn takes_companion(features: Option<&[String]>) -> bool {
    features.is_some_and(|f| f.iter().any(|x| x == "companion"))
}

/// Show on my phone pressed on the card (pure): the offer, or its end (`on: false`), with Let my phone press Help me
/// now as set; none to a relay that doesn't take it. An offer needs `ca_phone_view` (`flag`); its end never does, so a
/// phone shown before the flag went off can always be stopped. What the person chose is kept for a relay that loses it.
pub fn phone_offer(phone: &mut super::Phone, on: bool, allow: bool, flag: bool) -> Option<ClientMessage> {
    if !phone.takes || (on && !flag) {
        return None;
    }
    phone.on = on;
    Some(ClientMessage::CompanionOffer { on, allow_companion_actions: allow })
}

/// The offer said again (pure), with Let my phone press Help me now as it is now: only while the session is offered
/// to the phone, on a relay that takes it, and `ca_phone_view` is on.
pub fn phone_offer_again(phone: super::Phone, allow: bool, flag: bool) -> Option<ClientMessage> {
    (flag && phone.takes && phone.on).then_some(ClientMessage::CompanionOffer { on: true, allow_companion_actions: allow })
}

/// The offer a `ready` sends again (pure): a relay that restarted (`resumed: false`) lost it with the session; one that
/// resumed keeps it.
pub fn phone_offer_on_ready(phone: super::Phone, resumed: bool, allow: bool, flag: bool) -> Option<ClientMessage> {
    if resumed { None } else { phone_offer_again(phone, allow, flag) }
}

/// `ca_phone_view` turned off during a call (pure): a session shown on the phone stops at once, once (`on: false`, the
/// phone's view closes); nothing is offered again after it. The stop goes only to a relay that takes it: one whose
/// latest `ready` dropped `companion` hears nothing, though the offer is cleared all the same.
pub fn phone_flag_off(phone: &mut super::Phone) -> Option<ClientMessage> {
    let was_on = std::mem::replace(&mut phone.on, false);
    (was_on && phone.takes).then_some(ClientMessage::CompanionOffer { on: false, allow_companion_actions: false })
}

/// A practice's settings for a relay that takes the beginner practice (pure): its level when chosen, the window's
/// language for the feedback's own words (`en` or `ur`), and language help on (Urdu, unless the prep chose Roman Urdu
/// or Arabic), so a hint carries the line that explains the question for Explain in Urdu (never the answer).
pub fn practice_settings(settings: &Settings, level: Option<&str>, window_language: &str) -> Settings {
    let help = settings.language_help.as_deref().filter(|h| *h != "off").unwrap_or("urdu");
    Settings {
        practice_level: level.map(str::to_string).or_else(|| settings.practice_level.clone()),
        ui_language: Some(if window_language == "ur" { "ur" } else { "en" }.to_string()),
        language_help: Some(help.to_string()),
        ..settings.clone()
    }
}

/// The relay message for one of the card's practice actions (pure): `answered` (I'm done, or a pause after speaking),
/// `retry` (Try again: the same question, no model call), `in_english` (Say it in Urdu first: the answer back as
/// simple English). `question_id`: the question they are for.
pub fn practice_message(kind: &str, question_id: Option<String>) -> Option<ClientMessage> {
    Some(match kind {
        "answered" => ClientMessage::PracticeAnswered { question_id },
        "retry" => ClientMessage::PracticeRetry,
        "in_english" => ClientMessage::PracticeInEnglish { question_id },
        _ => return None,
    })
}

/// A question that counts toward a practice of chosen questions (pure): a prepared one asked the first time; never a
/// follow-up, a question the relay wrote, or a Try again.
pub fn counts_as_chosen(question: &super::protocol::PracticeQuestion) -> bool {
    question.prepared && !question.follow_up && question.attempt <= 1
}

/// What the card hears of a question in a practice of chosen questions (pure): "Question n of m" counts the chosen
/// ones only (a follow-up keeps its question's number); without a limit, the relay's own numbers.
pub fn practice_numbers(limit: Option<u32>, count: u32, relay: (u32, u32)) -> (u32, u32) {
    match limit {
        Some(limit) => (count.clamp(1, limit.max(1)), limit),
        None => relay,
    }
}

/// A practice of chosen questions has asked them all (pure): its next question is its end, said here.
pub fn practice_finished_here(limit: Option<u32>, count: u32) -> bool {
    limit.is_some_and(|limit| count >= limit)
}

/// What a practice sends as `context_update.prep` (pure): Get ready's preparation; with Practice these again its
/// chosen questions only, in place of the prepared list (the relay asks them in order, with no model call); with
/// Practice this, the prepared list from that question on, the ones before it after the rest.
pub fn practice_prepared(prepared: Option<ContextUpdate>, chosen: Option<Vec<super::protocol::PreparedAnswer>>, first: Option<&str>) -> Option<ContextUpdate> {
    if let Some(questions) = chosen {
        let mut update = prepared.unwrap_or_default();
        update.prep = Some(super::protocol::PrepContext { questions, ..update.prep.unwrap_or_default() });
        return Some(update);
    }
    let mut update = prepared?;
    if let (Some(first), Some(prep)) = (first, update.prep.as_mut())
        && let Some(at) = prep.questions.iter().position(|q| q.q == first)
    {
        prep.questions.rotate_left(at);
    }
    Some(update)
}

/// Practice this's question (pure): the `n`th of Get ready's questions that have words, as the page lists them (and
/// as [`practice_first_line`] counts them), cut as the prepared answers' questions are; none when it isn't there.
pub fn prepared_question_at(prep: Option<&Prep>, n: usize) -> Option<String> {
    let questions = prep.and_then(understood)?.get("questions")?.as_array()?;
    let asked = questions.iter().filter_map(|q| q.get("q").and_then(|v| v.as_str()).map(str::trim).filter(|q| !q.is_empty())).nth(n)?;
    Some(cut_chars(asked, MAX_PREPARED_Q_CHARS))
}

/// The opening a client or boss meeting's practice rehearses first (pure): Get ready's, for a meeting that isn't an
/// interview; none without one.
pub fn rehearsed_opening(prep: Option<&Prep>) -> Option<String> {
    let prep = prep.filter(|p| p.meeting_type != "interview")?;
    let opening = prepared_context(Some(prep))?.prep?.opening;
    let opening = opening.trim();
    (!opening.is_empty()).then(|| opening.chars().take(1_500).collect())
}

/// The questions a practice of chosen questions asks (pure): at most 20, each question at most 300 characters and
/// its answer 1,500, the empty ones left out (the relay's limits on `prep.questions`).
pub fn practice_questions(questions: Vec<super::protocol::PreparedAnswer>) -> Vec<super::protocol::PreparedAnswer> {
    let cut = |text: &str, max: usize| text.trim().chars().take(max).collect::<String>();
    questions
        .into_iter()
        .map(|q| super::protocol::PreparedAnswer { q: cut(&q.q, 300), answer: cut(&q.answer, 1_500), kind: if q.kind.trim().is_empty() { "likely".into() } else { cut(&q.kind, 40) } })
        .filter(|q| !q.q.is_empty())
        .take(20)
        .collect()
}

/// The relay message for a button on the card (pure): `help_now`, `regenerate`, `shorter`, `formal`, `detailed` and
/// `humanize` (only to a relay that takes them, `controls`), `translate` (the latest suggestion, explained in Urdu,
/// whatever the prep's or the app's language), `cancel` (every shown one) or practice's `practice_next`.
pub fn send_message(kind: &str, controls: bool) -> Option<ClientMessage> {
    Some(match kind {
        "help_now" => ClientMessage::HelpNow { turn_id: None },
        "regenerate" => ClientMessage::Regenerate { suggestion_id: None },
        "shorter" => ClientMessage::Shorter { suggestion_id: None },
        "formal" => ClientMessage::Formal { suggestion_id: None },
        "detailed" if controls => ClientMessage::Detailed { suggestion_id: None },
        "humanize" if controls => ClientMessage::Humanize { suggestion_id: None },
        "translate" => ClientMessage::Translate { suggestion_id: None, language: "urdu".into() },
        "deeper" => ClientMessage::Deeper { suggestion_id: None },
        // Card v2's ⋯ › Explain the question in Roman Urdu or Arabic.
        "translate_roman_urdu" => ClientMessage::Translate { suggestion_id: None, language: "roman_urdu".into() },
        "translate_arabic" => ClientMessage::Translate { suggestion_id: None, language: "arabic".into() },
        "cancel" => ClientMessage::Cancel { suggestion_id: None },
        // Practice's Next question (V23-08).
        "practice_next" => ClientMessage::PracticeNext,
        _ => return None,
    })
}

/// What the person did with a suggestion, as the server takes it (pure).
pub fn feedback_action(action: &str) -> Option<&'static str> {
    ["used", "dismissed", "regenerated", "shorter", "formal", "detailed", "humanized", "translated"].into_iter().find(|a| *a == action)
}

/// The answer style and thinking level last chosen on the card, kept in the app's settings for the next call, and the
/// answer language chosen under this prep's boxes (kept for the prep).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Remembered {
    pub hint_level: Option<String>,
    pub thinking: Option<String>,
    pub answer_language: Option<String>,
}

pub const HINT_LEVELS: [&str; 4] = ["keywords", "outline", "full", "natural"];
pub const THINKING: [&str; 3] = ["less", "medium", "more"];
/// The answer languages a relay takes (1.9.0-t); `english` is its default.
pub const ANSWER_LANGUAGES: [&str; 4] = ["english", "roman_urdu", "urdu", "arabic"];
/// How many preps' answer languages are kept on this computer (the oldest go first).
pub const MAX_ANSWER_LANGUAGES: usize = 200;

impl Remembered {
    /// What is remembered for a start from `prep_id` (none: a call with no prep, which answers in English).
    pub fn of(settings: &crate::settings::Settings, prep_id: Option<&str>) -> Self {
        let known = |value: Option<&String>, all: &[&str]| value.cloned().filter(|v| all.contains(&v.as_str()));
        Remembered {
            hint_level: known(settings.assist_hint_level.as_ref(), &HINT_LEVELS),
            thinking: known(settings.assist_thinking.as_ref(), &THINKING),
            answer_language: known(prep_id.and_then(|id| settings.assist_answer_languages.get(id)), &ANSWER_LANGUAGES),
        }
    }
}

/// Keeps a prep's answer language (pure): none or English forgets it (English is the default); past
/// [`MAX_ANSWER_LANGUAGES`] the oldest preps go (a prep's id sorts by when it was made). A language a relay doesn't take
/// is refused.
pub fn keep_answer_language(kept: &mut std::collections::BTreeMap<String, String>, prep_id: &str, language: Option<&str>) -> AppResult<()> {
    if !valid_id(prep_id) {
        return Err(AppError::msg("That prep can't be found."));
    }
    match language.filter(|l| !l.is_empty()) {
        Some(l) if !ANSWER_LANGUAGES.contains(&l) => return Err(AppError::msg("That language isn't offered.")),
        None | Some("english") => {
            kept.remove(prep_id);
        }
        Some(l) => {
            kept.insert(prep_id.to_string(), l.to_string());
        }
    }
    while kept.len() > MAX_ANSWER_LANGUAGES {
        kept.pop_first();
    }
    Ok(())
}

/// The card's remembered style for a start (pure), and whether it is set back now: with card v2 the choices kept from
/// the old card go back to Natural once (thinking to its default), and a call with nothing remembered starts Natural;
/// without it, as they were.
pub fn card_style(remembered: Remembered, card_v2: bool, already_reset: bool) -> (Remembered, bool) {
    if !card_v2 {
        return (remembered, false);
    }
    if !already_reset {
        return (Remembered { hint_level: Some("natural".into()), thinking: None, answer_language: remembered.answer_language }, true);
    }
    let hint_level = remembered.hint_level.or_else(|| Some("natural".into()));
    (Remembered { hint_level, ..remembered }, false)
}

/// The settings as a relay takes them (pure): to one without the answer controls of 1.9.0-s, `natural` goes as `full`
/// and the thinking level and the answer language not at all.
/// `marked`: the relay announced `ready.key_words` and card v2 is on: it is asked to mark key words (`key_words:
/// "marked"`), in every settings send; never otherwise.
/// Every send says what the app shows itself (`app_features`, 1.10.1): the upgrade line, so a Go deeper the plan
/// doesn't give starts nothing.
pub fn for_relay(settings: &Settings, controls: bool, marked: bool) -> Settings {
    let key_words = marked.then(|| "marked".to_string());
    let app_features = super::protocol::app_features();
    if controls {
        return Settings { key_words, app_features, ..settings.clone() };
    }
    let hint_level = settings.hint_level.as_deref().map(|level| if level == "natural" { "full" } else { level }.to_string());
    Settings { hint_level, thinking: None, key_words, answer_language: None, app_features, ..settings.clone() }
}

/// What the relay's `ready` changes in what it is sent (pure): the person's settings whole again when the relay now
/// takes more of them (the answer controls, or marked key words for card v2), else nothing.
pub fn settings_after_ready(settings: &Settings, before: (bool, bool), after: (bool, bool)) -> Option<Settings> {
    let (now, was) = (for_relay(settings, after.0, after.1), for_relay(settings, before.0, before.1));
    (now != was).then_some(now)
}

/// The prep as the relay's `context_update.brief`, and its settings as the person chose them (pure): the prep's own
/// style, else (Start now, or a prep without one) the one the card last used; the thinking level the card last used,
/// else `less`; the answer language chosen under Get ready's boxes, else none (the relay's English).
///
/// Get ready (V23-22): Me's name and what the client asked for go in the brief; the boxes fill the old fields an older
/// relay reads (what is done and what is left, as Get ready split them) where the prep's own are empty; and Your
/// preparation goes first among the documents, for a relay without `prep` ([`prepared_context`] replaces it with
/// `context_update.prep` for one that has it).
pub fn first_context(prep: Option<&Prep>, mode: &str, remembered: &Remembered) -> ContextUpdate {
    let brief = prep.map(|p| {
        let understood = understood(p);
        let or_understood = |own: &str, key: &str| if own.trim().is_empty() { understood.map(|r| result_lines(r, key)).unwrap_or_default() } else { own.to_string() };
        Brief {
            meeting_type: p.meeting_type.clone(),
            title: p.title.clone(),
            counterpart: p.counterpart.clone(),
            company: p.company.clone(),
            goals: or_understood(&p.goals, "asked"),
            done: or_understood(&p.done, "done"),
            not_done: or_understood(&p.not_done, "not_done"),
            to_discuss: p.to_discuss.clone(),
            instructions: p.instructions.clone(),
            me_name: p.my_name.trim().to_string(),
            client_expects: understood.map(|r| result_lines(r, "asked")).unwrap_or_default(),
        }
    });
    // `context_update` replaces (1.9.0-n): the settings go whole, every field, every time.
    let settings = Settings {
        mode: Some(mode.to_string()),
        hint_level: Some(
            prep.map(|p| p.hint_level.clone())
                .filter(|level| HINT_LEVELS.contains(&level.as_str()))
                .or_else(|| remembered.hint_level.clone())
                .unwrap_or_else(|| "outline".into()),
        ),
        language_help: Some(prep.map_or("off", |p| p.language_help.as_str()).to_string()),
        assist: Some("on".into()),
        thinking: Some(remembered.thinking.clone().unwrap_or_else(|| "less".into())),
        key_words: None,
        // A practice's level and feedback language go once the relay says it takes them (its `ready`).
        practice_level: None,
        ui_language: None,
        answer_language: remembered.answer_language.clone(),
        app_features: None,
    };
    // The documents' extracted text (contract 1.9.0-m), after Your preparation, all within the relay's limits.
    let documents = prep.map(|p| documents_after(pack_document(p), &p.documents)).unwrap_or_default();
    ContextUpdate { brief, settings: Some(settings), documents: (!documents.is_empty()).then_some(documents), ..ContextUpdate::default() }
}

/// The relay's limits on Get ready's preparation (1.9.0-t): the pack's characters, the prepared answers, and each
/// question's and answer's characters.
pub const MAX_PACK_CHARS: usize = 20_000;
pub const MAX_PREPARED: usize = 20;
pub const MAX_PREPARED_Q_CHARS: usize = 300;
pub const MAX_PREPARED_ANSWER_CHARS: usize = 1_500;
/// The id and title of Your preparation as a document, for a relay without `prep`.
pub const PACK_DOCUMENT_ID: &str = "prep";
pub const PACK_DOCUMENT_TITLE: &str = "Your preparation";

fn cut_chars(text: &str, most: usize) -> String {
    text.char_indices().nth(most).map_or(text, |(at, _)| &text[..at]).to_string()
}

/// Get ready's result when it is there to use (a ready build, or one whose boxes changed since): none otherwise.
fn understood(prep: &Prep) -> Option<&serde_json::Value> {
    let build = prep.prep.as_ref().filter(|b| matches!(b.status.as_str(), "ready" | "stale"))?;
    build.result.as_ref().filter(|r| r.is_object())
}

/// One list of Get ready's result as plain lines (pure): its strings, and a `not_done` item with its state, reason and
/// date.
fn result_lines(result: &serde_json::Value, key: &str) -> String {
    let line = |value: &serde_json::Value| match value {
        serde_json::Value::String(text) => text.trim().to_string(),
        serde_json::Value::Object(item) => {
            let part = |k: &str| item.get(k).and_then(|v| v.as_str()).map(str::trim).filter(|v| !v.is_empty());
            let details: Vec<&str> = ["status", "reason", "date"].into_iter().filter_map(part).collect();
            match (part("item"), details.is_empty()) {
                (Some(what), true) => what.to_string(),
                (Some(what), false) => format!("{what} ({})", details.join(", ")),
                (None, _) => String::new(),
            }
        }
        _ => String::new(),
    };
    let lines: Vec<String> = result.get(key).and_then(|v| v.as_array()).map(|all| all.iter().map(line).filter(|l| !l.is_empty()).collect()).unwrap_or_default();
    cut_chars(&lines.join("\n"), MAX_PACK_CHARS)
}

/// Where a practice starts (V23-22): a prepared question ("Practice this", its place among Get ready's questions) or a
/// client meeting's opening. Said to the relay in the brief, which its practice questions are written from.
#[derive(Clone, Debug, Default, PartialEq, Eq, serde::Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct PracticeFrom {
    #[serde(default)]
    pub question: Option<usize>,
    #[serde(default)]
    pub opening: bool,
    /// Practice these again (V23-23): these questions only, in order, in place of the prepared list.
    #[serde(default)]
    pub questions: Option<Vec<super::protocol::PreparedAnswer>>,
}

/// Where the next practice starts: set by the start commands just before the start, which takes it (any start does,
/// so it never waits for a later one).
static PRACTICE_FROM: std::sync::Mutex<Option<PracticeFrom>> = std::sync::Mutex::new(None);

/// The next start's [`PracticeFrom`] (none: from the beginning).
pub fn practice_from(from: Option<PracticeFrom>) {
    *PRACTICE_FROM.lock().unwrap_or_else(|p| p.into_inner()) = from;
}

/// The brief's line saying where a practice starts (pure): its prepared question first (counted among the questions
/// that have words, as the page lists them), or the opening; none from the beginning, or for a question not there.
pub fn practice_first_line(prep: Option<&Prep>, from: &PracticeFrom) -> Option<String> {
    if let Some(n) = from.question {
        let questions = prep.and_then(understood)?.get("questions")?.as_array()?;
        let asked = questions.iter().filter_map(|q| q.get("q").and_then(|v| v.as_str()).map(str::trim).filter(|q| !q.is_empty())).nth(n)?;
        return Some(format!("Start the practice with this question: {}", cut_chars(asked, MAX_PREPARED_Q_CHARS)));
    }
    from.opening.then(|| "Start the practice by asking me to give my opening.".to_string())
}

/// Your preparation as the first document (pure), for a relay without `prep`: none before Get ready.
pub fn pack_document(prep: &Prep) -> Option<Document> {
    let build = prep.prep.as_ref().filter(|b| matches!(b.status.as_str(), "ready" | "stale"))?;
    let pack = build.pack.as_deref().map(str::trim).filter(|p| !p.is_empty())?;
    Some(Document { id: PACK_DOCUMENT_ID.into(), title: PACK_DOCUMENT_TITLE.into(), text: cut_chars(pack, MAX_DOCUMENT_CHARS), kind: None })
}

/// What a relay whose `ready.features` has `prep` gets once it is ready (pure): `context_update.prep` (Your
/// preparation, the prepared answers, the opening and the introduction, within its limits), and the documents again
/// without Your preparation, which it now reads from `prep`. None before Get ready.
pub fn prepared_context(prep: Option<&Prep>) -> Option<ContextUpdate> {
    let prep = prep?;
    let build = prep.prep.as_ref().filter(|b| matches!(b.status.as_str(), "ready" | "stale"))?;
    let pack = build.pack.as_deref().map(str::trim).filter(|p| !p.is_empty())?;
    let result = build.result.as_ref();
    let text = |key: &str| result.and_then(|r| r.get(key)).and_then(|v| v.as_str()).map(str::trim).unwrap_or_default().to_string();
    let questions = result
        .and_then(|r| r.get("questions"))
        .and_then(|q| q.as_array())
        .map(|all| {
            all.iter()
                .filter_map(|q| {
                    let field = |k: &str| q.get(k).and_then(|v| v.as_str()).map(str::trim).unwrap_or_default();
                    let (asked, answer) = (field("q"), field("answer"));
                    (!asked.is_empty() && !answer.is_empty()).then(|| super::protocol::PreparedAnswer {
                        q: cut_chars(asked, MAX_PREPARED_Q_CHARS),
                        answer: cut_chars(answer, MAX_PREPARED_ANSWER_CHARS),
                        kind: field("type").to_string(),
                    })
                })
                .take(MAX_PREPARED)
                .collect()
        })
        .unwrap_or_default();
    let context = super::protocol::PrepContext { pack: cut_chars(pack, MAX_PACK_CHARS), questions, opening: text("opening"), intro: text("intro") };
    Some(ContextUpdate { prep: Some(context), documents: Some(documents_within_limits(&prep.documents)), ..ContextUpdate::default() })
}

/// A client meeting's project as the relay's `memory` (pure, F4): the project's brief and its memory lines (pinned
/// first, as the server lists them), within the relay's 20,000 characters; none when the project has neither.
pub fn project_memory(workspace: &serde_json::Value) -> Option<String> {
    let data = workspace.get("data").filter(|d| d.is_object()).unwrap_or(workspace);
    let mut lines = Vec::new();
    if let Some(sections) = data.pointer("/brief/sections").and_then(|s| s.as_object()) {
        for (key, value) in sections {
            let label = key.replace('_', " ");
            match value {
                serde_json::Value::String(text) if !text.trim().is_empty() => lines.push(format!("{label}: {}", text.trim())),
                serde_json::Value::Array(all) => {
                    let items: Vec<&str> = all.iter().filter_map(|v| v.as_str()).map(str::trim).filter(|v| !v.is_empty()).collect();
                    if !items.is_empty() {
                        lines.push(format!("{label}: {}", items.join("; ")));
                    }
                }
                _ => {}
            }
        }
    }
    for line in data.get("memory").and_then(|m| m.as_array()).into_iter().flatten() {
        let Some(text) = line.get("text").and_then(|t| t.as_str()).map(str::trim).filter(|t| !t.is_empty()) else { continue };
        let kind = line.get("kind").and_then(|k| k.as_str()).unwrap_or("note");
        match line.get("happened_on").and_then(|d| d.as_str()).filter(|d| !d.is_empty()) {
            Some(day) => lines.push(format!("{kind} ({day}): {text}")),
            None => lines.push(format!("{kind}: {text}")),
        }
    }
    let memory = cut_chars(&lines.join("\n"), MAX_PACK_CHARS);
    (!memory.is_empty()).then_some(memory)
}

/// A relay whose `ready.features` lists `prep` takes Get ready's preparation as `context_update.prep` (pure).
pub fn takes_prep(features: Option<&[String]>) -> bool {
    features.is_some_and(|f| f.iter().any(|x| x == "prep"))
}

/// What a relay's `ready` gets of Get ready's preparation (pure): the prepared context once, to a relay whose
/// `features` lists `prep`; nothing to one that doesn't (it reads Your preparation as a document), which leaves it.
pub fn prepared_on_ready(features: Option<&[String]>, prepared: &mut Option<Box<ContextUpdate>>) -> Option<Box<ContextUpdate>> {
    if takes_prep(features) { prepared.take() } else { None }
}

/// The project's memory a start waits for (F4): what the read gives within `wait`; none when it takes longer or fails,
/// so a slow server never holds the call back.
pub async fn memory_within(read: impl std::future::Future<Output = Option<String>>, wait: Duration) -> Option<String> {
    tokio::time::timeout(wait, read).await.ok().flatten()
}

/// How long a start waits for its project's memory (read since the prep came) before it goes without.
pub const PROJECT_READ_WAIT: Duration = Duration::from_secs(3);

/// Whether a start reads the prep's project (F4): a prep with a project, unless the person left it out.
pub fn reads_project(prep: &Prep) -> Option<&str> {
    prep.project_id.as_deref().filter(|id| valid_id(id) && prep.use_project != Some(false))
}

/// The relay's limits on documents (contract 1.9.0-n): how many, the characters of each, the tokens of all.
pub const MAX_DOCUMENTS: usize = 20;
pub const MAX_DOCUMENT_CHARS: usize = 400_000;
pub const MAX_DOCUMENT_TOKENS: u64 = 60_000;

/// The prep's documents that have text, as the relay takes them (pure): at most [`MAX_DOCUMENTS`], each cut to
/// [`MAX_DOCUMENT_CHARS`], and only while all together stay within about [`MAX_DOCUMENT_TOKENS`] (the server's count,
/// else 4 characters a token), so `documents_too_large` is not met in the ordinary case.
pub fn documents_within_limits(documents: &[crate::net::models::PrepDocument]) -> Vec<Document> {
    documents_after(None, documents)
}

/// [`documents_within_limits`] after a document that goes first (Your preparation, for a relay without `prep`): it is
/// counted in the documents and in the tokens (about 4 characters a token) before any of the prep's.
pub fn documents_after(first: Option<Document>, documents: &[crate::net::models::PrepDocument]) -> Vec<Document> {
    let mut tokens = first.as_ref().map_or(0, |d| d.text.chars().count().div_ceil(4) as u64);
    let mut kept: Vec<Document> = first.into_iter().collect();
    for document in documents {
        let Some(text) = document.text.as_deref().filter(|t| !t.trim().is_empty()) else { continue };
        if kept.len() == MAX_DOCUMENTS {
            break;
        }
        let cut = text.char_indices().nth(MAX_DOCUMENT_CHARS).map_or(text, |(at, _)| &text[..at]);
        // The server's count (for a cut text, its share of it), else about 4 characters a token.
        let cost = match document.tokens {
            Some(all) if cut.len() < text.len() => (all as u128 * cut.len() as u128 / text.len().max(1) as u128) as u64,
            Some(all) => all,
            None => cut.chars().count().div_ceil(4) as u64,
        };
        if tokens + cost > MAX_DOCUMENT_TOKENS {
            continue;
        }
        tokens += cost;
        kept.push(Document { id: document.file_id.clone(), title: document.name.clone(), text: cut.to_string(), kind: None });
    }
    kept
}

/// `assist_set`'s settings from the card.
#[derive(Clone, Debug, Default, Deserialize)]
pub struct CardSettings {
    pub mode: Option<String>,
    pub hint_level: Option<String>,
    /// `less` | `medium` | `more` (1.9.0-s).
    pub thinking: Option<String>,
    pub paused: Option<bool>,
    pub muted_seconds: Option<u64>,
}

/// The whole `context_update.settings` after a change on the card (pure): `context_update` replaces, so every field
/// goes each time; `assist` is `paused` while paused or muted.
pub fn settings_update(current: &Settings, change: &CardSettings, quiet: bool) -> Settings {
    Settings {
        mode: change.mode.clone().or_else(|| current.mode.clone()),
        hint_level: change.hint_level.clone().or_else(|| current.hint_level.clone()),
        language_help: current.language_help.clone(),
        assist: Some(if quiet { "paused" } else { "on" }.into()),
        thinking: change.thinking.clone().or_else(|| current.thinking.clone()),
        key_words: None,
        practice_level: current.practice_level.clone(),
        ui_language: current.ui_language.clone(),
        answer_language: current.answer_language.clone(),
        app_features: None,
    }
}

/// Sends the card window a message (`assist:message`).
pub(crate) fn emit(app: &AppHandle, message: &serde_json::Value) {
    let _ = app.emit(card::EVENT, message);
}

/// The words of the call can't reach Live Assist (the server refused the stream's token, or the provider the stream):
/// the running session's card says so (`code`: [`card::stream_trouble_message`]), so it never runs silently.
pub fn stream_trouble(app: &AppHandle, code: &'static str) {
    let message = card::stream_trouble_message(code);
    let state = app.state::<crate::AppState>();
    if state.assist.with_current(|r| r.card.record(&message)).is_some() {
        emit(app, &message);
    }
}

/// Screen help's own line on its panel (`code`, as [`card::screen_error_message`] says it) for the running session,
/// when the app knows the answer without asking the relay.
pub fn screen_line(app: &AppHandle, code: &str) {
    let message = card::screen_error_message(&super::protocol::RelayError { code: code.to_string(), message: String::new(), retry: false, suggestion_id: None, in_reply_to: None, fatal: false });
    let state = app.state::<crate::AppState>();
    if state.assist.with_current(|r| r.card.record(&message)).is_some() {
        emit(app, &message);
    }
}

/// The provider's limit on new sessions holds the first start back (CA-A9): the card says "Starting…" until the words
/// of the call reach it, never a failure.
pub fn stream_starting(app: &AppHandle) {
    let message = card::starting_message();
    let state = app.state::<crate::AppState>();
    if state.assist.with_current(|r| r.card.record(&message)).is_some() {
        emit(app, &message);
    }
}

/// The words of the call reach Live Assist again: the card drops what [`stream_trouble`] said.
pub fn stream_back(app: &AppHandle) {
    let message = card::hearing_message();
    let state = app.state::<crate::AppState>();
    if state.assist.with_current(|r| r.card.record(&message)).is_some() {
        emit(app, &message);
    }
}

/// A caption line for the card (from the captions' events).
pub fn emit_line(app: &AppHandle, line: super::Line) {
    if let Some(message) = &line.card {
        emit(app, message);
    }
    if line.flush {
        let app = app.clone();
        tauri::async_runtime::spawn(async move { flush_turns(&app, false).await });
    }
}

/// The turns of the session that runs that are due at `now` (all that wait with `force`), with its id. None of a call that is
/// [`unwanted`].
pub(crate) fn due_turns(state: &crate::AppState, force: bool, now: Instant) -> Option<(String, Vec<card::TurnRow>)> {
    if helps_unwanted(state) {
        return None;
    }
    state.assist.with_current(|r| (force || r.batch.due(now)).then(|| (r.id.clone(), r.batch.take(now)))).flatten()
}

/// Sends the turns that are due ([`due_turns`]); a batch that fails waits for the next try.
async fn flush_turns(app: &AppHandle, force: bool) {
    let state = app.state::<crate::AppState>();
    let Some((id, rows)) = due_turns(&state, force, Instant::now()) else { return };
    if rows.is_empty() {
        return;
    }
    let sent = match state.api() {
        Ok(api) => api.assist_turns(&id, &rows).await,
        Err(e) => Err(e),
    };
    state.assist.with(&id, |r| match sent {
        Ok(_) => r.batch.accepted(&rows),
        Err(_) => r.batch.failed(rows),
    });
}

/// The turns of a session that was taken out, sent once more (best effort).
async fn send_last_turns(app: &AppHandle, taken: &Taken) {
    if let Ok(api) = app.state::<crate::AppState>().api() {
        send_turns_of(&api, taken).await;
    }
}

async fn send_turns_of(api: &crate::net::api::ApiClient, taken: &Taken) {
    for rows in taken.rows.chunks(card::BATCH_SIZE) {
        let _ = api.assist_turns(&taken.id, rows).await;
    }
}

/// Starts a session: the recording first (unless it is Practice), then the server and the relay; the card opens.
/// `client_ref`: the recording an offer was about ("Start Live Assist for <prep>?"); the start is refused when that
/// recording is no longer the one running.
pub async fn start(app: &AppHandle, prep_id: Option<String>, mode: Option<String>, practice: bool, client_ref: Option<String>) -> AppResult<AssistStarted> {
    start_as(app, prep_id, mode, practice, client_ref, By::Person).await
}

/// Who asks for a start: the person, or the app by itself ("Help on every call automatically").
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum By {
    Person,
    Automatic,
}

/// Coach's "Help on every call automatically" on the call `client_ref`: nothing when Live Assist already runs here or
/// starts (the person pressed Live Assist during the start banner); a session of this person on this computer the server
/// knows of is left as it is, with no question on the card and no notice ([`quiet_for_automatic`]).
pub async fn start_automatic(app: &AppHandle, client_ref: String) -> AppResult<Option<AssistStarted>> {
    if app.state::<crate::AppState>().assist.session_id().is_some() {
        return Ok(None);
    }
    match start_as(app, None, None, false, Some(client_ref), By::Automatic).await {
        Ok(started) => Ok(Some(started)),
        Err(e) if quiet_for_automatic(&e) => Ok(None),
        Err(e) => Err(e),
    }
}

/// A refusal an automatic start says nothing of (pure): another start under way, a session of this person already on
/// this computer (the server's `session_active` naming this device), or the call ended before it could start.
pub fn quiet_for_automatic(e: &AppError) -> bool {
    match e {
        AppError::Coded { code, detail } if code == "session_active" => detail["here"] == true,
        // The call ended before the start could begin: nothing to say about a call that is over.
        AppError::Message(text) if is_offer_gone(text) => true,
        // Another start under way, or this one stopped while it waited: nothing to say.
        other => matches!(other.code(), Some(STILL_STARTING | START_STOPPED)),
    }
}

async fn start_as(app: &AppHandle, prep_id: Option<String>, mode: Option<String>, practice: bool, client_ref: Option<String>, by: By) -> AppResult<AssistStarted> {
    // Where a practice starts, set for this start only.
    let from = PRACTICE_FROM.lock().unwrap_or_else(|p| p.into_inner()).take().unwrap_or_default();
    // One start at a time: a second (a double click, the pill's and the captions' buttons together) would find no
    // session yet and be refused by the server as `session_active`, its card offering to end its own session.
    let Some(starting) = STARTS.begin() else { return Err(still_starting()) };
    let state = app.state::<crate::AppState>();
    // A sign-out, or somebody else's sign-in, ends it ([`sign_in_ends`]).
    let sign_in = state.sign_in_number();
    let signed_out = || state.sign_in_number() != sign_in;
    // Practice these again (V23-23): its chosen questions only (with the start, as where it starts).
    let chosen = from.questions.clone().filter(|_| practice).map(practice_questions).filter(|q| !q.is_empty());
    let running = state.capture.info().map(|i| i.client_ref);
    if !offer_still_current(client_ref.as_deref(), running.as_deref()) {
        return Err(offer_gone());
    }
    let flags = crate::ui_flags::cached(&state);
    if !super::enabled(&flags) {
        return Err(AppError::msg(crate::words::named("Call Assistant isn't on for you yet.")));
    }
    // V23-08: practice hears the person on the microphone alone, so never during a recording, and never without the
    // microphone.
    if let Some(refusal) = practice_refusal(practice, running.is_some() || crate::read_only::app::is_on(app), state.permissions_now().microphone == crate::permissions::Access::Denied) {
        // In the window's language (src/i18n/coreWords.json).
        return Err(AppError::msg(crate::words::tr(refusal)));
    }
    // This computer's own session (a practice whose card is still open, or a call's): the same offer as the server's.
    if let Some(running) = state.assist.session_id() {
        let this_device = state.settings().device_id.clone();
        let active = crate::net::models::ActiveAssist { session_id: running, practice: state.assist.practice() == Some(true), device_id: this_device.clone() };
        let again = Again { prep_id: prep_id.clone(), client_ref: client_ref.clone(), mode: mode.clone().unwrap_or_default(), practice };
        let message = active_message(&active, this_device.as_deref(), &again);
        if by == By::Person {
            show_window(app);
            emit(app, &message);
        }
        return Err(AppError::coded("session_active", message));
    }
    let api = Arc::new(state.api()?);
    let prep = match &prep_id {
        Some(id) => Some(api.assist_prep(checked(id)?).await?),
        None => None,
    };
    // While it was read: nothing begins to record for whoever is here now.
    if signed_out() {
        return Err(offer_gone());
    }
    let mode = mode.filter(|m| !m.is_empty()).or_else(|| prep.as_ref().map(|p| p.mode.clone())).unwrap_or_else(|| "balanced".into());
    // F4: the prep's project (its brief and memory) is read while the session starts, for the relay's `memory`.
    let project_read = prep.as_ref().and_then(reads_project).map(|project| {
        let (api, project) = (api.clone(), project.to_string());
        tauri::async_runtime::spawn(async move { api.client_workspace(&project).await.ok().as_ref().and_then(project_memory) })
    });
    // A start answered `session_active` left what it turned on to this one ("End it and start this one").
    let earlier = state.assist.pending().take();
    let mut fresh = Attempt::default();
    // Captions refused for the plan while this starts wait for its answer (API 2.0.0-ch).
    let gate = (!practice).then(|| StartGate::new(app));
    let (beside, recording_session_id) = if practice {
        (None, None)
    } else {
        match recording_session(app, &mut fresh).await {
            Ok((recording, id)) => (Some(recording), Some(id)),
            Err(e) => {
                let running = state.capture.info().map(|i| i.client_ref);
                undo(app, &carried(earlier.as_ref(), &fresh, running.as_deref()), Why::Failed).await;
                return Err(e);
            }
        }
    };
    let running = state.capture.info().map(|i| i.client_ref);
    let attempt = carried(earlier.as_ref(), &fresh, running.as_deref());
    let captions_were_on = !attempt.captions_turned_on;
    let started_recording = attempt.started_recording.clone();
    let request = AssistStartRequest { prep_id: prep.as_ref().map(|p| p.id.clone()), mode: Some(mode.clone()), platform: "desktop".into(), recording_session_id, practice, transports: AssistStartRequest::transports() };
    let pins = super::relay_pins(state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_ref());
    let meeting_type = prep.as_ref().map(|p| p.meeting_type.clone());
    // What the relay says before the session is in the registry (its `ready` can be that quick) waits here.
    let early: Arc<std::sync::Mutex<Early>> = Arc::default();
    let (events, events_app, meeting) = (early.clone(), app.clone(), meeting_type.clone());
    // A token refresh's plan: the time left counts from there.
    let plan_app = app.clone();
    let on_plan: session::OnPlan = Arc::new(move |plan| {
        let state = plan_app.state::<crate::AppState>();
        let message = state.assist.with_current(|r| {
            r.budget = r.budget.renewed(&plan, Instant::now());
            let message = r.budget.message(Instant::now());
            r.card.record(&message);
            message
        });
        // Time is left after all: the month's minutes are not used (automatic starts and the menus follow).
        state.auto_help_budget.lock().unwrap_or_else(|p| p.into_inner()).plan_says(plan.seconds_left);
        if let Some(message) = message {
            emit(&plan_app, &message);
        }
    });
    // CA-A9: a server or a speech engine at its limit for new sessions holds the start back for a moment: asked again
    // with growing waits for about a minute while the buttons say it is starting, never a failure meanwhile.
    // The card says "Starting…" from the first busy answer to a start the person asked for, before any session exists.
    let mut card_starting = StartingCard::default();
    let this_device = state.settings().device_id.clone();
    let (held, api_ref, request_ref, state_ref) = (&starting, &api, &request, &state);
    // Its call is over once another recording runs, or none: the one an offer was about, and the one this session is for. And
    // for whoever signs out.
    let call_over = |running: Option<&str>| signed_out() || gone_meanwhile(client_ref.as_deref(), running) || gone_meanwhile(beside.as_deref(), running);
    let call_over_ref = &call_over;
    let asked = ask_until_answered(
        // Each ask runs until the start is stopped (Stop, End, Live Assist turned off), even while it is on its way.
        || Box::pin(ask_unless_stopped(held, api_ref, request_ref)),
        // This start's own session from an ask whose answer was lost: ended, quietly (the next ask meets it again if not).
        |id: String| {
            Box::pin(async move {
                let _ = api_ref.assist_end(&id).await;
            })
        },
        |pause: Duration| {
            if by == By::Person && !signed_out() {
                card_starting.show(app);
            }
            Box::pin(async move {
                if !held.wait(pause).await {
                    return Waited::Stopped;
                }
                // The call it was for ended or another took its place: nothing more to start, nothing to say.
                let running_now = state_ref.capture.info().map(|i| i.client_ref);
                if call_over_ref(running_now.as_deref()) { Waited::CallGone } else { Waited::Again }
            })
        },
        this_device.as_deref(),
        practice,
        Instant::now(),
    )
    .await;
    let running_now = state.capture.info().map(|i| i.client_ref);
    let attempt = attempt.left(beside.as_deref(), running_now.as_deref());
    let first = match asked {
        Asked::Answer(answer) => answer,
        Asked::Stopped | Asked::CallGone => {
            undo(app, &attempt, if matches!(asked, Asked::Stopped) { cancelled_by(&state) } else { Why::Gone }).await;
            card_starting.hide(app);
            return Err(if matches!(asked, Asked::Stopped) { start_stopped() } else { offer_gone() });
        }
    };
    // Stopped as the answer came (the card's Stop, End, Live Assist turned off): no question comes back, and what it
    // turned on goes with the card. A session it made after all is ended below.
    if !matches!(first, Ok(Ok(_))) && (starting.cancelled() || signed_out()) {
        undo(app, &attempt, cancelled_by(&state)).await;
        card_starting.hide(app);
        return Err(start_stopped());
    }
    // Another session is active: the "Starting…" card makes way for its question, on the same card. Refused for good
    // after the busy minute: the card goes (a session's own card comes with its `started`).
    match &first {
        Ok(Ok(_)) => {}
        Ok(Err(_)) => card_starting.make_way(),
        Err(_) => card_starting.hide(app),
    }
    let answer = match first {
        Ok(Ok(answer)) => answer,
        Ok(Err(active)) => {
            let this_device = state.settings().device_id.clone();
            let again = Again { prep_id: prep_id.clone(), client_ref: client_ref.clone(), mode: mode.clone(), practice };
            let message = active_message(&active, this_device.as_deref(), &again);
            // The app by itself never asks to end a session of this computer: what it turned on goes, quietly.
            if by == By::Automatic && message["here"] == true {
                undo(app, &attempt, Why::Failed).await;
                return Err(AppError::coded("session_active", message));
            }
            // Another session of this person is active: the card offers to end it and start this one. What this start
            // turned on waits for the answer: the next start owns it, "Keep running" undoes it.
            *state.assist.pending() = Some(attempt);
            show_window(app);
            emit(app, &message);
            // The pill's and the captions' buttons stop saying "Starting…" at once.
            drop(starting);
            crate::actions::emit_status(app);
            // With its code: the window that started it (the Prep screen) offers "End it and start this one" too.
            return Err(AppError::coded("session_active", message));
        }
        Err(e) => {
            undo(app, &attempt, Why::Failed).await;
            let e = name_the_plan(&api, e).await;
            return Err(refusal_without_recording(e, state.capture.is_recording()));
        }
    };
    // The call it was for ended (or another took its place) while the server answered: that session ends at once, and
    // what this start turned on goes; nothing connects.
    let running_now = state.capture.info().map(|i| i.client_ref);
    // Or it was stopped (Stop, End, Live Assist turned off) while the server answered: the same, quietly.
    let stopped = starting.cancelled();
    if stopped || call_over(running_now.as_deref()) {
        undo(app, &attempt, if stopped { cancelled_by(&state) } else { Why::Gone }).await;
        card_starting.hide(app);
        let (api, id) = (api.clone(), answer.session.id.clone());
        tauri::async_runtime::spawn(async move {
            if let Err(e) = end_on_server(|| { let (api, id) = (api.clone(), id.clone()); async move { api.assist_end(&id).await } }, END_AGAIN_AFTER).await {
                eprintln!("[echoledger] ending a Live Assist session whose call ended as it started: {e}");
            }
        });
        return Err(if stopped { start_stopped() } else { offer_gone() });
    }
    // Each token refresh brings the session's names for the recording's captions as they are now (V23-32).
    let (terms_app, terms_id) = (app.clone(), answer.session.id.clone());
    let on_captions: session::OnCaptions = Arc::new(move |captions| {
        terms_app.state::<crate::AppState>().live.terms.session_refreshed(&terms_id, captions);
    });
    let ask_names = asks_for_names(&answer).then(|| names_asker(app, &answer.session.id, on_plan.clone(), on_captions.clone()));
    let theirs = api.clone();
    let handle = session::connect(api, &answer, pins, on_plan, on_captions, move |event| {
        let mut early = events.lock().unwrap_or_else(|p| p.into_inner());
        match early.id.clone() {
            Some(id) => on_event(&events_app, &id, meeting.as_deref(), event),
            None => early.waiting.push(event),
        }
    });
    let started = AssistStarted::from_answer(&answer);
    // The Go deeper the relay token says is left this month: none, and screen help's looks go without the folder's files.
    let deeper_left = answer.relay.as_ref().and_then(|relay| super::screen_help::deeper_left(&relay.token));
    let plan = answer.plan.clone().unwrap_or_default();
    let budget = Budget { left_at_start: plan.seconds_left, total: plan.seconds_total, started: Instant::now() };
    // Card v2 (CA-A2): Natural first; the choices kept from the old card go back to Natural once.
    let card_v2 = flags.is_on("ca_card_v2");
    let (remembered, reset_now) = card_style(Remembered::of(&state.settings(), prep_id.as_deref()), card_v2, state.settings().assist_style_reset);
    if reset_now {
        let saved = state.update_settings(|s| {
            s.assist_hint_level = remembered.hint_level.clone();
            s.assist_thinking = None;
            s.assist_style_reset = true;
        });
        if let Err(e) = saved {
            eprintln!("[echoledger] keeping the card's style set back to Natural: {}", e.code().unwrap_or("error"));
        }
    }
    let mut context = first_context(prep.as_ref(), &mode, &remembered);
    // A practice from a prepared question or the opening: the brief says where it starts.
    if practice
        && let (Some(line), Some(brief)) = (practice_first_line(prep.as_ref(), &from), context.brief.as_mut())
    {
        brief.instructions = [brief.instructions.trim(), line.as_str()].into_iter().filter(|l| !l.is_empty()).collect::<Vec<_>>().join("\n");
    }
    if let Some(read) = project_read {
        context.memory = memory_within(async move { read.await.ok().flatten() }, PROJECT_READ_WAIT).await;
    }
    let settings = context.settings.clone().unwrap_or_default();
    // The language a practice's Explain button names (the language help it turns on).
    let explain_in = if practice { practice_settings(&settings, None, "en").language_help } else { None };
    // Before the relay's `ready` says it takes the answer controls: what any relay takes; `ready` sends the rest.
    handle.send(ClientMessage::ContextUpdate(Box::new(ContextUpdate { settings: Some(for_relay(&settings, false, false)), ..context })));
    // The recording's open AssemblyAI captions hear the prep's names from now on (V23-32: the start's `captions`; a
    // practice has none). Before the session is registered, so however soon it ends, its end puts them back
    // ([`release_stream`]). They are the recording's beside it: only its captions hear them or owe its restore. A
    // captions stream of it that begins before any names came asks the session for them.
    if !practice {
        state.live.terms.session_started(&started.session_id, request.recording_session_id.as_deref(), answer.captions.as_ref(), ask_names);
    }
    state.assist.begin(Running {
        id: started.session_id.clone(),
        handle,
        turns: TurnFeeder::default(),
        card: Card::new(meeting_type.clone(), settings.hint_level.clone()),
        batch: TurnBatch::new(Instant::now()),
        budget,
        controls: false,
        ready: false,
        help_queued: false,
        rewrites: None,
        plan_without_deeper: false,
        card_v2,
        marked: false,
        recording: beside.clone(),
        started_recording,
        captions_were_on,
        practice,
        practice_begun: false,
        practice_asked: None,
        practice_kinds: false,
        practice_limit: chosen.as_ref().map(|questions| questions.len() as u32),
        practice_count: 0,
        started: Instant::now(),
        prepared: practice_prepared(prepared_context(prep.as_ref()), chosen, from.question.and_then(|n| prepared_question_at(prep.as_ref(), n)).as_deref()).map(Box::new),
        phone: super::Phone::default(),
        settings,
        watch: Watch::default(),
    });
    // A session started: this month's minutes are not used (a used month noted earlier was the plan before a change).
    state.auto_help_budget.lock().unwrap_or_else(|p| p.into_inner()).minutes_left();
    // Its recording ended since the server answered: that end found no session to take, so it ends here, and never waits for the
    // words of the next one.
    let running_now = state.capture.info().map(|i| i.client_ref);
    if call_over(running_now.as_deref()) {
        let taken = state.assist.take_session(&started.session_id);
        if signed_out() {
            end_with_sign_in(app, taken, Ok(theirs));
            return Err(offer_gone());
        }
        if let Some(taken) = taken {
            end_at_once(app, taken);
        }
        undo(app, &attempt.left(beside.as_deref(), running_now.as_deref()), Why::Gone).await;
        return Err(offer_gone());
    }
    // A practice listens on the microphone alone (V23-08: no recording, no file). A recording that started while the
    // server answered ends it here, before its microphone is asked for (a recording's start ends a practice it finds).
    if practice && state.capture.info().is_some() {
        end_practice(app);
        return Err(AppError::msg(crate::words::tr(PRACTICE_DURING_RECORDING)));
    }
    // Nor while a call is read only, chosen while the server answered.
    if practice && crate::read_only::app::is_on(app) {
        end_practice(app);
        return Err(AppError::msg(crate::words::tr(PRACTICE_DURING_RECORDING)));
    }
    // From a prep: the call is saved without the after-call card.
    if started.auto_saved && let Some(info) = state.capture.info() {
        state.assist_auto_saved.set(&info.client_ref, ());
    }
    // The card comes on now, saying it listens, never waiting for the relay's `ready`: a relay connection that takes its
    // time (a slow network, reconnects) once left the card blank for minutes while the call ran.
    let call = state.capture.info();
    let caller = call.as_ref().and_then(|i| crate::pending::running_caller_name(crate::actions::caller_here(&state, &i.client_ref)));
    let named = card::Named {
        title: prep.as_ref().map(|p| p.title.trim().to_string()).filter(|t| !t.is_empty()).or(caller),
        source_app: call.filter(|_| !practice).map(|i| i.source_app),
        started_at: Utc::now(),
        prep_id: prep.as_ref().map(|p| p.id.clone()),
        opening: if practice && from.opening { rehearsed_opening(prep.as_ref()) } else { None },
        language_help: explain_in,
    };
    // After `started`, which sets the card afresh: Your notes (V23-27), the prep's opening or introduction, stories and
    // questions to ask, held on the card for when the connection is down. Never for a practice: its point is the
    // person's own words.
    let notes = prep.as_ref().filter(|_| !practice).and_then(understood).and_then(card::notes_message);
    for message in card::at_start(&started, meeting_type.as_deref(), &named, budget.message(Instant::now())).into_iter().chain(notes) {
        state.assist.with(&started.session_id, |r| r.card.record(&message));
        emit(app, &message);
    }
    // Live Assist listens to the recording's one stream: captions turned off meanwhile keep it going (PILL-05). After
    // the session is registered, so a stream that can't open says so on its card; after the card's `started`, which
    // sets the card afresh, so what the stream says now ("Starting…" in its busy minute, or that it can't hear the
    // call) stays on it. A practice's run is on the microphone alone.
    if let Some(gate) = gate {
        gate.started();
    }
    state.stream.want(app, if practice { crate::stt::one_stream::Feature::Practice } else { crate::stt::one_stream::Feature::Assist });
    {
        let mut early = early.lock().unwrap_or_else(|p| p.into_inner());
        early.id = Some(started.session_id.clone());
        for event in std::mem::take(&mut early.waiting) {
            on_event(app, &started.session_id, meeting_type.as_deref(), event);
        }
    }
    show_window(app);
    spawn_upkeep(app, started.session_id.clone());
    super::screen_help::session_started(app, deeper_left);
    // Signed out in this very moment: the card had closed before the words above came, and the stream before it was asked for.
    if signed_out() {
        let taken = state.assist.take_session(&started.session_id);
        release_stream(app, &started.session_id);
        end_with_sign_in(app, taken, Ok(theirs));
        return Err(offer_gone());
    }
    Ok(started)
}

/// Starts on this computer, one at a time.
static STARTS: OneAtATime = OneAtATime::new();

/// One at a time (pure but for its flags): [`OneAtATime::begin`] holds it until what it gives is dropped, and
/// [`OneAtATime::cancel`] stops the start that holds it (its waits end at once, and it starts nothing).
pub struct OneAtATime {
    held: AtomicBool,
    /// Counted up by every cancel: a hold taken before the count changed is cancelled.
    cancels: std::sync::atomic::AtomicU64,
    cancelled: tokio::sync::Notify,
}

/// The hold [`OneAtATime::begin`] gave: let go when dropped, however the start ends (an error, a cancelled task).
pub struct Held(&'static OneAtATime, u64);

impl OneAtATime {
    pub const fn new() -> Self {
        OneAtATime { held: AtomicBool::new(false), cancels: std::sync::atomic::AtomicU64::new(0), cancelled: tokio::sync::Notify::const_new() }
    }

    /// Held now, or none while something else holds it.
    pub fn begin(&'static self) -> Option<Held> {
        self.held.compare_exchange(false, true, Ordering::SeqCst, Ordering::SeqCst).ok().map(|_| Held(self, self.cancels.load(Ordering::SeqCst)))
    }

    pub fn held(&self) -> bool {
        self.held.load(Ordering::SeqCst)
    }

    /// Stop, end, or Live Assist turned off: the start under way (if any) stops waiting and starts nothing. Whether one
    /// was under way.
    pub fn cancel(&self) -> bool {
        let was = self.held();
        self.cancels.fetch_add(1, Ordering::SeqCst);
        self.cancelled.notify_waiters();
        was
    }
}

impl Held {
    /// Stopped since it began ([`OneAtATime::cancel`]).
    pub fn cancelled(&self) -> bool {
        self.0.cancels.load(Ordering::SeqCst) != self.1
    }

    /// Runs `work` until the start is stopped: its output, or none once stopped (`work` is left where it is).
    pub async fn unless_cancelled<F: std::future::Future + Unpin>(&self, work: &mut F) -> Option<F::Output> {
        let notified = self.0.cancelled.notified();
        tokio::pin!(notified);
        notified.as_mut().enable();
        if self.cancelled() {
            return None;
        }
        tokio::select! {
            out = work => Some(out),
            _ = &mut notified => None,
        }
    }

    /// Waits `wait`, less when the start is stopped meanwhile: whether it is still wanted.
    pub async fn wait(&self, wait: Duration) -> bool {
        let notified = self.0.cancelled.notified();
        tokio::pin!(notified);
        notified.as_mut().enable();
        if self.cancelled() {
            return false;
        }
        tokio::select! {
            _ = tokio::time::sleep(wait) => {}
            _ = &mut notified => {}
        }
        !self.cancelled()
    }
}

impl Default for OneAtATime {
    fn default() -> Self {
        Self::new()
    }
}

impl Drop for Held {
    fn drop(&mut self) {
        self.0.held.store(false, Ordering::SeqCst);
    }
}

/// A Live Assist start is under way on this computer (the pill's and the captions' buttons say they are busy).
pub fn starting() -> bool {
    STARTS.held()
}

/// The code of a start refused because another is under way: the Live Assist buttons show the card instead.
pub const STILL_STARTING: &str = "assist_starting";

fn still_starting() -> AppError {
    AppError::coded(STILL_STARTING, serde_json::json!({"text": crate::words::tr(&crate::words::named(STARTING))}))
}

/// The start a `session_active` refused, for "End it and start this one" wherever it was made (the card, the pill, the
/// Live page, the Prep screen).
#[derive(Clone, Debug, Default, serde::Serialize)]
pub struct Again {
    pub prep_id: Option<String>,
    pub client_ref: Option<String>,
    pub mode: String,
    pub practice: bool,
}

/// The card's offer when another session of this person is active (pure): what it says, the action that ends it and
/// starts this one (`assist_start_replacing` with `session_id`) and the start to make `again`.
pub fn active_message(active: &crate::net::models::ActiveAssist, this_device: Option<&str>, again: &Again) -> serde_json::Value {
    let here = this_device.is_some() && active.device_id.as_deref() == this_device;
    let text = match (active.practice, here) {
        (true, true) => crate::words::tr(&crate::words::named("A Call Assistant practice is already running for you on this computer.")),
        (true, false) => crate::words::tr(&crate::words::named("A Call Assistant practice is already running for you on another device.")),
        (false, true) => crate::words::tr(&crate::words::named("Call Assistant is already running for you on this computer.")),
        (false, false) => crate::words::tr(&crate::words::named("Call Assistant is already running for you on another device.")),
    };
    let action = crate::words::tr("End it and start this one");
    serde_json::json!({"type": "session_active", "session_id": active.session_id, "practice": active.practice, "here": here, "text": text, "action": action, "again": again})
}

/// This month's time is used up, with no recording whose captions go on. Written with the assistant's new name, as the
/// lines below and OFFER_GONE: said through `words::named`.
pub const USED_UP: &str = "This month's Call Assistant time is used up.";
/// This month's time is used up while a recording runs: its captions go on.
pub const USED_UP_CAPTIONS_GO_ON: &str = "This month's Call Assistant time is used up. Captions go on.";
/// A start while another is under way, or one stopped while it waited.
pub const STARTING: &str = "Call Assistant is starting.";
/// A card's ask with no session to ask.
pub const NOT_RUNNING: &str = "Call Assistant isn't running.";
/// A card's ask that is no action of the assistant's.
pub const CANT_DO: &str = "That isn't something Call Assistant can do.";

/// A start refused because this month's time is used up (pure but for the window's words): the app's own sentence in
/// the window's language, never the server's text. While a recording runs the refusal stays as it came, which says
/// "Captions go on" (error.rs, in the window's language; Coach's "Help on every call" waits for next month on it);
/// with none (a practice, or nothing recording) that would promise something that isn't there, so it says the time is
/// used up, with the same code.
pub fn refusal_without_recording(e: AppError, recording: bool) -> AppError {
    if !recording && e.code() == Some("budget_exhausted") {
        return AppError::coded("budget_exhausted", serde_json::json!({"text": crate::words::tr(&crate::words::named(USED_UP))}));
    }
    e
}

/// A refusal for the plan (`feature_not_in_plan`) names the plan that has Live Assist as people read it: its display
/// name among the plans on offer (`GET /api/me/entitlements`), in the window's language; the sentence that names no
/// plan when that can't be read. Any other refusal as it came.
async fn name_the_plan(api: &crate::net::api::ApiClient, e: AppError) -> AppError {
    let AppError::Coded { code, detail } = &e else { return e };
    if code != "feature_not_in_plan" {
        return e;
    }
    let feature = detail["feature"].as_str().map(str::to_string);
    let plans = match detail["lowest_plan"].as_str() {
        Some(_) => api.entitlements().await.ok().flatten().map(|e| e.plans).unwrap_or_default(),
        None => Vec::new(),
    };
    let name = crate::plan::offered_name(&plans, detail["lowest_plan"].as_str());
    let mut detail = detail.clone();
    detail["text"] = crate::plan::assist_refusal(feature.as_deref(), name).into();
    AppError::coded("feature_not_in_plan", detail)
}

/// `recording` stopped: its session ends with it, so it never holds the next start back (a session left running refuses every
/// other start until its time is over). Never the session of another one, which may have begun beside its unfinished files.
pub fn end_with_recording(app: &AppHandle, recording: Option<&str>) {
    let Some(taken) = taken_with(&app.state::<crate::AppState>(), recording) else { return };
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        if let Err(e) = finish_end(&app, taken).await {
            eprintln!("[echoledger] ending Live Assist as its recording stopped: {e}");
        }
    });
}

/// A call takes the place of `note`, and opens its devices next: the session is taken at once, and all else about its end is done
/// beside that.
pub fn end_with_note(app: &AppHandle, note: &str) {
    let Some(taken) = taken_with(&app.state::<crate::AppState>(), Some(note)) else { return };
    let app = app.clone();
    tauri::async_runtime::spawn(async move { end_at_once(&app, taken) });
}

/// The session that ends with `recording`. None: nothing recorded as it was stopped, so one whose recording is over.
pub(crate) fn taken_with(state: &crate::AppState, recording: Option<&str>) -> Option<Taken> {
    let taken = match recording {
        Some(recording) => state.assist.take_call(recording),
        None => state.assist.take_call_beside(state.capture.info().map(|i| i.client_ref).as_deref()),
    };
    taken.map(|taken| but_unwanted(state, taken))
}

/// The session of the recording before, now that `begun` records: its own end comes only once its files are finished.
pub(crate) fn taken_by_next(state: &crate::AppState, begun: &str) -> Option<Taken> {
    state.assist.take_call_beside(Some(begun)).map(|taken| but_unwanted(state, taken))
}

/// Whether the person discarded or deleted `recording`, also after its stop, or somebody said no to it: from then on its session
/// hears and sends nothing more of it.
pub(crate) fn unwanted(state: &crate::AppState, recording: &str) -> bool {
    crate::said_yes::gate::goes(recording) || state.session_link.lock().unwrap_or_else(|p| p.into_inner()).unwanted(recording)
}

/// Whether the session that runs is the one of a recording that is [`unwanted`].
pub(super) fn helps_unwanted(state: &crate::AppState) -> bool {
    state.assist.with_current(|r| r.recording.clone()).flatten().is_some_and(|of| unwanted(state, &of))
}

/// `taken`, without its last turns when its recording is [`unwanted`].
fn but_unwanted(state: &crate::AppState, mut taken: Taken) -> Taken {
    if taken.recording.as_deref().is_some_and(|of| unwanted(state, of)) {
        taken.rows.clear();
    }
    taken
}

/// "End it and start this one": the active session ends, then this start is tried once more.
pub async fn start_replacing(app: &AppHandle, active_id: &str, prep_id: Option<String>, mode: Option<String>, practice: bool, client_ref: Option<String>) -> AppResult<AssistStarted> {
    let state = app.state::<crate::AppState>();
    // This computer's own session: ended here (its card, its recording), not only on the server, or the start that
    // follows would find it still running.
    if state.assist.session_id().as_deref() == Some(active_id) {
        end(app).await?;
        return start(app, prep_id, mode, practice, client_ref).await;
    }
    let api = state.api()?;
    let active = checked(active_id)?.to_string();
    session::end_then_start(&active, |id| async move { api.assist_end(&id).await }, || start(app, prep_id, mode, practice, client_ref)).await
}

/// An offer's call has ended (or another one runs).
pub const OFFER_GONE: &str = "That call has ended, so Call Assistant didn't start.";

/// [`OFFER_GONE`] as the person reads it (`words::named`).
fn offer_gone() -> AppError {
    AppError::msg(crate::words::named(OFFER_GONE))
}

/// Whether `text` is [`OFFER_GONE`], in either name (the flag may have changed since it was said).
fn is_offer_gone(text: &str) -> bool {
    [true, false].into_iter().any(|names| text == super::stop::named(OFFER_GONE, names))
}

/// How long a start refused for capacity waits before it asks again (pure), none when it is not asked again: a server
/// or engine at its limit for new sessions (`429`, or `503` busy or unavailable for a moment) or no connection for a
/// moment, within [`START_AGAIN_WITHIN`] of the first ask; its own `Retry-After` when it sent one, else 2, 4, 8 then
/// 15 s; never past the minute.
pub fn start_again_after(e: &AppError, tries: u32, elapsed: Duration) -> Option<Duration> {
    let busy = match e {
        AppError::Server { status: 429, .. } => true,
        AppError::Server { status: 503, code, .. } => !matches!(code.as_deref(), Some("maintenance" | "provider_not_configured")),
        AppError::Network(_) => true,
        _ => false,
    };
    if !busy || elapsed >= START_AGAIN_WITHIN {
        return None;
    }
    let own = match e {
        AppError::Server { retry_after_secs: Some(secs), .. } => Some(Duration::from_secs(*secs)),
        _ => None,
    };
    let wait = own.unwrap_or(crate::stt::one_stream::CAPACITY_WAITS[(tries as usize).min(crate::stt::one_stream::CAPACITY_WAITS.len() - 1)]);
    // Never past the minute, and never at once (a `Retry-After: 0` too).
    Some(wait.min(START_AGAIN_WITHIN - elapsed).max(START_AGAIN_AT_LEAST))
}

/// The least a start refused for capacity waits before it asks again.
pub const START_AGAIN_AT_LEAST: Duration = Duration::from_secs(1);

/// The `session_active` a start meets after its previous ask failed on the network (pure): this computer's own session of
/// the same kind, which the server made for that ask before its answer was lost. This start's own, not one to end and
/// replace.
pub fn own_orphan(active: &crate::net::models::ActiveAssist, this_device: Option<&str>, practice: bool, after_network: bool) -> bool {
    after_network && active.practice == practice && this_device.is_some() && active.device_id.as_deref() == this_device
}

/// The code of a start stopped while it waited (Stop, End, Live Assist turned off): nothing failed, nothing is said.
pub const START_STOPPED: &str = "assist_start_stopped";

fn start_stopped() -> AppError {
    AppError::coded(START_STOPPED, serde_json::json!({"text": crate::words::tr(&crate::words::named(STARTING))}))
}

/// The card's "Starting…" while the server holds a start the person asked for back (CA-A9), before any session exists:
/// shown at the first busy answer, and the card let go again if no session follows.
#[derive(Default)]
struct StartingCard(bool);

impl StartingCard {
    fn show(&mut self, app: &AppHandle) {
        if std::mem::replace(&mut self.0, true) {
            return;
        }
        STARTING_CARD.store(true, Ordering::SeqCst);
        emit(app, &card::starting_message());
        reveal_card(app);
    }

    /// No session follows: the card says it is over and its window goes, as a session's end does.
    fn hide(&mut self, app: &AppHandle) {
        if std::mem::take(&mut self.0) {
            STARTING_CARD.store(false, Ordering::SeqCst);
            emit(app, &card::ended_message("closed", None));
            crate::overlay::keyboard::give_back(app);
            crate::lifecycle::hide(app, WINDOW, "assist");
        }
    }

    /// Another session is active: the card stays for its question ("End it and start this one"), nothing ended.
    fn make_way(&mut self) {
        if std::mem::take(&mut self.0) {
            STARTING_CARD.store(false, Ordering::SeqCst);
        }
    }
}

/// What a start's asks came to ([`ask_until_answered`]).
pub enum Asked<T> {
    /// The answer the start goes on with: started, another session active, or refused for good.
    Answer(AppResult<Result<T, crate::net::models::ActiveAssist>>),
    /// Stopped (Stop, End, Live Assist turned off) while it asked or waited.
    Stopped,
    /// The call it was for ended, or another took its place, while it waited.
    CallGone,
}

/// One of a start's asks, ends or waits, on its way ([`ask_until_answered`]).
pub type Boxed<'a, T> = std::pin::Pin<Box<dyn std::future::Future<Output = T> + Send + 'a>>;

/// What a wait between two asks came to.
pub enum Waited {
    Again,
    Stopped,
    CallGone,
}

/// A start's asks (CA-A9; pure but for what it is given). `ask` asks the server (none: stopped meanwhile); a busy or
/// lost answer is asked again after `wait` ([`start_again_after`]); a `session_active` that is this computer's own
/// session, made for an ask whose answer was lost on the network ([`own_orphan`]), is ended (`end_own`) and the start
/// asks once more.
pub async fn ask_until_answered<'a, T>(
    mut ask: impl FnMut() -> Boxed<'a, Option<AppResult<Result<T, crate::net::models::ActiveAssist>>>>,
    mut end_own: impl FnMut(String) -> Boxed<'a, ()>,
    mut wait: impl FnMut(Duration) -> Boxed<'a, Waited>,
    this_device: Option<&str>,
    practice: bool,
    asked_at: Instant,
) -> Asked<T> {
    let mut tries = 0;
    let mut after_network = false;
    loop {
        let Some(answer) = ask().await else { return Asked::Stopped };
        match &answer {
            Ok(Err(active)) if own_orphan(active, this_device, practice, after_network) => {
                after_network = false;
                end_own(active.session_id.clone()).await;
            }
            Err(e) => {
                let Some(pause) = start_again_after(e, tries, asked_at.elapsed()) else { return Asked::Answer(answer) };
                after_network = matches!(e, AppError::Network(_));
                tries += 1;
                match wait(pause).await {
                    Waited::Again => {}
                    Waited::Stopped => return Asked::Stopped,
                    Waited::CallGone => return Asked::CallGone,
                }
            }
            Ok(_) => return Asked::Answer(answer),
        }
    }
}

/// One ask for a session, raced against the start being stopped: its answer, or none once stopped. The ask goes on by
/// itself then, and a session the server makes for it after all is ended at once, quietly.
async fn ask_unless_stopped(starting: &Held, api: &Arc<crate::net::api::ApiClient>, request: &AssistStartRequest) -> Option<AppResult<Result<AssistStartAnswer, crate::net::models::ActiveAssist>>> {
    let mut ask = {
        let (api, request) = (api.clone(), request.clone());
        tauri::async_runtime::spawn(async move { api.assist_start_or_active(&request).await })
    };
    match starting.unless_cancelled(&mut ask).await {
        Some(joined) => Some(joined.unwrap_or_else(|e| Err(AppError::msg(e.to_string())))),
        None => {
            let api = api.clone();
            tauri::async_runtime::spawn(async move {
                if let Ok(Ok(Ok(made))) = ask.await {
                    let _ = end_on_server(|| { let (api, id) = (api.clone(), made.session.id.clone()); async move { api.assist_end(&id).await } }, END_AGAIN_AFTER).await;
                }
            });
            None
        }
    }
}

impl Drop for StartingCard {
    fn drop(&mut self) {
        if self.0 {
            STARTING_CARD.store(false, Ordering::SeqCst);
        }
    }
}

/// The card says "Starting…" with no session yet ([`StartingCard`]): a card window built meanwhile reads it.
static STARTING_CARD: AtomicBool = AtomicBool::new(false);

/// How long a start refused for capacity is asked again (CA-A9): about a minute, then it says it didn't start.
pub const START_AGAIN_WITHIN: Duration = Duration::from_secs(60);

/// The call a start named is no longer the one recording once the server answered (pure): its session must not run.
pub fn gone_meanwhile(asked: Option<&str>, running: Option<&str>) -> bool {
    !offer_still_current(asked, running)
}

/// An offer is still about the recording that runs (pure); a start that names no recording always is.
pub fn offer_still_current(offered: Option<&str>, running: Option<&str>) -> bool {
    offered.is_none_or(|offered| running == Some(offered))
}

/// The relay's events of a session that is not in the registry yet.
#[derive(Default)]
struct Early {
    id: Option<String>,
    waiting: Vec<AssistEvent>,
}

/// The recording the assist runs beside (its `client_ref`) and its open server session: a call recording is started (with
/// captions, whose turns feed the relay) when none runs.
/// `attempt` notes what this start turned on as it goes, so a start that fails can undo it.
async fn recording_session(app: &AppHandle, attempt: &mut Attempt) -> AppResult<(String, String)> {
    let state = app.state::<crate::AppState>();
    if !state.capture.is_recording() {
        let source = state.detect.meeting().map_or("other", |m| m.app.as_str());
        let captions_before = state.stream.captions_on();
        let is_ours = crate::start_log::by(crate::start_log::StartedBy::LiveAssist, crate::actions::start_call_recording_with(app, source, false, true)).await?;
        // The call is read only: the call window asks whether it is to be recorded, so nothing else is said here.
        if !state.capture.is_recording() && crate::read_only::app::is_on(app) {
            return Err(start_stopped());
        }
        // One that another start began meanwhile is never undone with this one.
        attempt.started_recording = state.capture.info().filter(|_| is_ours).map(|i| i.client_ref);
        attempt.captions_turned_on |= !captions_before && state.stream.captions_on();
    }
    if !state.stream.captions_on() {
        crate::actions::start_captions(app).await?;
        attempt.captions_turned_on = true;
    }
    let info = state.capture.info().ok_or_else(|| AppError::msg(crate::words::named("The recording ended before Call Assistant could start.")))?;
    let session = crate::actions::ensure_server_session(app, &info).await?;
    Ok((info.client_ref, session))
}

/// A start's hold on captions refused for the plan ([`crate::stt::shared::AssistGate`], API 2.0.0-ch): a plan without
/// live captions gives them during the person's own session only, and the recording's captions ask before it exists.
/// The session's start asks for them again; a start that ends any other way (refused, stopped, another session active,
/// the call gone, an error) lets the refusal stand.
struct StartGate {
    app: AppHandle,
    open: bool,
}

impl StartGate {
    fn new(app: &AppHandle) -> Self {
        app.state::<crate::AppState>().stream.assist_starting();
        Self { app: app.clone(), open: true }
    }

    /// The session started: captions refused meanwhile are asked for again, once.
    fn started(mut self) {
        self.open = false;
        self.app.state::<crate::AppState>().stream.assist_started(&self.app);
    }
}

impl Drop for StartGate {
    fn drop(&mut self) {
        if self.open {
            self.app.state::<crate::AppState>().stream.assist_failed(&self.app);
        }
    }
}

/// What a start turned on before the server answered: the recording it started (its `client_ref`) and whether it
/// turned captions on. A start that fails undoes them; one answered `session_active` keeps them while the card asks,
/// and the start that follows owns them.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Attempt {
    pub started_recording: Option<String>,
    pub captions_turned_on: bool,
}

impl Attempt {
    /// What is left of it to undo while `running` records (pure): the captions it turned on for `beside` went with that one, and
    /// those of the recording that runs since are not its.
    pub fn left(&self, beside: Option<&str>, running: Option<&str>) -> Attempt {
        Attempt { captions_turned_on: self.captions_turned_on && !gone_meanwhile(beside, running), ..self.clone() }
    }
}

/// What undoing an attempt does (pure): the person declined, so the recording it started is discarded (the pill's
/// Discard: its files, its screens and its open server session go; nothing is saved or uploaded) and its captions with
/// it; captions it turned on for the person's own recording go off, that recording untouched; nothing when that
/// recording has ended or another runs.
#[derive(Debug, PartialEq, Eq)]
pub enum Undo {
    Discard,
    /// Kept as it is, and nothing records it again.
    StaysStopped,
    CaptionsOff,
    Nothing,
}

pub fn undo_for(attempt: &Attempt, running: Option<&str>) -> Undo {
    match running {
        Some(running) if attempt.started_recording.as_deref() == Some(running) => Undo::Discard,
        Some(_) if attempt.captions_turned_on && attempt.started_recording.is_none() => Undo::CaptionsOff,
        _ => Undo::Nothing,
    }
}

/// The attempt a start carries on from (pure): what an earlier attempt answered `session_active` turned on, while its
/// recording is still the one running, joined with what this start turned on.
pub fn carried(earlier: Option<&Attempt>, now: &Attempt, running: Option<&str>) -> Attempt {
    let earlier = earlier.filter(|e| e.started_recording.is_none() || e.started_recording.as_deref() == running);
    Attempt {
        started_recording: now.started_recording.clone().or_else(|| earlier.and_then(|e| e.started_recording.clone())),
        captions_turned_on: now.captions_turned_on || earlier.is_some_and(|e| e.captions_turned_on),
    }
}

/// Why a start is undone.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Why {
    /// The person stopped it, or chose "Keep running".
    Declined,
    /// It could not be: refused, no connection, or Live Assist is off for them by now.
    Failed,
    /// Its call or its recording was gone before it was through.
    Gone,
}

/// [`undo_for`], also when only a quit let go of the recording it started (`by_quit`: it is finishing the files, or has them
/// stored) (pure). Then only the person's own no deletes it, and only while its files are being finished: once it is stored it
/// waits for its choice like every other, and the no only keeps it from recording again. A start that failed leaves the files, and
/// nothing records again. One that the person stopped themselves is theirs.
pub fn undo_of(attempt: &Attempt, running: Option<&str>, by_quit: bool, why: Why) -> Undo {
    if attempt.started_recording.is_none() || attempt.started_recording.as_deref() == running || !by_quit {
        return undo_for(attempt, running);
    }
    match why {
        Why::Declined => Undo::Discard,
        Why::Failed => Undo::StaysStopped,
        Why::Gone => Undo::Nothing,
    }
}

/// Why a cancelled start is undone: Stop or End, else Live Assist was turned off for this person meanwhile.
fn cancelled_by(state: &crate::AppState) -> Why {
    if super::enabled(&crate::ui_flags::cached(state)) { Why::Declined } else { Why::Failed }
}

/// What undoing `attempt` does now ([`undo_of`]): nothing once its person has signed out ([`is_left`]), and the recording goes on,
/// with its captions.
pub(crate) fn undo_now(state: &crate::AppState, attempt: &Attempt, why: Why) -> Undo {
    let started = attempt.started_recording.as_deref();
    let running = state.capture.info().map(|i| i.client_ref);
    if [started, running.as_deref()].into_iter().flatten().any(|recording| is_left(state, recording)) {
        return Undo::Nothing;
    }
    let by_quit = started.is_some_and(|started| state.session_link.lock().unwrap_or_else(|p| p.into_inner()).by_quit_alone(started));
    undo_of(attempt, running.as_deref(), by_quit, why)
}

/// Undoes what an attempt turned on ([`undo_now`]).
async fn undo(app: &AppHandle, attempt: &Attempt, why: Why) {
    let state = app.state::<crate::AppState>();
    let started = attempt.started_recording.as_deref();
    match undo_now(&state, attempt, why) {
        // The recording it started, by name: one that took its place since (the person stopped it and started their
        // own) is left alone.
        Undo::Discard => {
            if let Err(e) = crate::actions::cancel_recording(app, started).await {
                eprintln!("[echoledger] discarding the recording Live Assist started: {}", e.code().unwrap_or("error"));
            }
        }
        Undo::StaysStopped => {
            crate::actions::press(&state, crate::pending::Press::Stop, started);
        }
        Undo::CaptionsOff => crate::actions::stop_captions(app),
        Undo::Nothing => {}
    }
}

/// Whether the sign-in `recording` began in is over: it is still that person's, and goes on as it is.
pub(crate) fn is_left(state: &crate::AppState, recording: &str) -> bool {
    state.recording_sign_ins.of(recording).is_some_and(|began| began.number != state.sign_in_number())
}

/// "Keep running" on the `session_active` card (or the card closed): what the waiting start turned on is undone.
pub async fn keep_running(app: &AppHandle) {
    let pending = app.state::<crate::AppState>().assist.pending().take();
    if let Some(attempt) = pending {
        undo(app, &attempt, Why::Declined).await;
    }
}

/// What the end of a session does to the recording beside it (pure).
#[derive(Debug, PartialEq, Eq)]
pub struct AtEnd {
    /// The session started this recording: it stops (its captions with it).
    pub stop_recording: bool,
    /// The person's own recording goes on, and its captions were off before the session: they go off again.
    pub captions_off: bool,
}

/// `started`: the recording the session started; `running`: the recording now; `captions_were_on`: before the session.
pub fn at_end(started: Option<&str>, running: Option<&str>, captions_were_on: bool) -> AtEnd {
    let Some(running) = running else { return AtEnd { stop_recording: false, captions_off: false } };
    if started == Some(running) {
        return AtEnd { stop_recording: true, captions_off: false };
    }
    AtEnd { stop_recording: false, captions_off: !captions_were_on }
}

/// A chip's screen answer (or its next sentence) for the card (pure): its number, and the answer it takes the place of.
pub fn mark_rewrite(value: &mut serde_json::Value, n: Option<u64>, of: &str, again: &str) {
    if let Some(n) = n {
        value["n"] = n.into();
    }
    value["rewrite_of"] = of.into();
    value["rewrite"] = again.into();
}

/// Whether the card hides when the person ends the session (pure): not while it lists this call's screen answers, which
/// it keeps in its own memory until the person closes it.
pub fn hides_at_end(screen_answers: bool) -> bool {
    !screen_answers
}

/// [`at_end`] for a session taken out (pure): a practice started nothing, so a recording running now (one whose start
/// ended it) is the person's, its captions too; and so is one that began since its own recording ended.
pub fn at_end_of(taken: &super::Taken, running: Option<&str>) -> AtEnd {
    if taken.practice || taken.recording.as_deref() != running {
        return AtEnd { stop_recording: false, captions_off: false };
    }
    at_end(taken.started_recording.as_deref(), running, taken.captions_were_on)
}

/// What the relay connection of session `id` heard.
fn on_event(app: &AppHandle, id: &str, meeting_type: Option<&str>, event: AssistEvent) {
    let state = app.state::<crate::AppState>();
    // Screen help sends nothing while the connection is down.
    if matches!(event, AssistEvent::Reconnecting { .. }) {
        super::screen_help::disconnected(app, id);
    }
    match event {
        AssistEvent::Message(message) => {
            // Screen help's suggestion never takes the card's place; its errors go to its own panel.
            match super::screen_help::route(app, id, &message) {
                super::screen_help::Route::Card => {}
                // A Say's next sentence, numbered so a window reading the session back and hearing it live keeps it once.
                super::screen_help::Route::Numbered(n) => {
                    if let Some(mut value) = card::relay_message(&message, meeting_type) {
                        value["n"] = n.into();
                        if state.assist.with(id, |r| r.card.record(&value)).is_some() {
                            emit(app, &value);
                        }
                    }
                    return;
                }
                super::screen_help::Route::Swallow => return,
                // A chip's answer about the last look: shown in place of the answer it rewrites.
                super::screen_help::Route::Rewrite { n, of, again } => {
                    if let Some(mut value) = card::relay_message(&message, meeting_type) {
                        mark_rewrite(&mut value, n, &of, again);
                        if state.assist.with(id, |r| r.card.record(&value)).is_some() {
                            emit(app, &value);
                        }
                    }
                    return;
                }
                super::screen_help::Route::Screen(value) | super::screen_help::Route::Plain(value) => {
                    if state.assist.with(id, |r| r.card.record(&value)).is_some() {
                        emit(app, &value);
                    }
                    return;
                }
                // A screen answer, with the window its own request looked at (the list after the call says it).
                super::screen_help::Route::Answer { looked_at } => {
                    if let Some(mut value) = card::relay_message(&message, meeting_type) {
                        value["looked_at"] = serde_json::to_value(looked_at).unwrap_or_default();
                        if state.assist.with(id, |r| r.card.record(&value)).is_some() {
                            emit(app, &value);
                        }
                    }
                    return;
                }
            }
            // A relay that takes the answer controls (its `ready` has `thinking`) hears the person's style and thinking
            // level now; one that doesn't never gets them.
            if let ServerMessage::Ready(ready) = &message {
                let controls = ready.thinking.is_some();
                // V23-25: `me_speaking` only to a relay that takes it.
                let me_speaking = ready.features.as_ref().is_some_and(|f| f.iter().any(|x| x == "me_speaking"));
                let practice_kinds = takes_practice_kinds(ready.features.as_deref());
                let window_language = crate::words::language();
                let takes_phone = takes_companion(ready.features.as_deref());
                let phone_actions = state.settings().assist_phone_actions;
                let phone_flag = crate::ui_flags::cached(&state).is_on(PHONE_FLAG);
                state.assist.with(id, |r| {
                    r.turns.me_speaking = me_speaking;
                    // V23-33: a relay that restarted lost Show on my phone with the session; it hears it again, after
                    // the context the connection sent again first.
                    r.phone.takes = takes_phone;
                    if let Some(offer) = phone_offer_on_ready(r.phone, ready.resumed, phone_actions, phone_flag) {
                        r.handle.send(offer);
                    }
                    r.ready = true;
                    r.rewrites = ready.rewrites.clone();
                    r.plan_without_deeper = ready.plan_without_deeper();
                    r.help_queued = false;
                    let marked = r.card_v2 && ready.key_words == Some(true);
                    let before = (r.controls, r.marked);
                    r.controls = controls;
                    r.marked = marked;
                    // V23-23: a relay that takes the beginner practice hears its feedback's language (and the level,
                    // once chosen) in every settings send from now on.
                    let was = for_relay(&r.settings, before.0, before.1);
                    r.practice_kinds = r.practice && practice_kinds;
                    if r.practice_kinds {
                        r.settings = practice_settings(&r.settings, None, &window_language);
                    }
                    let now = for_relay(&r.settings, controls, marked);
                    if now != was {
                        r.handle.send(ClientMessage::ContextUpdate(Box::new(ContextUpdate { settings: Some(now), ..ContextUpdate::default() })));
                    }
                    // Get ready's preparation, to a relay that takes it (in place of Your preparation as a document),
                    // before a practice's first question, which is asked from it: Practice these again sends only its
                    // chosen questions.
                    if let Some(prepared) = prepared_on_ready(ready.features.as_deref(), &mut r.prepared) {
                        r.handle.send(ClientMessage::ContextUpdate(prepared));
                    }
                    // V23-08: a practice asks its first question as soon as the relay is ready (once a session).
                    if practice_asks_first(r.practice, r.practice_begun, r.practice_kinds) {
                        r.practice_begun = true;
                        r.handle.send(ClientMessage::PracticeNext);
                    }
                });
            }
            // Practice (V23-08): each question goes to the server with the turns (the report pairs it with the answers
            // after it); once every one was asked, the session ends and the card stays on Practice done.
            match &message {
                ServerMessage::PracticeQuestion(question) => {
                    let due = state.assist.with(id, |r| {
                        r.practice_asked = None;
                        // Practice these again counts its chosen questions only (a follow-up or a Try again is not one).
                        if counts_as_chosen(question) {
                            r.practice_count += 1;
                        }
                        let at = r.started.elapsed().as_millis() as u64;
                        r.batch.push(card::TurnRow::practice_question(question, at))
                    });
                    if due == Some(true) {
                        let app = app.clone();
                        tauri::async_runtime::spawn(async move { flush_turns(&app, false).await });
                    }
                }
                ServerMessage::PracticeDone(_) => {
                    state.assist.with(id, |r| r.practice_asked = None);
                    let (app, id) = (app.clone(), id.to_string());
                    tauri::async_runtime::spawn(async move { practice_done(&app, &id).await });
                }
                _ => {}
            }
            let Some(mut value) = card::relay_message(&message, meeting_type) else { return };
            // Practice these again: "Question n of m" of the chosen questions.
            if let ServerMessage::PracticeQuestion(question) = &message
                && let Some((limit, count)) = state.assist.with(id, |r| (r.practice_limit, r.practice_count))
                && limit.is_some()
            {
                let (index, total) = practice_numbers(limit, count, (question.index, question.total));
                value["index"] = index.into();
                value["total"] = total.into();
            }
            // An error that answers the practice's Next question: the card may ask again (no other error re-enables it).
            if let ServerMessage::Error(error) = &message {
                let answers = state.assist.with(id, |r| {
                    let answers = answers_practice_next(error, r.practice_asked);
                    if answers {
                        r.practice_asked = None;
                    }
                    answers
                });
                if answers == Some(true) {
                    value["answers"] = "practice_next".into();
                }
            }
            // The card's style for this session (the prep's, or the one last used on the card), with its `ready`.
            if value["type"] == "ready" && let Some(level) = state.assist.with(id, |r| r.card.hint_level.clone()) {
                value["hint_level"] = level.into();
            }
            if state.assist.with(id, |r| r.card.record(&value)).is_some() {
                emit(app, &value);
            }
            // A new question while the core hears the person quiet (their `me_speaking` off may have gone before it came):
            // its answer need not wait for a stop that already happened.
            if matches!(message, ServerMessage::NewQuestion(_))
                && let Some(Some(stopped)) = state.assist.with(id, |r| r.card.after_new_question(r.turns.speech.me_on()))
            {
                emit(app, &stopped);
            }
        }
        // The menus say when the connection drops and when it is back (`stop::Assistant::Reconnecting`); the card offers
        // Your notes once it has been down a while (V23-27, [`Watch`]).
        AssistEvent::Connected { .. } => {
            super::stop::note_connection(id, false);
            state.assist.with(id, |r| r.watch.connection(None));
        }
        AssistEvent::Reconnecting { .. } => {
            super::stop::note_connection(id, true);
            state.assist.with(id, |r| r.watch.connection(Some(Instant::now())));
        }
        // The relay's `seq` of a screen help request: its errors name it in `in_reply_to`.
        AssistEvent::Sent { seq } => super::screen_help::sent_as(app, id, seq),
        // A practice's Next question left: the error that answers it names this `seq`.
        AssistEvent::PracticeAsked { seq } => {
            state.assist.with(id, |r| r.practice_asked = Some(seq));
        }
        // Stopped by the app: `end` tells the card.
        AssistEvent::Ended(EndReason::Closed) => {}
        AssistEvent::Ended(reason) => {
            // Only this session's end: checked and taken under one lock.
            let Some(taken) = state.assist.take_session(id) else { return };
            // The card stays (it says how the session ended), with this call's screen answers if any.
            super::screen_help::session_ended(app, &taken.id);
            release_stream(app, &taken.id);
            emit(app, &card::ended_message(session::end_word(&reason), session::end_sentence(&reason).as_deref()));
            let app = app.clone();
            tauri::async_runtime::spawn(async move {
                send_last_turns(&app, &taken).await;
                // A newer connection took the session over elsewhere: it is not ended here.
                if reason != EndReason::Replaced && let Ok(api) = app.state::<crate::AppState>().api() {
                    let ended = api.assist_end(&taken.id).await;
                    end_answered(&app, &taken.id, &ended);
                }
            });
        }
    }
}

/// V23-27: a call that records this long (not paused) with nothing heard from the other side: the card says it can't
/// hear them, with Fix it.
pub const NO_AUDIO_AFTER: Duration = Duration::from_secs(10);
/// V23-27: the relay's connection down this long: the card offers Your notes (the prep it holds, so they work offline).
pub const NOTES_AFTER: Duration = Duration::from_secs(5);
/// One look counts for at most this long towards the time listened (a late look after a sleep is not all listening).
const MOST_LOOK: Duration = Duration::from_secs(2);

/// Whether the card's "I can't hear the other person yet" changes (pure): on once the call has listened
/// [`NO_AUDIO_AFTER`] without the other side heard, while it listens; off once they are heard, or while it doesn't
/// listen (paused); none otherwise.
pub fn other_silent_change(listened: Duration, listening: bool, heard: bool, shown: bool) -> Option<bool> {
    match (heard, shown) {
        (true, true) => Some(false),
        (false, true) if !listening => Some(false),
        (false, false) if listening && listened >= NO_AUDIO_AFTER => Some(true),
        _ => None,
    }
}

/// Whether the card's offline line with Your notes changes (pure): on once the connection has been down
/// [`NOTES_AFTER`], off once it is back; none otherwise.
pub fn offline_change(down_for: Option<Duration>, shown: bool) -> Option<bool> {
    match (down_for, shown) {
        (Some(down), false) if down >= NOTES_AFTER => Some(true),
        (None, true) => Some(false),
        _ => None,
    }
}

/// What a session watches for its card each second (V23-27): how long its call listened, whether the card says the
/// other side is unheard, since when the connection is down and whether the card says so, and whether headphones were
/// suggested.
#[derive(Clone, Debug, Default)]
pub struct Watch {
    listened: Duration,
    last: Option<Instant>,
    other_silent: bool,
    down_since: Option<Instant>,
    offline: bool,
    headphones_said: bool,
}

impl Watch {
    /// The relay's connection dropped (`at`), or is back (none). A drop while one is noted keeps its first moment.
    pub fn connection(&mut self, down_at: Option<Instant>) {
        self.down_since = match down_at {
            Some(at) => Some(self.down_since.unwrap_or(at)),
            None => None,
        };
    }

    /// One look (about every second): `listening` while the call's recording runs and neither it nor the card is paused
    /// (a practice never listens for the other side), `heard` once the other side was voiced. The card's messages that
    /// changed.
    pub fn look(&mut self, now: Instant, listening: bool, heard: bool) -> Vec<serde_json::Value> {
        let step = self.last.map_or(Duration::ZERO, |at| now.saturating_duration_since(at).min(MOST_LOOK));
        self.last = Some(now);
        if listening {
            self.listened += step;
        }
        let mut changed = Vec::new();
        if let Some(on) = other_silent_change(self.listened, listening, heard, self.other_silent) {
            self.other_silent = on;
            changed.push(card::other_silent_message(on));
        }
        if let Some(on) = offline_change(self.down_since.map(|at| now.saturating_duration_since(at)), self.offline) {
            self.offline = on;
            changed.push(card::offline_message(on));
        }
        changed
    }

    /// Headphones are suggested now (pure): the speech rule heard the other side in the microphone long enough
    /// ([`super::turns::Speech::suggests_headphones`]), never in this session before, and never on this computer before
    /// (`shown_before`, the setting the card saves once it has drawn the line). Noted as said.
    pub fn headphones_due(&mut self, suggested: bool, shown_before: bool) -> bool {
        let due = suggested && !shown_before && !self.headphones_said;
        self.headphones_said |= due;
        due
    }
}

/// While session `id` runs: due turn batches every second, the assist time left every minute, and the card's lines
/// for the other side unheard, the connection down and headphones (V23-27).
fn spawn_upkeep(app: &AppHandle, id: String) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let mut last_budget = Instant::now();
        loop {
            tokio::time::sleep(Duration::from_secs(1)).await;
            let state = app.state::<crate::AppState>();
            if state.assist.session_id().as_deref() != Some(id.as_str()) {
                return;
            }
            flush_turns(&app, false).await;
            watch(&app, &id);
            if last_budget.elapsed() >= BUDGET_EVERY {
                last_budget = Instant::now();
                if let Some(message) = state.assist.with(&id, |r| {
                    let message = r.budget.message(Instant::now());
                    r.card.record(&message);
                    message
                }) {
                    emit(&app, &message);
                }
            }
        }
    });
}

/// One second's look for the card (V23-27): the other side unheard while a call records, the connection down, and
/// headphones suggested once on this computer.
fn watch(app: &AppHandle, id: &str) {
    let state = app.state::<crate::AppState>();
    // A call's recording that runs (a practice's microphone never counts); paused time is not listening, nor is time
    // the card is paused.
    let recording = state.capture.info().is_some_and(|i| i.mode == crate::audio::RecordingMode::Call) && !state.capture.is_paused();
    let shown_before = state.settings_with(|s| s.assist_headphones_tip);
    let Some(changed) = state.assist.with(id, |r| {
        let listening = recording && !r.practice && !r.card.paused;
        let mut changed = r.watch.look(Instant::now(), listening, r.turns.speech.other_heard());
        // Said once a session; the card saves it as shown once it has drawn it (never again on this computer).
        if r.watch.headphones_due(!r.practice && r.turns.speech.suggests_headphones(), shown_before) {
            changed.push(card::headphones_message());
        }
        for message in &changed {
            r.card.record(message);
        }
        changed
    }) else {
        return;
    };
    for message in &changed {
        emit(app, message);
    }
}

/// Ends the session that runs: the last turns go, the server is told, the card hears `ended` and hides. A recording the
/// session started stops; one the person started before goes on, with captions as they were before the session.
/// Nothing runs: nothing to do.
pub async fn end(app: &AppHandle) -> AppResult<()> {
    // A start still waiting for the server (its busy minute) starts nothing now.
    STARTS.cancel();
    let state = app.state::<crate::AppState>();
    let Some(taken) = state.assist.take() else { return Ok(()) };
    // Noted at once and by name: a quit may have let go of the recording that this session started, and is finishing its files.
    if let Some(started) = taken.started_recording.as_deref().filter(|_| !taken.practice) {
        crate::actions::press(&state, crate::pending::Press::Stop, Some(started));
    }
    finish_end(app, taken).await
}

/// [`end`] for a session already taken (so it ends once, whoever asks).
async fn finish_end(app: &AppHandle, taken: super::Taken) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let screen_answers = super::screen_help::session_ended(app, &taken.id);
    release_stream(app, &taken.id);
    send_last_turns(app, &taken).await;
    let ended = match state.api()?.assist_end(&taken.id).await {
        // Already ended on the server (from another device, or by its time): what was wanted.
        Err(e) if e.code() == Some("session_ended") => Ok(()),
        other => other,
    };
    end_answered(app, &taken.id, &ended);
    // Another session has begun while the server was told: the card is that one's.
    if state.assist.session_id().is_none() {
        close_card(app, screen_answers);
    }
    let running = state.capture.info().map(|i| i.client_ref);
    let plan = at_end_of(&taken, running.as_deref());
    if plan.stop_recording {
        crate::actions::stop_recording(app, false).await?;
    } else if plan.captions_off && state.stream.captions_on() {
        crate::actions::stop_captions(app);
    }
    ended
}

/// The card hears that its session ended, and hides unless it lists screen answers.
fn close_card(app: &AppHandle, screen_answers: bool) {
    emit(app, &card::ended_message("closed", None));
    if hides_at_end(screen_answers) {
        crate::overlay::keyboard::give_back(app);
        crate::lifecycle::hide(app, WINDOW, "assist");
    }
}

/// [`finish_end`] for a session whose recording is over and maybe not the one that records now: the card, the stream and the
/// names go before anything of the next one can ask for them, and only its last turns and its end go to the server, in the
/// background. Whatever records is left alone.
fn end_at_once(app: &AppHandle, taken: super::Taken) {
    let screen_answers = super::screen_help::session_ended(app, &taken.id);
    release_stream(app, &taken.id);
    close_card(app, screen_answers);
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        send_last_turns(&app, &taken).await;
        let id = taken.id;
        let end = || {
            let (app, id) = (app.clone(), id.clone());
            async move { app.state::<crate::AppState>().api()?.assist_end(&id).await }
        };
        let ended = end_on_server(end, END_AGAIN_AFTER).await;
        end_answered(&app, &id, &ended);
        if let Err(e) = ended {
            eprintln!("[echoledger] ending Live Assist of the recording before (the server ends it by its own time): {e}");
        }
    });
}

/// The sign-in ended (a sign-out, or somebody signed in over it). Live Assist is that person's, with the prep, the notes and the
/// answers on its card: it is over at once, and a start that is on its way ends itself ([`start_as`]). What records goes on, with
/// its captions. `api` is that sign-in's, read before its key went.
pub fn sign_in_ends(app: &AppHandle, api: AppResult<crate::net::api::ApiClient>) {
    let taken = taken_at_sign_out(&app.state::<crate::AppState>());
    end_with_sign_in(app, taken, api.map(Arc::new));
}

/// The session that runs, a practice too, as its person signs out. What waits for them goes with it: the meetings Live Assist is
/// armed for, and a start whose question ("End it and start this one") still stands.
pub(crate) fn taken_at_sign_out(state: &crate::AppState) -> Option<Taken> {
    state.assist.armed().clear();
    state.assist.pending().take();
    state.assist.take().map(|taken| but_unwanted(state, taken))
}

/// Nothing stays on the card, screen answers and questions included, also when no session runs any more. The last turns of `taken`
/// and its end go to the server with the key of that sign-in, and the server hears that the key ended after them (`sign_outs`).
fn end_with_sign_in(app: &AppHandle, taken: Option<Taken>, api: AppResult<Arc<crate::net::api::ApiClient>>) {
    if let Some(taken) = &taken {
        super::screen_help::session_ended(app, &taken.id);
        release_stream(app, &taken.id);
    }
    emit(app, &card::ended_message("closed", None));
    crate::overlay::keyboard::give_back(app);
    crate::lifecycle::hide(app, WINDOW, "assist");
    let (Some(taken), Ok(api)) = (taken, api) else { return };
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        // Held, not waited for: an upload that is on its way keeps the key as long. On a dead connection not for long, as the
        // next person's uploads wait for it.
        let state = app.state::<crate::AppState>();
        let _round = state.upload_round.try_lock();
        let told = async {
            send_turns_of(&api, &taken).await;
            end_on_server(|| api.assist_end(&taken.id), END_AGAIN_AFTER).await
        };
        if !matches!(tokio::time::timeout(LAST_WORDS, told).await, Ok(Ok(()))) {
            eprintln!("[echoledger] ending Live Assist with its sign-in: the server ends it by its own time");
        }
    });
}

/// How long the last turns and the end of a session may take after its sign-in ended.
const LAST_WORDS: Duration = Duration::from_secs(20);

/// A practice asked its every question (`practice_done`, V23-08): it ends as the person's own end does (its microphone,
/// its last turns, the server's report), but its card stays on Practice done (Practice again, Close) until closed.
async fn practice_done(app: &AppHandle, id: &str) {
    let state = app.state::<crate::AppState>();
    // This practice only: a session started meanwhile is never ended for it.
    let Some(taken) = state.assist.take_session(id) else { return };
    super::screen_help::session_ended(app, &taken.id);
    release_stream(app, &taken.id);
    send_last_turns(app, &taken).await;
    if let Ok(api) = state.api()
        && let Err(e) = api.assist_end(&taken.id).await
        && e.code() != Some("session_ended")
    {
        eprintln!("[echoledger] ending a finished Live Assist practice: {e}");
    }
    emit(app, &card::ended_message("practice_done", None));
}

/// A practice that runs ends (its card closed, or a recording's captions need the stream): taken now, so a second
/// call ends nothing more, and a call's session is never ended for it.
pub fn end_practice(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    if let Some(taken) = state.assist.take_practice() {
        // Its microphone stops now, before a recording that ends it opens its own.
        state.stream.end_practice(app);
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            if let Err(e) = finish_end(&app, taken).await {
                eprintln!("[echoledger] ending a Live Assist practice: {e}");
            }
        });
    }
}

/// The server refused the speech token of practice `id` for good (API 2.0.0-ax; the stream has stopped and asks for
/// no other). That practice only, taken as `practice_done` takes it (a session started meanwhile goes on): its
/// microphone stops, and its card says so at once, stopped, with why (`ended`'s reason, [`PracticeStop::reason`]) and
/// Close, never "Listening…" with the microphone off while the server is told.
/// - [`PracticeStop::Budget`] (`402`, this month's Practice time used up): it ends as the person's own end does (its
///   last turns, the server's end), after the card's line, so nothing on the card waits on the server;
/// - [`PracticeStop::Ended`] (`409`, the server ended it): parked as it was, nothing more sent for it (the server took
///   no more turns or end).
pub fn stop_practice(app: &AppHandle, stop: crate::stt::shared::PracticeStop, id: &str) {
    let state = app.state::<crate::AppState>();
    let Some(taken) = state.assist.take_session(id) else { return };
    state.stream.end_practice(app);
    super::screen_help::session_ended(app, &taken.id);
    release_stream(app, &taken.id);
    emit(app, &card::ended_message(stop.reason(), None));
    if stop != crate::stt::shared::PracticeStop::Budget {
        return;
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        send_last_turns(&app, &taken).await;
        if let Ok(api) = app.state::<crate::AppState>().api()
            && let Err(e) = api.assist_end(&taken.id).await
            && e.code() != Some("session_ended")
        {
            eprintln!("[echoledger] ending a Live Assist practice out of Practice time: {e}");
        }
    });
}

/// Ends the Live Assist of `recording` at once without sending the turns it hasn't sent yet: a call a contact's Don't record
/// stopped (contract 2.0.0-w, decision 25), or one stopped and deleted, so nothing more of it goes anywhere. The session
/// is taken now (its every-second upkeep has nothing left to send), the card closes whatever the server says, and only
/// the end goes to the server, in the background. The recording is left to what stopped it; a practice open beside the
/// call goes on, and so does the session of another recording.
pub fn end_without_last_turns(app: &AppHandle, recording: Option<&str>) {
    let state = app.state::<crate::AppState>();
    if let Some(taken) = recording.and_then(|recording| state.assist.take_call(recording)) {
        end_taken_without_last_turns(app, taken);
    }
}

/// [`end_without_last_turns`] for a session already taken.
fn end_taken_without_last_turns(app: &AppHandle, taken: super::Taken) {
    // Nothing of this call stays on the card, screen answers included.
    super::screen_help::session_ended(app, &taken.id);
    release_stream(app, &taken.id);
    emit(app, &card::ended_message("closed", None));
    crate::overlay::keyboard::give_back(app);
    crate::lifecycle::hide(app, WINDOW, "assist");
    let (app, id) = (app.clone(), taken.id);
    tauri::async_runtime::spawn(async move {
        let end = || {
            let (app, id) = (app.clone(), id.clone());
            async move { app.state::<crate::AppState>().api()?.assist_end(&id).await }
        };
        let ended = end_on_server(end, END_AGAIN_AFTER).await;
        end_answered(&app, &id, &ended);
        if let Err(e) = ended {
            eprintln!("[echoledger] ending Live Assist without its last turns (the server ends it by its own time): {e}");
        }
    });
}

/// How long before the server is told a session ended once more, when it could not be at first.
pub const END_AGAIN_AFTER: Duration = Duration::from_secs(5);

/// Tells the server a session ended (`end`): once more after `wait` when it could not be told (no connection, or no
/// sign-in for a moment), then the failure is the caller's to say. Already ended there is what was wanted.
pub async fn end_on_server<F, Fut>(mut end: F, wait: Duration) -> AppResult<()>
where
    F: FnMut() -> Fut,
    Fut: std::future::Future<Output = AppResult<()>>,
{
    let done = |result: AppResult<()>| match result {
        Err(e) if e.code() != Some("session_ended") => Err(e),
        _ => Ok(()),
    };
    if done(end().await).is_ok() {
        return Ok(());
    }
    tokio::time::sleep(wait).await;
    done(end().await)
}

/// Whether a card button's rewrite may go to this relay (pure): `deeper` only when its `ready.rewrites` lists it (an
/// older relay, or a plan or practice without it, never gets it); every other button as before.
pub fn rewrite_listed(kind: &str, rewrites: Option<&[String]>) -> bool {
    kind != "deeper" || rewrites.is_some_and(|listed| listed.iter().any(|r| r == "deeper"))
}

/// Whether a card button's message may go to this relay (pure): [`rewrite_listed`], and card v2's `deeper` on a plan
/// without Go deeper (`free_deeper`: card v2, which shows the plan's line itself, and Free on a relay that says the
/// plan's limits): the relay answers with that line and starts nothing (V23-21), as on the phone.
pub fn may_send(kind: &str, rewrites: Option<&[String]>, free_deeper: bool) -> bool {
    rewrite_listed(kind, rewrites) || (kind == "deeper" && free_deeper)
}

/// A button on the card. Help me now while screen help looks at a window sends the look instead (the answer then
/// reads the screen).
pub fn send(app: &AppHandle, kind: &str) -> AppResult<()> {
    if kind == "help_now" && super::screen_help::takes_help_now(app) {
        let app = app.clone();
        tauri::async_runtime::spawn_blocking(move || super::screen_help::look(&app, super::screen_help::Trigger::HelpNow, ""));
        return Ok(());
    }
    let state = app.state::<crate::AppState>();
    // A practice of chosen questions that asked them all ends here (the relay would go on with its own).
    let finished = state.assist.with_current(|r| (kind == "practice_next" && r.practice && practice_finished_here(r.practice_limit, r.practice_count)).then(|| (r.id.clone(), r.practice_count)));
    if let Some(Some((id, asked))) = finished {
        on_event(app, &id, None, AssistEvent::Message(ServerMessage::PracticeDone(super::protocol::PracticeDone { asked })));
        return Ok(());
    }
    let message = state
        .assist
        .with_current(|r| {
            let message = send_message(kind, r.controls).filter(|_| may_send(kind, r.rewrites.as_deref(), r.card_v2 && r.plan_without_deeper))?;
            let (goes, queued) = help_while_connecting(kind, r.ready, r.help_queued);
            r.help_queued = queued;
            if goes {
                r.handle.send(message);
            }
            Some(())
        })
        .ok_or_else(|| AppError::msg(crate::words::named(NOT_RUNNING)))?;
    message.map(|_| ()).ok_or_else(|| AppError::msg(crate::words::named(CANT_DO)))
}

/// The card's practice actions (V23-23), only in a practice whose relay takes them: `begin` with the chosen `level`
/// (it goes with every settings send from now on, then the first question), `answered`, `retry` and `in_english` for
/// `question_id`.
pub fn practice(app: &AppHandle, kind: &str, question_id: Option<String>, level: Option<String>) -> AppResult<()> {
    let cannot = || AppError::msg(crate::words::named(CANT_DO));
    let question_id = question_id.map(|id| checked(&id).map(str::to_string)).transpose()?;
    if kind == "begin" && !level.as_deref().is_some_and(|l| PRACTICE_LEVELS.contains(&l)) {
        return Err(cannot());
    }
    let window_language = crate::words::language();
    let state = app.state::<crate::AppState>();
    state
        .assist
        .with_current(|r| {
            if !r.practice || !r.practice_kinds {
                return Err(cannot());
            }
            if kind == "begin" {
                r.settings = practice_settings(&r.settings, level.as_deref(), &window_language);
                r.handle.send(ClientMessage::ContextUpdate(Box::new(ContextUpdate { settings: Some(for_relay(&r.settings, r.controls, r.marked)), ..ContextUpdate::default() })));
                if !r.practice_begun {
                    r.practice_begun = true;
                    r.handle.send(ClientMessage::PracticeNext);
                }
                return Ok(());
            }
            r.handle.send(practice_message(kind, question_id).ok_or_else(cannot)?);
            Ok(())
        })
        .ok_or_else(|| AppError::msg(crate::words::named(NOT_RUNNING)))?
}

/// Show on my phone, from the card's ⋯ menu (V23-33): the running session offered to the person's phone (`on`, behind
/// `ca_phone_view`), with Let my phone press Help me now as set, or the phone's view closed (always: the kill switch
/// never leaves a phone showing). Only to a relay whose `ready` listed `companion`; the relay answers `companion`, which
/// the card shows.
pub fn phone_view(app: &AppHandle, on: bool) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let flag = crate::ui_flags::cached(&state).is_on(PHONE_FLAG);
    let allow = state.settings().assist_phone_actions;
    state
        .assist
        .with_current(|r| {
            r.handle.send(phone_offer(&mut r.phone, on, allow, flag).ok_or_else(|| AppError::msg(crate::words::named(CANT_DO)))?);
            Ok(())
        })
        .ok_or_else(|| AppError::msg(crate::words::named(NOT_RUNNING)))?
}

/// Let my phone press Help me now changed in Settings (V23-33): a phone that follows the running session hears it at
/// once (the relay tells it `companion_actions`), while `ca_phone_view` is on.
pub fn phone_actions_changed(app: &AppHandle, allow: bool) {
    let state = app.state::<crate::AppState>();
    let flag = crate::ui_flags::cached(&state).is_on(PHONE_FLAG);
    state.assist.with_current(|r| {
        if let Some(offer) = phone_offer_again(r.phone, allow, flag) {
            r.handle.send(offer);
        }
    });
}

/// `ca_phone_view` went from on to off (ui_flags::announce, never on another flag's change): the running session's
/// phone view closes at once, and the card (whose flags were read as it opened) hears `companion_off`: Show on my phone
/// leaves its ⋯ with its line.
pub fn phone_flag_turned_off(app: &AppHandle) {
    let off = app.state::<crate::AppState>().assist.with_current(|r| {
        if let Some(stop) = phone_flag_off(&mut r.phone) {
            r.handle.send(stop);
        }
        let off = card::companion_off_message();
        r.phone.takes.then(|| {
            r.card.record(&off);
            off
        })
    });
    if let Some(Some(off)) = off {
        emit(app, &off);
    }
}

/// `ca_phone_view` went from off to on during a call (ui_flags::announce): the `companion_off` kept for the card goes,
/// so a card window opened after it follows the flags it reads (Show on my phone is back in its ⋯). Nothing is offered:
/// the person presses Show on my phone again.
pub fn phone_flag_turned_on(app: &AppHandle) {
    app.state::<crate::AppState>().assist.with_current(|r| r.card.forget("companion_off"));
}

/// The longest the read-aloud voice holds a practice's microphone: a card that never says the voice stopped (its window
/// closed, a voice that never ends) lets it go after this.
pub const PRACTICE_VOICE_MAX: Duration = Duration::from_secs(60);

/// Each hold of the voice and each release: a cap lets go only the hold it was set for.
static VOICE_HOLDS: AtomicU64 = AtomicU64::new(0);

/// The voice's cap lets the microphone go (pure): only while no later hold or release came since its own.
pub fn voice_cap_releases(current: u64, mine: u64) -> bool {
    current == mine
}

/// The practice card reads the question aloud (`on`) or stopped: its microphone is held back meanwhile, so the voice is
/// never heard as the person's answer, and for [`PRACTICE_VOICE_MAX`] at most. Nothing for a call's session.
pub fn practice_voice(app: &AppHandle, on: bool) {
    let state = app.state::<crate::AppState>();
    if state.assist.practice() != Some(true) {
        return;
    }
    let mine = VOICE_HOLDS.fetch_add(1, Ordering::SeqCst) + 1;
    state.stream.hold_practice(app, crate::stt::shared::PracticeHold::Voice, on);
    if on {
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            tokio::time::sleep(PRACTICE_VOICE_MAX).await;
            if voice_cap_releases(VOICE_HOLDS.load(Ordering::SeqCst), mine) {
                app.state::<crate::AppState>().stream.hold_practice(&app, crate::stt::shared::PracticeHold::Voice, false);
            }
        });
    }
}

/// Say it in Urdu first is on (`urdu`) or over: practice's run listens in Urdu with English meanwhile, so the answer
/// in Urdu arrives as Urdu. Nothing for a call's session.
pub fn practice_language(app: &AppHandle, urdu: bool) {
    let state = app.state::<crate::AppState>();
    if state.assist.practice() == Some(true) {
        state.stream.set_practice_language(app, urdu.then(|| crate::stt::shared::PRACTICE_URDU_LANGUAGE.to_string()));
    }
}

/// Whether a card button's message goes to the relay now (pure), and whether a Help me now waits for the connection
/// after it: before the relay is ready only one Help me now waits (more would be answered one after another once it
/// connects); once it is ready, every one goes.
pub fn help_while_connecting(kind: &str, ready: bool, queued: bool) -> (bool, bool) {
    if ready || kind != "help_now" {
        return (true, queued && !ready);
    }
    (!queued, true)
}

/// The card's mode, hint level, thinking level, pause or mute: the relay hears the settings from its next answer on; the
/// card's state comes back. The style and thinking level are kept for the next call.
pub fn set(app: &AppHandle, change: CardSettings) -> AppResult<Snapshot> {
    let state = app.state::<crate::AppState>();
    let now = Utc::now();
    if change.hint_level.as_deref().is_some_and(|l| !HINT_LEVELS.contains(&l)) || change.thinking.as_deref().is_some_and(|t| !THINKING.contains(&t)) {
        return Err(AppError::msg(crate::words::named(CANT_DO)));
    }
    let (id, snapshot, practice_quiet) = state
        .assist
        .with_current(|r| {
            if let Some(level) = &change.hint_level {
                r.card.hint_level.clone_from(level);
            }
            if let Some(thinking) = &change.thinking {
                r.card.thinking.clone_from(thinking);
            }
            if let Some(paused) = change.paused {
                r.card.paused = paused;
            }
            if let Some(seconds) = change.muted_seconds {
                r.card.mute(seconds, now);
            }
            let settings = settings_update(&r.settings, &change, r.card.quiet(now));
            r.settings = settings.clone();
            r.handle.send(ClientMessage::ContextUpdate(Box::new(ContextUpdate { settings: Some(for_relay(&settings, r.controls, r.marked)), ..ContextUpdate::default() })));
            (r.id.clone(), r.card.snapshot(now), r.practice.then(|| r.card.quiet(now)))
        })
        .ok_or_else(|| AppError::msg(crate::words::named(NOT_RUNNING)))?;
    // A practice's card muted or paused: its microphone is held back meanwhile (nothing said then is heard).
    if let Some(quiet) = practice_quiet {
        state.stream.hold_practice(app, crate::stt::shared::PracticeHold::Quiet, quiet);
    }
    if change.hint_level.is_some() || change.thinking.is_some() {
        state.update_settings(|s| {
            if change.hint_level.is_some() {
                s.assist_hint_level.clone_from(&change.hint_level);
            }
            if change.thinking.is_some() {
                s.assist_thinking.clone_from(&change.thinking);
            }
        })?;
    }
    // A mute ends by itself: suggestions come again unless the card was paused meanwhile.
    if let Some(seconds) = change.muted_seconds {
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            tokio::time::sleep(Duration::from_secs(seconds.min(24 * 3600)) + Duration::from_millis(50)).await;
            let state = app.state::<crate::AppState>();
            let practice_quiet = state.assist.with(&id, |r| {
                let quiet = r.card.quiet(Utc::now());
                if !quiet {
                    let settings = Settings { assist: Some("on".into()), ..r.settings.clone() };
                    r.settings = settings.clone();
                    r.handle.send(ClientMessage::ContextUpdate(Box::new(ContextUpdate { settings: Some(for_relay(&settings, r.controls, r.marked)), ..ContextUpdate::default() })));
                }
                r.practice.then_some(quiet)
            });
            // A practice's microphone hears again once its mute is over (unless it was paused meanwhile).
            if let Some(Some(quiet)) = practice_quiet {
                state.stream.hold_practice(&app, crate::stt::shared::PracticeHold::Quiet, quiet);
            }
        });
    }
    Ok(snapshot)
}

/// What the person did with a suggestion of the running session.
pub async fn feedback(app: &AppHandle, suggestion_id: &str, action: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let action = feedback_action(action).ok_or_else(|| AppError::msg(crate::words::named(CANT_DO)))?;
    let id = state.assist.session_id().ok_or_else(|| AppError::msg(crate::words::named(NOT_RUNNING)))?;
    state.api()?.assist_suggestion_action(&id, checked(suggestion_id)?, action).await
}

/// The card drew a suggestion's first text `render_ms` after its `suggestion_start` (the "shown" report), with `e2e_ms`
/// for an automatic answer only ([`e2e_counts`]).
pub async fn shown(app: &AppHandle, suggestion_id: &str, render_ms: u64, painted_at_ms: Option<u64>) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let id = state.assist.session_id().ok_or_else(|| AppError::msg(crate::words::named(NOT_RUNNING)))?;
    let suggestion_id = checked(suggestion_id)?;
    let voiced = state.assist.other_voiced_wall_ms();
    let e2e = state.assist.with(&id, |r| shown_e2e(&r.card, r.practice, suggestion_id, voiced, painted_at_ms)).flatten();
    state.api()?.assist_suggestion_shown(&id, suggestion_id, render_ms.min(600_000), e2e).await
}

/// Whether a shown suggestion's report carries `e2e_ms` (pure): only an automatic answer, the one the relay started on
/// the other side's question (`answer`, and its fallback, which keeps the kind). A press starts the others (Help me now,
/// Regenerate, a chip's Shorter, More detail or Go deeper, a screen look), a draft's upgrade comes after its draft was
/// shown, and a practice's answers wait for the person: their timing would skew how fast answers come. `render_ms`
/// goes for every one.
pub fn e2e_counts(kind: Option<&str>, practice: bool) -> bool {
    !practice && kind == Some("answer")
}

/// The shown report's `e2e_ms` for suggestion `id` of a session (pure): V23-25's end to end, from the other side's last
/// voiced moment to the first word painted ([`super::turns::e2e_ms`], numbers only), for an automatic answer only.
pub fn shown_e2e(card: &Card, practice: bool, id: &str, other_voiced_wall_ms: Option<u64>, painted_wall_ms: Option<u64>) -> Option<u64> {
    e2e_counts(card.kind_of(id).as_deref(), practice).then(|| super::turns::e2e_ms(other_voiced_wall_ms, painted_wall_ms)).flatten()
}

/// The card's state for a window opened mid-session; none when no session runs.
pub fn snapshot(app: &AppHandle) -> Option<Snapshot> {
    let state = app.state::<crate::AppState>();
    state.assist.with_current(|r| r.card.snapshot(Utc::now())).or_else(|| STARTING_CARD.load(Ordering::SeqCst).then(starting_snapshot))
}

/// What a card window built during a start's busy minute reads (no session yet): that it is starting.
fn starting_snapshot() -> Snapshot {
    let mut card = Card::new(None, None);
    card.record(&card::starting_message());
    card.snapshot(Utc::now())
}

/// The pill's More › Show Live Assist card (PILL-06), the Live page's: the card of the session that runs comes back on
/// the screen, opened up and on a connected display ([`reveal_card`]).
pub fn show_card(app: &AppHandle) {
    if app.state::<crate::AppState>().assist.session_id().is_some() {
        show_window(app);
        open_up(app);
    }
}

/// What the Live Assist button on the pill and on the captions does (pure): with a session on this computer, its card
/// comes on the screen; with none, Live Assist starts on the call being recorded (`call`: its `client_ref`); with no call,
/// nothing (the button isn't offered then).
#[derive(Debug, PartialEq, Eq)]
pub enum OpenForCall {
    Show,
    Start(String),
    NoCall,
}

/// `running`: whether the session on this computer is a practice (none when none runs); `starting`: a start is under
/// way. A practice's card is not the call's: the start asks to end the practice and start on this call (its
/// `session_active` offer on the card). A start under way: its card is shown, nothing starts twice.
pub fn open_for_call_does(running: Option<bool>, starting: bool, call: Option<&str>) -> OpenForCall {
    match (running, call) {
        (Some(true), Some(call)) => OpenForCall::Start(call.to_string()),
        (Some(_), _) => OpenForCall::Show,
        (None, _) if starting => OpenForCall::Show,
        (None, Some(call)) => OpenForCall::Start(call.to_string()),
        (None, None) => OpenForCall::NoCall,
    }
}

/// Whether the pill and the captions show their Live Assist button (pure): during a call (never a voice note) while
/// Live Assist is on for this person, whether a session runs or not, so it never comes and goes under the pointer.
pub fn button_shown(mode: Option<crate::audio::RecordingMode>, live_assist: bool) -> bool {
    live_assist && mode == Some(crate::audio::RecordingMode::Call)
}

/// The plan or this month's time doesn't give Live Assist (pure): the refusal's own sentence is what the button says
/// (which plan has it, or that the month's time is used), never "didn't start" with a Retry that can't help.
pub fn plan_refusal(e: &AppError) -> bool {
    matches!(e.code(), Some("feature_not_in_plan" | "budget_exhausted" | "limit_reached"))
}

/// The Live Assist button on the pill and on the captions, during a call: one click shows the running session's card,
/// or starts Live Assist on this call (its card opens). A refusal by the plan comes back as `assist_plan` with its
/// sentence; `session_active` (a session on another device) as it is, the card asking.
pub async fn open_for_call(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let call = state.capture.info().filter(|i| i.mode == crate::audio::RecordingMode::Call).map(|i| i.client_ref);
    match open_for_call_does(state.assist.practice(), starting(), call.as_deref()) {
        OpenForCall::Show => {
            reveal_card(app);
            Ok(())
        }
        OpenForCall::Start(call) => match start(app, None, None, false, Some(call)).await {
            Ok(_) => Ok(()),
            // Another click's start got there first: its card.
            Err(e) if e.code() == Some(STILL_STARTING) => {
                reveal_card(app);
                Ok(())
            }
            // Stopped while it waited for the server: nothing failed.
            Err(e) if e.code() == Some(START_STOPPED) => Ok(()),
            Err(e) if plan_refusal(&e) => Err(AppError::coded("assist_plan", serde_json::json!({"text": e.to_string()}))),
            Err(e) => Err(e),
        },
        OpenForCall::NoCall => Err(offer_gone()),
    }
}

/// The card of the running session comes on the screen as the person left it, but opened up (not minimised) and on a
/// connected display: one kept built where a display was disconnected meanwhile is moved onto one at once.
fn reveal_card(app: &AppHandle) {
    show_window(app);
    open_up(app);
}

/// The card on the screen opens up (not minimised), and moves onto a connected display if it is off every one.
fn open_up(app: &AppHandle) {
    crate::lifecycle::emit(app, WINDOW, REVEAL, true);
    crate::overlay::bring_on_screen_later(app, WINDOW);
}

/// What the card's page hears when the person asked for it (the pill's or the captions' Live Assist button, Show Live
/// Assist card): it opens up if it was minimised.
pub const REVEAL: &str = "assist:reveal";

/// Whether the pill's More menu offers the card (pure): a session runs, and its card is not on the screen.
pub fn card_offered(running: bool, shown: bool) -> bool {
    running && !shown
}

/// The card hides: a call's session goes on (the pill brings the card back); a practice's ends.
pub fn hide_card(app: &AppHandle) {
    // The keyboard its Ask field had goes back to the app in front first.
    crate::overlay::keyboard::give_back(app);
    // Off the screen now (its page draws nothing and its clicks go through); the window itself goes after the grace.
    crate::lifecycle::emit(app, WINDOW, VISIBILITY, false);
    crate::overlay::make_click_through(app, WINDOW);
    crate::lifecycle::hide(app, WINDOW, "assist");
    let state = app.state::<crate::AppState>();
    // A practice's card closed: it ends (nothing would bring it back, and it would refuse every start meanwhile).
    end_practice(app);
    // Closing the card while it asked about another session is "Keep running".
    if state.assist.pending().is_some() {
        let app = app.clone();
        tauri::async_runtime::spawn(async move { keep_running(&app).await });
    }
}

/// Whether a session ends because of the flags (pure): `live_assist` is off and one runs.
pub fn ends_with_flags(flags: &crate::ui_flags::UiFlags, running: bool) -> bool {
    running && !super::enabled(flags)
}

/// `live_assist` turned off for this person: a session that runs ends.
pub fn stop_unless_enabled(app: &AppHandle, flags: &crate::ui_flags::UiFlags) {
    let state = app.state::<crate::AppState>();
    // A start still waiting for the server starts nothing once Live Assist is off.
    if !super::enabled(flags) && starting() {
        STARTS.cancel();
    }
    if !ends_with_flags(flags, state.assist.session_id().is_some()) {
        return;
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let _ = end(&app).await;
    });
}

// ---- preps and scheduling ----------------------------------------------------------------------------------------

pub async fn preps(app: &AppHandle, status: Option<String>) -> AppResult<Vec<Prep>> {
    app.state::<crate::AppState>().api()?.assist_preps(status.as_deref().filter(|s| !s.is_empty())).await
}

pub async fn prep_save(app: &AppHandle, draft: crate::net::models::PrepDraft) -> AppResult<Prep> {
    if let Some(id) = &draft.id {
        checked(id)?;
    }
    app.state::<crate::AppState>().api()?.assist_prep_save(&draft).await
}

/// Deletes a prep: once the server has, it waits for no meeting here either, so no call offers it ([`forget_prep`]).
pub async fn prep_delete(app: &AppHandle, id: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    state.api()?.assist_prep_delete(checked(id)?).await?;
    forget_prep(&state.assist, id);
    super::stop::refresh(app);
    Ok(())
}

/// A deleted prep, as Stop Waiting lets one go: out of the armed list, and its arming timer cancelled (a timer whose
/// arm is on its way checks again before it adds the prep).
pub fn forget_prep(registry: &super::Registry, prep_id: &str) {
    arming().lock().unwrap_or_else(|p| p.into_inner()).remove(prep_id);
    registry.armed().retain(|a| a.prep_id != prep_id);
}

pub async fn prep_documents_add(app: &AppHandle, id: &str, file_ids: &[String]) -> AppResult<Prep> {
    if file_ids.is_empty() || !file_ids.iter().all(|f| valid_id(f)) {
        return Err(AppError::msg("Choose project files to add."));
    }
    app.state::<crate::AppState>().api()?.assist_prep_documents_add(checked(id)?, file_ids).await
}

pub async fn prep_document_remove(app: &AppHandle, id: &str, file_id: &str) -> AppResult<Prep> {
    app.state::<crate::AppState>().api()?.assist_prep_document_remove(checked(id)?, checked(file_id)?).await
}

/// One generation per prep's arming timer: a newer schedule cancels the older timer.
static ARMING: AtomicU64 = AtomicU64::new(0);

fn arming() -> &'static std::sync::Mutex<std::collections::HashMap<String, u64>> {
    static TIMERS: std::sync::OnceLock<std::sync::Mutex<std::collections::HashMap<String, u64>>> = std::sync::OnceLock::new();
    TIMERS.get_or_init(Default::default)
}

/// Schedules a prep for `at` (RFC 3339): the server stores it, and the app arms it 2 minutes before.
pub async fn schedule(app: &AppHandle, prep_id: &str, at: &str) -> AppResult<Prep> {
    let when = DateTime::parse_from_rfc3339(at).map_err(|_| AppError::msg("Choose a date and time for the meeting."))?.with_timezone(&Utc);
    let fields = serde_json::json!({"scheduled_at": when.to_rfc3339(), "status": "scheduled"});
    let prep = app.state::<crate::AppState>().api()?.assist_prep_patch(checked(prep_id)?, &fields).await?;
    arm_later(app, prep.clone(), when);
    Ok(prep)
}

/// Arms `prep` at [`arm_at`] (at once when that has passed); one armed entry per prep.
fn arm_later(app: &AppHandle, prep: Prep, at: DateTime<Utc>) {
    // The menus' Stop Waiting let it go: not armed again.
    if super::stop::dismissed(&prep.id) {
        return;
    }
    let prep_id = prep.id.clone();
    let generation = ARMING.fetch_add(1, Ordering::SeqCst) + 1;
    arming().lock().unwrap_or_else(|p| p.into_inner()).insert(prep_id.clone(), generation);
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let wait = (arm_at(at) - Utc::now()).to_std().unwrap_or(Duration::ZERO);
        tokio::time::sleep(wait).await;
        if arming().lock().unwrap_or_else(|p| p.into_inner()).get(&prep_id) != Some(&generation) {
            return;
        }
        let state = app.state::<crate::AppState>();
        let Ok(api) = state.api() else { return };
        let until = match api.assist_prep_arm(&prep_id).await {
            Ok(until) => until.and_then(|u| DateTime::parse_from_rfc3339(&u).ok()).map(|u| u.with_timezone(&Utc)),
            Err(e) => {
                eprintln!("[echoledger] arming a Live Assist prep: {}", e.code().unwrap_or("error"));
                return;
            }
        };
        let until = until.unwrap_or(at + chrono::Duration::minutes(10));
        // Only a call that starts from now on can be the meeting, never one already running.
        let entry = Armed::from_prep(&prep, at, Utc::now(), until);
        let mut armed = state.assist.armed();
        // Deleted (or scheduled again) while the server armed it: this timer adds nothing.
        if arming().lock().unwrap_or_else(|p| p.into_inner()).get(&prep_id) != Some(&generation) {
            return;
        }
        armed.retain(|a| a.prep_id != prep_id && a.waits(Utc::now()));
        armed.push(entry);
    });
}

impl Armed {
    pub fn waits(&self, now: DateTime<Utc>) -> bool {
        now <= self.until
    }
}

/// At start or when Live Assist turns on: the scheduled preps get their arming timers again.
pub fn rearm(app: &AppHandle) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let Ok(scheduled) = preps(&app, Some("scheduled".into())).await else { return };
        for prep in scheduled {
            let at = prep.scheduled_at.as_deref().and_then(|a| DateTime::parse_from_rfc3339(a).ok()).map(|a| a.with_timezone(&Utc));
            if let Some(at) = at.filter(|at| *at + chrono::Duration::minutes(10) > Utc::now()) {
                arm_later(&app, prep, at);
            }
        }
    });
}

/// How long the offer waits for the caller's name when a prep names a person.
const CALLER_WAIT: Duration = Duration::from_secs(10);

/// A recording started: the session of the one before ends, as the new one's words are not for it. And when it may be an armed
/// prep's meeting, the card asks "Start Live Assist for <prep>?". Live Assist never starts by itself; never for a voice note
/// or a call that was running before the prep was armed.
pub fn on_recording_started(app: &AppHandle, info: &crate::audio::RecordingInfo) {
    if let Some(taken) = taken_by_next(&app.state::<crate::AppState>(), &info.client_ref) {
        end_at_once(app, taken);
    }
    if app.state::<crate::AppState>().assist.armed().is_empty() {
        return;
    }
    let (app, info) = (app.clone(), info.clone());
    tauri::async_runtime::spawn(async move {
        let late_at = Instant::now() + CALLER_WAIT;
        loop {
            let state = app.state::<crate::AppState>();
            if state.assist.session_id().is_some() || state.capture.info().map(|i| i.client_ref) != Some(info.client_ref.clone()) {
                return;
            }
            let caller = crate::actions::caller_here(&state, &info.client_ref).and_then(|c| c.name);
            let call = CallStart { mode: info.mode, started_at: info.started_at, source_app: &info.source_app, caller: caller.as_deref() };
            let (decision, offer) = {
                let armed = state.assist.armed();
                let decision = decide(&armed, &call, Instant::now() >= late_at);
                let offer = match &decision {
                    Arming::Offer(id) => armed.iter().find(|a| &a.prep_id == id).map(|a| offer_message(a, caller.as_deref(), &info.client_ref)),
                    _ => None,
                };
                (decision, offer)
            };
            match decision {
                Arming::Nothing => return,
                Arming::Wait => tokio::time::sleep(Duration::from_secs(2)).await,
                Arming::Offer(_) => {
                    if let Some(offer) = offer {
                        show_window(&app);
                        emit(&app, &offer);
                    }
                    return;
                }
            }
        }
    });
}

// ---- the card window ---------------------------------------------------------------------------------------------

/// The card comes on: built when needed, and its page told to draw it again (a card hidden with its
/// × stays built for a while, drawing nothing).
fn show_window(app: &AppHandle) {
    crate::lifecycle::show(app, WINDOW, "assist");
    crate::lifecycle::emit(app, WINDOW, VISIBILITY, true);
}

/// What the card's page hears when it is shown or hidden (`AssistApp`).
pub const VISIBILITY: &str = "assist:visibility";

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn the_shown_report_carries_e2e_ms_for_an_automatic_answer_and_never_for_a_chip_s() {
        use super::super::protocol::{SuggestionKind, SuggestionStart};
        let start = |id: &str, kind: SuggestionKind| {
            let message = ServerMessage::SuggestionStart(SuggestionStart { suggestion_id: id.into(), turn_id: Some("t-1".into()), kind, mode: "balanced".into(), model: "m".into(), speculative: false, draft: false, replaces: None });
            card::relay_message(&message, None).unwrap()
        };
        let mut card = Card::new(None, None);
        for (id, kind) in [("auto-1", SuggestionKind::Answer), ("chip-1", SuggestionKind::Shorter), ("detail-1", SuggestionKind::Detailed), ("help-1", SuggestionKind::HelpNow), ("again-1", SuggestionKind::Regenerate), ("up-1", SuggestionKind::Upgrade), ("deeper-1", SuggestionKind::Other)] {
            card.record(&start(id, kind));
        }
        let (voiced, painted) = (Some(10_000), Some(11_150));
        // The relay's answer to the other side's question: its end to end goes, with render_ms.
        assert_eq!(card.kind_of("auto-1").as_deref(), Some("answer"));
        assert_eq!(shown_e2e(&card, false, "auto-1", voiced, painted), Some(1_150));
        // A chip's Shorter: started by a press, so render_ms only.
        assert_eq!(card.kind_of("chip-1").as_deref(), Some("shorter"));
        assert_eq!(shown_e2e(&card, false, "chip-1", voiced, painted), None);
        // More detail, Help me now, Regenerate, a draft's upgrade, Go deeper (a kind this app reads as other), a screen
        // look (never on the card) and a practice's answer: none either.
        for id in ["detail-1", "help-1", "again-1", "up-1", "deeper-1", "screen-1"] {
            assert_eq!(shown_e2e(&card, false, id, voiced, painted), None, "{id}");
        }
        assert_eq!(shown_e2e(&card, true, "auto-1", voiced, painted), None, "practice");
        // An automatic answer whose moments aren't known (or over a minute apart) has none, as before.
        assert_eq!(shown_e2e(&card, false, "auto-1", None, painted), None);
        assert_eq!(shown_e2e(&card, false, "auto-1", voiced, Some(80_000)), None);
        // The report itself: e2e as decided here, render_ms whatever the kind.
        let source = include_str!("live.rs");
        let shown = &source[source.find("pub async fn shown(").unwrap()..];
        let shown = &shown[..shown.find("\n}\n").unwrap()];
        assert!(shown.contains("shown_e2e(&r.card, r.practice, suggestion_id, voiced, painted_at_ms)"));
        assert!(shown.contains("assist_suggestion_shown(&id, suggestion_id, render_ms.min(600_000), e2e)"));
    }

    #[test]
    fn screen_help_s_chip_answers_name_the_answer_they_replace_and_the_card_stays_for_its_list() {
        let mut value = serde_json::json!({"type": "say_delta", "suggestion_id": "s-2", "text": "Short."});
        mark_rewrite(&mut value, Some(7), "s-1", "shorter");
        assert_eq!(value, serde_json::json!({"type": "say_delta", "suggestion_id": "s-2", "text": "Short.", "n": 7, "rewrite_of": "s-1", "rewrite": "shorter"}));
        let mut answer = serde_json::json!({"type": "screen_answer", "suggestion_id": "s-2"});
        mark_rewrite(&mut answer, None, "s-1", "urdu");
        assert!(answer.get("n").is_none());
        assert_eq!((answer["rewrite_of"].as_str(), answer["rewrite"].as_str()), (Some("s-1"), Some("urdu")));
        // Ended by the person: the card hides, unless it lists this call's screen answers; a call stopped by Don't record
        // or deleted always closes it.
        assert!(hides_at_end(false));
        assert!(!hides_at_end(true));
        let live = include_str!("live.rs");
        let gone = &live[live.find("fn end_taken_without_last_turns(").unwrap()..];
        let gone = &gone[..gone.find("\n}\n").unwrap()];
        assert!(gone.contains("crate::lifecycle::hide(app, WINDOW, \"assist\")") && !gone.contains("hides_at_end"));
    }

    #[test]
    fn one_start_at_a_time_and_the_hold_goes_however_the_start_ends() {
        static ONE: OneAtATime = OneAtATime::new();
        let first = ONE.begin().expect("free");
        assert!(ONE.held());
        assert!(ONE.begin().is_none(), "a second click while the first starts");
        drop(first);
        assert!(!ONE.held(), "let go when the start ends");
        // A start that fails (or whose task is dropped) lets go too.
        let failed = || -> Result<(), ()> {
            let _held = ONE.begin().ok_or(())?;
            Err(())
        };
        assert!(failed().is_err());
        assert!(ONE.begin().is_some());
        assert_eq!(still_starting().code(), Some(STILL_STARTING));
    }

    #[test]
    fn the_live_assist_button_shows_the_card_or_starts_live_assist_on_this_call() {
        assert_eq!(open_for_call_does(Some(false), false, Some("r1")), OpenForCall::Show, "the call's session: its card");
        assert_eq!(open_for_call_does(None, false, Some("r1")), OpenForCall::Start("r1".into()), "on this call, with no prep");
        assert_eq!(open_for_call_does(None, true, Some("r1")), OpenForCall::Show, "a start under way: its card, never a second start");
        assert_eq!(open_for_call_does(Some(true), false, Some("r1")), OpenForCall::Start("r1".into()), "a practice runs: the start offers to end it");
        assert_eq!(open_for_call_does(Some(true), false, None), OpenForCall::Show);
        assert_eq!(open_for_call_does(None, false, None), OpenForCall::NoCall);
        // For a call only, while Live Assist is on for this person; the same whether a session runs or not.
        assert!(button_shown(Some(crate::audio::RecordingMode::Call), true));
        assert!(!button_shown(Some(crate::audio::RecordingMode::Call), false), "not on for this person");
        assert!(!button_shown(Some(crate::audio::RecordingMode::VoiceNote), true), "never a voice note");
        assert!(!button_shown(None, true));
        // The plan's refusal is said in its own words (which plan has it), never "didn't start" with a Retry.
        let refused = |status: u16, code: &str| AppError::Server { status, message: "x".into(), code: Some(code.into()), retry_after_secs: None };
        assert!(plan_refusal(&AppError::coded("feature_not_in_plan", json!({"text": "Live Assist is in the Pro plan."}))));
        assert!(plan_refusal(&refused(402, "budget_exhausted")));
        assert!(!plan_refusal(&refused(503, "relay_unavailable")));
        assert!(!plan_refusal(&AppError::msg("no network")));
    }

    #[test]
    fn an_automatic_start_never_asks_about_this_computer_s_own_session() {
        let device = crate::net::models::ActiveAssist { session_id: "as-1".into(), practice: false, device_id: Some("dev-1".into()) };
        let here = active_message(&device, Some("dev-1"), &Again::default());
        let elsewhere = active_message(&device, Some("dev-2"), &Again::default());
        assert_eq!((here["here"].as_bool(), elsewhere["here"].as_bool()), (Some(true), Some(false)));
        assert!(quiet_for_automatic(&AppError::coded("session_active", here)), "the person's own start got there: no notice");
        assert!(!quiet_for_automatic(&AppError::coded("session_active", elsewhere)), "another device: said as before");
        assert!(quiet_for_automatic(&still_starting()));
        assert!(quiet_for_automatic(&offer_gone()), "the call is over: no notice that Live Assist isn't helping");
        let used_up = AppError::Server { status: 402, message: "x".into(), code: Some("budget_exhausted".into()), retry_after_secs: None };
        assert!(!quiet_for_automatic(&used_up), "the month's time is said once");
    }

    #[test]
    fn a_start_refused_for_capacity_is_asked_again_for_about_a_minute() {
        let server = |status: u16, code: Option<&str>, after: Option<u64>| AppError::Server { status, message: "x".into(), code: code.map(String::from), retry_after_secs: after };
        let s = Duration::from_secs;
        // Busy: the engine's or the server's limit on new sessions, or no connection for a moment.
        assert_eq!(start_again_after(&server(429, Some("rate_limited"), None), 0, s(0)), Some(s(2)));
        assert_eq!(start_again_after(&server(503, Some("provider_unavailable"), None), 2, s(6)), Some(s(8)));
        assert_eq!(start_again_after(&AppError::Network("offline".into()), 9, s(20)), Some(s(15)), "15 s apart after the first few");
        assert_eq!(start_again_after(&server(429, None, Some(7)), 0, s(0)), Some(s(7)), "its own Retry-After");
        assert_eq!(start_again_after(&server(429, None, None), 5, s(55)), Some(s(5)), "never past the minute");
        assert_eq!(start_again_after(&server(429, None, None), 6, s(60)), None, "then it didn't start");
        // Not busy: said at once.
        for e in [server(403, Some("feature_not_in_plan"), None), server(402, Some("budget_exhausted"), None), server(503, Some("maintenance"), None), server(503, Some("provider_not_configured"), None), AppError::msg("x")] {
            assert_eq!(start_again_after(&e, 0, s(0)), None, "{e:?}");
        }
        assert_eq!(START_AGAIN_WITHIN, s(60));
        // Never at once: a Retry-After of 0, or the minute's last moment, still waits a second.
        assert_eq!(start_again_after(&server(429, None, Some(0)), 0, s(0)), Some(START_AGAIN_AT_LEAST));
        assert_eq!(start_again_after(&server(503, Some("provider_unavailable"), None), 7, Duration::from_millis(59_700)), Some(START_AGAIN_AT_LEAST));
        assert_eq!(START_AGAIN_AT_LEAST, s(1));
    }

    #[test]
    fn a_session_active_after_a_lost_answer_is_this_start_s_own_and_is_never_offered_to_end() {
        let active = |device: Option<&str>, practice: bool| crate::net::models::ActiveAssist { session_id: "as-1".into(), practice, device_id: device.map(String::from) };
        assert!(own_orphan(&active(Some("d1"), false), Some("d1"), false, true), "the ask before timed out on the network");
        assert!(!own_orphan(&active(Some("d1"), false), Some("d1"), false, false), "no lost answer: a session already running");
        assert!(!own_orphan(&active(Some("d2"), false), Some("d1"), false, true), "another device's");
        assert!(!own_orphan(&active(Some("d1"), true), Some("d1"), false, true), "a practice is not this call's start");
        assert!(!own_orphan(&active(None, false), None, false, true), "a device unknown is never taken for this one");
    }

    /// A start's asks, scripted: each answer in turn, what was ended and how long each wait was.
    async fn asks(answers: Vec<AppResult<Result<&'static str, crate::net::models::ActiveAssist>>>, waited: Waited, this_device: Option<&str>) -> (Asked<&'static str>, usize, Vec<String>, Vec<Duration>) {
        let answers = std::sync::Mutex::new(std::collections::VecDeque::from(answers));
        let (asked, ended, waits) = (std::sync::Mutex::new(0), std::sync::Mutex::new(Vec::new()), std::sync::Mutex::new(Vec::new()));
        let waited = std::sync::Mutex::new(Some(waited));
        let out = ask_until_answered(
            || {
                *asked.lock().unwrap() += 1;
                let answer = answers.lock().unwrap().pop_front();
                Box::pin(async move { answer })
            },
            |id| {
                ended.lock().unwrap().push(id);
                Box::pin(async {})
            },
            |pause| {
                waits.lock().unwrap().push(pause);
                let next = waited.lock().unwrap().take().unwrap_or(Waited::Again);
                Box::pin(async move { next })
            },
            this_device,
            false,
            Instant::now(),
        )
        .await;
        (out, asked.into_inner().unwrap(), ended.into_inner().unwrap(), waits.into_inner().unwrap())
    }

    #[tokio::test]
    async fn a_lost_answer_s_own_session_is_ended_and_the_start_asks_again_once() {
        let active = |device: &str| crate::net::models::ActiveAssist { session_id: "as-lost".into(), practice: false, device_id: Some(device.into()) };
        let lost = || AppError::Network("the connection timed out".into());
        // The ask's answer is lost on the network; the next meets this computer's own session the server made for it:
        // that one is ended, quietly, and the start asks again and starts.
        let (out, asked, ended, waits) = asks(vec![Err(lost()), Ok(Err(active("dev-1"))), Ok(Ok("started"))], Waited::Again, Some("dev-1")).await;
        assert!(matches!(out, Asked::Answer(Ok(Ok("started")))));
        assert_eq!((asked, ended, waits), (3, vec!["as-lost".to_string()], vec![crate::stt::one_stream::CAPACITY_WAITS[0]]));
        // Another device's session after the lost answer: the person is asked ("End it and start this one"), nothing ended.
        let (out, asked, ended, _) = asks(vec![Err(lost()), Ok(Err(active("dev-2")))], Waited::Again, Some("dev-1")).await;
        assert!(matches!(out, Asked::Answer(Ok(Err(ref a))) if a.session_id == "as-lost"));
        assert_eq!((asked, ended.len()), (2, 0));
        // This computer's session with no lost answer before it: one already running, offered to end, never ended here.
        let (out, asked, ended, waits) = asks(vec![Ok(Err(active("dev-1")))], Waited::Again, Some("dev-1")).await;
        assert!(matches!(out, Asked::Answer(Ok(Err(_)))));
        assert_eq!((asked, ended.len(), waits.len()), (1, 0, 0));
        // An own session ended once: the ask after it meets it again only as one to offer (no loop of ends).
        let (out, asked, ended, _) = asks(vec![Err(lost()), Ok(Err(active("dev-1"))), Ok(Err(active("dev-1")))], Waited::Again, Some("dev-1")).await;
        assert!(matches!(out, Asked::Answer(Ok(Err(_)))));
        assert_eq!((asked, ended.len()), (3, 1));
        // Stopped, or the call gone, while it waits: no more asks.
        let (out, asked, _, _) = asks(vec![Err(lost()), Ok(Ok("started"))], Waited::Stopped, Some("dev-1")).await;
        assert!(matches!(out, Asked::Stopped) && asked == 1);
        let (out, asked, _, _) = asks(vec![Err(lost()), Ok(Ok("started"))], Waited::CallGone, Some("dev-1")).await;
        assert!(matches!(out, Asked::CallGone) && asked == 1);
        // Stopped while an ask is on its way: nothing more.
        let (out, asked, _, _) = asks(vec![], Waited::Again, Some("dev-1")).await;
        assert!(matches!(out, Asked::Stopped) && asked == 1);
        // Refused for good: the answer as it came, at once.
        let (out, asked, _, waits) = asks(vec![Err(AppError::msg("no"))], Waited::Again, Some("dev-1")).await;
        assert!(matches!(out, Asked::Answer(Err(_))) && asked == 1 && waits.is_empty());
    }

    #[tokio::test]
    async fn stop_ends_a_start_s_wait_at_once_and_it_starts_nothing() {
        static ONE: OneAtATime = OneAtATime::new();
        // Not stopped: the wait runs out and the start goes on.
        let held = ONE.begin().unwrap();
        assert!(held.wait(Duration::from_millis(20)).await);
        drop(held);
        // Stopped while it waits a minute: it ends at once, not wanted any more.
        let held = ONE.begin().unwrap();
        let waited = Instant::now();
        let stop = async {
            tokio::time::sleep(Duration::from_millis(30)).await;
            assert!(ONE.cancel(), "a start was under way");
        };
        let (still_wanted, ()) = tokio::join!(held.wait(Duration::from_secs(60)), stop);
        assert!(!still_wanted);
        assert!(waited.elapsed() < Duration::from_secs(5), "at once, not after the minute");
        assert!(held.cancelled() && !held.wait(Duration::from_secs(60)).await, "and stays stopped");
        drop(held);
        // A stop with nothing under way changes nothing for the next start.
        assert!(!ONE.cancel());
        let next = ONE.begin().unwrap();
        assert!(!next.cancelled() && next.wait(Duration::from_millis(5)).await);
    }

    #[test]
    fn stop_end_and_live_assist_off_stop_a_start_under_way_quietly() {
        let live = include_str!("live.rs");
        let body = |head: &str| {
            let at = live.find(head).unwrap_or_else(|| panic!("{head}"));
            &live[at..at + live[at..].find("\n}\n").unwrap()]
        };
        let start = body("async fn start_as(app: &AppHandle");
        assert!(start.contains("if !held.wait(pause).await {\n                    return Waited::Stopped;") && !start.contains("tokio::time::sleep("), "the wait races the stop");
        assert!(start.contains("|| Box::pin(ask_unless_stopped(held, api_ref, request_ref))"), "and so does each ask on its way");
        assert!(body("async fn ask_unless_stopped(").contains("starting.unless_cancelled(&mut ask).await"));
        assert!(start.contains("if call_over_ref(running_now.as_deref()) { Waited::CallGone } else { Waited::Again }"), "a call's start stops with its recording");
        assert!(start.contains("|| gone_meanwhile(beside.as_deref(), running);") && gone_meanwhile(Some("its recording"), None), "also when nothing records after it");
        assert!(start.contains("Asked::Stopped | Asked::CallGone => {\n            undo(app, &attempt, if matches!(asked, Asked::Stopped) { cancelled_by(&state) } else { Why::Gone }).await;\n            card_starting.hide(app);\n            return Err(if matches!(asked, Asked::Stopped) { start_stopped() } else { offer_gone() });"));
        assert!(body("pub async fn end(app: &AppHandle)").contains("STARTS.cancel();"), "End and the menus' Stop");
        assert!(body("pub fn stop_unless_enabled(").contains("STARTS.cancel();"), "Live Assist turned off");
        assert!(quiet_for_automatic(&start_stopped()), "nothing to say");
        assert_eq!(start_stopped().code(), Some(START_STOPPED));
    }

    #[test]
    fn the_stream_is_wanted_after_the_card_s_started_so_starting_stays_on_the_card() {
        // `started` sets the card afresh: what the stream says as it is wanted ("Starting…" in its busy minute, or that it
        // can't hear the call) must come after it, or the card would never say it.
        let live = include_str!("live.rs");
        let start = &live[live.find("async fn start_as(app: &AppHandle").unwrap()..];
        let start = &start[..start.find("\n}\n").unwrap()];
        let at_start = start.find("card::at_start(&started").unwrap();
        let want = start.find("state.stream.want(app, if practice { crate::stt::one_stream::Feature::Practice } else { crate::stt::one_stream::Feature::Assist });").unwrap();
        assert!(at_start < want);
        assert_eq!(start.matches("state.stream.want(").count(), 1);
    }

    #[test]
    fn a_card_built_in_a_start_s_busy_minute_reads_that_it_is_starting() {
        let snap = starting_snapshot();
        assert_eq!(snap.messages, vec![card::starting_message()]);
        let live = include_str!("live.rs");
        let show = &live[live.find("    fn show(&mut self, app: &AppHandle) {").unwrap()..];
        let show = &show[..show.find("\n    }\n").unwrap()];
        assert!(show.contains("emit(app, &card::starting_message());") && show.contains("reveal_card(app);"), "the card comes, saying it starts");
        let start = &live[live.find("async fn start_as(app: &AppHandle").unwrap()..];
        assert!(start.contains("if by == By::Person && !signed_out() {\n                card_starting.show(app);"), "only for a start the person asked for, while they are here");
    }

    #[test]
    fn starting_makes_way_for_another_session_s_question_and_otherwise_goes_with_its_window() {
        let live = include_str!("live.rs");
        let body = |head: &str| {
            let at = live.find(head).unwrap_or_else(|| panic!("{head}"));
            &live[at..at + live[at..].find("\n    }\n").unwrap()]
        };
        // No session follows: the card's window goes as a session's end takes it.
        assert!(body("    fn hide(&mut self, app: &AppHandle) {").contains("crate::lifecycle::hide(app, WINDOW, \"assist\");"));
        // Another session is active: nothing ended, no window hidden; its question comes on the same card.
        let make_way = body("    fn make_way(&mut self) {");
        assert!(!make_way.contains("emit(") && !make_way.contains("lifecycle::hide"));
        let start = &live[live.find("async fn start_as(app: &AppHandle").unwrap()..];
        let start = &start[..start.find("\n}\n").unwrap()];
        assert!(start.contains("Ok(Err(_)) => card_starting.make_way(),\n        Err(_) => card_starting.hide(app),"));
        // Stopped as the answer came: the question never comes back after the card's Stop.
        let stopped = start.find("if !matches!(first, Ok(Ok(_))) && (starting.cancelled() || signed_out()) {").expect("checked");
        assert!(stopped < start.find("card_starting.make_way()").unwrap() && stopped < start.find("*state.assist.pending() = Some(attempt);\n            show_window(app);").unwrap());
        // And the pill and the captions' buttons stop saying "Starting…" with the question.
        assert!(start.contains("emit(app, &message);\n            // The pill's and the captions' buttons stop saying \"Starting…\" at once.\n            drop(starting);\n            crate::actions::emit_status(app);"));
    }

    #[test]
    fn a_session_whose_call_ended_while_the_server_answered_never_runs() {
        assert!(!gone_meanwhile(Some("r1"), Some("r1")));
        assert!(gone_meanwhile(Some("r1"), None), "the call ended");
        assert!(gone_meanwhile(Some("r1"), Some("r2")), "another call took its place");
        assert!(!gone_meanwhile(None, None), "a practice names no call");
    }

    #[test]
    fn one_help_me_now_waits_for_the_connection_the_rest_go_once_ready() {
        assert_eq!(help_while_connecting("help_now", false, false), (true, true), "the first waits in the outbox");
        assert_eq!(help_while_connecting("help_now", false, true), (false, true), "a second is not queued again");
        assert_eq!(help_while_connecting("regenerate", false, true), (true, true), "other buttons as before");
        assert_eq!(help_while_connecting("help_now", true, false), (true, false), "ready: every one goes");
        assert_eq!(help_while_connecting("help_now", true, true), (true, false));
    }

    #[test]
    fn the_pill_s_more_menu_shows_the_card_again_while_its_session_runs_with_the_card_hidden() {
        // PILL-06: each floating window opens from the pill.
        assert!(card_offered(true, false));
        assert!(!card_offered(true, true), "already on the screen");
        assert!(!card_offered(false, false), "no session runs");
        let commands = include_str!("../commands.rs");
        assert!(commands.contains("assist_card_hidden: info.is_some() && crate::assist::live::card_offered(state.assist.session_id().is_some(), crate::lifecycle::on_screen(app, crate::privacy::ASSIST)),"));
        let live = include_str!("live.rs");
        let show = &live[live.find("pub fn show_card(").unwrap()..];
        let show = &show[..show.find("\n}\n").unwrap()];
        assert!(show.contains("assist.session_id().is_some()") && show.contains("show_window(app);"), "only a running session's card: {show}");
        assert!(include_str!("../lib.rs").contains("commands::assist_card_show,"), "registered");
    }

    #[test]
    fn the_card_s_close_button_takes_it_off_the_screen_at_once_and_showing_it_brings_it_back() {
        // Its × only let the window go after the lifecycle's grace: the card stayed drawn, and took clicks, for 30 s.
        let live = include_str!("live.rs");
        let body = |at: &str| {
            let from = &live[live.find(at).unwrap_or_else(|| panic!("{at}"))..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        let hide = body("pub fn hide_card(");
        assert!(hide.contains("crate::lifecycle::emit(app, WINDOW, VISIBILITY, false);"), "{hide}");
        assert!(hide.contains("crate::overlay::make_click_through(app, WINDOW);"), "its clicks go through at once: {hide}");
        assert!(body("fn show_window(").contains("crate::lifecycle::emit(app, WINDOW, VISIBILITY, true);"));
        // Every way the card comes on tells the page: a card hidden with its × draws again for the next session or offer.
        assert_eq!(live.matches(concat!("crate::lifecycle::", "show(")).count(), 1, "only in show_window");
        assert!(live.matches("show_window(").count() >= 5);
        let page = include_str!("../../../src/v2/assist/AssistApp.tsx");
        assert!(page.contains("listen<boolean>(\"assist:visibility\""), "the page hears it");
    }

    fn frame(message: ClientMessage) -> serde_json::Value {
        serde_json::from_str(&message.frame(1)).unwrap()
    }

    #[test]
    fn go_deeper_goes_only_to_a_relay_that_lists_it() {
        assert_eq!(frame(send_message("deeper", true).unwrap()), json!({"type": "deeper", "seq": 1}));
        let listed = vec!["shorter".to_string(), "detailed".into(), "deeper".into()];
        assert!(rewrite_listed("deeper", Some(&listed)));
        assert!(!rewrite_listed("deeper", Some(&listed[..2])), "a plan or a practice without it");
        assert!(!rewrite_listed("deeper", None), "a relay before 1.9.0-t");
        assert!(rewrite_listed("shorter", None), "the other buttons as before");
        // Free's Go deeper on card v2 (V23-21): the same `deeper` rewrite, unlisted, and the relay answers with the plan's
        // line; nothing else goes unlisted, and a relay or card that doesn't say the plan's line never gets it.
        assert!(send_message("go_deeper", true).is_none(), "one Go deeper message, the rewrite");
        assert!(may_send("deeper", Some(&listed[..2]), true));
        assert!(may_send("deeper", Some(&listed), false), "Pro and Business, as before");
        assert!(!may_send("deeper", Some(&listed[..2]), false), "a practice, an older relay, or the classic card");
        assert!(may_send("shorter", None, false));
        let live = include_str!("live.rs");
        assert!(live.contains("may_send(kind, r.rewrites.as_deref(), r.card_v2 && r.plan_without_deeper)"));
        assert!(live.contains("r.plan_without_deeper = ready.plan_without_deeper();"));
    }

    #[test]
    fn card_v2_starts_natural_and_sets_the_old_card_s_choices_back_once() {
        let kept = Remembered { hint_level: Some("outline".into()), thinking: Some("more".into()), answer_language: None };
        assert_eq!(card_style(kept.clone(), false, false), (kept.clone(), false), "the old card: as it was");
        let (once, reset) = card_style(kept.clone(), true, false);
        assert_eq!((once.hint_level.as_deref(), once.thinking.as_deref(), reset), (Some("natural"), None, true), "once, on update");
        let chosen = Remembered { hint_level: Some("keywords".into()), thinking: None, answer_language: None };
        assert_eq!(card_style(chosen.clone(), true, true), (chosen, false), "a style picked on the new card is kept");
        let (fresh, _) = card_style(Remembered::default(), true, true);
        assert_eq!(fresh.hint_level.as_deref(), Some("natural"), "nothing remembered: Natural");
        assert!(crate::ui_flags::KNOWN.contains(&"ca_card_v2"));
    }

    #[test]
    fn the_card_s_buttons_become_the_relay_s_messages() {
        assert_eq!(frame(send_message("help_now", true).unwrap()), json!({"type": "help_now", "seq": 1}));
        for kind in ["regenerate", "shorter", "formal", "detailed", "humanize", "cancel"] {
            assert_eq!(frame(send_message(kind, true).unwrap()), json!({"type": kind, "seq": 1}), "the latest suggestion");
        }
        assert_eq!(frame(send_message("translate", false).unwrap())["language"], "urdu", "Explain in Urdu is Urdu, whatever the prep or the app speaks");
        // Card v2's Explain the question in Roman Urdu or Arabic.
        assert_eq!(frame(send_message("translate_roman_urdu", false).unwrap())["language"], "roman_urdu");
        assert_eq!(frame(send_message("translate_arabic", false).unwrap())["language"], "arabic");
        assert!(send_message("token_refresh", true).is_none(), "only the card's buttons");
        // A relay before 1.9.0-s refuses the frame: never sent to it.
        assert!(send_message("detailed", false).is_none() && send_message("humanize", false).is_none());
        assert!(send_message("regenerate", false).is_some());
        assert_eq!(feedback_action("used"), Some("used"));
        assert_eq!(feedback_action("dismissed"), Some("dismissed"));
        assert_eq!(feedback_action("detailed"), Some("detailed"));
        assert_eq!(feedback_action("humanized"), Some("humanized"));
        assert_eq!(feedback_action("deleted"), None);
    }

    #[test]
    fn practice_asks_its_first_question_once_and_starts_only_when_it_can_hear() {
        // V23-08: after the relay's first `ready` the practice asks for question 1; a resumed connection never again.
        assert!(practice_asks_first(true, false, false));
        assert!(!practice_asks_first(true, true, false), "a reconnect never asks again");
        assert!(!practice_asks_first(false, false, false), "a call's session never asks");
        assert!(!practice_asks_first(true, false, true), "a relay that takes the beginner practice waits for the card's level");
        // Next question is the card's practice_next, in a live session too (the relay answers not_practice there).
        assert_eq!(frame(send_message("practice_next", false).unwrap()), json!({"type": "practice_next", "seq": 1}));
        // It hears the microphone alone: never during a recording, never without the microphone.
        assert_eq!(practice_refusal(true, true, false), Some(PRACTICE_DURING_RECORDING));
        assert_eq!(practice_refusal(true, false, true), Some(PRACTICE_NO_MICROPHONE));
        assert_eq!(practice_refusal(true, false, false), None);
        assert_eq!(practice_refusal(false, true, true), None, "a call's session has its own checks");
        // Both refusals are said in Urdu too.
        let ur: serde_json::Value = serde_json::from_str(include_str!("../../../src/i18n/ur.json")).unwrap();
        for line in [PRACTICE_DURING_RECORDING, PRACTICE_NO_MICROPHONE] {
            assert!(ur[line].as_str().is_some_and(|u| !u.is_empty()), "{line}");
        }
        // The relay's ready asks the first question in the same lock that marks it asked.
        let live = include_str!("live.rs");
        let ready = &live[live.find("if practice_asks_first(r.practice, r.practice_begun, r.practice_kinds) {").unwrap()..];
        assert!(ready[..200].contains("r.practice_begun = true;\n                        r.handle.send(ClientMessage::PracticeNext);"));
        // A recording that started while the server answered: checked again right before the microphone is asked for.
        let start = &live[live.find("async fn start_as(").unwrap()..];
        let start = &start[..start.find("\n}\n").unwrap()];
        let check = start.find("if practice && state.capture.info().is_some() {\n        end_practice(app);").expect("checked again");
        assert!(check < start.find("state.stream.want(app, if practice").unwrap());
        assert!(start.find("state.assist.begin(Running {").unwrap() < check, "registered first: a recording's start meanwhile finds it");
    }

    #[test]
    fn show_on_my_phone_goes_only_to_a_relay_that_takes_it_and_is_said_again_when_lost_or_changed() {
        use super::super::Phone;
        let features = |list: &[&str]| list.iter().map(|f| f.to_string()).collect::<Vec<_>>();
        assert!(takes_companion(Some(&features(&["me_speaking", "companion"]))));
        assert!(!takes_companion(Some(&features(&["prep"]))));
        assert!(!takes_companion(None), "an older relay");
        let offer = |on, allow| Some(ClientMessage::CompanionOffer { on, allow_companion_actions: allow });
        // Pressed on the card: the offer with the setting, kept; turned off, the phone's view closes.
        let mut phone = Phone { takes: true, on: false };
        assert_eq!(phone_offer(&mut phone, true, true, true), offer(true, true));
        assert!(phone.on);
        assert_eq!(phone_offer(&mut phone, false, false, true), offer(false, false));
        assert!(!phone.on);
        // Never to a relay that doesn't take it (nothing is kept either).
        let mut older = Phone::default();
        assert_eq!(phone_offer(&mut older, true, true, true), None);
        assert_eq!(older, Phone::default());
        // Let my phone press Help me now changed: said again only while offered.
        assert_eq!(phone_offer_again(Phone { takes: true, on: true }, false, true), offer(true, false));
        assert_eq!(phone_offer_again(Phone { takes: true, on: false }, false, true), None);
        assert_eq!(phone_offer_again(Phone { takes: false, on: true }, false, true), None);
        // A relay that restarted (`resumed: false`) lost it; one that resumed keeps it.
        let offered = Phone { takes: true, on: true };
        assert_eq!(phone_offer_on_ready(offered, false, true, true), offer(true, true));
        assert_eq!(phone_offer_on_ready(offered, true, true, true), None);
        assert_eq!(phone_offer_on_ready(Phone { takes: true, on: false }, false, true, true), None, "the first ready of a session: nothing offered yet");
        // The ready reads the relay's features, the setting and the flag before it takes the session's lock.
        let live = include_str!("live.rs");
        let ready = &live[live.find("let takes_phone = takes_companion(ready.features.as_deref());").unwrap()..];
        let locked = ready.find("state.assist.with(id, |r| {").unwrap();
        assert!(ready.find("let phone_actions = state.settings().assist_phone_actions;").unwrap() < locked);
        assert!(ready.find("let phone_flag = crate::ui_flags::cached(&state).is_on(PHONE_FLAG);").unwrap() < locked);
        assert!(ready.contains("if let Some(offer) = phone_offer_on_ready(r.phone, ready.resumed, phone_actions, phone_flag) {"));
        assert_eq!(PHONE_FLAG, "ca_phone_view");
        assert!(crate::ui_flags::KNOWN.contains(&PHONE_FLAG));
        let commands = include_str!("../commands.rs");
        assert!(commands.contains("if before.assist_phone_actions != updated.assist_phone_actions {\n        crate::assist::live::phone_actions_changed(&app, updated.assist_phone_actions);"));
        assert!(crate::settings::Settings::default().assist_phone_actions, "on by default");
    }

    #[test]
    fn show_on_my_phone_s_kill_switch_stops_the_phone_once_and_offers_nothing_after_it() {
        use super::super::Phone;
        let offer = |on, allow| Some(ClientMessage::CompanionOffer { on, allow_companion_actions: allow });
        // The flag off: no new offer from the card, but its stop always goes (a phone shown before is never stuck).
        let mut phone = Phone { takes: true, on: false };
        assert_eq!(phone_offer(&mut phone, true, true, false), None);
        assert!(!phone.on, "nothing kept for later");
        let mut showing = Phone { takes: true, on: true };
        assert_eq!(phone_offer(&mut showing, false, true, false), offer(false, true));
        assert!(!showing.on);
        // Turned off mid-call: the phone's view closes once.
        let mut showing = Phone { takes: true, on: true };
        assert_eq!(phone_flag_off(&mut showing), offer(false, false));
        assert_eq!(showing, Phone { takes: true, on: false });
        assert_eq!(phone_flag_off(&mut showing), None, "once");
        assert_eq!(phone_flag_off(&mut Phone { takes: true, on: false }), None, "nothing shown, nothing sent");
        // A relay whose latest ready dropped `companion`: the offer is cleared, nothing is sent to it.
        let mut dropped = Phone { takes: false, on: true };
        assert_eq!(phone_flag_off(&mut dropped), None);
        assert_eq!(dropped, Phone { takes: false, on: false });
        assert_eq!(phone_offer_on_ready(Phone { takes: true, ..dropped }, false, true, true), None, "and not offered again when it takes it back");
        // After it: a relay restart and a change of the setting offer nothing again.
        assert_eq!(phone_offer_on_ready(showing, false, true, false), None);
        assert_eq!(phone_offer_again(showing, false, false), None);
        // The flag alone stops them too, were the phone still marked on.
        let marked = Phone { takes: true, on: true };
        assert_eq!(phone_offer_on_ready(marked, false, true, false), None, "restart with the flag off");
        assert_eq!(phone_offer_again(marked, false, false), None, "setting changed with the flag off");
        // Wired: the flags' announce follows it, the card's command and the setting read the flag.
        let flags = include_str!("../ui_flags.rs");
        assert!(flags.contains("if change.turned_off(crate::assist::live::PHONE_FLAG) {\n            crate::assist::live::phone_flag_turned_off(app);"));
        let live = include_str!("live.rs");
        let body = |name: &str| {
            let from = &live[live.find(name).unwrap()..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        let follow = body("pub fn phone_flag_turned_off(app: &AppHandle)");
        assert!(follow.contains("if let Some(stop) = phone_flag_off(&mut r.phone) {"));
        // The card hears it too (its flags were read as it opened), kept for a card window drawn again; turned on
        // again, that is forgotten, so a card opened after it shows Show on my phone again.
        assert!(follow.contains("r.card.record(&off);") && follow.contains("emit(app, &off);"));
        assert!(body("pub fn phone_flag_turned_on(app: &AppHandle)").contains("r.card.forget(\"companion_off\")"));
        assert_eq!(card::companion_off_message(), serde_json::json!({"type": "companion_off"}));
        assert!(body("pub fn phone_view(app: &AppHandle, on: bool)").contains("phone_offer(&mut r.phone, on, allow, flag)"));
        assert!(body("pub fn phone_actions_changed(app: &AppHandle, allow: bool)").contains("phone_offer_again(r.phone, allow, flag)"));
    }

    #[test]
    fn the_beginner_practice_waits_for_its_level_and_goes_only_to_a_relay_that_takes_it() {
        // V23-23: a relay takes it when its ready lists both prep and practice_feedback.
        let features = |list: &[&str]| list.iter().map(|f| f.to_string()).collect::<Vec<_>>();
        assert!(takes_practice_kinds(Some(&features(&["me_speaking", "prep", "practice_feedback"]))));
        assert!(!takes_practice_kinds(Some(&features(&["prep"]))));
        assert!(!takes_practice_kinds(Some(&features(&["practice_feedback"]))));
        assert!(!takes_practice_kinds(None));
        // The level once chosen, and the feedback's language from the window's (en or ur).
        let base = Settings { mode: Some("fast".into()), ..Settings::default() };
        let chosen = practice_settings(&base, Some("real"), "ur");
        assert_eq!((chosen.practice_level.as_deref(), chosen.ui_language.as_deref(), chosen.mode.as_deref()), (Some("real"), Some("ur"), Some("fast")));
        let later = practice_settings(&chosen, None, "de");
        assert_eq!((later.practice_level.as_deref(), later.ui_language.as_deref()), (Some("real"), Some("en")), "kept; any other window language reads English");
        // Explain in Urdu reads the hint's language line: on in practice, the prep's own language kept.
        assert_eq!(chosen.language_help.as_deref(), Some("urdu"));
        let off = Settings { language_help: Some("off".into()), ..Settings::default() };
        assert_eq!(practice_settings(&off, None, "en").language_help.as_deref(), Some("urdu"));
        let roman = Settings { language_help: Some("roman_urdu".into()), ..Settings::default() };
        assert_eq!(practice_settings(&roman, None, "en").language_help.as_deref(), Some("roman_urdu"));
        assert_eq!(PRACTICE_LEVELS, ["gentle", "real", "tough"]);
        // They go with every settings send from then on: a card change keeps them, as the relay's view does.
        let changed = settings_update(&chosen, &CardSettings { muted_seconds: Some(60), ..CardSettings::default() }, true);
        assert_eq!((changed.practice_level.as_deref(), changed.ui_language.as_deref()), (Some("real"), Some("ur")));
        assert_eq!(for_relay(&chosen, false, false).practice_level.as_deref(), Some("real"));
        assert_eq!(serde_json::to_value(first_context(None, "fast", &Remembered::default()).settings).unwrap().get("practice_level"), None, "never before the relay says it takes it");
        // The card's practice actions.
        assert_eq!(frame(practice_message("answered", Some("pq-1".into())).unwrap()), json!({"type": "practice_answered", "question_id": "pq-1", "seq": 1}));
        assert_eq!(frame(practice_message("answered", None).unwrap()), json!({"type": "practice_answered", "seq": 1}), "the latest question");
        assert_eq!(frame(practice_message("retry", Some("pq-1".into())).unwrap()), json!({"type": "practice_retry", "seq": 1}), "Try again: the same question, no model call");
        assert_eq!(frame(practice_message("in_english", Some("pq-1".into())).unwrap()), json!({"type": "practice_in_english", "question_id": "pq-1", "seq": 1}));
        assert!(practice_message("score", None).is_none());
        // The card's begin sends the settings with the level, then the first question, once.
        let live = include_str!("live.rs");
        let practice = &live[live.find("pub fn practice(app: &AppHandle").unwrap()..];
        let practice = &practice[..practice.find("\n}\n").unwrap()];
        assert!(practice.contains("if !r.practice || !r.practice_kinds {\n                return Err(cannot());"), "only in a practice whose relay takes it");
        let level = practice.find("practice_settings(&r.settings, level.as_deref(), &window_language)").unwrap();
        assert!(level < practice.find("r.handle.send(ClientMessage::PracticeNext);").unwrap());
        assert!(practice.contains("if !r.practice_begun {"));
    }

    #[test]
    fn practice_these_again_asks_only_its_questions_and_ends_after_them() {
        use super::super::protocol::PreparedAnswer as PrepQuestion;
        let q = |q: &str, answer: &str, kind: &str| PrepQuestion { q: q.into(), answer: answer.into(), kind: kind.into() };
        let long = "x".repeat(400);
        let chosen = practice_questions(vec![q("  Why this company? ", "Because…", "prepared"), q("   ", "nothing", "likely"), q(&long, &long.repeat(5), "")]);
        assert_eq!(chosen.len(), 2, "an empty question is left out");
        assert_eq!(chosen[0], q("Why this company?", "Because…", "prepared"));
        assert_eq!((chosen[1].q.chars().count(), chosen[1].answer.chars().count(), chosen[1].kind.as_str()), (300, 1_500, "likely"));
        assert_eq!(practice_questions((0..30).map(|i| q(&format!("Q{i}"), "", "likely")).collect()).len(), 20, "the relay takes 20");
        assert!(practice_finished_here(Some(2), 2));
        assert!(!practice_finished_here(Some(2), 1));
        // Only chosen questions count: a follow-up between the two (or a Try again) is not one of them, and the card's
        // "Question n of m" counts the chosen ones.
        let asked = |prepared: bool, follow_up: bool, attempt: u32| super::super::protocol::PracticeQuestion { prepared, follow_up, attempt, index: 9, total: 8, ..Default::default() };
        let mut count = 0;
        let mut seen = Vec::new();
        for question in [asked(true, false, 1), asked(false, true, 1), asked(true, false, 2), asked(true, false, 1)] {
            if counts_as_chosen(&question) {
                count += 1;
            }
            seen.push((practice_numbers(Some(2), count, (question.index, question.total)), practice_finished_here(Some(2), count)));
        }
        assert_eq!(seen, [((1, 2), false), ((1, 2), false), ((1, 2), false), ((2, 2), true)], "Next ends the practice only after the second chosen one");
        assert!(!counts_as_chosen(&asked(false, false, 1)), "a question the relay wrote");
        // The read-aloud voice holds the microphone a minute at most: the cap lets go only its own hold.
        assert_eq!(PRACTICE_VOICE_MAX, Duration::from_secs(60));
        assert!(voice_cap_releases(4, 4));
        assert!(!voice_cap_releases(5, 4), "a later hold or release came");
        let live = include_str!("live.rs");
        let voice = &live[live.find("pub fn practice_voice(app: &AppHandle").unwrap()..];
        let voice = &voice[..voice.find("\n}\n").unwrap()];
        assert!(voice.contains("tokio::time::sleep(PRACTICE_VOICE_MAX).await;"));
        assert!(voice.contains("if voice_cap_releases(VOICE_HOLDS.load(Ordering::SeqCst), mine) {"));
        assert_eq!(practice_numbers(None, 3, (4, 8)), (4, 8), "the relay's own practice keeps its numbers");
        let on_event = &live[live.find("ServerMessage::PracticeQuestion(question) => {").unwrap()..];
        assert!(on_event.contains("if counts_as_chosen(question) {"));
        assert!(live.contains("let (index, total) = practice_numbers(limit, count, (question.index, question.total));"));
        assert!(!practice_finished_here(None, 40), "the relay's own practice ends with its practice_done");
        // The questions go as context_update.prep once the relay takes it, before the first question.
        let ready = &live[live.find("let practice_kinds = takes_practice_kinds(ready.features.as_deref());").unwrap()..];
        let prep = ready.find("if let Some(prepared) = prepared_on_ready(ready.features.as_deref(), &mut r.prepared) {").unwrap();
        assert!(prep < ready.find("if practice_asks_first(").unwrap());
        // In place of the prepared list, with the preparation kept; without one, the questions alone.
        let pack = super::super::protocol::PrepContext { pack: "## Your preparation".into(), questions: vec![q("Q1", "A1", "intro"), q("Q2", "A2", "likely")], ..Default::default() };
        let with = |pack: &super::super::protocol::PrepContext| Some(ContextUpdate { prep: Some(pack.clone()), ..ContextUpdate::default() });
        let got = practice_prepared(with(&pack), Some(vec![q("Q2", "A2", "likely")]), None).unwrap().prep.unwrap();
        assert_eq!((got.pack.as_str(), got.questions.len(), got.questions[0].q.as_str()), ("## Your preparation", 1, "Q2"));
        assert_eq!(practice_prepared(None, Some(vec![q("Q2", "", "likely")]), None).unwrap().prep.unwrap().questions.len(), 1);
        assert!(practice_prepared(None, None, Some("Q2")).is_none(), "an ordinary practice sends Get ready's, if any");
        // Practice this: from that question on, the ones before it after the rest; a place past the list changes nothing.
        let three = super::super::protocol::PrepContext { questions: vec![q("Q1", "A1", "intro"), q("Q2", "A2", "likely"), q("Q3", "A3", "likely")], ..Default::default() };
        let order = |first| practice_prepared(with(&three), None, first).unwrap().prep.unwrap().questions.iter().map(|q| q.q.clone()).collect::<Vec<_>>();
        assert_eq!(order(Some("Q2")), ["Q2", "Q3", "Q1"]);
        assert_eq!(order(Some("Q7")), ["Q1", "Q2", "Q3"], "a question without a prepared answer isn't in the list");
        assert_eq!(order(None), ["Q1", "Q2", "Q3"]);
        // A client meeting's practice rehearses Get ready's opening first; an interview has none.
        let client = prepared("existing_client", "ready", json!({"opening": " Hi everyone, a quick update. "}));
        assert_eq!(rehearsed_opening(Some(&client)).as_deref(), Some("Hi everyone, a quick update."));
        assert_eq!(rehearsed_opening(Some(&prepared("interview", "ready", json!({"opening": "Hi"})))), None);
        assert_eq!(rehearsed_opening(Some(&prepared("existing_client", "ready", json!({})))), None);
        assert_eq!(rehearsed_opening(Some(&prepared("existing_client", "building", json!({"opening": "Hi"})))), None);
        assert_eq!(rehearsed_opening(None), None);
        // Only a practice asked to rehearse it, or to ask its chosen questions; Practice this's question by its words
        // (the page counts the questions that have words, the prepared list those with an answer too).
        let start = &live[live.find("async fn start_as(").unwrap()..];
        assert!(start.contains("let chosen = from.questions.clone().filter(|_| practice).map(practice_questions).filter(|q| !q.is_empty());"));
        assert!(start.contains("from.question.and_then(|n| prepared_question_at(prep.as_ref(), n))"));
        assert!(start.contains("opening: if practice && from.opening { rehearsed_opening(prep.as_ref()) } else { None },"));
        // Next question after the last one ends the practice here.
        let send = &live[live.find("pub fn send(app: &AppHandle").unwrap()..];
        assert!(send[..send.find("\n}\n").unwrap()].contains("practice_finished_here(r.practice_limit, r.practice_count)"));
    }

    #[test]
    fn only_an_error_that_answers_next_question_lets_the_card_ask_again() {
        use super::super::protocol::RelayError;
        let error = |code: &str, in_reply_to: Option<u64>, suggestion: Option<&str>| RelayError {
            code: code.into(),
            message: String::new(),
            retry: true,
            suggestion_id: suggestion.map(str::to_string),
            in_reply_to,
            fatal: false,
        };
        // A question already on its way.
        assert!(answers_practice_next(&error("practice_busy", Some(3), None), None));
        // The error naming practice_next's seq; another message's never.
        assert!(answers_practice_next(&error("rate_limited", Some(7), None), Some(7)));
        assert!(!answers_practice_next(&error("rate_limited", Some(6), None), Some(7)), "a turn's error");
        // The relay couldn't write the question (its error names nothing) while one is awaited.
        assert!(answers_practice_next(&error("provider_unavailable", None, None), Some(7)));
        // A suggestion's error, or anything while no question is awaited: Next stays as it is.
        assert!(!answers_practice_next(&error("provider_timeout", None, Some("s2")), Some(7)));
        assert!(!answers_practice_next(&error("provider_unavailable", None, None), None));
        assert!(!answers_practice_next(&error("rate_limited", Some(7), None), None));
    }

    #[test]
    fn the_prep_is_the_first_context_and_the_card_s_changes_are_settings() {
        let prep = Prep { id: "p1".into(), meeting_type: "interview".into(), title: "Backend role".into(), counterpart: "Sara".into(), hint_level: "full".into(), language_help: "urdu".into(), ..Prep::default() }.completed();
        let first = serde_json::to_value(first_context(Some(&prep), "balanced", &Remembered::default())).unwrap();
        assert_eq!(first["brief"], json!({"meeting_type": "interview", "title": "Backend role", "counterpart": "Sara"}));
        assert_eq!(first["settings"], json!({"mode": "balanced", "hint_level": "full", "language_help": "urdu", "assist": "on", "thinking": "less"}));
        assert!(first.get("documents").is_none(), "no documents: none sent");
        let mut with_docs = prep.clone();
        with_docs.documents = vec![
            crate::net::models::PrepDocument { file_id: "f1".into(), name: "CV.pdf".into(), tokens: Some(2140), text: Some("Payments engineer, 6 years.".into()) },
            crate::net::models::PrepDocument { file_id: "f2".into(), name: "Scan.png".into(), tokens: None, text: None },
        ];
        let sent = serde_json::to_value(first_context(Some(&with_docs), "balanced", &Remembered::default())).unwrap();
        assert_eq!(sent["documents"], json!([{"id": "f1", "title": "CV.pdf", "text": "Payments engineer, 6 years."}]), "the extracted text goes to the relay (1.9.0-m)");
        assert!(serde_json::to_value(&with_docs).unwrap()["documents"][0].get("text").is_none(), "and never to a window");
        assert!(!format!("{:?}", with_docs.documents[0]).contains("Payments"), "nor to a log");
        let bare = serde_json::to_value(first_context(None, "fast", &Remembered::default())).unwrap();
        assert_eq!(bare, json!({"settings": {"mode": "fast", "hint_level": "outline", "language_help": "off", "assist": "on", "thinking": "less"}}), "Start now without a prep: every field");
        // `context_update` replaces (1.9.0-n): a change sends the whole settings, never a delta.
        let current = first_context(Some(&prep), "balanced", &Remembered::default()).settings.unwrap();
        let muted = settings_update(&current, &CardSettings { muted_seconds: Some(60), ..CardSettings::default() }, true);
        assert_eq!(serde_json::to_value(muted).unwrap(), json!({"mode": "balanced", "hint_level": "full", "language_help": "urdu", "assist": "paused", "thinking": "less"}));
        let level = settings_update(&current, &CardSettings { hint_level: Some("keywords".into()), mode: Some("fast".into()), ..CardSettings::default() }, false);
        assert_eq!(serde_json::to_value(level).unwrap(), json!({"mode": "fast", "hint_level": "keywords", "language_help": "urdu", "assist": "on", "thinking": "less"}));
    }

    #[test]
    fn the_style_and_thinking_level_last_chosen_on_the_card_start_the_next_call() {
        let prep = Prep { id: "p1".into(), meeting_type: "boss".into(), hint_level: "full".into(), ..Prep::default() }.completed();
        let mut kept = crate::settings::Settings { assist_hint_level: Some("natural".into()), assist_thinking: Some("more".into()), ..crate::settings::Settings::default() };
        let remembered = Remembered::of(&kept, None);
        assert_eq!(serde_json::to_value(first_context(Some(&prep), "balanced", &remembered)).unwrap()["settings"], json!({"mode": "balanced", "hint_level": "full", "language_help": "off", "assist": "on", "thinking": "more"}), "the prep's own style wins; the thinking level is the card's");
        assert_eq!(serde_json::to_value(first_context(None, "fast", &remembered)).unwrap()["settings"]["hint_level"], "natural", "Start now: the card's");
        let no_style = Prep { hint_level: String::new(), ..prep.clone() };
        assert_eq!(serde_json::to_value(first_context(Some(&no_style), "fast", &remembered)).unwrap()["settings"]["hint_level"], "natural", "a prep without a style: the card's");
        kept.assist_hint_level = Some("poetic".into());
        kept.assist_thinking = Some("max".into());
        assert_eq!(Remembered::of(&kept, None), Remembered::default(), "a value this app doesn't know is not sent");
        // Switched during the call: from the next answer, with no new session.
        let current = first_context(Some(&prep), "balanced", &Remembered::default()).settings.unwrap();
        let switched = settings_update(&current, &CardSettings { thinking: Some("medium".into()), hint_level: Some("natural".into()), ..CardSettings::default() }, false);
        assert_eq!((switched.thinking.as_deref(), switched.hint_level.as_deref(), switched.mode.as_deref()), (Some("medium"), Some("natural"), Some("balanced")));
        let set = include_str!("live.rs");
        let set = &set[set.find("pub fn set(app: &AppHandle").unwrap()..];
        assert!(set[..set.find("\n}\n").unwrap()].contains("s.assist_thinking.clone_from(&change.thinking)"), "kept for the next call");
    }

    #[test]
    fn card_v2_asks_a_relay_that_announces_it_to_mark_key_words_in_every_settings_send() {
        let mine = first_context(None, "balanced", &Remembered { hint_level: Some("natural".into()), thinking: None, answer_language: None }).settings.unwrap();
        assert_eq!(mine.key_words, None, "before the relay's ready: never asked");
        // Its ready says key_words: the settings go whole again, marked: the first context the relay acts on.
        let after = settings_after_ready(&mine, (false, false), (true, true)).expect("sent again");
        assert_eq!(serde_json::to_value(&after).unwrap()["key_words"], "marked");
        // A style change and a mute (settings_update, then for_relay as set() sends them) carry it too.
        let style = settings_update(&mine, &CardSettings { hint_level: Some("keywords".into()), ..CardSettings::default() }, false);
        assert_eq!(serde_json::to_value(for_relay(&style, true, true)).unwrap()["key_words"], "marked");
        let muted = settings_update(&mine, &CardSettings { muted_seconds: Some(60), ..CardSettings::default() }, true);
        let sent = serde_json::to_value(for_relay(&muted, true, true)).unwrap();
        assert_eq!((sent["assist"].as_str(), sent["key_words"].as_str()), (Some("paused"), Some("marked")));
        // Never to a relay that didn't announce it, nor without card v2 (the old card would show the marks).
        assert!(serde_json::to_value(for_relay(&style, true, false)).unwrap().get("key_words").is_none());
        assert_eq!(settings_after_ready(&for_relay(&mine, true, false), (true, false), (true, false)), None, "nothing new: nothing sent");
        let live = include_str!("live.rs");
        let on_event = &live[live.find("fn on_event(").unwrap()..];
        assert!(on_event.contains("let marked = r.card_v2 && ready.key_words == Some(true);"));
    }

    #[test]
    fn a_relay_without_the_answer_controls_never_gets_them() {
        let chosen = Settings { mode: Some("balanced".into()), hint_level: Some("natural".into()), language_help: Some("off".into()), assist: Some("on".into()), thinking: Some("more".into()), key_words: None, practice_level: None, ui_language: None, answer_language: None, app_features: None };
        assert_eq!(serde_json::to_value(for_relay(&chosen, false, false)).unwrap(), json!({"mode": "balanced", "hint_level": "full", "language_help": "off", "assist": "on", "app_features": ["upgrade_hint"]}), "natural as full, no thinking");
        assert_eq!(for_relay(&chosen, true, false), Settings { app_features: Some(vec!["upgrade_hint".into()]), ..chosen }, "a relay that takes them gets the choice as it is");
        let live = include_str!("live.rs");
        let start = &live[live.find("async fn start_as(app: &AppHandle").unwrap()..];
        assert!(start.contains("settings: Some(for_relay(&settings, false, false))"), "the first context goes before the relay's ready");
        let set = &live[live.find("pub fn set(app: &AppHandle").unwrap()..];
        assert!(set[..set.find("\n}\n").unwrap()].matches("for_relay(&settings, r.controls, r.marked)").count() == 2, "every change, and a mute's end");
        let on_event = &live[live.find("fn on_event(").unwrap()..];
        assert!(on_event.contains("let controls = ready.thinking.is_some();"), "ready.thinking is the sign");
    }

    #[test]
    fn every_settings_send_says_the_app_shows_the_upgrade_line() {
        // 1.10.1: with `app_features: ["upgrade_hint"]` a Go deeper the plan doesn't give starts nothing; the relay keeps
        // it for the session, and every send (the first, after `ready`, each change) carries it, a reconnect's too.
        for (controls, marked) in [(false, false), (true, false), (true, true)] {
            let sent = serde_json::to_value(for_relay(&Settings::default(), controls, marked)).unwrap();
            assert_eq!(sent["app_features"], json!(["upgrade_hint"]), "{controls} {marked}");
        }
        let live = include_str!("live.rs");
        let code = &live[..live.find("#[cfg(test)]").unwrap()];
        let sends: Vec<&str> = code.lines().filter(|l| l.contains("ClientMessage::ContextUpdate(") && l.contains("settings: Some(")).collect();
        assert_eq!(sends.len(), 5);
        assert!(sends.iter().all(|l| l.contains("settings: Some(for_relay(") || l.contains("settings: Some(now)")), "{sends:?}");
        assert!(code.contains("let now = for_relay(&r.settings, controls, marked);"));
    }

    #[test]
    fn a_call_s_session_puts_its_names_on_the_recording_s_captions_and_takes_them_off_at_its_end() {
        // V23-32: the start's `captions` once the session runs (a practice has none), each refresh's while it runs, and
        // every way a session ends gives the captions their own terms back.
        let live = include_str!("live.rs");
        let live = &live[..live.find("#[cfg(test)]").unwrap()];
        let named = live.find("state.live.terms.session_started(&started.session_id, request.recording_session_id.as_deref(), answer.captions.as_ref(), ask_names);").expect("at the start");
        assert!(live[..named].ends_with("if !practice {\n        ") && named < live.find("state.assist.begin(Running {").unwrap(), "before the session can end");
        assert!(live.contains("terms_app.state::<crate::AppState>().live.terms.session_refreshed(&terms_id, captions);"));
        let release = &live[live.find("fn release_stream(app: &AppHandle, id: &str) {").unwrap()..];
        assert!(release[..release.find("\n}\n").unwrap()].contains("state.live.terms.session_ended(id);"));
        assert_eq!(
            live.matches("release_stream(app, &taken.id);").count(),
            7,
            "the card's end, one as the next recording begins, one with its sign-in, an end by itself, a practice's, a practice out of Practice time or ended on the server, and one without its last turns"
        );
        assert_eq!(live.matches("release_stream(").count(), 9, "and a start whose person signed out in its last moment");
    }

    #[test]
    fn a_session_s_end_counts_for_new_captions_tokens_only_once_the_server_answered_it() {
        // A captions token asked for between the end here and the server's answer may still carry the names: the
        // answer, never the release, tells the terms (and an end not told at all, or a session taken over, never does).
        let live = include_str!("live.rs");
        let live = &live[..live.find("#[cfg(test)]").unwrap()];
        let release = &live[live.find("fn release_stream(app: &AppHandle, id: &str) {").unwrap()..];
        assert!(!release[..release.find("\n}\n").unwrap()].contains("end_answered"));
        for (end, answered) in [
            ("let ended = api.assist_end(&taken.id).await;", "end_answered(&app, &taken.id, &ended);"),
            ("let ended = match state.api()?.assist_end(&taken.id).await {", "end_answered(app, &taken.id, &ended);"),
            ("let ended = end_on_server(end, END_AGAIN_AFTER).await;", "end_answered(&app, &id, &ended);"),
        ] {
            let at = live.find(end).unwrap_or_else(|| panic!("{end}"));
            let after = live[at..].find(answered).unwrap_or_else(|| panic!("{answered}"));
            assert!(after < 400, "{answered} right after the server's answer");
        }
        assert_eq!(live.matches("end_answered(&app, ").count() + live.matches("end_answered(app, ").count(), 4, "a card's or the relay's end, one by itself, one as the next recording begins, one without its last turns");
        let ended = &live[live.find("fn end_answered(app: &AppHandle").unwrap()..];
        assert!(ended[..ended.find("\n}\n").unwrap()].contains("e.code() == Some(\"session_ended\")"), "already ended there counts");
        // A captions stream that begins before the session brought names asks it for them: a fresh session token.
        let ask = &live[live.find("fn names_asker(").unwrap()..];
        let ask = &ask[..ask.find("\n}\n").unwrap()];
        assert!(ask.contains("api.assist_token(&id).await") && ask.contains("on_captions(answer.captions.as_ref());"));
        assert!(live.contains("let ask_names = asks_for_names(&answer).then(|| names_asker(app, &answer.session.id, on_plan.clone(), on_captions.clone()));"));
    }

    #[test]
    fn only_a_session_beside_a_recording_on_the_relay_may_be_asked_for_its_names() {
        let answer = |captions: serde_json::Value, transport: &str| -> AssistStartAnswer {
            let mut answer = serde_json::json!({"session": {"id": "s1", "status": "live", "mode": "balanced"}, "transport": transport, "captions": captions});
            if transport == "http" {
                answer["http"] = serde_json::json!({"live_url": "https://ledger.example.com/api/assist/sessions/s1/live",
                    "ready": {"protocol": 1, "session_id": "s1", "mode": "balanced", "requested_mode": "balanced", "allowed_modes": ["balanced"],
                              "resumed": false, "practice": false, "limits": {"max_message_bytes": 2097152, "max_turn_chars": 4000, "messages_per_second": 10}}});
            }
            serde_json::from_value(answer).expect("an answer")
        };
        let beside = serde_json::json!({"keyterms": ["Mehran Foods"], "assemblyai": null});
        assert!(asks_for_names(&answer(beside.clone(), "relay")), "a recording beside it, no AssemblyAI names yet");
        assert!(!asks_for_names(&answer(serde_json::Value::Null, "relay")), "no recording beside it: it can never bring names");
        assert!(!asks_for_names(&answer(beside, "http")), "HTTP mode: a token's http block is the connection's own");
    }

    fn utc(text: &str) -> DateTime<Utc> {
        DateTime::parse_from_rfc3339(text).unwrap().with_timezone(&Utc)
    }

    fn armed(id: &str, title: &str, counterpart: &str, at: &str) -> Armed {
        let at = utc(at);
        let prep = Prep { id: id.into(), title: title.into(), counterpart: counterpart.into(), ..Prep::default() }.completed();
        Armed::from_prep(&prep, at, arm_at(at), at + chrono::Duration::minutes(10))
    }

    fn call<'a>(at: &str, source_app: &'a str, caller: Option<&'a str>) -> CallStart<'a> {
        CallStart { mode: crate::audio::RecordingMode::Call, started_at: utc(at), source_app, caller }
    }

    #[test]
    fn a_deleted_armed_prep_is_never_offered_and_its_timer_stops() {
        let registry = crate::assist::Registry::default();
        registry.armed().push(armed("p-deleted", "Interview on Zoom", "", "2026-12-01T10:00:00Z"));
        arming().lock().unwrap().insert("p-deleted".into(), 41);
        arming().lock().unwrap().insert("p-other".into(), 42);
        let zoom = call("2026-12-01T10:01:00Z", "zoom", None);
        assert_eq!(decide(&registry.armed(), &zoom, true), Arming::Offer("p-deleted".into()));
        forget_prep(&registry, "p-deleted");
        assert_eq!(decide(&registry.armed(), &zoom, true), Arming::Nothing, "no Start for a deleted prep");
        assert!(registry.armed().is_empty());
        assert_eq!(arming().lock().unwrap().get("p-deleted"), None, "its timer adds nothing when it fires");
        assert_eq!(arming().lock().unwrap().get("p-other"), Some(&42), "another prep's timer runs on");
        // Only after the server's OK; and a timer whose arm was on its way checks again before it adds the prep.
        let live = include_str!("live.rs");
        let delete = &live[live.find("pub async fn prep_delete(").unwrap()..];
        let delete = &delete[..delete.find("\n}\n").unwrap()];
        assert!(delete.find(".assist_prep_delete(checked(id)?).await?;").unwrap() < delete.find("forget_prep(&state.assist, id);").unwrap());
        assert!(delete.contains("super::stop::refresh(app);"), "the menus stop saying it waits");
        let arm = &live[live.find("fn arm_later(app: &AppHandle, prep: Prep, at: DateTime<Utc>) {").unwrap()..];
        let arm = &arm[..arm.find("\n}\n").unwrap()];
        let pushed = arm.find("armed.push(entry);").unwrap();
        assert!(arm[arm.find(".assist_prep_arm(&prep_id).await").unwrap()..pushed].contains(".get(&prep_id) != Some(&generation)"));
    }

    #[test]
    fn a_scheduled_prep_is_armed_two_minutes_early_and_waits_until_its_time() {
        let at = utc("2026-12-01T10:00:00Z");
        assert_eq!(arm_at(at).to_rfc3339(), "2026-12-01T09:58:00+00:00");
        let entry = armed("p1", "Interview", "", "2026-12-01T10:00:00Z");
        assert!(entry.waits(at + chrono::Duration::minutes(9)));
        assert!(!entry.waits(at + chrono::Duration::minutes(11)), "then the server cancels it");
    }

    #[test]
    fn a_prep_is_only_ever_offered_for_a_call_that_starts_inside_its_window() {
        let zoom_with_imran = [armed("p1", "Interview on Zoom", "Imran Khan", "2026-12-01T10:00:00Z")];
        let call_at = |at| call(at, "zoom", Some("Imran Khan"));
        assert_eq!(decide(&zoom_with_imran, &call_at("2026-12-01T10:01:00Z"), false), Arming::Offer("p1".into()), "a match is offered, never started");
        // A call already running when the prep was armed, or after its time, is never offered.
        assert_eq!(decide(&zoom_with_imran, &call_at("2026-12-01T09:50:00Z"), true), Arming::Nothing);
        assert_eq!(decide(&zoom_with_imran, &call_at("2026-12-01T10:11:00Z"), true), Arming::Nothing);
        // A voice note is never a meeting.
        let note = CallStart { mode: crate::audio::RecordingMode::VoiceNote, ..call("2026-12-01T10:01:00Z", "voice_note", None) };
        assert_eq!(decide(&zoom_with_imran, &note, true), Arming::Nothing);
        // Another app or another person: still only a question.
        assert_eq!(decide(&zoom_with_imran, &call("2026-12-01T10:01:00Z", "google_meet", Some("Sana")), true), Arming::Offer("p1".into()));
        // The prep names a person and the caller is not known yet: it waits, then asks with what it knows.
        assert_eq!(decide(&zoom_with_imran, &call("2026-12-01T10:01:00Z", "zoom", None), false), Arming::Wait);
        assert_eq!(decide(&zoom_with_imran, &call("2026-12-01T10:01:00Z", "zoom", None), true), Arming::Offer("p1".into()));
        // A prep naming only the app: offered at once, there is no person to wait for.
        let app_only = [armed("p3", "Call on WhatsApp", "", "2026-12-01T10:00:00Z")];
        assert_eq!(decide(&app_only, &call("2026-12-01T10:00:30Z", "whatsapp_business", None), false), Arming::Offer("p3".into()));
    }

    #[test]
    fn matching_chooses_which_prep_is_offered() {
        // Two preps close together: the one whose person called is offered, whichever is nearer.
        let two = [armed("p1", "With Imran", "Dr Imran", "2026-12-01T10:00:00Z"), armed("p2", "With Sana", "Dr Sana", "2026-12-01T10:05:00Z")];
        assert_eq!(decide(&two, &call("2026-12-01T10:04:00Z", "zoom", Some("Dr Imran")), true), Arming::Offer("p1".into()));
        assert_eq!(decide(&two, &call("2026-12-01T10:04:00Z", "zoom", Some("Dr Sana")), true), Arming::Offer("p2".into()));
        // Nothing tells them apart: the nearer one.
        assert_eq!(decide(&two, &call("2026-12-01T10:04:00Z", "zoom", Some("Omar")), true), Arming::Offer("p2".into()));
        // The app ranks too.
        let apps = [armed("p1", "On Zoom", "", "2026-12-01T10:00:00Z"), armed("p2", "On Google Meet", "", "2026-12-01T10:05:00Z")];
        assert_eq!(decide(&apps, &call("2026-12-01T10:04:00Z", "zoom", None), false), Arming::Offer("p1".into()));
    }

    #[test]
    fn an_offer_starts_only_while_its_call_is_the_one_running() {
        assert!(offer_still_current(Some("rec-1"), Some("rec-1")));
        assert!(!offer_still_current(Some("rec-1"), Some("rec-2")), "another call runs now");
        assert!(!offer_still_current(Some("rec-1"), None), "the call ended");
        assert!(offer_still_current(None, None) && offer_still_current(None, Some("rec-2")), "Start now names no recording");
    }

    #[test]
    fn people_match_on_their_name_words_never_on_titles_or_a_shared_word() {
        assert!(!same_person("Dr Imran", "Dr Sana"), "a shared title is not a match");
        assert!(same_person("Dr Imran", "Imran"));
        assert!(!same_person("Imran Khan", "Khan Traders"), "two name words: the full name");
        assert!(same_person("Imran Khan", "Imran Khan (Acme)"));
        assert!(!same_person("Imran Khan", "Imran"), "half of a full name is not enough");
        assert!(same_person("Mian Sahib Tariq", "Tariq"), "honorifics are not name words");
        assert!(!same_person("Al", "Al"), "only words of 3 letters or more");
        assert!(!same_person("", "Imran"));
    }

    #[test]
    fn apps_and_people_are_read_from_the_prep_s_words() {
        let prep = |title: &str| Prep { id: "p".into(), title: title.into(), ..Prep::default() };
        assert_eq!(named_app(&prep("Interview on Google Meet")), Some("google_meet"));
        assert_eq!(named_app(&prep("Teams sync")), Some("microsoft_teams"));
        assert_eq!(named_app(&prep("Zoom or Teams")), None, "two apps: none for sure");
        assert_eq!(named_app(&prep("Zoomed-out review")), None, "a word, not a part of one");
        let offer = offer_message(&armed("p1", "Weekly sync", "", "2026-12-01T10:00:00Z"), Some("Sara"), "rec-7");
        assert_eq!(offer, json!({"type": "offer", "prep_id": "p1", "title": "Weekly sync", "caller": "Sara", "question": crate::words::old_name_now("Start Live Assist for Weekly sync?"), "client_ref": "rec-7"}));
        assert_eq!(offer_message(&armed("p1", " ", "", "2026-12-01T10:00:00Z"), None, "rec-7")["question"], crate::words::old_name_now("Start Live Assist for this call?"));
        // The prep's title as written: only the line's own name follows ca_names.
        assert_eq!(offer_message(&armed("p1", "Call Assistant demo", "", "2026-12-01T10:00:00Z"), None, "rec-7")["question"], crate::words::old_name_now("Start Live Assist for Call Assistant demo?"));
        assert!(!format!("{:?}", armed("p1", "SECRET title", "SECRET person", "2026-12-01T10:00:00Z")).contains("SECRET"));
    }

    #[test]
    fn the_end_stops_only_the_recording_the_session_started() {
        assert_eq!(at_end(Some("rec-1"), Some("rec-1"), false), AtEnd { stop_recording: true, captions_off: false }, "started by Live Assist");
        assert_eq!(at_end(None, Some("rec-0"), true), AtEnd { stop_recording: false, captions_off: false }, "the person's recording, captions on before: all goes on");
        assert_eq!(at_end(None, Some("rec-0"), false), AtEnd { stop_recording: false, captions_off: true }, "the person's recording goes on; captions go back off");
        assert!(!at_end(Some("rec-1"), Some("rec-2"), true).stop_recording, "a later recording is not the session's");
        assert_eq!(at_end(Some("rec-1"), None, false), AtEnd { stop_recording: false, captions_off: false }, "nothing runs");
        // A practice ended by a recording's start leaves that recording and its captions alone.
        let practice = super::super::Taken { id: "s".into(), rows: Vec::new(), recording: Some("rec-3".into()), started_recording: None, captions_were_on: false, practice: true };
        assert_eq!(at_end_of(&practice, Some("rec-3")), AtEnd { stop_recording: false, captions_off: false });
        let call = super::super::Taken { practice: false, ..practice };
        assert_eq!(at_end_of(&call, Some("rec-3")), AtEnd { stop_recording: false, captions_off: true });
    }

    #[test]
    fn a_start_answered_session_active_then_keep_running_leaves_no_recording() {
        // This start began rec-1 with its captions; the server said another session is active.
        let attempt = carried(None, &Attempt { started_recording: Some("rec-1".into()), captions_turned_on: true }, Some("rec-1"));
        assert_eq!(undo_for(&attempt, Some("rec-1")), Undo::Discard, "Keep running: the recording it started is discarded");
        // A start beside the person's own recording only turned captions on: they go off, the recording goes on.
        let beside = Attempt { started_recording: None, captions_turned_on: true };
        assert_eq!(undo_for(&beside, Some("rec-0")), Undo::CaptionsOff);
        assert_eq!(undo_for(&Attempt::default(), Some("rec-0")), Undo::Nothing, "it turned nothing on");
        assert_eq!(undo_for(&attempt, Some("rec-9")), Undo::Nothing, "another recording runs now");
        assert_eq!(undo_for(&attempt, None), Undo::Nothing, "it already stopped");
        // The discard itself names the recording it means, so one that took its place before it ran is left alone.
        assert!(crate::actions::discards(Some("rec-1"), Some("rec-1")));
        assert!(!crate::actions::discards(Some("rec-1"), Some("rec-2")), "the person's new recording stays");
        assert!(!crate::actions::discards(Some("rec-1"), None));
        assert!(crate::actions::discards(None, Some("rec-2")), "the pill's Discard: whatever runs");
    }

    #[test]
    fn what_a_quit_is_saving_goes_only_when_the_person_declined_the_start() {
        let attempt = Attempt { started_recording: Some("rec-1".into()), captions_turned_on: true };
        // The quit has let go of it; also when the person has begun another one beside its files.
        for running in [None, Some("rec-2")] {
            let by_quit = |why| undo_of(&attempt, running, true, why);
            assert_eq!(by_quit(Why::Declined), Undo::Discard, "Stop, End, Keep running");
            assert_eq!(by_quit(Why::Failed), Undo::StaysStopped, "refused or no connection: nobody declined it, and nothing records again");
            assert_eq!(by_quit(Why::Gone), Undo::Nothing, "it was gone only because of the quit");
            // The person stopped it to keep it, and answers the card after that.
            for why in [Why::Declined, Why::Failed, Why::Gone] {
                assert_eq!(undo_of(&attempt, running, false, why), Undo::Nothing, "{why:?}");
            }
        }
        // It runs: as ever, whatever the reason.
        for why in [Why::Declined, Why::Failed, Why::Gone] {
            assert_eq!(undo_of(&attempt, Some("rec-1"), false, why), Undo::Discard, "{why:?}");
            let beside = Attempt { started_recording: None, captions_turned_on: true };
            assert_eq!(undo_of(&beside, Some("rec-0"), false, why), Undo::CaptionsOff, "{why:?}");
            assert_eq!(undo_of(&beside, None, false, why), Undo::Nothing, "{why:?}");
        }
        // Each end of a start says its reason.
        let code = include_str!("live.rs").split("\n#[cfg(test)]\nmod ").next().unwrap();
        for (says, times) in [("undo(app, &attempt, Why::Declined).await;", 1), ("Why::Failed).await;", 3), ("undo(app, &attempt, cancelled_by(&state)).await;", 1),
            ("{ cancelled_by(&state) } else { Why::Gone }).await;", 2), ("running_now.as_deref()), Why::Gone).await;", 1), ("undo(app, &", 8)] {
            assert_eq!(code.matches(says).count(), times, "{says}");
        }
        assert!(code.contains("    undo_of(attempt, running.as_deref(), by_quit, why)\n}") && code.contains(".by_quit_alone(started));"));
        assert!(code.contains("if super::enabled(&crate::ui_flags::cached(state)) { Why::Declined } else { Why::Failed }"));
    }

    #[test]
    fn end_it_and_start_this_one_owns_the_recording_so_the_end_stops_it() {
        let first = Attempt { started_recording: Some("rec-1".into()), captions_turned_on: true };
        // The retry starts nothing new: the recording runs already.
        let owned = carried(Some(&first), &Attempt::default(), Some("rec-1"));
        assert_eq!(owned, first, "the new session owns what the first attempt started");
        // Then assist_end: the recording stops; nothing is left running.
        assert_eq!(at_end(owned.started_recording.as_deref(), Some("rec-1"), !owned.captions_turned_on), AtEnd { stop_recording: true, captions_off: false });
        // A retry whose recording is gone carries nothing from it.
        assert_eq!(carried(Some(&first), &Attempt::default(), Some("rec-2")).started_recording, None);
        // The retry failing too undoes all of it.
        assert_eq!(undo_for(&owned, Some("rec-1")), Undo::Discard);
    }

    #[test]
    fn a_running_session_ends_when_live_assist_turns_off() {
        let on = crate::ui_flags::UiFlags::read(Some(&json!({"live_assist": true})), false);
        let off = crate::ui_flags::UiFlags::read(Some(&json!({"live_assist": false})), false);
        assert!(ends_with_flags(&off, true));
        assert!(!ends_with_flags(&on, true), "still on: it runs");
        assert!(!ends_with_flags(&off, false), "nothing runs");
    }

    #[test]
    fn documents_stay_within_the_relay_s_limits() {
        use crate::net::models::PrepDocument;
        let doc = |id: &str, text: &str, tokens: Option<u64>| PrepDocument { file_id: id.into(), name: format!("{id}.pdf"), tokens, text: Some(text.into()) };
        let many: Vec<PrepDocument> = (0..25).map(|i| doc(&format!("f{i}"), "short text", Some(3))).collect();
        assert_eq!(documents_within_limits(&many).len(), MAX_DOCUMENTS);
        let long = "a".repeat(MAX_DOCUMENT_CHARS + 10);
        let kept = documents_within_limits(&[doc("big", &long, Some(50_000))]);
        assert_eq!(kept[0].text.chars().count(), MAX_DOCUMENT_CHARS, "cut to the relay's size, counted by its share of the tokens");
        assert!(documents_within_limits(&[doc("big", &long, None)]).is_empty(), "about 100,000 tokens without a count: too many");
        let heavy = [doc("a", "x", Some(40_000)), doc("b", "y", Some(30_000)), doc("c", "z", Some(15_000))];
        let ids: Vec<String> = documents_within_limits(&heavy).into_iter().map(|d| d.id).collect();
        assert_eq!(ids, ["a", "c"], "about 60,000 tokens in all: one that would pass it is left out");
        let words = [doc("u", "ب".repeat(8).as_str(), None)];
        assert_eq!(documents_within_limits(&words)[0].text.chars().count(), 8, "never cut inside a character");
        assert!(documents_within_limits(&[PrepDocument { text: Some("  ".into()), ..doc("e", "", None) }]).is_empty(), "no text: nothing to send");
    }

    #[test]
    fn an_active_session_is_offered_to_be_ended_and_this_one_started() {
        let active = crate::net::models::ActiveAssist { session_id: "01JCOLD".into(), practice: false, device_id: Some("dev-1".into()) };
        let again = Again::default();
        let here = active_message(&active, Some("dev-1"), &again);
        assert_eq!(here, json!({"type": "session_active", "session_id": "01JCOLD", "practice": false, "here": true, "text": crate::words::old_name_now("Live Assist is already running for you on this computer."), "action": "End it and start this one",
            "again": {"prep_id": null, "client_ref": null, "mode": "", "practice": false}}));
        assert_eq!(active_message(&active, Some("dev-2"), &again)["text"], crate::words::old_name_now("Live Assist is already running for you on another device."));
        let practice = crate::net::models::ActiveAssist { practice: true, ..active };
        assert_eq!(active_message(&practice, None, &again)["text"], crate::words::old_name_now("A Live Assist practice is already running for you on another device."));
    }

    #[test]
    fn a_refused_start_keeps_its_code_and_says_what_to_start_again() {
        // A Practice left running refused a real call's Start now for up to 20 min: the Prep screen got plain text (no
        // code, so no "End it and start this one"), and the card had nothing to start again for a start made elsewhere.
        let active = crate::net::models::ActiveAssist { session_id: "01JPRAC".into(), practice: true, device_id: Some("dev-1".into()) };
        let again = Again { prep_id: Some("p1".into()), client_ref: Some("rec-1".into()), mode: "fast".into(), practice: false };
        let message = active_message(&active, Some("dev-1"), &again);
        assert_eq!(message["again"], json!({"prep_id": "p1", "client_ref": "rec-1", "mode": "fast", "practice": false}));
        let refused = AppError::coded("session_active", message);
        assert_eq!(refused.to_string(), crate::words::old_name_now("A Live Assist practice is already running for you on this computer."), "what a plain caller shows");
        let sent = serde_json::to_value(&refused).unwrap();
        assert_eq!(sent["code"], "session_active");
        assert_eq!(sent["message"], crate::words::old_name_now("A Live Assist practice is already running for you on this computer."));
        assert_eq!(sent["session_id"], "01JPRAC");
        assert_eq!(sent["practice"], true);
        assert_eq!(sent["again"]["prep_id"], "p1");
        let live = include_str!("live.rs");
        let start = &live[live.find("async fn start_as(app: &AppHandle").unwrap()..];
        let start = &start[..start.find("\n}\n").unwrap()];
        assert!(start.contains("return Err(AppError::coded(\"session_active\", message));"), "{start}");
    }

    #[test]
    fn a_practice_refused_its_speech_token_says_so_first_and_only_that_practice_stops() {
        // API 2.0.0-ax: the refused token names its practice (stt/shared.rs OpenFailed); that one is taken, as a finished
        // practice is (`practice_done`), so a session started meanwhile goes on.
        let live = include_str!("live.rs");
        let stop = &live[live.find("pub fn stop_practice(").unwrap()..];
        let stop = &stop[..stop.find("\n}\n").unwrap()];
        assert!(stop.starts_with("pub fn stop_practice(app: &AppHandle, stop: crate::stt::shared::PracticeStop, id: &str) {"), "{stop}");
        assert!(stop.contains("let Some(taken) = state.assist.take_session(id) else { return };") && !stop.contains("take_practice()"), "{stop}");
        let done = &live[live.find("async fn practice_done(").unwrap()..];
        assert!(done[..done.find("\n}\n").unwrap()].contains("let Some(taken) = state.assist.take_session(id) else { return };"));
        // Out of Practice time: the card says so at once (the microphone is off), and only then are its last turns and
        // its end sent; never "Listening…" while the server is told.
        let said = stop.find("emit(app, &card::ended_message(stop.reason(), None));").expect("the card's line");
        for after in ["send_last_turns(&app, &taken).await;", "api.assist_end(&taken.id).await"] {
            assert!(said < stop.find(after).unwrap_or_else(|| panic!("{after}")), "{after} after the card's line");
        }
        assert!(stop.find("tauri::async_runtime::spawn(").unwrap() > said, "the line is not on the task that waits for the server");
        // Parked (the server ended it): nothing more is sent for it.
        assert!(stop.contains("if stop != crate::stt::shared::PracticeStop::Budget {\n        return;\n    }"), "{stop}");
        let shared = include_str!("../stt/shared.rs");
        assert!(shared.contains("crate::assist::live::stop_practice(self, stop, &practice);"));
        assert!(shared.contains(".map_err(|error| OpenFailed { error, practice: practice.clone() })?;"), "the refusal carries its practice");
    }

    #[test]
    fn a_practice_ends_when_its_card_closes_and_a_call_s_session_when_its_recording_stops() {
        // Which session closing a card or a recording's end takes: tests/assist_client.rs
        // closing_a_practice_s_card_takes_the_practice_once_and_leaves_a_call_s_session.
        let live = include_str!("live.rs");
        let hide = &live[live.find("pub fn hide_card(").unwrap()..];
        assert!(hide[..hide.find("\n}\n").unwrap()].contains("end_practice(app);"));
        let ends = &live[live.find("pub fn end_practice(").unwrap()..];
        let ends = &ends[..ends.find("\n}\n").unwrap()];
        assert!(ends.contains("if let Some(taken) = state.assist.take_practice() {\n        // Its microphone stops now, before a recording that ends it opens its own.\n        state.stream.end_practice(app);"), "{ends}");
        let actions = include_str!("../actions.rs");
        let body = |name: &str| {
            let at = &actions[actions.find(name).unwrap_or_else(|| panic!("{name}"))..];
            at[..at.find("\n}\n").unwrap()].to_string()
        };
        // Every way a recording ends ends its call's session too (the pill's Stop and Discard, a writer that stopped).
        for (name, by_name) in [("pub async fn stop_recording(", "running.as_deref()"), ("pub async fn cancel_recording(", "running.as_deref()"), ("async fn end_after_problem(", "Some(info.client_ref.as_str())")] {
            assert!(body(name).contains(&format!("crate::assist::live::end_with_recording(app, {by_name});")), "{name}");
        }
        // Stop and delete: nothing more of the deleted call goes anywhere.
        assert!(body("pub async fn stop_and_delete(").contains("crate::assist::live::end_without_last_turns(app, running.as_deref());"));
        // A start while this computer's own session runs gets the same offer, and its End it ends that one here.
        let start = &live[live.find("pub async fn start(app: &AppHandle").unwrap()..];
        let start = &start[..start.find("let api = Arc::new(state.api()?);").unwrap()];
        assert!(start.contains("return Err(AppError::coded(\"session_active\", message));"), "{start}");
        let replacing = &live[live.find("pub async fn start_replacing(").unwrap()..];
        assert!(replacing[..replacing.find("\n}\n").unwrap()].contains("if state.assist.session_id().as_deref() == Some(active_id) {\n        end(app).await?;"));
    }

    #[test]
    fn time_used_up_says_captions_go_on_only_while_a_recording_runs() {
        // The server's own text ("… Captions keep working.") is never shown: the app's sentence, with its code kept.
        let used_up = || AppError::Server { status: 402, message: "This month's Live Assist time is used up. Captions keep working.".into(), code: Some("budget_exhausted".into()), retry_after_secs: None };
        let off = refusal_without_recording(used_up(), false);
        assert_eq!(off.to_string(), crate::words::old_name_now("This month's Live Assist time is used up."));
        assert_eq!(off.code(), Some("budget_exhausted"), "the Live Assist buttons still know it is the month's time");
        let on_a_call = refusal_without_recording(used_up(), true);
        assert_eq!(on_a_call.to_string(), crate::words::old_name_now("This month's Live Assist time is used up. Captions go on."), "without ca_names, the old name");
        assert!(matches!(on_a_call, AppError::Server { status: 402, .. }), "Help on every call still knows the month is used");
        assert_eq!(crate::error::assist_code_text("budget_exhausted", true).as_deref(), Some(USED_UP_CAPTIONS_GO_ON), "the same sentence as every budget_exhausted");
        assert_eq!(refusal_without_recording(AppError::msg("other"), false).to_string(), "other");
        // Said in the window's language: the core's lines in both names (ca_names on and off), with their Urdu.
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../../src/i18n/ur.json")).unwrap();
        for line in [USED_UP, USED_UP_CAPTIONS_GO_ON, STARTING].into_iter().flat_map(|l| [l.to_string(), crate::assist::stop::named(l, false)]) {
            assert!(crate::words::known().contains(&line), "in src/i18n/coreWords.json: {line}");
            assert!(catalogue.get(&line).is_some_and(|ur| !ur.chars().any(|c| c.is_ascii_alphabetic())), "Urdu, no Latin word: {line}");
        }
        let old = crate::assist::stop::named(USED_UP, false);
        let ur = crate::words::accept("ur", [USED_UP.to_string(), old.clone()].into_iter().map(|l| (l.clone(), catalogue[&l].clone())).collect());
        assert_eq!(crate::words::tr_in(&ur, &old), "اس مہینے کا لائیو اسسٹ کا وقت ختم ہو گیا ہے۔");
        assert_eq!(crate::words::tr_in(&ur, USED_UP), "اس مہینے کا کال اسسٹنٹ کا وقت ختم ہو گیا ہے۔", "with ca_names");
    }

    #[tokio::test]
    async fn the_server_is_told_a_session_ended_once_more_when_it_could_not_be_at_first() {
        use std::sync::atomic::AtomicU32;
        let calls = Arc::new(AtomicU32::new(0));
        let answers = |fail: u32| {
            let calls = calls.clone();
            move || {
                let n = calls.fetch_add(1, Ordering::SeqCst);
                async move { if n < fail { Err(AppError::NotPaired) } else { Ok(()) } }
            }
        };
        let wait = Duration::from_millis(1);
        assert!(end_on_server(answers(1), wait).await.is_ok());
        assert_eq!(calls.swap(0, Ordering::SeqCst), 2, "once more after a failure");
        assert!(end_on_server(answers(0), wait).await.is_ok());
        assert_eq!(calls.swap(0, Ordering::SeqCst), 1);
        assert!(end_on_server(answers(5), wait).await.is_err(), "then it is said, not tried for ever");
        assert_eq!(calls.swap(0, Ordering::SeqCst), 2);
        let ended = || {
            calls.fetch_add(1, Ordering::SeqCst);
            async { Err(AppError::Server { status: 409, message: "Ended".into(), code: Some("session_ended".into()), retry_after_secs: None }) }
        };
        assert!(end_on_server(ended, wait).await.is_ok(), "already ended: what was wanted");
        assert_eq!(calls.swap(0, Ordering::SeqCst), 1, "and never asked again");
        let live = include_str!("live.rs");
        let quiet = &live[live.find("fn end_taken_without_last_turns(").unwrap()..];
        let quiet = &quiet[..quiet.find("\n}\n").unwrap()];
        assert!(quiet.contains("end_on_server(") && !quiet.contains("let Ok(api) = state.api() else { return };"), "{quiet}");
    }

    #[tokio::test]
    async fn ending_the_active_session_then_starting_tries_the_start_once() {
        use std::sync::atomic::AtomicU32;
        let (ends, starts) = (Arc::new(AtomicU32::new(0)), Arc::new(AtomicU32::new(0)));
        let (e, s) = (ends.clone(), starts.clone());
        let started: AppResult<&str> = session::end_then_start("old", |id| async move {
            assert_eq!(id, "old");
            e.fetch_add(1, Ordering::SeqCst);
            Ok(())
        }, || async move {
            s.fetch_add(1, Ordering::SeqCst);
            Ok("new")
        })
        .await;
        assert_eq!(started.unwrap(), "new");
        assert_eq!((ends.load(Ordering::SeqCst), starts.load(Ordering::SeqCst)), (1, 1));
        // Already ended elsewhere: still started.
        let gone = AppError::Server { status: 409, message: "Ended".into(), code: Some("session_ended".into()), retry_after_secs: None };
        assert_eq!(session::end_then_start("old", |_| async move { Err(gone) }, || async { Ok(1) }).await.unwrap(), 1);
        // The end failed for another reason: nothing is started.
        let tried = Arc::new(AtomicU32::new(0));
        let t = tried.clone();
        let refused = AppError::Server { status: 403, message: "No".into(), code: Some("forbidden".into()), retry_after_secs: None };
        let result = session::end_then_start("old", |_| async move { Err(refused) }, || async move {
            t.fetch_add(1, Ordering::SeqCst);
            Ok(())
        })
        .await;
        assert!(result.is_err() && tried.load(Ordering::SeqCst) == 0);
        // A second 409 is the start's own error: tried once, never again.
        let again = AppError::Server { status: 409, message: "Active".into(), code: Some("session_active".into()), retry_after_secs: None };
        let tries = Arc::new(AtomicU32::new(0));
        let n = tries.clone();
        let second: AppResult<()> = session::end_then_start("old", |_| async { Ok(()) }, || async move {
            n.fetch_add(1, Ordering::SeqCst);
            Err(again)
        })
        .await;
        assert!(second.is_err());
        assert_eq!(tries.load(Ordering::SeqCst), 1);
    }

    #[test]
    fn only_the_server_s_ids_go_into_paths() {
        assert!(valid_id("01JB8Q3R0Z5V1K7M9N2P4S6T8W") && valid_id("s-1_a"));
        for bad in ["", "../config", "a/b", "a?b", &"x".repeat(65)] {
            assert!(!valid_id(bad), "{bad}");
        }
    }

    fn prepared(meeting_type: &str, status: &str, result: serde_json::Value) -> Prep {
        let build = crate::net::models::PrepBuild { status: status.into(), result: Some(result), pack: Some("## Your preparation\nThe job: field sales.".into()), ..Default::default() };
        Prep { id: "p1".into(), meeting_type: meeting_type.into(), my_name: " Ayesha ".into(), prep: Some(build), ..Prep::default() }.completed()
    }

    #[test]
    fn get_ready_s_pack_goes_first_as_your_preparation_with_me_s_name_and_what_the_client_asked_for() {
        let result = json!({
            "asked": ["Login, product list and the payment page by Friday"],
            "done": ["Login page", "Product list"],
            "not_done": [{"item": "Payment page", "status": "70%", "reason": "waiting for the bank's test keys", "date": ""}],
        });
        let mut prep = prepared("existing_client", "ready", result);
        prep.documents = vec![crate::net::models::PrepDocument { file_id: "f1".into(), name: "Scope.docx".into(), tokens: Some(40), text: Some("Scope v2".into()) }];
        let context = serde_json::to_value(first_context(Some(&prep), "balanced", &Remembered::default())).unwrap();
        assert_eq!(context["documents"][0], json!({"id": "prep", "title": "Your preparation", "text": "## Your preparation\nThe job: field sales."}), "for a relay without `prep`");
        assert_eq!(context["documents"][1]["title"], "Scope.docx");
        assert_eq!(context["brief"]["me_name"], "Ayesha");
        assert_eq!(context["brief"]["client_expects"], "Login, product list and the payment page by Friday");
        // The boxes fill the old fields an older relay reads.
        assert_eq!(context["brief"]["done"], "Login page\nProduct list");
        assert_eq!(context["brief"]["not_done"], "Payment page (70%, waiting for the bank's test keys)");
        assert!(context.get("prep").is_none(), "`prep` waits for a relay that lists it");
        // The person's own words win over what Get ready split.
        prep.done = "Login only".into();
        assert_eq!(first_context(Some(&prep), "balanced", &Remembered::default()).brief.unwrap().done, "Login only");
        // Before Get ready (or after it failed): nothing of it is sent.
        for status in ["none", "building", "failed"] {
            let waiting = prepared("interview", status, json!({"asked": ["x"]}));
            let context = serde_json::to_value(first_context(Some(&waiting), "balanced", &Remembered::default())).unwrap();
            assert!(context.get("documents").is_none() && context["brief"].get("client_expects").is_none(), "{status}");
            assert!(prepared_context(Some(&waiting)).is_none(), "{status}");
        }
    }

    #[test]
    fn a_relay_that_takes_prep_gets_it_within_its_limits_and_the_documents_without_the_pack() {
        let questions: Vec<serde_json::Value> = (0..25)
            .map(|n| json!({"q": format!("{n} {}", "q".repeat(400)), "answer": "a".repeat(2_000), "type": "intro", "why": "x", "own": false}))
            .chain([json!({"q": "", "answer": "no question"})])
            .collect();
        let mut prep = prepared("interview", "stale", json!({"questions": questions, "intro": " I'm Ayesha. ", "opening": ""}));
        prep.prep.as_mut().unwrap().pack = Some("p".repeat(30_000));
        prep.documents = vec![crate::net::models::PrepDocument { file_id: "f1".into(), name: "CV.pdf".into(), tokens: Some(40), text: Some("Sales, 2 years".into()) }];
        let context = prepared_context(Some(&prep)).unwrap();
        let sent = context.prep.as_ref().unwrap();
        assert_eq!(sent.pack.chars().count(), MAX_PACK_CHARS);
        assert_eq!(sent.questions.len(), MAX_PREPARED);
        assert!(sent.questions.iter().all(|q| q.q.chars().count() <= MAX_PREPARED_Q_CHARS && q.answer.chars().count() == MAX_PREPARED_ANSWER_CHARS && q.kind == "intro"));
        assert_eq!(sent.intro, "I'm Ayesha.");
        let documents = context.documents.as_ref().unwrap();
        assert_eq!(documents.iter().map(|d| d.title.as_str()).collect::<Vec<_>>(), ["CV.pdf"], "Your preparation is read from `prep` now");
        let wire = serde_json::to_value(ClientMessage::ContextUpdate(Box::new(context))).unwrap();
        assert_eq!(wire["prep"]["questions"][0]["type"], "intro");
        assert!(wire.get("brief").is_none() && wire.get("settings").is_none(), "only what changes");
        assert!(takes_prep(Some(&["go_deeper".to_string(), "prep".to_string()])));
        assert!(!takes_prep(Some(&["go_deeper".to_string()])) && !takes_prep(None));
        // A relay's `ready` gets it once, only when it lists `prep`; one that doesn't leaves it.
        let mut kept = prepared_context(Some(&prep)).map(Box::new);
        let older = ["go_deeper".to_string()];
        assert!(prepared_on_ready(Some(&older), &mut kept).is_none() && kept.is_some());
        assert!(prepared_on_ready(None, &mut kept).is_none() && kept.is_some());
        let takes = ["go_deeper".to_string(), "prep".to_string()];
        assert!(prepared_on_ready(Some(&takes), &mut kept).is_some_and(|c| c.prep.is_some()));
        assert!(prepared_on_ready(Some(&takes), &mut kept).is_none(), "once a session (a resumed `ready` sends nothing again)");
    }

    #[test]
    fn a_call_unheard_for_10_s_says_so_and_takes_it_back_once_the_other_side_is_heard() {
        let t0 = Instant::now();
        let at = |s: u64| t0 + Duration::from_secs(s);
        let mut watch = Watch::default();
        for s in 0..10 {
            assert_eq!(watch.look(at(s), true, false), Vec::<serde_json::Value>::new(), "{s} s listened: nothing yet");
        }
        assert_eq!(watch.look(at(10), true, false), [card::other_silent_message(true)], "10 s of a call with nothing from them");
        assert!(watch.look(at(11), true, false).is_empty(), "said once");
        assert_eq!(watch.look(at(12), true, true), [card::other_silent_message(false)], "heard: the line goes");
        assert!(watch.look(at(13), true, true).is_empty());
        // Heard from the start: never said, however long.
        let mut heard = Watch::default();
        assert!((0..30).all(|s| heard.look(at(s), true, true).is_empty()));
        // Paused, a practice or no call recording: not listening, so never said.
        let mut paused = Watch::default();
        assert!((0..30).all(|s| paused.look(at(s), false, false).is_empty()));
        // 5 s listened, paused for 10 s, then 5 s more: 10 s listened at 20 s.
        let mut resumed = Watch::default();
        let mut said = Vec::new();
        for s in 0..=20 {
            let listening = !(6..16).contains(&s);
            said.extend(resumed.look(at(s), listening, false).into_iter().map(|m| (s, m)));
        }
        assert_eq!(said, [(20, card::other_silent_message(true))]);
        // A look after a long sleep counts at most 2 s.
        let mut late = Watch::default();
        assert!(late.look(at(0), true, false).is_empty() && late.look(at(60), true, false).is_empty());
        // Said, then the recording or the card paused: the line goes meanwhile, and comes back as it listens again.
        let mut pausing = Watch::default();
        let mut said = Vec::new();
        for s in 0..=14 {
            let listening = !(12..14).contains(&s);
            said.extend(pausing.look(at(s), listening, false).into_iter().map(|m| (s, m)));
        }
        assert_eq!(said, [(10, card::other_silent_message(true)), (12, card::other_silent_message(false)), (14, card::other_silent_message(true))]);
        assert_eq!(other_silent_change(Duration::from_secs(9), true, false, false), None);
        assert_eq!(other_silent_change(NO_AUDIO_AFTER, true, false, false), Some(true));
        assert_eq!(other_silent_change(NO_AUDIO_AFTER, false, false, false), None, "never said while paused");
        assert_eq!(other_silent_change(Duration::ZERO, true, true, true), Some(false));
        assert_eq!(other_silent_change(Duration::from_secs(60), false, false, true), Some(false), "paused: hidden");
        assert_eq!(other_silent_change(Duration::from_secs(60), true, false, true), None);
    }

    #[test]
    fn the_card_s_lines_are_wired_to_a_call_that_records_unpaused_and_never_to_a_practice() {
        let live = include_str!("live.rs");
        let body = |head: &str| {
            let at = live.find(head).unwrap_or_else(|| panic!("{head}"));
            &live[at..at + live[at..].find("\n}\n").unwrap()]
        };
        let watch = body("fn watch(app: &AppHandle, id: &str) {");
        assert!(watch.contains("state.capture.info().is_some_and(|i| i.mode == crate::audio::RecordingMode::Call)"), "a call's recording, never a dictation or a practice's microphone");
        assert!(watch.contains("&& !state.capture.is_paused();"), "paused time is not listening");
        assert!(watch.contains("let listening = recording && !r.practice && !r.card.paused;"), "nor a practice, nor the card's own Pause");
        assert!(watch.contains("r.watch.headphones_due(!r.practice && r.turns.speech.suggests_headphones(), shown_before)"));
        assert!(!watch.contains("update_settings"), "headphones are saved as shown by the card once drawn, never by the core as it sends them");
        let start = body("async fn start_as(app: &AppHandle");
        assert!(start.contains("let notes = prep.as_ref().filter(|_| !practice).and_then(understood).and_then(card::notes_message);"), "never Your notes for a practice");
        let upkeep = body("fn spawn_upkeep(app: &AppHandle, id: String) {");
        assert!(upkeep.contains("flush_turns(&app, false).await;\n            watch(&app, &id);"), "each second");
    }

    #[test]
    fn your_notes_are_offered_after_5_s_offline_and_go_once_connected_again() {
        let t0 = Instant::now();
        let at = |ms: u64| t0 + Duration::from_millis(ms);
        let mut watch = Watch::default();
        assert!(watch.look(at(0), false, true).is_empty());
        watch.connection(Some(at(500)));
        assert!(watch.look(at(1_000), false, true).is_empty());
        // A second drop while down keeps the first moment.
        watch.connection(Some(at(3_000)));
        assert!(watch.look(at(5_000), false, true).is_empty(), "4.5 s down");
        assert_eq!(watch.look(at(5_500), false, true), [card::offline_message(true)], "5 s down: Your notes");
        assert!(watch.look(at(9_000), false, true).is_empty(), "said once");
        watch.connection(None);
        assert_eq!(watch.look(at(10_000), false, true), [card::offline_message(false)]);
        // A short drop is never said.
        watch.connection(Some(at(11_000)));
        assert!(watch.look(at(14_000), false, true).is_empty());
        watch.connection(None);
        assert!(watch.look(at(15_000), false, true).is_empty());
        assert_eq!(offline_change(None, false), None);
        assert_eq!(offline_change(Some(NOTES_AFTER), true), None);
    }

    #[test]
    fn headphones_are_suggested_once_a_session_and_never_again_once_shown_on_this_computer() {
        let mut watch = Watch::default();
        assert!(!watch.headphones_due(false, false), "no echo heard");
        assert!(watch.headphones_due(true, false));
        assert!(!watch.headphones_due(true, false), "once a session");
        assert!(!Watch::default().headphones_due(true, true), "shown before on this computer");
    }

    #[test]
    fn your_preparation_counts_in_the_documents_token_budget() {
        let doc = |id: &str, tokens: u64| crate::net::models::PrepDocument { file_id: id.into(), name: format!("{id}.pdf"), tokens: Some(tokens), text: Some("x".into()) };
        let mut prep = prepared("interview", "ready", json!({}));
        // Your preparation of about 20,000 tokens (80,000 characters) leaves 40,000 for the files.
        prep.prep.as_mut().unwrap().pack = Some("p".repeat(80_000));
        prep.documents = vec![doc("cv", 30_000), doc("job", 15_000), doc("note", 10_000)];
        let sent = first_context(Some(&prep), "balanced", &Remembered::default()).documents.unwrap();
        assert_eq!(sent.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), ["prep", "cv", "note"], "the job post would go past 60,000");
        // Without Get ready the files have it all.
        prep.prep = None;
        let sent = first_context(Some(&prep), "balanced", &Remembered::default()).documents.unwrap();
        assert_eq!(sent.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), ["cv", "job", "note"]);
        // And it counts as one of the 20.
        let mut many = prepared("interview", "ready", json!({}));
        many.documents = (0..25).map(|n| doc(&format!("f{n}"), 10)).collect();
        assert_eq!(first_context(Some(&many), "balanced", &Remembered::default()).documents.unwrap().len(), MAX_DOCUMENTS);
    }

    #[test]
    fn a_practice_starts_from_the_question_or_the_opening_it_was_asked_for() {
        let questions = json!({"questions": [{"q": "Tell me about yourself", "answer": "a"}, {"q": "  ", "answer": "b"}, {"q": "Why sales?", "answer": "c"}]});
        let prep = prepared("interview", "ready", questions);
        let from = |question: Option<usize>, opening: bool| PracticeFrom { question, opening, ..PracticeFrom::default() };
        assert_eq!(practice_first_line(Some(&prep), &from(Some(1), false)).as_deref(), Some("Start the practice with this question: Why sales?"), "counted as the page lists them, the empty one left out");
        assert_eq!(practice_first_line(Some(&prep), &from(Some(5), false)), None, "a question not there");
        assert_eq!(practice_first_line(Some(&prep), &from(None, true)).as_deref(), Some("Start the practice by asking me to give my opening."));
        assert_eq!(practice_first_line(Some(&prep), &PracticeFrom::default()), None, "from the beginning");
        assert_eq!(practice_first_line(None, &from(Some(0), false)), None, "no prep");
        // The prepared list starts from the same question, found by its words.
        assert_eq!(prepared_question_at(Some(&prep), 1).as_deref(), Some("Why sales?"));
        assert_eq!(prepared_question_at(Some(&prep), 5), None);
        assert_eq!(prepared_question_at(None, 0), None);
        // What the window sends.
        let sent: PracticeFrom = serde_json::from_value(json!({"question": 2})).unwrap();
        assert_eq!(sent, from(Some(2), false));
        let sent: PracticeFrom = serde_json::from_value(json!({"opening": true})).unwrap();
        assert_eq!(sent, from(None, true));
        // Practice these again's questions (V23-23), as the card read them.
        let sent: PracticeFrom = serde_json::from_value(json!({"questions": [{"q": "Why sales?", "answer": "c", "type": "likely"}]})).unwrap();
        assert_eq!(sent.questions.unwrap()[0], super::super::protocol::PreparedAnswer { q: "Why sales?".into(), answer: "c".into(), kind: "likely".into() });
    }

    #[test]
    fn the_answer_language_goes_with_the_answer_controls_only() {
        let chosen = Remembered { answer_language: Some("roman_urdu".into()), ..Remembered::default() };
        let settings = first_context(None, "balanced", &chosen).settings.unwrap();
        assert_eq!(settings.answer_language.as_deref(), Some("roman_urdu"));
        assert_eq!(for_relay(&settings, false, false).answer_language, None, "an older relay never gets it");
        assert_eq!(for_relay(&settings, true, false).answer_language.as_deref(), Some("roman_urdu"));
        assert!(settings_after_ready(&settings, (false, false), (true, false)).is_some_and(|s| s.answer_language.as_deref() == Some("roman_urdu")));
        assert_eq!(settings_update(&settings, &CardSettings { hint_level: Some("keywords".into()), ..CardSettings::default() }, false).answer_language.as_deref(), Some("roman_urdu"), "the card's changes keep it");
        assert_eq!(first_context(None, "balanced", &Remembered::default()).settings.unwrap().answer_language, None, "none chosen: the relay's English");
        // Kept per prep: another prep, or a call with no prep, answers in English.
        let mut kept = crate::settings::Settings::default();
        keep_answer_language(&mut kept.assist_answer_languages, "01JB8Q4C1D2E3F4G5H6J7K8M9P", Some("urdu")).unwrap();
        assert_eq!(Remembered::of(&kept, Some("01JB8Q4C1D2E3F4G5H6J7K8M9P")).answer_language.as_deref(), Some("urdu"));
        assert_eq!(Remembered::of(&kept, Some("01JB8Q4C1D2E3F4G5H6J7K8M9Q")).answer_language, None, "another prep");
        assert_eq!(Remembered::of(&kept, None).answer_language, None, "no prep");
        // English, or none, forgets it; a language a relay doesn't take, or an id that isn't one, is refused.
        keep_answer_language(&mut kept.assist_answer_languages, "01JB8Q4C1D2E3F4G5H6J7K8M9P", Some("english")).unwrap();
        assert!(kept.assist_answer_languages.is_empty());
        assert!(keep_answer_language(&mut kept.assist_answer_languages, "01JB8Q4C1D2E3F4G5H6J7K8M9P", Some("klingon")).is_err());
        assert!(keep_answer_language(&mut kept.assist_answer_languages, "../x", Some("urdu")).is_err());
        assert!(kept.assist_answer_languages.is_empty());
        let unknown = crate::settings::Settings { assist_answer_languages: [("p1".to_string(), "klingon".to_string())].into(), ..crate::settings::Settings::default() };
        assert_eq!(Remembered::of(&unknown, Some("p1")).answer_language, None);
        // The newest are kept: the oldest prep goes first.
        for n in 0..=MAX_ANSWER_LANGUAGES {
            keep_answer_language(&mut kept.assist_answer_languages, &format!("01JB{n:04}"), Some("urdu")).unwrap();
        }
        assert_eq!(kept.assist_answer_languages.len(), MAX_ANSWER_LANGUAGES);
        assert!(!kept.assist_answer_languages.contains_key("01JB0000") && kept.assist_answer_languages.contains_key(&format!("01JB{MAX_ANSWER_LANGUAGES:04}")));
        // Card v2's one-time reset keeps it.
        assert_eq!(card_style(chosen, true, false).0.answer_language.as_deref(), Some("roman_urdu"));
    }

    #[tokio::test]
    async fn a_start_waits_for_the_project_s_memory_only_so_long() {
        assert_eq!(memory_within(async { Some("goal: An online shop".to_string()) }, PROJECT_READ_WAIT).await.as_deref(), Some("goal: An online shop"));
        assert_eq!(memory_within(async { None }, PROJECT_READ_WAIT).await, None, "a read that failed");
        let slow = memory_within(std::future::pending(), Duration::from_millis(20));
        assert_eq!(tokio::time::timeout(Duration::from_secs(2), slow).await, Ok(None), "a slow server: the call starts without it");
    }

    #[test]
    fn a_client_meeting_reads_its_project_s_brief_and_memory_unless_left_out() {
        let workspace = json!({"data": {
            "brief": {"sections": {"goal": "An online shop", "scope": ["Login", "Payments"], "constraints": [], "people": ["Ali (owner)"]}},
            "memory": [
                {"kind": "decision", "text": "Launch on November 15", "happened_on": "2026-10-30", "pinned": true},
                {"kind": "question", "text": "  "},
                {"kind": "change", "text": "Guest checkout added"},
            ],
        }});
        let memory = project_memory(&workspace).unwrap();
        assert!(memory.contains("goal: An online shop") && memory.contains("scope: Login; Payments") && memory.contains("people: Ali (owner)"));
        assert!(memory.contains("decision (2026-10-30): Launch on November 15") && memory.contains("change: Guest checkout added"));
        assert!(!memory.contains("constraints") && !memory.contains("question"), "empty lines are left out");
        assert_eq!(project_memory(&json!({"data": {"brief": {"sections": {}}, "memory": []}})), None);
        let long = json!({"memory": (0..500).map(|n| json!({"kind": "decision", "text": format!("{n} {}", "x".repeat(100))})).collect::<Vec<_>>()});
        assert_eq!(project_memory(&long).unwrap().chars().count(), MAX_PACK_CHARS, "within the relay's 20,000 characters");
        let mut prep = Prep { id: "p".into(), project_id: Some("01JB".into()), ..Prep::default() };
        assert_eq!(reads_project(&prep), Some("01JB"));
        prep.use_project = Some(false);
        assert_eq!(reads_project(&prep), None, "Leave out");
        prep.use_project = None;
        prep.project_id = Some("../x".into());
        assert_eq!(reads_project(&prep), None);
    }
}
