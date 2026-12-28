//! Who translates every finished line of a call, when the server names a model for it (`every_line` in its `asks`), and how that
//! company is asked. The questions go the way of all others ([`super::translate`]): their time, their money, their bills.
//!
//! That is a model of OpenAI or of Anthropic. A model of another company is asked nothing until its way is built here: the app hears
//! `not_here` and keeps the translation of the live engine.
//!
//! OpenAI gets a line through its Responses API with `store: false`, so the answer is not kept there for us to read again. Anthropic
//! gets it like a doubtful line, with the same key.
//!
//! The server may name two of them. Then both get the line at the same moment, and the second one stands in for the first where that one is
//! late, down, or not right. Each gets the question that was measured with it.
//!
//! It may also name others for one direction ("ar-en"), and then those translate it in the place of the ones for every line.

use std::collections::BTreeMap;
use std::sync::{Mutex, PoisonError};

use madad_core::names::NameIn;
use madad_record::input::SpokenAs;
use madad_record::output::Translate;
use madad_sound::Side;
use madad_translate::every_line::{Question, Said, text};
use madad_translate::{Who, tidy};
use serde::Deserialize;
use serde_json::json;

use super::translate::To;
use crate::checks::used::{COMPANY, Row, WhyNot};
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

/// One for every line, and one that stands in for it.
pub(super) const MOST_MODELS: usize = 2;

/// The companies that translate a line here.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum Way {
    Anthropic,
    Openai,
}

impl Way {
    /// `None`: nobody has built one.
    fn to(company: ProviderKind) -> Option<Self> {
        match company {
            ProviderKind::Anthropic => Some(Way::Anthropic),
            ProviderKind::Openai => Some(Way::Openai),
            ProviderKind::Gemini | ProviderKind::Groq => None,
        }
    }

    pub(super) fn provider(self) -> ProviderKind {
        match self {
            Way::Anthropic => ProviderKind::Anthropic,
            Way::Openai => ProviderKind::Openai,
        }
    }

    /// The server's name for it.
    pub(super) fn company(self) -> &'static str {
        match self {
            Way::Anthropic => COMPANY,
            Way::Openai => OPENAI,
        }
    }
}

/// The model that the server names, with its limits.
#[derive(Debug, Clone, PartialEq, Eq)]
pub(super) struct Named {
    pub(super) way: Way,
    pub(super) model: &'static str,
    pub(super) row: Row,
    /// It stands in for the other one.
    stands_in: bool,
    question: Question,
}

/// Everybody whom the server names, and for what.
#[derive(Debug, Default)]
pub(super) struct Team {
    /// For every line whose direction is not in the other list.
    others: Vec<Named>,
    by_direction: BTreeMap<String, Vec<Named>>,
}

impl Team {
    /// `has_room`: whether the server has said how much this company may be asked. `company`: see [`Named::all`].
    pub(super) fn of(row: &Row, company: impl Fn(&str) -> Option<ProviderKind>, has_room: impl Fn(Way) -> bool) -> Self {
        let named = |models: &[String]| {
            let mut all = Named::all(models, row, &company);
            all.retain(|named| has_room(named.way));
            all
        };
        Team {
            others: named(&row.models),
            by_direction: row.by_direction.iter().map(|(direction, models)| (direction.clone(), named(models))).collect(),
        }
    }

    /// Who gets a line, the first one first. A language may come with its country or its letters ("ar-AE", "ur-Latn").
    pub(super) fn for_line(&self, from: &str, to: &str) -> &[Named] {
        let bare = |tag: &str| tag.split(['-', '_']).next().unwrap_or_default().to_lowercase();
        self.by_direction.get(&format!("{}-{}", bare(from), bare(to))).unwrap_or(&self.others)
    }

    /// A model that is named for several directions comes several times.
    pub(super) fn all(&self) -> impl Iterator<Item = &Named> {
        self.others.iter().chain(self.by_direction.values().flatten())
    }
}

impl Named {
    /// The one or two of `models`. `company`: whose model it is, by our list of the models. Left out: one that is unknown, of a
    /// company without a way here, or with a question that is none. The server's own question is for the first one of those for every line.
    fn all(models: &[String], row: &Row, company: impl Fn(&str) -> Option<ProviderKind>) -> Vec<Self> {
        let of = |(place, name): (usize, &String)| {
            let way = Way::to(company(name)?)?;
            let ours = || match way {
                Way::Anthropic => Question::long(),
                Way::Openai => Question::short(),
            };
            let question = match row.question.as_ref().filter(|_| row.models.first() == Some(name)) {
                Some(question) => Question::read(question)?,
                None => ours(),
            };
            Some(Named { way, model: lasting(name), row: row.clone(), stands_in: place > 0, question })
        };
        let is_first = |(place, name): &(usize, &String)| !models[..*place].contains(name);
        models.iter().enumerate().take(MOST_MODELS).filter(is_first).filter_map(of).collect()
    }

    pub(super) fn to(&self) -> To {
        if self.stands_in { To::StandIn } else { To::EveryLine }
    }

    /// What the model is told, and the line with what stands around it. `side`: who said the line, when this relay knows it.
    pub(super) fn asks(&self, job: &Translate, from: &str, side: Option<Side>, before: &[(Side, &str)], names: &[NameIn]) -> (String, String) {
        let before: Vec<Said<'_>> = before.iter().map(|(side, text)| Said { by: by(Some(*side)), text }).collect();
        let is_known = job.said_by.is_some() || job.said_to.is_some();
        let to_whom = self.question.asks_who_they_are(&job.to, is_known).then(|| {
            let other = match side {
                Some(Side::Me) => by(Some(Side::Them)),
                Some(Side::Them) => by(Some(Side::Me)),
                None => "the other one",
            };
            Who { by: other, is: job.said_to.map(is) }
        });
        let speaker = Who { by: by(side), is: job.said_by.map(is) };
        (self.question.instruction(from, &job.to, is_known), text(speaker, &job.text, to_whom, &before, names))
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

/// What our user has said of one of the two, in words.
pub(super) fn is(form: SpokenAs) -> &'static str {
    match form {
        SpokenAs::Her => "a woman",
        SpokenAs::Him => "a man",
    }
}

/// The question for OpenAI.
pub(super) fn body(model: &str, (told, asked): &(String, String), most_tokens: u32) -> String {
    json!({
        "model": model,
        "instructions": told,
        "input": asked,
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
