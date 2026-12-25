//! What goes in. Everything is plain data: a test call is a file with one input in each row, and what the relay sends is
//! this JSON: `{"in": "settled", "data": {...}}`. No result carries `seq`, `at_ms`, `rev` or a new fact's `id`: those are
//! the keeper's.
//!
//! A result says which exact text it was made from. If that text has changed since, the keeper drops the result, so a
//! late answer can never put an old number back on the screen.

use serde::{Deserialize, Serialize};

use serde_json::{Map, Value};

use crate::record::{Agreed, Card, Ear2, Fact, Say, Shown, Side, Sound};

#[derive(Clone, Serialize, Deserialize)]
#[serde(tag = "in", content = "data", rename_all = "snake_case")]
pub enum Input {
    // ---- the app
    /// Something about the call changed (section 6.4): only the fields that changed, `null` takes one away. `wall` comes with every
    /// start, pause and resume. Another `file_id` first takes away the card, the sentence and the deal of the old file.
    /// `paused`, `after` and `ended` end every line that is still being spoken.
    Call(Map<String, Value>),
    /// The names of this call, as the user writes them. Before the first words, and again when the file changes.
    Names(Vec<Name>),
    /// The relay is there, is away, or came back without this call. `checks` in `call.state` follows by itself: `paused` while it
    /// is away, unless the user switched the checks off.
    Relay(Relay),

    // ---- ear 1, in the app
    /// More of the line that is being spoken: all its words so far, not only the new ones. The first one starts the line.
    Words(Words),
    /// The line is finished: ear 1 said so, or the ears cut it (section 6, "A line is cut").
    End(End),
    /// The line is taken back.
    Gone(Gone),
    /// Ear 1 lost its connection on this side. When no words follow, the keeper ends the line itself after 2 s.
    Break(Break),

    // ---- the ears of the relay
    /// Ear 2 has answered for a finished line. The answer to `Job::SecondEar`.
    Settled(Settled),
    /// News about one fact: a try starts, it is clear, both readings stay.
    Fact(FactNews),
    /// A translation of a finished line, from ear 1's engine or from a model.
    Translation(Translated),

    // ---- the checks of the relay
    /// A card that is right, new or changed (the same `id`). When it is shown is decided here: in the order 7, 1, 2, 3, 4,
    /// 6, 5, 9, 8, one at a time, at most one new one in 20 s except 7 and 1, and one that waited for 20 s is dropped.
    Card(FromChecks<Card>),
    /// The checks take a card back, also while it still waits: `answered`, `expired`.
    CardGone(Away),
    /// A sentence to say, whole and checked.
    Say(FromChecks<Say>),
    SayGone(Away),
    /// The deal of this call, with all its items.
    Agreed(FromChecks<Agreed>),

    // ---- the user, from any window
    /// Section 7. A `command_id` that was already seen counts once.
    Command(Command),
}

/// One name of the call: a person, a company, a place, a product (as `madad_core::names::NameIn`).
#[derive(Clone, Serialize, Deserialize)]
pub struct Name {
    pub id: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub kind: Option<String>,
    /// The way the user writes it first, then its other forms (Arabic, Urdu, English).
    pub forms: Vec<String>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Relay {
    On,
    /// Captions go on. Lines settle without ear 2, translations stay ear 1's own.
    Away,
    /// It is there again but does not know this call: every open doubt ends at once.
    New,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Words {
    pub side: Side,
    /// Where the line's first word begins in the recording, the same in every message of the line. Ear 1 does lose an `end`
    /// after a reconnect: a later `start_ms` while a line of this side is open ends that line first, with the words it has, and
    /// begins a new one.
    pub start_ms: u64,
    /// The words ear 1 will not change any more (`madad_core::caption_line::whole_words`).
    pub fixed: Vec<String>,
    /// Its present guess for the rest.
    #[serde(default)]
    pub moving: Vec<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub lang: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub dialect: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub speaker: Option<String>,
    /// Ear 1's own live translation of the line so far, when its engine gives one.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub translation: Option<Live>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Live {
    pub fixed: Vec<String>,
    #[serde(default)]
    pub moving: Vec<String>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct End {
    pub side: Side,
    /// The one of its `Words`. When none came before, or only those of another line, this is a new line.
    pub start_ms: u64,
    pub end_ms: u64,
    /// All words of the line exactly as ear 1 finished them. It becomes `heard.text` and never changes.
    pub text: String,
    /// The same words with their place in the recording and ear 1's confidence, in order.
    #[serde(default)]
    pub words: Vec<HeardWord>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub conf: Option<f64>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub lang: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub dialect: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub speaker: Option<String>,
    /// Fewer than 3 words while the other side was loud at the same moment (section 4.1).
    #[serde(default)]
    pub echo: bool,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub sound: Option<Sound>,
    /// Ear 1's own translation of the whole line when it is there already; it may also come later as `translation`.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub translation: Option<String>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct HeardWord {
    pub text: String,
    pub start_ms: u64,
    pub end_ms: u64,
    pub conf: f64,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Gone {
    pub side: Side,
    /// Missing: the line that is being spoken.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub line_id: Option<String>,
    pub reason: GoneReason,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum GoneReason {
    Echo,
    Empty,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Break {
    pub side: Side,
}

/// In time (1.5 s after the end of the line) its words and facts are taken as they are. Later the words stay, and only its
/// facts count, by their `id`: until 6 s after the end a different value still opens a doubt.
#[derive(Clone, Serialize, Deserialize)]
pub struct Settled {
    pub line_id: String,
    /// The exact `heard.text` it was made from.
    pub made_from: String,
    /// The words to show from now on (`madad_core::settle`).
    pub shown: Shown,
    /// How many different engines heard the whole line.
    pub ears: u32,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub ear2: Option<Ear2>,
    /// Every fact of the line in the order of `shown.text`, `clear`, `held` or `checking`: those of `line.final` with their
    /// `id`, new ones without.
    pub facts: Vec<Fact>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct FactNews {
    pub line_id: String,
    /// The exact `shown.text` it was made from. The rest of the line may have changed since, the words of this fact not.
    pub made_from: String,
    /// The fact as it is now, its places in `made_from`; a new one without `id`.
    pub fact: Fact,
    /// The words that stand there from now on, when they change; empty: nobody said it. Not for `ask`: the keeper writes
    /// "A or B?" itself.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub words: Option<String>,
    /// 1 for the relay's own listening, one more each time our user asked for it again (`Job::ListenAgain`). News of an
    /// older round is dropped.
    pub round: u32,
    pub by: By,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum By {
    Ears,
    Ear2,
    ListenAgain,
    Answer,
    User,
    Tap,
}

/// Only the text: the keeper compares every fact with it, finds the places, asks once more when something is missing, and
/// marks what still does not fit.
#[derive(Clone, Serialize, Deserialize)]
pub struct Translated {
    pub line_id: String,
    /// The exact text it was made from: the one of the job, `shown.text` or, while they are ear 1's words, `heard.text`.
    pub made_from: String,
    pub text: String,
    /// The text of a model is compared with the line and with ear 1's own translation before it is shown.
    #[serde(default)]
    pub by: Translator,
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Translator {
    /// The engine that hears.
    Ear1,
    #[default]
    Model,
}

/// A card, a sentence or the deal, as in sections 6.1 to 6.3.
#[derive(Clone, Serialize, Deserialize)]
pub struct FromChecks<T> {
    /// Every line of this call it stands on (`why` and the `this_call` proofs) with the exact `shown.text` it was made from.
    pub made_from: Vec<MadeFrom>,
    pub item: T,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct MadeFrom {
    pub line_id: String,
    pub text: String,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Away {
    pub id: String,
    pub reason: Reason,
}

/// Why a card or a sentence leaves (section 6).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Reason {
    Replaced,
    Closed,
    NotImportant,
    Wrong,
    Answered,
    Expired,
    FactChanged,
    LineGone,
    FileChanged,
    CallEnded,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Command {
    pub command: String,
    pub command_id: String,
    pub call: String,
    #[serde(default)]
    pub data: Map<String, Value>,
}
