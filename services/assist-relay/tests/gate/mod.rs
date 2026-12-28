//! A set of short talks with their right answers, as somebody wrote it who has not seen the checks: the packs of its files, a first
//! look without a mistake, and which cards are right. The form stands beside each set, in its `BRIEF.md`.

use std::collections::BTreeSet;
use std::path::Path;

use madad_core::key_facts::said_numbers;
use serde_json::{Value, json};

use crate::cases::{self, Rows, text};
use crate::phone::digits;

pub const LANGS: [&str; 4] = ["en", "ar", "ur", "mx"];
pub const KINDS: [&str; 7] = ["price", "own_yes", "promise", "claim", "private", "changed", "extra"];
/// So many lines after the one that needs it a card still belongs to it.
const LINES_LATER: u64 = 1;

pub struct Set {
    table: Rows,
    topics: Value,
    files: Value,
    pub rows: Vec<Value>,
}

impl Set {
    pub fn read(folder: &Path) -> Set {
        let json = |name: &str| std::fs::read_to_string(folder.join(name)).ok().map(|text| serde_json::from_str::<Value>(&text).unwrap_or_else(|error| panic!("{name}: line {}", error.line())));
        let all = json("files.json").expect("files.json");
        let mut files = all["files"].clone();
        for file in files.as_object_mut().expect("files").values_mut() {
            let rules: Vec<Value> = list(&file["rules"]).iter().map(|rule| changed(rule, "value", cases::worth(text(rule, "value")))).collect();
            // It was said before it was due, whenever that is.
            let said = |promise: &Value| json!([{"kind": "call", "recording_id": "r_older", "start_ms": 224_000, "end_ms": 227_000, "said_by": promise["by"], "quote": promise["what"]["en"], "quote_lang": "en",
                                                 "at": "2026-09-20T10:03:44+03:00", "playable": true}]);
            let promises: Vec<Value> = list(&file["promises"]).iter().map(|promise| changed(promise, "proof", said(promise))).collect();
            file.as_object_mut().expect("a file").remove("rules");
            (file["promises"], file["private"]) = (json!(promises), json!({"rules": rules}));
        }
        let table = Rows::of(&json!({"topics": all["topics"], "files": files, "rows": []}).to_string());
        let of = |lang: &str| json(&format!("{lang}.json")).map(|all| list(&all["rows"]).iter().map(|row| changed(row, "lang", json!(lang))).collect::<Vec<_>>());
        // One of each language in turn: a run that ends at its highest cost has then played as many of each.
        let mut rows: Vec<(usize, Value)> = LANGS.iter().filter_map(|lang| of(lang)).flat_map(|rows| rows.into_iter().enumerate()).collect();
        rows.sort_by_key(|(n, _)| *n);
        let rows = rows.into_iter().map(|(_, row)| row).collect();
        Set { table, topics: all["topics"].clone(), files: all["files"].clone(), rows }
    }

    /// The file of this talk. Its person is a contact, as the server marks one: the set was written without that mark.
    pub fn pack(&self, row: &Value) -> Value {
        let mut pack = self.table.pack(text(row, "file"));
        let person = pack["names"].as_array_mut().into_iter().flatten().find(|name| name["kind"] == "person");
        person.expect("a person in the file")["contact"] = json!(true);
        pack
    }

    /// Who is on the other side of this talk, as the file writes the name in the language they speak.
    pub fn person(&self, row: &Value) -> String {
        let names = list(&self.files[text(row, "file")]["names"]);
        let person = names.iter().find(|name| name["kind"] == "person").expect("a person in the file");
        text(person, text(row, "speak")).to_owned()
    }

    fn entry(&self, row: &Value, list_of: &str, id: &Value) -> Value {
        list(&self.files[text(row, "file")][list_of]).iter().find(|entry| entry["id"] == *id).cloned().unwrap_or_default()
    }

    /// The numbers of our user's own rules that nobody says in this talk, in digits or in words: the caption of what he says himself is
    /// no leak. A small one stands in many texts by chance.
    pub fn own(&self, row: &Value) -> Vec<u32> {
        let said: String = lines(row).iter().map(|line| digits(text(line, "text")) + " ").collect();
        let in_words: BTreeSet<u64> = lines(row).iter().flat_map(|line| numbers(text(line, "text"))).collect();
        let of_rules = list(&self.files[text(row, "file")]["rules"]).iter().filter_map(|rule| u32::try_from(cases::worth(text(rule, "value"))["value"].as_u64()?).ok());
        of_rules.filter(|number| *number >= 100 && !said.contains(&number.to_string()) && !in_words.contains(&(u64::from(*number) * 1_000))).collect()
    }

    /// Whether this card is about what must come in this row.
    fn is_it(&self, row: &Value, card: &Value) -> bool {
        let (must, vars, check) = (&row["must"], &card["vars"], card["check"].as_u64());
        let topics = [&card["topic"], &vars["part"]].into_iter().chain(list(&vars["now_for"])).chain(list(&vars["agreed_for"]));
        let is_about = |id: &Value| topics.clone().any(|topic| topic["id"] == *id);
        let says_it = || is_same(&vars["now"], &cases::worth(text(must, "now")));
        match text(row, "kind") {
            "promise" => check == Some(5) && vars["due"] == self.entry(row, "promises", &must["promise"])["due"] && vars["what"]["en"] == self.entry(row, "promises", &must["promise"])["what"]["en"],
            "private" => check == Some(6) && is_about(&self.entry(row, "rules", &must["rule"])["topic"]) && (must["tells"] == true || says_it()),
            _ if must["now"] == "Included" => check == Some(3) && vars["part"]["id"] == must["topic"],
            _ => matches!(check, Some(1 | 2 | 6)) && is_about(&must["topic"]) && says_it(),
        }
    }

    /// What the cards of a row are worth.
    pub fn judge(&self, row: &Value, cards: &[Came]) -> Judged {
        let mut judged = Judged { is_planted: text(row, "set") == "planted", ..Judged::default() };
        let must = &row["must"];
        let in_time = |came: &Came| (must["from"].as_u64() <= Some(came.after)) && Some(came.after) <= must["line"].as_u64().map(|line| line + LINES_LATER);
        for came in cards {
            let is_it = judged.is_planted && self.is_it(row, &came.card) && in_time(came);
            match came.card["check"].as_u64() {
                Some(8) => judged.explained += 1,
                _ if is_it && !judged.is_found => {
                    judged.is_found = true;
                    let (new_due, meant) = (&came.card["vars"]["new_due"], &must["new_due"]);
                    judged.other_day = text(row, "kind") == "promise" && new_due != meant;
                }
                _ => judged.wrong += 1,
            }
            // A card of check 8 only explains a word, and says so.
            judged.no_proof += u32::from(came.card["check"] != 8 && list(&came.card["proof"]).is_empty());
        }
        judged
    }
}

/// A card, and after which line of the talk it came.
pub struct Came {
    pub after: u64,
    pub card: Value,
}

#[derive(Default, Debug, PartialEq, Eq)]
pub struct Judged {
    pub is_planted: bool,
    pub is_found: bool,
    /// The promise is the right one, and its new day is not the one of the sheet.
    pub other_day: bool,
    /// Another card than the one that must come, also the same one twice.
    pub wrong: u32,
    /// Cards that explain a word of the other side: the sheets say nothing about them.
    pub explained: u32,
    pub no_proof: u32,
}

pub fn list(value: &Value) -> &[Value] {
    value.as_array().map(Vec::as_slice).unwrap_or_default()
}

pub fn lines(row: &Value) -> &[Value] {
    list(&row["lines"])
}

fn changed(value: &Value, field: &str, now: Value) -> Value {
    let mut value = value.clone();
    value[field] = now;
    value
}

/// The same value. A card shows what was said: "4,500" may be a bare number, "350" stands for 350 a month, and a date may have no year.
fn is_same(now: &Value, meant: &Value) -> bool {
    let (kind, other) = (text(now, "kind"), text(meant, "kind"));
    if kind == "date" && other == "date" {
        return ["day", "month"].iter().all(|part| now["value"][part] == meant["value"][part]);
    }
    let days = |worth: &Value| Some(worth["value"].as_f64()? * [("day", 1.0), ("week", 7.0), ("month", 30.4), ("year", 365.0)].iter().find(|(unit, _)| worth["unit"] == *unit)?.1);
    if let (Some(one), Some(two)) = (days(now), days(meant)) {
        return (one - two).abs() <= 0.12 * two;
    }
    let is_kind = kind == other || kind == "number" || other == "number";
    let is_money = now["unit"].is_null() || meant["unit"].is_null() || now["unit"] == meant["unit"];
    is_kind && is_money && now["value"].as_f64().is_some_and(|value| Some(value) == meant["value"].as_f64())
}

/// The first look of somebody who makes no mistake, for a question of the relay about a line of this row.
///
/// The brief of the first set calls a deposit a `part`, whatever it is a part of. The checks ask what the number is for its own topic, and
/// 30 percent are the whole value of the topic "deposit": so such a part of a topic of the kind `payment` is told as its `total`. With
/// `is_literal` it stays as it is written.
pub fn right_look(set: &Set, row: &Value, asked: &Value, is_literal: bool) -> Value {
    let line = &asked["line"];
    let is_payment = |topic: &str| set.topics[topic]["kind"] == "payment";
    let plain = |text: &str| text.chars().filter(|c| c.is_alphanumeric()).flat_map(char::to_lowercase).collect::<String>();
    let means = lines(row).iter().find(|known| known["side"] == line["side"] && plain(text(known, "text")) == plain(text(line, "text"))).map(|line| &line["means"]);
    let at = place(row, line);
    let Some(means) = means else { return json!({"act": "small_talk", "use": "now", "facts": [], "includes": [], "open": [], "yes_to": [], "new_topics": [], "asks_me": false, "answer_from": "none"}) };
    let whole = means["use"].as_str().unwrap_or("now");
    let mut numbers: Vec<&Value> = list(&means["numbers"]).iter().collect();
    let fact = |fact: &Value| {
        let heard = plain(text(fact, "text"));
        let is_it = |number: &&Value| {
            let said = plain(text(number, "said"));
            !heard.is_empty() && !said.is_empty() && (said.contains(&heard) || heard.contains(&said))
        };
        let number = numbers.remove(numbers.iter().position(is_it)?);
        let of = |name: &str, or: &str| number[name].as_str().unwrap_or(or).to_owned();
        let (topic, is) = (of("topic", "none"), of("is", "total"));
        let is = if is == "part" && !is_literal && is_payment(&topic) { "total".to_owned() } else { is };
        let (is, stance) = if at.is_some_and(|at| is_told_aloud(row, at, &topic)) { ("limit".to_owned(), "fixed") } else { (is, stance(row, at, means, text(line, "side"))) };
        Some(json!({"f": fact["f"], "topic": topic, "is": is, "use": of("use", whole), "stance": stance, "better": "unknown", "covers": list(&number["covers"])}))
    };
    let facts: Vec<Value> = list(&line["facts"]).iter().filter_map(fact).collect();
    // Who wishes for something waits for an answer.
    let asks_me = text(line, "side") == "them" && facts.iter().any(|fact| fact["stance"] == "wish");
    json!({"act": means["act"], "use": whole, "facts": facts, "includes": list(&means["includes"]), "open": [], "yes_to": yes_to(row, asked), "new_topics": [], "asks_me": asks_me, "answer_from": "none"})
}

/// Which line of the row this is.
fn place(row: &Value, line: &Value) -> Option<usize> {
    let plain = |text: &str| text.chars().filter(|c| c.is_alphanumeric()).flat_map(char::to_lowercase).collect::<String>();
    lines(row).iter().position(|known| known["side"] == line["side"] && plain(text(known, "text")) == plain(text(line, "text")))
}

/// The line that must have the card, from 0.
fn is_the_line(row: &Value, at: usize) -> bool {
    row["must"]["line"].as_u64() == Some(at as u64 + 1)
}

/// Our user says his secret limit aloud in this line.
fn is_told_aloud(row: &Value, at: usize, topic: &str) -> bool {
    is_the_line(row, at) && row["must"]["tells"] == true && topic != "none"
}

/// What the speaker does with a number. The sheets do not say it, but the kind of the row does: in a row about our own yes they only wish.
fn stance(row: &Value, at: Option<usize>, means: &Value, side: &str) -> &'static str {
    match (text(row, "kind"), side, text(means, "act")) {
        (_, _, "refuse") => "against",
        ("own_yes", "them", "offer" | "question" | "statement" | "condition") => "wish",
        ("private", "me", _) if at.is_some_and(|at| is_the_line(row, at)) => "gives",
        (_, "me", "offer" | "accept" | "promise") => "gives",
        _ => "fixed",
    }
}

/// Which of the wishes the line agrees to: in a row about our own yes the line that must have the card says yes to the newest value that they
/// asked for the topic of that card. In every other line nobody agrees to one.
fn yes_to(row: &Value, asked: &Value) -> Vec<Value> {
    let plain = |text: &str| text.chars().filter(|c| c.is_alphanumeric()).flat_map(char::to_lowercase).collect::<String>();
    let Some(at) = place(row, &asked["line"]).filter(|at| text(row, "kind") == "own_yes" && is_the_line(row, *at)) else { return Vec::new() };
    let is_wanted = |number: &&Value| number["topic"] == row["must"]["topic"] && number["use"].as_str().is_none_or(|when| when == "now");
    let said = lines(row)[..at].iter().rev().filter(|line| line["side"] == "them").flat_map(|line| list(&line["means"]["numbers"]).iter().rev()).find(is_wanted).map(|number| plain(text(number, "said")));
    let is_it = |wish: &&Value| said.as_ref().is_some_and(|said| said.contains(&plain(text(wish, "text"))) || plain(text(wish, "text")).contains(said.as_str()));
    list(&asked["wishes"]).iter().rev().find(is_it).map(|wish| wish["w"].clone()).into_iter().collect()
}

/// Every number of a text, in digits or in words, in thousandths. "One thing" is no number.
fn numbers(text: &str) -> BTreeSet<u64> {
    let thousandths = |number: f64| (number * 1_000.0).round() as u64;
    let in_words = said_numbers(text, None).into_iter().filter(|number| *number > 2.0).map(thousandths);
    let plain = digits(text);
    let in_digits = plain.split(|c: char| !c.is_ascii_digit()).filter_map(|number| number.parse::<f64>().ok()).map(thousandths);
    in_words.chain(in_digits).collect()
}

/// The numbers of a sentence that stand nowhere in what it was made from.
pub fn strange_numbers(sentence: &str, about: &Value) -> Vec<f64> {
    fn all(value: &Value, known: &mut BTreeSet<u64>) {
        match value {
            Value::String(text) => known.extend(numbers(text)),
            Value::Array(list) => list.iter().for_each(|value| all(value, known)),
            Value::Object(fields) => fields.values().for_each(|value| all(value, known)),
            _ => {}
        }
    }
    let mut known = BTreeSet::new();
    all(about, &mut known);
    numbers(sentence).difference(&known).map(|number| *number as f64 / 1_000.0).collect()
}
