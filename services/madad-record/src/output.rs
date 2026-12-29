//! What comes out: messages for every reader, and work to hand out.

use std::sync::Arc;

use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::input::{Command, HeardWord, SpokenAs, form};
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
    /// The same message for a web page. A private card keeps only what says that there is one: its `id`, `check`, `level`,
    /// `title_key` and `private` (section 6.1). Topic, values, proof, reason and file stay on this device.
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
    /// Whose engine wrote the line live ([`crate::input::Words::ear1`]): the same company twice is one ear. Missing: the app does not know.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub ear1: Option<String>,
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
    /// As in [`SecondEar::ear1`]: whoever listens again may never have got that job.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub ear1: Option<String>,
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
    /// It goes to the model that translates every finished line (`Input::Translates`). Only written when it is true.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub every_line: bool,
    /// Whether the one who says it and the one it is said to are spoken to as a woman or as a man. Only written when our user has said it
    /// and `to` is a language that needs it.
    #[serde(default, deserialize_with = "form", skip_serializing_if = "Option::is_none")]
    pub said_by: Option<SpokenAs>,
    #[serde(default, deserialize_with = "form", skip_serializing_if = "Option::is_none")]
    pub said_to: Option<SpokenAs>,
    /// The words of `text` that an ear is not sure of, as places in it: `[from, to)` in UTF-16 units. The translator is shown them and
    /// never makes them sure: the answer says where they stand in the translation, or that all of it is unsure. Only written when
    /// there are some.
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub unsure: Vec<[usize; 2]>,
    /// Where a word of `text` was not heard: the unit before which it is missing. The translation shows the hole and never a word for
    /// it. Only written when there are some.
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub missing: Vec<usize>,
}

#[cfg(test)]
mod tests {
    use serde_json::{Value, json};

    use super::Message;
    use crate::record::{Card, CardLevel, Names, Proof, Topic, Why};

    #[test]
    fn a_web_page_learns_only_that_there_is_a_private_card() {
        // Written out, so that a new field of a card has to be thought of here too.
        let card = |private| Card {
            id: "card-1".to_string(),
            check: 6,
            level: CardLevel::Amber,
            title_key: "check.your_rule".to_string(),
            topic: Some(Topic { id: "t-1".to_string(), names: Names { en: "Price".to_string(), ar: "السعر".to_string(), ur: "قیمت".to_string() } }),
            vars: json!({"limit": {"kind": "amount", "value": 4_300, "unit": "SAR"}}).as_object().cloned(),
            proof: Some(vec![Proof::Rule { rule_id: "u-1".to_string(), text: "Never below 4,300 riyals.".to_string() }]),
            private,
            trial: true,
            file_id: Some("p_1".to_string()),
            why: Some(Why { line_id: "them-2".to_string(), fact_id: Some("them-2/f1".to_string()) }),
            since_ms: Some(7_000),
        };
        for kind in ["check.card", "call.snapshot"] {
            let on_the_page = |private| {
                let all = json!({"type": kind, "data": {"card": card(private), "more": "stays"}});
                let page = Message { seq: 1, kind, json: all.to_string().into() }.for_web();
                (all, serde_json::from_str::<Value>(&page.json).expect("a message"))
            };
            let left = json!({"id": "card-1", "check": 6, "level": "amber", "title_key": "check.your_rule", "private": true});
            assert_eq!(on_the_page(true).1, json!({"type": kind, "data": {"card": left, "more": "stays"}}));
            let (all, page) = on_the_page(false);
            assert_eq!(page, all, "{kind}: any other card stays whole");
        }
    }
}
