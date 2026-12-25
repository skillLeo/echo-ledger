//! Everything this crate asks the shared comparison (`madad_core::key_facts`, `names`, `settle`), and nothing else does: when
//! the comparison moves or grows, only this file changes.

use madad_core::difflib::SequenceMatcher;
use madad_core::key_facts::{self, Doubt, Fact as Core};
use madad_core::names::NameList;
use madad_core::settle::{self, NOT_SURE};
use madad_core::text::tokens;

use super::text::{Text, has_lists};
use super::words::lists;
use crate::input::HeardWord;

pub(super) use madad_core::key_facts::same;

/// What stands on one side of a difference: its kind and its place in characters.
#[derive(Clone)]
pub(super) struct Said {
    pub kind: String,
    pub at: (usize, usize),
}

/// Two texts differ here. At least one side is there.
#[derive(Clone)]
pub(super) struct Differs {
    pub first: Option<Said>,
    pub second: Option<Said>,
}

fn said(fact: &Core) -> Option<Said> {
    let at = (usize::try_from(fact.start).ok()?, usize::try_from(fact.end).ok()?);
    (at.0 < at.1).then(|| Said { kind: fact.kind.clone(), at })
}

fn differs(doubt: &Doubt) -> Option<Differs> {
    let (first, second) = (doubt.first.as_ref().and_then(said), doubt.second.as_ref().and_then(said));
    (first.is_some() || second.is_some()).then_some(Differs { first, second })
}

/// What the shared rules say about the two ears.
pub(super) struct Heard {
    /// The words of ear 2 are good for the screen.
    pub show_second: bool,
    /// Ear 1 or ear 2 wrote nothing that can be used (the wrong letters, no answer).
    pub first_lost: bool,
    pub second_lost: bool,
    pub differs: Vec<Differs>,
    pub word: Option<Differs>,
    /// Facts both ears heard, where ear 1 was not sure: kind and place in the text that is shown.
    pub quiet: Vec<Said>,
    pub same_words: bool,
}

pub(super) fn two_ears(ear1: &str, ear2: &str, lang: &str, words: &[HeardWord], names: &NameList) -> Heard {
    let unsure = words.iter().filter_map(|w| Some((&w.text, w.conf.filter(|conf| *conf < NOT_SURE)?)));
    let unsure: Vec<(String, f64)> = unsure.flat_map(|(word, conf)| tokens(word, lang).into_iter().map(move |t| (t.text, conf))).collect();
    let settled = settle::settle(ear1, Some(ear2), lang, &unsure, None, Some(names));
    let first_lost = key_facts::wrong_script(ear1, lang);
    Heard {
        show_second: settled.came_from == "ear2",
        first_lost,
        second_lost: ear2.trim().is_empty() || key_facts::wrong_script(ear2, lang),
        differs: settled.doubts.iter().filter_map(differs).collect(),
        word: settled.word.as_ref().and_then(differs),
        quiet: settled.quiet.iter().filter_map(said).collect(),
        same_words: !first_lost && settle::alike(ear1, ear2, lang) >= 1.0,
    }
}

/// کل is yesterday and tomorrow; the verb of the line often tells which one.
pub(super) fn decided(mut fact: Core, line: &str, lang: &str) -> Core {
    if fact.kind == "day"
        && !fact.two_meanings.is_empty()
        && let Some(day) = key_facts::which_day(line, Some(lang))
    {
        fact.value = day.into();
        fact.two_meanings.clear();
    }
    fact
}

/// Whether somebody could mishear this number for another one. The shared list has the words that sound alike; a number is
/// heard in parts: "nine hundred" and "five hundred", "one fifteen" and "one fifty".
pub(super) fn number_sounds_alike(v: f64, lang: &str) -> bool {
    let alike = |v: f64| v != 0.0 && key_facts::sounds_like_another(&Core::new("number", v, None), lang);
    if !has_lists(lang) || alike(v) {
        return true;
    }
    let whole = v.abs().trunc();
    let mut rest = whole;
    while rest >= 1.0 {
        let group = rest % 1000.0;
        rest = (rest / 1000.0).trunc();
        let (hundreds, small) = ((group / 100.0).trunc(), group % 100.0);
        if alike(group) || alike(hundreds) || alike(hundreds * 100.0) || alike(small) {
            return true;
        }
        // Urdu has one word for each number up to 99; Arabic and English say the tens and the ones.
        if small > 20.0 && !lang.starts_with("ur") && (alike(small % 10.0) || alike(small - small % 10.0)) {
            return true;
        }
    }
    // ten lakh and ten million are counted in their own groups
    lang.starts_with("ur") && [100_000.0, 10_000_000.0].iter().any(|s| whole >= *s && alike((whole / s).trunc() % 100.0))
}

/// Months and weekdays that sound alike (June and July, Tuesday and Thursday).
pub(super) fn word_sounds_alike(kind: &str, value: &serde_json::Value) -> bool {
    lists().alike.iter().any(|(k, sets)| k == kind && sets.iter().any(|set| set.contains(value)))
}

/// Which words of two texts of the same sound belong together: runs of words, equal or not, that cover both texts.
pub(super) struct Together(Vec<Run>);

#[derive(Clone, Copy)]
struct Run {
    equal: bool,
    one: (usize, usize),
    two: (usize, usize),
}

impl Run {
    /// Words of an equal run, in the other text.
    fn moved(&self, (from, to): (usize, usize)) -> (usize, usize) {
        let (from, to) = (from.max(self.one.0), to.min(self.one.1));
        (self.two.0 + from - self.one.0, self.two.0 + to.max(from) - self.one.0)
    }
}

impl Together {
    pub fn new(one: &Text, two: &Text) -> Self {
        let words = |t: &Text| -> Vec<String> { t.words.iter().map(|w| w.word.clone()).collect() };
        let (a, b) = (words(one), words(two));
        let runs = SequenceMatcher::new(&a, &b).get_opcodes();
        Together(runs.into_iter().map(|(tag, i1, i2, j1, j2)| Run { equal: tag == "equal", one: (i1, i2), two: (j1, j2) }).collect())
    }

    /// The same, seen from the other text.
    pub fn turned(&self) -> Self {
        Together(self.0.iter().map(|r| Run { equal: r.equal, one: r.two, two: r.one }).collect())
    }

    /// The runs that hold any of the words `[from, to)` of the first text.
    fn runs(&self, (from, to): (usize, usize)) -> impl Iterator<Item = &Run> {
        self.0.iter().filter(move |r| r.one.0 < to && from < r.one.1)
    }

    /// Whether these words of the two texts stand at the same place.
    pub fn faces(&self, here: (usize, usize), there: (usize, usize)) -> bool {
        self.runs(here).any(|r| {
            let other = if r.equal { r.moved(here) } else { r.two };
            other.0 < there.1 && there.0 < other.1
        })
    }

    /// The words of the second text that stand where these of the first do. `None`: nothing stands there. In a long run of
    /// other words only the part at the same distance from its start.
    pub fn instead(&self, here: (usize, usize)) -> Option<(usize, usize)> {
        let mut out: Option<(usize, usize)> = None;
        for run in self.runs(here).filter(|r| r.two.0 < r.two.1) {
            let own = (here.0.max(run.one.0), here.1.min(run.one.1).max(here.0.max(run.one.0)));
            let (there, wide) = (run.two.1 - run.two.0, (own.1 - own.0).max(1));
            let part = if run.equal {
                run.moved(here)
            } else if there <= wide + 2 {
                run.two
            } else {
                let from = run.two.0 + (own.0 - run.one.0) * there / (run.one.1 - run.one.0).max(1);
                (from.min(run.two.1 - 1), (from + wide).min(run.two.1))
            };
            out = Some(out.map_or(part, |(from, to)| (from.min(part.0), to.max(part.1))));
        }
        out
    }

    /// The word of the second text that is the same as word `k` of the first.
    pub fn same_word(&self, k: usize) -> Option<usize> {
        self.0.iter().find(|r| r.equal && r.one.0 <= k && k < r.one.1).map(|r| r.two.0 + k - r.one.0)
    }

    /// Where word `k` of the first text would stand in the second.
    pub fn position(&self, k: usize) -> usize {
        self.0.iter().find(|r| r.one.0 <= k && k < r.one.1).map_or(0, |r| (r.two.0 + k - r.one.0).min(r.two.1.max(r.two.0)))
    }
}
