//! Two texts side by side: two ears on the same sound ([`two_ears`]), or a line and its translation ([`translation`]).
//! Everything that does not say the same is a [`Doubt`].
//!
//! Two ears are lined up word by word first, so the place of a fact counts and not only how many there are:
//! - a weak number ("one", ألف, دو) is compared with what the other ear heard at the same place. Heard by one ear only, it
//!   is an ordinary word and no doubt;
//! - "not thirty, thirteen" against "thirty, not thirteen" are two lost "nots", although both ears heard one;
//! - what no fact explains (a code with letters, a month without a price, "before" against "after") is found in the words
//!   that differ: two different numbers are a doubt, anything else gets one more listen that nobody sees (`check`).
//!
//! A translation has other words in another order, so only the facts count, and a "not" that the other language says
//! without one ("I only have", "wrong", "until") is no doubt.

use std::collections::HashSet;
use std::ops::Range;

use crate::difflib::SequenceMatcher;
use crate::key_facts::{Fact, Line, Mark, book, guess_lang, language, line, lists, which_day};
use crate::text::{Token, slice};
use crate::value::{Value, py_mod};

/// Below this share of the same words, ear 2 heard something else (noise, another person).
pub const TOO_DIFFERENT: f64 = 0.5;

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
    fn place_in_a(&self, b: &Range<usize>, a_len: usize) -> Option<Range<usize>> {
        let (mut from, mut to, mut gap) = (usize::MAX, 0, None);
        for i in b.clone() {
            let r = self.in_a(i);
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
        if at < a_len { Some(at..at + 1) } else { a_len.checked_sub(1).map(|last| last..a_len) }
    }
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
    /// Words that differ and can change the meaning, but are no fact: one more listen, nobody sees it.
    pub check: Option<Doubt>,
    /// How many of the words are the same, 0.0 to 1.0.
    pub alike: f64,
}

/// The words of a line, each number as one word however it was written: "nine thousand riyals" and "9,000".
fn heard(l: &Line) -> Vec<String> {
    let numbers: Vec<(Range<usize>, &Fact)> = l.every.iter().filter(|f| COUNT.contains(&f.kind.as_str())).map(|f| (span(&l.toks, f), f)).collect();
    let (mut out, mut i) = (Vec::new(), 0);
    while i < l.toks.len() {
        match numbers.iter().find(|(r, _)| r.contains(&i)) {
            Some((r, f)) => {
                out.push(f.value.py_str());
                i = r.end;
            }
            None => {
                out.push(l.toks[i].word.clone());
                i += 1;
            }
        }
    }
    out
}

/// How much of two lines is the same.
pub(crate) fn lines_alike(a: &str, b: &str, lang: &str) -> f64 {
    alike(&heard(&line(a, lang)), &heard(&line(b, lang)))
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
    let lang = language(lang);
    let (la, lb) = (line(first, lang), line(second, lang));
    let near = alike(&heard(&la), &heard(&lb));
    let short = la.toks.len() <= 3 && lb.toks.len() <= 3;
    let beside = Beside::new(&la.toks, &lb.toks);
    let mut out = Compared { first: Vec::new(), second: Vec::new(), doubts: Vec::new(), pairs: Vec::new(), check: None, alike: near };
    {
        let mut a = Side { line: &la, known: vec![false; la.toks.len()] };
        let mut b = Side { line: &lb, known: vec![false; lb.toks.len()] };
        for group in [&COUNT[..], &DAYS[..], &["per"][..]] {
            facts_of_two(&mut a, &mut b, group, &beside, &mut out);
        }
        if near >= TOO_DIFFERENT || short {
            nots_of_two(&mut a, &mut b, &beside, lang, &mut out);
            other_words(&a, &b, &beside, &mut out);
        } else {
            nots_by_count(&la, &lb, &mut out);
        }
        for d in &mut out.doubts {
            if d.place.is_none()
                && let Some(f) = &d.second
            {
                d.place = beside.place_in_a(&span(&lb.toks, f), la.toks.len()).and_then(|r| place(&la.toks, &r));
            }
        }
    }
    let listed = |l: Line| l.every.into_iter().filter(|f| !f.weak).collect();
    (out.first, out.second) = (listed(la), listed(lb));
    out
}

fn facts_of_two(a: &mut Side, b: &mut Side, group: &[&str], beside: &Beside, out: &mut Compared) {
    let (la, lb) = (a.line, b.line);
    let fa: Vec<&Fact> = la.every.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
    let fb: Vec<&Fact> = lb.every.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
    let ra: Vec<Range<usize>> = fa.iter().map(|f| span(&la.toks, f)).collect();
    let rb: Vec<Range<usize>> = fb.iter().map(|f| span(&lb.toks, f)).collect();
    let (pairs, left) = row(&fa, &fb, &|i, j| Some(beside.touch(&ra[i], &rb[j])));
    for (i, j) in pairs {
        a.know(ra[i].clone());
        b.know(rb[j].clone());
        out.pairs.push((fa[i].uid, fb[j].uid));
        if fa[i].bare && fb[j].bare && ra[i].start > 0 && rb[j].start > 0 {
            // "x thousand" and "y thousand", and nobody can read x and y
            let (x, y) = (ra[i].start - 1, rb[j].start - 1);
            if beside.of_a[x] == beside.of_b[y] && !beside.blocks[beside.of_a[x]].same && out.check.is_none() {
                out.check = Some(words_differ(la, lb, x..x + 1, y..y + 1));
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
                let said = f.value.num().is_some_and(|v| r.clone().any(|n| beside.in_b(n).any(|m| lb.loose[m] == Some(v) && free(&rb, &fb, m))));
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
                let said = f.value.num().is_some_and(|v| r.clone().any(|n| beside.in_a(n).any(|m| la.loose[m] == Some(v) && free(&ra, &fa, m))));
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
            if !idle(f, &ra[i], &la.toks, &ra, &with_a, &|n| beside.of_a[n]) {
                out.doubts.push(Doubt::new("not", Some((*f).clone()), None));
            } else if f.reply {
                out.pairs.push((f.uid, f.uid));
            } else if out.check.is_none() {
                out.check = beside.around(beside.of_a[ra[i].start], ra[i].start, beside.in_b(ra[i].start).start).map(|(x, y)| words_differ(la, lb, x, y));
            }
        }
        a.know(ra[i].clone());
    }
    for (j, f) in fb.iter().enumerate() {
        if with_b[j].is_none() {
            if !idle(f, &rb[j], &lb.toks, &rb, &with_b, &|n| beside.of_b[n]) {
                out.doubts.push(Doubt::new("not", None, Some((*f).clone())));
            } else if f.reply {
                out.pairs.push((f.uid, f.uid));
            } else if out.check.is_none() {
                out.check = beside.around(beside.of_b[rb[j].start], beside.in_a(rb[j].start).start, rb[j].start).map(|(x, y)| words_differ(la, lb, x, y));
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
        if x.word != y.word && reply(x) != reply(y) && out.check.is_none() {
            out.check = Some(words_differ(la, lb, ra[i].clone(), rb[j].clone()));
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
fn other_words(a: &Side, b: &Side, beside: &Beside, out: &mut Compared) {
    let (la, lb) = (a.line, b.line);
    let mut found: Option<(usize, Doubt)> = None;
    for block in beside.blocks.iter().filter(|k| !k.same) {
        let marked = |s: &Side, r: &Range<usize>| r.clone().filter(|i| !s.known[*i] && s.line.marks[*i] != Mark::None).collect::<Vec<usize>>();
        let (ma, mb) = (marked(a, &block.a), marked(b, &block.b));
        if ma.is_empty() && mb.is_empty() {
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
        if found.is_some() {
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
        if numbers || !spelled {
            found = Some((ra.start, d));
        }
    }
    if let Some((_, d)) = found
        && out.check.as_ref().is_none_or(|c| c.place > d.place)
    {
        out.check = Some(d);
    }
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
    for (l, text, lang) in [(&mut a, first, lang), (&mut b, second, to)] {
        // کل is already decided by the verb when it can be; when it cannot, no translation may choose
        for f in l.every.iter_mut().filter(|f| f.kind == "day" && f.value == Value::from("kal")) {
            if let Some(d) = which_day(text, Some(lang)) {
                f.value = Value::from(d);
            }
            f.two_meanings.clear();
        }
    }
    let mut out = Vec::new();
    for group in [&COUNT[..], &DAYS[..], &["per"][..]] {
        let fa: Vec<&Fact> = a.every.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
        let fb: Vec<&Fact> = b.every.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
        let (_, mut left) = row(&fa, &fb, &|_, _| None);
        // "10% on 5000 riyals" may become "5,000 riyals with 10%": a fact may stand elsewhere among other kinds, but
        // "30% now, 70% later" may not become "70% now, 30% later"
        let kin = |x: &Fact, y: &Fact| x.kind == y.kind && same_money(x, y);
        let moved = |i: usize, j: usize| {
            let (x, y) = (fa[i], fb[j]);
            let (ka, kb): (Vec<&Fact>, Vec<&Fact>) = (fa.iter().copied().filter(|f| kin(f, x)).collect(), fb.iter().copied().filter(|f| kin(f, x)).collect());
            kin(x, y) && x.value == y.value && row(&ka, &kb, &|_, _| None).0.iter().any(|(p, q)| ka[*p].uid == x.uid && kb[*q].uid == y.uid)
        };
        let (ones, twos): (Vec<usize>, Vec<usize>) = (left.iter().filter_map(|l| l.0).collect(), left.iter().filter_map(|l| l.1).collect());
        for i in ones {
            if let Some(j) = twos.iter().copied().find(|j| left.iter().any(|l| l.1 == Some(*j)) && moved(i, *j)) {
                let mut next = Vec::new();
                for (x, y) in left {
                    let kept = (x.filter(|x| *x != i), y.filter(|y| *y != j));
                    if kept != (None, None) {
                        next.push(kept);
                    }
                }
                left = next;
            }
        }
        for (x, y) in left {
            let light = |f: &Fact| f.weak || f.soft;
            let (x, y) = (x.map(|i| fa[i]), y.map(|j| fb[j]));
            match (x, y) {
                (Some(f), None) | (None, Some(f)) if light(f) => {}
                (None, None) => {}
                _ => out.push(Doubt::new(x.or(y).map_or("", |f| f.kind.as_str()), x.cloned(), y.cloned())),
            }
        }
    }
    out.extend(codes_in_translation(&a, &b));
    out.extend(not_in_translation(&a, &b));
    out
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
}

impl Nots {
    fn of(l: &Line) -> Self {
        let find = |fits: &dyn Fn(&Fact) -> bool| l.every.iter().find(|f| f.kind == "not" && fits(f)).cloned();
        let (sure, reply) = (find(&|f| !f.soft && !f.reply), find(&|f| f.reply));
        Nots {
            only_reply: l.toks.len() <= 2 && sure.is_none(),
            maybe: find(&|f| f.soft).or_else(|| l.maybe_not.first().cloned()),
            include: l.include,
            sure,
            reply,
        }
    }

    /// The "not" of this line that the other one has lost.
    fn lost_in(&self, o: &Nots) -> Option<Fact> {
        let answered = o.reply.is_some() && o.only_reply;
        if self.sure.is_some() && o.sure.is_none() && o.maybe.is_none() && !answered {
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
fn not_in_translation(a: &Line, b: &Line) -> Option<Doubt> {
    let (na, nb) = (Nots::of(a), Nots::of(b));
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

/// Seven and nine, fifteen and fifty: ask the second engine even when the first one is sure. Every number that is said
/// inside a price, an hour, a date or a code counts. Inside "twenty-one" a twenty sounds only like another ten, never
/// like twelve.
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
            said_parts(v, lang, &mut parts);
        }
    }
    let Some(pairs) = l.confusable.get(lang) else { return !parts.is_empty() };
    let same_place = |p: &Part, pair: &[f64]| !p.inside || pair.iter().all(|x| if p.v < 10.0 { *x < 10.0 } else { *x >= 20.0 && py_mod(*x, 10.0) == 0.0 && *x < 100.0 });
    parts.iter().any(|p| pairs.iter().any(|pair| pair.contains(&p.v) && same_place(p, pair)))
}
