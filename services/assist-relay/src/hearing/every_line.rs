//! Who translates every finished line of a call, when the server names a model for it (`every_line` in its `asks`), and how that
//! company is asked. The questions go the way of all others ([`super::translate`]): their time, their money, their bills.
//!
//! Today that is a model of OpenAI. A model of another company is asked nothing until its way is built here: the app hears
//! `not_here` and keeps the translation of the live engine.
//!
//! OpenAI gets a line through its Responses API with `store: false`, so the answer is not kept there for us to read again.

use std::sync::{Mutex, PoisonError};

use madad_core::names::NameIn;
use madad_record::output::Translate;
use madad_sound::Side;
use madad_translate::every_line::{Person, Said, Who, instruction, text};
use madad_translate::tidy;
use serde::Deserialize;
use serde_json::json;

use crate::checks::used::{Row, WhyNot};
use crate::domain::ProviderKind;
use crate::provider::Usage;

/// Its name in the server's switches, on the line about its money and in the messages of the app.
pub const EVERY_LINE: &str = "every_line";
/// The server's name for OpenAI, in its keys and rooms.
pub const OPENAI: &str = "openai";
/// Nobody translates every line for customers yet: it needs the owner's yes, and our privacy page has to name the company first.
/// Everything behind it stays and is tested ([`super::translate::Translator::with_every_line`]). Only a build with MADAD_ALL_ON
/// has it: the owner's own trial.
pub(super) const TRANSLATES_EVERY_LINE: bool = matches!(option_env!("MADAD_ALL_ON"), Some(on) if !on.is_empty());

/// The model that the server names, with its limits.
#[derive(Debug, Clone, PartialEq, Eq)]
pub(super) struct Named {
    pub(super) model: &'static str,
    pub(super) row: Row,
}

impl Named {
    /// `company`: whose model it is, by our list of the models. `None`: off, unknown, or of a company without a way here.
    pub(super) fn of(row: &Row, company: impl Fn(&str) -> Option<ProviderKind>) -> Option<Self> {
        let name = row.models.first()?;
        (company(name)? == ProviderKind::Openai).then(|| Named { model: lasting(name), row: row.clone() })
    }
}

/// The names of the models stand on every bill for as long as the relay runs. Only names of our own list come here, and each is
/// kept once.
fn lasting(name: &str) -> &'static str {
    static NAMES: Mutex<Vec<&'static str>> = Mutex::new(Vec::new());
    let mut names = NAMES.lock().unwrap_or_else(PoisonError::into_inner);
    names.iter().copied().find(|known| *known == name).unwrap_or_else(|| {
        let new: &'static str = String::leak(name.to_owned());
        names.push(new);
        new
    })
}

/// Which of the two sides speaks, in words: never a name.
fn by(side: Option<Side>) -> &'static str {
    match side {
        Some(Side::Me) => "our user",
        Some(Side::Them) => "the other person",
        None => "one of the two",
    }
}

/// Nothing in a call says yet whether somebody is a man or a woman, so the wording has to fit both.
fn who(side: Option<Side>) -> Who<'static> {
    Who { by: by(side), person: Person::NotKnown }
}

fn other(side: Side) -> Side {
    match side {
        Side::Me => Side::Them,
        Side::Them => Side::Me,
    }
}

/// The whole question. `side`: who said the line, when this relay knows it.
pub(super) fn body(model: &str, job: &Translate, from: &str, side: Option<Side>, before: &[(Side, &str)], names: &[NameIn], most_tokens: u32) -> String {
    let before: Vec<Said<'_>> = before.iter().map(|(side, text)| Said { by: by(Some(*side)), text }).collect();
    json!({
        "model": model,
        "instructions": instruction(from, &job.to),
        "input": text(&job.text, who(side), side.map(|side| who(Some(other(side)))), &before, names),
        "reasoning": {"effort": "none"},
        "max_output_tokens": most_tokens,
        "store": false,
    })
    .to_string()
}

// ---- what comes back

#[derive(Deserialize)]
pub(super) struct Response {
    #[serde(default)]
    status: String,
    #[serde(default)]
    output: Vec<Item>,
    usage: Option<Tokens>,
}

#[derive(Deserialize)]
struct Item {
    #[serde(rename = "type")]
    kind: String,
    #[serde(default)]
    content: Vec<Part>,
}

#[derive(Deserialize)]
struct Part {
    #[serde(rename = "type")]
    kind: String,
    #[serde(default)]
    text: String,
}

/// `input_tokens` counts the cached ones too.
#[derive(Deserialize)]
struct Tokens {
    input_tokens: u32,
    output_tokens: u32,
    #[serde(default)]
    input_tokens_details: Details,
}

#[derive(Default, Deserialize)]
struct Details {
    #[serde(default)]
    cached_tokens: u32,
}

impl Response {
    pub(super) fn used(&self) -> Option<Usage> {
        self.usage.as_ref().map(|tokens| {
            let cached = tokens.input_tokens_details.cached_tokens.min(tokens.input_tokens);
            Usage {
                input_tokens: tokens.input_tokens - cached,
                cached_input_tokens: cached,
                output_tokens: tokens.output_tokens,
                ..Usage::default()
            }
        })
    }

    /// Only a whole answer: half a translation says something else than the line.
    pub(super) fn text(&self) -> Result<String, WhyNot> {
        let parts = || self.output.iter().filter(|item| item.kind == "message").flat_map(|item| &item.content);
        if parts().any(|part| part.kind == "refusal") {
            return Err(WhyNot::Refused);
        }
        let text: String = parts().filter(|part| part.kind == "output_text").map(|part| part.text.as_str()).collect();
        Some(tidy(&text))
            .filter(|text| self.status == "completed" && !text.is_empty())
            .ok_or(WhyNot::Unreadable)
    }
}
