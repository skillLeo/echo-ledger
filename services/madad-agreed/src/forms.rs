//! The whole answers that are a yes, and what may stand beside one: `data/yes.json`.
//!
//! No list can name everything that makes a yes none: "he agrees", "if it is good, then done", "yes, and the app is free".
//! So nothing here looks for bad words. A line is covered by known forms from its first word to its last, or it is no yes.

use std::collections::{HashMap, HashSet};
use std::ops::Range;
use std::sync::OnceLock;

use madad_core::text::{Token, tokens};
use serde_json::Value;

use crate::words::{LANGS, Said, strings};

const TABLE: &str = include_str!("../data/yes.json");
const VALUE: &str = "{v}";
const TOPIC: &str = "{t}";
const ME: &str = "{me}";

#[derive(Clone, Copy, PartialEq, Eq)]
enum Kind {
    /// A yes when it stands alone.
    Yes,
    /// A yes, but behind a value it asks: "five thousand, correct".
    Opens,
    Beside,
    /// Only at the begin of a line: "well", "so".
    First,
    /// "Yes brother, okay", and not "my brother agreed".
    ThenStop,
    /// A pause or an end on both sides.
    Alone,
    /// Only behind a yes: "when can you start?"
    Next,
    Undo,
    No,
}

const KINDS: [(&str, Kind); 9] = [
    ("yes", Kind::Yes),
    ("opens", Kind::Opens),
    ("beside", Kind::Beside),
    ("first", Kind::First),
    ("then_stop", Kind::ThenStop),
    ("alone", Kind::Alone),
    ("next", Kind::Next),
    ("undo", Kind::Undo),
    ("no", Kind::No),
];

/// Forms word by word, or slot by slot: each step leads to the next one.
#[derive(Default)]
struct Step {
    next: HashMap<String, Step>,
    /// What the form is that ends here.
    kinds: Vec<Kind>,
}

struct Table {
    /// What may stand in a yes and behind it.
    forms: Step,
    /// What takes it back.
    against: Step,
    /// "The", "our": they belong to the value or the topic behind them.
    the: Vec<String>,
}

/// Every way to say a form: `(a|b)` is one of these, `(a|b)?` may be missing, `<name>` is one of a set.
fn ways(form: &str, sets: &Value) -> Vec<String> {
    fn all(rest: &mut &str, sets: &Value) -> Vec<String> {
        let mut out = one(rest, sets);
        while let Some(more) = rest.strip_prefix('|') {
            *rest = more;
            out.extend(one(rest, sets));
        }
        out
    }
    fn one(rest: &mut &str, sets: &Value) -> Vec<String> {
        let mut out = vec![String::new()];
        loop {
            *rest = rest.trim_start();
            let mut part = if let Some(inside) = rest.strip_prefix('(') {
                *rest = inside;
                let part = all(rest, sets);
                *rest = rest.strip_prefix(')').unwrap_or(rest);
                part
            } else if let Some((name, behind)) =
                rest.strip_prefix('<').and_then(|name| name.split_once('>'))
            {
                *rest = behind;
                all(&mut sets[name].as_str().unwrap_or_default(), sets)
            } else {
                let is_end = |c: char| c.is_whitespace() || "|()<?".contains(c);
                let end = rest.find(is_end).unwrap_or(rest.len());
                if end == 0 {
                    return out;
                }
                let word = rest[..end].to_string();
                *rest = &rest[end..];
                vec![word]
            };
            if let Some(behind) = rest.strip_prefix('?') {
                *rest = behind;
                part.push(String::new());
            }
            let add = |so_far: &String| {
                part.iter()
                    .map(|more| format!("{so_far} {more}").trim().to_string())
                    .collect::<Vec<_>>()
            };
            out = out.iter().flat_map(add).collect();
        }
    }
    all(&mut &*form, sets)
}

/// The forms of all languages, folded as this one: one line often mixes them.
fn table(lang: &str) -> &'static Table {
    static ALL: OnceLock<[Table; 4]> = OnceLock::new();
    let all = ALL.get_or_init(|| {
        let table: Value = serde_json::from_str(TABLE).unwrap_or_default();
        let mut raw = Vec::new();
        for (key, kind) in KINDS {
            for writing in LANGS {
                for form in strings(&table["forms"][key][writing]) {
                    let ways = ways(&form, &table["sets"]).into_iter();
                    raw.extend(ways.filter(|way| !way.is_empty()).map(|way| (way, writing, kind)));
                }
            }
        }
        LANGS.map(|lang| {
            let mut folded: HashMap<&str, Vec<String>> = HashMap::new();
            let not_in = strings(&table["not_in"][lang]);
            let (mut forms, mut against) = (Step::default(), Step::default());
            for (way, writing, kind) in &raw {
                if *writing != lang && not_in.contains(way) {
                    continue;
                }
                let is_against = matches!(kind, Kind::Undo | Kind::No);
                let mut step = if is_against { &mut against } else { &mut forms };
                for word in way.split_whitespace() {
                    let fold = || {
                        if word.starts_with('{') {
                            return vec![word.to_string()];
                        }
                        tokens(word, lang).into_iter().map(|t| t.word).collect()
                    };
                    for word in folded.entry(word).or_insert_with(fold) {
                        step = step.next.entry(word.clone()).or_default();
                    }
                }
                if !step.kinds.contains(kind) {
                    step.kinds.push(*kind);
                }
            }
            Table { forms, against, the: strings(&table["the"]) }
        })
    });
    &all[LANGS.iter().position(|known| *known == lang).unwrap_or(0)]
}

/// Reads the table now and not in the middle of a call.
pub fn load() {
    table("en");
}

/// "Thursday the 14th of January at three" has three parts.
const PARTS: usize = 3;
/// Nobody names more values in one yes. A line with more is none, and it is not read any further.
const VALUES: usize = 32;
/// So many ways to read the words up to one place are enough. One that is left out can only cost a yes.
const WAYS: usize = 64;

/// Where the words of a line name what was read back. Each place says for which points it may stand, one bit for each.
#[derive(Default)]
pub struct Spots {
    pub points: u32,
    pub values: Vec<(Range<usize>, u64)>,
    pub topics: Vec<(Range<usize>, u64)>,
    pub me: Vec<Range<usize>>,
    /// Where a number begins that the line ends with: more of it may follow.
    pub number: Option<usize>,
}

impl Spots {
    /// "Thursday the 14th", "5,000 a month": the parts of one value that stand side by side are one place, up to `PARTS` of them.
    fn join(&mut self, said: &Said, the: &[String]) {
        let is_the = |words: Range<usize>| {
            said.words
                .get(words)
                .is_some_and(|words| words.iter().all(|word| the.contains(&word.word)))
        };
        let single = self.values.clone();
        let mut known: HashSet<_> = single.iter().cloned().collect();
        let mut last = single.clone();
        for _ in 1..PARTS {
            let mut longer = Vec::new();
            for (at, points) in &last {
                let behind = single.iter().filter(|(next, _)| next.start >= at.end && is_the(at.end..next.start));
                longer.extend(behind.map(|(next, other)| (at.start..next.end, points & other)));
            }
            longer.retain(|joined| joined.1 != 0 && known.insert(joined.clone()));
            self.values.extend(longer.iter().cloned());
            last = longer;
        }
        for places in [&mut self.values, &mut self.topics] {
            for n in 0..places.len() {
                let (at, points) = places[n].clone();
                if at.start > 0 && is_the(at.start - 1..at.start) {
                    places.push((at.start - 1..at.end, points));
                }
            }
        }
    }
}

/// How the words up to a place are covered.
#[derive(Clone, Copy, PartialEq)]
struct Way {
    has_yes: bool,
    /// Nothing but "well" and "so".
    is_first: bool,
    /// Nothing but these and a plain yes.
    is_plain: bool,
    has_next: bool,
    /// The points that were named, when any was.
    named: Option<u64>,
    /// A value or a topic that stands for itself, any value, any topic.
    alone: bool,
    value: bool,
    topic: bool,
}

/// What a line is, read by the known forms.
#[derive(Default)]
pub struct Read {
    ways: Vec<Way>,
    /// More words could still make it a known one: "send me the".
    pub is_begun: bool,
    points: u32,
}

/// One form at one place: what it is, where it ends, and the points of its value and of its topic.
struct Hit {
    kind: Kind,
    to: usize,
    value: Option<u64>,
    topic: Option<u64>,
}

/// The words of a line, with what they name.
struct Walk<'a> {
    said: &'a Said<'a>,
    spots: &'a Spots,
    hits: Vec<Hit>,
    is_begun: bool,
}

impl Walk<'_> {
    /// All forms that go on from this step with word `i`.
    fn go(&mut self, step: &Step, i: usize, value: Option<u64>, topic: Option<u64>) {
        self.hits.extend(step.kinds.iter().map(|kind| Hit { kind: *kind, to: i, value, topic }));
        let Some(word) = self.said.words.get(i) else {
            self.is_begun |= !step.next.is_empty();
            return;
        };
        if let Some(next) = step.next.get(&word.word) {
            self.go(next, i + 1, value, topic);
        }
        // The last word is not finished yet: "than" for "thanks".
        self.is_begun |= i + 1 == self.said.words.len()
            && step.next.keys().any(|next| next.starts_with(word.word.as_str()));
        let here = |at: &Range<usize>| at.start == i && at.end > i;
        if let Some(next) = step.next.get(VALUE) {
            for (at, points) in self.spots.values.iter().filter(|(at, _)| here(at)) {
                self.go(next, at.end, Some(*points), topic);
            }
        }
        if let Some(next) = step.next.get(TOPIC) {
            for (at, points) in self.spots.topics.iter().filter(|(at, _)| here(at)) {
                self.go(next, at.end, value, Some(*points));
            }
        }
        if let Some(next) = step.next.get(ME) {
            for at in self.spots.me.iter().filter(|at| here(at)) {
                self.go(next, at.end, value, topic);
            }
        }
    }
}

impl Read {
    pub fn new(said: &Said, mut spots: Spots) -> Self {
        if spots.values.len() > VALUES {
            return Read::default();
        }
        let table = table(said.lang);
        spots.join(said, &table.the);
        let count = said.words.len();
        let mut at: Vec<Vec<Way>> = vec![Vec::new(); count + 1];
        at[0].push(Way {
            has_yes: false,
            is_first: true,
            is_plain: true,
            has_next: false,
            named: None,
            alone: false,
            value: false,
            topic: false,
        });
        let mut is_begun = false;
        for i in 0..count {
            let from = std::mem::take(&mut at[i]);
            if from.is_empty() {
                continue;
            }
            let mut walk = Walk { said, spots: &spots, hits: Vec::new(), is_begun: spots.number == Some(i) };
            walk.go(&table.forms, i, None, None);
            is_begun |= walk.is_begun;
            for hit in walk.hits {
                for way in from.iter().filter_map(|way| way.with(said, i, &hit)) {
                    if at[hit.to].len() < WAYS && !at[hit.to].contains(&way) {
                        at[hit.to].push(way);
                    }
                }
            }
        }
        Read { ways: at.pop().unwrap_or_default(), is_begun, points: spots.points }
    }

    /// A yes to everything that was read back, or to nothing by name.
    pub fn is_yes(&self) -> bool {
        self.ways.iter().any(|way| way.has_yes && !way.has_next && way.is_whole(self.points))
    }

    /// "Perfect", "hmm", "thank you": no yes, and nothing against one.
    pub fn is_open(&self) -> bool {
        self.ways.iter().any(|way| !way.has_yes && !way.has_next && way.named.is_none())
    }

    /// Nothing in it is new behind a yes: a thank you, the same value, "when can you start?", what people say once they agree.
    pub fn adds_nothing(&self) -> bool {
        self.ways.iter().any(|way| way.is_whole(self.points))
    }

    /// It asks what people ask once they agree.
    pub fn has_next(&self) -> bool {
        self.ways.iter().any(|way| way.has_next)
    }
}

impl Way {
    fn with(mut self, said: &Said, from: usize, hit: &Hit) -> Option<Way> {
        let Hit { kind, to, value, topic } = *hit;
        let fits = match kind {
            Kind::First => self.is_first,
            Kind::Opens => self.is_plain,
            Kind::ThenStop => said.has_pause(to),
            Kind::Alone => said.has_pause(from) && said.has_pause(to),
            _ => true,
        };
        if !fits {
            return None;
        }
        let points = match (value, topic) {
            (Some(value), Some(topic)) => Some(value & topic),
            (value, topic) => value.or(topic),
        };
        // "5,000 for the app": the app has another price.
        if points == Some(0) {
            return None;
        }
        self.has_yes |= matches!(kind, Kind::Yes | Kind::Opens);
        self.has_next |= kind == Kind::Next;
        self.is_first &= kind == Kind::First;
        self.is_plain &= matches!(kind, Kind::First | Kind::Yes | Kind::Opens | Kind::ThenStop)
            && points.is_none();
        if let Some(points) = points {
            // One price of two points names neither.
            let one = if points.count_ones() == 1 { points } else { 0 };
            self.named = Some(self.named.unwrap_or(0) | one);
            self.alone |= value.is_none() || topic.is_none();
            self.value |= value.is_some();
            self.topic |= topic.is_some();
        }
        Some(self)
    }

    /// It names no point, or all of them, and no value stands beside a topic that it was not said for.
    fn is_whole(&self, points: u32) -> bool {
        let all = u64::MAX.checked_shr(64u32.saturating_sub(points)).unwrap_or(0);
        let is_clear = points < 2 || !(self.alone && self.value && self.topic);
        points <= 64 && is_clear && self.named.is_none_or(|named| named == all)
    }
}

/// "I take that back", "no deal": the yes is gone, whenever and wherever it is said.
pub fn takes_all_back(said: &Said) -> bool {
    (0..said.words.len()).any(|i| !against(said, i, Kind::Undo).is_empty())
}

/// The whole line says no, and nothing else.
pub fn is_no(said: &Said) -> bool {
    let is_no = |from: usize| against(said, from, Kind::No).contains(&said.words.len());
    // "Well, no."
    !said.words.is_empty() && (0..said.words.len()).any(|i| is_no(i) && is_before(said, i))
}

/// Only "well" and "oh" stand before this word.
fn is_before(said: &Said, word: usize) -> bool {
    let first = &table(said.lang).forms.next;
    let is_first = |word: &Token| first.get(&word.word).is_some_and(|step| step.kinds.contains(&Kind::First));
    said.words[..word].iter().all(is_first)
}

/// Where forms of this kind end that begin at word `i`. None of them has a slot.
fn against(said: &Said, i: usize, kind: Kind) -> Vec<usize> {
    let mut step = &table(said.lang).against;
    let mut out = Vec::new();
    for (k, word) in said.words.iter().enumerate().skip(i) {
        let Some(next) = step.next.get(&word.word) else {
            break;
        };
        step = next;
        if step.kinds.contains(&kind) {
            out.push(k + 1);
        }
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_form_says_all_its_ways() {
        let sets = serde_json::json!({"it": "it|that", "very": "very|so"});
        let of = |form: &str| {
            let mut ways = ways(form, &sets);
            ways.sort();
            ways
        };
        assert_eq!(of("yes|of course"), ["of course", "yes"]);
        assert_eq!(of("<it>? is (<very> good|fine)"), [
            "is fine", "is so good", "is very good", "it is fine", "it is so good", "it is very good", "that is fine",
            "that is so good", "that is very good"
        ]);
        assert_eq!(of("and? {v} (for {t})?"), ["and {v}", "and {v} for {t}", "{v}", "{v} for {t}"]);
    }

    #[test]
    fn every_kind_is_in_the_table_in_every_language() {
        let table: Value = serde_json::from_str(TABLE).expect("yes.json");
        for (key, _) in KINDS {
            assert!(table["kinds"][key].is_string(), "{key} is not explained");
            for lang in LANGS {
                let forms = strings(&table["forms"][key][lang]);
                assert!(!forms.is_empty(), "{key} has nothing for {lang}");
                for form in forms {
                    let open = form.matches(['(', '<']).count();
                    assert_eq!(open, form.matches([')', '>']).count(), "{form}");
                    for way in ways(&form, &table["sets"]) {
                        assert!(!way.contains(['(', ')', '<', '>', '|', '?']), "{form}: {way}");
                        let is_slot = |word: &str| [VALUE, TOPIC, ME].contains(&word);
                        assert!(way.split(' ').all(|word| !word.contains('{') || is_slot(word)), "{form}");
                    }
                }
            }
        }
        for form in table["sets"].as_object().expect("sets").values() {
            assert!(form.is_string());
        }
    }
}
