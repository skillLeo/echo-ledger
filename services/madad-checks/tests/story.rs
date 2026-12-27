//! The three calls that every screen of Madad is built against (tools/madad-pretend-call): the cards of checks 1 to 3 come and go
//! where the story has them, with the same words, and none comes besides them.

mod cases;
mod talk;

use std::collections::{BTreeMap, BTreeSet};

use cases::{is_of_a_deal, short, text};
use madad_checks::{Checks, Look, LookId, Out, Step, without_the_rule};
use madad_record::record::{Agreed, CallState, Line};
use serde_json::{Value, json};
use talk::give_pack;

const STORY: &str = include_str!("../data/story.json");
const CALLS: [(&str, &str); 3] = [
    ("en", include_str!("../../../tools/madad-pretend-call/calls/story-en.jsonl")),
    ("ar", include_str!("../../../tools/madad-pretend-call/calls/story-ar.jsonl")),
    ("ur", include_str!("../../../tools/madad-pretend-call/calls/story-ur.jsonl")),
];

/// So long the first look takes, and so far a card may be from its time in the story.
const LOOK_MS: u64 = 250;
const NEAR_MS: u64 = 500;

/// A card, or the end of one, and when.
type Happened = (u64, Value);

struct Told {
    cards: Vec<Happened>,
    said: BTreeMap<String, Vec<String>>,
    checks: Checks,
}

#[derive(Clone, Copy, PartialEq)]
enum Model {
    Good,
    /// No answer comes.
    Down,
    /// Its answers point at a fact that nobody gave it.
    Liar,
}

struct Story<'a> {
    data: &'a Value,
    checks: Checks,
    waiting: Vec<(u64, LookId, Line)>,
    cards: Vec<Happened>,
    said: BTreeMap<String, Vec<String>>,
    model: Model,
}

impl Story<'_> {
    fn write(&mut self, at_ms: u64, out: Vec<Out>) {
        for out in talk::json(out) {
            if let Some(card) = out.get("card").map(|card| &card["item"]) {
                self.checks.shown(text(card, "id"));
                // The file of the story has a rule that the low price breaks. The story shows the agreed price of that card.
                let card = &if card["private"] == true { no_rule(card) } else { card.clone() };
                if is_of_a_deal(card) {
                    self.cards.push((at_ms, card.clone()));
                }
            } else if let Some(gone) = out.get("gone") {
                if self.cards.iter().any(|(_, card)| card["id"] == gone["id"]) {
                    self.cards.push((at_ms, gone.clone()));
                }
            } else if let Some(said) = out.get("said") {
                let mark = if said["asked"] == true { "?" } else { "" };
                let topic = text(&said["topic"], "id").trim_start_matches("t-").to_string();
                self.said.entry(text(said, "line_id").into()).or_default().push(format!("{topic}: {}{mark}", short(&said["value"])));
            } else if let Some(line_id) = out["unsaid"].as_str() {
                self.said.remove(line_id);
            }
        }
    }

    /// The first look answers everything that was asked long enough ago.
    fn answer_until(&mut self, now: u64) {
        while self.waiting.first().is_some_and(|(at_ms, ..)| at_ms + LOOK_MS <= now) {
            let (at_ms, id, line) = self.waiting.remove(0);
            let look = Look::new(match self.model {
                Model::Good => self.look(&line),
                _ => json!({"act": "offer", "use": "now", "facts": [{"f": "f99", "topic": "t-website", "is": "total", "use": "now", "covers": []}], "includes": []}),
            });
            let out = if self.model == Model::Down { self.checks.no_look(&id) } else { self.checks.look(&id, look) };
            self.write(at_ms + LOOK_MS, out);
        }
    }

    fn look(&self, line: &Line) -> Value {
        let look = &self.data["looks"][&line.id];
        let mut left: Vec<_> = line.facts.iter().collect();
        let mut facts = Vec::new();
        for told in look["facts"].as_array().into_iter().flatten() {
            let Some(at) = left.iter().position(|fact| fact.value.as_ref() == Some(&told["value"])) else { continue };
            let fact = left.remove(at);
            let or = |field: &str, or: Value| told.get(field).cloned().unwrap_or(or);
            facts.push(json!({"f": fact.id.rsplit('/').next(), "topic": told["topic"], "is": or("is", json!("total")), "use": or("use", json!("now")), "covers": or("covers", json!([]))}));
        }
        json!({"act": look["act"].as_str().unwrap_or("statement"), "use": "now", "facts": facts, "includes": look.get("includes").unwrap_or(&json!([])), "new_topics": [],
               "asks_me": false, "answer_from": "none"})
    }
}

fn no_rule(card: &Value) -> Value {
    let card = serde_json::from_value(card.clone()).expect("a card");
    serde_json::to_value(without_the_rule(&card)).expect("it can be sent")
}

fn messages(call: &str) -> Vec<Value> {
    call.lines().skip(1).map(|line| serde_json::from_str(line).expect("a message")).collect()
}

fn tell(data: &Value, lang: &str, call: &str, model: Model) -> Told {
    let mut pack = data["pack"].clone();
    for (topic, proof, quote) in [(0, "deal", 0), (1, "apart", 1)] {
        let proof = &mut pack["topics"][topic][proof]["proof"][0];
        (proof["quote"], proof["quote_lang"]) = (data["quotes"][lang][quote].clone(), json!(lang));
    }
    let mut story = Story { data, checks: Checks::new().with_extra_work(), waiting: Vec::new(), cards: Vec::new(), said: BTreeMap::new(), model };
    let mut has_pack = false;
    for message in messages(call) {
        let at_ms = message["at_ms"].as_u64().expect("at_ms");
        let data = &message["data"];
        story.answer_until(at_ms);
        let kind = text(&message, "type");
        let out = if kind == "call.state" {
            let mut out = story.checks.state(&serde_json::from_value::<CallState>(data.clone()).expect("a state"), at_ms);
            if !has_pack && data["pack"]["state"] == "ready" {
                has_pack = true;
                out.extend(give_pack(&mut story.checks, &pack));
            }
            out
        } else if kind == "agreed.changed" {
            story.checks.deal(&serde_json::from_value::<Agreed>(data.clone()).expect("the deal of this call"))
        } else if let Some(line) = data.get("line").or(Some(data)).filter(|line| line.get("shown").is_some() && line.get("facts").is_some()) {
            let line: Line = serde_json::from_value(line.clone()).expect("a line");
            let (step, out) = story.checks.line(&line);
            if let Step::Look(id) = step {
                story.waiting.push((at_ms, id, line));
            }
            out
        } else {
            continue;
        };
        story.write(at_ms, out);
    }
    Told { cards: story.cards, said: story.said, checks: story.checks }
}

/// The cards of checks 1 to 3 in the story, and when each one goes.
fn wanted(call: &str) -> Vec<Happened> {
    let mut ids = Vec::new();
    let mut all = Vec::new();
    for message in messages(call) {
        let (at_ms, data) = (message["at_ms"].as_u64().expect("at_ms"), &message["data"]);
        let card = &data["card"];
        if text(&message, "type") == "check.card" && is_of_a_deal(card) {
            ids.push(card["id"].clone());
            all.push((at_ms, card.clone()));
        } else if text(&message, "type") == "check.gone" && ids.contains(&data["card_id"]) {
            all.push((at_ms, data.clone()));
        }
    }
    all
}

/// What the screen shows of it. The number of the card and its time are given by the recording app.
fn shown(card: &Value) -> Value {
    if card.get("check").is_none() {
        return card["reason"].clone();
    }
    let mut card = card.clone();
    let fields = card.as_object_mut().expect("a card");
    fields.retain(|field, _| !matches!(field.as_str(), "id" | "since_ms" | "file_id"));
    for proof in card["proof"].as_array_mut().into_iter().flatten() {
        proof.as_object_mut().expect("a proof").remove("fact_id");
    }
    card
}

#[test]
fn the_story_has_its_cards_and_no_other() {
    let data: Value = serde_json::from_str(STORY).expect("data/story.json is valid JSON");
    for (lang, call) in CALLS {
        let told = tell(&data, lang, call, Model::Good);
        let wanted = wanted(call);
        assert_eq!(wanted.len(), 4, "{lang}: two cards, and both get their answer");
        let got: Vec<Value> = told.cards.iter().map(|(_, card)| shown(card)).collect();
        assert_eq!(got, wanted.iter().map(|(_, card)| shown(card)).collect::<Vec<_>>(), "{lang}");
        for ((got, _), (at_ms, card)) in told.cards.iter().zip(&wanted) {
            assert!(got.abs_diff(*at_ms) <= NEAR_MS, "{lang}: {got} and not {at_ms}: {}", shown(card));
        }
        assert_eq!(told.checks.counts().lies, 0, "{lang}: every answer of this file fits");
    }
}

/// "Agreed in the call" lives from it.
#[test]
fn the_story_says_the_same_for_its_topics_in_every_language() {
    let data: Value = serde_json::from_str(STORY).expect("data/story.json is valid JSON");
    let wanted: BTreeMap<String, BTreeSet<String>> = serde_json::from_value(data["said"].clone()).expect("said");
    for (lang, call) in CALLS {
        // What a line says for one topic may be clear before the rest.
        let said: BTreeMap<String, BTreeSet<String>> = tell(&data, lang, call, Model::Good).said.into_iter().map(|(line, said)| (line, said.into_iter().collect())).collect();
        assert_eq!(said, wanted, "{lang}");
    }
}

/// The app has a price of its own, so without the model nobody can say what "four thousand for everything" is for. And a model
/// that lies is worth nothing at all.
#[test]
fn without_a_good_model_the_story_stays_quiet() {
    let data: Value = serde_json::from_str(STORY).expect("data/story.json is valid JSON");
    for (lang, call) in CALLS {
        for model in [Model::Down, Model::Liar] {
            let told = tell(&data, lang, call, model);
            assert!(told.cards.is_empty(), "{lang}: {:?}", told.cards.iter().map(|(at_ms, card)| (at_ms, shown(card))).collect::<Vec<_>>());
            assert!(told.said.is_empty(), "{lang}");
            assert_eq!(told.checks.counts().lies > 0, model == Model::Liar, "{lang}");
        }
    }
}
