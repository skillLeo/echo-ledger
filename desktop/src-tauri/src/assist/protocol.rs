//! The relay's WebSocket messages (docs/API_ASSIST.md 1.9.0-g "WebSocket (relay)", with the exact shapes of
//! services/assist-relay's protocol). One JSON object per text frame, named by `type`, with a per-direction `seq`.
//!
//! Turns, documents, the brief and suggestion text are what people said and wrote: no `Debug` here prints them, so a
//! stray `{:?}` can never put call content in a log.

use std::fmt;

use serde::{Deserialize, Serialize};

/// What asked for a suggestion (1.9.0-f): the other person's turn (`answer`), the app's requests (`help_now`,
/// `regenerate`, `shorter`, `formal`, `detailed`, `humanize`, `translate`) or a Balanced draft's `upgrade`. A fallback after a provider failure
/// keeps the original kind and is recognised by `replaces`. A kind this app does not know yet is `Other`.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum SuggestionKind {
    #[default]
    Answer,
    HelpNow,
    Regenerate,
    Shorter,
    Formal,
    Detailed,
    Humanize,
    Translate,
    Upgrade,
    /// A screen help answer: its words come in `screen_answer`, never on the card's suggestion.
    ScreenHelp,
    /// Go deeper's answer (1.10.0): it replaces the one on the card from its first words.
    Deeper,
    #[serde(other)]
    Other,
}

/// How a suggestion ended (1.9.0-f): `done`; `cancelled` (the person kept talking, or `cancel`); `superseded`
/// (replaced, or a streamed answer refused after words were shown: its text leaves the card at once). A failure ends
/// with an `error` carrying the `suggestion_id` instead. Unknown is `Other`.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum EndStatus {
    #[default]
    Done,
    Cancelled,
    Superseded,
    #[serde(other)]
    Other,
}

/// Why the mode changed (1.9.0-f): spend reached the next step down, a refreshed token raised the budget, the plan
/// allows fewer modes, the session's assist seconds ran out, or the app asked for it. Unknown is `Other`.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum ModeReason {
    Budget,
    BudgetRestored,
    Plan,
    AssistTime,
    Requested,
    #[default]
    #[serde(other)]
    Other,
}

/// Which side said it: `me` (the person using EchoLedger) never starts a suggestion.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Channel {
    Me,
    Other,
}

/// The prep's brief, as `context_update.brief`.
#[derive(Clone, Default, PartialEq, Eq, Serialize)]
pub struct Brief {
    pub meeting_type: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub title: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub counterpart: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub company: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub goals: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub done: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub not_done: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub to_discuss: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub instructions: String,
    /// Me's name, for the opening update's hello (1.9.0-u); an older relay leaves it out.
    #[serde(skip_serializing_if = "String::is_empty")]
    pub me_name: String,
    /// What the client asked for: the scope and the dates (1.9.0-u).
    #[serde(skip_serializing_if = "String::is_empty")]
    pub client_expects: String,
}

/// `context_update.settings`: `mode` `fast` | `balanced` | `deep` | `max`; `hint_level` `keywords` | `outline` |
/// `full` | `natural`; `language_help` `off` | `urdu` | `roman_urdu` | `arabic`; `assist` `on` | `paused`; `thinking`
/// `less` | `medium` | `more` (1.9.0-s).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct Settings {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub mode: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub hint_level: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub language_help: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub assist: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub thinking: Option<String>,
    /// `marked` (1.9.0-t): the relay marks key words ⟦like this⟧ in `token` text; sent only to a relay whose `ready`
    /// says `key_words: true`, and only for card v2 (which tints them).
    #[serde(skip_serializing_if = "Option::is_none")]
    pub key_words: Option<String>,
    /// Practice (V23-23, 1.9.0-t): `gentle` | `real` | `tough`, how the relay asks (see `practice_next`).
    #[serde(skip_serializing_if = "Option::is_none")]
    pub practice_level: Option<String>,
    /// Practice: `en` | `ur`, the language of practice feedback's own words (the window's).
    #[serde(skip_serializing_if = "Option::is_none")]
    pub ui_language: Option<String>,
    /// `english` (the relay's default) | `roman_urdu` | `urdu` | `arabic` (1.9.0-t): the language of the whole answer;
    /// sent with the answer controls only.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub answer_language: Option<String>,
    /// What the app shows itself (1.10.1): [`APP_FEATURES`], in every settings send. A relay before it ignores it.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub app_features: Option<Vec<String>>,
}

/// `settings.app_features` (1.10.1): this app shows `upgrade_hint` as its own line, so a Go deeper the plan doesn't give
/// starts nothing (no Light answer in its place).
pub const APP_FEATURES: [&str; 1] = ["upgrade_hint"];

/// [`APP_FEATURES`] as the settings carry them.
pub fn app_features() -> Option<Vec<String>> {
    Some(APP_FEATURES.iter().map(|f| (*f).to_string()).collect())
}

#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct Document {
    pub id: String,
    pub title: String,
    pub text: String,
    /// `job_description` | `cv` | `client_requirements` | `work_status` | `other` (1.9.0-u); none: `other`.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub kind: Option<String>,
}

/// `context_update.prep` (1.9.0-t, to a relay whose `ready.features` has `prep`): what Get ready prepared. `pack` is
/// Your preparation; `questions` Me's prepared answers; `opening` a client or boss meeting's opening; `intro` an
/// interview's introduction.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct PrepContext {
    pub pack: String,
    pub questions: Vec<PreparedAnswer>,
    pub opening: String,
    pub intro: String,
}

/// One prepared answer: the question (at most 300 characters), Me's answer (1,500) and its type. Practice these again
/// (V23-23) reads them back from the card, so they also read.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PreparedAnswer {
    pub q: String,
    #[serde(default)]
    pub answer: String,
    #[serde(rename = "type", default, skip_serializing_if = "String::is_empty")]
    pub kind: String,
}

#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct Fact {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub id: Option<String>,
    pub text: String,
}

/// Everything about the call except the transcript; a field that is present replaces what the relay had.
#[derive(Clone, Default, PartialEq, Eq, Serialize)]
pub struct ContextUpdate {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub brief: Option<Brief>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub settings: Option<Settings>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub documents: Option<Vec<Document>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub memory: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub facts: Option<Vec<Fact>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub summary: Option<String>,
    /// Get ready's preparation (1.9.0-t), only to a relay that lists `prep` in its `ready.features`.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub prep: Option<PrepContext>,
}

impl ContextUpdate {
    /// What the relay holds after `later` arrives: every field `later` carries replaces this one's.
    pub fn merge(&mut self, later: &ContextUpdate) {
        if later.brief.is_some() {
            self.brief.clone_from(&later.brief);
        }
        if later.settings.is_some() {
            self.settings.clone_from(&later.settings);
        }
        if later.documents.is_some() {
            self.documents.clone_from(&later.documents);
        }
        if later.memory.is_some() {
            self.memory.clone_from(&later.memory);
        }
        if later.facts.is_some() {
            self.facts.clone_from(&later.facts);
        }
        if later.summary.is_some() {
            self.summary.clone_from(&later.summary);
        }
        if later.prep.is_some() {
            self.prep.clone_from(&later.prep);
        }
    }
}

/// One turn of the speech engine's text; partials and the final of a turn share `turn_id`.
#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct Turn {
    pub turn_id: String,
    pub channel: Channel,
    pub text: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub language: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub start_ms: Option<u64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub end_ms: Option<u64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub silence_ms: Option<u64>,
}

/// App → relay.
#[derive(Clone, PartialEq, Eq, Serialize)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum ClientMessage {
    ContextUpdate(Box<ContextUpdate>),
    TurnPartial(Turn),
    TurnFinal(Turn),
    HelpNow {
        #[serde(skip_serializing_if = "Option::is_none")]
        turn_id: Option<String>,
    },
    Regenerate {
        #[serde(skip_serializing_if = "Option::is_none")]
        suggestion_id: Option<String>,
    },
    Shorter {
        #[serde(skip_serializing_if = "Option::is_none")]
        suggestion_id: Option<String>,
    },
    Formal {
        #[serde(skip_serializing_if = "Option::is_none")]
        suggestion_id: Option<String>,
    },
    Detailed {
        #[serde(skip_serializing_if = "Option::is_none")]
        suggestion_id: Option<String>,
    },
    Humanize {
        #[serde(skip_serializing_if = "Option::is_none")]
        suggestion_id: Option<String>,
    },
    /// Go deeper (1.9.0-t): sent to a relay whose `ready.rewrites` lists it, and from card v2 on a plan without it (Free,
    /// which a 1.10.1 relay leaves out of its rewrites): the relay answers `upgrade_hint` and starts nothing.
    Deeper {
        #[serde(skip_serializing_if = "Option::is_none")]
        suggestion_id: Option<String>,
    },
    Translate {
        #[serde(skip_serializing_if = "Option::is_none")]
        suggestion_id: Option<String>,
        language: String,
    },
    Cancel {
        #[serde(skip_serializing_if = "Option::is_none")]
        suggestion_id: Option<String>,
    },
    /// Practice (V23-08): the next question (the first after `ready`, then the card's Next question). Only in a practice
    /// session; the relay answers `practice_question`, or `practice_done` once every question was asked.
    PracticeNext,
    /// Practice (V23-23): Me finished answering ("I'm done", or a pause after speaking); the relay answers
    /// `practice_feedback`. No `question_id`: the latest question. Only to a relay that lists `practice_feedback`.
    PracticeAnswered {
        #[serde(skip_serializing_if = "Option::is_none")]
        question_id: Option<String>,
    },
    /// Practice: the same question again (`practice_question` with the next `attempt`, no model call).
    PracticeRetry,
    /// Practice: Me answered in Urdu or Roman Urdu; the relay answers `practice_english`, simple first-person English.
    PracticeInEnglish {
        #[serde(skip_serializing_if = "Option::is_none")]
        question_id: Option<String>,
    },
    /// The person is speaking (`on`) or stopped (V23-25): no words, only while `ready.features` lists `me_speaking`. The
    /// relay never swaps the card's text meanwhile; an `on` holds a few seconds unless refreshed.
    MeSpeaking {
        on: bool,
    },
    TokenRefresh {
        token: String,
    },
    /// Screen help: one frame of the window the person picked (or none: code asked for without a window) and the
    /// question. Sent only to a relay whose `ready.features` has `screen_help` ([`Ready::takes_screen_help`]).
    ScreenHelp(Box<ScreenHelp>),
    /// Show on my phone (1.10.4, V23-33): the person's phone may follow this session (`on`), and with
    /// `allow_companion_actions` press Help me now and the card's chips; `on: false` closes the phone's view at once.
    /// Sent only to a relay whose `ready.features` lists `companion`; the relay answers `companion`.
    CompanionOffer {
        on: bool,
        allow_companion_actions: bool,
    },
}

/// `screen_help` (services/assist-relay/PROTOCOL.md `screen_help`): one picture of the window the person picked (none
/// for a question that needs no screen) and the question. The relay answers with `suggestion_start` (kind
/// `screen_help`), one `screen_answer` and `suggestion_end`.
#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct ScreenHelp {
    /// Absent: the line `turn_id` names, else the other side's latest line, else "explain what's on the screen".
    #[serde(skip_serializing_if = "Option::is_none")]
    pub question: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub turn_id: Option<String>,
    /// `auto` | `explain` | `change` | `write`.
    pub intent: String,
    /// `tap` (Look at screen, its shortcut, Help me now) | `auto` (the other side's words pointed at the screen).
    pub trigger: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub frame: Option<ScreenFrame>,
    /// The connected project folder: `connected` lets the answer carry `edits`; `files` are the ones the person pinned.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub project: Option<ScreenProject>,
    /// Go deeper on a screen answer (V23-16): the same picture again on the plan's Go deeper model, counted as one Go
    /// deeper. Left out when false.
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub deeper: bool,
}

/// `screen_help.project`: at most 8 files and 48 KB of text in all.
#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct ScreenProject {
    pub connected: bool,
    pub files: Vec<ScreenFile>,
}

#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct ScreenFile {
    pub path: String,
    pub text: String,
}

/// The window's picture: `media_type` `image/jpeg` | `image/png`, `data` base64, the window's name (`source`) and
/// whose screen it shows (`screen_of` `me` | `other`).
#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct ScreenFrame {
    pub media_type: String,
    pub data: String,
    pub width: u32,
    pub height: u32,
    pub source: String,
    pub screen_of: String,
}

/// The size only: never the picture or the window's name.
impl fmt::Debug for ScreenFrame {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "ScreenFrame({}, {}x{}, <{} chars>)", self.media_type, self.width, self.height, self.data.len())
    }
}

impl ClientMessage {
    pub fn kind(&self) -> &'static str {
        match self {
            Self::ContextUpdate(_) => "context_update",
            Self::TurnPartial(_) => "turn_partial",
            Self::TurnFinal(_) => "turn_final",
            Self::HelpNow { .. } => "help_now",
            Self::Regenerate { .. } => "regenerate",
            Self::Shorter { .. } => "shorter",
            Self::Formal { .. } => "formal",
            Self::Detailed { .. } => "detailed",
            Self::Humanize { .. } => "humanize",
            Self::Deeper { .. } => "deeper",
            Self::Translate { .. } => "translate",
            Self::Cancel { .. } => "cancel",
            Self::PracticeNext => "practice_next",
            Self::PracticeAnswered { .. } => "practice_answered",
            Self::PracticeRetry => "practice_retry",
            Self::PracticeInEnglish { .. } => "practice_in_english",
            Self::MeSpeaking { .. } => "me_speaking",
            Self::TokenRefresh { .. } => "token_refresh",
            Self::ScreenHelp(_) => "screen_help",
            Self::CompanionOffer { .. } => "companion_offer",
        }
    }

    /// The frame for the socket: the message with this direction's `seq`.
    pub fn frame(&self, seq: u64) -> String {
        let mut value = serde_json::to_value(self).unwrap_or_default();
        if let Some(object) = value.as_object_mut() {
            object.insert("seq".into(), seq.into());
        }
        value.to_string()
    }
}

/// The type only: never the words, the brief, the documents or a token.
impl fmt::Debug for ClientMessage {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "ClientMessage({})", self.kind())
    }
}

/// `ready`: the first message on every connection.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct Ready {
    #[serde(default)]
    pub protocol: u32,
    #[serde(default)]
    pub session_id: String,
    /// `fast` | `balanced` | `deep` | `max` | `captions_only`.
    #[serde(default)]
    pub mode: String,
    /// The mode the app asked for (`balanced` until `context_update.settings.mode` says otherwise).
    #[serde(default)]
    pub requested_mode: String,
    #[serde(default)]
    pub allowed_modes: Vec<String>,
    #[serde(default)]
    pub expires_at: Option<String>,
    #[serde(default)]
    pub resumed: bool,
    #[serde(default)]
    pub practice: bool,
    #[serde(default)]
    pub limits: Option<Limits>,
    /// The thinking level and each level's wait (1.9.0-s); none from a relay before it.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub thinking: Option<Box<Thinking>>,
    /// The rewrites this relay takes (1.9.0-t: `shorter`, `detailed`, `deeper`…); none from a relay before it. A card
    /// shows a rewrite's button only when it is listed, and the app sends `deeper` only then.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub rewrites: Option<Vec<String>>,
    /// The relay marks key words when asked (1.9.0-t: `settings.key_words: "marked"`); none from an older relay.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub key_words: Option<bool>,
    /// What this relay takes beyond protocol 1 (`me_speaking`, `go_deeper`…); none from an older relay.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub features: Option<Vec<String>>,
}

impl Ready {
    /// The relay lists `feature` in its `features`.
    pub fn lists(&self, feature: &str) -> bool {
        self.features.as_ref().is_some_and(|f| f.iter().any(|x| x == feature))
    }

    /// The plan has no Go deeper (Free, CA-A10): a relay that says the plan's limits (`plan_limits`, 1.10.1) leaves
    /// `deeper` out of its rewrites outside a practice. An older relay, or one without rewrites, says nothing of it.
    pub fn plan_without_deeper(&self) -> bool {
        self.lists("plan_limits") && !self.practice && self.rewrites.as_ref().is_some_and(|r| !r.iter().any(|x| x == "deeper"))
    }
}

/// `ready.thinking` and the `thinking` message (1.9.0-s): the level in use (`less` | `medium` | `more`), the model
/// that answers, and each level's expected time to the first words on the card.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct Thinking {
    #[serde(default)]
    pub level: String,
    #[serde(default)]
    pub model: String,
    #[serde(default)]
    pub first_words_ms: FirstWords,
}

/// Milliseconds to the first words at each level; `measured` once the relay has timed enough answers, else estimates.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct FirstWords {
    #[serde(default)]
    pub less: u64,
    #[serde(default)]
    pub medium: u64,
    #[serde(default)]
    pub more: u64,
    #[serde(default)]
    pub measured: bool,
}

/// `ready.limits`: the most the relay takes; the app paces its messages to `messages_per_second`.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct Limits {
    #[serde(default)]
    pub max_message_bytes: Option<usize>,
    #[serde(default)]
    pub max_turn_chars: Option<usize>,
    #[serde(default)]
    pub messages_per_second: Option<u32>,
}

/// A suggestion begins (1.9.0-e): `turn_id` is the `other` turn it answers, `speculative` that it started on a partial
/// and may be cancelled, `replaces` the suggestion it takes the place of on the card.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct SuggestionStart {
    pub suggestion_id: String,
    #[serde(default)]
    pub turn_id: Option<String>,
    #[serde(default)]
    pub kind: SuggestionKind,
    #[serde(default)]
    pub mode: String,
    #[serde(default)]
    pub model: String,
    #[serde(default)]
    pub speculative: bool,
    #[serde(default)]
    pub draft: bool,
    #[serde(default)]
    pub replaces: Option<String>,
}

#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Token {
    pub suggestion_id: String,
    pub text: String,
}

impl fmt::Debug for Token {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Token({}, <{} chars>)", self.suggestion_id, self.text.chars().count())
    }
}

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct SuggestionEnd {
    pub suggestion_id: String,
    #[serde(default)]
    pub status: EndStatus,
    #[serde(default)]
    pub model: String,
    #[serde(default)]
    pub latency: serde_json::Value,
    #[serde(default)]
    pub usage: serde_json::Value,
}

/// No reply needed: the suggestion it names ends without words; one that names none (the card's sequences) only says so.
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct Skip {
    #[serde(default)]
    pub suggestion_id: Option<String>,
    #[serde(default)]
    pub turn_id: Option<String>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct RelayError {
    pub code: String,
    #[serde(default)]
    pub message: String,
    #[serde(default)]
    pub retry: bool,
    #[serde(default)]
    pub suggestion_id: Option<String>,
    #[serde(default)]
    pub in_reply_to: Option<u64>,
    /// The relay closes the connection next.
    #[serde(default)]
    pub fatal: bool,
}

/// `fast` | `balanced` | `deep` | `max` | `captions_only`, the steps `max → deep → balanced → fast → captions_only`.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct ModeChanged {
    pub from: String,
    pub to: String,
    #[serde(default)]
    pub reason: ModeReason,
    /// The mode the app asked for, when the relay names it (1.9.0-f).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub requested: Option<String>,
}

/// `new_question` (1.10.0, while the app says `me_speaking`): the answer `suggestion_id` to the question `turn_id` starts
/// next, with `replaces: null`, and waits beside the answer on the card, which finishes.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct NewQuestion {
    pub suggestion_id: String,
    #[serde(default)]
    pub turn_id: Option<String>,
}

/// Relay → app. A type this app does not know yet is `Unknown` and is ignored.
#[derive(Clone, Debug, PartialEq, Deserialize)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum ServerMessage {
    Ready(Ready),
    SuggestionStart(SuggestionStart),
    Token(Token),
    SuggestionEnd(SuggestionEnd),
    /// A new question while I speak: its answer waits beside the card's.
    NewQuestion(NewQuestion),
    Skip(Skip),
    Error(RelayError),
    ModeChanged(ModeChanged),
    Thinking(Thinking),
    TokenRefreshed {
        expires_at: String,
    },
    ScreenAnswer(Box<ScreenAnswer>),
    /// The first words of a screen answer's Say, before its `screen_answer` (append them; the answer replaces them).
    SayDelta(SayDelta),
    /// Practice (V23-08): the question to answer now, as Them's turn.
    PracticeQuestion(PracticeQuestion),
    /// Practice: every question was asked (or practice stopped).
    PracticeDone(PracticeDone),
    /// Practice (V23-23): gentle feedback on Me's answer; no score, ever.
    PracticeFeedback(PracticeFeedback),
    /// Practice: Me's answer, said in Urdu, as simple first-person English.
    PracticeEnglish(PracticeEnglish),
    /// The plan stopped a Go deeper (1.10.1): a code the card says as one line.
    UpgradeHint(UpgradeHint),
    /// Show on my phone (1.10.4): whether the session is offered to the phone and whether the phone follows it now.
    Companion(Companion),
    #[serde(other)]
    Unknown,
}

/// `upgrade_hint` (1.10.1, V23-21): `code` `tier_locked` (the plan has no Go deeper, or not the `tier` asked for) or
/// `deeper_used_up` (this month's Go deeper is used up; `tier` would have answered). With `feature` (`screen_help`,
/// `project_folder`) the plan doesn't have that feature, and an `error tier_locked` follows. A code only: the app holds
/// the words. In an app that declares `upgrade_hint` ([`APP_FEATURES`]) nothing started for it.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct UpgradeHint {
    #[serde(default)]
    pub code: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub tier: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub feature: Option<String>,
}

/// `companion` (1.10.4, to the desktop): the session is offered to the person's phone (`companion_offer`) and the phone
/// follows it now. Sent after each offer, when the phone joins or leaves, and after `ready` on a reconnect while
/// offered.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct Companion {
    #[serde(default)]
    pub offered: bool,
    #[serde(default)]
    pub connected: bool,
}

/// `practice_question`: the question the person answers now (1-based `index` of `total`); `turn_id` is its Them turn.
#[derive(Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PracticeQuestion {
    #[serde(default)]
    pub question_id: String,
    #[serde(default)]
    pub turn_id: String,
    #[serde(default)]
    pub index: u32,
    #[serde(default)]
    pub total: u32,
    #[serde(default)]
    pub text: String,
    /// One of the person's prepared questions; a follow-up on their last answer; the same question again (2 or more).
    #[serde(default)]
    pub prepared: bool,
    #[serde(default)]
    pub follow_up: bool,
    #[serde(default)]
    pub attempt: u32,
}

/// The words stay out of logs.
impl fmt::Debug for PracticeQuestion {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "PracticeQuestion({}, {} of {}, <{} chars>)", self.question_id, self.index, self.total, self.text.chars().count())
    }
}

/// `practice_feedback`: one true good thing and one kind tip (in `settings.ui_language`), a better answer and one English
/// fix (in English), and the numbers the relay counted (words, words a minute, filler words); Me's prepared answer for
/// a prepared question, only now that Me has answered. There is no score.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PracticeFeedback {
    #[serde(default)]
    pub question_id: String,
    #[serde(default)]
    pub attempt: u32,
    #[serde(default)]
    pub good: String,
    #[serde(default)]
    pub tip: String,
    #[serde(default)]
    pub better_answer: String,
    #[serde(default)]
    pub english_fix: Option<String>,
    #[serde(default)]
    pub words: u32,
    #[serde(default)]
    pub wpm: Option<u32>,
    #[serde(default)]
    pub fillers: u32,
    #[serde(default)]
    pub prepared_answer: Option<String>,
}

/// The words stay out of logs.
impl fmt::Debug for PracticeFeedback {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "PracticeFeedback({}, attempt {}, {} words)", self.question_id, self.attempt, self.words)
    }
}

/// `practice_english`: Me's Urdu answer as simple first-person English.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PracticeEnglish {
    #[serde(default)]
    pub question_id: String,
    #[serde(default)]
    pub text: String,
}

impl fmt::Debug for PracticeEnglish {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "PracticeEnglish({}, <{} chars>)", self.question_id, self.text.chars().count())
    }
}

/// `practice_done`: how many questions were asked.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct PracticeDone {
    #[serde(default)]
    pub asked: u32,
}

/// The next words of a screen answer's Say; `reset`: the words so far are dropped (a new attempt) and these replace them.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SayDelta {
    pub suggestion_id: String,
    #[serde(default)]
    pub text: String,
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub reset: bool,
}

impl fmt::Debug for SayDelta {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "SayDelta({}, <{} chars>, reset: {})", self.suggestion_id, self.text.chars().count(), self.reset)
    }
}

/// `screen_answer` (between `suggestion_start` kind `screen_help` and `suggestion_end`): what to say (Natural, with
/// ⟦key words⟧), where a change goes, its plan, the code (one block per file), the next step, the time it needs and the
/// looks left.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct ScreenAnswer {
    pub suggestion_id: String,
    /// `explain` | `change` | `write`.
    #[serde(default)]
    pub intent: String,
    #[serde(default)]
    pub say: String,
    #[serde(default, rename = "where")]
    pub place: Option<String>,
    #[serde(default)]
    pub plan: Vec<PlanItem>,
    #[serde(default)]
    pub code: Vec<CodeBlock>,
    #[serde(default)]
    pub open_next: Option<String>,
    #[serde(default)]
    pub scroll_down: bool,
    #[serde(default)]
    pub estimate: Option<Estimate>,
    #[serde(default)]
    pub looks_left: Option<u32>,
    /// The changes to the connected folder, applied only by the person's Apply (only when the request said `connected`).
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub edits: Vec<Edit>,
    /// Cut at the model's longest answer: the code may be incomplete.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub truncated: bool,
}

/// One file of a change: `change` `new`, `+N lines` or `edit`.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PlanItem {
    pub file: String,
    #[serde(default)]
    pub change: String,
}

/// One block of code with Copy: its language (`text` when unknown), the code, the file it belongs in and a short note.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CodeBlock {
    #[serde(default)]
    pub language: String,
    #[serde(default)]
    pub code: String,
    #[serde(default)]
    pub file_hint: Option<String>,
    #[serde(default)]
    pub note: Option<String>,
}

/// A change's time for exact, tested code after the call.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct Estimate {
    pub min_minutes: u32,
    pub max_minutes: u32,
}

/// One edit to a file of the connected project: `find` (exact text found once; empty for a new file) becomes `replace`.
/// The app makes them from an answer's new files (the person's Apply writes them).
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Edit {
    pub path: String,
    #[serde(default)]
    pub find: String,
    #[serde(default)]
    pub replace: String,
}

/// The path only: never the code.
impl fmt::Debug for Edit {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Edit({}, new: {})", self.path, self.find.is_empty())
    }
}

/// The id and the sizes only: never what to say, the code or the files.
impl fmt::Debug for ScreenAnswer {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "ScreenAnswer({}, {}, say <{} chars>, {} blocks, {} files)", self.suggestion_id, self.intent, self.say.chars().count(), self.code.len(), self.plan.len())
    }
}

/// A frame from the relay: its `seq` and the message; none for a frame that is not a JSON object with a `type`.
pub fn parse(frame: &str) -> Option<(Option<u64>, ServerMessage)> {
    let value: serde_json::Value = serde_json::from_str(frame).ok()?;
    let seq = value.get("seq").and_then(serde_json::Value::as_u64);
    let message = serde_json::from_value(value).ok()?;
    Some((seq, message))
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    fn sent(message: &ClientMessage, seq: u64) -> serde_json::Value {
        serde_json::from_str(&message.frame(seq)).unwrap()
    }

    #[test]
    fn the_app_s_messages_have_the_relay_s_shapes_and_a_seq() {
        let turn = Turn { turn_id: "o-12".into(), channel: Channel::Other, text: "So what is your notice period?".into(), language: Some("en".into()), start_ms: Some(731_200), end_ms: Some(733_900), silence_ms: None };
        assert_eq!(
            sent(&ClientMessage::TurnFinal(turn.clone()), 7),
            json!({"type": "turn_final", "seq": 7, "turn_id": "o-12", "channel": "other", "text": "So what is your notice period?", "language": "en", "start_ms": 731200, "end_ms": 733900})
        );
        let partial = Turn { channel: Channel::Me, silence_ms: Some(140), end_ms: None, ..turn };
        assert_eq!(sent(&ClientMessage::TurnPartial(partial), 8)["channel"], "me");
        assert_eq!(sent(&ClientMessage::HelpNow { turn_id: None }, 9), json!({"type": "help_now", "seq": 9}));
        assert_eq!(sent(&ClientMessage::Translate { suggestion_id: Some("1f3a-7".into()), language: "urdu".into() }, 10), json!({"type": "translate", "seq": 10, "suggestion_id": "1f3a-7", "language": "urdu"}));
        assert_eq!(sent(&ClientMessage::Shorter { suggestion_id: None }, 11), json!({"type": "shorter", "seq": 11}));
        assert_eq!(sent(&ClientMessage::Cancel { suggestion_id: None }, 12), json!({"type": "cancel", "seq": 12}));
        assert_eq!(sent(&ClientMessage::TokenRefresh { token: "t2".into() }, 13), json!({"type": "token_refresh", "seq": 13, "token": "t2"}));
        // Show on my phone (1.10.4): both fields always said, so the relay's defaults never decide.
        assert_eq!(
            sent(&ClientMessage::CompanionOffer { on: true, allow_companion_actions: false }, 14),
            json!({"type": "companion_offer", "seq": 14, "on": true, "allow_companion_actions": false})
        );
        assert_eq!(ClientMessage::CompanionOffer { on: false, allow_companion_actions: true }.kind(), "companion_offer");
        let update = ClientMessage::ContextUpdate(Box::new(ContextUpdate {
            brief: Some(Brief { meeting_type: "interview".into(), title: "Backend role".into(), ..Brief::default() }),
            settings: Some(Settings { mode: Some("balanced".into()), ..Settings::default() }),
            facts: Some(vec![Fact { id: None, text: "Budget: 5,000 USD".into() }]),
            ..ContextUpdate::default()
        }));
        assert_eq!(
            sent(&update, 1),
            json!({"type": "context_update", "seq": 1, "brief": {"meeting_type": "interview", "title": "Backend role"}, "settings": {"mode": "balanced"}, "facts": [{"text": "Budget: 5,000 USD"}]})
        );
    }

    #[test]
    fn the_relay_s_messages_are_read_and_unknown_ones_ignored() {
        let (seq, ready) = parse(r#"{"type":"ready","seq":1,"protocol":1,"session_id":"01JS","mode":"balanced","requested_mode":"balanced","allowed_modes":["balanced","fast"],"expires_at":"2026-11-16T09:15:00+00:00","resumed":false,"practice":false,"limits":{"max_message_bytes":2097152}}"#).unwrap();
        assert_eq!(seq, Some(1));
        assert!(matches!(ready, ServerMessage::Ready(ref r) if r.mode == "balanced" && r.allowed_modes.len() == 2 && !r.resumed));
        let ServerMessage::Ready(ready) = ready else { unreachable!() };
        assert_eq!(ready.limits.and_then(|l| l.max_message_bytes), Some(2_097_152));
        let (_, start) = parse(r#"{"type":"suggestion_start","seq":2,"suggestion_id":"1f3a-7","turn_id":"o-12","kind":"answer","mode":"balanced","model":"m","speculative":true,"draft":true,"replaces":null}"#).unwrap();
        assert!(matches!(start, ServerMessage::SuggestionStart(ref s) if s.speculative && s.draft && s.kind == SuggestionKind::Answer));
        assert!(matches!(parse(r#"{"type":"token","seq":3,"suggestion_id":"1f3a-7","text":"Yes, I "}"#).unwrap().1, ServerMessage::Token(ref t) if t.text == "Yes, I "));
        let (_, end) = parse(r#"{"type":"suggestion_end","seq":4,"suggestion_id":"1f3a-7","status":"done","model":"m","latency":{"total_ms":702.5},"usage":{"output_tokens":31}}"#).unwrap();
        assert!(matches!(end, ServerMessage::SuggestionEnd(ref e) if e.status == EndStatus::Done && e.latency["total_ms"] == 702.5));
        assert!(matches!(parse(r#"{"type":"skip","seq":5,"suggestion_id":"x","turn_id":"o-1","latency":{},"usage":{}}"#).unwrap().1, ServerMessage::Skip(ref s) if s.suggestion_id.as_deref() == Some("x")));
        assert!(matches!(parse(r#"{"type":"skip","seq":6,"suggestion_id":null,"turn_id":"o-2"}"#).unwrap().1, ServerMessage::Skip(ref s) if s.suggestion_id.is_none()), "a skip that names no suggestion");
        let (_, error) = parse(r#"{"type":"error","seq":6,"code":"token_expired","message":"…","retry":false,"suggestion_id":null,"in_reply_to":null,"fatal":true}"#).unwrap();
        assert!(matches!(error, ServerMessage::Error(ref e) if e.code == "token_expired" && e.fatal));
        assert!(matches!(parse(r#"{"type":"mode_changed","seq":7,"from":"deep","to":"balanced","reason":"budget"}"#).unwrap().1, ServerMessage::ModeChanged(ref m) if m.to == "balanced"));
        assert!(matches!(parse(r#"{"type":"token_refreshed","seq":8,"expires_at":"x"}"#).unwrap().1, ServerMessage::TokenRefreshed { .. }));
        assert_eq!(parse(r#"{"type":"something_new","seq":9,"x":1}"#).unwrap().1, ServerMessage::Unknown);
        assert_eq!(parse(r#"{"type":"companion","seq":21,"offered":true,"connected":true}"#).unwrap().1, ServerMessage::Companion(Companion { offered: true, connected: true }));
        assert_eq!(parse(r#"{"type":"companion","seq":22}"#).unwrap().1, ServerMessage::Companion(Companion::default()), "what is missing is off");
        assert!(parse("not json").is_none());
        assert!(parse(r#"{"no":"type"}"#).is_none());
    }

    #[test]
    fn the_app_says_it_shows_the_upgrade_line_and_free_s_go_deeper_goes_as_the_deeper_rewrite() {
        let settings = Settings { mode: Some("fast".into()), app_features: app_features(), ..Settings::default() };
        let update = serde_json::to_value(ContextUpdate { settings: Some(settings), ..ContextUpdate::default() }).unwrap();
        assert_eq!(update["settings"], json!({"mode": "fast", "app_features": ["upgrade_hint"]}));
        assert!(serde_json::to_value(Settings::default()).unwrap().get("app_features").is_none(), "only when set");
        assert_eq!(sent(&ClientMessage::Deeper { suggestion_id: None }, 12), json!({"type": "deeper", "seq": 12}));
        assert!(!include_str!("protocol.rs").contains(&["Go", "Deeper {"].concat()), "one Go deeper message, the rewrite");
        // Free on a 1.10.1 relay: its limits said, no `deeper` among the rewrites, outside a practice.
        let ready = |value: serde_json::Value| serde_json::from_value::<Ready>(value).unwrap();
        assert!(ready(json!({"rewrites": ["shorter", "detailed"], "features": ["go_deeper", "plan_limits"]})).plan_without_deeper());
        assert!(!ready(json!({"rewrites": ["shorter", "deeper"], "features": ["go_deeper", "plan_limits"]})).plan_without_deeper(), "Pro, Business");
        assert!(!ready(json!({"rewrites": ["shorter"], "features": ["go_deeper"]})).plan_without_deeper(), "a relay before 1.10.1");
        assert!(!ready(json!({"features": ["go_deeper", "plan_limits"]})).plan_without_deeper(), "no rewrites said");
        assert!(!ready(json!({"rewrites": ["shorter"], "features": ["go_deeper", "plan_limits"], "practice": true})).plan_without_deeper(), "a practice");
        // The hint: its code and tier, a feature when the plan lacks one; an unknown field changes nothing.
        let (seq, hint) = parse(r#"{"type":"upgrade_hint","seq":33,"code":"deeper_used_up","tier":"standard","new":1}"#).unwrap();
        assert_eq!(seq, Some(33));
        assert_eq!(hint, ServerMessage::UpgradeHint(UpgradeHint { code: "deeper_used_up".into(), tier: Some("standard".into()), feature: None }));
        let (_, feature) = parse(r#"{"type":"upgrade_hint","seq":34,"code":"tier_locked","tier":"standard","feature":"project_folder"}"#).unwrap();
        assert!(matches!(feature, ServerMessage::UpgradeHint(ref h) if h.code == "tier_locked" && h.feature.as_deref() == Some("project_folder")));
    }

    #[test]
    fn the_answer_controls_of_1_9_0_s_are_sent_and_read() {
        assert_eq!(sent(&ClientMessage::Detailed { suggestion_id: None }, 3), json!({"type": "detailed", "seq": 3}));
        assert_eq!(sent(&ClientMessage::Humanize { suggestion_id: Some("s1".into()) }, 4), json!({"type": "humanize", "seq": 4, "suggestion_id": "s1"}));
        let settings = Settings { hint_level: Some("natural".into()), thinking: Some("more".into()), ..Settings::default() };
        assert_eq!(serde_json::to_value(settings).unwrap(), json!({"hint_level": "natural", "thinking": "more"}));
        for (kind, read) in [("detailed", SuggestionKind::Detailed), ("humanize", SuggestionKind::Humanize)] {
            let (_, m) = parse(&format!(r#"{{"type":"suggestion_start","suggestion_id":"s","kind":"{kind}"}}"#)).unwrap();
            assert!(matches!(m, ServerMessage::SuggestionStart(ref s) if s.kind == read), "{kind}");
        }
        let waits = r#"{"level":"less","model":"claude-haiku-5-5","first_words_ms":{"less":380,"medium":1500,"more":3000,"measured":false}}"#;
        let (_, ready) = parse(&format!(r#"{{"type":"ready","seq":1,"mode":"balanced","thinking":{waits}}}"#)).unwrap();
        let ServerMessage::Ready(ready) = ready else { panic!("{ready:?}") };
        let thinking = ready.thinking.unwrap();
        assert_eq!((thinking.level.as_str(), thinking.model.as_str(), thinking.first_words_ms.less, thinking.first_words_ms.measured), ("less", "claude-haiku-5-5", 380, false));
        let (_, told) = parse(&format!(r#"{{"type":"thinking","seq":5,{}"#, &waits[1..])).unwrap();
        assert!(matches!(told, ServerMessage::Thinking(ref t) if t.level == "less" && t.first_words_ms.more == 3000));
        let (_, old) = parse(r#"{"type":"ready","seq":1,"mode":"balanced"}"#).unwrap();
        assert!(matches!(old, ServerMessage::Ready(ref r) if r.thinking.is_none()), "a relay before 1.9.0-s");
    }

    #[test]
    fn the_1_9_0_f_fields_are_read() {
        // A fallback keeps the original kind and is recognised by `replaces`.
        let (_, start) = parse(r#"{"type":"suggestion_start","seq":2,"suggestion_id":"s2","turn_id":"o-12","kind":"answer","mode":"balanced","model":"m2","speculative":false,"draft":false,"replaces":"s1"}"#).unwrap();
        let ServerMessage::SuggestionStart(start) = start else { panic!("{start:?}") };
        assert_eq!((start.turn_id.as_deref(), start.kind, start.speculative, start.replaces.as_deref()), (Some("o-12"), SuggestionKind::Answer, false, Some("s1")));
        for (kind, read) in [
            ("answer", SuggestionKind::Answer),
            ("help_now", SuggestionKind::HelpNow),
            ("regenerate", SuggestionKind::Regenerate),
            ("shorter", SuggestionKind::Shorter),
            ("formal", SuggestionKind::Formal),
            ("translate", SuggestionKind::Translate),
            ("upgrade", SuggestionKind::Upgrade),
            ("deeper", SuggestionKind::Deeper),
            ("rewrite", SuggestionKind::Other),
        ] {
            let (_, m) = parse(&format!(r#"{{"type":"suggestion_start","suggestion_id":"s","kind":"{kind}"}}"#)).unwrap();
            assert!(matches!(m, ServerMessage::SuggestionStart(ref s) if s.kind == read), "{kind}");
        }
        for (status, read) in [("done", EndStatus::Done), ("cancelled", EndStatus::Cancelled), ("superseded", EndStatus::Superseded), ("complete", EndStatus::Other)] {
            let (_, m) = parse(&format!(r#"{{"type":"suggestion_end","suggestion_id":"s","status":"{status}"}}"#)).unwrap();
            assert!(matches!(m, ServerMessage::SuggestionEnd(ref e) if e.status == read), "{status}");
        }
        for (reason, read) in [("budget", ModeReason::Budget), ("budget_restored", ModeReason::BudgetRestored), ("plan", ModeReason::Plan), ("assist_time", ModeReason::AssistTime), ("requested", ModeReason::Requested), ("later", ModeReason::Other)] {
            let (_, m) = parse(&format!(r#"{{"type":"mode_changed","from":"deep","to":"balanced","reason":"{reason}"}}"#)).unwrap();
            assert!(matches!(m, ServerMessage::ModeChanged(ref c) if c.reason == read), "{reason}");
        }
        // Written back in the contract's words for the window.
        assert_eq!(serde_json::to_value(&start).unwrap()["kind"], "answer");
        assert_eq!(serde_json::to_value(EndStatus::Superseded).unwrap(), "superseded");
        assert_eq!(serde_json::to_value(ModeReason::AssistTime).unwrap(), "assist_time");
    }

    #[test]
    fn a_screen_help_request_has_the_relay_s_shape() {
        let frame = ScreenFrame { media_type: "image/jpeg".into(), data: "AAAA".into(), width: 1280, height: 800, source: "UserController.php - shop-admin - Visual Studio Code".into(), screen_of: "me".into() };
        let request = ScreenHelp { question: Some("Can you add an optional phone number to the signup?".into()), turn_id: None, intent: "auto".into(), trigger: "tap".into(), frame: Some(frame), project: None, deeper: false };
        assert_eq!(
            sent(&ClientMessage::ScreenHelp(Box::new(request.clone())), 15),
            json!({"type": "screen_help", "seq": 15, "question": "Can you add an optional phone number to the signup?", "intent": "auto", "trigger": "tap",
                   "frame": {"media_type": "image/jpeg", "data": "AAAA", "width": 1280, "height": 800, "source": "UserController.php - shop-admin - Visual Studio Code", "screen_of": "me"}})
        );
        // Code asked for with no window: no frame; always a press (`tap`), never sent on its own.
        let bare = ScreenHelp { frame: None, ..request.clone() };
        assert_eq!(sent(&ClientMessage::ScreenHelp(Box::new(bare)), 16)["trigger"], "tap");
        // A connected folder with the pinned files.
        let project = ScreenProject { connected: true, files: vec![ScreenFile { path: "routes/web.php".into(), text: "<?php".into() }] };
        let with = ScreenHelp { frame: None, project: Some(project), ..request.clone() };
        assert_eq!(sent(&ClientMessage::ScreenHelp(Box::new(with)), 17)["project"], json!({"connected": true, "files": [{"path": "routes/web.php", "text": "<?php"}]}));
        // Go deeper on the same picture: `deeper: true`, said only when asked.
        let deeper = ScreenHelp { deeper: true, ..request };
        assert_eq!(sent(&ClientMessage::ScreenHelp(Box::new(deeper)), 18)["deeper"], true);
    }

    #[test]
    fn a_screen_answer_is_read_as_the_relay_sends_it() {
        let (_, start) = parse(r#"{"type":"suggestion_start","seq":30,"suggestion_id":"1f3a-9","turn_id":null,"kind":"screen_help","mode":"balanced","model":"m","speculative":false,"draft":false,"replaces":null}"#).unwrap();
        assert!(matches!(start, ServerMessage::SuggestionStart(ref s) if s.kind == SuggestionKind::ScreenHelp));
        let (_, answer) = parse(r#"{"type":"screen_answer","seq":31,"suggestion_id":"1f3a-9","intent":"change",
            "say":"I'd add an optional ⟦phone⟧ rule.","where":"In app/Http/Controllers/UserController.php, in the store method.",
            "plan":[{"file":"app/Http/Controllers/UserController.php","change":"+2 lines"},{"file":"database/migrations/x.php","change":"new"}],
            "code":[{"language":"php","code":"'phone' => ['nullable']","file_hint":"app/Http/Controllers/UserController.php","note":"Validate the phone."}],
            "open_next":null,"scroll_down":false,"estimate":{"min_minutes":30,"max_minutes":60},"looks_left":59,
            "edits":[{"path":"app/Http/Controllers/UserController.php","find":"'email' => 1,","replace":"'email' => 1,\n'phone' => 2,"}]}"#).unwrap();
        let ServerMessage::ScreenAnswer(answer) = answer else { panic!("{answer:?}") };
        assert_eq!((answer.suggestion_id.as_str(), answer.intent.as_str(), answer.plan.len(), answer.looks_left), ("1f3a-9", "change", 2, Some(59)));
        assert_eq!(answer.place.as_deref(), Some("In app/Http/Controllers/UserController.php, in the store method."));
        assert_eq!(answer.code[0].file_hint.as_deref(), Some("app/Http/Controllers/UserController.php"));
        assert_eq!(answer.estimate, Some(Estimate { min_minutes: 30, max_minutes: 60 }));
        assert_eq!(answer.edits.len(), 1);
        assert_eq!(serde_json::to_value(&answer).unwrap()["where"], "In app/Http/Controllers/UserController.php, in the store method.", "written back in the relay's words");
        let (_, least) = parse(r#"{"type":"screen_answer","suggestion_id":"s","say":"Okay."}"#).unwrap();
        assert!(matches!(least, ServerMessage::ScreenAnswer(ref a) if a.code.is_empty() && a.place.is_none() && a.estimate.is_none() && !a.truncated));
        let (_, cut) = parse(r#"{"type":"screen_answer","suggestion_id":"s","say":"Okay.","truncated":true}"#).unwrap();
        assert!(matches!(cut, ServerMessage::ScreenAnswer(ref a) if a.truncated));
        // The Say's first words stream before the answer.
        let (_, delta) = parse(r#"{"type":"say_delta","seq":30,"suggestion_id":"1f3a-9","text":"This is the "}"#).unwrap();
        assert!(matches!(delta, ServerMessage::SayDelta(ref t) if t.suggestion_id == "1f3a-9" && t.text == "This is the " && !t.reset));
        let (_, reset) = parse(r#"{"type":"say_delta","suggestion_id":"1f3a-9","text":"Here","reset":true}"#).unwrap();
        assert!(matches!(reset, ServerMessage::SayDelta(ref t) if t.reset));
    }

    #[test]
    fn debug_output_never_shows_a_frame_or_an_answer() {
        let request = ClientMessage::ScreenHelp(Box::new(ScreenHelp {
            question: Some("SECRET-QUESTION".into()),
            turn_id: None,
            intent: "auto".into(),
            trigger: "tap".into(),
            frame: Some(ScreenFrame { media_type: "image/jpeg".into(), data: "SECRET-FRAME".into(), width: 1, height: 1, source: "SECRET-TITLE".into(), screen_of: "me".into() }),
            project: Some(ScreenProject { connected: true, files: vec![ScreenFile { path: "x".into(), text: "SECRET-FILE".into() }] }),
            deeper: true,
        }));
        let (_, answer) = parse(r#"{"type":"screen_answer","suggestion_id":"s","say":"SECRET-SAY","code":[{"language":"sql","code":"SECRET-CODE"}]}"#).unwrap();
        let frame = ScreenFrame { media_type: "image/png".into(), data: "SECRET".into(), width: 1, height: 1, source: "SECRET".into(), screen_of: "other".into() };
        let shown = format!("{request:?} {answer:?} {frame:?}");
        assert!(!shown.contains("SECRET"), "{shown}");
    }

    #[test]
    fn a_later_context_replaces_only_the_fields_it_carries() {
        let mut held = ContextUpdate { brief: Some(Brief { meeting_type: "boss".into(), ..Brief::default() }), memory: Some("old".into()), ..ContextUpdate::default() };
        held.merge(&ContextUpdate { settings: Some(Settings { mode: Some("fast".into()), ..Settings::default() }), memory: Some(String::new()), ..ContextUpdate::default() });
        assert_eq!(held.brief.as_ref().map(|b| b.meeting_type.as_str()), Some("boss"), "kept");
        assert_eq!(held.settings.as_ref().and_then(|s| s.mode.as_deref()), Some("fast"), "added");
        assert_eq!(held.memory.as_deref(), Some(""), "an empty field clears it, as on the relay");
    }

    #[test]
    fn practice_asks_with_practice_next_and_reads_its_question_and_done() {
        // V23-08: the relay's contract (services/assist-relay/PROTOCOL.md "practice_next", "practice_question").
        assert_eq!(sent(&ClientMessage::PracticeNext, 14), json!({"type": "practice_next", "seq": 14}));
        let (seq, question) = parse(r#"{"type":"practice_question","seq":40,"question_id":"pq-1f3a-9","turn_id":"q-1","index":1,"total":8,"text":"Tell me about a project you are proud of, and what your part in it was?"}"#).unwrap();
        assert_eq!(seq, Some(40));
        let ServerMessage::PracticeQuestion(question) = question else { panic!("a practice question") };
        assert_eq!((question.question_id.as_str(), question.turn_id.as_str(), question.index, question.total), ("pq-1f3a-9", "q-1", 1, 8));
        assert!(question.text.starts_with("Tell me about a project"));
        assert!(!format!("{question:?}").contains("project"), "its words never in a log");
        // Round trip: what the card hears is what the relay said.
        let back: serde_json::Value = serde_json::to_value(&question).unwrap();
        assert_eq!((back["question_id"].clone(), back["index"].clone(), back["total"].clone()), (json!("pq-1f3a-9"), json!(1), json!(8)));
        assert_eq!(parse(r#"{"type":"practice_done","seq":90,"asked":8}"#).unwrap().1, ServerMessage::PracticeDone(PracticeDone { asked: 8 }));
        // A relay that leaves a field out: its default, never a dropped message.
        assert!(matches!(parse(r#"{"type":"practice_done"}"#).unwrap().1, ServerMessage::PracticeDone(PracticeDone { asked: 0 })));
    }

    #[test]
    fn the_beginner_practice_reads_feedback_and_english_and_sends_its_kinds_and_prep() {
        // V23-23: PROTOCOL.md "practice_answered", "practice_feedback", "practice_english".
        let (_, feedback) = parse(r#"{"type":"practice_feedback","seq":52,"question_id":"pq-1f3a-9","attempt":1,"good":"Clear reason.","tip":"End with a result.","better_answer":"I led the move…","english_fix":"I am working there since 2024 -> I've worked there since 2024","words":84,"wpm":126,"fillers":2,"prepared_answer":null}"#).unwrap();
        let ServerMessage::PracticeFeedback(feedback) = feedback else { panic!("feedback") };
        assert_eq!((feedback.question_id.as_str(), feedback.attempt, feedback.words, feedback.wpm, feedback.fillers), ("pq-1f3a-9", 1, 84, Some(126), 2));
        assert!(!format!("{feedback:?}").contains("Clear"), "its words never in a log");
        let card = serde_json::to_value(&feedback).unwrap();
        assert_eq!((card["good"].clone(), card["english_fix"].as_str().is_some(), card.get("score")), (json!("Clear reason."), true, None));
        // A relay without the pace (no times on the turns): none, never a made-up number.
        let ServerMessage::PracticeFeedback(bare) = parse(r#"{"type":"practice_feedback","question_id":"pq-1","good":"g","tip":"t","better_answer":"b","words":10,"wpm":null,"fillers":0}"#).unwrap().1 else { panic!() };
        assert_eq!((bare.wpm, bare.english_fix, bare.prepared_answer), (None, None, None));
        let ServerMessage::PracticeEnglish(english) = parse(r#"{"type":"practice_english","seq":60,"question_id":"pq-1f3a-9","text":"I did sales for two years."}"#).unwrap().1 else { panic!("english") };
        assert_eq!(english.text, "I did sales for two years.");
        assert!(!format!("{english:?}").contains("sales"));
        assert_eq!(sent(&ClientMessage::PracticeRetry, 3), json!({"type": "practice_retry", "seq": 3}));
        // The level and the feedback's language are settings; Practice these again sends its questions as the prep.
        let settings = Settings { practice_level: Some("gentle".into()), ui_language: Some("ur".into()), ..Settings::default() };
        let prep = PrepContext { questions: vec![PreparedAnswer { q: "Why this company?".into(), answer: String::new(), kind: "prepared".into() }], ..PrepContext::default() };
        let update = sent(&ClientMessage::ContextUpdate(Box::new(ContextUpdate { settings: Some(settings), prep: Some(prep), ..ContextUpdate::default() })), 5);
        assert_eq!(update["settings"], json!({"practice_level": "gentle", "ui_language": "ur"}));
        assert_eq!(update["prep"], json!({"pack": "", "questions": [{"q": "Why this company?", "answer": "", "type": "prepared"}], "opening": "", "intro": ""}));
        // What the card sends for them reads back.
        let question: PreparedAnswer = serde_json::from_value(json!({"q": "Your weakness?"})).unwrap();
        assert_eq!((question.answer.as_str(), question.kind.as_str()), ("", ""));
    }

    #[test]
    fn debug_output_never_shows_words_or_tokens() {
        let turn = ClientMessage::TurnFinal(Turn { turn_id: "t".into(), channel: Channel::Other, text: "SECRET-TURN".into(), language: None, start_ms: None, end_ms: None, silence_ms: None });
        let refresh = ClientMessage::TokenRefresh { token: "SECRET-TOKEN".into() };
        let token = Token { suggestion_id: "s".into(), text: "SECRET-OUTPUT".into() };
        let shown = format!("{turn:?} {refresh:?} {token:?}");
        assert!(!shown.contains("SECRET"), "{shown}");
    }
}
