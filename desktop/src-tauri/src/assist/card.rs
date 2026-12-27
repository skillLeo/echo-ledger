//! What the Assist card hears and what a window opened mid-session reads back (pure; the `assist` window's side of
//! docs/API_ASSIST.md 1.9.0-g). One event, `assist:message`: the relay's `ready`, `suggestion_start`, `token`,
//! `suggestion_end`, `skip`, `mode_changed` and `error` as the relay sends them without `seq`, and the app's own `turn`
//! (a caption line), `budget` and `ended`. The relay's `ready` does not carry the prep's `meeting_type`, so the app adds
//! it. The final turns also go to the server in batches ([`TurnBatch`]).

use std::collections::{HashSet, VecDeque};
use std::time::{Duration, Instant};

use chrono::{DateTime, Utc};
use serde::Serialize;
use serde_json::{Value, json};

use super::protocol::{Channel, ServerMessage};
use super::turns::CardTurn;

/// The event the card listens to.
pub const EVENT: &str = "assist:message";

/// At most this many messages are kept for a window opened mid-session (a finished suggestion's tokens are kept as one).
pub const MAX_KEPT: usize = 1_000;

/// The app's sentence for every relay `error` code (the D-135 rule: the app's own words, never the relay's text;
/// contract 1.9.0-n "What the apps must handle"). `budget_exhausted` says two things: with `retry` the budget gate
/// held it for now, without it suggestions are off. With the assistant's name as `ca_names` says (`words::named`).
pub fn error_sentence(code: &str, retry: bool) -> String {
    crate::words::named(match code {
        "budget_exhausted" if retry => "Call Assistant is busy. Try again in a moment.",
        "budget_exhausted" => "Suggestions are off: this month's Call Assistant time is used up. Captions go on.",
        "rate_limited" => "Call Assistant is busy. Try again in a moment.",
        "documents_too_large" => "The prep's documents are too long for Call Assistant, so it kept the earlier ones. Remove some, then try again.",
        "nothing_to_rewrite" => "There's no suggestion to change yet.",
        "provider_not_configured" => "Call Assistant is not set up on the server yet. Ask your admin.",
        "provider_unavailable" | "provider_timeout" => "Call Assistant couldn't make this suggestion. Try again, or press Help now.",
        "turned_off" => "Suggestions are paused for now. Your recording and captions go on.",
        "model_declined" => "Call Assistant couldn't help with this one.",
        "bad_message" => "Call Assistant couldn't read one request. Try that again.",
        "token_refresh_rejected" | "token_expired" | "token_missing" | "token_invalid" => "Call Assistant is renewing its access.",
        "wrong_session" => "This Call Assistant session belongs to another account.",
        "app_update_required" => "Call Assistant needs the latest version of the app.",
        "captions_budget" => "This month's live captions time is used up, so Call Assistant can't hear the call.",
        "captions_off" => "Live captions are off on this server, so Call Assistant can't hear the call.",
        "captions_unavailable" => "Call Assistant can't hear the call right now. Your recording is safe.",
        "relay_unavailable" | "unavailable" => "Call Assistant can't connect right now. Try again in a few minutes.",
        _ => "Call Assistant couldn't make this suggestion. Try again.",
    })
}

/// The app's sentence for an `error` about a screen help request (services/assist-relay/PROTOCOL.md `screen_help`),
/// never the relay's text.
pub fn screen_error_sentence(code: &str, retry: bool) -> String {
    crate::words::named(match code {
        "screen_help_unavailable" | "bad_message" => "Screen help isn't available yet.",
        "frame_invalid" => "That picture couldn't be read. Press Look at screen to take a new one.",
        "frame_skipped" => "Press Look at screen to send the window.",
        "screen_help_limit" => "You've used this month's screen looks.",
        "nothing_to_answer" => "Ask a question or pick a window first.",
        "deeper_used_up" => "Go deeper is used up for now. Plain looks still work.",
        "deeper_unavailable_in_grace" => "Go deeper is paused while you use your extra minutes. Plain looks still work.",
        // The core names what a refusal for the plan was about (`Helper::route`): Go deeper, the folder or screen help.
        "deeper_locked" => "Go deeper on the screen isn't in your plan.",
        "folder_locked" => "Connect project folder isn't in your plan.",
        "screen_help_not_in_plan" | "tier_locked" => "Screen help isn't in your plan.",
        "screen_http_unavailable" => "Screen help can't look at your screen on this connection.",
        "project_too_large" => "The pinned files are too large. Unpin some, then try again.",
        "rate_limited" => "Still looking at the last one.",
        "budget_exhausted" if retry => "Call Assistant is busy. Try again in a moment.",
        "budget_exhausted" => "This month's Call Assistant time is used up.",
        "provider_not_configured" => "Call Assistant is not set up on the server yet. Ask your admin.",
        "turned_off" => "Screen help is paused for now. Your recording and captions go on.",
        "model_declined" => "Screen help couldn't help with this one.",
        _ => "Screen help couldn't answer this time. Try again.",
    })
}

/// A screen help error as the card's screen help panel reads it: `screen_error` with the app's sentence.
pub fn screen_error_message(error: &super::protocol::RelayError) -> Value {
    json!({"type": "screen_error", "code": error.code, "message": screen_error_sentence(&error.code, error.retry), "retry": error.retry, "suggestion_id": error.suggestion_id})
}

/// Errors the app handles itself, which the card never shows: new tokens and reconnects (the session ends in plain
/// words if they fail for good).
pub fn handled_by_app(code: &str) -> bool {
    matches!(code, "token_refresh_rejected" | "token_expired" | "token_missing" | "token_invalid" | "wrong_session")
}

/// The card's message for something the relay sent, its fields as the relay sends them (without `seq`); none for what
/// the card does not need (`token_refreshed`, unknown types, errors the app handles). An `error`'s `message` is the
/// app's sentence for its code ([`error_sentence`]), never the relay's text.
pub fn relay_message(message: &ServerMessage, meeting_type: Option<&str>) -> Option<Value> {
    fn tagged<T: Serialize>(kind: &str, body: &T) -> Value {
        let mut value = serde_json::to_value(body).unwrap_or_else(|_| json!({}));
        if let Some(object) = value.as_object_mut() {
            object.insert("type".into(), kind.into());
        }
        value
    }
    Some(match message {
        ServerMessage::Ready(ready) => {
            let mut value = tagged("ready", ready);
            if let (Some(object), Some(meeting_type)) = (value.as_object_mut(), meeting_type) {
                object.insert("meeting_type".into(), meeting_type.into());
            }
            value
        }
        ServerMessage::SuggestionStart(start) => tagged("suggestion_start", start),
        ServerMessage::Token(token) => tagged("token", token),
        ServerMessage::SuggestionEnd(end) => tagged("suggestion_end", end),
        ServerMessage::NewQuestion(question) => tagged("new_question", question),
        ServerMessage::Skip(skip) => tagged("skip", skip),
        ServerMessage::Error(error) if handled_by_app(&error.code) => return None,
        ServerMessage::Error(error) => tagged("error", &super::protocol::RelayError { message: error_sentence(&error.code, error.retry), ..error.clone() }),
        ServerMessage::ModeChanged(change) => tagged("mode_changed", change),
        ServerMessage::Thinking(thinking) => tagged("thinking", thinking),
        ServerMessage::ScreenAnswer(answer) => tagged("screen_answer", answer),
        ServerMessage::SayDelta(delta) => tagged("say_delta", delta),
        ServerMessage::PracticeQuestion(question) => tagged("practice_question", question),
        ServerMessage::PracticeDone(done) => tagged("practice_done", done),
        ServerMessage::PracticeFeedback(feedback) => tagged("practice_feedback", feedback),
        ServerMessage::PracticeEnglish(english) => tagged("practice_english", english),
        // The plan's line under the chips (1.10.1): its code, tier and feature; the card holds the words.
        ServerMessage::UpgradeHint(hint) if hint.code.is_empty() => return None,
        ServerMessage::UpgradeHint(hint) => tagged("upgrade_hint", hint),
        ServerMessage::Companion(companion) => tagged("companion", companion),
        ServerMessage::TokenRefreshed { .. } | ServerMessage::Unknown => return None,
    })
}

fn channel_word(channel: Channel) -> &'static str {
    match channel {
        Channel::Me => "me",
        Channel::Other => "other",
    }
}

/// The card's error when the words of the call can't reach Live Assist (`captions_budget`, `captions_off`,
/// `captions_unavailable`): the app's sentence, never the server's or the provider's words.
pub fn stream_trouble_message(code: &str) -> Value {
    json!({"type": "error", "code": code, "message": error_sentence(code, false), "retry": false, "suggestion_id": null, "in_reply_to": null, "fatal": false})
}

/// The words of the call are still on their way (CA-A9: the provider's limit held the first start back): the card says
/// "Starting…" until [`hearing_message`].
pub fn starting_message() -> Value {
    json!({"type": "stream_starting"})
}

/// The person stopped speaking (`me_speaking` off went to the relay): a new question's answer waiting off the card takes
/// it (PROTOCOL.md `new_question`: "shows the new one when I stop").
pub fn me_stopped_message() -> Value {
    json!({"type": "me_stopped"})
}

/// The words of the call reach Live Assist again: the card drops its [`stream_trouble_message`].
pub fn hearing_message() -> Value {
    json!({"type": "hearing"})
}

/// Whether the call's system side can be opened again in place after the person allowed it (`audio`'s
/// `retry_system`: a Mac's System Audio Recording; Windows has nothing to allow, its output is chosen instead).
pub const CAN_RETRY_SYSTEM: bool = cfg!(target_os = "macos");

/// V23-27: the call has listened a while and nothing came from the other side (`on`), or now something did: the card
/// says "I can't hear the other person yet." with Fix it, and Try again after it where the system side can be opened
/// again ([`CAN_RETRY_SYSTEM`], `can_retry`).
pub fn other_silent_message(on: bool) -> Value {
    json!({"type": "other_silent", "on": on, "can_retry": CAN_RETRY_SYSTEM})
}

/// V23-27: the relay's connection has been down a while (`on`), or is back: the card offers Your notes meanwhile.
pub fn offline_message(on: bool) -> Value {
    json!({"type": "offline", "on": on})
}

/// V23-27: the microphone hears the other side through the speakers: the card suggests headphones (once on this
/// computer).
pub fn headphones_message() -> Value {
    json!({"type": "headphones"})
}

/// How many of each part Your notes keep, and how long each line may be (characters).
pub const NOTES_STORIES: usize = 3;
pub const NOTES_ASKS: usize = 5;
pub const NOTES_LINE_CHARS: usize = 600;

/// Your notes (V23-27, pure): what the card shows while the connection is down, from Get ready's result held on this
/// computer: the opening (a client meeting's) or the introduction (an interview's), up to [`NOTES_STORIES`] stories,
/// and up to [`NOTES_ASKS`] questions to ask them. None when the result has none of these.
pub fn notes_message(result: &Value) -> Option<Value> {
    let cut = |text: &str| -> String { text.char_indices().nth(NOTES_LINE_CHARS).map_or(text, |(at, _)| &text[..at]).to_string() };
    let text = |value: &Value, key: &str| value.get(key).and_then(Value::as_str).map(str::trim).filter(|t| !t.is_empty()).map(cut);
    let opening = text(result, "opening");
    let intro = text(result, "intro");
    let stories: Vec<Value> = result
        .get("stories")
        .and_then(Value::as_array)
        .map(|all| {
            all.iter()
                .filter_map(|story| {
                    let title = text(story, "title")?;
                    // Its outcome says most in one line; else what was done, else the situation.
                    let line = ["result", "action", "situation"].into_iter().find_map(|key| text(story, key));
                    Some(json!({"title": title, "line": line}))
                })
                .take(NOTES_STORIES)
                .collect()
        })
        .unwrap_or_default();
    let ask: Vec<String> = result
        .get("ask_them")
        .and_then(Value::as_array)
        .map(|all| all.iter().filter_map(|q| q.as_str().map(str::trim).filter(|q| !q.is_empty()).map(cut)).take(NOTES_ASKS).collect())
        .unwrap_or_default();
    if opening.is_none() && intro.is_none() && stories.is_empty() && ask.is_empty() {
        return None;
    }
    Some(json!({"type": "notes", "opening": opening, "intro": intro, "stories": stories, "ask": ask}))
}

/// The session is registered on this computer: the card comes on at once with it, before the relay's `ready` (which
/// waits for the relay connection, however long that takes), and says it listens until the call says something. The
/// relay's `ready` for the same session fills in the rest (its modes, its thinking waits).
pub fn started_message(started: &super::session::AssistStarted, meeting_type: Option<&str>, named: &Named) -> Value {
    let mut message = json!({
        "type": "started", "session_id": started.session_id, "practice": started.practice, "mode": started.mode, "allowed_modes": started.allowed_modes,
        "meeting_type": meeting_type, "title": named.title, "source_app": named.source_app, "started_at": named.started_at.to_rfc3339(),
        "prep_id": named.prep_id,
    });
    // A client meeting's practice rehearses its opening first (V23-23); its Explain button names the language help.
    if let Some(opening) = &named.opening {
        message["opening"] = json!(opening);
    }
    if let Some(language) = &named.language_help {
        message["language_help"] = json!(language);
    }
    message
}

/// What card v2's header says of the session: its name (the prep's title, else who the call is with), the call's app,
/// and when it started (its time counts from there, in a window opened later too).
#[derive(Clone, Debug)]
pub struct Named {
    pub title: Option<String>,
    pub source_app: Option<String>,
    pub started_at: DateTime<Utc>,
    /// The prep the session started from: a practice's Practice again starts the same one (V23-08).
    pub prep_id: Option<String>,
    /// The opening a practice rehearses first (V23-23); none for a call.
    pub opening: Option<String>,
    /// A practice's language help (`urdu`, `roman_urdu` or `arabic`), which its Explain button names; none for a call.
    pub language_help: Option<String>,
}

/// What the card hears the moment its session is registered, in order: that it started (with the mode the server chose,
/// which a plan may hold below the one asked for: Free's Fast, or Captions only when the time is used up), then the
/// assist time left.
pub fn at_start(started: &super::session::AssistStarted, meeting_type: Option<&str>, named: &Named, budget: Value) -> [Value; 2] {
    [started_message(started, meeting_type, named), budget]
}

/// A caption line on the card.
pub fn turn_message(turn: &CardTurn) -> Value {
    json!({"type": "turn", "turn_id": turn.turn_id, "channel": channel_word(turn.channel), "text": turn.text, "final": turn.is_final})
}

/// The session's assist time: what is left and what the month had (`null` when not known).
pub fn budget_message(seconds_left: Option<u64>, seconds_total: Option<u64>) -> Value {
    json!({"type": "budget", "seconds_left": seconds_left, "seconds_total": seconds_total})
}

/// The session is over; `reason` and `message` say why when it ended by itself (`message` is a plain sentence).
pub fn ended_message(reason: &str, message: Option<&str>) -> Value {
    json!({"type": "ended", "reason": reason, "message": message})
}

/// The core's `companion_off` (V23-33): `ca_phone_view` went off during this call, so the card's Show on my phone and
/// its line go, whatever the flags the card read as it opened.
pub fn companion_off_message() -> Value {
    json!({"type": "companion_off"})
}

/// What `assist_state` gives a window opened mid-session.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Snapshot {
    pub messages: Vec<Value>,
    pub hint_level: String,
    /// `less` | `medium` | `more` (1.9.0-s).
    pub thinking: String,
    pub paused: bool,
    pub muted_until: Option<String>,
    pub meeting_type: Option<String>,
}

/// The card's side of a running session: the messages so far (bounded), the hint level, the thinking level, pause and
/// mute.
#[derive(Debug)]
pub struct Card {
    messages: VecDeque<Value>,
    pub hint_level: String,
    pub thinking: String,
    pub paused: bool,
    pub muted_until: Option<DateTime<Utc>>,
    pub meeting_type: Option<String>,
}

impl Card {
    pub fn new(meeting_type: Option<String>, hint_level: Option<String>) -> Self {
        Card { messages: VecDeque::new(), hint_level: hint_level.unwrap_or_else(|| "outline".into()), thinking: "less".into(), paused: false, muted_until: None, meeting_type }
    }

    /// The person stopped speaking: the card's [`me_stopped_message`], kept for later windows and returned for this one,
    /// only when a `new_question` came since the last (so its answer may wait off the card); None otherwise, so the
    /// pauses of a call never fill what is kept.
    pub fn me_stopped(&mut self) -> Option<Value> {
        let asked = self.messages.iter().rev().take_while(|m| m["type"] != "me_stopped").any(|m| m["type"] == "new_question");
        if !asked {
            return None;
        }
        let message = me_stopped_message();
        self.record(&message);
        Some(message)
    }

    /// A `new_question` the card was just sent: when the core hears the person quiet (`speaking` false: their
    /// `me_speaking` off may have gone before the relay asked), its answer need not wait, so the card's `me_stopped`
    /// follows it at once; None while they speak.
    pub fn after_new_question(&mut self, speaking: bool) -> Option<Value> {
        if speaking {
            return None;
        }
        self.me_stopped()
    }

    /// The kind of suggestion `id` as its `suggestion_start` said (`answer`, `help_now`, `shorter`…); none for one the
    /// card never had (a screen look's) or no longer keeps.
    pub fn kind_of(&self, id: &str) -> Option<String> {
        self.messages.iter().rev().find(|m| m["type"] == "suggestion_start" && m["suggestion_id"] == id).and_then(|m| m["kind"].as_str()).map(str::to_string)
    }

    /// Keeps a message for later windows. A finished suggestion's tokens become one; past [`MAX_KEPT`] the oldest go
    /// (the first `ready`, Your notes and Show on my phone's latest state stay).
    pub fn record(&mut self, message: &Value) {
        // The plan's line is of its moment (it goes after a few seconds): a window opened later never shows it again.
        if message["type"] == "upgrade_hint" {
            return;
        }
        if message["type"] == "suggestion_end"
            && let Some(id) = message["suggestion_id"].as_str()
        {
            self.join_tokens(id);
        }
        // A Say started again: the words of the attempt before are gone.
        if message["type"] == "say_delta"
            && message["reset"] == true
            && let Some(id) = message["suggestion_id"].as_str()
        {
            self.messages.retain(|m| !(m["type"] == "say_delta" && m["suggestion_id"] == id));
        }
        // A screen answer takes the place of its streamed first words.
        if message["type"] == "screen_answer"
            && let Some(id) = message["suggestion_id"].as_str()
        {
            self.messages.retain(|m| !(m["type"] == "say_delta" && m["suggestion_id"] == id));
        }
        // A resumed connection: a suggestion running when it dropped gets no end (1.9.0-n), so it leaves the card.
        if message["type"] == "ready" && message["resumed"] == true {
            self.drop_unfinished();
        }
        // The level the relay answers at (1.9.0-s): its `ready` and each `thinking` say it.
        let told = if message["type"] == "thinking" { &message["level"] } else { &message["thinking"]["level"] };
        if matches!(message["type"].as_str(), Some("thinking" | "ready"))
            && let Some(level) = told.as_str().filter(|l| ["less", "medium", "more"].contains(l))
        {
            self.thinking = level.to_string();
        }
        // Show on my phone (V23-33): only the latest state counts, so only it is kept; turned off for the call, so is that.
        if matches!(message["type"].as_str(), Some("companion" | "companion_off")) {
            let kind = message["type"].clone();
            self.messages.retain(|m| m["type"] != kind);
        }
        self.messages.push_back(message.clone());
        while self.messages.len() > MAX_KEPT {
            // The first `ready` stays wherever it sits (a reopened window finds the session by it; with a prep, Your notes
            // come before it), Your notes (V23-27: a window opened while offline still offers them) and Show on my
            // phone's latest state (V23-33).
            let first_ready = self.messages.iter().position(|m| m["type"] == "ready");
            let kept = |at: usize, m: &Value| Some(at) == first_ready || matches!(m["type"].as_str(), Some("notes" | "companion" | "companion_off"));
            let Some(at) = self.messages.iter().enumerate().position(|(at, m)| !kept(at, m)) else { break };
            self.messages.remove(at);
        }
    }

    /// What was kept of one kind goes (`companion_off` once `ca_phone_view` is on again), so a later window never
    /// hears it.
    pub fn forget(&mut self, kind: &str) {
        self.messages.retain(|m| m["type"] != kind);
    }

    /// The suggestions that started and never ended (`suggestion_end`, `skip` or an `error` naming them) leave.
    fn drop_unfinished(&mut self) {
        let ended: HashSet<String> = self
            .messages
            .iter()
            .filter(|m| matches!(m["type"].as_str(), Some("suggestion_end" | "skip" | "error")))
            .filter_map(|m| m["suggestion_id"].as_str().map(str::to_string))
            .collect();
        self.messages.retain(|m| {
            let streaming = matches!(m["type"].as_str(), Some("suggestion_start" | "token"));
            !streaming || m["suggestion_id"].as_str().is_some_and(|id| ended.contains(id))
        });
    }

    fn join_tokens(&mut self, id: &str) {
        let is_token = |m: &Value| m["type"] == "token" && m["suggestion_id"] == id;
        let Some(first) = self.messages.iter().position(is_token) else { return };
        let text: String = self.messages.iter().filter(|m| is_token(m)).filter_map(|m| m["text"].as_str()).collect();
        let mut index = 0;
        self.messages.retain(|m| {
            let keep = index == first || !is_token(m);
            index += 1;
            keep
        });
        self.messages[first] = json!({"type": "token", "suggestion_id": id, "text": text});
    }

    /// Muted until `now` + `seconds`.
    pub fn mute(&mut self, seconds: u64, now: DateTime<Utc>) {
        self.muted_until = Some(now + chrono::Duration::seconds(seconds.min(24 * 3600) as i64));
    }

    /// No automatic suggestions now: paused, or muted until a time still ahead.
    pub fn quiet(&self, now: DateTime<Utc>) -> bool {
        self.paused || self.muted_until.is_some_and(|until| until > now)
    }

    pub fn snapshot(&self, now: DateTime<Utc>) -> Snapshot {
        Snapshot {
            messages: self.messages.iter().cloned().collect(),
            hint_level: self.hint_level.clone(),
            thinking: self.thinking.clone(),
            paused: self.paused,
            muted_until: self.muted_until.filter(|until| *until > now).map(|until| until.to_rfc3339()),
            meeting_type: self.meeting_type.clone(),
        }
    }
}

/// One final turn for `POST /api/assist/sessions/{id}/turns`.
#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct TurnRow {
    pub client_ref: String,
    pub channel: &'static str,
    pub start_ms: u64,
    pub end_ms: u64,
    pub text: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub language: Option<String>,
    /// A practice's question (V23-08): the report pairs it with the answers after it.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub is_question: Option<bool>,
}

/// The words stay out of logs.
impl std::fmt::Debug for TurnRow {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "TurnRow({}, <{} chars>)", self.client_ref, self.text.chars().count())
    }
}

impl TurnRow {
    /// A final caption line of session `session_id`; its `client_ref` is the same however often it is sent. The other
    /// person's turn is named by the relay's `turn_id` itself (1.9.0-j: the report pairs each hint with its question);
    /// the microphone's by the app's own ref. Turn ids never restart inside a session: the turns feed lives as long as
    /// the session, across relay reconnects.
    pub fn of(session_id: &str, turn: &CardTurn) -> Option<Self> {
        turn.is_final.then(|| TurnRow {
            client_ref: match turn.channel {
                Channel::Other => turn.turn_id.clone(),
                Channel::Me => format!("{session_id}:{}", turn.turn_id),
            },
            channel: channel_word(turn.channel),
            start_ms: turn.start_ms.unwrap_or(0),
            end_ms: turn.end_ms.unwrap_or(0),
            text: turn.text.clone(),
            language: None,
            is_question: None,
        })
    }

    /// A practice's question (`practice_question`), as the relay asked it `at_ms` into the session: Them's turn, named by
    /// its `question_id` (contract 1.9.0-h), so the report pairs it with the answers after it.
    pub fn practice_question(question: &super::protocol::PracticeQuestion, at_ms: u64) -> Self {
        TurnRow {
            client_ref: question.question_id.clone(),
            channel: "other",
            start_ms: at_ms,
            end_ms: at_ms,
            text: question.text.clone(),
            language: None,
            is_question: Some(true),
        }
    }
}

/// Final turns wait here and go to the server every 5 s or 10 at a time; a `client_ref` already accepted is never sent
/// again, and a batch that failed goes back first in line.
#[derive(Debug)]
pub struct TurnBatch {
    waiting: Vec<TurnRow>,
    accepted: HashSet<String>,
    last_sent: Instant,
}

/// A batch goes at the latest this long after the last one.
pub const BATCH_EVERY: Duration = Duration::from_secs(5);
/// A batch goes at once when this many turns wait.
pub const BATCH_SIZE: usize = 10;

impl TurnBatch {
    pub fn new(now: Instant) -> Self {
        TurnBatch { waiting: Vec::new(), accepted: HashSet::new(), last_sent: now }
    }

    /// Adds a turn (one already accepted or waiting is ignored); true when a batch should go now.
    pub fn push(&mut self, row: TurnRow) -> bool {
        if !self.accepted.contains(&row.client_ref) && !self.waiting.iter().any(|w| w.client_ref == row.client_ref) {
            self.waiting.push(row);
        }
        self.waiting.len() >= BATCH_SIZE
    }

    /// A final line taken back as the echo of the other side's (`stt::echo`): the newest waiting row of `channel` with
    /// its words goes from the queue; true when one did. One already sent stays sent.
    pub fn withdraw(&mut self, channel: &str, text: &str) -> bool {
        let Some(at) = self.waiting.iter().rposition(|r| r.channel == channel && r.text == text.trim()) else { return false };
        self.waiting.remove(at);
        true
    }

    /// Turns wait and the last batch went [`BATCH_EVERY`] ago (or they are [`BATCH_SIZE`]).
    pub fn due(&self, now: Instant) -> bool {
        !self.waiting.is_empty() && (self.waiting.len() >= BATCH_SIZE || now.duration_since(self.last_sent) >= BATCH_EVERY)
    }

    /// The next batch (at most [`BATCH_SIZE`] turns), taken out of the queue.
    pub fn take(&mut self, now: Instant) -> Vec<TurnRow> {
        self.last_sent = now;
        let n = self.waiting.len().min(BATCH_SIZE);
        self.waiting.drain(..n).collect()
    }

    /// The server accepted the batch.
    pub fn accepted(&mut self, rows: &[TurnRow]) {
        self.accepted.extend(rows.iter().map(|r| r.client_ref.clone()));
    }

    /// The batch did not reach the server: it goes back first in line.
    pub fn failed(&mut self, rows: Vec<TurnRow>) {
        let mut back = rows;
        back.retain(|r| !self.accepted.contains(&r.client_ref));
        back.append(&mut self.waiting);
        self.waiting = back;
    }

    pub fn is_empty(&self) -> bool {
        self.waiting.is_empty()
    }
}

/// The assist time of the session: what the server said was left at the start, counted down by the session's wall-clock
/// time (an assist-hour is wall-clock time with the relay connected; the relay is connected for nearly all of it).
#[derive(Clone, Copy, Debug)]
pub struct Budget {
    pub left_at_start: Option<u64>,
    pub total: Option<u64>,
    pub started: Instant,
}

impl Budget {
    /// What a token refresh says is left now: counted from `now` on (the total stays unless it says one).
    pub fn renewed(&self, plan: &crate::net::models::AssistPlanDto, now: Instant) -> Budget {
        match plan.seconds_left {
            Some(left) => Budget { left_at_start: Some(left), total: plan.seconds_total.or(self.total), started: now },
            None => *self,
        }
    }

    pub fn message(&self, now: Instant) -> Value {
        let spent = now.duration_since(self.started).as_secs();
        budget_message(self.left_at_start.map(|left| left.saturating_sub(spent)), self.total)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::assist::protocol::{EndStatus, ModeChanged, ModeReason, Ready, RelayError, SuggestionEnd, Token};

    fn turn(id: &str, channel: Channel, text: &str, is_final: bool) -> CardTurn {
        CardTurn { turn_id: id.into(), channel, text: text.into(), is_final, start_ms: is_final.then_some(1_000), end_ms: is_final.then_some(2_500) }
    }

    #[test]
    fn the_relay_s_messages_reach_the_card_as_sent_without_seq() {
        let ready = Ready { protocol: 1, session_id: "as-1".into(), mode: "balanced".into(), requested_mode: "balanced".into(), allowed_modes: vec!["balanced".into(), "fast".into()], expires_at: None, resumed: false, practice: false, limits: None, thinking: None, rewrites: Some(vec!["shorter".into(), "detailed".into()]), key_words: Some(true), features: None };
        let sent = relay_message(&ServerMessage::Ready(ready.clone()), Some("interview")).unwrap();
        assert_eq!((sent["type"].as_str(), sent["meeting_type"].as_str(), sent["requested_mode"].as_str()), (Some("ready"), Some("interview"), Some("balanced")));
        assert!(sent.get("seq").is_none());
        assert_eq!(sent["rewrites"], json!(["shorter", "detailed"]), "the card shows only the rewrites the relay takes");
        assert!(relay_message(&ServerMessage::Ready(ready), None).unwrap().get("meeting_type").is_none());
        let token = relay_message(&ServerMessage::Token(Token { suggestion_id: "s1".into(), text: "Yes".into() }), None).unwrap();
        assert_eq!(token, json!({"type": "token", "suggestion_id": "s1", "text": "Yes"}));
        let end = relay_message(&ServerMessage::SuggestionEnd(SuggestionEnd { suggestion_id: "s1".into(), status: EndStatus::Superseded, model: "m".into(), latency: json!({}), usage: json!({}) }), None).unwrap();
        assert_eq!(end["status"], "superseded");
        let changed = relay_message(&ServerMessage::ModeChanged(ModeChanged { from: "deep".into(), to: "fast".into(), reason: ModeReason::Requested, requested: Some("fast".into()) }), None).unwrap();
        assert_eq!(changed, json!({"type": "mode_changed", "from": "deep", "to": "fast", "reason": "requested", "requested": "fast"}), "as the relay sends it");
        let waits = crate::assist::protocol::FirstWords { less: 380, medium: 1500, more: 3000, measured: true };
        let thinking = crate::assist::protocol::Thinking { level: "more".into(), model: "claude-sonnet-5-5".into(), first_words_ms: waits };
        let told = relay_message(&ServerMessage::Thinking(thinking), None).unwrap();
        assert_eq!(told, json!({"type": "thinking", "level": "more", "model": "claude-sonnet-5-5", "first_words_ms": {"less": 380, "medium": 1500, "more": 3000, "measured": true}}));
        let mut card = Card::new(None, None);
        card.record(&told);
        assert_eq!(card.snapshot(chrono::Utc::now()).thinking, "more", "a window opened later shows the level the relay uses");
        let error = |code: &str| RelayError { code: code.into(), message: "RELAY TEXT from the provider".into(), retry: true, suggestion_id: Some("s2".into()), in_reply_to: None, fatal: false };
        let sent = relay_message(&ServerMessage::Error(error("provider_timeout")), None).unwrap();
        assert_eq!(sent, json!({"type": "error", "code": "provider_timeout", "message": crate::words::old_name_now("Live Assist couldn't make this suggestion. Try again, or press Help now."), "retry": true, "suggestion_id": "s2", "in_reply_to": null, "fatal": false}));
        // Every code of contract 1.9.0-n has the app's sentence.
        for code in ["rate_limited", "documents_too_large", "nothing_to_rewrite", "budget_exhausted", "provider_not_configured", "provider_unavailable", "provider_timeout", "model_declined", "turned_off", "bad_message", "something_new"] {
            let shown = relay_message(&ServerMessage::Error(error(code)), None).unwrap();
            assert_eq!(shown["code"], code);
            assert!(!shown["message"].as_str().unwrap().contains("RELAY TEXT"), "{code}: never the relay's text");
            assert_eq!(shown["message"].as_str(), Some(error_sentence(code, true).as_str()));
        }
        for handled in ["token_refresh_rejected", "token_expired", "token_missing", "token_invalid", "wrong_session"] {
            assert!(!error_sentence(handled, false).is_empty());
            assert_eq!(relay_message(&ServerMessage::Error(error(handled)), None), None, "{handled}: the app handles it");
        }
        // The two kinds of budget_exhausted.
        let held = RelayError { retry: true, ..error("budget_exhausted") };
        assert_eq!(relay_message(&ServerMessage::Error(held), None).unwrap()["message"], crate::words::old_name_now("Live Assist is busy. Try again in a moment."));
        let off = RelayError { retry: false, ..error("budget_exhausted") };
        assert_eq!(relay_message(&ServerMessage::Error(off), None).unwrap()["message"], crate::words::old_name_now("Suggestions are off: this month's Live Assist time is used up. Captions go on."));
        // The AI answers nothing for now: calm, and the recording goes on.
        assert_eq!(error_sentence("turned_off", false), "Suggestions are paused for now. Your recording and captions go on.");
        assert_eq!(screen_error_sentence("turned_off", false), "Screen help is paused for now. Your recording and captions go on.");
        // With ca_names, the new name (written so: words::named gives the old one without it).
        assert_eq!(crate::assist::stop::named(&error_sentence("captions_off", false), true), crate::words::old_name_now("Live captions are off on this server, so Live Assist can't hear the call."), "the name as the flag is in tests");
        assert!(include_str!("card.rs").contains("\"captions_off\" => \"Live captions are off on this server, so Call Assistant can't hear the call.\","));
        assert_eq!(relay_message(&ServerMessage::TokenRefreshed { expires_at: "x".into() }, None), None);
        assert_eq!(relay_message(&ServerMessage::Unknown, None), None);
        // Show on my phone: the card reads the offer's state for its line.
        let phone = ServerMessage::Companion(crate::assist::protocol::Companion { offered: true, connected: false });
        assert_eq!(relay_message(&phone, None), Some(json!({"type": "companion", "offered": true, "connected": false})));
    }

    #[test]
    fn the_plan_s_upgrade_line_reaches_the_card_as_its_code_and_is_never_read_back_later() {
        use crate::assist::protocol::{UpgradeHint, parse};
        let (_, hint) = parse(r#"{"type":"upgrade_hint","seq":33,"code":"tier_locked","tier":"standard"}"#).unwrap();
        assert_eq!(hint, ServerMessage::UpgradeHint(UpgradeHint { code: "tier_locked".into(), tier: Some("standard".into()), feature: None }));
        let sent = relay_message(&hint, None).unwrap();
        assert_eq!(sent, json!({"type": "upgrade_hint", "code": "tier_locked", "tier": "standard"}), "a code: the card holds the words");
        let (_, used) = parse(r#"{"type":"upgrade_hint","seq":34,"code":"deeper_used_up","tier":"best"}"#).unwrap();
        assert_eq!(relay_message(&used, None).unwrap(), json!({"type": "upgrade_hint", "code": "deeper_used_up", "tier": "best"}));
        let (_, feature) = parse(r#"{"type":"upgrade_hint","seq":35,"code":"tier_locked","tier":"standard","feature":"screen_help"}"#).unwrap();
        assert_eq!(relay_message(&feature, None).unwrap()["feature"], "screen_help");
        let (_, empty) = parse(r#"{"type":"upgrade_hint","seq":36}"#).unwrap();
        assert_eq!(relay_message(&empty, None), None, "no code: nothing to say");
        // A line of its moment: a window opened later never shows it again.
        let mut card = Card::new(None, None);
        card.record(&sent);
        assert!(card.snapshot(chrono::Utc::now()).messages.is_empty());
    }

    #[test]
    fn a_stop_in_speaking_reaches_the_card_only_while_a_new_question_may_wait() {
        let mut card = Card::new(None, None);
        card.record(&json!({"type": "suggestion_start", "suggestion_id": "s1"}));
        assert_eq!(card.me_stopped(), None, "no new question: a pause is nothing to the card");
        card.record(&json!({"type": "new_question", "suggestion_id": "s2", "turn_id": "t2"}));
        card.record(&json!({"type": "suggestion_start", "suggestion_id": "s2"}));
        assert_eq!(card.me_stopped(), Some(json!({"type": "me_stopped"})));
        assert_eq!(card.me_stopped(), None, "once");
        let kept = card.snapshot(chrono::Utc::now()).messages;
        assert_eq!(kept.iter().filter(|m| m["type"] == "me_stopped").count(), 1, "a window opened later shows it too");
        // The core says it as `me_speaking` off goes to the relay.
        let registry = include_str!("mod.rs");
        let tick = &registry[registry.find("pub fn tick_speech(").unwrap()..];
        let tick = &tick[..tick.find("\n    }\n").unwrap()];
        assert!(tick.contains("protocol::ClientMessage::MeSpeaking { on: false }") && tick.contains("running.card.me_stopped()"), "{tick}");
    }

    #[test]
    fn a_new_question_while_the_person_is_quiet_is_followed_by_their_stop_at_once() {
        let mut card = Card::new(None, None);
        card.record(&json!({"type": "suggestion_start", "suggestion_id": "s1"}));
        card.record(&json!({"type": "new_question", "suggestion_id": "s2", "turn_id": "t2"}));
        assert_eq!(card.after_new_question(true), None, "while they speak the answer waits");
        assert_eq!(card.after_new_question(false), Some(json!({"type": "me_stopped"})), "quiet: it need not wait");
        assert_eq!(card.me_stopped(), None, "said once: the next pause is nothing to the card");
        card.record(&json!({"type": "new_question", "suggestion_id": "s3", "turn_id": "t3"}));
        assert_eq!(card.after_new_question(false), Some(json!({"type": "me_stopped"})), "each new question");
        // The core sends it straight after the relay's `new_question`, with its speech state.
        let live = include_str!("live.rs");
        let emitted = &live[live.find("let Some(mut value) = card::relay_message(&message, meeting_type) else { return };").unwrap()..];
        let emitted = &emitted[..emitted.find("\n        }\n").unwrap()];
        assert!(emitted.contains("ServerMessage::NewQuestion(_)") && emitted.contains("r.card.after_new_question(r.turns.speech.me_on())"), "{emitted}");
    }

    #[test]
    fn the_shared_card_sequences_reach_the_card_as_the_relay_sends_them() {
        // docs/v2/assist-card-sequences.json, which the card plays (cardSequences.test.ts): each message comes to the card
        // with every field the file gives it (but `seq`, and an error's words, which are the app's), Go deeper's kind and a
        // new question while I speak included; better_ready doesn't (the card keeps what it has, as the file says).
        let file: Value = serde_json::from_str(include_str!("../../../../docs/v2/assist-card-sequences.json")).unwrap();
        let mut types = HashSet::new();
        for list in ["sequences", "deeper_sequences"] {
            for sequence in file[list].as_array().unwrap() {
                for step in sequence["steps"].as_array().unwrap() {
                    let sent = &step["message"];
                    let (_, message) = crate::assist::protocol::parse(&sent.to_string()).unwrap_or_else(|| panic!("{}: {sent}", sequence["name"]));
                    let Some(card) = relay_message(&message, None) else {
                        assert_eq!(sent["type"], "better_ready", "{}", sequence["name"]);
                        continue;
                    };
                    for (field, value) in sent.as_object().unwrap() {
                        if field == "seq" || (sent["type"] == "error" && field == "message") {
                            continue;
                        }
                        assert_eq!(&card[field], value, "{}: {field} of {}", sequence["name"], sent["type"]);
                    }
                    types.insert(format!("{}{}", sent["type"].as_str().unwrap(), sent["kind"].as_str().map(|k| format!(" {k}")).unwrap_or_default()));
                }
            }
        }
        for played in ["suggestion_start deeper", "suggestion_end", "new_question", "token"] {
            assert!(types.contains(played), "{played}");
        }
    }

    #[test]
    fn a_screen_answer_reaches_the_card_and_each_screen_error_has_the_app_s_line() {
        use crate::assist::protocol::{CodeBlock, ScreenAnswer};
        let answer = ScreenAnswer {
            suggestion_id: "1f3a-9".into(),
            intent: "explain".into(),
            say: "It loads the ⟦user⟧.".into(),
            place: None,
            plan: vec![],
            code: vec![CodeBlock { language: "php".into(), code: "return view('x');".into(), file_hint: Some("app/x.php".into()), note: None }],
            open_next: None,
            scroll_down: false,
            estimate: None,
            looks_left: Some(3),
            edits: vec![],
            truncated: false,
        };
        let sent = relay_message(&ServerMessage::ScreenAnswer(Box::new(answer)), None).unwrap();
        assert_eq!((sent["type"].as_str(), sent["suggestion_id"].as_str(), sent["looks_left"].as_u64()), (Some("screen_answer"), Some("1f3a-9"), Some(3)));
        let error = |code: &str| RelayError { code: code.into(), message: "RELAY TEXT".into(), retry: false, suggestion_id: None, in_reply_to: Some(15), fatal: false };
        for (code, said) in [
            ("frame_invalid", "That picture couldn't be read. Press Look at screen to take a new one."),
            ("frame_skipped", "Press Look at screen to send the window."),
            ("screen_help_limit", "You've used this month's screen looks."),
            ("screen_help_unavailable", "Screen help isn't available yet."),
            ("nothing_to_answer", "Ask a question or pick a window first."),
            ("deeper_used_up", "Go deeper is used up for now. Plain looks still work."),
            ("deeper_unavailable_in_grace", "Go deeper is paused while you use your extra minutes. Plain looks still work."),
            ("deeper_locked", "Go deeper on the screen isn't in your plan."),
            ("folder_locked", "Connect project folder isn't in your plan."),
            ("screen_help_not_in_plan", "Screen help isn't in your plan."),
            ("screen_http_unavailable", "Screen help can't look at your screen on this connection."),
            ("project_too_large", "The pinned files are too large. Unpin some, then try again."),
            ("bad_message", "Screen help isn't available yet."),
            ("provider_timeout", "Screen help couldn't answer this time. Try again."),
        ] {
            let shown = screen_error_message(&error(code));
            assert_eq!((shown["type"].as_str(), shown["message"].as_str()), (Some("screen_error"), Some(said)), "{code}");
        }
        // A screen answer is kept for a window opened later, like the suggestions, in place of its first words.
        let mut card = Card::new(None, None);
        let delta = relay_message(&ServerMessage::SayDelta(crate::assist::protocol::SayDelta { suggestion_id: "1f3a-9".into(), text: "It loads".into(), reset: false }), None).unwrap();
        assert_eq!(delta, json!({"type": "say_delta", "suggestion_id": "1f3a-9", "text": "It loads"}));
        card.record(&delta);
        let reset = relay_message(&ServerMessage::SayDelta(crate::assist::protocol::SayDelta { suggestion_id: "1f3a-9".into(), text: "Again".into(), reset: true }), None).unwrap();
        card.record(&reset);
        assert_eq!(card.snapshot(chrono::Utc::now()).messages, vec![reset], "the reset attempt's words are gone");
        card.record(&sent);
        assert_eq!(card.snapshot(chrono::Utc::now()).messages, vec![sent]);
    }

    #[test]
    fn a_turn_taken_back_as_an_echo_never_goes_to_the_server_if_it_still_waits() {
        let now = Instant::now();
        let mut batch = TurnBatch::new(now);
        let echo = TurnRow::of("as-1", &turn("m-4", Channel::Me, "can you send me the report", true)).unwrap();
        let other = TurnRow::of("as-1", &turn("o-5", Channel::Other, "Can you send me the report?", true)).unwrap();
        let older = TurnRow::of("as-1", &turn("m-2", Channel::Me, "can you send me the report", true)).unwrap();
        batch.push(older.clone());
        batch.push(echo.clone());
        batch.push(other.clone());
        // Matched by channel and words, newest first: the start time on the card's clock is not compared.
        assert!(batch.withdraw("me", " can you send me the report "));
        assert!(!batch.withdraw("other", "something else"));
        assert_eq!(batch.take(now), vec![older, other], "the newest of the two went");
    }

    #[test]
    fn the_card_hears_its_session_started_before_the_relay_is_ready() {
        // Owner report: "Live Assist is on for this call" for minutes with no card, which drew nothing until the relay's
        // `ready`. The app says the session started, so the card is on from the start.
        // Free asked for Balanced and got Fast: the card says the mode the server chose.
        let free = super::super::session::AssistStarted { session_id: "as-1".into(), auto_saved: false, mode: "fast".into(), allowed_modes: vec!["fast".into()], seconds_left: Some(900), practice: false };
        let at = DateTime::parse_from_rfc3339("2026-12-19T10:00:00Z").unwrap().with_timezone(&Utc);
        let named = Named { title: Some("Kestrel Foods call".into()), source_app: Some("whatsapp".into()), started_at: at, prep_id: Some("01JPREP".into()), opening: None, language_help: None };
        let [started, budget] = at_start(&free, Some("interview"), &named, budget_message(Some(900), Some(900)));
        assert_eq!(started, json!({"type": "started", "session_id": "as-1", "practice": false, "mode": "fast", "allowed_modes": ["fast"], "meeting_type": "interview",
            "title": "Kestrel Foods call", "source_app": "whatsapp", "started_at": "2026-12-19T10:00:00+00:00", "prep_id": "01JPREP"}));
        assert_eq!(budget["type"], "budget", "the card is on first, then the time left");
        let used_up = super::super::session::AssistStarted { mode: "captions_only".into(), allowed_modes: vec![], ..free };
        let unnamed = Named { title: None, source_app: None, started_at: at, prep_id: None, opening: None, language_help: None };
        // A practice that rehearses its opening first carries it (V23-23); a call's never does.
        let rehearsing = Named { opening: Some("Hi everyone, a quick update.".into()), ..unnamed.clone() };
        assert_eq!(started_message(&used_up, None, &rehearsing)["opening"], "Hi everyone, a quick update.");
        assert!(started_message(&used_up, None, &unnamed).get("opening").is_none());
        let roman = Named { language_help: Some("roman_urdu".into()), ..unnamed.clone() };
        assert_eq!(started_message(&used_up, None, &roman)["language_help"], "roman_urdu");
        assert!(started_message(&used_up, None, &unnamed).get("language_help").is_none());
        assert_eq!(started_message(&used_up, None, &unnamed)["mode"], "captions_only");
        assert_eq!(started_message(&used_up, None, &unnamed)["meeting_type"], Value::Null);
        assert_eq!(started_message(&used_up, None, &unnamed)["title"], Value::Null);
        // A window opened later reads it back first, before the relay has said anything.
        let mut card = Card::new(None, None);
        card.record(&started);
        assert_eq!(card.snapshot(Utc::now()).messages, vec![started]);
    }

    #[test]
    fn a_practice_question_and_its_done_reach_the_card_and_the_question_goes_with_the_turns() {
        // V23-08: the card shows the question to answer, then Practice done.
        let question: ServerMessage = serde_json::from_value(json!({"type": "practice_question", "question_id": "pq-1", "turn_id": "q-1", "index": 2, "total": 8, "text": "Why this role?"})).unwrap();
        let shown = relay_message(&question, Some("interview")).unwrap();
        assert_eq!((shown["type"].clone(), shown["index"].clone(), shown["total"].clone(), shown["text"].clone()), (json!("practice_question"), json!(2), json!(8), json!("Why this role?")));
        let done: ServerMessage = serde_json::from_value(json!({"type": "practice_done", "asked": 8})).unwrap();
        assert_eq!(relay_message(&done, None).unwrap(), json!({"type": "practice_done", "asked": 8}));
        // The server's turns (contract 1.9.0-h): Them's, named by its question_id, marked as a question.
        let ServerMessage::PracticeQuestion(question) = question else { unreachable!() };
        let row = TurnRow::practice_question(&question, 12_500);
        assert_eq!(serde_json::to_value(&row).unwrap(), json!({"client_ref": "pq-1", "channel": "other", "start_ms": 12500, "end_ms": 12500, "text": "Why this role?", "is_question": true}));
        // A caption's turn says nothing of questions.
        let said = TurnRow::of("as-1", &turn("m-1", Channel::Me, "Because I like it.", true)).unwrap();
        assert!(serde_json::to_value(&said).unwrap().get("is_question").is_none());
        // Sent once, however often the relay repeats it.
        let mut batch = TurnBatch::new(Instant::now());
        batch.push(row.clone());
        batch.push(row);
        assert_eq!(batch.take(Instant::now()).len(), 1);
    }

    #[test]
    fn the_app_s_own_messages_have_the_card_s_shapes() {
        assert_eq!(turn_message(&turn("o-3", Channel::Other, "When can you start?", true)), json!({"type": "turn", "turn_id": "o-3", "channel": "other", "text": "When can you start?", "final": true}));
        assert_eq!(budget_message(Some(600), None), json!({"type": "budget", "seconds_left": 600, "seconds_total": null}));
        assert_eq!(ended_message("closed", None), json!({"type": "ended", "reason": "closed", "message": null}));
        let started = Instant::now();
        let budget = Budget { left_at_start: Some(100), total: Some(36_000), started };
        assert_eq!(budget.message(started + Duration::from_secs(30))["seconds_left"], 70);
        assert_eq!(budget.message(started + Duration::from_secs(300))["seconds_left"], 0, "never below zero");
        // A token refresh says what is left now.
        let later = started + Duration::from_secs(600);
        let plan = crate::net::models::AssistPlanDto { modes: vec![], seconds_left: Some(5_000), seconds_total: None };
        let renewed = budget.renewed(&plan, later);
        assert_eq!(renewed.message(later + Duration::from_secs(10)), json!({"type": "budget", "seconds_left": 4990, "seconds_total": 36000}));
        let silent = crate::net::models::AssistPlanDto { modes: vec![], seconds_left: None, seconds_total: None };
        assert_eq!(budget.renewed(&silent, later).message(later)["seconds_left"], 0, "a refresh without a plan changes nothing");
    }

    #[test]
    fn a_window_opened_mid_session_reads_the_session_back_compactly() {
        let mut card = Card::new(Some("interview".into()), Some("full".into()));
        card.record(&json!({"type": "ready", "session_id": "as-1"}));
        for text in ["Use ", "the ", "dispute."] {
            card.record(&json!({"type": "token", "suggestion_id": "s1", "text": text}));
        }
        card.record(&json!({"type": "turn", "turn_id": "o-1", "channel": "other", "text": "Hi", "final": false}));
        card.record(&json!({"type": "suggestion_end", "suggestion_id": "s1", "status": "done"}));
        let now = Utc::now();
        card.mute(60, now);
        let snap = card.snapshot(now);
        let kinds: Vec<&str> = snap.messages.iter().filter_map(|m| m["type"].as_str()).collect();
        assert_eq!(kinds, ["ready", "token", "turn", "suggestion_end"], "a finished suggestion's tokens are one");
        assert_eq!(snap.messages[1]["text"], "Use the dispute.");
        assert_eq!((snap.hint_level.as_str(), snap.meeting_type.as_deref()), ("full", Some("interview")));
        assert!(snap.muted_until.is_some() && card.quiet(now));
        assert!(!card.quiet(now + chrono::Duration::seconds(61)), "the mute ends");
        assert_eq!(card.snapshot(now + chrono::Duration::seconds(61)).muted_until, None);
        for i in 0..(MAX_KEPT + 5) {
            card.record(&json!({"type": "turn", "turn_id": format!("o-{i}"), "channel": "other", "text": "x", "final": true}));
        }
        let snap = card.snapshot(now);
        assert_eq!(snap.messages.len(), MAX_KEPT);
        assert_eq!(snap.messages[0]["type"], "ready", "the first ready stays");
        // Show on my phone: its latest state alone, kept however long the call goes on.
        card.record(&json!({"type": "companion", "offered": true, "connected": false}));
        card.record(&json!({"type": "companion", "offered": true, "connected": true}));
        for i in 0..(MAX_KEPT + 5) {
            card.record(&json!({"type": "turn", "turn_id": format!("p-{i}"), "channel": "other", "text": "x", "final": true}));
        }
        let snap = card.snapshot(now);
        let phone: Vec<&Value> = snap.messages.iter().filter(|m| m["type"] == "companion").collect();
        assert_eq!(phone, [&json!({"type": "companion", "offered": true, "connected": true})]);
        // Turned off for the call: kept as long, once.
        card.record(&companion_off_message());
        card.record(&companion_off_message());
        for i in 0..(MAX_KEPT + 5) {
            card.record(&json!({"type": "turn", "turn_id": format!("q-{i}"), "channel": "other", "text": "x", "final": true}));
        }
        let snap = card.snapshot(now);
        assert_eq!(snap.messages.iter().filter(|m| m["type"] == "companion_off").count(), 1);
        assert_eq!(snap.messages.iter().filter(|m| m["type"] == "companion").count(), 1);
        assert_eq!((snap.messages.len(), snap.messages[0]["type"].as_str()), (MAX_KEPT, Some("ready")));
        // Turned on again: forgotten, so a card opened after it follows its own flags; the rest stays.
        card.forget("companion_off");
        let again = card.snapshot(now);
        assert_eq!(again.messages.iter().filter(|m| m["type"] == "companion_off").count(), 0);
        assert_eq!(again.messages.len(), MAX_KEPT - 1);
        assert_eq!(again.messages[0]["type"], "ready");
        assert_eq!(again.messages.iter().filter(|m| m["type"] == "companion").count(), 1);
    }

    #[test]
    fn your_notes_stay_on_a_long_card_for_a_window_opened_offline() {
        let mut card = Card::new(None, None);
        card.record(&json!({"type": "started", "session_id": "s1"}));
        card.record(&json!({"type": "notes", "opening": "Hi Bilal.", "intro": null, "stories": [], "ask": []}));
        for i in 0..(MAX_KEPT + 5) {
            card.record(&json!({"type": "turn", "turn_id": format!("o-{i}"), "channel": "other", "text": "x", "final": true}));
        }
        card.record(&offline_message(true));
        let snap = card.snapshot(Utc::now());
        assert_eq!(snap.messages.len(), MAX_KEPT);
        assert_eq!(snap.messages[0]["type"], "notes", "the notes stay; the oldest others go");
        assert_eq!(snap.messages.last(), Some(&json!({"type": "offline", "on": true})));
    }

    #[test]
    fn the_first_ready_stays_after_your_notes_on_a_long_card() {
        let mut card = Card::new(Some("interview".into()), None);
        card.record(&json!({"type": "started", "session_id": "s1"}));
        card.record(&json!({"type": "notes", "opening": "Hi Bilal.", "intro": null, "stories": [], "ask": []}));
        card.record(&json!({"type": "ready", "session_id": "s1", "resumed": false}));
        for i in 0..(MAX_KEPT + 5) {
            card.record(&json!({"type": "turn", "turn_id": format!("o-{i}"), "channel": "other", "text": "x", "final": true}));
        }
        let snap = card.snapshot(Utc::now());
        assert_eq!(snap.messages.len(), MAX_KEPT);
        let kinds: Vec<&str> = snap.messages.iter().take(3).filter_map(|m| m["type"].as_str()).collect();
        assert_eq!(kinds, ["notes", "ready", "turn"], "a reopened card still finds its session; the oldest turns went");
        assert_eq!(snap.messages[1]["session_id"], "s1");
        assert_eq!(snap.messages.last().unwrap()["turn_id"], format!("o-{}", MAX_KEPT + 4));
    }

    #[test]
    fn your_notes_are_the_opening_or_introduction_three_stories_and_the_questions_to_ask() {
        let result = json!({
            "opening": "  Hi Bilal. Quick update.  ",
            "intro": "",
            "stories": [
                {"title": "Checkout rebuild", "situation": "Slow pages", "action": "Rewrote it", "result": "Sales up 12%"},
                {"title": "Hiring", "action": "Ran the interviews"},
                {"title": "  ", "result": "a story without a title is left out"},
                {"title": "Migration", "situation": "Old servers"},
                {"title": "Fourth", "result": "never shown"},
            ],
            "ask_them": ["What does success look like?", " ", "Who else decides?", "3", "4", "5", "6"],
            "questions": [{"q": "Not part of the notes", "answer": "x"}],
        });
        let notes = notes_message(&result).unwrap();
        assert_eq!(notes["type"], "notes");
        assert_eq!(notes["opening"], "Hi Bilal. Quick update.");
        assert_eq!(notes["intro"], Value::Null);
        assert_eq!(
            notes["stories"],
            json!([
                {"title": "Checkout rebuild", "line": "Sales up 12%"},
                {"title": "Hiring", "line": "Ran the interviews"},
                {"title": "Migration", "line": "Old servers"},
            ])
        );
        assert_eq!(notes["ask"], json!(["What does success look like?", "Who else decides?", "3", "4", "5"]));
        // An interview's introduction; a very long line is cut.
        let long = "a".repeat(NOTES_LINE_CHARS + 50);
        let interview = notes_message(&json!({"intro": long})).unwrap();
        assert_eq!(interview["intro"].as_str().unwrap().chars().count(), NOTES_LINE_CHARS);
        assert_eq!((interview["stories"].clone(), interview["ask"].clone()), (json!([]), json!([])));
        // Nothing to note: no notes.
        assert_eq!(notes_message(&json!({"summary": "x", "stories": [{"title": " "}], "ask_them": [""]})), None);
    }

    #[test]
    fn the_card_hears_the_other_side_unheard_the_connection_down_and_headphones_in_words_of_its_own() {
        assert_eq!(other_silent_message(true), json!({"type": "other_silent", "on": true, "can_retry": cfg!(target_os = "macos")}));
        assert_eq!(offline_message(false), json!({"type": "offline", "on": false}));
        assert_eq!(headphones_message(), json!({"type": "headphones"}));
    }

    #[test]
    fn a_resumed_connection_drops_the_suggestion_that_was_streaming() {
        let mut card = Card::new(None, None);
        card.record(&json!({"type": "ready", "resumed": false}));
        card.record(&json!({"type": "suggestion_start", "suggestion_id": "s1"}));
        card.record(&json!({"type": "token", "suggestion_id": "s1", "text": "Done."}));
        card.record(&json!({"type": "suggestion_end", "suggestion_id": "s1", "status": "done"}));
        card.record(&json!({"type": "suggestion_start", "suggestion_id": "s2"}));
        card.record(&json!({"type": "skip", "suggestion_id": "s2"}));
        card.record(&json!({"type": "suggestion_start", "suggestion_id": "s3"}));
        card.record(&json!({"type": "token", "suggestion_id": "s3", "text": "Half"}));
        card.record(&json!({"type": "ready", "resumed": true}));
        let ids: Vec<String> = card.snapshot(Utc::now()).messages.iter().filter_map(|m| m["suggestion_id"].as_str().map(str::to_string)).collect();
        assert!(!ids.contains(&"s3".to_string()), "s3 was streaming when the connection dropped: {ids:?}");
        assert!(ids.contains(&"s1".to_string()) && ids.contains(&"s2".to_string()), "finished ones stay: {ids:?}");
    }

    #[test]
    fn final_turns_go_every_5_s_or_10_at_a_time_never_twice() {
        let start = Instant::now();
        let mut batch = TurnBatch::new(start);
        assert!(TurnRow::of("as-1", &turn("o-1", Channel::Other, "Hi", false)).is_none(), "partials stay on the card");
        let row = |n: usize| TurnRow::of("as-1", &turn(&format!("o-{n}"), Channel::Other, "Hi", true)).unwrap();
        assert_eq!(row(1).client_ref, "o-1", "the relay's turn_id itself");
        let mine = TurnRow::of("as-1", &turn("m-4", Channel::Me, "Sure.", true)).unwrap();
        assert_eq!(mine.client_ref, "as-1:m-4", "the app's own ref");
        assert!(!batch.push(row(1)));
        assert!(!batch.push(row(1)), "the same turn waits once");
        assert!(!batch.due(start + Duration::from_secs(4)));
        assert!(batch.due(start + BATCH_EVERY));
        let sent = batch.take(start + BATCH_EVERY);
        assert_eq!(sent.len(), 1);
        batch.accepted(&sent);
        assert!(!batch.push(row(1)), "an accepted turn is never sent again");
        assert!(batch.is_empty());
        let full = (2..=11).map(|n| batch.push(row(n))).collect::<Vec<_>>();
        assert_eq!(full.last(), Some(&true), "ten wait: a batch goes now");
        let later = start + Duration::from_secs(6);
        assert!(batch.due(later));
        let ten = batch.take(later);
        assert_eq!(ten.len(), BATCH_SIZE);
        batch.push(row(12));
        batch.failed(ten);
        let again = batch.take(later + BATCH_EVERY);
        assert_eq!(again.first().map(|r| r.client_ref.as_str()), Some("o-2"), "a failed batch goes first");
        assert_eq!(serde_json::to_value(&again[0]).unwrap(), json!({"client_ref": "o-2", "channel": "other", "start_ms": 1000, "end_ms": 2500, "text": "Hi"}));
        assert!(!format!("{:?}", again[0]).contains("Hi"), "the words stay out of logs");
    }
}
