//! What belongs to what in a line: "60% now and 40% later", "700 for the small one and 900 for the big one", "the paint, not the glue". A
//! translation can have all its numbers and its "not", and the things in each other's place. Only words that are known here in both languages
//! (`data/order.json`), other facts and names that sound alike say it, and only when both things stand at the other number now. What no list
//! knows ("the door and the gate", "the visa and the ticket") changes places without a mark.

use std::collections::{BTreeSet, HashMap, HashSet};
use std::sync::OnceLock;

use madad_core::data::strings;
use madad_core::key_facts::arabic_prefixes;
use madad_core::names::sounds;
use madad_core::text::{Token, fold};
use madad_translate::is_small;
use serde_json::Value;

use super::read::{Span, overlap};
use super::text::Text;
use super::words::lists;

/// Kinds that people put beside a thing. A phone number or a code belongs to nothing here.
pub(super) const KINDS: [&str; 9] = ["amount", "number", "percent", "date", "time", "duration", "weekday", "month", "day"];

/// What is known about a language: a word → the rows of `words` it stands in, and the words that begin the part of the next number.
struct Known {
    rows: HashMap<String, Vec<usize>>,
    weak: Vec<usize>,
    /// The row of the "not".
    not: usize,
    joins: HashSet<String>,
    or: HashSet<String>,
    but: HashSet<String>,
    nots: HashSet<String>,
    alone: HashSet<String>,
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
                not: usize::MAX,
                joins: list("joins"),
                or: list("or"),
                but: list("but"),
                nots: list("nots"),
                alone: list("alone"),
            };
            let weak = strings(&own["weak"]);
            for (row, (name, words)) in own["words"].as_object().into_iter().flatten().enumerate() {
                if weak.contains(name) {
                    known.weak.push(row);
                }
                if name == "not" {
                    known.not = row;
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
    /// A row of words that can stand between the two and belong to neither: "Saturday comes before Sunday"
    Weak(usize),
    Not,
    /// Another fact that stands in both.
    Fact(usize),
    /// "Gate" and "گیٹ"
    Sound(Vec<String>),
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
    /// Where each of them stands.
    places: Vec<(Sign, usize)>,
}

/// A text with its numbers of one kind.
struct Side<'a> {
    text: &'a Text<'a>,
    /// In the order of the line, so not always in the order of this text.
    numbers: Vec<Span>,
    /// Other facts that both texts have, each with its number.
    facts: Vec<(usize, Span)>,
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
            self.add(k, &mut parts[order[cuts.partition_point(|cut| *cut <= k)]], known);
        }
        parts
    }

    /// Word `k` stands in this part.
    fn add(&self, k: usize, part: &mut Part, known: &Known) {
        let word = &self.text.words[k];
        let at = (word.start, word.end);
        let fact = || self.facts.iter().find(|(_, place)| overlap(*place, at));
        let rows = known.rows(&word.word, self.text.lang);
        let signs: Vec<Sign> = if rows.contains(&known.not) {
            vec![Sign::Not]
        } else if let Some((fact, _)) = fact() {
            vec![Sign::Fact(*fact)]
        } else if !rows.is_empty() {
            rows.into_iter().map(|row| if known.weak.contains(&row) { Sign::Weak(row) } else { Sign::Row(row) }).collect()
        } else if self.is_thing(word, known) {
            // السباك is والسباك too, and لخالد is خالد.
            let bare = arabic_prefixes(&word.word).into_iter().filter(|_| self.text.lang == "ar").map(|(_, rest)| rest.to_string());
            bare.map(|rest| sounds(&rest)).chain([sounds(&word.text)]).map(Sign::Sound).collect()
        } else {
            Vec::new()
        };
        part.places.extend(signs.iter().map(|sign| (sign.clone(), at.0)));
        part.signs.extend(signs);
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
        parts.iter().all(|part| !part.signs.is_empty()).then_some(parts)
    }

    fn is_between(&self, a: usize, b: usize, at: usize) -> bool {
        self.numbers[a].min(self.numbers[b]).1 <= at && at < self.numbers[a].max(self.numbers[b]).0
    }

    /// "500 not 900", "not 500 but 900"
    fn has_not(&self, a: usize, b: usize, known: &Known) -> bool {
        self.between(a, b).iter().any(|word| known.nots.contains(&word.word) || known.but.contains(&word.word))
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

/// Two parts of a line beside the two that should be the same in the other text.
struct Beside<'a> {
    /// What stood at the first one and stands at the second one now.
    there: Vec<&'a Sign>,
    /// What stood at the second one and stands at the first one now.
    back: Vec<&'a Sign>,
    /// A sure sign stayed.
    is_kept: bool,
}

impl<'a> Beside<'a> {
    fn new([x, y]: [&'a Part; 2], [u, v]: [&Part; 2]) -> Self {
        let only = |one: &Part, two: &Part, sign: &Sign| one.signs.contains(sign) && !two.signs.contains(sign);
        let there = x.signs.iter().filter(|s| only(x, y, s) && only(v, u, s)).collect();
        let back = y.signs.iter().filter(|s| only(y, x, s) && only(u, v, s)).collect();
        let is_kept = x.signs.iter().any(|s| s.is_sure() && only(x, y, s) && only(u, v, s)) || y.signs.iter().any(|s| s.is_sure() && only(y, x, s) && only(v, u, s));
        Self { there, back, is_kept }
    }

    fn all(&self) -> impl Iterator<Item = &'a Sign> {
        self.there.iter().chain(&self.back).copied()
    }

    /// Whether two things have changed places. Each has to stand at the other one now: "today" alone goes to the other end of a sentence in
    /// many a right translation. What stayed does not count: "now" and "later" are where they were when Khalid and Fahad have changed places.
    fn is_turned(&self) -> bool {
        !self.there.is_empty() && !self.back.is_empty() && self.all().any(Sign::is_sure)
    }
}

fn side<'a>(text: &'a Text<'a>, numbers: Vec<Span>, facts: Vec<Span>) -> Side<'a> {
    Side { text, numbers, facts: facts.into_iter().enumerate().collect() }
}

fn two(list: &[(Span, Span)]) -> (Vec<Span>, Vec<Span>) {
    list.iter().copied().unzip()
}

/// The numbers of the line, two and two, that have each other's things in the translation. `numbers`: two or more of one kind, each with its
/// place in both, in the order of the line. `facts`: the others that both have. Every two, and not only neighbours: between the small one and
/// the big one can stand another.
pub(super) fn turned(line: &Text, other: &Text, numbers: &[(Span, Span)], facts: &[(Span, Span)]) -> Vec<(usize, usize)> {
    let (Some(here), Some(there)) = (known(line.lang), known(other.lang)) else { return Vec::new() };
    let ((a, b), (c, d)) = (two(numbers), two(facts));
    let (line, other) = (side(line, a, c), side(other, b, d));
    let (mine, theirs) = (line.parts(here), other.parts(there));
    let is_open = |a: usize, b: usize| !line.is_one_thing(a, b, here) && !other.is_choice(a, b, there);
    let pairs = (1..numbers.len()).flat_map(|b| (0..b).map(move |a| (a, b)));
    let is_turned = |a: usize, b: usize| {
        let beside = Beside::new([&mine[a], &mine[b]], [&theirs[a], &theirs[b]]);
        // "Today we need 5 chairs and 3 tables for Khalid": two that stand outside can both go to the other end. One has to stand between.
        let is_between = |side: &Side, parts: &[Part]| {
            let is_there = |sign: &Sign| [a, b].iter().any(|n| parts[*n].places.iter().any(|(of, at)| of == sign && side.is_between(a, b, *at)));
            beside.all().any(is_there)
        };
        // "15, not 50": the "not" has nobody who comes back for it. It has to stand between the two, or a "but" does.
        let is_other_not = || !beside.is_kept && beside.all().any(|sign| *sign == Sign::Not) && (line.has_not(a, b, here) || other.has_not(a, b, there));
        (beside.is_turned() && is_between(&line, &mine) && is_between(&other, &theirs)) || is_other_not()
    };
    pairs.filter(|(a, b)| is_open(*a, *b) && is_turned(*a, *b)).collect()
}

/// Whether the "not" of "the paint, not the glue" stands at the paint now.
pub(super) fn is_other_denied(line: &Text, other: &Text, facts: &[(Span, Span)]) -> bool {
    let (Some(here), Some(there)) = (known(line.lang), known(other.lang)) else { return false };
    let (a, b) = two(facts);
    let both = side(line, Vec::new(), a).denied(here, true).zip(side(other, Vec::new(), b).denied(there, false));
    both.is_some_and(|([x, y], [u, v])| Beside::new([&x, &y], [&u, &v]).is_turned())
}
