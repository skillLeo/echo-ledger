//! Whole calls through the record. A saved call goes in as the inputs it must have come from; what comes out keeps every
//! rule of the contract and is the same call again: the same lines, cards, sentences and deals, each within 0.3 s.
//!
//! The saved calls are those of the player (`tools/madad-pretend-call/calls/`), or of the folder in `MADAD_CALLS`, and one
//! small one that lives here. `MADAD_OUT=<folder>` keeps what came out, for the player's own checks.

mod support;

use std::collections::BTreeMap;

use madad_record::Input;
use madad_record::input::{By, FactNews, FromChecks, WhyNot};
use madad_record::output::{Job, Out};
use madad_record::record::{Fact, Line, Side, State, TranslationState};
use madad_record::{Now, output::Message};
use serde::Deserialize;
use serde_json::{Map, Value, json};

use support::compare::{Difference, compare};
use support::judge::{RULES, Setting, judge};
use support::made_up::{Ear2Says, Ends, Others, Talk, kind, not_again};
use support::reader::Reader;
use support::run::{AsWritten, Fed, Played, RUN_RULES, Record, STRANGE, What, facts_are_read, play, play_with};
use support::saved::{self, Clock, Envelope, START, Saved, Sent};
use support::text::Units;
use support::unplay::{Script, unplay};

fn little() -> Saved {
    Saved::read(include_str!("support/little-call.jsonl")).expect("the small call can be read")
}

/// A call in which the engines write a coin, a "not" and a name's neighbour in their own way, and the screen in the usual one.
fn written() -> Saved {
    Saved::read(include_str!("support/written-call.jsonl")).expect("the written call can be read")
}

fn all() -> Vec<Saved> {
    let mut all = vec![little(), written()];
    all.extend(saved::all());
    all
}

// ---------------------------------------------------------------- the harness itself

#[test]
fn the_saved_calls_keep_every_rule() {
    let mut wrong = 0;
    for call in all() {
        let found = judge(&call.sent, Setting::of(call.clock.clone()));
        println!("{}: {} messages, {} broken rules", call.name, call.sent.len(), found.broken.len());
        for broken in &found.broken {
            println!("  {broken}");
        }
        wrong += found.broken.len();
    }
    assert_eq!(wrong, 0, "a saved call breaks the contract");
}

/// The small call with something wrong in it.
struct Bent {
    rows: Vec<(u64, Value)>,
}

impl Bent {
    /// The message number `seq` of the small call.
    fn at(&mut self, seq: usize) -> &mut Value {
        &mut self.rows[seq - 1].1
    }

    fn set(&mut self, seq: usize, path: &str, value: Value) {
        *self.at(seq).pointer_mut(path).unwrap_or_else(|| panic!("message {seq} has no {path}")) = value;
    }

    fn fields(&mut self, seq: usize, path: &str) -> &mut Map<String, Value> {
        self.at(seq).pointer_mut(path).and_then(Value::as_object_mut).unwrap_or_else(|| panic!("message {seq} has no {path}"))
    }

    fn add(&mut self, seq: usize, path: &str, field: &str, value: Value) {
        self.fields(seq, path).insert(field.into(), value);
    }

    fn cut(&mut self, seq: usize, path: &str, field: &str) {
        self.fields(seq, path).remove(field);
    }

    /// Numbers again from 1, and the lines too.
    fn count(&mut self) {
        let mut revs: BTreeMap<String, u64> = BTreeMap::new();
        for (k, (_, row)) in self.rows.iter_mut().enumerate() {
            row["seq"] = (k as u64 + 1).into();
            if let Some(id) = row.pointer("/data/line/id").and_then(Value::as_str).map(String::from) {
                let rev = revs.entry(id).or_insert(0);
                *rev += 1;
                row["data"]["line"]["rev"] = (*rev).into();
            }
        }
    }

    fn drop(&mut self, seq: usize) {
        self.rows.remove(seq - 1);
        self.count();
    }

    fn again(&mut self, seq: usize, after: usize) {
        let mut row = self.rows[seq - 1].clone();
        row.0 = self.rows[after - 1].0;
        row.1["at_ms"] = self.rows[after - 1].1["at_ms"].clone();
        self.rows.insert(after, row);
        self.count();
    }

    /// All later messages come `ms` later, with the recording running on.
    fn later(&mut self, seq: usize, ms: u64) {
        for (steady, row) in &mut self.rows[seq - 1..] {
            *steady += ms;
            row["at_ms"] = (row["at_ms"].as_u64().expect("a time") + ms).into();
        }
    }
}

/// The second card is about a day off: its week begins `late` days late, and `better` is the better day.
fn day_off(c: &mut Bent, late: u64, better: &str) {
    let days: Vec<Value> = (11 + late..18 + late).map(|day| json!({"date": format!("2027-01-{day}"), "off": day >= 15})).collect();
    let vars = json!({"date": "2027-01-15", "country": "SA", "reason": "weekend", "better": better, "days": days});
    c.set(33, "/data/card/check", json!(4));
    c.set(33, "/data/card/vars", vars);
}

/// The second sentence tells of these lines what was missed, and maybe one thing more.
fn was_missed(c: &mut Bent, lines: Value, more: Option<(&str, Value)>) {
    let points: Vec<Value> = lines.as_array().expect("lines").iter().map(|line| json!({"line_id": line, "text": "They told us."})).collect();
    let why = lines.as_array().and_then(|lines| lines.last()).cloned().unwrap_or("them-2".into());
    let say = c.at(35);
    say["data"] = json!({"id": "say-2", "purpose": "missed", "lang": "en", "points": points, "why": {"line_id": why}, "file_id": "p_1"});
    if let Some((field, value)) = more {
        c.add(35, "/data", field, value);
    }
}

/// The second sentence is an answer about our user's first line, and `reason` takes it from the strip before that line goes.
fn answered(c: &mut Bent, reason: &str, more: Option<(&str, Value)>) {
    c.set(
        35,
        "/data",
        json!({"id": "say-2", "purpose": "answer", "lang": "en", "text": "Half of it.", "file_id": "p_1", "why": {"line_id": "me-1"}}),
    );
    if let Some((field, value)) = more {
        c.add(35, "/data", field, value);
    }
    c.drop(51);
    let (steady, mut gone) = (c.rows[36].0, c.at(37).clone());
    gone["data"]["line_id"] = json!("me-1");
    let mut away = gone.clone();
    (away["type"], away["data"]) = (json!("say.gone"), json!({"id": "say-2", "reason": reason}));
    c.rows.splice(37..37, [(steady, away), (steady, gone)]);
    c.count();
}

/// Our user wanted the first fact heard again, and these messages of the round name his command.
fn by_hand(c: &mut Bent, named: &[usize]) {
    // A round of ours begins when its tries do not go on from the ones before.
    c.set(10, "/data/line/facts/0/tries", json!(1));
    c.set(11, "/data/by", json!("user"));
    for seq in named {
        c.add(*seq, "/data", "command_id", json!("k-1"));
    }
}

type Bend = fn(&mut Bent);

/// For every rule at least one call that breaks it. The numbers are the `seq` of the small call.
const BENDS: &[(&str, Bend)] = &[
    ("shape", |c| c.add(9, "/data/line", "note", json!(1))),
    ("shape", |c| c.cut(11, "/data", "by")),
    ("shape", |c| c.add(7, "/data/line/facts/0", "value", json!(15))),
    ("shape", |c| c.set(3, "/data/line/state", json!("held"))),
    ("size", |c| c.add(10, "/data/line/ear2", "text", json!("a".repeat(65_000)))),
    ("writing", |c| c.set(10, "/data/line/ear2/ms", json!(895.0))),
    ("seq", |c| c.set(20, "/seq", json!(21))),
    ("call-id", |c| c.set(20, "/call", json!("c_other"))),
    ("clock", |c| c.set(12, "/at_ms", json!(4_000))),
    ("clock", |c| c.set(50, "/at_ms", json!(22_100))),
    ("first-last", |c| c.drop(52)),
    ("first-last", |c| c.again(12, 52)),
    ("state-order", |c| c.set(49, "/data/state", json!("before"))),
    ("wall", |c| c.set(39, "/data/wall", json!("2026-12-22T11:00:16+03:00"))),
    ("line-id", |c| {
        for seq in 17..=23 {
            c.set(seq, "/data/line/n", json!(2));
            c.set(seq, "/data/line/id", json!("me-2"));
        }
    }),
    ("rev", |c| c.set(12, "/data/line/rev", json!(12))),
    ("order", |c| c.drop(10)),
    ("order", |c| c.again(10, 11)),
    ("order", |c| c.again(45, 46)),
    ("one-moving", |c| {
        // The first line of them never ends.
        c.rows.retain(|(_, row)| row["data"]["line"]["id"] != "them-1" || row["type"] == "line.words");
        c.count();
    }),
    ("pace", |c| {
        for _ in 0..8 {
            c.again(5, 5);
        }
    }),
    ("ends", |c| {
        // Ear 1 is away, and the line goes on without words.
        let mut state = c.at(2).clone();
        state["data"]["captions"] = json!("reconnecting");
        state["at_ms"] = json!(2_600);
        state["data"]["wall"] = json!("2026-12-22T11:00:02+03:00");
        c.rows.drain(5..8);
        c.rows.insert(5, (START + 2_600, state));
        c.later(7, 1_000);
        c.count();
    }),
    ("limit", |c| c.later(10, 1_000)),
    ("limit", |c| c.later(48, 5_000)),
    ("limit", |c| c.later(13, 5_000)),
    ("limit", |c| {
        // The translation of our user's line comes 6.5 s after it.
        c.later(23, 5_500);
    }),
    ("told", |c| c.drop(11)),
    ("times", |c| c.set(10, "/data/line/end_ms", json!(3_500))),
    ("times", |c| c.set(10, "/data/line/facts/0/sound", json!([2_000, 3_700]))),
    ("times", |c| c.set(3, "/data/line/start_ms", json!(1_800))),
    ("length", |c| c.set(9, "/data/line/heard/text", json!("a".repeat(2_001)))),
    ("echo", |c| c.add(9, "/data/line", "echo", json!(true))),
    ("cut", |c| c.add(9, "/data/line", "cut", json!(true))),
    ("cut", |c| c.add(14, "/data/line", "cut", json!(true))),
    ("cut", |c| {
        // The next line of the same side makes one of its values clear.
        for seq in 9..31 {
            if c.at(seq)["data"]["line"]["id"] == "them-1" {
                c.add(seq, "/data/line", "cut", json!(true));
            }
        }
    }),
    ("used", |c| {
        for seq in 9..=52 {
            if c.at(seq)["data"]["line"]["id"] == "them-2" {
                c.add(seq, "/data/line", "cut", json!(true));
            }
        }
    }),
    ("heard", |c| c.set(12, "/data/line/heard/text", json!("I can pay fifteen percent now."))),
    ("words", |c| c.set(12, "/data/line/shown/text", json!("I will pay fifteen percent first."))),
    ("words", |c| c.set(14, "/data/line/shown/text", json!("I can do 15% or 50%? first."))),
    ("words", |c| {
        // It says that it is written in another way than it was heard, but only the words of its facts may be.
        c.set(12, "/data/line/shown/text", json!("I will pay fifteen percent first."));
        c.set(12, "/data/line/facts/0/in_shown", json!([11, 26]));
        c.add(12, "/data/line/shown", "names", json!(true));
    }),
    ("changed", |c| c.set(10, "/data/changed", json!(true))),
    ("changed", |c| c.set(31, "/data/changed", json!(false))),
    ("stable", |c| c.set(7, "/data/line/shown/stable", json!(1))),
    ("stable", |c| c.set(7, "/data/line/shown/stable", json!(3))),
    ("stable", |c| c.set(7, "/data/line/shown/text", json!("We can pay fifteen percent"))),
    ("stable", |c| c.set(6, "/data/line/shown/text", json!("I can"))),
    ("translation", |c| c.cut(3, "/data/line", "translation")),
    ("translation", |c| c.cut(12, "/data/line/facts/0", "in_translation")),
    ("translation", |c| c.set(12, "/data/line/translation/text", json!("أستطيع دفع 50% أولًا."))),
    ("translation", |c| c.set(31, "/data/line/translation/text", json!("أستطيع دفع 15% أولًا."))),
    ("line-state", |c| c.set(10, "/data/line/state", json!("clear"))),
    ("place", |c| c.set(12, "/data/line/facts/0/in_shown", json!([10, 24]))),
    ("place", |c| c.set(12, "/data/line/facts/0/in_shown", json!([25, 25]))),
    ("place", |c| c.set(12, "/data/line/facts/0/in_shown", json!([10, 26]))),
    ("covers", |c| c.set(9, "/data/line/facts/0/in_heard", json!([0, 5]))),
    ("covers", |c| {
        c.set(31, "/data/line/shown/text", json!("I can pay fifteen percent first."));
        c.set(31, "/data/line/facts/0/in_shown", json!([10, 25]));
    }),
    ("covers", |c| c.set(12, "/data/line/facts/0/in_shown", json!([2, 5]))),
    ("covers", |c| c.set(14, "/data/line/shown/text", json!("I can pay 15% or 15%? first."))),
    ("fact-list", |c| c.set(10, "/data/line/facts", json!([]))),
    ("fact-list", |c| c.set(12, "/data/line/facts/0/id", json!("them-1/f3"))),
    ("readings", |c| c.set(12, "/data/line/facts/0/value", json!(16))),
    ("readings", |c| c.set(12, "/data/line/facts/0/readings/1/value", json!(15))),
    ("readings", |c| c.set(12, "/data/line/facts/0/readings", json!([{"value": 15, "text": "fifteen percent", "ears": 1}]))),
    ("ears", |c| c.set(12, "/data/line/facts/0/ears", json!(2))),
    ("ears", |c| {
        c.set(28, "/data/line/facts/1/ears", json!(1));
        c.set(28, "/data/line/facts/1/readings/0/ears", json!(1));
    }),
    ("ears", |c| {
        c.set(28, "/data/line/facts/1/ears", json!(3));
        c.set(28, "/data/line/facts/1/readings/0/ears", json!(3));
    }),
    ("tries", |c| c.set(13, "/data/line/facts/0/tries", json!(3))),
    ("tries", |c| c.set(12, "/data/line/facts/0/tries", json!(2))),
    ("round", |c| c.add(14, "/data", "command_id", json!("k-1"))),
    ("round", |c| by_hand(c, &[11, 13])),
    ("round", |c| by_hand(c, &[11, 14])),
    ("round", |c| by_hand(c, &[11, 13, 14, 31])),
    ("shape", |c| c.add(12, "/data", "command_id", json!("k-1"))),
    ("shape", |c| c.add(35, "/data", "command_id", json!(1))),
    ("shape", |c| c.add(2, "/data", "sentences", json!("maybe"))),
    ("partners", |c| c.add(10, "/data/line/facts/0", "range", json!({"with": "them-1/f2", "end": "low"}))),
    ("fact-state", |c| c.set(9, "/data/line/facts/0/state", json!("clear"))),
    ("fact-state", |c| c.set(12, "/data/line/facts/0/state", json!("held"))),
    ("fact-state", |c| {
        c.set(11, "/type", json!("fact.not_checked"));
        c.cut(11, "/data", "by");
    }),
    ("late-doubt", |c| {
        c.again(13, 37);
        let mut line = c.at(31)["data"]["line"].clone();
        line["facts"][0]["state"] = json!("checking");
        line["state"] = json!("checking");
        c.set(38, "/data/line", line);
        c.count();
    }),
    ("answer", |c| c.set(31, "/data/by", json!("listen_again"))),
    ("answer", |c| {
        c.set(28, "/data/line/facts/0/value", json!(15));
        c.set(28, "/data/line/facts/0/readings/0/value", json!(15));
    }),
    ("one-card", |c| c.drop(29)),
    ("one-card", |c| c.set(29, "/data/card_id", json!("card-9"))),
    ("card-pace", |c| {
        c.set(15, "/data/card/check", json!(8));
        c.set(15, "/data/card/level", json!("teal"));
    }),
    ("card", |c| c.set(33, "/data/card/proof", json!([]))),
    ("card", |c| c.set(33, "/data/card/level", json!("red"))),
    ("card", |c| c.cut(33, "/data/card", "why")),
    ("say", |c| {
        c.set(35, "/data/id", json!("say-1"));
    }),
    ("say", |c| c.set(16, "/data/card_id", json!("card-9"))),
    ("used", |c| {
        c.set(33, "/data/card/why", json!({"line_id": "them-1", "fact_id": "them-1/f9"}));
    }),
    ("used", |c| {
        // The card comes before the line is settled.
        let card = c.rows.remove(32);
        c.rows.insert(27, (c.rows[27].0, card.1));
        let at = c.rows[28].1["at_ms"].clone();
        c.rows[27].1["at_ms"] = at.clone();
        c.rows[27].1["data"]["card"]["since_ms"] = at;
        c.count();
    }),
    ("proof", |c| c.set(33, "/data/card/proof/0/quote", json!("Sixty percent, yes."))),
    ("proof", |c| c.set(33, "/data/card/proof/0/said_by", json!("me"))),
    ("withdrawn", |c| c.drop(29)),
    ("withdrawn", |c| c.drop(30)),
    ("withdrawn", |c| {
        // The line goes, and what stands on it stays.
        let mut gone = c.at(37).clone();
        gone["data"]["line_id"] = json!("them-2");
        c.rows.insert(37, (c.rows[36].0, gone));
        c.count();
    }),
    ("withdrawn", |c| answered(c, "closed", None)),
    ("withdrawn", |c| {
        answered(
            c,
            "replaced",
            Some((
                "sources",
                json!([{"kind": "this_call", "line_id": "me-1", "start_ms": 8_000, "end_ms": 9_000,
        "said_by": "me", "quote": "x", "quote_lang": "ar"}]),
            )),
        )
    }),
    ("private", |c| c.add(33, "/data/card", "check", json!(6))),
    ("file", |c| c.set(33, "/data/card/file_id", json!("p_2"))),
    ("file", |c| {
        for seq in [38, 39, 49, 52] {
            c.set(seq, "/data/file_id", json!("p_2"));
        }
    }),
    ("file", |c| {
        // Everything of the old file goes, only not the answer that left the strip before.
        answered(c, "closed", None);
        c.rows.retain(|(_, row)| !["check.card", "check.gone", "agreed.changed"].iter().any(|kind| row["type"] == *kind));
        c.count();
        for (_, row) in c.rows.iter_mut().filter(|(_, row)| row["type"] == "call.state" && row["at_ms"].as_u64() > Some(15_000)) {
            row["data"]["file_id"] = json!("p_2");
        }
    }),
    ("agreed", |c| c.set(32, "/data/state", json!("agreed"))),
    ("agreed", |c| c.set(32, "/data/items/0/version", json!(1))),
    ("agreed", |c| c.set(32, "/data/items/0/offer/state", json!("yes_them"))),
    ("yes-by-hand", |c| {
        // The point is an offer first, and nobody waits for a yes.
        c.again(32, 32);
        let mut offer = c.fields(33, "/data/items/0").remove("offer").expect("an offer");
        let yes = json!({"kind": "user", "text": "Our user heard the other side say yes.", "at": "2026-12-22T11:00:13+03:00", "said_by": "them"});
        offer["proof"].as_array_mut().expect("a proof").push(yes);
        c.add(33, "/data/items/0", "deal", json!({"value": offer["value"], "proof": offer["proof"]}));
    }),
    ("agreed", |c| c.set(32, "/data/state", json!("waiting_me"))),
    ("day-off", |c| day_off(c, 0, "2027-01-16")),
    ("day-off", |c| day_off(c, 1, "2027-01-14")),
    ("day-off", |c| day_off(c, 7, "2027-01-14")),
    ("missed", |c| was_missed(c, json!(["them-1", "me-1", "me-1", "them-2"]), None)),
    ("missed", |c| was_missed(c, json!(["them-9"]), None)),
    ("missed", |c| was_missed(c, json!(["them-2", "me-1"]), None)),
    ("missed", |c| was_missed(c, json!(["them-2"]), Some(("note", json!({"lang": "en", "text": "You can go on."}))))),
    ("missed", |c| {
        was_missed(c, json!(["them-2"]), None);
        c.later(35, 60_000);
    }),
    ("withdrawn", |c| {
        // Another line of the points goes, not the one in `why`.
        was_missed(c, json!(["me-1", "them-2"]), None);
        let mut gone = c.at(37).clone();
        gone["data"]["line_id"] = json!("me-1");
        c.rows.insert(37, (c.rows[36].0, gone));
        c.count();
    }),
    ("left-open", |c| c.drop(48)),
    ("left-open", |c| c.drop(50)),
    ("left-open", |c| c.drop(34)),
];

#[test]
fn the_judge_finds_every_rule_that_is_broken() {
    let call = little();
    let (mut missed, mut seen) = (Vec::new(), Vec::new());
    for (k, (rule, bend)) in BENDS.iter().enumerate() {
        let rows = call.sent.iter().map(|sent| (sent.steady_ms, serde_json::to_value(sent.message.as_ref().unwrap()).unwrap())).collect();
        let mut bent = Bent { rows };
        bend(&mut bent);
        let sent: Vec<Sent> = bent.rows.iter().map(|(steady, row)| Sent::new(*steady, row.to_string().into())).collect();
        let found: Vec<&str> = judge(&sent, Setting::of(call.clock.clone())).broken.iter().map(|broken| broken.rule).collect();
        if !found.contains(rule) {
            missed.push(format!("{k}: {rule}, found {found:?}"));
        }
        seen.push(*rule);
    }
    let never: Vec<&str> = RULES.iter().map(|rule| rule.0).filter(|rule| !seen.contains(rule)).collect();
    assert!(missed.is_empty(), "the judge does not see {missed:#?}");
    assert!(never.is_empty(), "nothing breaks {never:?}");
}

/// Words in another way than an ear wrote them: only when the line says so, and only where a fact stands.
#[test]
fn the_judge_finds_what_was_not_heard_so() {
    let call = written();
    let bends: [(&str, Bend); 12] = [
        // Another name than the one that was heard, as long as it is.
        ("covers", |c| c.set(34, "/data/line/shown/text", json!("مو حامد المنصوري بيدفع بكرة."))),
        // 48,000 in two pieces: a button never shows them for 40,000, and they are never a clear 40,000.
        ("readings", |c| {
            c.set(14, "/data/line/facts/0/value", json!(40_000));
            c.set(14, "/data/line/facts/0/readings/0/value", json!(40_000));
            c.set(14, "/data/line/facts/0/readings/0/text", json!("8 و40,000 درهم"));
        }),
        ("covers", |c| {
            c.set(17, "/data/line/shown/text", json!("السعر 8 و40,000 درهم اليوم."));
            c.set(17, "/data/line/facts/0/in_shown", json!([6, 20]));
            c.set(17, "/data/line/facts/1/in_shown", json!([21, 26]));
            c.set(17, "/data/line/facts/0/value", json!(40_000));
            c.set(17, "/data/line/facts/0/readings/1/value", json!(40_000));
            c.set(17, "/data/line/facts/0/readings/1/text", json!("40,000 درهم"));
        }),
        ("readings", |c| c.set(15, "/data/line/facts/0/readings/1/text", json!("4,700 درهم"))),
        // What is found late may be written its usual way, and no other word with it.
        ("words", |c| {
            found_late(c);
            c.set(26, "/data/line/shown/text", json!("He pay 750 riyals."));
        }),
        ("words", |c| c.cut(5, "/data/line/shown", "names")),
        ("words", |c| c.cut(25, "/data/line/shown", "names")),
        ("words", |c| c.set(5, "/data/line/shown/text", json!("الاجتماع مو لاهوري."))),
        ("words", |c| c.set(25, "/data/line/shown/text", json!("We got 750 riyals."))),
        // The place of the "not" cuts the word that the ear wrote it into, and then it stands at another word.
        ("place", |c| c.set(5, "/data/line/facts/0/in_heard", json!([11, 17]))),
        ("covers", |c| c.set(5, "/data/line/facts/0/in_heard", json!([0, 8]))),
        ("covers", |c| c.set(34, "/data/line/facts/0/in_heard", json!([7, 15]))),
    ];
    for (k, (rule, bend)) in bends.into_iter().enumerate() {
        let rows = call.sent.iter().map(|sent| (sent.steady_ms, serde_json::to_value(sent.message.as_ref().unwrap()).unwrap())).collect();
        let mut bent = Bent { rows };
        bend(&mut bent);
        let sent: Vec<Sent> = bent.rows.iter().map(|(steady, row)| Sent::new(*steady, row.to_string().into())).collect();
        let found: Vec<&str> = judge(&sent, Setting::of(call.clock.clone())).broken.iter().map(|broken| broken.rule).collect();
        assert!(found.contains(&rule), "{k}: {rule}, found {found:?}");
    }
}

/// The coin of our user's line is found only at `line.settled`, and gets its usual form there (4.2).
fn found_late(c: &mut Bent) {
    c.set(25, "/data/line/shown/text", json!("We pay 750 reals."));
    c.cut(25, "/data/line/shown", "names");
    c.set(25, "/data/line/facts", json!([]));
    c.set(26, "/data/changed", json!(true));
}

#[test]
fn the_judge_blames_no_name_or_coin_that_is_found_late() {
    let call = written();
    let mut bent = Bent { rows: call.sent.iter().map(|sent| (sent.steady_ms, serde_json::to_value(sent.message.as_ref().unwrap()).unwrap())).collect() };
    found_late(&mut bent);
    let sent: Vec<Sent> = bent.rows.iter().map(|(steady, row)| Sent::new(*steady, row.to_string().into())).collect();
    let found: Vec<String> = judge(&sent, Setting::of(call.clock.clone())).broken.iter().map(ToString::to_string).collect();
    assert!(found.is_empty(), "{found:#?}");
}

/// What is right in the new messages is not blamed: the same calls as above without the mistake.
#[test]
fn the_judge_blames_no_good_week_and_no_good_points() {
    let call = little();
    let good: [Bend; 10] = [
        |c| day_off(c, 0, "2027-01-14"),
        |c| was_missed(c, json!(["them-2"]), None),
        |c| was_missed(c, json!(["me-1", "them-2"]), None),
        |c| was_missed(c, json!(["them-1", "me-1", "them-2"]), None),
        |c| by_hand(c, &[11, 13, 14]),
        |c| c.add(35, "/data", "command_id", json!("k-1")),
        |c| c.add(2, "/data", "sentences", json!("off")),
        // Nobody translated our user's line, and after 6.0 s that is said.
        |c| {
            let mut late = c.rows.remove(22).1;
            late["data"]["line"]["translation"]["text"] = json!("");
            for fact in late["data"]["line"]["facts"].as_array_mut().expect("facts") {
                fact.as_object_mut().expect("a fact").remove("in_translation");
            }
            let (steady, before) = &c.rows[33];
            late["at_ms"] = before["at_ms"].clone();
            c.rows.insert(34, (*steady, late));
            c.count();
        },
        // The answer is taken back before its line goes, also when it left the strip long ago.
        |c| {
            answered(c, "closed", None);
            let (steady, mut away) = c.rows[37].clone();
            away["data"]["reason"] = json!("line_gone");
            c.rows.insert(38, (steady, away));
            c.count();
        },
        // An answer from a paper stands on the paper only.
        |c| {
            answered(
                c,
                "closed",
                Some(("sources", json!([{"kind": "document", "file_id": "d-1", "name": "Costs", "quote": "Half", "quote_lang": "en"}]))),
            )
        },
    ];
    for (k, bend) in good.into_iter().enumerate() {
        let rows = call.sent.iter().map(|sent| (sent.steady_ms, serde_json::to_value(sent.message.as_ref().unwrap()).unwrap())).collect();
        let mut bent = Bent { rows };
        bend(&mut bent);
        let sent: Vec<Sent> = bent.rows.iter().map(|(steady, row)| Sent::new(*steady, row.to_string().into())).collect();
        let found: Vec<String> = judge(&sent, Setting::of(call.clock.clone())).broken.iter().map(ToString::to_string).collect();
        assert!(found.is_empty(), "{k}: {found:#?}");
    }
}

/// Everything a saved call shows went in, or the keeper makes it by itself.
#[test]
fn the_inputs_hold_all_that_a_call_shows() {
    for call in all() {
        let Script { moves, .. } = unplay(&call);
        let mut reader = Reader::default();
        let inputs = |at: u64| moves.iter().filter(move |one| one.at == at);
        let mut by_itself: BTreeMap<String, u32> = BTreeMap::new();
        for sent in &call.sent {
            let Envelope { seq, kind, data, .. } = sent.message.as_ref().expect("a message");
            let at = sent.steady_ms - START;
            let name = format!("{} seq {seq} {kind}", call.name);
            let line = data.get("line").map(|line| Line::deserialize(line).expect("a line"));
            let here = |what: &str| inputs(at).any(|one| one.name().split_whitespace().nth(1) == Some(what));
            match kind.as_str() {
                "line.words" => {
                    let line = line.expect("a line");
                    let words = inputs(at).find_map(|one| match &one.what {
                        What::In(Input::Words(words)) if words.side == line.side => Some([&words.fixed[..], &words.moving[..]].concat().join(" ")),
                        _ => None,
                    });
                    assert_eq!(words.as_ref(), Some(&line.shown.text), "{name}");
                }
                "line.final" => {
                    let line = line.expect("a line");
                    let heard = line.heard.as_ref().expect("a finished line");
                    let end = inputs(at).find_map(|one| if let What::In(Input::End(end)) = &one.what { Some(end) } else { None }).expect("an end");
                    assert!(end.text == heard.text && Some(end.end_ms) == line.end_ms, "{name}");
                    assert_eq!(end.words.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" "), heard.text, "{name}");
                    let inside = end
                        .words
                        .iter()
                        .all(|word| word.start_ms < word.end_ms && word.start_ms >= Some(end.start_ms) && word.end_ms <= Some(end.end_ms));
                    assert!(inside && end.words.is_sorted_by_key(|word| word.start_ms), "{name}: a word outside its line");
                }
                "line.settled" => {
                    let line = line.expect("a line");
                    let settled = moves.iter().find_map(|one| match &one.what {
                        What::In(Input::Settled(settled)) if settled.line_id == line.id => Some((one.at, settled)),
                        _ => None,
                    });
                    let (when, settled) = settled.expect("an answer of ear 2");
                    assert!(at.abs_diff(when) <= 300 && settled.shown.text == line.shown.text && settled.facts.len() == line.facts.len(), "{name}");
                }
                "fact.checking" | "fact.clear" | "fact.ask" | "fact.unsure" | "fact.not_checked" => {
                    let line = line.expect("a line");
                    let news: Option<&FactNews> = inputs(at).find_map(|one| match &one.what {
                        What::In(Input::Fact(news)) if data["fact_id"] == news.fact.id.as_str() => Some(news),
                        _ => None,
                    });
                    let Some(news) = news else {
                        *by_itself.entry(format!("{kind} {}", data["by"].as_str().unwrap_or(""))).or_insert(0) += 1;
                        reader.take(sent.message.as_ref().unwrap());
                        continue;
                    };
                    // The words that go in, at their place in the old text, give the new one.
                    let old = &reader.lines[&line.id].shown.text;
                    assert_eq!(&news.made_from, old, "{name}");
                    if let Some(words) = &news.words {
                        let units = Units::new(old);
                        let [from, to] = news.fact.in_shown;
                        assert_eq!(units.before(from).unwrap() + words + &units.after(to).unwrap(), line.shown.text, "{name}");
                    }
                    assert_eq!(news.by == By::Ears, data["by"] == "ears", "{name}");
                }
                "line.translation" => assert!(here("translation"), "{name}"),
                "say.text" => assert!(here("say"), "{name}"),
                "check.card" if data["card"]["check"] != 7 => assert!(here("card"), "{name}"),
                "call.state" if *seq > 1 => assert!(here("call"), "{name}"),
                "agreed.changed" => assert!(here("agreed"), "{name}"),
                _ => *by_itself.entry(kind.clone()).or_insert(0) += u32::from(inputs(at).next().is_none()),
            }
            reader.take(sent.message.as_ref().expect("a message"));
        }
        by_itself.retain(|_, count| *count > 0);
        println!("{}: {} messages, {} inputs; by itself: {by_itself:?}", call.name, call.sent.len(), moves.len());
    }
}

/// A record that keeps some rules and breaks others, to see that the run notices.
struct Toy {
    fault: &'static str,
    sent: Vec<Message>,
}

impl Toy {
    fn send(&mut self, now: Now, data: Value) -> Vec<Out> {
        self.send_as("call.state", now, data)
    }

    fn send_as(&mut self, kind: &'static str, now: Now, data: Value) -> Vec<Out> {
        let seq = self.sent.len() as u64 + 1;
        let at_ms = now.rec_ms + u64::from(self.fault == "stamp");
        let json = json!({"v": 1, "seq": seq, "type": kind, "call": "c_made_up", "at_ms": at_ms, "data": data}).to_string();
        let message = Message { seq, kind, json: json.into() };
        self.sent.push(message.clone());
        vec![Out::Send(message)]
    }
}

impl Record for Toy {
    fn take(&mut self, now: Now, input: Input) -> Vec<Out> {
        assert!(self.fault != "panic" || !matches!(input, Input::End(_)), "words that must not be seen");
        if let (Input::Card(_), "secret") = (&input, self.fault) {
            return self.send(now, json!({"contract": "Never below 4,317."}));
        }
        if let (Input::Card(_), "strange") = (&input, self.fault) {
            return self.send(now, json!({"contract": STRANGE}));
        }
        if let (Input::Words(_), "whole") = (&input, self.fault) {
            // Ear 1 is still in the middle of it.
            let last = little().sent.into_iter().filter_map(|sent| sent.message).find(|message| message.kind == "line.final");
            return self.send_as("line.final", now, last.expect("a line that ends").data);
        }
        if let (Input::End(end), "last words") = (&input, self.fault) {
            // It has all of them but one.
            let last = little().sent.into_iter().filter_map(|sent| sent.message).find(|message| message.kind == "line.final");
            let mut data = last.expect("a line that ends").data;
            data["line"]["heard"]["text"] = end.text.rsplit_once(' ').expect("two words").0.into();
            return self.send_as("line.final", now, data);
        }
        if let (Input::End(_), "nobody") = (&input, self.fault) {
            // It ends a line, and then waits for ear 2 whatever happens.
            let last = little().sent.into_iter().filter_map(|sent| sent.message).find(|message| message.kind == "line.final");
            return self.send_as("line.final", now, last.expect("a line that ends").data);
        }
        if let (Input::Command(command), "named") = (&input, self.fault)
            && command.command == "line.listen_again"
        {
            let first = little().sent.into_iter().filter_map(|sent| sent.message).find(|message| message.kind == "fact.checking");
            let mut data = first.expect("a doubt").data;
            data["by"] = "user".into();
            return self.send_as("fact.checking", now, data);
        }
        if let Input::Command(command) = input {
            return if self.fault == "command" { Vec::new() } else { vec![Out::Do(Job::Command(command))] };
        }
        let Input::Call(fields) = input else { return Vec::new() };
        let last = self.sent.iter().rev().find(|message| message.kind == "call.state").expect("the first message");
        let mut state: Value = serde_json::from_str::<Value>(&last.json).unwrap()["data"].take();
        state.as_object_mut().unwrap().extend(fields);
        let mut out = self.send(now, state);
        if self.fault == "job" {
            out.push(Out::Do(Job::StopListening { line_id: "them-1".into(), fact_id: "them-1/f1".into(), round: 1 }));
        }
        out
    }
    fn take_json(&mut self, _: Now, _: &str) -> Vec<Out> {
        Vec::new()
    }
    fn tick(&mut self, _: Now) -> Vec<Out> {
        Vec::new()
    }
    fn next_ms(&self) -> Option<u64> {
        (self.fault == "restless").then_some(START + 10)
    }
    fn catch_up(&self, from: Option<u64>, _: Option<usize>) -> Vec<Message> {
        if let Some(from) = from {
            return self.sent[(from as usize - 1 + usize::from(self.fault == "replay")).min(self.sent.len())..].to_vec();
        }
        let last = self.sent.last().unwrap();
        let envelope: Envelope = serde_json::from_str(&last.json).unwrap();
        let mut call = envelope.data;
        if self.fault == "late-reader" {
            call["app"] = "Another".into();
        }
        let older = u32::from(self.fault == "snapshot");
        let data = json!({"part": 1, "last": true, "older": older, "call": call, "agreed": {"state": "none", "items": []}, "lines": []});
        let json = json!({"v": 1, "seq": last.seq, "type": "call.snapshot", "call": "c_made_up", "at_ms": envelope.at_ms, "data": data});
        vec![Message { seq: last.seq, kind: "call.snapshot", json: json.to_string().into() }]
    }
}

#[test]
fn the_run_finds_every_rule_that_is_broken() {
    let mut talk = Talk::new("ar", "en");
    talk.say(Side::Them, 1_000, 4, Vec::new(), 300, false);
    talk.end(8_000, 2_000);
    let mut script = talk.script("toy");
    script.moves.push(Fed { at: 7_000, what: What::In(not_again("them-1", None, WhyNot::NoEar)) });
    script.moves.push(Fed { at: 12_000, what: What::Late(None) });
    let card = json!({"id": "card-1", "check": 6, "level": "amber", "title_key": "check.your_rule", "proof": [{"kind": "rule", "rule_id": "u-1", "text": "Never below 4,317."}]});
    script.moves.insert(2, Fed::new(500, Input::Card(FromChecks { made_from: Vec::new(), item: serde_json::from_value(card).unwrap() })));
    let command = json!({"command": "say.missed", "command_id": "k-1", "call": "c_made_up", "data": {}});
    script.moves.insert(3, Fed::new(600, Input::Command(serde_json::from_value(command).unwrap())));
    let again = json!({"command": "line.listen_again", "command_id": "k-2", "call": "c_made_up", "data": {"line_id": "them-1"}});
    script.moves.insert(4, Fed::new(700, Input::Command(serde_json::from_value(again).unwrap())));
    for (fault, rule) in [("none", "none"), ("last words", "whole")].into_iter().chain(RUN_RULES.iter().map(|rule| (rule.0, rule.0))) {
        let new = |begin: &support::run::Begin, now| {
            let mut toy = Toy { fault, sent: Vec::new() };
            let first = toy.send(now, serde_json::to_value(&begin.state).unwrap());
            (toy, first)
        };
        let played = play_with(new, &script.begin, &script.moves, &mut AsWritten);
        let found: Vec<&str> = played.broken.iter().map(|broken| broken.rule).collect();
        assert_eq!(found.contains(&rule), fault != "none", "{fault}: the run finds {found:?}");
        assert!(fault != "none" || found.is_empty(), "a good record is blamed for {found:?}");
        assert!(played.broken.iter().all(|broken| !broken.what.contains("words that must not be seen")), "the words of a panic are told");
    }
}

// ---------------------------------------------------------------- the keeper

fn replay(call: &Saved) -> (Script, Played) {
    let script = unplay(call);
    let mut ids = script.ids.clone();
    let played = play(&script.begin, &script.moves, &mut ids);
    (script, played)
}

/// Lines of the saved calls that come out in another way today, and how many differences they have. Not a rule of the contract:
/// what is broken there always counts. A line that is not here fails the test, and so does one difference more. When something
/// gets better, its number goes down here.
///
/// - me-6: the clock times that stand for a prayer in the translation are not known as that prayer
/// - them-6: 50% stands there in words
/// - them-7: a date without its "the"; where "the fifteenth" stands in the translation
/// - them-8: "Sounds good" is a yes
/// - them-12: "at five" at the beginning is a number and not a time, so what ear 2 heard is lost; "seven o'clock" with its
///   "o'clock"; where an ordinary word stands in the translation
const KNOWN: &[(&str, &[&str], usize)] = &[
    ("story-ar", &["me-6", "them-12"], 4),
    ("story-en", &["me-6", "them-6", "them-7", "them-8", "them-12"], 19),
    ("story-ur", &["me-6", "them-7", "them-12"], 3),
];

#[test]
fn every_saved_call_comes_out_again() {
    let read = facts_are_read();
    if !read {
        println!("madad_record::facts finds nothing yet: places in a translation are not compared");
    }
    let mut wrong = 0;
    for call in all() {
        let (_, played) = replay(&call);
        let (played, found) = played.judged();
        if played.sent.is_empty() {
            println!("{}: nothing came out, {}", call.name, played.broken[0]);
            wrong += 1;
            continue;
        }
        saved::keep(&format!("{}.jsonl", call.name), || saved::write(&call.name, &played.sent));
        let compared = compare(&call.sent, &played.sent, read);
        let (lines, most) = KNOWN.iter().find(|known| known.0 == call.name).map_or((&[][..], 0), |known| (known.1, known.2));
        let of_line = |one: &&Difference| one.id.split('/').next().is_some_and(|line| lines.contains(&line));
        let (known, unknown): (Vec<&Difference>, Vec<&Difference>) = compared.list.iter().filter(|one| !one.soft).partition(of_line);
        let (hard, new) = (known.len() + unknown.len(), unknown.len() + known.len().saturating_sub(most));
        println!(
            "{}: {} messages, {} lines, {} broken rules, {hard} differences, {new} of them new",
            call.name,
            played.sent.len(),
            compared.lines,
            played.broken.len()
        );
        for broken in &played.broken {
            println!("  broken: {broken}");
        }
        for difference in &compared.list {
            println!("  {difference}");
        }
        let late = |list: &[u64], ms: u64| list.iter().filter(|took| **took > ms).count();
        let (settled, translated) = (late(&found.settled_ms, 1_200), late(&found.translated_ms, 2_000));
        println!(
            "  later than 1.2 s: {settled} of {} settled; later than 2.0 s: {translated} of {} translated",
            found.settled_ms.len(),
            found.translated_ms.len()
        );
        if new == 0 && hard < most {
            println!("  better than before: {hard} differences and not {most}, so KNOWN can be smaller");
        }
        wrong += new + played.broken.len();
    }
    assert_eq!(wrong, 0, "broken rules and new differences, see above");
}

/// Which numbers of the saved calls are asked because they have the same digits as an earlier one but other zeros. The deal is 5,000 riyals and fifty
/// percent first, so each "fifty" without its percent is one, and then the 5,000 when our user sums up. Nobody taps in these calls. No other number is asked.
#[test]
fn the_saved_calls_ask_for_each_number_with_other_zeros() {
    for (name, wanted) in [
        ("story-ar", vec![("me-5", 50.0), ("them-7", 50.0), ("me-9", 5_000.0)]),
        ("story-en", vec![("me-5", 50.0), ("them-7", 50.0), ("them-10", 50.0), ("me-9", 5_000.0)]),
        ("story-ur", vec![("me-5", 50.0), ("them-7", 50.0), ("me-8", 50.0), ("me-9", 5_000.0)]),
    ] {
        let call = all().into_iter().find(|call| call.name == name).expect("a saved call");
        let (_, played) = replay(&call);
        let mut lines: Vec<&Line> = played.reader.lines.values().collect();
        lines.sort_by_key(|line| line.start_ms);
        let is_nothing_else = |fact: &&Fact| fact.state == State::Ask && fact.readings.iter().any(|one| one.value.as_ref().is_some_and(Value::is_null));
        let asked: Vec<(&str, f64)> = lines
            .iter()
            .flat_map(|line| line.facts.iter().filter(is_nothing_else).map(|fact| (line.id.as_str(), fact.value.as_ref().and_then(Value::as_f64).unwrap_or_default())))
            .collect();
        assert_eq!(asked, wanted, "{name}");
    }
}

/// The work that must be handed out: ear 2 for every finished line of them, a model for every translation that is not right yet.
#[test]
fn every_finished_line_is_heard_again_and_translated() {
    for call in all() {
        let (_, played) = replay(&call);
        assert!(!played.sent.is_empty(), "{}: nothing came out", call.name);
        let jobs = |of: fn(&Job) -> Option<&String>| -> Vec<&String> { played.jobs.iter().filter_map(|(_, job)| of(job)).collect() };
        let ears = jobs(|job| if let Job::SecondEar(job) = job { Some(&job.line_id) } else { None });
        let translate = jobs(|job| if let Job::Translate(job) = job { Some(&job.line_id) } else { None });
        for line in played.reader.lines.values().filter(|line| line.side != Side::Both) {
            assert!(line.side == Side::Me || ears.contains(&&line.id), "{}: nobody hears {} again", call.name, line.id);
            // Ear 1's own translation is enough when it is whole and every fact stands in it.
            let own =
                line.translation.as_ref().is_none_or(|one| one.state == TranslationState::Settled && !one.text.is_empty() && one.doubt.is_empty());
            assert!(own || translate.contains(&&line.id), "{}: nobody translates {}", call.name, line.id);
        }
    }
}

#[test]
fn the_same_inputs_give_the_same_messages() {
    for call in all() {
        let (script, first) = replay(&call);
        // What went in, exactly as it was in the end, also through a file and back.
        let file = saved::write_moves(&script.begin, &first.fed);
        let (begin, moves) = saved::read_moves(&file).expect("the inputs can be read");
        let second = play(&begin, &moves, &mut AsWritten);
        assert!(first.broken.is_empty() && !first.sent.is_empty(), "{}: the call does not even run", call.name);
        assert!(first.sent.iter().map(|sent| &sent.text).eq(second.sent.iter().map(|sent| &sent.text)), "{}: another call came out", call.name);
    }
}

/// How a line with one fact ends when ear 2 hears something else so many ms after its end.
fn late_answer(after: u64) -> (Played, String) {
    let mut talk = Talk::new("ar", "en");
    let said = talk.say(Side::Them, 1_000, 0, vec![(kind("percent"), 1)], 300, false);
    talk.settle(&said, after, &[Ear2Says::Other]);
    talk.listen(&said, 0, said.end_ms + after + 100, 2, Ends::With(0));
    talk.end(said.end_ms + 20_000, 1_000);
    let translations = std::mem::take(&mut talk.translations);
    let script = talk.script("late");
    let mut others = Others::new(script.ids.clone(), translations, 1, &script.begin.call);
    let (played, _) = play(&script.begin, &script.moves, &mut others).judged();
    (played, said.id)
}

#[test]
fn an_ear_that_is_late_opens_a_doubt_until_six_seconds_and_never_changes_the_words() {
    for (after, doubted) in [(900, true), (1_700, true), (5_900, true), (6_100, false), (9_000, false)] {
        let (played, id) = late_answer(after);
        for broken in &played.broken {
            println!("  {after} ms: {broken}");
        }
        assert!(played.broken.is_empty(), "ear 2 after {after} ms breaks a rule");
        let messages = || played.sent.iter().filter_map(|sent| sent.message.as_ref());
        assert_eq!(messages().any(|message| message.kind == "fact.checking"), doubted, "ear 2 after {after} ms");
        let line = &played.reader.lines[&id];
        assert_eq!(line.facts.iter().any(|fact| fact.state == State::Clear), doubted, "ear 2 after {after} ms: {:?}", line.state);
        assert_eq!(line.shown.corrected, doubted, "ear 2 after {after} ms");
    }
}

/// A limit counts on the steady clock: neither a pause nor a sleeping computer makes it longer.
#[test]
fn what_waits_ends_in_a_pause_and_after_a_sleep() {
    for sleeps in [false, true] {
        let mut talk = Talk::new("ar", "en");
        let said = talk.say(Side::Them, 1_000, 0, vec![(kind("percent"), 1)], 300, false);
        talk.settle(&said, 800, &[Ear2Says::Other]);
        let at = said.end_ms + 1_500;
        if !sleeps {
            talk.put(at, Input::Call(support::made_up::fields(json!({"state": "paused", "wall": support::made_up::wall(at)}))));
        }
        talk.end(at + 30_000, 1_000);
        let translations = std::mem::take(&mut talk.translations);
        let mut script = talk.script("waits");
        if sleeps {
            script.moves.push(Fed { at, what: What::Sleep(30_000) });
            // The time of day goes on while the computer sleeps.
            for one in script.moves.iter_mut().filter(|one| one.at >= at + 30_000) {
                if let What::In(Input::Call(fields)) = &mut one.what {
                    fields.insert("wall".into(), support::made_up::wall(one.at + 30_000).into());
                }
            }
        }
        let mut others = Others::new(script.ids.clone(), translations, 1, &script.begin.call);
        let (played, _) = play(&script.begin, &script.moves, &mut others).judged();
        for broken in &played.broken {
            println!("  sleeps {sleeps}: {broken}");
        }
        assert!(played.broken.is_empty(), "sleeps {sleeps}: a rule is broken");
        let line = &played.reader.lines[&said.id];
        assert_eq!(line.state, State::Ask, "sleeps {sleeps}");
        assert!(line.shown.text.contains('?'), "sleeps {sleeps}: both readings do not stand there");
    }
}

#[test]
fn a_clock_that_stands_still_counts_from_the_right_place() {
    let mut clock = Clock::default();
    clock.stop(1_000, 5_000);
    assert_eq!((clock.steady(1_000), clock.steady(1_001)), (START + 1_000, START + 6_001));
}
