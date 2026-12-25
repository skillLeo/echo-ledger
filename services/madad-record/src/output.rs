//! What comes out: messages for every reader, and work to hand out.

use std::sync::Arc;

use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::input::{Command, HeardWord};
use crate::json;
use crate::record::{Fact, Side};

/// In the order they must leave.
#[derive(Clone)]
#[allow(clippy::large_enum_variant, reason = "each one is used once and is gone, nobody keeps many of them")]
pub enum Out {
    /// To every reader: the windows, the web page, the relay's checks.
    Send(Message),
    /// To the ears, the relay or the app.
    Do(Job),
}

/// One message of the contract, written once: every reader and the replay get the same bytes.
#[derive(Clone)]
pub struct Message {
    pub seq: u64,
    pub kind: &'static str,
    pub json: Arc<str>,
}

impl Message {
    /// The same message for a web page: a private card without its `vars` and `proof` (section 6.1).
    pub fn for_web(&self) -> Message {
        // Inside a text the quotes are written `\"`, so only the field itself looks like this.
        if !matches!(self.kind, "check.card" | "call.snapshot") || !self.json.contains(r#""private":true"#) {
            return self.clone();
        }
        let hidden = serde_json::from_str::<Value>(&self.json).ok().map(|mut message| {
            if let Some(card) = message.pointer_mut("/data/card").and_then(Value::as_object_mut) {
                card.retain(|field, _| matches!(field.as_str(), "id" | "check" | "level" | "title_key" | "private"));
            }
            json::write(&message)
        });
        // A message of our own can always be read again. If not, the page gets nothing of it.
        Message { json: hidden.unwrap_or_else(|| "{}".to_string()).into(), ..self.clone() }
    }
}

#[derive(Clone, Serialize, Deserialize)]
#[serde(tag = "do", content = "data", rename_all = "snake_case")]
#[allow(clippy::large_enum_variant, reason = "each one is used once and is gone, nobody keeps many of them")]
pub enum Job {
    /// Hear this finished line with ear 2 and compare. The answer is `Input::Settled`, best within 1.2 s after the end of the line.
    SecondEar(SecondEar),
    /// Our user wants a fact heard again. Answers: `Input::Fact` with this `round`. (A doubt between the two ears starts its
    /// tries in the relay by itself, without this job.)
    ListenAgain(ListenAgain),
    /// A doubt was closed here (a tap, the time limit, the line went): stop listening.
    StopListening { line_id: String, fact_id: String, round: u32 },
    /// Translate this text. The answer is `Input::Translation`.
    Translate(Translate),
    /// A command that others must know too: `say.*`, `agreed.*`, `file.pick`, `level.set`, and the user's answer to a card
    /// (`card.*`: the card has left the screen already).
    Command(Command),
}

#[derive(Clone, Serialize, Deserialize)]
pub struct SecondEar {
    pub line_id: String,
    pub side: Side,
    pub start_ms: u64,
    pub end_ms: u64,
    pub lang: Option<String>,
    /// `heard.text`; send it back as `made_from`.
    pub heard: String,
    pub words: Vec<HeardWord>,
    /// The facts of `line.final` with their ids.
    pub facts: Vec<Fact>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct ListenAgain {
    pub line_id: String,
    pub fact_id: String,
    pub round: u32,
    pub side: Side,
    pub lang: Option<String>,
    /// The sound of the fact.
    pub sound: [u64; 2],
    /// `shown.text`; send it back as `made_from`.
    pub shown: String,
    pub fact: Fact,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Translate {
    pub line_id: String,
    /// `shown.text`; send it back as `made_from`.
    pub text: String,
    pub from: Option<String>,
    pub to: String,
    /// The second and last try: the words that the first translation left out or changed.
    pub keep: Vec<String>,
    /// This is that second try: another engine is worth more than the same one. `keep` can be empty then, when the first
    /// translation says every fact and still does not look right. It is only written when it is true.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub again: bool,
}
