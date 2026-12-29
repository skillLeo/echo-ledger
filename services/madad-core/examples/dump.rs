//! Prints this crate's answers for many inputs, to compare them with another reader of the same tables (the Python
//! reference, the PHP reader). Reads one JSON object per line from a file or stdin, for example
//! `{"op": "read", "text": "SAR 9,000", "lang": "en"}`, and prints `{"i": n, "out": ...}`, n counting the lines from 0:
//!
//! - a fact is `[kind, value, unit, start, end, text, also, two_meanings, soft]`
//! - a doubt is `[kind, first fact or null, second fact or null, reason]`
//! - settle gives `{"shown", "came_from", "doubts", "word", "quiet", "clear", "note", "facts"}`, one of `facts` is `[state, ear 1's
//!   fact or null, ear 2's fact or null, place in the shown line, odd]`
//! - a found name is `[text, ids, start, end, how]`; `said_numbers` is a sorted list
//! - three gives `{"words": [[from, to, "changed" | "added" | "unsure", words or null, others], ...], "after": the line}` for `first`, `second`,
//!   `third` and `keep` (three lists of places that are never voted on)
//!
//! A whole number is printed without ".0". A panic is caught and printed as `{"panic": "<file:line>: <message>"}`; it
//! always counts as a difference. The names list is `data/names.json`. Feed it invented sentences only.
//!
//! ```text
//! cargo run --release --example dump -- inputs.jsonl > answers.jsonl
//! ```

use std::cell::RefCell;
use std::fs::File;
use std::io::{self, BufRead, BufReader, BufWriter, Write};
use std::panic::{self, AssertUnwindSafe};

use madad_core::key_facts::{self, Doubt, Fact};
use madad_core::listen_again::{Of3, Word3, after_three, word_by_word};
use madad_core::names::{Found, NameIn, NameList};
use madad_core::settle::{self, Settled, Stood};
use madad_core::value::Value;
use serde_json::{Value as J, json};

/// The names list of every names and settle input: the file every reader uses.
const NAMES: &str = include_str!("../data/names.json");

thread_local! {
    /// Where the last panic happened and what it said: the hook writes it, the loop prints it.
    static LAST_PANIC: RefCell<String> = const { RefCell::new(String::new()) };
}

fn last_panic() -> String {
    LAST_PANIC.with(|p| p.borrow().clone())
}

/// A number as Python prints it: a whole number without ".0".
fn num(x: f64) -> J {
    if x.is_finite() && x.fract() == 0.0 && x.abs() < 9.0e15 {
        J::from(x as i64)
    } else {
        serde_json::Number::from_f64(x).map_or(J::Null, J::Number)
    }
}

fn value(v: &Value) -> J {
    match v {
        Value::Num(x) => num(*x),
        Value::Str(s) => J::String(s.clone()),
    }
}

fn fact(f: &Fact) -> J {
    let also: Vec<J> = f.also.iter().map(|(kind, v)| json!([kind, value(v)])).collect();
    json!([f.kind, value(&f.value), f.unit, f.start, f.end, f.text, also, f.two_meanings, f.soft])
}

fn facts(list: &[Fact]) -> J {
    J::Array(list.iter().map(fact).collect())
}

fn doubt(d: &Doubt) -> J {
    json!([d.kind, d.first.as_ref().map(fact), d.second.as_ref().map(fact), d.reason])
}

fn doubts(list: &[Doubt]) -> J {
    J::Array(list.iter().map(doubt).collect())
}

fn found(f: &Found) -> J {
    json!([f.text, f.ids, f.start, f.end, f.how])
}

fn stood(s: &Stood) -> J {
    json!([format!("{:?}", s.state).to_lowercase(), s.ear1.as_ref().map(fact), s.ear2.as_ref().map(fact), s.in_shown, s.odd])
}

fn settled(s: &Settled) -> J {
    json!({
        "shown": s.shown,
        "came_from": s.came_from,
        "doubts": doubts(&s.doubts),
        "word": s.word.as_ref().map(doubt),
        "quiet": facts(&s.quiet),
        "clear": facts(&s.clear),
        "note": s.note,
        "facts": s.facts.iter().map(stood).collect::<Vec<J>>(),
    })
}

fn text<'a>(o: &'a J, key: &str) -> &'a str {
    o.get(key).and_then(J::as_str).unwrap_or("")
}

/// A string field that may be null (`lang`, `second_lang`, `ear2`).
fn maybe<'a>(o: &'a J, key: &str) -> Option<&'a str> {
    o.get(key).and_then(J::as_str)
}

/// `{"word": score, ...}` in its JSON order (serde_json keeps it).
fn confidence(o: &J) -> Vec<(String, f64)> {
    o.get("confidence")
        .and_then(J::as_object)
        .map(|m| m.iter().filter_map(|(w, c)| c.as_f64().map(|c| (w.clone(), c))).collect())
        .unwrap_or_default()
}

fn name_list() -> Result<NameList, String> {
    let j: J = serde_json::from_str(NAMES).map_err(|e| format!("data/names.json: {e}"))?;
    let list: Vec<NameIn> = j
        .get("names")
        .and_then(J::as_array)
        .ok_or("data/names.json has no \"names\"")?
        .iter()
        .map(|n| NameIn {
            id: text(n, "id").to_string(),
            kind: maybe(n, "kind").map(str::to_string),
            forms: n
                .get("forms")
                .and_then(J::as_array)
                .map(|a| a.iter().filter_map(|f| f.as_str().map(str::to_string)).collect())
                .unwrap_or_default(),
        })
        .collect();
    Ok(NameList::new(&list))
}

fn run(o: &J, names: &Result<NameList, String>) -> J {
    let lang = maybe(o, "lang");
    match text(o, "op") {
        "read" => facts(&key_facts::read(text(o, "text"), lang)),
        "compare" => doubts(&key_facts::compare(text(o, "first"), text(o, "second"), lang, maybe(o, "second_lang"))),
        "answer" => json!(key_facts::answer(text(o, "text"), lang)),
        "which_day" => json!(key_facts::which_day(text(o, "text"), lang)),
        "said_numbers" => {
            let mut said = key_facts::said_numbers(text(o, "text"), lang);
            said.sort_by(f64::total_cmp);
            J::Array(said.into_iter().map(num).collect())
        }
        "wrong_script" => json!(key_facts::wrong_script(text(o, "text"), lang.unwrap_or(""))),
        op @ ("names_find" | "names_write" | "names_compare") => {
            let list = match names {
                Ok(list) => list,
                Err(e) => return json!({ "panic": e }),
            };
            let lang = lang.unwrap_or("");
            match op {
                "names_find" => J::Array(list.find(text(o, "text"), lang).iter().map(found).collect()),
                "names_write" => json!(list.write(text(o, "text"), lang)),
                _ => doubts(&list.compare(text(o, "ear1"), text(o, "ear2"), lang)),
            }
        }
        "settle" => {
            let list = match (o.get("names").and_then(J::as_bool).unwrap_or(false), names) {
                (false, _) => None,
                (true, Ok(list)) => Some(list),
                (true, Err(e)) => return json!({ "panic": e }),
            };
            let s = settle::settle(text(o, "ear1"), maybe(o, "ear2"), lang.unwrap_or(""), &confidence(o), maybe(o, "show_from"), list);
            settled(&s)
        }
        "three" => {
            let keep: Vec<Vec<(usize, usize)>> = (0..3).map(|ear| places(o.get("keep").and_then(|k| k.get(ear)))).collect();
            let first = text(o, "first");
            let words = word_by_word(first, text(o, "second"), text(o, "third"), lang.unwrap_or(""), [&keep[0], &keep[1], &keep[2]]);
            let what = |w: &Word3| match w.what {
                Of3::Changed => "changed",
                Of3::Added => "added",
                Of3::Unsure => "unsure",
            };
            json!({ "words": words.iter().map(|w| json!([w.at.0, w.at.1, what(w), w.words, w.others])).collect::<Vec<_>>(), "after": after_three(first, &words) })
        }
        op => json!({ "panic": format!("unknown op {op:?}") }),
    }
}

/// `[[from, to], ...]`, places in characters.
fn places(list: Option<&J>) -> Vec<(usize, usize)> {
    let number = |x: &J, k: usize| x.get(k).and_then(J::as_u64).and_then(|n| usize::try_from(n).ok());
    list.and_then(J::as_array).map(|a| a.iter().filter_map(|x| number(x, 0).zip(number(x, 1))).collect()).unwrap_or_default()
}

/// Runs `f`; a panic becomes `{"panic": ...}` and the dump goes on with the next input.
fn guarded(f: impl FnOnce() -> J) -> J {
    panic::catch_unwind(AssertUnwindSafe(f)).unwrap_or_else(|_| json!({ "panic": last_panic() }))
}

fn main() -> io::Result<()> {
    panic::set_hook(Box::new(|info| {
        let payload = info.payload();
        let message = payload
            .downcast_ref::<&str>()
            .map(|s| s.to_string())
            .or_else(|| payload.downcast_ref::<String>().cloned())
            .unwrap_or_else(|| "panic".to_string());
        let at = info.location().map(|l| format!("{}:{}", l.file(), l.line())).unwrap_or_default();
        LAST_PANIC.with(|p| *p.borrow_mut() = format!("{at}: {message}").chars().take(300).collect());
    }));
    let names = panic::catch_unwind(name_list).unwrap_or_else(|_| Err(format!("NameList::new: {}", last_panic())));
    let input: Box<dyn BufRead> = match std::env::args().nth(1) {
        Some(path) => Box::new(BufReader::new(File::open(path)?)),
        None => Box::new(BufReader::new(io::stdin())),
    };
    let mut out = BufWriter::new(io::stdout().lock());
    for (i, line) in input.lines().enumerate() {
        let line = line?;
        let got = match serde_json::from_str::<J>(&line) {
            Ok(o) => guarded(|| run(&o, &names)),
            Err(e) => json!({ "panic": format!("bad input line: {e}") }),
        };
        writeln!(out, "{}", json!({ "i": i, "out": got }))?;
        out.flush()?; // one running process can answer line by line
    }
    out.flush()
}
