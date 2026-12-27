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
    between: Vec<usize>,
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
                between: Vec::new(),
                joins: list("joins"),
                or: list("or"),
                but: list("but"),
                nots: list("nots"),
                alone: list("alone"),
                takes: list("takes"),
            };
            let between = strings(&own["between"]);
            for (row, (name, words)) in own["words"].as_object().into_iter().flatten().enumerate() {
                if between.contains(name) {
                    known.between.push(row);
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
#[derive(PartialEq, Eq, PartialOrd, Ord)]
enum Sign {
    Row(usize),
    /// A row that can stand between the two: "Saturday comes before Sunday"
    Between(usize),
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
            Sign::Between(_) => false,
            _ => true,
        }
    }
}

/// What stands beside one number.
#[derive(Default)]
struct Part {
    signs: BTreeSet<Sign>,
    /// Its words that nobody knows here.
    things: usize,
}

impl Part {
    fn is_bare(&self) -> bool {
        self.signs.is_empty() && self.things == 0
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
        last(&|k| Text::stops(gap(k)))
            .or_else(|| last(&|k| Text::pauses(gap(k)) || (k == to && is_joined) || (k < to && known.joins(&words[k].word, self.text.lang))))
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
            self.add(k, &mut parts[order[cuts.partition_point(|cut| *cut <= k)]], known);
        }
        parts
    }

    /// Word `k` stands in this part.
    fn add(&self, k: usize, part: &mut Part, known: &Known) {
        let word = &self.text.words[k];
        let at = (word.start, word.end);
        if let Some((fact, _)) = self.facts.iter().find(|(_, place)| overlap(*place, at)) {
            part.signs.insert(Sign::Fact(*fact));
            return;
        }
        let rows = known.rows(&word.word, self.text.lang);
        if !rows.is_empty() {
            part.signs.extend(rows.into_iter().map(|row| if known.between.contains(&row) { Sign::Between(row) } else { Sign::Row(row) }));
        } else if self.is_thing(word, known) {
            part.things += 1;
            if !self.is_same {
                part.signs.insert(Sign::Sound(sounds(&word.text)));
                return;
            }
            // السباك is والسباك too.
            let bare = arabic_prefixes(&word.word).into_iter().filter(|_| self.text.lang == "ar").map(|(_, rest)| Sign::Word(rest));
            part.signs.extend(bare.chain([Sign::Word(word.word.clone())]));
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
        let part = |(from, to): (usize, usize)| {
            let mut part = Part::default();
            (from..to).filter(|k| !is_not(*k)).for_each(|k| self.add(k, &mut part, known));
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
        let parts = [part(one), part(other)];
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
                rest.is_some_and(|rest| names.find(rest, "ar").iter().any(|name| name.how == "same"))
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
        !between.iter().any(|word| self.is_thing(word, known)) && !Text::stops(self.text.between(a.1, b.0))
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
    let mut signs = x.signs.iter().chain(&y.signs);
    let is_kept = signs.clone().any(|s| (only(x, y, s) && only(u, v, s)) || (only(y, x, s) && only(v, u, s)));
    let crossed = |s: &Sign| (only(x, y, s) && only(v, u, s)) || (only(y, x, s) && only(u, v, s));
    match (is_kept, signs.clone().any(crossed)) {
        // "We pay" stands at the beginning in both, whatever became of the door and the gate.
        (true, true) if is_same => Order::Turned,
        (true, false) => Order::Kept,
        (false, true) if signs.any(|s| crossed(s) && s.is_sure()) => Order::Turned,
        _ => Order::Open,
    }
}

/// Each two neighbours of the line, by their places in `numbers`, and whether what belongs to them stayed with them.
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
    (1..line.numbers.len()).map(|b| (b - 1, b, one(b - 1, b))).collect()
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

/// Whether the same one of two people gives, and the other one takes. Each of them stands one time in the line, at these two places.
pub(super) fn people(line: &Text, other: &Text, a: (Span, Span), b: (Span, Span), names: &NameList) -> Order {
    let (Some(here), Some(there)) = (known(line.lang), known(other.lang)) else { return Order::Kept };
    let empty = |text| side(text, Vec::new(), Vec::new(), false);
    match (empty(line).gives(a.0, b.0, names, here), empty(other).gives(a.1, b.1, names, there)) {
        (Some(one), Some(two)) if one != two => Order::Open,
        _ => Order::Kept,
    }
}

/// Whether two translations of one line, both in `lang`, surely say the same about what is open in one of them. Two right ones can have other
/// words for a thing; then nobody knows, and it is no yes.
pub(crate) fn agree(one: &str, two: &str, lang: &str, names: &NameList, open: OpenPlaces) -> bool {
    if one == two {
        return true;
    }
    let (one, two) = (Text::new(one, lang), Text::new(two, lang));
    let Some(known) = known(one.lang).filter(|_| one.lang == two.lang) else { return false };
    let (a, b) = (read(&one, names), read(&two, names));
    let same = |x: &Piece, y: &Piece| x.core.as_ref().zip(y.core.as_ref()).is_some_and(|(x, y)| ears::same(x, y));
    let of_kind = |kind: &str| {
        // A value that stands there two times says nothing about its thing.
        let once = |list: &[Piece]| -> Vec<usize> {
            let is_once = |k: &usize| list[*k].kind == kind && list.iter().filter(|other| other.kind == kind && same(&list[*k], other)).count() == 1;
            (0..list.len()).filter(is_once).collect()
        };
        let (mine, theirs) = (once(&a), once(&b));
        let pairs = mine.iter().filter_map(|x| Some((a[*x].at, b[*theirs.iter().find(|y| same(&a[*x], &b[**y]))?].at)));
        let (here, there): (Vec<Span>, Vec<Span>) = pairs.unzip();
        let is_kept = || judge(&side(&one, here.clone(), Vec::new(), true), &side(&two, there, Vec::new(), true)).iter().all(|(_, _, order)| *order == Order::Kept);
        theirs.len() < 2 || (here.len() == theirs.len() && is_kept())
    };
    let numbers = || KINDS.iter().all(|kind| of_kind(kind));
    let denied = || {
        let of = |text| side(text, Vec::new(), Vec::new(), true).denied(known, false);
        of(&one).zip(of(&two)).is_some_and(|([x, y], [u, v])| compare([&x, &y], [&u, &v], true) == Order::Kept)
    };
    let people = || {
        let at = |list: &[Piece], id: &Option<String>| list.iter().find(|piece| piece.name_id == *id).map(|piece| piece.at);
        let all: Vec<(Span, Span)> = a.iter().filter(|piece| piece.name_id.is_some()).filter_map(|piece| Some((piece.at, at(&b, &piece.name_id)?))).collect();
        all.len() > 1 && all.windows(2).all(|two_of| two_of[0].1 == two_of[1].1 || self::people(&one, &two, two_of[0], two_of[1], names) == Order::Kept)
    };
    (!open.numbers || numbers()) && (!open.denied || denied()) && (!open.people || people())
}
