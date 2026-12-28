//! Everything this crate asks the shared comparison (`madad_core::compare` and `settle`), and nothing else does: when the
//! comparison moves or grows, only this file changes.

use madad_core::compare::{Doubt, limit_without_its_not, says_total, sounds_like_another, translation};
use madad_core::difflib::SequenceMatcher;
use madad_core::glued::part;
use madad_core::key_facts::{self, Fact as Core};
use madad_core::names::{NameList, Written};
use madad_core::settle::{self, NOT_SURE, State};
use madad_core::text::{fold, tokens};
use madad_core::value::num_str;

use super::letters::same_word;
use super::text::{Text, has_lists};
use super::words::lists;
use crate::input::HeardWord;

pub(super) use madad_core::compare::same;

/// The same kind and the same unit: "riyal" and SAR are one, "riyal" and "dollar" are two, and so are "9,000" and "9,000 riyals".
pub(super) fn one_kind(a: &Core, b: &Core) -> bool {
    let bare = |f: &Core| Core::new(&f.kind, 1.0, f.unit.as_deref());
    a.kind == b.kind && (a.unit == b.unit || (a.unit.is_some() && b.unit.is_some() && same(&bare(a), &bare(b))))
}

/// What stands on one side of a difference, and its place in characters.
#[derive(Clone)]
pub(super) struct Said {
    pub core: Core,
    pub at: (usize, usize),
}

/// Two texts differ here. At least one side is there.
#[derive(Clone)]
pub(super) struct Differs {
    pub first: Option<Said>,
    pub second: Option<Said>,
}

fn said(core: &Core) -> Option<Said> {
    let at = (usize::try_from(core.start).ok()?, usize::try_from(core.end).ok()?);
    (at.0 < at.1).then(|| Said { core: core.clone(), at })
}

fn differs(doubt: &Doubt) -> Option<Differs> {
    let (first, second) = (doubt.first.as_ref().and_then(said), doubt.second.as_ref().and_then(said));
    (first.is_some() || second.is_some()).then_some(Differs { first, second })
}

/// What the shared rules say about the two ears.
pub(super) struct Heard {
    /// The words of ear 2 are good for the screen.
    pub show_second: bool,
    /// The words of that ear, or of ear 1, as the screen writes them. See [`written`].
    pub written: Written,
    /// The words of the other ear in their usual form, for a button. Empty when an ear wrote in the wrong letters.
    pub other: Written,
    /// Ear 1 or ear 2 wrote in the wrong letters.
    pub first_lost: bool,
    pub second_lost: bool,
    /// Ear 2 listened and heard no word: ear 1 may have invented the line.
    pub nothing: bool,
    pub differs: Vec<Differs>,
    pub word: Option<Differs>,
    /// Places in ear 1's words: one more listen is needed there, or none is.
    pub quiet: Vec<(usize, usize)>,
    pub clear: Vec<(usize, usize)>,
    pub same_words: bool,
    /// The facts of each ear as they were compared: "200 and 50 dirhams" is one price when the other ear wrote 250.
    pub ones: Vec<Core>,
    pub twos: Vec<Core>,
}

/// Whether ear 1 was sure of a word. `None`: its engine did not say.
pub(super) fn sure(word: &HeardWord) -> Option<bool> {
    word.conf.map(|c| c >= NOT_SURE)
}

fn not_sure(words: &[HeardWord]) -> Vec<(String, f64)> {
    words.iter().filter(|w| sure(w) == Some(false)).filter_map(|w| Some((w.text.clone(), w.conf?))).collect()
}

fn places(settled: &settle::Settled, state: State) -> Vec<(usize, usize)> {
    settled.facts.iter().filter(|f| f.state == state).filter_map(|f| f.in_ear1).collect()
}

/// The words of an ear as the screen writes them, and where that is another way than its own: a name as the user's list has it, and the
/// usual word for one that an engine writes in many ways, "750 riyals" for "750 reals". `other`: what the other ear heard. Only when it
/// heard the coin too are "1,200 reels" riyals.
pub(super) fn written(one: &Text, other: Option<&Text>, names: Option<&NameList>) -> Written {
    let settled = settle::settle(&one.read, other.map(|two| &*two.read), one.lang, &[], Some("ear1"), names);
    Written { text: settled.shown, changes: settled.changes }
}

/// `keep`: the line has settled without ear 2, so its words stay.
pub(super) fn two_ears(one: &Text, two: &Text, words: &[HeardWord], names: &NameList, keep: bool) -> Heard {
    let (ear1, ear2, lang) = (&*one.read, &*two.read, one.lang);
    let settled = settle::settle(ear1, Some(ear2), lang, &not_sure(words), keep.then_some("ear1"), Some(names));
    let first_lost = key_facts::wrong_script(ear1, lang);
    Heard {
        show_second: settled.came_from == "ear2",
        written: if keep { written(one, None, Some(names)) } else { Written { text: settled.shown.clone(), changes: settled.changes.clone() } },
        first_lost,
        second_lost: key_facts::wrong_script(ear2, lang),
        nothing: two.words.is_empty(),
        differs: settled.doubts.iter().filter_map(differs).collect(),
        word: other_word(&settled, one, two, words, names),
        quiet: places(&settled, State::Held),
        clear: places(&settled, State::Clear),
        same_words: !first_lost && settled.alike >= 1.0,
        other: settled.other,
        ones: settled.first,
        twos: settled.second,
    }
}

/// The ordinary word that the two ears heard in another way. The shared rules name one of them, the first. When that is one English word in
/// two alphabets, the next one is looked for: it may be another word.
fn other_word(settled: &settle::Settled, one: &Text, two: &Text, words: &[HeardWord], names: &NameList) -> Option<Differs> {
    let mut word = settled.word.clone()?;
    let mut taken: Vec<(i64, i64)> = settled.first.iter().map(|f| (f.start, f.end)).collect();
    taken.extend(settled.doubts.iter().filter_map(|d| d.first.as_ref().map(|f| (f.start, f.end))));
    let low = || not_sure(words).iter().flat_map(|(word, _)| tokens(&part(word, one.lang, Some(names)).text, one.lang)).map(|token| token.word).collect();
    let mut unsure = None;
    // "Present" and برسنت, "number" and نومبر: the reader knows one of them, "percent" and "November", so they are two words.
    let is_known = |fact: &Core| fact.text.split_whitespace().any(|word| lists().is_small(word) || lists().months.contains_key(&fold(word, "ar")));
    while let (Some(first), Some(second)) = (&word.first, &word.second)
        && is_known(first) == is_known(second)
        && same_word(&first.text, &second.text, one.lang)
    {
        taken.push((first.start, first.end));
        word = settle::word_doubt(&one.read, &two.read, one.lang, unsure.get_or_insert_with(low), &taken)?;
    }
    differs(&word)
}

/// Where facts stand that need a second ear.
pub(super) fn waits_alone(one: &Text, words: &[HeardWord]) -> Vec<(usize, usize)> {
    places(&settle::settle(&one.read, None, one.lang, &not_sure(words), None, None), State::Held)
}

/// What both ears wrote and nobody says ("6-6,000 dollars", "this one fifty"), or what may mean something else ("1,200 reels in
/// total", "fitting is 100 and 50 dirhams"): they have heard the words, and still nobody has heard this value.
pub(super) fn nobody_says(one: &Core, two: &Core) -> bool {
    one.odd || two.odd || (one.with_one.is_some() && two.with_one.is_some()) || (one.late && two.late)
}

/// "At least 5,000" that the translation turns into "at most", or "not more than" into "more than": the place of these words in the
/// line and in the translation. The second is a lost "not", and the crate that looks at those takes "not more than" for "at most".
pub(super) fn turned_limits(line: &Text, other: &Text) -> Vec<((usize, usize), (usize, usize))> {
    if !has_lists(line.lang) || !has_lists(other.lang) || !may_turn(line, other) {
        return Vec::new();
    }
    compared_limits(line, other)
}

fn compared_limits(line: &Text, other: &Text) -> Vec<((usize, usize), (usize, usize))> {
    let doubts = translation(&line.read, &other.read, line.lang, other.lang);
    let both = doubts.iter().filter(|d| d.kind == "word").filter_map(differs);
    let turned = both.filter_map(|d| Some((d.first?.at, d.second?.at)));
    let has_lost = doubts.iter().any(|d| d.kind == "not");
    let lost = has_lost.then(|| limit_without_its_not(&line.read, &other.read, line.lang, other.lang)).flatten();
    turned.chain(lost.and_then(|(one, two)| Some((said(&one)?.at, said(&two)?.at)))).collect()
}

/// Only a limit turns a limit round, and a deadline a deadline: both texts must have one. Few lines have any, and to look for these
/// words is far less work than to compare the texts.
fn may_turn(line: &Text, other: &Text) -> bool {
    let (one, two) = (lists().of(line.lang), lists().of(other.lang));
    (one.limits.is_in(&line.words) && two.limits.is_in(&other.words)) || (one.deadlines.is_in(&line.words) && two.deadlines.is_in(&other.words))
}

/// کل is yesterday and tomorrow, and پرسوں is two days from today on either side. The verb of the line often tells which one.
pub(super) fn decided(mut fact: Core, line: &str, lang: &str) -> Core {
    let name = fact.value.as_str().filter(|_| fact.kind == "day").unwrap_or_default().to_string();
    if !matches!(name.as_str(), "kal" | "parson") {
        return fact;
    }
    let Some(day) = key_facts::which_day(line, Some(lang)) else { return fact };
    if name == "kal" {
        fact.value = day.into();
        fact.two_meanings.clear();
    } else {
        let others = if day == "tomorrow" { ["two days ago", "day before yesterday"] } else { ["in two days", "day after tomorrow"] };
        fact.two_meanings.retain(|day| !others.contains(&day.as_str()));
    }
    fact
}

/// Where the other text says "in total" for the کل at this place, which may be tomorrow and may be that: کل کتنے جوڑے چاہییں.
pub(super) fn total_for(line: &Text, at: (usize, usize), other: &Text) -> Option<(usize, usize)> {
    let is_unclear = |f: &Core| f.or_total && (f.start as usize) < at.1 && (f.end as usize) > at.0;
    let is_unclear = key_facts::read(&line.read, Some(line.lang)).iter().any(is_unclear);
    is_unclear.then(|| says_total(&other.read, other.lang)).flatten()
}

/// Whether somebody could mishear this value for another one. Nobody knows it for a language without lists.
pub(super) fn sounds_alike(fact: &Core, lang: &str) -> bool {
    !has_lists(lang) || sounds_like_another(fact, lang) || behind_the_point(fact).into_iter().any(|v| sounds_like_another(&Core::new("number", v, None), lang))
}

/// The numbers that are said behind the point, where the shared rule does not look: the 5 of 3.5, the 1, the 5 and the 15 of 1.15,
/// and of money also the 50 of 11.5. A part of an hour or a week is said as "and a half", which sounds like nothing else.
fn behind_the_point(fact: &Core) -> Vec<f64> {
    let all = fact.value.num().map(|v| num_str(v.abs())).unwrap_or_default();
    let Some((_, part)) = all.split_once('.').filter(|_| fact.kind != "duration") else { return Vec::new() };
    let digits: Vec<f64> = part.chars().filter_map(|c| c.to_digit(10)).map(f64::from).collect();
    let two = match digits[..] {
        [one] if fact.kind == "amount" => Some(one * 10.0),
        [ten, one, ..] => Some(ten * 10.0 + one),
        _ => None,
    };
    digits.into_iter().chain(two).collect()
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

/// For each word of one text its place in the other one, both ways, where every best way to lay the two upon each other says so. In "Lunch
/// is included, dinner is included" an "is" that one ear lost may be either, so none of them is sure. `left_out`: the words of each text
/// that have no part in it.
pub(super) fn surely_same(one: &Text, two: &Text, left_out: [&dyn Fn(usize) -> bool; 2]) -> [Vec<Option<usize>>; 2] {
    let rows = |text: &Text, out: &dyn Fn(usize) -> bool| -> Vec<usize> { (0..text.words.len()).filter(|k| !out(*k)).collect() };
    let (a, b) = (rows(one, left_out[0]), rows(two, left_out[1]));
    let equal = |x: usize, y: usize| one.words[a[x]].word == two.words[b[y]].word;
    // The most words that the beginnings of both have in common, and the most that the rests have.
    let mut before = vec![vec![0_usize; b.len() + 1]; a.len() + 1];
    let mut behind = before.clone();
    for x in 0..a.len() {
        for y in 0..b.len() {
            before[x + 1][y + 1] = if equal(x, y) { before[x][y] + 1 } else { before[x][y + 1].max(before[x + 1][y]) };
        }
    }
    for x in (0..a.len()).rev() {
        for y in (0..b.len()).rev() {
            behind[x][y] = if equal(x, y) { behind[x + 1][y + 1] + 1 } else { behind[x + 1][y].max(behind[x][y + 1]) };
        }
    }
    let most = behind[0][0];
    let mut out = [vec![None; one.words.len()], vec![None; two.words.len()]];
    for x in 0..a.len() {
        let is_needed = (0..=b.len()).all(|y| before[x][y] + behind[x + 1][y] < most);
        let mut places = (0..b.len()).filter(|y| equal(x, *y) && before[x][*y] + 1 + behind[x + 1][*y + 1] == most);
        if let (true, Some(y), None) = (is_needed, places.next(), places.next()) {
            (out[0][a[x]], out[1][b[y]]) = (Some(b[y]), Some(a[x]));
        }
    }
    out
}

#[cfg(test)]
mod tests {
    use madad_core::data::{number_words, strings};
    use madad_core::text::arabic_letters;

    use super::*;

    /// Every limit and every deadline of the lists, also behind an "and", beside words that say the other side of it.
    #[test]
    fn no_limit_that_is_turned_round_is_passed_over() {
        let meaning = &number_words()["meaning"];
        let limits = meaning["limits"]["groups"].as_array().into_iter().flatten().flat_map(|group| strings(&group["words"]));
        let deadlines = meaning["turned"]["pairs"].as_array().into_iter().flatten().flat_map(|pair| [strings(&pair[0]), strings(&pair[1])].concat());
        let (mut all, mut turned) = (0, 0);
        for words in limits.chain(deadlines) {
            let (langs, starts) = if arabic_letters(&words) { (["ar", "ur"], &["", "و"][..]) } else { (["en", "ur-Latn"], &[""][..]) };
            let mut is_turned = false;
            for (lang, start) in langs.into_iter().flat_map(|lang| starts.iter().map(move |start| (lang, start))) {
                let line = format!("5000 {start}{words} 5000");
                let line = Text::new(&line, lang);
                for other in ["more than 5000", "less than 5000", "before 5000", "after 5000"] {
                    let other = Text::new(other, "en");
                    let found = compared_limits(&line, &other);
                    is_turned |= !found.is_empty();
                    assert_eq!(turned_limits(&line, &other), found, "{lang}: {} / {}", line.raw, other.raw);
                }
            }
            all += 1;
            turned += usize::from(is_turned);
        }
        assert!(all > 200 && turned * 2 > all, "only {turned} of {all} are turned round here, so this proves little");
    }
}
