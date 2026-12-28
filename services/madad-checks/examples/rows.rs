//! Why a planted problem got no card: a set of short talks (as `tools/madad-gate-c` plays them through the relay) with the first looks
//! that really came, played through the checks alone, in a second and without cost.
//!
//! `cargo run --release --example rows -- SET CAME [--late] [--why] [--sheet] [--only MARK]`
//!
//! `SET` is the folder of the talks, `CAME` what a run of the gate wrote (`real.jsonl`). An answer is taken by its line and the lines before it.
//! A line that asks now and did not ask in that run has no answer yet: with `--sheet` it gets the one without a mistake, else none.
//! `--late`: each answer comes as late as it really did. `--why`: for each problem that was not found the rule that kept each line quiet.
//! Only numbers, ids and names of rules are printed, never a word of a talk.

#[path = "../tests/cases/mod.rs"]
mod cases;
#[path = "../../assist-relay/tests/gate/mod.rs"]
#[allow(dead_code)]
mod gate;
#[path = "../tests/talk/mod.rs"]
mod talk;

/// What the counting of the relay takes from its tests.
mod phone {
    /// The text with plain digits and nothing between them.
    pub fn digits(text: &str) -> String {
        let plain = |c: char| match c {
            '٠'..='٩' => char::from_digit(u32::from(c) - 0x660, 10),
            '۰'..='۹' => char::from_digit(u32::from(c) - 0x6F0, 10),
            ',' | '.' | '٬' | '،' | '\u{a0}' | '\u{202f}' => None,
            c => Some(c),
        };
        text.chars().filter_map(plain).collect()
    }
}

use std::collections::{BTreeMap, HashMap};
use std::path::Path;

use cases::text;
use gate::{Came, KINDS, LANGS, Set, lines, right_look};
use madad_checks::{Checks, Look, LookQuestion, Out, Pack, Step};
use madad_core::names::NameList;
use madad_record::facts::{HeardLine, finished};
use madad_record::record::{Heard, Line, Side, State};
use serde_json::{Value, json};

/// So long a line waits, and so long an answer is taken at all, as in the relay.
const WAITS_MS: u64 = 1_200;
const IN_TIME_MS: u64 = 5_000;

/// `--in-time 6000`: what another limit would give.
fn in_time_ms() -> u64 {
    let mut words = std::env::args().skip_while(|word| word != "--in-time").skip(1);
    words.next().map_or(IN_TIME_MS, |ms| ms.parse().expect("--in-time and so many milliseconds"))
}

/// The words of a question about a line: the lines before it, and its own.
type Asked = String;

/// The relay may have counted a name as a fact of the line too, so its fact 3 is our fact 2: each keeps its place among the numbers and days.
fn with_our_ids(mut answer: Value, about: &Value, question: &Value) -> Value {
    let ids = |call: &Value| -> Vec<(String, String)> { call["line"]["facts"].as_array().into_iter().flatten().map(|fact| (text(fact, "f").into(), text(fact, "text").into())).collect() };
    let (theirs, ours) = (ids(about), ids(question));
    if theirs.iter().map(|(_, words)| words).eq(ours.iter().map(|(_, words)| words)) {
        for fact in answer["facts"].as_array_mut().into_iter().flatten() {
            if let Some(at) = theirs.iter().position(|(id, _)| fact["f"] == **id) {
                fact["f"] = json!(ours[at].0);
            }
        }
    }
    answer
}

/// The new line, and in "lines" what was said before it.
fn whole(question: &LookQuestion) -> Option<Value> {
    let mut call: Value = serde_json::from_str(&question.call()).ok()?;
    let said = question.lines().iter().filter_map(|entry| serde_json::from_str::<Value>(entry).ok()).filter(|entry| entry["text"].is_string());
    call["lines"] = said.collect();
    Some(call)
}

fn asked(call: &Value) -> Asked {
    let lines = call["lines"].as_array().into_iter().flatten().map(|line| format!("{} {}\n", line["side"], line["text"]));
    lines.chain([format!("> {} {}", call["line"]["side"], call["line"]["text"])]).collect()
}

fn line(n: usize, said: &Value, speak: &str) -> Line {
    let (side, words) = (text(said, "side"), text(said, "text"));
    let id = format!("{side}-{n}");
    let (start_ms, end_ms) = (2_500 * n as u64, 2_500 * n as u64 + 2_000);
    let (shown, mut facts) = finished(&HeardLine { text: words, lang: speak, start_ms, end_ms, words: &[] }, &NameList::new(&[]));
    let ids: Vec<String> = (1..=facts.len()).map(|i| format!("{id}/f{i}")).collect();
    for (fact, id) in facts.iter_mut().zip(&ids) {
        (fact.id, fact.state) = (id.clone(), State::Clear);
        if let Some(range) = &mut fact.range {
            range.with = range.with[1..].parse::<usize>().ok().and_then(|other| ids.get(other)).cloned().unwrap_or_default();
        }
    }
    let side = if side == "me" { Side::Me } else { Side::Them };
    let heard = Some(Heard { text: words.into(), conf: None });
    Line { id, side, n: n as u32, rev: 1, state: State::Clear, start_ms, end_ms: Some(end_ms), lang: Some(speak.into()), dialect: None, speaker: None, echo: false, cut: false, sound: None, ears: 2, ear2: None, heard, shown, translation: None, facts }
}

struct Played {
    cards: Vec<Came>,
    /// For each line the rules that kept it quiet, and what the first look had to do with it.
    why: Vec<String>,
    /// Lines that asked and have no kept answer.
    new_questions: usize,
}

fn play(set: &Set, row: &Value, answers: &HashMap<(String, Asked), (Value, Value, u64)>, is_late: bool, by_sheet: bool) -> Played {
    let mut checks = Checks::new();
    let mut state = talk::call(Some("p_test"));
    state["wall"] = json!("2026-12-25T11:00:00+03:00");
    state["sides"]["them"]["lang"] = row["speak"].clone();
    talk::state(&mut checks, &state, 0);
    let pack = Pack::read(&set.pack(row).to_string()).expect("a pack");
    checks.pack(checks.pick(), pack);
    let mut played = Played { cards: Vec::new(), why: Vec::new(), new_questions: 0 };
    for (n, said) in lines(row).iter().enumerate() {
        let before = checks.counts().quiet;
        let line = line(n + 1, said, text(row, "speak"));
        let (step, mut out) = checks.line(&line);
        let mut look = "not asked".to_owned();
        if let Step::Look(id) = step {
            let question = checks.question(&id).and_then(|question| whole(&question)).unwrap_or_default();
            let kept = answers.get(&(text(row, "id").to_owned(), asked(&question)));
            let kept = kept.map(|(answer, about, ms)| (with_our_ids(answer.clone(), about, &question), *ms)).or_else(|| {
                played.new_questions += 1;
                by_sheet.then(|| (right_look(set, row, &question, false), 0))
            });
            match kept {
                Some((_, ms)) if is_late && ms > in_time_ms() => {
                    out.extend(checks.not_yet(&id));
                    out.extend(checks.no_look(&id));
                    look = "too late".into();
                }
                Some((answer, ms)) => {
                    if is_late && ms > WAITS_MS {
                        out.extend(checks.not_yet(&id));
                    }
                    look = format!("{} {}", text(&answer, "act"), answer["facts"].as_array().map_or(0, Vec::len));
                    let lies = checks.counts().lies;
                    out.extend(checks.look(&id, Look::new(answer)));
                    if checks.counts().lies > lies {
                        look = "does not fit".into();
                    }
                }
                None => {
                    out.extend(checks.no_look(&id));
                    look = "no kept answer".into();
                }
            }
        }
        for card in out.iter().filter_map(|out| if let Out::Card(card) = out { serde_json::to_value(&card.item).ok() } else { None }) {
            checks.shown(text(&card, "id"));
            let after = n as u64 + 1;
            match played.cards.iter_mut().rfind(|known| known.card["id"] == card["id"]) {
                Some(known) if known.after == after || known.card["vars"] == card["vars"] => known.card = card,
                _ => played.cards.push(Came { after, card }),
            }
        }
        let now = checks.counts().quiet;
        let rules: Vec<&str> = now.iter().filter(|(rule, times)| before.get(*rule) != Some(times)).map(|(rule, _)| *rule).collect();
        played.why.push(format!("{}{} [{look}] {}", text(said, "side"), n + 1, rules.join(", ")));
    }
    played
}

fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let has = |flag: &str| args.iter().any(|arg| arg == flag);
    let only = args.iter().position(|arg| arg == "--only").and_then(|at| args.get(at + 1));
    let set = Set::read(Path::new(args.first().expect("the folder of the set")));
    let came = std::fs::read_to_string(args.get(1).expect("what came in a run")).expect("a file");
    let mut answers = HashMap::new();
    for row in came.lines().filter_map(|row| serde_json::from_str::<Value>(row).ok()) {
        for look in row["looks"].as_array().into_iter().flatten() {
            if let Ok(answer) = serde_json::from_str::<Value>(text(look, "text")) {
                answers.insert((text(&row, "id").to_owned(), asked(&look["about"])), (answer, look["about"].clone(), look["ms"].as_u64().unwrap_or_default()));
            }
        }
    }
    let mut table: BTreeMap<(&str, &str), [u32; 4]> = BTreeMap::new();
    let (mut missed, mut wrong, mut new_questions) = (Vec::new(), Vec::new(), 0);
    for row in set.rows.iter().filter(|row| only.is_none_or(|mark| text(row, "id").contains(mark.as_str()))) {
        let played = play(&set, row, &answers, has("--late"), has("--sheet"));
        let judged = set.judge(row, &played.cards);
        new_questions += played.new_questions;
        let name = |known: &[&'static str], field: &str| known.iter().copied().find(|name| row[field] == *name).expect("a known word");
        for key in [(name(&KINDS, "kind"), name(&LANGS, "lang")), (name(&KINDS, "kind"), "all"), ("all", name(&LANGS, "lang")), ("all", "all")] {
            let sum = table.entry(key).or_default();
            let add = [u32::from(judged.is_planted), u32::from(judged.is_found), judged.wrong, u32::from(!judged.is_planted && judged.wrong > 0)];
            sum.iter_mut().zip(add).for_each(|(sum, add)| *sum += add);
        }
        if judged.is_planted && !judged.is_found {
            missed.push(text(row, "id"));
            if has("--why") {
                println!("{} (from {}, at {}): {}", text(row, "id"), row["must"]["from"], row["must"]["line"], played.why.join(" | "));
            }
        }
        if judged.wrong > 0 {
            wrong.push(text(row, "id"));
            if has("--why") {
                println!("WRONG {}: {}", text(row, "id"), played.cards.iter().map(|came| format!("check {} after {}", came.card["check"], came.after)).collect::<Vec<_>>().join(", "));
            }
        }
    }
    println!("| kind | language | found | wrong cards | harmless rows with a card |\n|---|---|---|---|---|");
    for ((kind, language), [planted, found, wrong, spoke]) in &table {
        println!("| {kind} | {language} | {found} of {planted} | {wrong} | {spoke} |");
    }
    println!("New questions without a kept answer: {new_questions}\nNot found: {}\nA wrong card in: {}", missed.join(" "), wrong.join(" "));
}
