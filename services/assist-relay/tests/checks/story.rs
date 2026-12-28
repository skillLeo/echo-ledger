//! The three pretend calls of the story, sent through the relay as the recording app sends them.

use std::collections::{BTreeSet, HashMap};
use std::ops::RangeInclusive;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::hearing::ticket::CallClaims;
use madad_checks::without_the_rule;
use serde_json::{Value, json};
use tokio::time::Instant;

use super::{A_MOMENT, World, james};

pub const LANGS: [&str; 3] = ["en", "ar", "ur"];
const STORY: &str = include_str!("../../../madad-checks/data/story.json");
const CALLS: [(&str, &str); 3] = [
    ("en", include_str!("../../../../tools/madad-pretend-call/calls/story-en.jsonl")),
    ("ar", include_str!("../../../../tools/madad-pretend-call/calls/story-ar.jsonl")),
    ("ur", include_str!("../../../../tools/madad-pretend-call/calls/story-ur.jsonl")),
];

/// The model: what `story.json` says of each line, for the facts as they stood in the line when it was asked.
fn teller(data: &Value, lines: Arc<Mutex<HashMap<String, Value>>>) -> impl Fn(&Value) -> Value + Send + Sync + 'static {
    let looks = data["looks"].clone();
    move |asked: &Value| {
        let line = lines.lock().unwrap().get(asked["line"]["text"].as_str().expect("a text")).cloned().expect("a line of the story");
        let look = &looks[line["id"].as_str().expect("an id")];
        let mut left: Vec<&Value> = line["facts"].as_array().into_iter().flatten().collect();
        let mut facts = Vec::new();
        for told in look["facts"].as_array().into_iter().flatten() {
            let Some(at) = left.iter().position(|fact| fact["value"] == told["value"]) else { continue };
            let fact = left.remove(at)["id"].as_str().expect("an id");
            let or = |field: &str, or: Value| told.get(field).cloned().unwrap_or(or);
            facts.push(json!({"f": fact.rsplit('/').next(), "topic": told["topic"], "is": or("is", json!("total")), "use": or("use", json!("now")), "stance": "fixed", "better": "unknown", "covers": or("covers", json!([]))}));
        }
        json!({"act": look["act"].as_str().unwrap_or("statement"), "use": "now", "facts": facts, "includes": look.get("includes").unwrap_or(&json!([])), "open": [], "yes_to": [], "new_topics": [],
               "asks_me": false, "answer_from": "none"})
    }
}

/// What the screen shows of a card. Its number and its time are given by the recording app.
fn shown(card: &Value) -> Value {
    let mut card = card.clone();
    if let Some(fields) = card.as_object_mut() {
        fields.retain(|field, _| !matches!(field.as_str(), "id" | "since_ms" | "file_id"));
    }
    for proof in card["proof"].as_array_mut().into_iter().flatten() {
        proof.as_object_mut().expect("a proof").remove("fact_id");
    }
    card
}

/// One call of the story, as it was planned and as the relay made it.
pub struct Played {
    pub world: World,
    messages: Vec<Value>,
    came: Vec<Value>,
}

impl Played {
    /// The cards of these checks that the relay sent, in their order, and how each one ended. The file of the story has a rule, and
    /// the story does not show it: here is what the card says besides.
    pub fn came(&self, checks: RangeInclusive<u64>) -> Vec<Value> {
        let of = |message: &Value| {
            let mut data = message["data"].clone();
            if let Some(item) = data.get("item").filter(|item| item["private"] == true) {
                data["item"] = serde_json::to_value(without_the_rule(&serde_json::from_value(item.clone()).expect("a card"))).expect("JSON");
            }
            (message["of"].as_str().unwrap_or_default().to_owned(), data)
        };
        run(self.came.iter().map(of), ["card", "item", "card_gone", "id"], &checks)
    }

    /// The cards that the sentences of this call were written for, each once.
    pub fn sentences_for(&self) -> BTreeSet<String> {
        let says = self.came.iter().filter(|message| message["of"] == "say");
        says.filter_map(|say| say["data"]["item"]["card_id"].as_str().map(str::to_owned)).collect()
    }

    /// The ids of all cards that came.
    pub fn ids(&self) -> BTreeSet<String> {
        self.came.iter().filter(|message| message["of"] == "card").filter_map(|card| card["data"]["item"]["id"].as_str().map(str::to_owned)).collect()
    }

    /// The cards for our user alone, whole.
    pub fn private(&self) -> Vec<Value> {
        self.came.iter().filter(|message| message["of"] == "card").map(|message| message["data"]["item"].clone()).filter(|card| card["private"] == true).collect()
    }

    /// Whether this is the card that the story plans. The story knows when each word was said, the checks only when the facts of a
    /// line were. So a quote from this call may play more of its line than planned, and never less, and nothing outside of the line.
    pub fn is_the_planned(&self, card: &Value, planned: &Value) -> bool {
        let times = |of: &Value| of["start_ms"].as_u64().zip(of["end_ms"].as_u64());
        let lines = || self.messages.iter().filter_map(|message| message["data"].get("line"));
        let (mut card, proofs) = (card.clone(), planned["proof"].as_array().into_iter().flatten());
        for (proof, planned) in card["proof"].as_array_mut().into_iter().flatten().zip(proofs) {
            if proof["kind"] != "this_call" || planned["kind"] != "this_call" {
                continue;
            }
            let line = lines().rfind(|line| line["id"] == proof["line_id"]).and_then(times);
            if let (Some((starts, ends)), Some((from, to)), Some((first, last))) = (times(proof), times(planned), line)
                && (first..=from).contains(&starts)
                && (to..=last).contains(&ends)
            {
                (proof["start_ms"], proof["end_ms"]) = (json!(from), json!(to));
            }
        }
        card == *planned
    }

    /// The same of the story.
    pub fn planned(&self, checks: RangeInclusive<u64>) -> Vec<Value> {
        let of = |message: &Value| (message["type"].as_str().unwrap_or_default().to_owned(), message["data"].clone());
        run(self.messages.iter().map(of), ["check.card", "card", "check.gone", "card_id"], &checks)
    }
}

fn run(messages: impl Iterator<Item = (String, Value)>, [card, item, gone, id]: [&str; 4], checks: &RangeInclusive<u64>) -> Vec<Value> {
    let (mut ids, mut list) = (Vec::new(), Vec::new());
    for (kind, data) in messages {
        if kind == card && data[item]["check"].as_u64().is_some_and(|check| checks.contains(&check)) {
            ids.push(data[item]["id"].clone());
            list.push(shown(&data[item]));
        } else if kind == gone && ids.contains(&data[id]) {
            list.push(data["reason"].clone());
        }
    }
    list
}

/// The call in this language. `state` may add to each `call.state` what the story does not say.
pub async fn play(lang: &str, state: impl Fn(&mut Value)) -> Played {
    play_in(lang, state, true).await
}

/// `days_off`: with the cards of check 4, whether the product shows them or not. Without it the call is as people have it.
pub async fn play_in(lang: &str, state: impl Fn(&mut Value), days_off: bool) -> Played {
    play_with(lang, state, days_off, None).await
}

/// `quiet`: the checks that are switched off, as the ticket names them.
pub async fn play_with(lang: &str, state: impl Fn(&mut Value), days_off: bool, quiet: Option<Value>) -> Played {
    let data: Value = serde_json::from_str(STORY).expect("JSON");
    let (_, call) = CALLS.into_iter().find(|(of, _)| *of == lang).expect("a call in this language");
    let messages: Vec<Value> = call.lines().skip(1).map(|line| serde_json::from_str(line).expect("a message")).collect();
    let lines = Arc::<Mutex<HashMap<String, Value>>>::default();
    let teller = teller(&data, lines.clone());
    let world = if days_off { World::with_days_off(teller).await } else { World::with(teller).await };
    // How fast the relay is has its own tests. Here an answer counts however busy this machine is.
    world.switch(|rows| rows["asks"]["first_look"]["timeout_ms"] = json!(30_000));
    let mut pack = data["pack"].clone();
    for (topic, proof, quote) in [(0, "deal", 0), (1, "apart", 1)] {
        let proof = &mut pack["topics"][topic][proof]["proof"][0];
        (proof["quote"], proof["quote_lang"]) = (data["quotes"][lang][quote].clone(), json!(lang));
    }
    world.files.has(&pack);
    let mut app = world.relay.open(&CallClaims { quiet, ..james() }).await.expect("a place");
    let mut came = Vec::new();
    for message in &messages {
        let kind = message["type"].as_str().expect("a type");
        // What the app's keeper makes itself, and the words that still move.
        if kind.starts_with("check.") || kind.starts_with("say.") || matches!(kind, "agreed.changed" | "line.words") {
            continue;
        }
        if message["data"]["state"] == "ended" {
            break;
        }
        if let Some(line) = message["data"].get("line") {
            lines.lock().unwrap().insert(line["shown"]["text"].as_str().expect("a text").into(), line.clone());
        }
        app.at_ms = message["at_ms"].as_u64().expect("at_ms");
        let mut said = message["data"].clone();
        if kind == "call.state" {
            state(&mut said);
        }
        app.say(kind, said).await;
        let wait = if kind == "call.state" { A_MOMENT } else { Duration::from_millis(60) };
        let mut heard = app.has_read().await;
        heard.extend(app.stay(wait).await);
        // Between two lines of this story are seconds: the next one is said when each question of this one has its answer.
        let until = Instant::now() + Duration::from_secs(5);
        while world.is_asked() && Instant::now() < until {
            heard.extend(app.stay(Duration::from_millis(20)).await);
        }
        for said in heard {
            // The keeper shows it: it comes back in the stream.
            if said["of"] == "card" {
                app.say("check.card", json!({"card": said["data"]["item"]})).await;
            }
            came.push(said);
        }
    }
    Played { world, messages, came }
}
