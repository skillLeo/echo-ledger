//! Two texts side by side: two ears on the same sound ([`two_ears`]), or a line and its translation ([`translation`]).
//! Everything that does not say the same is a [`Doubt`].
//!
//! Two ears are lined up word by word first, so the place of a fact counts and not only how many there are:
//! - a weak number ("one", ألف, دو) is compared with what the other ear heard at the same place. Heard by one ear only, it
//!   is an ordinary word and no doubt;
//! - "not thirty, thirteen" against "thirty, not thirteen" are two lost "nots", although both ears heard one;
//! - what no fact explains (a code with letters, a month without a price, "before" against "after", "less" against "more")
//!   is found in the words that differ: two different numbers are a doubt, anything else gets one more listen that nobody
//!   sees (`check`).
//!
//! A translation has other words in another order, so only the facts count, wherever they stand (see [`Anywhere`]), and a
//! "not" that the other language says without one ("I only have", "wrong", "until") is no doubt.

use std::collections::{HashMap, HashSet};
use std::ops::Range;

use crate::difflib::SequenceMatcher;
use crate::key_facts::{Fact, Line, Mark, Or, Phrases, Pieces, book, every_nor, guess_lang, is_changed_by_a_letter, language, line, lists, or_a_thousandth, which_day};
use crate::text::{Token, slice};
use crate::value::{Value, py_mod};

/// Below this share of the same words, ear 2 heard something else (noise, another person).
pub const TOO_DIFFERENT: f64 = 0.5;

/// More words than any line has: an engine that says the same words again and again. Lining them up would cost minutes, so
/// nothing is compared and every fact of the first text is a doubt.
const NO_LINE: usize = 1_000;

fn no_line(a: &Line, b: &Line) -> bool {
    a.toks.len().max(b.toks.len()) > NO_LINE
}

fn all_doubts(l: &Line) -> Vec<Doubt> {
    l.every.iter().filter(|f| !f.weak && !f.soft).map(|f| Doubt::new(&f.kind, Some(f.clone()), None)).collect()
}

/// Two readings that do not say the same.
#[derive(Clone, Debug, PartialEq)]
pub struct Doubt {
    pub kind: String,
    /// What ear 1 heard.
    pub first: Option<Fact>,
    /// What ear 2 heard.
    pub second: Option<Fact>,
    /// differs, only first, only second
    pub reason: &'static str,
    /// Where it stands in the first text, in characters. When only ear 2 heard it: the words it would change.
    pub place: Option<(i64, i64)>,
}

impl Doubt {
    pub fn new(kind: &str, first: Option<Fact>, second: Option<Fact>) -> Self {
        let reason = match (&first, &second) {
            (Some(_), Some(_)) => "differs",
            (Some(_), None) => "only first",
            _ => "only second",
        };
        let place = first.as_ref().map(|f| (f.start, f.end));
        Doubt { kind: kind.to_string(), first, second, reason, place }
    }
}

const COUNT: [&str; 7] = ["amount", "percent", "number", "duration", "time", "date", "code"];
const DAYS: [&str; 5] = ["month", "weekday", "day", "prayer", "event"];
const MIXED: [&str; 6] = ["amount", "number", "duration", "time", "date", "code"];

fn readings(f: &Fact) -> Vec<(String, Value)> {
    let kind = if f.kind == "time" || f.kind == "date" { f.kind.clone() } else { "number".to_string() };
    let mut out = vec![(kind, f.value.clone())];
    out.extend(f.also.iter().cloned());
    out
}

fn units_fit(a: &Fact, b: &Fact) -> bool {
    a.unit == b.unit || a.unit.is_none() || b.unit.is_none()
}

fn same_money(a: &Fact, b: &Fact) -> bool {
    let pair: HashSet<String> = [a.unit.clone().unwrap_or_default(), b.unit.clone().unwrap_or_default()].into_iter().collect();
    a.unit == b.unit || lists().same_money.contains(&pair)
}

/// Whether two facts of two readings say the same.
pub fn same(a: &Fact, b: &Fact) -> bool {
    if a.kind == "day" && b.kind == "day" {
        let in_list = |v: &Value, list: &[String]| v.as_str().is_some_and(|v| list.iter().any(|m| m == v));
        return a.value == b.value || in_list(&b.value, &a.two_meanings) || in_list(&a.value, &b.two_meanings);
    }
    if a.kind != b.kind && !(MIXED.contains(&a.kind.as_str()) && MIXED.contains(&b.kind.as_str())) {
        return false;
    }
    if a.kind == "code" || b.kind == "code" {
        return a.value.py_str() == b.value.py_str();
    }
    if a.kind == "date" && b.kind == "date" {
        // "the 15th" and "15 January" can be the same day
        let (x, y) = (a.value.py_str(), b.value.py_str());
        return x.split('-').zip(y.split('-')).all(|(p, q)| p == q) && units_fit(a, b);
    }
    if a.kind == "time" && b.kind == "time" {
        let fit = match (a.value.num(), b.value.num()) {
            (Some(x), Some(y)) => py_mod(x, 720.0) == py_mod(y, 720.0),
            _ => false,
        };
        return fit && units_fit(a, b);
    }
    // the seventh floor (a day, as "the 7th" is) and الدور السابع
    if (a.kind == "date" && b.weak && b.kind == "number") || (b.kind == "date" && a.weak && a.kind == "number") {
        return a.value.py_str() == b.value.py_str();
    }
    if a.kind == "duration" && b.kind == "duration" && a.unit != b.unit {
        // 90 minutes and an hour and a half, two weeks and 14 days
        let long = |f: &Fact| f.unit.as_ref().and_then(|u| lists().lengths.get(u)).zip(f.value.num()).map(|((base, n), v)| (base, v * n));
        if let (Some((x, m)), Some((y, n))) = (long(a), long(b)) {
            return x == y && (m - n).abs() < 0.01;
        }
    }
    let (ra, rb) = (readings(a), readings(b));
    if !ra.iter().any(|x| rb.iter().any(|y| x.0 == y.0 && x.1 == y.1)) {
        return false;
    }
    units_fit(a, b) || same_money(a, b)
}

/// The day and the month of a date, as the reader wrote them: "14-8", "20-ramadan", or the day alone.
fn day_and_month(f: &Fact) -> Option<(String, Option<String>)> {
    let value = (f.kind == "date").then(|| f.value.py_str())?;
    Some(match value.split_once('-') {
        Some((day, month)) => (day.to_string(), Some(month.to_string())),
        None => (value, None),
    })
}

/// The month of a date, when its words say one.
pub fn month_of(f: &Fact) -> Option<String> {
    day_and_month(f)?.1
}

/// "14 August" and "the 14th" can be one day, and for a translation, a deal and somebody who hears the line again they are ([`same`]). Still only
/// one of the two says the month. For the two ears of a line these are two readings: nobody else has heard it. Only what the reader took for a month counts, never a word that sounds like one: from sounds "8 agents" becomes 8 August.
pub fn is_month_in_one(a: &Fact, b: &Fact) -> bool {
    matches!((day_and_month(a), day_and_month(b)), (Some((day, month)), Some((other, others))) if day == other && month.is_some() != others.is_some())
}

/// The year of a date, when its words say one: the reader has it as the unit.
pub fn year_of(f: &Fact) -> Option<i64> {
    f.unit.as_deref().filter(|_| f.kind == "date")?.parse().ok()
}

/// The same for the year: "21 August 2026" and "21 August".
pub fn is_year_in_one(a: &Fact, b: &Fact) -> bool {
    matches!((day_and_month(a), day_and_month(b)), (Some(one), Some(other)) if one == other) && year_of(a).is_some() != year_of(b).is_some()
}

/// Whether only one of the two says the month or the year of the same date.
pub fn is_part_in_one(a: &Fact, b: &Fact) -> bool {
    is_month_in_one(a, b) || is_year_in_one(a, b)
}

// ---------------------------------------------------------------- the words side by side

/// A run of words: the same in both texts, or not.
struct Block {
    /// Equal words, or the same letters written apart (سبعت آلاف, سبعتآلاف).
    same: bool,
    equal: bool,
    a: Range<usize>,
    b: Range<usize>,
}

/// Which words of two texts stand beside each other.
struct Beside {
    blocks: Vec<Block>,
    of_a: Vec<usize>,
    of_b: Vec<usize>,
}

impl Beside {
    fn new(a: &[Token], b: &[Token]) -> Self {
        let wa: Vec<&str> = a.iter().map(|t| t.word.as_str()).collect();
        let wb: Vec<&str> = b.iter().map(|t| t.word.as_str()).collect();
        let (mut blocks, mut of_a, mut of_b) = (Vec::new(), vec![0; a.len()], vec![0; b.len()]);
        for (tag, a1, a2, b1, b2) in SequenceMatcher::new(&wa, &wb).get_opcodes() {
            let (x, y) = (wa[a1..a2].concat(), wb[b1..b2].concat());
            let letters = x == y && x.chars().any(|c| !c.is_ascii_digit()); // "20 5" and "205" are two numbers
            of_a[a1..a2].fill(blocks.len());
            of_b[b1..b2].fill(blocks.len());
            blocks.push(Block { same: tag == "equal" || letters, equal: tag == "equal", a: a1..a2, b: b1..b2 });
        }
        Beside { blocks, of_a, of_b }
    }

    /// The words of the second text beside word `i` of the first.
    fn in_b(&self, i: usize) -> Range<usize> {
        let block = &self.blocks[self.of_a[i]];
        if block.equal { block.b.start + i - block.a.start..block.b.start + i - block.a.start + 1 } else { block.b.clone() }
    }

    fn in_a(&self, i: usize) -> Range<usize> {
        let block = &self.blocks[self.of_b[i]];
        if block.equal { block.a.start + i - block.b.start..block.a.start + i - block.b.start + 1 } else { block.a.clone() }
    }

    fn touch(&self, a: &Range<usize>, b: &Range<usize>) -> bool {
        a.clone().any(|i| {
            let other = self.in_b(i);
            other.start < b.end && b.start < other.end
        })
    }

    /// Both ears heard the word at `i` and `j`, and only one of them as a "not": زي ما اتفقنا is "as we agreed", ما اتفقنا "we
    /// did not agree". That word with the different ones beside it.
    fn around(&self, k: usize, i: usize, j: usize) -> Option<(Range<usize>, Range<usize>)> {
        if !self.blocks[k].equal {
            return None;
        }
        let differs = |n: usize| self.blocks.get(n).filter(|b| !b.same);
        if let Some(b) = k.checked_sub(1).and_then(differs) {
            return Some((b.a.start..i + 1, b.b.start..j + 1));
        }
        differs(k + 1).map(|b| (i..b.a.end, j..b.b.end))
    }

    /// The words of the first text for something only the second one has: what stands at that place, else the next word.
    fn place_in_a(&self, b: &Range<usize>) -> Option<Range<usize>> {
        other_place(b, |i| self.in_a(i), self.of_a.len())
    }

    fn place_in_b(&self, a: &Range<usize>) -> Option<Range<usize>> {
        other_place(a, |i| self.in_b(i), self.of_b.len())
    }
}

/// The words of the other text beside `own`, or the next word when nothing stands there. `len`: the words of the other text.
fn other_place(own: &Range<usize>, beside: impl Fn(usize) -> Range<usize>, len: usize) -> Option<Range<usize>> {
    let (mut from, mut to, mut gap) = (usize::MAX, 0, None);
    for i in own.clone() {
        let r = beside(i);
        if r.is_empty() {
            gap.get_or_insert(r.start);
        } else {
            (from, to) = (from.min(r.start), to.max(r.end));
        }
    }
    if from < to {
        return Some(from..to);
    }
    let at = gap?;
    if at < len { Some(at..at + 1) } else { len.checked_sub(1).map(|last| last..len) }
}

/// Where the words of one ear stand in the words of the other. Places count characters; the second number is the first
/// character behind the words.
pub struct Places {
    first: Vec<(usize, usize)>,
    second: Vec<(usize, usize)>,
    beside: Option<Beside>,
}

impl Places {
    /// Three words or less on both sides: "Khalid." and "Khulood." have no word in common and answer one question.
    pub(crate) fn few_words(&self) -> bool {
        self.first.len() <= 3 && self.second.len() <= 3
    }

    /// The words of the second text beside a place of the first one, or the next word when ear 2 heard nothing there.
    pub fn in_second(&self, place: (usize, usize)) -> Option<(usize, usize)> {
        let beside = self.beside.as_ref()?;
        chars_of(&self.second, &beside.place_in_b(&words_of(&self.first, place)?)?)
    }

    /// The same the other way round.
    pub fn in_first(&self, place: (usize, usize)) -> Option<(usize, usize)> {
        let beside = self.beside.as_ref()?;
        chars_of(&self.first, &beside.place_in_a(&words_of(&self.second, place)?)?)
    }
}

fn words_of(toks: &[(usize, usize)], place: (usize, usize)) -> Option<Range<usize>> {
    let from = toks.partition_point(|t| t.1 <= place.0);
    let to = toks.partition_point(|t| t.0 < place.1);
    (from < to).then_some(from..to)
}

fn chars_of(toks: &[(usize, usize)], words: &Range<usize>) -> Option<(usize, usize)> {
    Some((toks.get(words.start)?.0, toks.get(words.end.checked_sub(1)?)?.1))
}

/// The words a fact covers.
fn span(toks: &[Token], f: &Fact) -> Range<usize> {
    let from = toks.iter().position(|t| t.end as i64 > f.start).unwrap_or(toks.len());
    let to = toks.iter().rposition(|t| (t.start as i64) < f.end).map_or(from, |i| i + 1);
    from..to.max(from)
}

fn place(toks: &[Token], r: &Range<usize>) -> Option<(i64, i64)> {
    Some((toks.get(r.start)?.start as i64, toks.get(r.end.checked_sub(1)?)?.end as i64))
}

// ---------------------------------------------------------------- facts side by side

type Left = (Option<usize>, Option<usize>);

/// The longest row of equal facts, and what is left between them, paired where it belongs together.
fn row(a: &[&Fact], b: &[&Fact], touch: &dyn Fn(usize, usize) -> Option<bool>) -> (Vec<(usize, usize)>, Vec<Left>) {
    let (n, m) = (a.len(), b.len());
    let weight = |i: usize, j: usize| {
        let strong = usize::from(!a[i].weak) + usize::from(!b[j].weak);
        [10, 1000, 2000][strong] + usize::from(touch(i, j) == Some(true))
    };
    let mut best = vec![vec![0usize; m + 1]; n + 1];
    for i in (0..n).rev() {
        for j in (0..m).rev() {
            let other = best[i + 1][j].max(best[i][j + 1]);
            best[i][j] = if same(a[i], b[j]) { other.max(best[i + 1][j + 1] + weight(i, j)) } else { other };
        }
    }
    let (mut pairs, mut left) = (Vec::new(), Vec::new());
    let (mut i, mut j, mut from) = (0, 0, (0, 0));
    while i < n || j < m {
        if i < n && j < m && same(a[i], b[j]) && best[i][j] == best[i + 1][j + 1] + weight(i, j) {
            left.extend(pair_up(a, b, from.0..i, from.1..j, touch));
            pairs.push((i, j));
            (i, j) = (i + 1, j + 1);
            from = (i, j);
        } else if j >= m || (i < n && best[i + 1][j] >= best[i][j + 1]) {
            i += 1;
        } else {
            j += 1;
        }
    }
    left.extend(pair_up(a, b, from.0..n, from.1..m, touch));
    (pairs, left)
}

/// Pairs what is left between two equal facts, with as few doubts as possible. A weak or soft fact counts only beside
/// another one (two ears: at the same place); alone it is no doubt.
fn pair_up(a: &[&Fact], b: &[&Fact], ra: Range<usize>, rb: Range<usize>, touch: &dyn Fn(usize, usize) -> Option<bool>) -> Vec<Left> {
    let alone = |f: &Fact| if f.weak || f.soft { 0 } else { 10 };
    // "one" is an ordinary word in every language; "nine", a date like 5/3 and "in March" are not
    let counts = |f: &Fact| f.value.num().map_or(f.kind != "number", |v| v >= 2.0);
    let cost = |i: usize, j: usize| -> Option<i32> {
        let (x, y) = (a[i], b[j]);
        let kind = i32::from(x.kind == y.kind);
        let light = |f: &Fact| f.weak || f.soft;
        match touch(i, j) {
            Some(near) => match (light(x), light(y)) {
                (false, false) => Some(10 - 3 * i32::from(near) - kind),
                (true, true) => near.then_some(-1),
                _ => near.then_some(7 - kind),
            },
            // a translation has no places: only the order counts
            None => match (x.weak, y.weak) {
                (false, false) if x.soft && y.soft => Some(-1),
                (false, false) => Some(10 - kind),
                (true, true) => (counts(x) && counts(y)).then_some(-1),
                (true, false) => (counts(x) && !y.soft).then_some(9 - kind),
                (false, true) => (counts(y) && !x.soft).then_some(9 - kind),
            },
        }
    };
    let (n, m) = (ra.len(), rb.len());
    let mut best = vec![vec![0i32; m + 1]; n + 1];
    for i in (0..=n).rev() {
        for j in (0..=m).rev() {
            let mut low = if i == n && j == m { 0 } else { i32::MAX };
            if i < n {
                low = low.min(best[i + 1][j] + alone(a[ra.start + i]));
            }
            if j < m {
                low = low.min(best[i][j + 1] + alone(b[rb.start + j]));
            }
            if i < n
                && j < m
                && let Some(c) = cost(ra.start + i, rb.start + j)
            {
                low = low.min(best[i + 1][j + 1] + c);
            }
            best[i][j] = low;
        }
    }
    let (mut out, mut i, mut j) = (Vec::new(), 0, 0);
    while i < n || j < m {
        let (x, y) = (ra.start + i, rb.start + j);
        if i < n && j < m && cost(x, y).is_some_and(|c| best[i][j] == best[i + 1][j + 1] + c) {
            out.push((Some(x), Some(y)));
            (i, j) = (i + 1, j + 1);
        } else if i < n && best[i][j] == best[i + 1][j] + alone(a[x]) {
            out.push((Some(x), None));
            i += 1;
        } else {
            out.push((None, Some(y)));
            j += 1;
        }
    }
    out
}

// ---------------------------------------------------------------- two ears

/// Two readings of the same sound.
pub struct Compared {
    /// The facts of the first text, as `read` gives them.
    pub first: Vec<Fact>,
    pub second: Vec<Fact>,
    pub doubts: Vec<Doubt>,
    /// `uid`s of the facts that say the same in both. A fact beside itself: the other ear heard the same words, and they are
    /// no fact there ("one thing", "1 thing").
    pub pairs: Vec<(u64, u64)>,
    /// `uid`s of a "no" that only one ear has and that says nothing more: لا ما نقدر beside ما نقدر.
    pub alone: Vec<u64>,
    /// Words that differ and can change the meaning, but are no fact, in the order of the line: one more listen for the first
    /// that touches no doubt, nobody sees it.
    pub checks: Vec<Doubt>,
    /// How many of the words are the same, 0.0 to 1.0.
    pub alike: f64,
    pub places: Places,
    /// A word of each text that nobody writes like this ("3hirtwo", مموافق for مو موافق), by its characters.
    pub broken: [Option<(usize, usize)>; 2],
    /// The yes or no of each text, as [`crate::key_facts::answer_at`] gives it.
    pub answers: [Option<(&'static str, usize, usize)>; 2],
}

/// The words of a line, each number as one word however it was written: "nine thousand riyals" and "9,000". `nots`: false
/// leaves out what moves when a "not" moves, the "nots" and the و before a word (ما نقدر نسلم وندفع, نقدر نسلم وما ندفع).
fn heard(l: &Line, nots: bool) -> Vec<String> {
    let facts: Vec<(Range<usize>, &Fact)> = l.every.iter().filter(|f| COUNT.contains(&f.kind.as_str()) || (!nots && f.kind == "not")).map(|f| (span(&l.toks, f), f)).collect();
    let bare = |w: &str| w.strip_prefix('و').filter(|rest| !nots && rest.chars().count() > 2).unwrap_or(w).to_string();
    let (mut out, mut i) = (Vec::new(), 0);
    while i < l.toks.len() {
        match facts.iter().find(|(r, _)| r.contains(&i)) {
            Some((r, f)) => {
                if f.kind != "not" {
                    out.push(f.value.py_str());
                }
                i = r.end;
            }
            None => {
                out.push(bare(&l.toks[i].word));
                i += 1;
            }
        }
    }
    out
}

/// How much of two lines is the same. A "not" that moved or got lost does not make them two different lines.
fn share(a: &Line, b: &Line) -> f64 {
    let (x, y) = (heard(a, false), heard(b, false));
    let without = if x.is_empty() || y.is_empty() { 0.0 } else { alike(&x, &y) };
    alike(&heard(a, true), &heard(b, true)).max(without)
}

/// How much of two lines is the same.
pub(crate) fn lines_alike(a: &str, b: &str, lang: &str) -> f64 {
    let (a, b) = (line(a, lang), line(b, lang));
    if no_line(&a, &b) { 0.0 } else { share(&a, &b) }
}

/// 1.0 = the same words, 0.0 = nothing in common.
fn alike(x: &[String], y: &[String]) -> f64 {
    if x.is_empty() && y.is_empty() {
        return 1.0;
    }
    let mut row: Vec<usize> = (0..=y.len()).collect();
    for (i, p) in x.iter().enumerate() {
        let mut prev = row[0];
        row[0] = i + 1;
        for (j, q) in y.iter().enumerate() {
            let here = row[j + 1];
            row[j + 1] = (row[j + 1] + 1).min(row[j] + 1).min(prev + usize::from(p != q));
            prev = here;
        }
    }
    (1.0 - row[y.len()] as f64 / x.len().max(y.len()) as f64).max(0.0)
}

/// Words that are said twice ("I can't, I can't pay") and that one ear wrote once.
fn said_twice(toks: &[Token], r: &Range<usize>) -> bool {
    let n = r.len();
    let word = |i: usize| toks.get(i).map(|t| t.word.as_str());
    let like = |from: usize| r.clone().enumerate().all(|(k, i)| word(from + k).is_some() && word(from + k) == word(i));
    n > 0 && (like(r.end) || (r.start >= n && like(r.start - n)))
}

/// One ear's text while the two are compared.
struct Side<'x> {
    line: &'x Line,
    /// Words that a fact explains.
    known: Vec<bool>,
}

impl Side<'_> {
    fn know(&mut self, r: Range<usize>) {
        self.known[r].fill(true);
    }
}

/// Lines up what two ears heard.
pub fn two_ears(first: &str, second: &str, lang: &str) -> Compared {
    two_ears_of(first, second, lang, false, false)
}

/// `keep`: the words of the first ear stand on the screen already and stay, so of a number that both ears wrote in two pieces the first
/// reading is the one with these words. `own`: these are the two ears of the line, and not one of them beside somebody who hears it again.
pub(crate) fn two_ears_of(first: &str, second: &str, lang: &str, keep: bool, own: bool) -> Compared {
    let lang = language(lang);
    let (mut la, mut lb) = (line(first, lang), line(second, lang));
    for l in [&mut la, &mut lb] {
        every_nor(&l.toks, &mut l.every, lang);
    }
    delay_or_daily(&mut la, &mut lb, lang);
    let listed = |l: Line| l.every.into_iter().filter(|f| !f.weak).collect();
    let ends = |l: &Line| l.toks.iter().map(|t| (t.start, t.end)).collect();
    let places = Places { first: ends(&la), second: ends(&lb), beside: None };
    let (broken, answers) = ([la.broken, lb.broken], [la.answer, lb.answer]);
    if no_line(&la, &lb) {
        return Compared { doubts: all_doubts(&la), first: listed(la), second: listed(lb), pairs: Vec::new(), alone: Vec::new(), checks: Vec::new(), alike: 0.0, places, broken, answers };
    }
    let near = share(&la, &lb);
    let short = places.few_words();
    let beside = Beside::new(&la.toks, &lb.toks);
    let (broken_a, broken_b) = (in_pieces(&la, &lb, &|own, other| beside.touch(own, other)), in_pieces(&lb, &la, &|own, other| beside.touch(other, own)));
    in_one(&mut la, broken_a, |or| or == Or::Nothing && !keep);
    in_one(&mut lb, broken_b, |or| or != Or::Nothing || keep);
    with_point(&mut la, &lb, &|own, other| beside.touch(own, other));
    with_point(&mut lb, &la, &|own, other| beside.touch(other, own));
    or_a_thousand(&mut la, &mut lb, &|own, other| beside.touch(own, other));
    if own {
        or_cents(&mut la, &mut lb, &|own, other| beside.touch(own, other));
        or_what_else(&la, &mut lb, &|own, other| beside.touch(own, other));
    }
    with_coin(&mut la, &lb, lang, &|own, other| beside.touch(own, other));
    with_coin(&mut lb, &la, lang, &|own, other| beside.touch(other, own));
    if lang == "ar" || lang.starts_with("ur") {
        on_a_day(&mut la, &lb, &|own, other| beside.touch(own, other));
        on_a_day(&mut lb, &la, &|own, other| beside.touch(other, own));
    }
    let mut out = Compared { first: Vec::new(), second: Vec::new(), doubts: Vec::new(), pairs: Vec::new(), alone: Vec::new(), checks: Vec::new(), alike: near, places, broken, answers };
    {
        let mut a = Side { line: &la, known: vec![false; la.toks.len()] };
        let mut b = Side { line: &lb, known: vec![false; lb.toks.len()] };
        for group in [&COUNT[..], &DAYS[..], &["per"][..]] {
            facts_of_two(&mut a, &mut b, group, &beside, own, &mut out);
        }
        if near >= TOO_DIFFERENT || short {
            nots_of_two(&mut a, &mut b, &beside, lang, &mut out);
            other_words(&a, &b, &beside, lang, &mut out);
        } else {
            nots_by_count(&la, &lb, &mut out);
        }
        out.doubts.retain(|d| !for_one(d, &la, &lb));
        for d in &mut out.doubts {
            if d.place.is_none()
                && let Some(f) = &d.second
            {
                d.place = beside.place_in_a(&span(&lb.toks, f)).and_then(|r| place(&la.toks, &r));
            }
        }
    }
    (out.first, out.second, out.places.beside) = (listed(la), listed(lb), Some(beside));
    out
}

/// 500 روپے ڈیلے is "500 a day", or "500, delayed". When the other ear did not write ڈیلے at the same ones, the two heard two things: a
/// question, and no "a day" of the line is clear before it has its answer.
fn delay_or_daily(la: &mut Line, lb: &mut Line, lang: &str) {
    let is_delay = |f: &Fact| book(lang).is_delay(f);
    let delays = |l: &Line| l.every.iter().filter(|f| f.kind == "per").map(is_delay).collect::<Vec<bool>>();
    if delays(la) == delays(lb) || ![&*la, &*lb].iter().any(|l| delays(l).contains(&true)) {
        return;
    }
    for l in [la, lb] {
        l.every.iter_mut().filter(|f| f.kind == "per" && (is_delay(f) || f.value.as_str() == Some("day"))).for_each(|f| f.odd = true);
        for k in (0..l.every.len()).filter(|k| is_delay(&l.every[*k])).collect::<Vec<usize>>() {
            let per = std::mem::replace(&mut l.every[k].value, "delay".into());
            l.every.iter_mut().filter(|f| f.per.as_deref() == per.as_str()).for_each(|f| f.per = None);
        }
    }
}

/// في اليوم of one ear and في اليوم الخامس of the other: a price a day, or the fifth. The one asks as the other does. Where the other ear has no "on",
/// اليوم 25 مارس, only the price a day asks: today may be the 25th. And اليوم of one ear and في اليوم of the other, 5000 today or 5000 a day: both ask.
/// روز beside پیر کے روز (on Monday) or اگلے روز (the next day): both ears have the word and only one reads "a day" in it, so it asks.
fn on_a_day(own: &mut Line, other: &Line, touch: &dyn Fn(&Range<usize>, &Range<usize>) -> bool) {
    let Line { every, toks, .. } = own;
    let a_day = |g: &Fact| g.kind == "per" && g.value.as_str() == Some("day");
    let is_word = |w: &str| w.ends_with("ليوم") || matches!(w, "روز" | "roz");
    for f in every.iter_mut().filter(|f| matches!(f.kind.as_str(), "per" | "day")) {
        // في اليوم الواحد: the day stands before the "one"
        let Some(at) = span(toks, f).rev().take(2).find(|n| toks[*n].word != "الواحد") else { continue };
        let word = is_word(&toks[at].word);
        // كل يوم of one ear and كل يوم 25 of the other
        if !word && (f.kind != "per" || toks[at].word != "يوم") {
            continue;
        }
        let there = |r: Range<usize>| touch(&(at..at + 1), &r);
        let beside = other.every.iter().any(|g| a_day(g) && there(span(&other.toks, g)));
        let same = || other.toks.iter().enumerate().any(|(k, t)| is_word(&t.word) && there(k..k + 1));
        f.odd |= f.kind == "day" && beside || a_day(f) && word && !beside && same() || other.days.iter().any(|(k, on)| (*on || f.kind == "per") && there(*k..k + 1));
    }
}

/// A number that an ear wrote in two pieces, and what the other ear has there.
struct Broken {
    /// The second piece, in `Line::every`.
    at: usize,
    pieces: Pieces,
    /// The other ear wrote pieces of the same number: what else the two may be. `None`: it wrote the whole number.
    both: Option<Or>,
    /// The other ear's number is not clear by itself, or it is one sound with another number.
    late: bool,
    alike: bool,
}

/// The numbers that an engine wrote in two pieces, "200 and 50 dirhams", "9 to 7,000": the other ear has 250 there, or two pieces as well.
/// Both sides are looked at before one of them is changed.
fn in_pieces(own: &Line, other: &Line, touch: &dyn Fn(&Range<usize>, &Range<usize>) -> bool) -> Vec<Broken> {
    let mut out: Vec<Broken> = Vec::new();
    for at in 1..own.every.len() {
        let (a, b) = (&own.every[at - 1], &own.every[at]);
        let is_free = out.last().is_none_or(|last| last.at + 1 < at);
        let Some(p) = b.pieces.as_ref().filter(|p| is_free && a.start <= p.at.0 && a.end > p.at.0) else { continue };
        let r = span(&own.toks, a).start..span(&own.toks, b).end;
        let near = |g: &&Fact| COUNT.contains(&g.kind.as_str()) && touch(&r, &span(&other.toks, g));
        let there = other.every.iter().filter(near).find_map(|g| {
            let both = match &g.pieces {
                Some(q) if q.value == p.value => (p.alone && q.alone).then_some(Some(or_of_two(p.or, q.or))),
                _ => (g.value.num() == Some(p.value)).then_some(None),
            };
            both.map(|both| (both, g.late, g.alike))
        });
        out.extend(there.map(|(both, late, alike)| Broken { at, pieces: p.clone(), both, late, alike }));
    }
    out
}

/// What two pieces may be when each ear wrote them in its own way, "6 to 7,000" and "60 7,000": the same for both ears, so that always one
/// of them says the whole number and the other one its words.
fn or_of_two(a: Or, b: Or) -> Or {
    if a == b { a } else if a == Or::Said || b == Or::Said { Or::Said } else { Or::Two }
}

/// Makes one fact of the two pieces, on the words of both. When the other ear wrote the number in one, it is this number, and as sure as
/// that ear's. When both wrote
/// pieces, or when the pieces may be a range, one side says the number (`is_whole`) and the other one what stands there, with the value of
/// the second piece: then the two are a doubt, and nobody takes one of them for sure.
fn in_one(own: &mut Line, broken: Vec<Broken>, is_whole: impl Fn(Or) -> bool) {
    let Line { every, chars, .. } = own;
    for Broken { at, pieces: p, both, late, alike } in broken.into_iter().rev() {
        let first = every.remove(at - 1);
        let f = &mut every[at - 1];
        let whole = both.map_or(p.or != Or::Said, &is_whole);
        (f.start, f.with_one, f.range) = (first.start, None, None);
        f.late |= late;
        f.alike |= alike || first.alike; // the "with" stands before the first piece
        f.also.clear();
        f.text = slice(chars, f.start as usize, f.end as usize);
        if f.unit.is_none() && first.kind == "amount" {
            (f.kind, f.unit) = (first.kind, first.unit); // "$9 to 7,000"
        }
        if whole {
            f.value = Value::Num(p.value);
            (f.odd, f.bare) = (f.odd && p.or == Or::Two && !p.cut, false);
        }
        every.iter_mut().filter(|f| f.range.is_some_and(|(uid, _)| uid == first.uid)).for_each(|f| f.range = None);
    }
}

/// "12.500 riyals" is 12,500, and twelve and a half when the other ear heard that they are Omani.
fn with_point(own: &mut Line, other: &Line, touch: &dyn Fn(&Range<usize>, &Range<usize>) -> bool) {
    let Line { every, toks, .. } = own;
    for f in every.iter_mut().filter(|f| matches!(f.kind.as_str(), "amount" | "number") && !f.also.is_empty()) {
        let r = span(toks, f);
        let three = |g: &&Fact| g.kind == "amount" && g.unit.as_ref().is_some_and(|u| lists().three_decimals.contains(u)) && g.also.is_empty();
        let small = other.every.iter().filter(three).find(|g| f.also.iter().any(|(_, v)| *v == g.value) && same(f, g) && touch(&r, &span(&other.toks, g)));
        if let Some(g) = small {
            f.value = g.value.clone();
            f.also.clear();
        }
    }
}

/// "750.000 دينار" is 750,000 in Iraq and 750 in Kuwait, and no ear hears a point. When both wrote so many digits, one side says the first
/// and the other one the second: then the two are a doubt. When one ear wrote 750, it is 750.
fn or_a_thousand(a: &mut Line, b: &mut Line, touch: &dyn Fn(&Range<usize>, &Range<usize>) -> bool) {
    let (toks_a, toks_b) = (&a.toks, &b.toks);
    for f in a.every.iter_mut() {
        let r = span(toks_a, f);
        let there = |g: &&mut Fact| matches!(g.kind.as_str(), "amount" | "number") && (units_fit(f, g) || same_money(f, g)) && touch(&r, &span(toks_b, g));
        let Some(g) = b.every.iter_mut().find(there) else { continue };
        let Some(small) = or_a_thousandth(f).or_else(|| or_a_thousandth(g)) else { continue };
        let is_small = |f: &Fact| f.value.num() == Some(small);
        if is_small(f) || is_small(g) {
            (f.value, g.value) = (Value::Num(small), Value::Num(small));
        } else if f.value == g.value {
            g.value = Value::Num(small);
        } else {
            continue;
        }
        f.also.clear();
        g.also.clear();
    }
}

/// 730 beside 7.30, or beside 7:30. Not 5 beside 5 pm: nobody hears another number there.
fn one_sound(f: &Fact, g: &Fact) -> bool {
    let plain = |f: &Fact| f.value.num().map(|v| if f.kind == "time" { ((v / 60.0).floor() * 100.0 + py_mod(v, 60.0), py_mod(v, 60.0) != 0.0) } else { (v, true) });
    let Some(((x, a), (y, b))) = plain(f).zip(plain(g)) else { return false };
    let is_time = f.kind == "time" || g.kind == "time";
    a && b && if is_time { x == y } else { (x.max(y) - 100.0 * x.min(y)).abs() < 1e-6 }
}

fn is_count(f: &Fact) -> bool {
    matches!(f.kind.as_str(), "amount" | "number" | "percent" | "duration")
}

/// Who heard "seven thirty" and who heard 7.30 have not heard one number, although a page and a translation may write it both ways: for the
/// vote of the ears they are two. Not 945 beside 9:45: there one ear only did not write the hour.
pub fn two_prices(f: &Fact, g: &Fact) -> bool {
    is_count(f) && is_count(g) && f.value != g.value && one_sound(f, g)
}

/// "Seven thirty" is 730, 7.30 or half past seven. When the other ear wrote 7.30 or 7:30, it is no sure 730: the two are a doubt, or wait.
fn or_cents(a: &mut Line, b: &mut Line, touch: &dyn Fn(&Range<usize>, &Range<usize>) -> bool) {
    let (toks_a, toks_b) = (&a.toks, &b.toks);
    for f in a.every.iter_mut() {
        let r = span(toks_a, f);
        let there = |g: &&mut Fact| (is_count(f) || is_count(g)) && f.value != g.value && same(f, g) && touch(&r, &span(toks_b, g)) && one_sound(f, g);
        let Some(g) = b.every.iter_mut().find(there) else { continue };
        if f.kind == "time" || g.kind == "time" {
            (f.odd, g.odd) = (true, true);
        } else {
            f.also.clear();
            g.also.clear();
        }
    }
}

/// صبح تین لاکھ is 300,000, or سوا تین لاکھ, 325,000, and both sound the same. So do 2,004 and ألفين وربع, 2,250. When the two ears have one value, the second one says the other
/// reading: then the two are a doubt, and nobody takes one of them for sure. Never for a vote: who hears صبح تین لاکھ once more has written 300,000.
fn or_what_else(a: &Line, b: &mut Line, touch: &dyn Fn(&Range<usize>, &Range<usize>) -> bool) {
    let Line { every, toks, .. } = b;
    for g in every.iter_mut() {
        let r = span(toks, g);
        let there = |f: &&Fact| f.value == g.value && (units_fit(f, g) || same_money(f, g)) && matches!(f.kind.as_str(), "amount" | "number") && touch(&span(&a.toks, f), &r);
        let Some(more) = a.every.iter().find(there).and_then(|f| f.or_else.or(g.or_else)) else { continue };
        (g.value, g.or_else) = (Value::Num(more), Some(more));
        g.also.clear();
    }
}

/// "500 reels" are riyals when the other ear heard the coin. Beside a price, or from 1,000 on, they may be.
fn with_coin(own: &mut Line, other: &Line, lang: &str, touch: &dyn Fn(&Range<usize>, &Range<usize>) -> bool) {
    let Line { every, toks, chars, .. } = own;
    for f in every.iter_mut().filter(|f| f.kind == "number") {
        let Some(coin) = f.coin.clone() else { continue };
        let r = span(toks, f);
        let mut money = Fact { kind: "amount".into(), unit: Some(coin.unit), end: coin.end, ..f.clone() };
        let heard = other.every.iter().any(|g| g.kind == "amount" && g.coin.is_none() && same(&money, g) && touch(&r, &span(&other.toks, g)));
        if heard || coin.beside_a_price || f.value.num() >= Some(book(lang).late_money_from()) {
            money.late |= !heard;
            money.text = slice(chars, f.start as usize, coin.end as usize);
            *f = money;
        }
    }
}

/// "this one fifty riyals" with the "one" as a part of its number: 150 riyals.
fn joined(l: &Line, f: &Fact, r: &Range<usize>, value: Option<f64>) -> Fact {
    let mut f = f.clone();
    if let Some(v) = value
        && r.start > 0
    {
        (f.value, f.start) = (Value::Num(v), l.toks[r.start - 1].start as i64);
        f.text = slice(&l.chars, l.toks[r.start - 1].start, f.end.max(0) as usize);
        f.also.clear();
    }
    f
}

fn facts_of_two(a: &mut Side, b: &mut Side, group: &[&str], beside: &Beside, own: bool, out: &mut Compared) {
    let (la, lb) = (a.line, b.line);
    let fa: Vec<&Fact> = la.every.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
    let fb: Vec<&Fact> = lb.every.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
    let ra: Vec<Range<usize>> = fa.iter().map(|f| span(&la.toks, f)).collect();
    let rb: Vec<Range<usize>> = fb.iter().map(|f| span(&lb.toks, f)).collect();
    let (pairs, left) = row(&fa, &fb, &|i, j| Some(beside.touch(&ra[i], &rb[j])));
    // "this one fifty", and the other ear has no "one": it may have lost a hundred
    let alone = |l: &Line, r: &Range<usize>| !(r.start.saturating_sub(3)..r.start).any(|n| l.loose[n] == Some(1.0));
    for (i, j) in pairs {
        a.know(ra[i].clone());
        b.know(rb[j].clone());
        let (x, y) = (fa[i].with_one.filter(|_| alone(lb, &rb[j])), fb[j].with_one.filter(|_| alone(la, &ra[i])));
        if x.is_some() || y.is_some() {
            out.doubts.push(Doubt::new(&fa[i].kind, Some(joined(la, fa[i], &ra[i], x)), Some(joined(lb, fb[j], &rb[j], y))));
            continue;
        }
        if own && is_part_in_one(fa[i], fb[j]) {
            out.doubts.push(Doubt::new(&fa[i].kind, Some(fa[i].clone()), Some(fb[j].clone())));
            continue;
        }
        out.pairs.push((fa[i].uid, fb[j].uid));
        if fa[i].bare && fb[j].bare && ra[i].start > 0 && rb[j].start > 0 {
            // "x thousand" and "y thousand", and nobody can read x and y
            let (x, y) = (ra[i].start - 1, rb[j].start - 1);
            if beside.of_a[x] == beside.of_b[y] && !beside.blocks[beside.of_a[x]].same {
                out.checks.push(words_differ(la, lb, x..x + 1, y..y + 1));
            }
        }
    }
    // the same number behind a word that is no fact there ("one thing", "1 thing"), or the very same words
    let same_words = |own: &Range<usize>, block: &dyn Fn(usize) -> usize| own.clone().all(|i| beside.blocks[block(i)].same);
    let mut agreed: Vec<u64> = Vec::new();
    let small = |f: &Fact| f.weak && f.value.num().is_some_and(|v| v < 100.0);
    let free = |spans: &[Range<usize>], facts: &[&Fact], n: usize| !spans.iter().zip(facts).any(|(r, f)| !f.weak && r.contains(&n));
    for (x, y) in left {
        match (x, y) {
            (Some(i), Some(j)) => {
                a.know(ra[i].clone());
                b.know(rb[j].clone());
                out.doubts.push(Doubt::new(&fa[i].kind, Some(fa[i].clone()), Some(fb[j].clone())));
            }
            (Some(i), None) => {
                let (f, r) = (fa[i], &ra[i]);
                let there = f.value.num().and_then(|v| r.clone().flat_map(|n| beside.in_b(n)).find(|m| lb.loose[*m] == Some(v) && free(&rb, &fb, *m)));
                there.into_iter().for_each(|m| b.known[m] = true);
                let said = there.is_some();
                let again = !COUNT.contains(&f.kind.as_str()) && said_twice(&la.toks, r);
                let words = same_words(r, &|n| beside.of_a[n]);
                if said || again || (words && r.clone().all(|n| beside.in_b(n).all(|m| free(&rb, &fb, m)))) {
                    agreed.push(f.uid);
                }
                if small(f) || said || again || words {
                    a.know(r.clone());
                } else if !(f.weak || f.soft || f.maybe) {
                    a.know(r.clone());
                    out.doubts.push(Doubt::new(&f.kind, Some(f.clone()), None));
                }
            }
            (None, Some(j)) => {
                let (f, r) = (fb[j], &rb[j]);
                let there = f.value.num().and_then(|v| r.clone().flat_map(|n| beside.in_a(n)).find(|m| la.loose[*m] == Some(v) && free(&ra, &fa, *m)));
                there.into_iter().for_each(|m| a.known[m] = true);
                let said = there.is_some();
                let again = !COUNT.contains(&f.kind.as_str()) && said_twice(&lb.toks, r);
                let words = same_words(r, &|n| beside.of_b[n]);
                if said || again || (words && r.clone().all(|n| beside.in_a(n).all(|m| free(&ra, &fa, m)))) {
                    agreed.push(f.uid);
                }
                if small(f) || said || again || words {
                    b.know(r.clone());
                } else if !(f.weak || f.soft || f.maybe) {
                    b.know(r.clone());
                    out.doubts.push(Doubt::new(&f.kind, None, Some(f.clone())));
                }
            }
            (None, None) => {}
        }
    }
    out.pairs.extend(agreed.into_iter().map(|uid| (uid, uid)));
}

fn nots_by_count(la: &Line, lb: &Line, out: &mut Compared) {
    let nots = |l: &Line| l.every.iter().filter(|f| f.kind == "not").cloned().collect::<Vec<Fact>>();
    let (mut a, mut b) = (nots(la), nots(lb));
    match a.len().cmp(&b.len()) {
        std::cmp::Ordering::Greater => out.doubts.push(Doubt::new("not", a.pop(), None)),
        std::cmp::Ordering::Less => out.doubts.push(Doubt::new("not", None, b.pop())),
        std::cmp::Ordering::Equal => {}
    }
}

/// Every "not" needs its partner at the same place.
fn nots_of_two(a: &mut Side, b: &mut Side, beside: &Beside, lang: &str, out: &mut Compared) {
    let (la, lb) = (a.line, b.line);
    let fa: Vec<&Fact> = la.every.iter().filter(|f| f.kind == "not").collect();
    let fb: Vec<&Fact> = lb.every.iter().filter(|f| f.kind == "not").collect();
    let ra: Vec<Range<usize>> = fa.iter().map(|f| span(&la.toks, f)).collect();
    let rb: Vec<Range<usize>> = fb.iter().map(|f| span(&lb.toks, f)).collect();
    let mut with_a: Vec<Option<usize>> = vec![None; fa.len()];
    let mut with_b: Vec<Option<usize>> = vec![None; fb.len()];
    for i in 0..fa.len() {
        if let Some(j) = (0..fb.len()).find(|j| with_b[*j].is_none() && beside.touch(&ra[i], &rb[*j])) {
            (with_a[i], with_b[j]) = (Some(j), Some(i));
        }
    }
    // "not ninety, seventy" and "ninety, not seventy": the same words beside each other, and the "not" stands on the other
    // side of a number
    let facts: Vec<(&Fact, &Fact)> = out.pairs.iter().filter_map(|(x, y)| Some((la.every.iter().find(|f| f.uid == *x)?, lb.every.iter().find(|f| f.uid == *y)?))).collect();
    for i in 0..fa.len() {
        if let Some(j) = with_a[i]
            && facts.iter().any(|(x, y)| (fa[i].start < x.start) != (fb[j].start < y.start))
        {
            out.doubts.push(Doubt::new("not", Some(fa[i].clone()), None));
            out.doubts.push(Doubt::new("not", None, Some(fb[j].clone())));
        }
    }
    out.pairs.extend(with_a.iter().enumerate().filter_map(|(i, j)| Some((fa[i].uid, fb[(*j)?].uid))));
    // "no, no, we can't" and "no, we can't" say the same, and so do لا ما نقدر and ما نقدر
    let idle = |f: &Fact, r: &Range<usize>, toks: &[Token], spans: &[Range<usize>], with: &[Option<usize>], block: &dyn Fn(usize) -> usize| {
        let beside_one = spans.iter().zip(with).any(|(s, w)| w.is_some() && (s.start == r.end || s.end == r.start));
        (f.reply && beside_one) || r.clone().all(|n| beside.blocks[block(n)].same) || {
            let whole = beside.blocks[block(r.start)].same;
            !whole && said_twice(toks, &twice_range(beside, r, block, toks.len()))
        }
    };
    for (i, f) in fa.iter().enumerate() {
        if with_a[i].is_none() {
            if is_changed_by_a_letter(&lb.toks, beside.in_b(ra[i].start).start) || !idle(f, &ra[i], &la.toks, &ra, &with_a, &|n| beside.of_a[n]) {
                out.doubts.push(Doubt::new("not", Some((*f).clone()), None));
            } else if f.reply {
                let there = ra[i].clone().all(|n| beside.blocks[beside.of_a[n]].same);
                if there { out.pairs.push((f.uid, f.uid)) } else { out.alone.push(f.uid) }
            } else {
                let around = beside.around(beside.of_a[ra[i].start], ra[i].start, beside.in_b(ra[i].start).start);
                out.checks.extend(around.map(|(x, y)| words_differ(la, lb, x, y)));
            }
        }
        a.know(ra[i].clone());
    }
    for (j, f) in fb.iter().enumerate() {
        if with_b[j].is_none() {
            if is_changed_by_a_letter(&la.toks, beside.in_a(rb[j].start).start) || !idle(f, &rb[j], &lb.toks, &rb, &with_b, &|n| beside.of_b[n]) {
                out.doubts.push(Doubt::new("not", None, Some((*f).clone())));
            } else if f.reply {
                let there = rb[j].clone().all(|n| beside.blocks[beside.of_b[n]].same);
                if there { out.pairs.push((f.uid, f.uid)) } else { out.alone.push(f.uid) }
            } else {
                let around = beside.around(beside.of_b[rb[j].start], beside.in_a(rb[j].start).start, rb[j].start);
                out.checks.extend(around.map(|(x, y)| words_differ(la, lb, x, y)));
            }
        }
        b.know(rb[j].clone());
    }
    // available / unavailable, ندفع / ماندفع
    let opposite = |x: &str, y: &str| {
        let list = book(lang);
        let long = y.chars().count() > 3 || (lang != "en" && y.chars().count() > 2);
        x.strip_suffix(y).is_some_and(|front| long && (list.not_prefix.iter().any(|p| p == front) || (!front.is_empty() && list.not_listed.contains(x))))
    };
    for block in beside.blocks.iter().filter(|k| !k.same) {
        for i in block.a.clone() {
            for j in block.b.clone() {
                if a.known[i] || b.known[j] {
                    continue;
                }
                let (x, y) = (&la.toks[i], &lb.toks[j]);
                let not = |t: &Token| {
                    let mut f = Fact::new("not", "not", None);
                    (f.text, f.start, f.end) = (t.text.clone(), t.start as i64, t.end as i64);
                    Some(f)
                };
                let found = if opposite(&x.word, &y.word) {
                    Doubt::new("not", not(x), None)
                } else if opposite(&y.word, &x.word) {
                    Doubt::new("not", None, not(y))
                } else {
                    continue;
                };
                out.doubts.push(found);
                a.known[i] = true;
                b.known[j] = true;
            }
        }
    }
    // لا may be the answer, ما never is: one more listen
    let reply = |t: &Token| book(lang).reply_no.contains(&t.word);
    for (i, j) in with_a.iter().enumerate().filter_map(|(i, j)| Some((i, (*j)?))) {
        let (x, y) = (&la.toks[ra[i].start], &lb.toks[rb[j].start]);
        if x.word != y.word && reply(x) != reply(y) {
            out.checks.push(words_differ(la, lb, ra[i].clone(), rb[j].clone()));
        }
    }
}

/// The whole run of words that only one ear has around a word.
fn twice_range(beside: &Beside, r: &Range<usize>, block: &dyn Fn(usize) -> usize, len: usize) -> Range<usize> {
    let k = block(r.start);
    let from = (0..=r.start).rev().take_while(|n| block(*n) == k).last().unwrap_or(r.start);
    let to = (r.start..len).take_while(|n| block(*n) == k).last().map_or(r.end, |n| n + 1);
    let one_sided = beside.blocks[k].a.is_empty() || beside.blocks[k].b.is_empty();
    if one_sided { from..to } else { r.start..r.start }
}

/// Two different runs of words as a doubt about ordinary words.
fn words_differ(la: &Line, lb: &Line, a: Range<usize>, b: Range<usize>) -> Doubt {
    let fact = |l: &Line, r: &Range<usize>| {
        let words: Vec<&str> = l.toks[r.clone()].iter().map(|t| t.word.as_str()).collect();
        let mut f = Fact::new("word", words.join(" "), None);
        let (start, end) = place(&l.toks, r)?;
        (f.text, f.start, f.end) = (slice(&l.chars, start as usize, end as usize), start, end);
        Some(f)
    };
    Doubt::new("word", fact(la, &a), fact(lb, &b))
}

/// The words that differ and that no fact explains.
fn other_words(a: &Side, b: &Side, beside: &Beside, lang: &str, out: &mut Compared) {
    let (la, lb) = (a.line, b.line);
    // "less than" and "more than", لیں گے and دیں گے; in کر لیں and کر دیں the verb is a small one
    let small = |l: &Line, i: usize| i > 0 && book(lang).opposites_not_after.contains(&l.toks[i - 1].word);
    // "first" is a weak number too
    let loose = |s: &Side, i: usize| !s.known[i] || s.line.every.iter().any(|f| f.weak && span(&s.line.toks, f).contains(&i));
    let turned = |i: usize, j: usize| loose(a, i) && loose(b, j) && book(lang).opposite(&la.toks[i].word, &lb.toks[j].word) && !(small(la, i) && small(lb, j));
    for block in beside.blocks.iter().filter(|k| !k.same) {
        let marked = |s: &Side, r: &Range<usize>| r.clone().filter(|i| !s.known[*i] && s.line.marks[*i] != Mark::None).collect::<Vec<usize>>();
        let (ma, mb) = (marked(a, &block.a), marked(b, &block.b));
        let turns = block.a.clone().any(|i| block.b.clone().any(|j| turned(i, j)));
        if ma.is_empty() && mb.is_empty() && !turns {
            continue;
        }
        let number = |l: &Line, list: &[usize]| list.iter().any(|i| matches!(l.marks[*i], Mark::Digits | Mark::Number));
        if number(la, &ma) && number(lb, &mb) {
            // INV4721 and INV4271, "half" and "a quarter"
            let glued = |l: &Line, list: &[usize]| -> Option<Fact> {
                let list: Vec<usize> = list.iter().copied().filter(|i| matches!(l.marks[*i], Mark::Digits | Mark::Number)).collect();
                let (mut from, mut to) = (*list.first()?, *list.last()? + 1);
                while from > 0 && l.toks[from].gap.is_empty() {
                    from -= 1;
                }
                while to < l.toks.len() && l.toks[to].gap.is_empty() {
                    to += 1;
                }
                let (start, end) = place(&l.toks, &(from..to))?;
                let text = slice(&l.chars, start as usize, end as usize);
                let digits = list.iter().any(|i| l.marks[*i] == Mark::Digits);
                let mut f = Fact::new(if digits { "code" } else { "number" }, text.as_str(), None);
                (f.text, f.start, f.end) = (text, start, end);
                Some(f)
            };
            let (x, y) = (glued(la, &ma), glued(lb, &mb));
            let kind = x.as_ref().map_or("code", |f| f.kind.as_str()).to_string();
            out.doubts.push(Doubt::new(&kind, x, y));
            continue;
        }
        // a side without words takes its neighbour, so both have something to hear again
        let (mut ra, mut rb) = (block.a.clone(), block.b.clone());
        if ra.is_empty() || rb.is_empty() {
            if ra.start > 0 && rb.start > 0 {
                (ra.start, rb.start) = (ra.start - 1, rb.start - 1);
            } else if ra.end < la.toks.len() && rb.end < lb.toks.len() {
                (ra.end, rb.end) = (ra.end + 1, rb.end + 1);
            } else {
                continue;
            }
        }
        let d = words_differ(la, lb, ra.clone(), rb);
        let spelled = d.first.as_ref().zip(d.second.as_ref()).is_some_and(|(x, y)| nearly(&x.value.py_str(), &y.value.py_str()));
        let numbers = number(la, &ma) || number(lb, &mb);
        if numbers || !spelled || turns {
            out.checks.push(d); // "inclusive" and "exclusive" are nearly the same letters
        }
    }
    out.checks.sort_by_key(|d| d.place);
}

/// The same word with another ending or spelling.
pub fn nearly(x: &str, y: &str) -> bool {
    let (x, y): (Vec<char>, Vec<char>) = (x.chars().collect(), y.chars().collect());
    SequenceMatcher::new(&x, &y).ratio() >= 0.8
}

// ---------------------------------------------------------------- a translation

/// The facts of a line that its translation does not say.
pub fn translation(first: &str, second: &str, lang: &str, to: &str) -> Vec<Doubt> {
    let (mut a, mut b) = (line(first, lang), line(second, to));
    if no_line(&a, &b) {
        return all_doubts(&a);
    }
    let is_total = [(&a, &b, to), (&b, &a, lang)].map(|(own, other, lang)| own.every.iter().any(|f| f.or_total) && total_in(other, lang).is_some());
    for ((l, text, lang), is_total) in [(&mut a, first, lang), (&mut b, second, to)].into_iter().zip(is_total) {
        // کل is already decided by the verb when it can be; when it cannot, no translation may choose
        for f in l.every.iter_mut().filter(|f| f.kind == "day" && f.value == Value::from("kal")) {
            if let Some(d) = which_day(text, Some(lang)) {
                f.value = Value::from(d);
            }
            f.two_meanings.clear();
            f.soft |= f.or_total && is_total;
        }
    }
    prayer_said(&mut a, &mut b, to);
    prayer_said(&mut b, &mut a, lang);
    let hours: HashSet<u64> = plain_hours(&a, lang).into_iter().chain(plain_hours(&b, to)).collect();
    let mut out = Vec::new();
    for group in [&COUNT[..], &DAYS[..], &["per"][..]] {
        let fa: Vec<&Fact> = a.every.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
        let fb: Vec<&Fact> = b.every.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
        out.extend(Anywhere::new(&fa, &fb, dual_noun(&a, lang) || dual_noun(&b, to)).compare(&hours));
    }
    out.retain(|d| !for_one(d, &a, &b));
    month_by_number(&mut out, (&a, lang), (&b, to));
    out.extend(codes_in_translation(&a, &b));
    let (x, y) = (Limits::of(&a, lang), Limits::of(&b, to));
    let not = not_in_translation(&x, &y);
    let turned = limit_turned(&x, &y, not.as_ref());
    out.extend(not.into_iter().chain(turned));
    out.extend(turned_round((&a, lang), (&b, to)));
    out
}

/// "in total", "altogether", "in all", بالمجموع.
fn total_in(l: &Line, lang: &str) -> Option<(usize, usize)> {
    let said = &book(lang).total_said;
    let one = |t: &&[Token]| said.contains(&t[0].word);
    let two = |t: &&[Token]| said.contains(&format!("{} {}", t[0].word, t[1].word));
    l.toks.chunks(1).find(one).or_else(|| l.toks.windows(2).find(two)).map(|t| (t[0].start, t[t.len() - 1].end))
}

/// Where a text says "in total", in characters.
pub fn says_total(text: &str, lang: &str) -> Option<(usize, usize)> {
    total_in(&line(text, lang), lang)
}

/// "Not more than 5,000" that the translation makes "more than 5,000": the words of the limit in the first text, with their "not",
/// and those in the second. [`translation`] says of it only that a "not" is lost, for whoever looks at every "not" himself.
pub fn limit_without_its_not(first: &str, second: &str, lang: &str, to: &str) -> Option<(Fact, Fact)> {
    let (a, b) = (line(first, lang), line(second, to));
    if no_line(&a, &b) {
        return None;
    }
    let (x, y) = (Limits::of(&a, lang), Limits::of(&b, to));
    let not = not_in_translation(&x, &y)?;
    let (one, two) = turned_pair(&x, &y)?;
    if !is_not_of(&not, one, two) {
        return None;
    }
    Some((x.with_not(one)?, y.with_not(two)?))
}

/// بعد الظهر is "in the afternoon" and "after noon" as well: then neither the prayer nor the noon needs a partner.
fn prayer_said(a: &mut Line, b: &mut Line, to: &str) {
    if b.every.iter().any(|f| f.kind == "prayer") {
        return;
    }
    for f in a.every.iter_mut().filter(|f| f.kind == "prayer") {
        let name = f.value.py_str();
        if book(to).prayer_said.get(&name).is_some_and(|words| b.toks.iter().any(|t| words.contains(&t.word))) {
            f.soft = true;
            let noon = |f: &&mut Fact| name == "dhuhr" && f.kind == "time" && f.value.num() == Some(720.0) && f.unit.as_deref() == Some("pm");
            b.every.iter_mut().filter(noon).for_each(|f| f.soft = true);
        }
    }
}

/// How far a "not" reaches to its limit, in words: in front of it, and behind it in Urdu.
const NOT_REACHES: [usize; 2] = [8, 5];

/// A limit in a text: "at least", "more than" (side 0), "at most", "less than" (side 1).
struct Limit {
    at: Range<usize>,
    side: usize,
    /// The "not" that makes it the other side: "not more than", "will not take longer than", سے زیادہ نہیں.
    not: Option<u64>,
}

impl Limit {
    fn means(&self) -> usize {
        self.side ^ usize::from(self.not.is_some())
    }
}

/// The limits of a text, in its order.
struct Limits<'l> {
    l: &'l Line,
    lang: &'l str,
    all: Vec<Limit>,
}

impl<'l> Limits<'l> {
    fn of(l: &'l Line, lang: &'l str) -> Self {
        let words = &book(lang).limits;
        let facts: Vec<(&Fact, Range<usize>)> = l.every.iter().map(|f| (f, span(&l.toks, f))).collect();
        let (mut all, mut i) = (Vec::new(), 0);
        while i < l.toks.len() {
            let mut hit = (words.neither.at(&l.toks, i, false).map_or(0, |(_, n)| n), None);
            for g in &words.groups {
                if let Some((_, n)) = g.words.at(&l.toks, i, true).filter(|(_, n)| *n > hit.0) {
                    hit = (n, Some(g));
                }
            }
            let at = i..i + hit.0.max(1);
            i = at.end;
            let Some(g) = hit.1 else { continue };
            let count = |f: &Fact| matches!(f.kind.as_str(), "amount" | "percent" | "number" | "duration");
            let beside = |r: &Range<usize>| r.start == at.end || (lang.starts_with("ur") && r.end == at.start);
            let inside = facts.iter().any(|(f, r)| f.kind != "not" && r.contains(&at.start)); // "before" a prayer
            if !inside && (!g.number || facts.iter().any(|(f, r)| count(f) && beside(r))) {
                all.push(Limit { side: g.side, not: if g.turns { not_of(l, lang, &facts, &at) } else { None }, at });
            }
        }
        Limits { l, lang, all }
    }

    fn count(&self, side: usize) -> usize {
        self.all.iter().filter(|x| x.means() == side).count()
    }

    /// Whether this text says what a "not more than" of the other one means: by its own limits, or by a word such as تک
    /// beside a number when it has fewer of them.
    fn says(&self, side: usize, other: &Limits) -> bool {
        let words = &book(self.lang).limits.says[side];
        let facts: Vec<Range<usize>> = self.l.every.iter().filter(|f| f.kind != "not").map(|f| span(&self.l.toks, f)).collect();
        let word = |i: usize| words.at(&self.l.toks, i, false).is_some_and(|(_, n)| facts.iter().any(|r| r.start == i + n || r.end == i));
        self.count(side) >= other.count(side) || (self.all.len() < other.all.len() && (0..self.l.toks.len()).any(word))
    }

    fn is_of_a_limit(&self, not: &Fact) -> bool {
        self.all.iter().any(|x| x.not == Some(not.uid))
    }

    /// A no that answers. The نہیں of سے زیادہ نہیں only looks like one, where it ends the sentence.
    fn is_reply(&self, not: &Fact) -> bool {
        not.reply && !self.is_of_a_limit(not)
    }

    /// The "nots" of the sentence, a polite one only when it makes a limit: "not more than".
    fn nots(&self) -> usize {
        self.l.every.iter().filter(|f| f.kind == "not" && !self.is_reply(f) && (!f.soft || self.is_of_a_limit(f))).count()
    }

    /// Every "not" of the sentence stands before a limit or belongs to one: "I don't think it will take more than". In "more
    /// than 5,000, not 4,000" it belongs to something else.
    fn nots_in_front(&self) -> bool {
        let last = self.all.iter().map(|x| x.at.start).max().unwrap_or(0);
        self.l.every.iter().filter(|f| f.kind == "not" && !f.reply && !f.soft && !self.is_of_a_limit(f)).all(|f| span(&self.l.toks, f).start < last)
    }

    fn fact(&self, limit: &Limit) -> Option<Fact> {
        said(self.l, &limit.at)
    }

    /// The words of a limit from its "not" on, or as far as it in Urdu.
    fn with_not(&self, limit: &Limit) -> Option<Fact> {
        let not = self.l.every.iter().find(|f| limit.not == Some(f.uid)).map_or(limit.at.clone(), |f| span(&self.l.toks, f));
        said(self.l, &(not.start.min(limit.at.start)..not.end.max(limit.at.end)))
    }
}

/// The "not" in the same part of the sentence: in front of the limit, in Urdu mostly behind it. One that may be no "not" at
/// all in the other language counts only right beside it.
fn not_of(l: &Line, lang: &str, facts: &[(&Fact, Range<usize>)], limit: &Range<usize>) -> Option<u64> {
    let clause = &book(lang).limits.clause;
    let mark = |t: &Token| t.gap.chars().any(|c| matches!(c, ',' | '،' | '.' | '!' | '?' | '؟' | ';' | '؛' | ':' | '۔' | '—' | '–'));
    let far = |(f, r): &(&Fact, Range<usize>)| -> Option<usize> {
        let (between, most) = match () {
            _ if limit.contains(&r.start) => return Some(0), // مايزيد عن
            _ if r.end <= limit.start => (r.end..limit.start, NOT_REACHES[0]),
            _ if r.start >= limit.end && lang.starts_with("ur") => (limit.end..r.start, NOT_REACHES[1]),
            _ => return None,
        };
        let free = !l.toks[between.start..=between.end].iter().any(mark) && !l.toks[between.clone()].iter().any(|t| clause.contains(&t.word));
        (free && between.len() <= most && (between.is_empty() || !f.soft)).then_some(between.len())
    };
    // a نہیں right behind the limit belongs to it, also where it ends the sentence
    let is_not = |(f, r): &&(&Fact, Range<usize>)| f.kind == "not" && (!f.reply || (lang.starts_with("ur") && r.start == limit.end));
    facts.iter().filter(is_not).filter_map(|x| far(x).map(|n| (n, x.0.uid))).min_by_key(|(n, _)| *n).map(|(_, uid)| uid)
}

/// "At least 5,000" that became "at most", or "will not be more than" that became "will not be less than": the numbers are
/// right and the limit is turned round. `not`: the "not" that is already a doubt.
fn limit_turned(a: &Limits, b: &Limits, not: Option<&Doubt>) -> Option<Doubt> {
    let (x, y) = turned_pair(a, b)?;
    if not.is_some_and(|not| is_not_of(not, x, y)) {
        return None;
    }
    Some(Doubt::new("word", a.fact(x), b.fact(y)))
}

/// Whether the "not" that one text lost is that of one of these limits.
fn is_not_of(lost: &Doubt, x: &Limit, y: &Limit) -> bool {
    let uid = lost.first.as_ref().or(lost.second.as_ref()).map(|f| f.uid);
    uid.is_some() && (x.not == uid || y.not == uid)
}

/// The first limit of `a` that stands on the other side in `b`.
fn turned_pair<'x>(a: &'x Limits, b: &'x Limits) -> Option<(&'x Limit, &'x Limit)> {
    let one_side = |l: &Limits| (!l.all.is_empty()).then(|| l.count(0).min(l.count(1))) == Some(0);
    let turned = match a.all.len() == b.all.len() {
        true => a.count(0) != b.count(0),
        false => one_side(a) && one_side(b) && (a.count(0) == 0) != (b.count(0) == 0),
    };
    // "I don't think it will take more than" and مجھے نہیں لگتا کہ: the same "nots" and the same words
    let written = |l: &Limits| l.all.iter().filter(|x| x.side == 0).count();
    if !turned || (a.all.len() == b.all.len() && written(a) == written(b) && a.nots() == b.nots() && a.nots_in_front() && b.nots_in_front()) {
        return None;
    }
    let more = usize::from(a.count(0) <= b.count(0)); // the side that the first text has more of
    a.all.iter().zip(&b.all).find(|(x, y)| x.means() == more && y.means() != more)
}

/// Words of a line as a fact, for a doubt.
fn said(l: &Line, r: &Range<usize>) -> Option<Fact> {
    let words: Vec<&str> = l.toks[r.clone()].iter().map(|t| t.word.as_str()).collect();
    let mut f = Fact::new("word", words.join(" "), None);
    (f.start, f.end) = place(&l.toks, r)?;
    f.text = slice(&l.chars, f.start as usize, f.end as usize);
    Some(f)
}

/// "Before Friday" that became "after": the days are right and the meaning is turned round. Only when each text has nothing
/// but its own side. "Before" a prayer is a part of that fact.
fn turned_round(a: (&Line, &str), b: (&Line, &str)) -> Option<Doubt> {
    let side = |(l, lang): (&Line, &str), p: &Phrases| {
        let free = |r: &Range<usize>| {
            let not = r.start > 0 && book(lang).not.contains(&l.toks[r.start - 1].word);
            !not && !l.every.iter().any(|f| f.kind != "not" && span(&l.toks, f).contains(&r.start))
        };
        (0..l.toks.len()).filter_map(|i| p.at(&l.toks, i, false).map(|(_, n)| i..i + n)).find(free)
    };
    let pairs = book(a.1).turned.iter().zip(&book(b.1).turned);
    pairs.flat_map(|(x, y)| [(&x[0], &x[1], &y[0], &y[1]), (&x[1], &x[0], &y[1], &y[0])]).find_map(|(own, other, theirs, turned)| {
        let (here, there) = (side(a, own)?, side(b, turned)?);
        let both = side(a, other).is_some() || side(b, theirs).is_some();
        (!both).then(|| Doubt::new("word", said(a.0, &here), said(b.0, &there)))
    })
}

/// شهر 3 is March, and so is "month 3" in its translation: the month and the number behind the word "month" are no doubt.
fn month_by_number(out: &mut Vec<Doubt>, a: (&Line, &str), b: (&Line, &str)) {
    let said = |(l, lang): (&Line, &str)| -> Vec<(u64, String)> {
        let behind = |f: &&Fact| f.kind == "number" && span(&l.toks, f).start.checked_sub(1).is_some_and(|p| book(lang).month_said.contains(&l.toks[p].word));
        l.every.iter().filter(behind).map(|f| (f.uid, f.value.py_str())).collect()
    };
    for (uid, number) in said(b).into_iter().chain(said(a)) {
        let month = |f: &Option<Fact>| f.as_ref().is_some_and(|f| f.kind == "month" && f.value.py_str() == number);
        let Some(at) = out.iter().position(|d| (month(&d.first) && d.second.is_none()) || (d.first.is_none() && month(&d.second))) else { continue };
        out.remove(at);
        out.retain(|d| !d.first.iter().chain(&d.second).any(|f| f.uid == uid));
    }
}

/// "50,000 for a month" is 50,000 a month: a "per" that the other text says as one month, one day.
fn for_one(d: &Doubt, a: &Line, b: &Line) -> bool {
    let (per, other) = match (&d.first, &d.second) {
        (Some(per), None) if per.kind == "per" => (per, b),
        (None, Some(per)) if per.kind == "per" => (per, a),
        _ => return false,
    };
    other.every.iter().any(|f| f.kind == "duration" && f.value.num() == Some(1.0) && f.unit.as_deref() == per.value.as_str())
}

/// The numbers that can be an hour, by what stands beside them: "at 3", "from three", "3 or 4", "is 3 okay?", تین سے, or nothing
/// more behind them. "3 chairs" are none. By `uid`.
fn plain_hours(l: &Line, lang: &str) -> Vec<u64> {
    let [before, after] = &book(lang).clock_plain;
    let hour = |f: &&Fact| f.kind == "number" && f.unit.is_none() && f.value.num().is_some_and(|v| (1.0..=12.0).contains(&v));
    let beside = |f: &&Fact| {
        let r = span(&l.toks, f);
        let next = l.toks.get(r.end).filter(|t| !t.gap.contains(['.', ',', ';', ':', '!', '?', '،', '؛', '؟', '۔']));
        next.is_none_or(|t| after.contains(&t.word)) || r.start.checked_sub(1).is_some_and(|p| before.contains(&l.toks[p].word))
    };
    l.every.iter().filter(hour).filter(beside).map(|f| f.uid).collect()
}

/// Arabic says "two devices" in one word, جهازين: then a two without a partner is no doubt.
fn dual_noun(l: &Line, lang: &str) -> bool {
    let two = |i: usize| {
        let w = &l.toks[i].word;
        !l.toks[i].latin && w.chars().count() >= 5 && (w.ends_with("ين") || w.ends_with("ان")) && l.loose[i].is_none()
    };
    lang == "ar" && (0..l.toks.len()).any(two)
}

/// The facts of one group in a line and its translation, matched wherever they stand: Urdu puts the days before the price
/// where English puts them behind it. Facts of one kind and unit keep their order: "500 now and 300 later" is not "300 now
/// and 500 later". A plain hour is the full hour: الساعة ثلاثة is "at three" and not "half past three".
struct Anywhere<'f> {
    a: &'f [&'f Fact],
    b: &'f [&'f Fact],
    /// (place in `a`, place in `b`)
    pairs: Vec<(usize, usize)>,
    /// One of the texts has a word such as جهازين.
    dual: bool,
}

/// The same kind and unit.
fn kin(x: &Fact, y: &Fact) -> bool {
    x.kind == y.kind && same_money(x, y)
}

impl<'f> Anywhere<'f> {
    fn new(a: &'f [&'f Fact], b: &'f [&'f Fact], dual: bool) -> Self {
        Anywhere { a, b, pairs: Vec::new(), dual }
    }

    fn free_a(&self, i: usize) -> bool {
        self.pairs.iter().all(|p| p.0 != i)
    }

    fn free_b(&self, j: usize) -> bool {
        self.pairs.iter().all(|p| p.1 != j)
    }

    /// The longest row of equal facts of each kind and unit.
    fn in_order(&mut self, wanted: &dyn Fn(&Fact) -> bool) {
        let mut seen: HashSet<usize> = HashSet::new();
        for i in 0..self.a.len() {
            if seen.contains(&i) || !wanted(self.a[i]) {
                continue;
            }
            let mine: Vec<usize> = (i..self.a.len()).filter(|k| !seen.contains(k) && kin(self.a[i], self.a[*k])).collect();
            seen.extend(&mine);
            let mine: Vec<usize> = mine.into_iter().filter(|k| self.free_a(*k)).collect();
            let theirs: Vec<usize> = (0..self.b.len()).filter(|k| self.free_b(*k) && kin(self.a[i], self.b[*k])).collect();
            let (x, y): (Vec<&Fact>, Vec<&Fact>) = (mine.iter().map(|k| self.a[*k]).collect(), theirs.iter().map(|k| self.b[*k]).collect());
            self.pairs.extend(row(&x, &y, &|_, _| None).0.into_iter().map(|(p, q)| (mine[p], theirs[q])));
        }
    }

    /// Two of the same kind and unit never change places.
    fn swaps(&self, i: usize, j: usize) -> bool {
        self.pairs.iter().any(|&(k, l)| (i < k) != (j < l) && (kin(self.a[i], self.a[k]) || kin(self.b[j], self.b[l])))
    }

    fn where_fits(&mut self, mut fits: impl FnMut(&Fact, &Fact) -> bool) {
        for i in 0..self.a.len() {
            for j in 0..self.b.len() {
                if self.free_a(i) && self.free_b(j) && !self.swaps(i, j) && fits(self.a[i], self.b[j]) {
                    self.pairs.push((i, j));
                }
            }
        }
    }

    fn compare(mut self, hours: &HashSet<u64>) -> Vec<Doubt> {
        // the hours first, so that "at three" is not taken for the three chairs
        self.in_order(&|f| f.kind == "time");
        let hour = |time: &Fact, number: &Fact| {
            let same_hour = |t: f64, n: f64| py_mod(t, 720.0) == py_mod(n * 60.0, 720.0);
            time.kind == "time" && hours.contains(&number.uid) && time.value.num().zip(number.value.num()).is_some_and(|(t, n)| same_hour(t, n))
        };
        self.where_fits(|x, y| hour(x, y) || hour(y, x));
        self.in_order(&|f| f.kind != "time");
        // "the 15th" for "15 January". "15,000 rupees" for "15,000" only when one text has a number more and the other an
        // amount more: "12 people for three days" is not "3 people for 12 days"
        let mut more: HashMap<String, i32> = HashMap::new();
        let add = |more: &mut HashMap<String, i32>, f: &Fact, n: i32| *more.entry(f.kind.clone()).or_default() += n;
        self.a.iter().for_each(|f| add(&mut more, f, 1));
        self.b.iter().for_each(|f| add(&mut more, f, -1));
        for (x, y) in self.pairs.iter().map(|p| (self.a[p.0], self.b[p.1])).filter(|(x, y)| x.kind != y.kind) {
            add(&mut more, x, -1); // an hour has taken its number
            add(&mut more, y, 1);
        }
        self.where_fits(|x, y| {
            let count = |f: &Fact| more.get(&f.kind).copied().unwrap_or(0);
            let other = x.kind != y.kind;
            if !same(x, y) || (other && (count(x) < 1 || count(y) > -1)) {
                return false;
            }
            if other {
                add(&mut more, x, -1);
                add(&mut more, y, 1);
            }
            true
        });
        self.left()
    }

    /// The facts without a partner, each beside the one that most likely took its place: the same kind and unit between the
    /// same two neighbours, then the same kind, then a plain number. A weak or soft fact alone is no doubt.
    fn left(&self) -> Vec<Doubt> {
        let (a, b) = (self.a, self.b);
        let mut x: Vec<usize> = (0..a.len()).filter(|i| self.free_a(*i)).collect();
        let mut y: Vec<usize> = (0..b.len()).filter(|j| self.free_b(*j)).collect();
        // how many matched ones of its kind and unit stand before it
        let before_a = |i: usize| self.pairs.iter().filter(|p| p.0 < i && kin(a[p.0], a[i])).count();
        let before_b = |j: usize| self.pairs.iter().filter(|p| p.1 < j && kin(b[p.1], b[j])).count();
        // "one" is an ordinary word in every language; "nine", a date like 5/3 and "in March" are not
        let counts = |f: &Fact| !f.weak || f.value.num().map_or(f.kind != "number", |v| v >= 2.0);
        let count = |f: &Fact| COUNT.contains(&f.kind.as_str());
        let took: [&dyn Fn(usize, usize) -> bool; 3] = [
            &|i, j| kin(a[i], b[j]) && before_a(i) == before_b(j),
            &|i, j| a[i].kind == b[j].kind && !kin(a[i], b[j]),
            &|i, j| a[i].kind != b[j].kind && !a[i].weak && !b[j].weak && (!count(a[i]) || a[i].kind == "number" || b[j].kind == "number"),
        ];
        let mut out: Vec<(usize, Doubt)> = Vec::new();
        for took in took {
            x.retain(|&i| {
                let Some(at) = y.iter().position(|&j| counts(a[i]) && counts(b[j]) && took(i, j)) else { return true };
                out.push((i, Doubt::new(&a[i].kind, Some(a[i].clone()), Some(b[y.remove(at)].clone()))));
                false
            });
        }
        let alone = |f: &Fact| !f.weak && !f.soft && !(self.dual && f.kind == "number" && f.value.num() == Some(2.0));
        out.extend(x.into_iter().filter(|i| alone(a[*i])).map(|i| (i, Doubt::new(&a[i].kind, Some(a[i].clone()), None))));
        out.sort_by_key(|d| d.0);
        let second = y.into_iter().filter(|j| alone(b[*j])).map(|j| Doubt::new(&b[j].kind, None, Some(b[j].clone())));
        out.into_iter().map(|d| d.1).chain(second).collect()
    }
}

/// A15 and A50, INV-4721 and INV-4271: letters and digits written as one. Only when both texts have such codes: Q1 may
/// become "the first quarter".
fn codes_in_translation(a: &Line, b: &Line) -> Option<Doubt> {
    let codes = |l: &Line| -> Vec<Fact> {
        let (mut out, mut i): (Vec<Fact>, usize) = (Vec::new(), 0);
        while i < l.toks.len() {
            let mut to = i + 1;
            while to < l.toks.len() && matches!(l.toks[to].gap.as_str(), "" | "-" | "/") {
                to += 1;
            }
            let part = &l.toks[i..to];
            let digits = |t: &Token| t.word.starts_with(|c: char| c.is_ascii_digit());
            let known = l.every.iter().any(|f| f.kind != "not" && f.start < part[part.len() - 1].end as i64 && f.end > part[0].start as i64);
            if part.iter().any(digits) && part.iter().any(|t| t.latin && !digits(t)) && !known {
                let (start, end) = (part[0].start, part[part.len() - 1].end);
                let mut f = Fact::new("code", part.iter().map(|t| t.word.as_str()).collect::<String>(), None);
                (f.text, f.start, f.end) = (slice(&l.chars, start, end), start as i64, end as i64);
                out.push(f);
            }
            i = to;
        }
        out
    };
    let (ca, cb) = (codes(a), codes(b));
    let lost = |own: &[Fact], other: &[Fact]| own.iter().find(|f| !other.iter().any(|o| o.value == f.value)).cloned();
    let (x, y) = (lost(&ca, &cb)?, lost(&cb, &ca)?);
    Some(Doubt::new("code", Some(x), Some(y)))
}

/// The "nots" of a line, for its translation.
struct Nots {
    /// The "not" of the sentence.
    sure: Option<Fact>,
    /// A "no" that answers.
    reply: Option<Fact>,
    /// The line is only this answer: it may become "I don't think so".
    only_reply: bool,
    /// May be a "not" in the other language, or nothing.
    maybe: Option<Fact>,
    include: bool,
    but: bool,
}

impl Nots {
    fn of(own: &Limits, other: &Limits) -> Self {
        let l = own.l;
        let find = |fits: &dyn Fn(&Fact) -> bool| l.every.iter().find(|f| f.kind == "not" && fits(f)).cloned();
        // "not more than" is "at most" or another "not" in the other language, and never "more than"
        let soft = |f: &Fact| {
            let mut limits = own.all.iter().filter(|x| x.not == Some(f.uid)).peekable();
            if limits.peek().is_some() { limits.all(|x| other.says(x.means(), own)) } else { f.soft }
        };
        let (sure, reply) = (find(&|f| !soft(f) && !own.is_reply(f)), find(&|f| own.is_reply(f)));
        Nots {
            only_reply: l.toks.len() <= 2 && sure.is_none(),
            maybe: find(&|f| soft(f)).or_else(|| l.maybe_not.first().cloned()),
            include: l.include,
            but: l.but,
            sure,
            reply,
        }
    }

    /// The "not" of this line that the other one has lost.
    fn lost_in(&self, o: &Nots) -> Option<Fact> {
        let answered = o.reply.is_some() && o.only_reply;
        // "every day but Friday" for كل يوم إلا الجمعة
        let but = o.but && self.sure.as_ref().is_some_and(|f| f.except);
        if self.sure.is_some() && o.sure.is_none() && o.maybe.is_none() && !answered && !but {
            return self.sure.clone();
        }
        if o.sure.is_some() || o.reply.is_some() || o.maybe.is_some() {
            return None;
        }
        // "plus tax" for شامل الضريبة
        self.reply.clone().or_else(|| self.maybe.clone().filter(|_| o.include && !self.include))
    }
}

/// "No, we can deliver" for لا، ما نقدر نسلم: the answer is there, the "not" of the sentence is lost.
fn not_in_translation(a: &Limits, b: &Limits) -> Option<Doubt> {
    let (na, nb) = (Nots::of(a, b), Nots::of(b, a));
    let first = na.lost_in(&nb).map(|f| Doubt::new("not", Some(f), None));
    first.or_else(|| nb.lost_in(&na).map(|f| Doubt::new("not", None, Some(f))))
}

/// Two readings of the same sound (ear 1 and ear 2), or a line and its translation (give `second_lang`).
pub fn compare(first: &str, second: &str, lang: Option<&str>, second_lang: Option<&str>) -> Vec<Doubt> {
    let from = language(lang.unwrap_or_else(|| guess_lang(first)));
    match second_lang.map(language).filter(|s| !s.is_empty() && *s != from) {
        Some(to) => translation(first, second, from, to),
        None => two_ears(first, second, from).doubts,
    }
}

// ---------------------------------------------------------------- sounds alike

/// One number word: 7,500 = 7 (thousand) and 500. `inside`: the twenty or the one of twenty-one.
struct Part {
    v: f64,
    inside: bool,
}

/// The numbers that are said as words of their own inside a number.
fn said_parts(v: f64, lang: &str, out: &mut Vec<Part>) {
    let whole = |v: f64| Part { v, inside: false };
    let v = v.abs();
    if v == 0.0 {
        return;
    }
    out.push(whole(v));
    let urdu = lang.starts_with("ur");
    let scales: &[f64] = if urdu { &[1e9, 1e7, 1e5, 1e3] } else { &[1e9, 1e6, 1e3] };
    if let Some(s) = scales.iter().find(|s| v >= **s) {
        let many = (v / s).floor();
        if v / s != many {
            out.push(whole(v / s)); // 1.5 million
        }
        out.push(whole(many * s));
        said_parts(many, lang, out);
        said_parts(py_mod(v, *s), lang, out);
        return;
    }
    if v >= 100.0 {
        let hundreds = (v / 100.0).floor();
        out.push(whole(hundreds * 100.0));
        if lang != "ar" {
            out.push(whole(hundreds));
        }
        said_parts(py_mod(v, 100.0), lang, out);
        return;
    }
    if v.fract() != 0.0 {
        said_parts(v.floor(), lang, out);
    } else if v > 20.0 && !urdu && py_mod(v, 10.0) != 0.0 {
        out.push(Part { v: v - py_mod(v, 10.0), inside: true });
        out.push(Part { v: py_mod(v, 10.0), inside: true });
    }
}

/// ساڑھے پانچ ہزار, ثلاثة آلاف ونص, سوا دو لاکھ: a value that is said with a half or a quarter. That short word is what an ear loses, and two of
/// them lose it in the same way: 5,500 becomes a plain 5,000. Hundreds have such words only in Urdu.
fn has_a_half_or_quarter(v: f64, lang: &str) -> bool {
    let urdu = lang.starts_with("ur");
    let scales: &[f64] = if urdu { &[1e9, 1e7, 1e5, 1e3, 1e2] } else { &[1e9, 1e6, 1e3] };
    let v = v.abs();
    let Some(s) = scales.iter().find(|s| v >= **s) else { return false };
    let rest = py_mod(v, *s);
    [0.25, 0.5, 0.75].contains(&(rest / s)) || has_a_half_or_quarter(rest, lang)
}

/// 7.30, 9.50: a price below a hundred with its cents, "seven thirty".
fn has_cents(v: f64) -> bool {
    let cents = v.abs() * 100.0;
    (100.0..10_000.0).contains(&cents) && !is_whole(v) && (cents - cents.round()).abs() < 1e-6
}

/// Seven and nine, fifteen and fifty: ask the second engine even when the first one is sure. Every number that is said
/// inside a price, an hour, a date or a code counts. Inside "twenty-one" a twenty sounds only like another ten, never
/// like twelve. A half or a quarter of a thousand counts too: without its short word it is another number. And so do cents:
/// "seven thirty" is 7.30 and 730.
pub fn sounds_like_another(fact: &Fact, lang: &str) -> bool {
    let lang = language(lang);
    let l = lists();
    let name = |kind: &str, value: &str| l.confusable_names.get(&(kind.to_string(), lang.to_string())).is_some_and(|p| p.iter().any(|p| p.iter().any(|v| v == value)));
    let mut parts = Vec::new();
    match fact.kind.as_str() {
        "weekday" | "month" => return name(&fact.kind, &fact.value.py_str()),
        "time" => {
            let Some(v) = fact.value.num() else { return false };
            let hour = (v / 60.0).floor();
            said_parts(if hour == 0.0 { 12.0 } else { hour }, lang, &mut parts);
            said_parts(py_mod(v, 60.0), lang, &mut parts);
        }
        "date" => {
            let value = fact.value.py_str();
            let mut words = value.split('-');
            if let Some(day) = words.next().and_then(|d| d.parse::<f64>().ok()) {
                said_parts(day, lang, &mut parts);
            }
            if words.next().is_some_and(|m| name("month", m)) {
                return true;
            }
        }
        "code" => parts.extend(fact.value.py_str().chars().filter_map(|c| c.to_digit(10)).map(|d| Part { v: f64::from(d), inside: false })),
        _ => {
            let Some(v) = fact.value.num() else { return false };
            if has_a_half_or_quarter(v, lang) || has_cents(v) {
                return true;
            }
            said_parts(v, lang, &mut parts);
        }
    }
    let Some(pairs) = l.confusable.get(lang) else { return !parts.is_empty() };
    let same_place = |p: &Part, pair: &[f64]| !p.inside || pair.iter().all(|x| if p.v < 10.0 { *x < 10.0 } else { *x >= 20.0 && py_mod(*x, 10.0) == 0.0 && *x < 100.0 });
    parts.iter().any(|p| pairs.iter().any(|pair| pair.contains(&p.v) && same_place(p, pair)))
}

/// Two readings of one place that sound alike: 7,000 and 9,000, fifteen and fifty, Tuesday and Thursday. Then a lead of one
/// vote is not enough. 7,000 and 12,000 do not, and neither do 9,000 and 9,500: there a word is missing. Two names always
/// do. For a language without a list of its own everything may.
pub fn sound_alike(a: &Fact, b: &Fact, lang: &str) -> bool {
    let (lang, l) = (language(lang), lists());
    let named = |kind: &str, x: &str, y: &str| {
        let pairs = l.confusable_names.get(&(kind.to_string(), lang.to_string()));
        pairs.is_some_and(|pairs| pairs.iter().any(|p| p.iter().any(|v| v == x) && p.iter().any(|v| v == y)))
    };
    let Some(pairs) = l.confusable.get(lang) else { return true };
    let pair = |x: f64, y: f64| pairs.iter().any(|p| p.contains(&x) && p.contains(&y));
    let near = |x: f64, y: f64| x == y || numbers_alike(x.abs(), y.abs(), lang, &pair);
    let (x, y) = (a.value.py_str(), b.value.py_str());
    match (a.kind.as_str(), b.kind.as_str()) {
        ("name", _) | (_, "name") => true,
        _ if x == y => false, // riyals and dirhams, am and pm, 15 and 15%
        ("weekday", "weekday") | ("month", "month") => named(&a.kind, &x, &y),
        ("time", "time") => {
            let clock = |f: &Fact| f.value.num().map(|v| (py_mod((v / 60.0).floor() + 11.0, 12.0) + 1.0, py_mod(v, 60.0)));
            clock(a).zip(clock(b)).is_some_and(|((h, m), (hour, minute))| near(h, hour) && near(m, minute))
        }
        ("date", "date") => {
            let parts = |v: &str| v.split('-').map(str::to_string).collect::<Vec<String>>();
            let (p, q) = (parts(&x), parts(&y));
            let day = |v: &[String]| v.first().and_then(|d| d.parse::<f64>().ok());
            let month = p.get(1).zip(q.get(1)).is_none_or(|(m, n)| m == n || named("month", m, n));
            month && day(&p).zip(day(&q)).is_some_and(|(d, e)| near(d, e))
        }
        ("code", "code") => {
            let same = |(c, d): (char, char)| c == d || c.to_digit(10).zip(d.to_digit(10)).is_some_and(|(c, d)| pair(f64::from(c), f64::from(d)));
            x.chars().count() == y.chars().count() && x.chars().zip(y.chars()).all(same)
        }
        _ => a.value.num().zip(b.value.num()).is_some_and(|(x, y)| near(x, y)),
    }
}

/// Two different numbers whose words sound alike, each at its place: thousands beside thousands, tens beside tens.
fn numbers_alike(x: f64, y: f64, lang: &str, pair: &dyn Fn(f64, f64) -> bool) -> bool {
    if pair(x, y) {
        return true;
    }
    let again = |x: f64, y: f64| x == y || (x > 0.0 && y > 0.0 && numbers_alike(x, y, lang, pair));
    let urdu = lang.starts_with("ur");
    let scales: &[f64] = if urdu { &[1e9, 1e7, 1e5, 1e3, 1e2] } else { &[1e9, 1e6, 1e3, 1e2] };
    let scale = |v: f64| scales.iter().copied().find(|s| v >= *s);
    match (scale(x), scale(y)) {
        (Some(s), Some(t)) if s == t => {
            let (many, more) = ((x / s).floor(), (y / s).floor());
            pair(x / s, y / s) || (again(py_mod(x, s), py_mod(y, s)) && (again(many, more) || pair(many * s, more * s))) // ڈیڑھ لاکھ, ڈھائی لاکھ
        }
        // five lakh and five crore, one million and one billion
        (Some(s), Some(t)) => x / s == y / t && pair(s, t),
        (None, None) if !urdu && x > 20.0 && y > 20.0 && is_whole(x) && is_whole(y) => {
            let (tens, ones) = (|v: f64| v - py_mod(v, 10.0), |v: f64| py_mod(v, 10.0));
            let alike = |x: f64, y: f64| x == y || (x > 0.0 && y > 0.0 && pair(x, y)); // the tens of 50 are 50 again
            alike(ones(x), ones(y)) && alike(tens(x), tens(y))
        }
        _ => false,
    }
}

fn is_whole(v: f64) -> bool {
    v.fract() == 0.0
}
