//! Invented talks at random, each played with the rule for far numbers and without it.
#![allow(clippy::all, clippy::pedantic, clippy::nursery, clippy::restriction)]
use madad_core::names::NameList;
use serde_json::{Value, json};

use crate::facts;
use crate::keeper::testing::Call;
use crate::output::{Job, SecondEar};

struct Talk {
    call: Call,
    at: u64,
    ids: Vec<String>,
}

impl Talk {
    fn new() -> Self {
        Talk { call: Call::new(), at: 0, ids: Vec::new() }
    }
    fn end(&mut self, side: &str, lang: &str, text: &str, words: Value) -> usize {
        self.at += 4_000;
        let at = self.at;
        let mut data = json!({"side": side, "ear_line": at, "start_ms": at - 1_000, "end_ms": at - 100, "text": text, "lang": lang});
        if !words.is_null() {
            for (k, v) in words.as_object().unwrap() {
                data[k] = v.clone();
            }
        }
        self.call.put(at, "end", data);
        let id = self.call.newest("line.final")["line"]["id"].as_str().unwrap().to_string();
        self.ids.push(id);
        self.ids.len() - 1
    }
    fn heard(&self, k: usize, ear2: &str) -> Value {
        let id = &self.ids[k];
        let job: SecondEar = self.call.jobs.iter().rev().find_map(|job| if let Job::SecondEar(job) = job { (job.line_id == *id).then(|| job.clone()) } else { None }).expect("ear 2 is asked");
        let ear2 = facts::Ear2Words { text: ear2.into(), lang: None, words: Vec::new(), ms: 700 };
        serde_json::to_value(facts::with_ear2(&job, &ear2, &NameList::new(&[]))).unwrap()
    }
    fn settle(&mut self, k: usize, ear2: &str, after: u64) {
        let data = self.heard(k, ear2);
        self.call.put(self.at + after, "settled", data);
    }
    fn say2(&mut self, side: &str, lang: &str, one: &str, two: &str) -> usize {
        let k = self.end(side, lang, one, Value::Null);
        self.settle(k, two, 800);
        k
    }
    fn line(&self, k: usize) -> &Value {
        self.call.sent.iter().rev().map(|m| &m["data"]["line"]).find(|l| l["id"] == self.ids[k].as_str()).unwrap()
    }
    fn show(&self, name: &str) {
        println!("## {name}");
        for k in 0..self.ids.len() {
            let line = self.line(k);
            let facts: Vec<String> = line["facts"].as_array().unwrap().iter().filter(|f| f["value"].is_number() || f["readings"].as_array().is_some_and(|r| r.iter().any(|r| r["value"].is_number()))).map(|f| {
                let r: Vec<String> = f["readings"].as_array().unwrap().iter().map(|r| format!("{} '{}' x{}", r["value"], r["text"].as_str().unwrap_or(""), r["ears"])).collect();
                format!("{} {} {} {} per={} [{}]", f["state"].as_str().unwrap().to_uppercase(), f["kind"].as_str().unwrap(), f["value"], f["unit"], f["per"], r.join(" | "))
            }).collect();
            println!("  {} {} «{}»  {}", k + 1, line["side"].as_str().unwrap(), line["shown"]["text"].as_str().unwrap(), facts.join(" ; "));
        }
    }
}

/// Whoever listens again ends the doubt of a line with this value.
impl Talk {
    fn amount(&self, k: usize) -> Option<Value> {
        self.line(k)["facts"].as_array()?.iter().find(|f| ["amount", "number"].contains(&f["kind"].as_str().unwrap_or(""))).cloned()
    }
    fn again(&mut self, k: usize, value: f64, after: u64) -> bool {
        let Some(mut fact) = self.amount(k) else { return false };
        if fact["state"] != "checking" { return false }
        let Some(r) = fact["readings"].as_array().unwrap().iter().position(|r| r["value"].as_f64() == Some(value)) else { return false };
        fact["state"] = "clear".into();
        fact["value"] = fact["readings"][r]["value"].clone();
        fact["unit"] = fact["readings"][r]["unit"].clone();
        fact["ears"] = 2.into();
        fact["readings"][r]["ears"] = 2.into();
        let text = self.line(k)["shown"]["text"].clone();
        let id = self.ids[k].clone();
        self.call.put(self.at + after, "fact", json!({"line_id": id, "made_from": text, "round": 1, "by": "listen_again", "fact": fact}));
        true
    }
}

struct Rng(u64);
impl Rng {
    fn n(&mut self, n: u64) -> u64 { self.0 ^= self.0 << 13; self.0 ^= self.0 >> 7; self.0 ^= self.0 << 17; (self.0 >> 11) % n }
    fn of(&mut self, percent: u64) -> bool { self.n(100) < percent }
}
fn money(v: u64) -> String { let s = v.to_string(); let mut o = String::new(); for (i, c) in s.chars().enumerate() { if i > 0 && (s.len() - i) % 3 == 0 { o.push(','); } o.push(c); } o }

const T: [(&str, &[&str], &[&str]); 3] = [
    ("en", &["website", "hosting", "rent", "deposit", "camera"], &["The X is N riyals.", "So the X is N riyals.", "Okay, N riyals.", "And the X is N riyals, as I said.", "N riyals for the X.", "I pay N riyals tomorrow.", "The X is N to M riyals.", "The X is N riyals a month."]),
    ("ar", &["الموقع", "الاستضافة", "الإيجار", "العربون", "الكاميرا"], &["X بـ N ريال.", "يعني X بـ N ريال.", "تمام، N ريال.", "و X بـ N ريال مثل ما قلت.", "N ريال حق X.", "بدفع N ريال بكرة.", "X من N إلى M ريال.", "X بـ N ريال بالشهر."]),
    ("ur", &["ویب سائٹ", "ہوسٹنگ", "کرایہ", "ایڈوانس", "کیمرہ"], &["X N ریال کی ہے۔", "تو X N ریال کی ہے۔", "ٹھیک ہے، N ریال۔", "اور X N ریال کی ہے۔", "X کے N ریال۔", "میں کل N ریال بھیج دوں گا۔", "X N سے M ریال کی ہے۔", "X N ریال مہینہ ہے۔"]),
];

/// More ways to say it: a bare answer, a "no", two things in one line, a thousand in words. Y is another thing.
const MORE: [&[&str]; 3] = [
    &["Yes, N riyals.", "No, the X is N riyals.", "N for the X.", "The X is N riyals and the Y is M riyals.", "Not the Y, the X is N riyals.", "Did you say N riyals for the X?", "So N riyals, right?"],
    &["نعم، N ريال.", "لا، X بـ N ريال.", "N حق X.", "X بـ N ريال و Y بـ M ريال.", "مو Y، X بـ N ريال.", "قلت N ريال حق X؟", "يعني N ريال، صح؟"],
    &["جی، N ریال۔", "نہیں، X N ریال کی ہے۔", "X کے N۔", "X N ریال کی ہے اور Y M ریال کی ہے۔", "Y نہیں، X N ریال کی ہے۔", "کیا آپ نے X کے N ریال کہا؟", "تو N ریال، ٹھیک؟"],
];

/// One talk; the events depend only on the seed. For each line: truth, both ears' numbers, and the last state and value.
fn play(seed: u64, hard: bool, no_far: bool) -> (Vec<(u64, u64, u64, String, Vec<(String, f64)>)>, usize, Talk) {
    facts::NOFAR.with(|n| n.set(no_far));
    let mut r = Rng(seed * 0x9E37_79B9 + 77);
    let mut t = Talk::new();
    let (mut said, mut later): (Vec<(u64, u64, u64, String)>, Vec<(usize, u64, String)>) = (Vec::new(), Vec::new());
    let main = r.n(3) as usize;
    let prices: Vec<u64> = (0..5).map(|_| [50, 500, 5_000, 50_000, 700, 7_000, 900, 35_000, 3_000, 300][r.n(10) as usize]).collect();
    for _ in 0..(4 + r.n(9)) {
        let (lang, things, forms) = T[if r.of(85) { main } else { r.n(3) as usize }];
        let all: Vec<&str> = forms.iter().copied().chain(MORE[T.iter().position(|one| one.0 == lang).unwrap()].iter().copied().filter(|_| hard)).collect();
        let forms = &all;
        let (w, f) = (r.n(if hard { 3 } else { 5 }) as usize, r.n(forms.len() as u64) as usize);
        let y = things[(w + 1) % 3];
        let truth = prices[w];
        let bad = |r: &mut Rng| if r.of(50) { truth * 10 } else if truth >= 500 { truth / 10 } else { truth + 100 };
        let both = r.of(8);
        let wrong = bad(&mut r);
        let (mut e1, mut e2) = if both { (wrong, wrong) } else { (truth, truth) };
        if r.of(12) { e1 = wrong } else if r.of(12) { e2 = wrong }
        let text = |n: u64| forms[f].replace('X', things[w]).replace('Y', y).replace('N', &money(n)).replace('M', &money(truth * 2));
        let side = if r.of(65) { "them" } else { "me" };
        let k = t.end(side, lang, &text(e1), Value::Null);
        said.push((truth, e1, e2, text(e1)));
        let when = r.n(100);
        if when < if hard { 45 } else { 75 } { t.settle(k, &text(e2), 800); } else if when < 90 { later.push((k, 4_000 + r.n(3_000), text(e2))); }
        let mut due = Vec::new();
        later.retain(|(k, after, text)| { let is_due = *k < t.ids.len() - 1; if is_due { due.push((*k, *after, text.clone())); } !is_due });
        for (k, _, text) in due { let data = t.heard(k, &text); t.call.put(t.at + 1_000 + r.n(900), "settled", data); }
        let (again, right, tap, which, listen) = (r.of(60), r.of(85), r.of(if hard { 20 } else { 12 }), r.n(20) as usize, r.of(if hard { 20 } else { 6 }));
        let k = t.ids.len() - 1;
        if again && e1 != e2 { t.again(k, if right { truth } else { wrong } as f64, 2_000); }
        let j = which % t.ids.len();
        if tap && let Some(fact) = t.amount(j).filter(|f| f["state"] == "ask")
            && let Some(p) = fact["readings"].as_array().unwrap().iter().position(|one| one["value"].as_f64() == Some(said[j].0 as f64)) {
            t.call.put(t.at + 2_500, "command", json!({"command": "fact.pick", "command_id": format!("p-{}", t.at), "call": "c_1", "data": {"line_id": t.ids[j], "fact_id": fact["id"], "reading": p}}));
        }
        if listen && let Some(fact) = t.amount(j) {
            t.call.put(t.at + 2_600, "command", json!({"command": "line.listen_again", "command_id": format!("l-{}", t.at), "call": "c_1", "data": {"line_id": t.ids[j], "at": fact["in_shown"]}}));
        }
    }
    t.call.until(t.at + 90_000);
    let ends = said.into_iter().enumerate().map(|(k, (a, b, c, text))| {
        let facts = t.line(k)["facts"].as_array().unwrap().iter().filter(|f| ["amount", "number"].contains(&f["kind"].as_str().unwrap_or(""))).map(|f| (f["state"].as_str().unwrap().to_string(), f["value"].as_f64().unwrap_or(-1.0))).collect();
        (a, b, c, text, facts)
    }).collect();
    let sent = t.call.sent.len();
    (ends, sent, t)
}

/// With the rule and without it: no number may be wrong and sure only with it.
fn compare(from: u64, to: u64, hard: bool) {
    let (mut numbers, mut worse) = (0, 0);
    for seed in from..=to {
        let (with, sent, t) = play(seed, hard, false);
        let (without, _, b) = play(seed, hard, true);
        assert!(sent < 3_000, "talk {seed}: {sent} messages");
        for (k, (a, c)) in with.iter().zip(&without).enumerate() {
            let truth = a.0 as f64;
            let is_wrong = |(state, value): &(String, f64)| state == "clear" && *value != truth && *value != truth * 2.0;
            assert_eq!(a.4.len(), c.4.len(), "talk {seed} line {}", k + 1);
            for (one, other) in a.4.iter().zip(&c.4) {
                numbers += 1;
                if is_wrong(one) && !is_wrong(other) {
                    worse += 1;
                    println!("talk {seed}, hard {hard}, line {}, {truth} was said: {one:?}, without the rule {other:?}", k + 1);
                    t.show("with the rule");
                    b.show("without it");
                }
            }
        }
    }
    assert!(numbers > (to - from) * 5, "only {numbers} numbers");
    assert_eq!(worse, 0, "of {numbers} numbers");
}

/// Red on purpose: it says how many lines of ordinary talks get a mark that nobody needs, for each language.
#[test]
fn counts() {
    let talks: Value = serde_json::from_str(include_str!("talks.json")).unwrap();
    let mut all: std::collections::BTreeMap<String, [usize; 4]> = Default::default();
    let mut lines = String::new();
    for talk in talks.as_array().unwrap() {
        let run = |no_far: bool, strict: bool| {
            facts::NOFAR.with(|n| n.set(no_far));
            facts::STRICT.with(|n| n.set(strict));
            let mut t = Talk::new();
            for line in talk.as_array().unwrap() {
                let get = |k: usize| line[k].as_str().unwrap();
                t.say2(get(0), get(1), get(2), get(2));
            }
            t.call.until(t.at + 60_000);
            facts::STRICT.with(|n| n.set(false));
            (0..t.ids.len()).map(|k| t.line(k)["facts"].as_array().unwrap().iter().any(|f| f["state"] == "ask")).collect::<Vec<bool>>()
        };
        let (base, now, strict) = (run(true, false), run(false, false), run(false, true));
        for (k, line) in talk.as_array().unwrap().iter().enumerate() {
            let c = all.entry(line[1].as_str().unwrap().into()).or_default();
            c[0] += 1;
            for (n, red) in [&base, &now, &strict].into_iter().enumerate() {
                c[n + 1] += usize::from(red[k]);
            }
            if now[k] && !base[k] {
                lines += &format!("{} line {} strict {}: {}\n", line[1], k + 1, strict[k], line[2].as_str().unwrap());
            }
        }
    }
    for (lang, c) in &all {
        println!("error: {lang}: {} lines, red without the rule {}, with it {}, with the strict one {}", c[0], c[1], c[2], c[3]);
    }
    for line in lines.lines().take(25) {
        println!("error: {line}");
    }
    panic!("only a count");
}

/// Red on purpose: every number that ends wrong and sure although an older line of the talk has the number that is ten times away.
#[test]
fn holes() {
    let (mut all, mut found) = (0, 0);
    for seed in 1..=1_500 {
        let (with, ..) = play(seed, true, false);
        for (k, (truth, _, _, _, facts)) in with.iter().enumerate() {
            for (_, value) in facts.iter().filter(|(state, value)| state == "clear" && *value != *truth as f64 && *value != *truth as f64 * 2.0) {
                all += 1;
                let is_far = |other: f64| other > 0.0 && other != *value && { let zeros = (other / value).log10(); (zeros - zeros.round()).abs() < 1e-9 };
                if with[..k].iter().any(|old| old.4.iter().any(|(state, other)| state == "clear" && is_far(*other))) {
                    found += 1;
                    if found <= 4 {
                        println!("error: talk {seed} line {}: {value} for {truth}", k + 1);
                        for (n, (truth, one, two, text, facts)) in with.iter().enumerate() {
                            println!("error:   {} {truth} heard {one}/{two} {facts:?} {text}", n + 1);
                        }
                    }
                }
            }
        }
    }
    println!("error: wrong and sure in 1,500 hard talks: {all}, of them beside an older one ten times away: {found}");
    panic!("only a count");
}

#[test]
fn hard_010001() {
    compare(10001, 10500, true);
}

#[test]
fn hard_010501() {
    compare(10501, 11000, true);
}

#[test]
fn hard_011001() {
    compare(11001, 11500, true);
}

#[test]
fn hard_011501() {
    compare(11501, 12000, true);
}

#[test]
fn hard_012001() {
    compare(12001, 12500, true);
}

#[test]
fn hard_012501() {
    compare(12501, 13000, true);
}

#[test]
fn plain_010001() {
    compare(10001, 10500, false);
}

#[test]
fn plain_010501() {
    compare(10501, 11000, false);
}

#[test]
fn plain_011001() {
    compare(11001, 11500, false);
}

#[test]
fn plain_011501() {
    compare(11501, 12000, false);
}
