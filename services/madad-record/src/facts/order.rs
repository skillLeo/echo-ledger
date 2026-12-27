//! What belongs to what in a line: "500 riyals for the door and 900 riyals for the gate", "the shop, not the warehouse", "Khalid pays
//! Fahad". A translation can have all its numbers, its names and its "not", and the things in each other's place. No list has the words
//! for every thing in every language, so there are three answers: a word that is known says that all is in its place, or that it is not,
//! or nobody can tell from here. Then a second engine is asked, and [`agree`] holds the two translations against each other: they are in
//! one language.

use std::collections::{BTreeSet, HashMap, HashSet};
use std::sync::OnceLock;

use madad_core::data::strings;
use madad_core::key_facts::arabic_prefixes;
use madad_core::names::{NameList, sounds};
use madad_core::text::{Token, fold};
use madad_translate::is_small;
use serde_json::Value;

use super::{OpenPlaces, ears};
use super::read::{Piece, Span, overlap, read};
use super::text::Text;
use super::words::lists;

/// Kinds that people put beside a thing. A phone number or a code belongs to nothing here.
pub(super) const KINDS: [&str; 9] = ["amount", "number", "percent", "date", "time", "duration", "weekday", "month", "day"];

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub(super) enum Order {
    Kept,
    /// Nobody can tell from the words that are known here.
    Open,
    Turned,
}

/// What is known about a language: a word → the rows of `words` it stands in, and the words that begin the part of the next number.
struct Known {
    rows: HashMap<String, Vec<usize>>,
    weak: Vec<usize>,
    joins: HashSet<String>,
    or: HashSet<String>,
    but: HashSet<String>,
    nots: HashSet<String>,
    alone: HashSet<String>,
    takes: HashSet<String>,
}

fn known(lang: &str) -> Option<&'static Known> {
    static KNOWN: OnceLock<HashMap<&'static str, Known>> = OnceLock::new();
    let all = KNOWN.get_or_init(|| {
        let own: Value = serde_json::from_str(include_str!("../../data/order.json")).expect("data/order.json is JSON");
        let of = |lang: &'static str| {
            let list = |name: &str| strings(&own[name][lang]).iter().map(|w| fold(w, lang)).collect();
            let mut known = Known {
                rows: HashMap::new(),
                weak: Vec::new(),
                joins: list("joins"),
                or: list("or"),
                but: list("but"),
                nots: list("nots"),
                alone: list("alone"),
                takes: list("takes"),
            };
            let weak = strings(&own["weak"]);
            for (row, (name, words)) in own["words"].as_object().into_iter().flatten().enumerate() {
                if weak.contains(name) {
                    known.weak.push(row);
                }
                for word in strings(&words[lang]) {
                    known.rows.entry(fold(&word, lang)).or_default().push(row);
                }
            }
            (lang, known)
        };
        madad_core::key_facts::LANGS.into_iter().map(of).collect()
    });
    all.get(lang)
}

impl Known {
    fn rows(&self, word: &str, lang: &str) -> Vec<usize> {
        let mut rows = self.rows.get(word).cloned().unwrap_or_default();
        if rows.is_empty() && lang == "ar" {
            rows = arabic_prefixes(word).iter().find_map(|(_, rest)| self.rows.get(rest).cloned()).unwrap_or_default();
        }
        rows
    }

    /// Whether the part of the next number can begin with this word.
    fn joins(&self, word: &str, lang: &str) -> bool {
        self.joins.contains(word) || (lang == "ar" && word.starts_with('و') && word.chars().count() > 2)
    }
}

/// Something beside a number that both texts can have.
#[derive(Clone, PartialEq, Eq, PartialOrd, Ord)]
enum Sign {
    Row(usize),
    /// A row of everyday words, or of one that can stand between the two: "Saturday comes before Sunday"
    Weak(usize),
    /// Another fact that stands in both.
    Fact(usize),
    /// "Gate" and "گیٹ"
    Sound(Vec<String>),
    /// The same word, when both texts are in one language.
    Word(String),
}

impl Sign {
    /// Whether it says alone that two things changed places. Two short words can sound alike and be two things.
    fn is_sure(&self) -> bool {
        match self {
            Sign::Sound(sounds) => sounds.len() > 2,
            Sign::Weak(_) => false,
            _ => true,
        }
    }
}

/// What stands beside one number.
#[derive(Default)]
struct Part {
    signs: BTreeSet<Sign>,
    /// Its words that nobody knows here, each with the signs that it gives.
    unknown: Vec<Vec<Sign>>,
    /// The signs of those that stand between the two numbers, or in what is denied: they are no beginning of the sentence, as "we pay" is.
    inner: BTreeSet<Sign>,
}

impl Part {
    fn is_bare(&self) -> bool {
        self.signs.is_empty() && self.unknown.is_empty()
    }

    /// Whether one of its unknown words has no partner in that part.
    fn has_more_than(&self, other: &Part) -> bool {
        self.unknown.iter().any(|word| !word.iter().any(|sign| other.signs.contains(sign)))
    }
}

/// A text with its numbers of one kind.
struct Side<'a> {
    text: &'a Text<'a>,
    /// In the order of the line, so not always in the order of this text.
    numbers: Vec<Span>,
    /// Other facts that both texts have, each with its number.
    facts: Vec<(usize, Span)>,
    /// Both texts are in one language.
    is_same: bool,
}

impl Side<'_> {
    fn is_thing(&self, word: &Token, known: &Known) -> bool {
        let (of, one) = (lists().of(self.text.lang), std::slice::from_ref(word));
        let is_beside = || [&of.units, &of.or, &of.to, &of.between, &of.and].iter().any(|list| list.is_in(one));
        let is_known = !known.rows(&word.word, self.text.lang).is_empty();
        is_known || !(is_small(&word.word, self.text.lang) || known.joins.contains(&word.word) || known.or.contains(&word.word) || is_beside())
    }

    /// Where the part of the number at `b` begins, as a word.
    fn cut(&self, a: Span, b: Span, known: &Known) -> usize {
        let words = &self.text.words;
        let (from, to) = (self.text.words_at(a).1, self.text.words_at(b).0.max(self.text.words_at(a).1));
        let gap = |k: usize| k.checked_sub(1).map_or(&[][..], |k| self.text.behind(k));
        // "و900": Arabic writes the "and" in one piece with the number.
        let is_joined = self.text.lang == "ar" && [b.0.wrapping_sub(1), b.0].iter().any(|at| self.text.chars.get(*at) == Some(&'و'));
        let last = |begins: &dyn Fn(usize) -> bool| (from..=to).rev().find(|k| begins(*k));
        // "500 riyals not 900 riyals": nobody hears a comma. In Urdu the "not" stands behind its number.
        let is_not = |k: usize| {
            let is_in_front = known.alone.contains(&words[k].word) && !self.text.lang.starts_with("ur");
            is_in_front && !(k + 1..to).any(|k| self.is_thing(&words[k], known))
        };
        last(&|k| Text::stops(gap(k)))
            .or_else(|| last(&|k| Text::pauses(gap(k)) || (k == to && is_joined) || (k < to && (known.joins(&words[k].word, self.text.lang) || is_not(k)))))
            // "3 trucks for 8 workers": what is counted stands behind its number.
            .or_else(|| (from..to).find(|k| self.is_thing(&words[*k], known)).map(|k| k + 1))
            .unwrap_or(to)
    }

    fn parts(&self, known: &Known) -> Vec<Part> {
        let mut order: Vec<usize> = (0..self.numbers.len()).collect();
        order.sort_by_key(|n| self.numbers[*n]);
        let cuts: Vec<usize> = order.windows(2).map(|two| self.cut(self.numbers[two[0]], self.numbers[two[1]], known)).collect();
        let mut parts: Vec<Part> = order.iter().map(|_| Part::default()).collect();
        for (k, word) in self.text.words.iter().enumerate() {
            let at = (word.start, word.end);
            if self.numbers.iter().any(|number| overlap(*number, at)) {
                continue;
            }
            let is_inner = order.first().is_some_and(|n| self.numbers[*n].1 <= at.0) && order.last().is_some_and(|n| at.1 <= self.numbers[*n].0);
            self.add(k, is_inner, &mut parts[order[cuts.partition_point(|cut| *cut <= k)]], known);
        }
        parts
    }

    /// Word `k` stands in this part.
    fn add(&self, k: usize, is_inner: bool, part: &mut Part, known: &Known) {
        let word = &self.text.words[k];
        let at = (word.start, word.end);
        if let Some((fact, _)) = self.facts.iter().find(|(_, place)| overlap(*place, at)) {
            part.signs.insert(Sign::Fact(*fact));
            return;
        }
        let rows = known.rows(&word.word, self.text.lang);
        if !rows.is_empty() {
            part.signs.extend(rows.into_iter().map(|row| if known.weak.contains(&row) { Sign::Weak(row) } else { Sign::Row(row) }));
        } else if self.is_thing(word, known) {
            // السباك is والسباك too, and لخالد is خالد.
            let bare = arabic_prefixes(&word.word).into_iter().filter(|_| self.text.lang == "ar").map(|(_, rest)| rest.to_string());
            let signs: Vec<Sign> = match self.is_same {
                true => bare.chain([word.word.clone()]).map(Sign::Word).collect(),
                false => bare.map(|rest| sounds(&rest)).chain([sounds(&word.text)]).map(Sign::Sound).collect(),
            };
            part.signs.extend(signs.iter().cloned());
            if is_inner {
                part.inner.extend(signs.iter().cloned());
            }
            part.unknown.push(signs);
        }
    }

    /// "The shop, not the warehouse", "not the shop but the warehouse": what is denied, and what stands beside it. Only where one of the two
    /// is short: a sentence with a "not" and another part is in every seventh line, and nobody can prove those. `is_line`: `false` for a
    /// translation of such a line, where the "not" may stand in any other way.
    fn denied(&self, known: &Known, is_line: bool) -> Option<[Part; 2]> {
        const SHORT: usize = 4;
        let words = &self.text.words;
        let gap = |k: usize| k.checked_sub(1).map_or(&[][..], |k| self.text.behind(k));
        let begins = |k: &usize| *k == 0 || Text::pauses(gap(*k)) || known.joins(&words[*k].word, self.text.lang) || known.but.contains(&words[*k].word);
        let starts: Vec<usize> = (0..words.len()).filter(begins).collect();
        let clauses: Vec<(usize, usize)> = starts.iter().enumerate().map(|(n, from)| (*from, starts.get(n + 1).copied().unwrap_or(words.len()))).collect();
        let is_not = |k: usize| known.nots.contains(&words[k].word);
        let is_join = |k: usize| known.joins.contains(&words[k].word) || known.but.contains(&words[k].word);
        let part = |(from, to): (usize, usize), is_denied: bool| {
            let mut part = Part::default();
            (from..to).filter(|k| !is_not(*k)).for_each(|k| self.add(k, is_denied, &mut part, known));
            part
        };
        let count = |(from, to): (usize, usize)| (from..to).filter(|k| !is_not(*k) && !is_join(*k)).count();
        let is_beside = |k: usize| !Text::stops(gap(k));
        // The "No," that answers denies nothing here.
        let clauses: Vec<(usize, usize)> = clauses.into_iter().filter(|clause| count(*clause) > 0).collect();
        let nots: Vec<(usize, usize)> =
            clauses.iter().enumerate().flat_map(|(n, (from, to))| (*from..*to).filter(|k| is_not(*k)).map(move |k| (n, k))).collect();
        let [(n, not)] = nots[..] else { return None };
        let one = clauses[n];
        let is_behind = self.text.lang.starts_with("ur");
        let is_alone = known.alone.contains(&words[not].word)
            && if is_behind { not + 1 == one.1 } else { (one.0..not).all(is_join) }
            && count(one) <= SHORT
            && n > 0
            && is_beside(one.0);
        let but = clauses.get(n + 1).filter(|next| known.but.contains(&words[next.0].word) && count(**next) <= SHORT && is_beside(next.0));
        let near = || n.checked_sub(1).filter(|_| is_beside(one.0)).and_then(|n| clauses.get(n)).or(clauses.get(n + 1));
        let other = match is_alone {
            true => clauses[n - 1],
            false if is_line => *but?,
            false => *but.or_else(near)?,
        };
        let parts = [part(one, true), part(other, false)];
        parts.iter().all(|part| !part.is_bare()).then_some(parts)
    }

    /// Whether the name at `a` gives and the one at `b` takes, and not the other way round. `None`: "Khalid and Fahad", "Khalid, not Fahad".
    fn gives(&self, a: Span, b: Span, names: &NameList, known: &Known) -> Option<bool> {
        let words = &self.text.words;
        let takes = |at: Span| {
            let (from, to) = self.text.words_at(at);
            let beside = if self.text.lang.starts_with("ur") { words.get(to) } else { from.checked_sub(1).and_then(|k| words.get(k)) };
            // لفهد, but ليلى has her own ل
            let is_joined = || {
                let rest = words.get(from).filter(|_| self.text.lang == "ar").and_then(|word| word.text.strip_prefix('ل'));
                rest.is_some_and(|rest| names.find(rest, "ar").iter().any(|name| name.how == "same" || name.ids.len() > 1))
            };
            beside.is_some_and(|word| known.takes.contains(&word.word)) || is_joined()
        };
        let (first, last) = (a.min(b), a.max(b));
        let between = words.get(self.text.words_at(first).1..self.text.words_at(last).0).unwrap_or_default();
        // "From Khalid and from Fahad", "لخالد وفهد"
        let is_takes = |word: &Token| known.takes.contains(&word.word);
        let is_and = |word: &Token| lists().of(self.text.lang).and.is_in(std::slice::from_ref(word));
        let has_and = between.iter().any(is_and) || (self.text.lang == "ar" && self.text.chars.get(self.text.whole(last).0) == Some(&'و'));
        let is_pair = has_and && between.iter().all(|word| is_and(word) || is_takes(word));
        // "Khalid, not Fahad": see `denied`.
        let is_contrast = Text::pauses(self.text.between(first.1, last.0)) && between.iter().any(|word| known.alone.contains(&word.word));
        if is_pair || is_contrast {
            return None;
        }
        Some(match (takes(a), takes(b)) {
            (false, true) => true,
            (true, false) => false,
            _ => a < b,
        })
    }

    /// Each two names behind each other, the one that gives first. The same two again say nothing new, and neither do two in different
    /// parts of the line: "Khalid sent it to Fahad, and Khalid has a copy".
    fn givers(&self, all: &[(usize, Span)], names: &NameList, known: &Known) -> Vec<(usize, usize)> {
        let mut found: Vec<(usize, usize)> = Vec::new();
        let is_apart = |a: Span, b: Span| {
            let between = self.text.words.get(self.text.words_at(a).1..self.text.words_at(b).0).unwrap_or_default();
            Text::pauses(self.text.between(a.1, b.0)) || between.iter().any(|word| known.joins(&word.word, self.text.lang))
        };
        for two in all.windows(2).filter(|two| two[0].0 != two[1].0 && !is_apart(two[0].1, two[1].1)) {
            let Some(gives) = self.gives(two[0].1, two[1].1, names, known) else { continue };
            let pair = if gives { (two[0].0, two[1].0) } else { (two[1].0, two[0].0) };
            if !found.contains(&pair) {
                found.push(pair);
            }
        }
        found
    }

    /// What stands between two of its numbers.
    fn between(&self, a: usize, b: usize) -> &[Token] {
        let (a, b) = (self.numbers[a].min(self.numbers[b]), self.numbers[a].max(self.numbers[b]));
        self.text.words.get(self.text.words_at(a).1..self.text.words_at(b).0).unwrap_or_default()
    }

    /// "15 or 50?": one of the two, whatever else the line says about them.
    fn is_choice(&self, a: usize, b: usize, known: &Known) -> bool {
        let between = self.between(a, b);
        let has_or = || lists().of(self.text.lang).or.is_in(between) || between.iter().any(|word| known.or.contains(&word.word));
        has_or() && self.is_one_thing(a, b, known)
    }

    /// "3 or 4 chairs": nothing stands between the two that belongs to one of them.
    fn is_one_thing(&self, a: usize, b: usize, known: &Known) -> bool {
        let between = self.between(a, b);
        let (a, b) = (self.numbers[a].min(self.numbers[b]), self.numbers[a].max(self.numbers[b]));
        // "قیمت 500 ریال ہے 900 ریال نہیں": the "not" belongs to one of them, wherever it stands.
        let has_not = || self.text.words.iter().any(|word| known.alone.contains(&word.word));
        !between.iter().any(|word| self.is_thing(word, known)) && !Text::stops(self.text.between(a.1, b.0)) && !has_not()
    }
}

/// Two parts of a line, and the two that should be the same in the other text.
fn compare([x, y]: [&Part; 2], [u, v]: [&Part; 2], is_same: bool) -> Order {
    if (x.is_bare() || y.is_bare()) && x.is_bare() == u.is_bare() && y.is_bare() == v.is_bare() {
        return Order::Kept;
    }
    if is_same && x.signs == u.signs && y.signs == v.signs {
        return Order::Kept;
    }
    let only = |one: &Part, two: &Part, sign: &Sign| one.signs.contains(sign) && !two.signs.contains(sign);
    let kept = |s: &Sign| (only(x, y, s) && only(u, v, s)) || (only(y, x, s) && only(v, u, s));
    let crossed = |s: &Sign| (only(x, y, s) && only(v, u, s)) || (only(y, x, s) && only(u, v, s));
    let signs = || x.signs.iter().chain(&y.signs);
    let is_crossed = signs().any(crossed);
    // In one language "We pay" stands at the beginning of both, whatever became of the door and the gate.
    if is_crossed && (is_same || (signs().any(|s| crossed(s) && s.is_sure()) && !signs().any(|s| kept(s) && s.is_sure()))) {
        return Order::Turned;
    }
    // "On Monday" stands at the first number in both, and says nothing about the door and the gate.
    let is_unknown = x.has_more_than(u) && y.has_more_than(v);
    // Two translations in one language: a swap with the same words is seen above, so a word between the two numbers that stayed is enough. In
    // two languages it is not: "bank" can stand there in both, and the door and the window change places behind it.
    let is_inner = |s: &Sign| is_same && kept(s) && (x.inner.contains(s) || y.inner.contains(s)) && (u.inner.contains(s) || v.inner.contains(s));
    match !is_crossed && signs().any(kept) && (!is_unknown || signs().any(is_inner)) {
        true => Order::Kept,
        false => Order::Open,
    }
}

/// Each two numbers of the line, by their places in `numbers`, and whether what belongs to them stayed with them. Not only neighbours: what
/// stands in the middle can be known, and the first and the last one change places.
fn judge(line: &Side, other: &Side) -> Vec<(usize, usize, Order)> {
    if line.numbers.len() < 2 {
        return Vec::new();
    }
    let (Some(here), Some(there)) = (known(line.text.lang), known(other.text.lang)) else { return Vec::new() };
    let (mine, theirs) = (line.parts(here), other.parts(there));
    let one = |a: usize, b: usize| match line.is_one_thing(a, b, here) || other.is_choice(a, b, there) {
        true => Order::Kept,
        false => compare([&mine[a], &mine[b]], [&theirs[a], &theirs[b]], line.is_same),
    };
    (1..line.numbers.len()).flat_map(|b| (0..b).map(move |a| (a, b))).map(|(a, b)| (a, b, one(a, b))).collect()
}

fn side<'a>(text: &'a Text<'a>, numbers: Vec<Span>, facts: Vec<Span>, is_same: bool) -> Side<'a> {
    Side { text, numbers, facts: facts.into_iter().enumerate().collect(), is_same }
}

fn two(list: &[(Span, Span)]) -> (Vec<Span>, Vec<Span>) {
    list.iter().copied().unzip()
}

/// A line beside its translation. `numbers`: two or more of one kind, each with its place in both, in the order of the line. `facts`: the
/// others that both have.
pub(super) fn beside(line: &Text, other: &Text, numbers: &[(Span, Span)], facts: &[(Span, Span)]) -> Vec<(usize, usize, Order)> {
    let ((a, b), (c, d)) = (two(numbers), two(facts));
    judge(&side(line, a, c, false), &side(other, b, d, false))
}

/// Whether the "not" of "the shop, not the warehouse" stays with the warehouse. `None`: the line says nothing like it.
pub(super) fn denied(line: &Text, other: &Text, facts: &[(Span, Span)]) -> Option<Order> {
    let (here, there) = (known(line.lang)?, known(other.lang)?);
    let (a, b) = two(facts);
    let [x, y] = side(line, Vec::new(), a, false).denied(here, true)?;
    let Some([u, v]) = side(other, Vec::new(), b, false).denied(there, false) else { return Some(Order::Open) };
    Some(compare([&x, &y], [&u, &v], false))
}

/// One person of both texts, by the number of the first name in the line that can be the same one, and each place.
fn both_named(mine: &[Piece], theirs: &[Piece]) -> [Vec<(usize, Span)>; 2] {
    let who = |name: &Piece, list: &[Piece]| list.iter().position(|other| other.name_ids.iter().any(|id| name.name_ids.contains(id)));
    let places = |list: &[Piece], others: &[Piece]| {
        let of = |name: &Piece| who(name, mine).filter(|_| who(name, others).is_some()).map(|n| (n, name.at));
        list.iter().filter_map(of).collect()
    };
    [places(mine, theirs), places(theirs, mine)]
}

/// Whether the same one of two people gives, and the other one takes. `None`: there are no two people that stand in both texts.
pub(super) fn people(line: &Text, other: &Text, mine: &[Piece], theirs: &[Piece], names: &NameList) -> Option<Order> {
    let (here, there) = (known(line.lang)?, known(other.lang)?);
    let (line, other) = (side(line, Vec::new(), Vec::new(), false), side(other, Vec::new(), Vec::new(), false));
    let [mine, theirs] = both_named(mine, theirs);
    if mine.iter().all(|(who, _)| *who == mine[0].0) {
        return None;
    }
    let is_once = |list: &[(usize, Span)]| list.iter().map(|(who, _)| who).collect::<BTreeSet<_>>().len() == list.len();
    let is_turned = match is_once(&mine) && is_once(&theirs) {
        true => mine.windows(2).any(|two| {
            let at = |n: usize| theirs.iter().find(|(who, _)| *who == two[n].0).map(|(_, at)| *at);
            let gives = at(0).zip(at(1)).and_then(|(a, b)| other.gives(a, b, names, there));
            matches!((line.gives(two[0].1, two[1].1, names, here), gives), (Some(one), Some(two)) if one != two)
        }),
        // "Khalid pays Fahad and Fahad signs": who gives to whom, one after the other.
        false => line.givers(&mine, names, here) != other.givers(&theirs, names, there),
    };
    Some(if is_turned { Order::Open } else { Order::Kept })
}

/// Whether two translations of one line, both in `lang`, surely say the same about what is open in one of them. Two right ones can have
/// other words for a thing, and one can have lost a number: then nobody knows, and it is no yes.
pub(crate) fn agree(one: &str, two: &str, lang: &str, names: &NameList, open: OpenPlaces) -> bool {
    if one == two {
        return true;
    }
    let (one, two) = (Text::new(one, lang), Text::new(two, lang));
    let Some(known) = known(one.lang).filter(|_| one.lang == two.lang) else { return false };
    let (a, b) = (read(&one, names), read(&two, names));
    let numbers = || {
        let kept: Vec<bool> = KINDS.iter().filter_map(|kind| numbers_agree(&one, &two, &of_kind(&a, kind), &of_kind(&b, kind))).collect();
        !kept.is_empty() && kept.into_iter().all(|is_kept| is_kept)
    };
    let denied = || {
        let of = |text| side(text, Vec::new(), Vec::new(), true).denied(known, false);
        of(&one).zip(of(&two)).is_some_and(|([x, y], [u, v])| compare([&x, &y], [&u, &v], true) == Order::Kept)
    };
    let people = || people(&one, &two, &a, &b, names) == Some(Order::Kept);
    (!open.numbers || numbers()) && (!open.denied || denied()) && (!open.people || people())
}

/// "500 riyals" and "500" are of one kind here: one engine writes the coin and the other one leaves it out.
fn of_kind<'a>(list: &'a [Piece], kind: &str) -> Vec<&'a Piece> {
    let family = |kind: &str| if kind == "amount" { "number".to_string() } else { kind.to_string() };
    list.iter().filter(|piece| kind != "amount" && family(&piece.kind) == kind).collect()
}

/// Whether the numbers of one kind have the same things beside them in both. `None`: there are no two of them. A value that is gone, or
/// that stands there two times, cannot be compared.
fn numbers_agree(one: &Text, two: &Text, mine: &[&Piece], theirs: &[&Piece]) -> Option<bool> {
    if mine.len().max(theirs.len()) < 2 {
        return None;
    }
    let same = |x: &Piece, y: &Piece| match (&x.core, &y.core) {
        (Some(a), Some(b)) => ears::same(a, b) || (x.kind != y.kind && x.value.is_some() && x.value == y.value),
        _ => false,
    };
    let place = |x: &&Piece| match (mine.iter().filter(|y| same(x, y)).count(), &theirs.iter().filter(|y| same(x, y)).collect::<Vec<_>>()[..]) {
        (1, [y]) => Some((x.at, y.at)),
        _ => None,
    };
    let pairs: Option<Vec<(Span, Span)>> = mine.iter().map(place).collect();
    let Some(pairs) = pairs.filter(|pairs| pairs.len() == theirs.len()) else { return Some(false) };
    let (here, there) = self::two(&pairs);
    let orders = judge(&side(one, here, Vec::new(), true), &side(two, there, Vec::new(), true));
    Some(orders.iter().all(|(_, _, order)| *order == Order::Kept))
}
