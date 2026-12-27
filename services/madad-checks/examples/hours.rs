//! How often the checks speak in ordinary talk, and how often they are right (docs/MADAD_CHECKS.md, section 8): invented calls
//! with their answer sheets in, **only numbers out**, because some of these calls are a secret of the one who measures.
//!
//! `cargo run --release --example hours -- CALLS PACKS [--look sheet|careless|wild|none] [--said-counts] [--days-off] [--where]`
//!
//! `CALLS` holds `<id>.json`: the lines with their times, the few moments where a card is right, the moments that only look like
//! one, and for every number whose point it is and how it was said. `PACKS` holds `<id>.pack.json`, what the server knows before
//! the call; `point` at a topic says which point of the sheet it is, and `agreed` holds what both say yes to during the call, with the line.
//!
//! `--look`, who answers the first look:
//! - `sheet`: what the sheet says, as a model without a mistake would.
//! - `careless`: it knows the topic, but takes every example, every old price and every price of another person for an offer of now, and
//!   every topic in a sentence for a part of the price.
//! - `wild`: the same, and every number that belongs to nothing goes to a topic of its kind.
//! - `none`: no answer ever comes.
//!
//! `--days-off`: with the cards of check 4, also while the product does not show them.
//!
//! `--said-counts`: what the file only holds as said, not as agreed, is compared too. `--where`: line, check and point of every card, for
//! the open calls only.
//!
//! A card is right when the sheet has a moment for its point in the same line or up to three lines before, once for each moment. Every
//! other card is wrong, also one that nobody thought of.

use std::collections::BTreeMap;
use std::path::Path;
use std::process::ExitCode;

use madad_checks::{Checks, Look, Out, Pack, Step};
use madad_core::key_facts::said_numbers;
use madad_core::names::NameList;
use madad_record::facts::{HeardLine, finished};
use madad_record::record::{Heard, Line, Side, State};
use serde_json::{Value, json};

/// One hour of ordinary talk. A written call has fewer words in a minute than a spoken one, so the clock alone flatters.
const WORDS_IN_AN_HOUR: f64 = 9_000.0;
/// So many lines after the moment a card still belongs to it.
const LINES_LATER: u64 = 3;
/// So many cards prove 95 of 100, with none, one and two wrong ones among them (one-sided, 95 percent sure).
const ENOUGH: [u32; 3] = [59, 93, 124];

#[derive(Clone, Copy, PartialEq, PartialOrd)]
enum Looks {
    None,
    Sheet,
    Careless,
    Wild,
}

struct Options {
    looks: Looks,
    said_counts: bool,
    days_off: bool,
    says_where: bool,
}

/// What came of the cards of one check in one language.
#[derive(Clone, Copy, Default)]
struct Cards {
    right: u32,
    /// The sheet names this moment as one that only looks like it.
    trap: u32,
    /// The sheet says nothing about it. Wrong as well.
    unlisted: u32,
}

#[derive(Default)]
struct Tally {
    calls: u32,
    minutes: f64,
    words: u32,
    /// The moments where a card is right, those that got one, and those whose point is not in the pack.
    moments: u32,
    found: u32,
    not_in_pack: u32,
    /// Numbers of the sheet that were not found in the facts of their line.
    lost: u32,
    cards: BTreeMap<u64, Cards>,
    quiet: BTreeMap<String, u32>,
}

fn main() -> ExitCode {
    let mut options = Options { looks: Looks::Sheet, said_counts: false, days_off: false, says_where: false };
    let mut folders = Vec::new();
    let mut args = std::env::args().skip(1);
    while let Some(arg) = args.next() {
        match arg.as_str() {
            "--said-counts" => options.said_counts = true,
            "--days-off" => options.days_off = true,
            "--where" => options.says_where = true,
            "--look" => {
                options.looks = match args.next().as_deref() {
                    Some("sheet") => Looks::Sheet,
                    Some("careless") => Looks::Careless,
                    Some("wild") => Looks::Wild,
                    Some("none") => Looks::None,
                    _ => return usage(),
                }
            }
            _ => folders.push(arg),
        }
    }
    let [calls, packs] = folders.as_slice() else { return usage() };
    let mut names: Vec<String> = std::fs::read_dir(calls).into_iter().flatten().flatten().filter_map(|file| Some(file.file_name().to_str()?.strip_suffix(".json")?.to_string())).collect();
    names.sort_unstable();
    let mut all: BTreeMap<String, Tally> = BTreeMap::new();
    for name in names {
        let (Some(call), Some(pack)) = (read(&Path::new(calls).join(format!("{name}.json"))), read(&Path::new(packs).join(format!("{name}.pack.json")))) else {
            eprintln!("{name}: no call or no pack that can be read");
            return ExitCode::from(1);
        };
        let language = call["language"].as_str().unwrap_or("?").to_string();
        measure(&name, &call, pack, &options, all.entry(language).or_default());
    }
    report(&all);
    ExitCode::SUCCESS
}

fn usage() -> ExitCode {
    eprintln!("hours CALLS PACKS [--look sheet|careless|wild|none] [--said-counts] [--days-off] [--where]");
    ExitCode::from(2)
}

fn read(path: &Path) -> Option<Value> {
    serde_json::from_str(&std::fs::read_to_string(path).ok()?).ok()
}

fn list(value: &Value) -> impl Iterator<Item = &Value> {
    value.as_array().into_iter().flatten()
}

fn measure(name: &str, call: &Value, mut pack: Value, options: &Options, tally: &mut Tally) {
    if options.said_counts {
        for topic in pack["topics"].as_array_mut().into_iter().flatten().filter(|topic| topic["deal"].is_null()) {
            topic["deal"] = topic["last"].clone();
        }
    }
    let sheet = Sheet { call, pack: &pack, looks: options.looks };
    let mut checks = if options.days_off { Checks::with_days_off() } else { Checks::new() };
    let offset = if call["tz"] == "Asia/Karachi" { "+05:00" } else { "+03:00" };
    let country = if call["tz"] == "Asia/Karachi" { "PK" } else { "SA" };
    let side = json!({"lang": sheet.language(), "tz": call["tz"], "country": country});
    let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": format!("{}:00{offset}", call["start"].as_str().unwrap_or_default()),
                       "level": "needed", "file_id": pack["file_id"], "sides": {"me": side, "them": side}});
    checks.state(&serde_json::from_value(state).expect("a state of the call"), 0);
    checks.pack(checks.pick(), Pack::read(&pack.to_string()).expect("a pack"));

    let mut moments: Vec<(u64, &str)> = list(&call["right_moments"]).filter_map(|moment| Some((moment["n"].as_u64()?, moment["point"].as_str()?))).collect();
    tally.calls += 1;
    tally.moments += moments.len() as u32;
    tally.not_in_pack += moments.iter().filter(|(_, point)| sheet.topics(point).next().is_none()).count() as u32;
    let mut last = 0;
    let mut quiet_at: BTreeMap<u64, String> = BTreeMap::new();
    for said in list(&call["lines"]) {
        let before = checks.counts().quiet;
        let (n, text) = (said["n"].as_u64().unwrap_or_default(), said["text"].as_str().unwrap_or_default());
        last = said["at_ms"].as_u64().unwrap_or(last);
        tally.words += text.split_whitespace().count() as u32;
        let line = sheet.line(said);
        let (step, mut out) = checks.line(&line);
        if let Step::Look(id) = step {
            out.extend(match options.looks {
                Looks::None => checks.no_look(&id),
                _ => {
                    let question = checks.question(&id).and_then(|question| serde_json::from_str::<Value>(&question.call()).ok()).unwrap_or_default();
                    let (answer, lost) = sheet.answer(n, text, &question["line"]["facts"]);
                    tally.lost += lost;
                    checks.look(&id, Look::new(answer))
                }
            });
        }
        if let Some(deal) = sheet.agreed(n) {
            out.extend(checks.deal(&serde_json::from_value(deal).expect("the deal of this call")));
        }
        for card in out.iter().filter_map(|out| if let Out::Card(_) = out { serde_json::to_value(out).ok() } else { None }) {
            let item = &card["card"]["item"];
            checks.shown(item["id"].as_str().unwrap_or_default());
            let points = sheet.points(item);
            let check = item["check"].as_u64().unwrap_or_default();
            let cards = tally.cards.entry(check).or_default();
            // A moment is worth one card: the second one says nothing new.
            let moment = moments.iter().position(|(at, point)| (*at..=at + LINES_LATER).contains(&n) && points.contains(point));
            let is_trap = list(&call["looks_like_it_but_is_not"]).any(|trap| trap["n"].as_u64() == Some(n));
            let (count, word) = match moment {
                Some(moment) => {
                    moments.remove(moment);
                    tally.found += 1;
                    (&mut cards.right, "right")
                }
                None if is_trap => (&mut cards.trap, "a trap"),
                None => (&mut cards.unlisted, "not on the sheet"),
            };
            *count += 1;
            if options.says_where {
                println!("{name} line {n}: check {check}, {}: {word}", points.join(" and "));
            }
        }
        let now = checks.counts().quiet;
        let rules: Vec<&str> = now.iter().filter(|(rule, times)| before.get(*rule) != Some(times)).map(|(rule, _)| *rule).collect();
        quiet_at.insert(n, rules.join(", "));
    }
    if options.says_where {
        moments.iter().for_each(|(n, point)| println!("{name} line {n}: {point} got no card ({})", quiet_at.get(n).map_or("", String::as_str)));
    }
    tally.minutes += last as f64 / 60_000.0;
    for (rule, times) in checks.counts().quiet {
        *tally.quiet.entry(rule.into()).or_default() += times;
    }
}

struct Sheet<'a> {
    call: &'a Value,
    pack: &'a Value,
    looks: Looks,
}

impl<'a> Sheet<'a> {
    /// "ur-en" is Urdu with English words in it.
    fn language(&self) -> &'a str {
        self.call["language"].as_str().and_then(|language| language.split('-').next()).unwrap_or("en")
    }

    fn topics(&self, point: &str) -> impl Iterator<Item = &'a Value> {
        list(&self.pack["topics"]).filter(move |topic| topic["point"] == point)
    }

    /// The points a card speaks about, as the sheet calls them.
    fn points(&self, item: &Value) -> Vec<&'a str> {
        let text = item.to_string();
        let is_in = |topic: &&Value| text.contains(&format!("\"id\":{}", topic["id"]));
        let mut points: Vec<&str> = list(&self.pack["topics"]).filter(is_in).filter_map(|topic| topic["point"].as_str()).collect();
        points.dedup();
        points
    }

    fn line(&self, said: &Value) -> Line {
        let (n, start_ms, text) = (said["n"].as_u64().unwrap_or_default(), said["at_ms"].as_u64().unwrap_or_default(), said["text"].as_str().unwrap_or_default());
        let is_latin = !text.chars().any(|c| c.is_alphabetic() && !c.is_ascii());
        let lang = if is_latin { "en" } else { self.language() };
        let end_ms = start_ms + 1_000;
        let who = said["who"].as_str().unwrap_or_default();
        let side = if who == "me" { Side::Me } else { Side::Them };
        let id = format!("{}-{n}", if side == Side::Me { "me" } else { "them" });
        let (shown, mut facts) = finished(&HeardLine { text, lang, start_ms, end_ms, words: &[] }, &NameList::new(&[]));
        let ids: Vec<String> = (1..=facts.len()).map(|i| format!("{id}/f{i}")).collect();
        for (fact, id) in facts.iter_mut().zip(&ids) {
            (fact.id, fact.state) = (id.clone(), State::Clear);
            if let Some(range) = &mut fact.range {
                range.with = range.with[1..].parse::<usize>().ok().and_then(|other| ids.get(other)).cloned().unwrap_or_default();
            }
        }
        Line {
            id,
            side,
            n: n as u32,
            rev: 1,
            state: State::Clear,
            start_ms,
            end_ms: Some(end_ms),
            lang: Some(lang.into()),
            dialect: None,
            speaker: (side == Side::Them).then(|| who.into()),
            echo: false,
            cut: false,
            sound: None,
            ears: 2,
            ear2: None,
            heard: Some(Heard { text: text.into(), conf: None }),
            shown,
            translation: None,
            facts,
        }
    }

    fn is_named(topic: &Value, text: &str) -> bool {
        let text = text.to_lowercase();
        topic["words"].as_object().into_iter().flat_map(|by_lang| by_lang.values()).flat_map(list).filter_map(Value::as_str).any(|word| text.contains(&word.to_lowercase()))
    }

    /// What the first look says about line `n`, and how many numbers of the sheet are in none of its facts.
    fn answer(&self, n: u64, text: &str, asked: &Value) -> (Value, u32) {
        let mut rows: Vec<&Value> = list(&self.call["numbers"]).filter(|row| row["n"].as_u64() == Some(n)).collect();
        let of_a_point = rows.iter().filter(|row| row["for"] != "other").count();
        let about = rows.iter().find(|row| row["for"] != "other").or(rows.first()).map_or("", |row| row["act"].as_str().unwrap_or_default());
        let is_careful = self.looks == Looks::Sheet;
        let act = match about {
            _ if !is_careful => "offer",
            "offer" | "example" => "offer",
            "question" => "question",
            "refused" => "refuse",
            _ => "statement",
        };
        let lang = self.language();
        let mut facts = Vec::new();
        let mut placed = 0;
        for fact in list(asked) {
            let words = fact["text"].as_str().unwrap_or_default();
            let numbers = said_numbers(words, Some(lang));
            let is_it = |row: &&Value| {
                let said = row["said"].as_str().unwrap_or_default();
                said.contains(words) || words.contains(said) || (!numbers.is_empty() && said_numbers(said, Some(lang)) == numbers)
            };
            let row = rows.iter().position(is_it).map(|at| rows.remove(at));
            let point = row.and_then(|row| row["for"].as_str()).unwrap_or("other");
            placed += usize::from(point != "other");
            let named = self.topics(point).find(|topic| Self::is_named(topic, text));
            let topic = named.or_else(|| self.topics(point).next()).or_else(|| if self.looks == Looks::Wild { self.anything_like(fact) } else { None });
            let when = match row.and_then(|row| row["act"].as_str()) {
                Some(when @ ("past" | "example" | "other_person")) if is_careful => when,
                _ => "now",
            };
            // The sheet says it when a number is only a part of the price, a change, the tax or the price of one, and when one price
            // pays for several points. A careless look does not.
            let sheet = row.filter(|_| is_careful);
            let is = sheet.and_then(|row| row["is"].as_str()).unwrap_or("total");
            let pays_for = sheet.into_iter().flat_map(|row| list(&row["covers"])).filter_map(Value::as_str);
            let covers: Vec<&Value> = pays_for.filter_map(|point| self.topics(point).next()).map(|topic| &topic["id"]).collect();
            facts.push(match topic {
                Some(topic) => json!({"f": fact["f"], "topic": topic["id"], "is": is, "use": when, "covers": covers}),
                None => json!({"f": fact["f"], "topic": "none", "is": "other", "use": when, "covers": []}),
            });
        }
        let is_moment = |point: &Value| list(&self.call["right_moments"]).any(|moment| moment["n"].as_u64() == Some(n) && moment["point"] == *point);
        let apart = list(&self.pack["topics"]).filter(|topic| !topic["apart"].is_null());
        let includes: Vec<&Value> = apart.filter(|topic| is_moment(&topic["point"]) || (!is_careful && Self::is_named(topic, text))).map(|topic| &topic["id"]).collect();
        let answer = json!({"act": act, "use": "now", "facts": facts, "includes": includes, "new_topics": [], "asks_me": false, "answer_from": "none"});
        (answer, (of_a_point - placed) as u32)
    }

    /// The first topic of the pack with a deal of the kind of this fact.
    fn anything_like(&self, fact: &Value) -> Option<&'a Value> {
        list(&self.pack["topics"]).find(|topic| {
            let kind = &topic["deal"]["value"]["kind"];
            *kind == fact["kind"] || (fact["kind"] == "number" && *kind == "amount")
        })
    }

    /// What both said yes to in line `n`: "Agreed in the call" sends it right after.
    fn agreed(&self, n: u64) -> Option<Value> {
        let proof = json!([{"kind": "user", "text": "Yes", "at": "2026-12-22T11:03:00+03:00"}]);
        let yes = list(&self.pack["agreed"]).filter(|yes| yes["n"].as_u64() <= Some(n));
        let items = yes.filter_map(|yes| {
            let topic = list(&self.pack["topics"]).find(|topic| topic["id"] == yes["topic"])?;
            Some(json!({"id": yes["topic"], "version": yes["n"], "topic": {"id": yes["topic"], "names": three(&topic["names"])}, "deal": {"value": yes["value"], "proof": proof}}))
        });
        let is_now = list(&self.pack["agreed"]).any(|yes| yes["n"].as_u64() == Some(n));
        is_now.then(|| json!({"state": "draft", "file_id": self.pack["file_id"], "items": items.collect::<Vec<_>>()}))
    }
}

/// A label has all three names.
fn three(names: &Value) -> Value {
    let any = names.as_object().and_then(|names| names.values().next()).cloned().unwrap_or_default();
    let name = |lang: &str| names.get(lang).unwrap_or(&any).clone();
    json!({"en": name("en"), "ar": name("ar"), "ur": name("ur")})
}

fn report(all: &BTreeMap<String, Tally>) {
    let mut total = Tally::default();
    println!("language  calls  minutes  words  | cards  right  trap  not on the sheet | moments  found  not in the pack | cards an hour: by the clock, by 9,000 words");
    for (language, tally) in all {
        row(language, tally);
        total.calls += tally.calls;
        total.minutes += tally.minutes;
        total.words += tally.words;
        total.moments += tally.moments;
        total.found += tally.found;
        total.not_in_pack += tally.not_in_pack;
        total.lost += tally.lost;
        for (check, cards) in &tally.cards {
            let sum = total.cards.entry(*check).or_default();
            (sum.right, sum.trap, sum.unlisted) = (sum.right + cards.right, sum.trap + cards.trap, sum.unlisted + cards.unlisted);
        }
        for (rule, times) in &tally.quiet {
            *total.quiet.entry(rule.clone()).or_default() += times;
        }
    }
    row("all", &total);
    for (check, cards) in &total.cards {
        println!("check {check}: {} right, {} wrong", cards.right, cards.trap + cards.unlisted);
    }
    let (right, wrong) = total.cards.values().fold((0, 0), |(right, wrong), cards| (right + cards.right, wrong + cards.trap + cards.unlisted));
    let is_proven = ENOUGH.get(wrong as usize).is_some_and(|enough| right + wrong >= *enough);
    println!("{right} of {} cards right. 95 of 100: {}", right + wrong, if is_proven { "proven" } else { "not proven, too few cards or too many wrong ones" });
    println!("numbers of the sheet that no fact of their line holds: {}", total.lost);
    let quiet: Vec<String> = total.quiet.iter().map(|(rule, times)| format!("{rule} {times}")).collect();
    println!("kept quiet by: {}", quiet.join(", "));
}

fn row(language: &str, tally: &Tally) {
    let sum = |of: fn(&Cards) -> u32| tally.cards.values().map(of).sum::<u32>();
    let (right, trap, unlisted) = (sum(|cards| cards.right), sum(|cards| cards.trap), sum(|cards| cards.unlisted));
    let cards = f64::from(right + trap + unlisted);
    println!(
        "{language:8}  {:5}  {:7.1}  {:5}  | {cards:5}  {right:5}  {trap:4}  {unlisted:16} | {:7}  {:5}  {:15} | {:.1}, {:.1}",
        tally.calls,
        tally.minutes,
        tally.words,
        tally.moments,
        tally.found,
        tally.not_in_pack,
        cards * 60.0 / tally.minutes.max(1.0),
        cards * WORDS_IN_AN_HOUR / f64::from(tally.words.max(1)),
    );
}
