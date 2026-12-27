//! A line against its translation: where it says each fact, what it left out or changed, and what nobody said.

use std::collections::{BTreeMap, HashMap};
use std::sync::{Arc, OnceLock};

use madad_core::key_facts::Fact as Core;
use madad_core::names::NameList;
use madad_core::value::py_mod;
use serde_json::Value;

use super::order::{self, Order};
use super::read::{Piece, Span, counts_nothing, overlap, read, soft_facts};
use super::text::{Text, has_lists};
use super::words::{Phrases, lists};
use super::{InTranslation, OpenPlaces, ears, say, value};
use crate::record::{Fact, Place, Reading, State};

/// What a line says by itself, read when it is asked for. All its translations share it.
pub(crate) struct Spoken {
    text: String,
    lang: String,
    /// See [`soft_facts`].
    soft: OnceLock<Vec<Span>>,
    /// Its facts, also those inside a "not".
    pieces: OnceLock<Vec<Piece>>,
}

impl Spoken {
    pub(super) fn new(line: &str, lang: &str) -> Self {
        Spoken { text: line.to_string(), lang: lang.to_string(), soft: OnceLock::new(), pieces: OnceLock::new() }
    }

    pub(super) fn known(line: &str, lang: &str, soft: Vec<Span>, pieces: Vec<Piece>) -> Self {
        Spoken { soft: soft.into(), pieces: pieces.into(), ..Spoken::new(line, lang) }
    }

    pub fn is(&self, line: &str, lang: &str) -> bool {
        self.text == line && self.lang == lang
    }
}

/// A line beside a translation. The facts of a line change their state many times while its words stay, and to read the words is nearly
/// all the work: that is done once here.
pub(crate) struct Beside {
    line: Arc<Spoken>,
    other: String,
    to: String,
    /// The facts of the translation.
    said: Vec<Piece>,
    /// What the translation turns round, in the line and in it.
    turned: Vec<(Span, Span)>,
}

impl Beside {
    /// `known`: lines that were read. When this one is among them, it is not read again.
    pub fn new<'k>(line: &str, from: &str, translation: &str, to: &str, names: &NameList, known: impl IntoIterator<Item = &'k Arc<Spoken>>) -> Self {
        let same = known.into_iter().find(|one| one.is(line, from));
        let line = same.map_or_else(|| Arc::new(Spoken::new(line, from)), Arc::clone);
        let other = Text::new(translation, to);
        let turned = ears::turned_limits(&Text::new(&line.text, &line.lang), &other);
        Beside { said: read(&other, names), turned, other: translation.to_string(), to: to.to_string(), line }
    }

    pub fn is(&self, line: &str, from: &str, translation: &str, to: &str) -> bool {
        self.other == translation && self.line.is(line, from) && self.to == to
    }

    pub fn line(&self) -> &Arc<Spoken> {
        &self.line
    }

    /// See [`super::translated`].
    pub fn translated(&self, facts: &[Fact], names: &NameList) -> InTranslation {
        let line = Text::new(&self.line.text, &self.line.lang);
        let mut check = Check {
            spare: vec![true; self.said.len()],
            out: InTranslation { places: vec![None; facts.len()], doubt: Vec::new(), keep: Vec::new(), open: OpenPlaces::default() },
            soft: self.soft_places(&line, facts),
            clock: Vec::new(),
            other: Text::new(&self.other, &self.to),
            line,
            facts,
            beside: self,
            said: &self.said,
            names,
        };
        check.open_questions();
        check.values();
        check.answers();
        check.nots();
        check.listed_names();
        check.nobody_said();
        check.limits();
        check.things();
        check.done()
    }

    fn soft_places(&self, line: &Text, facts: &[Fact]) -> Vec<bool> {
        if facts.is_empty() {
            return Vec::new();
        }
        let soft = self.line.soft.get_or_init(|| soft_facts(line));
        let is_soft = |at: Span| soft.iter().any(|f| overlap(*f, at));
        facts.iter().map(|f| line.span(f.in_shown).is_some_and(is_soft)).collect()
    }
}

/// See [`super::is_same_to_translate`]. Every field that this file reads stands here.
pub(super) fn is_same(a: &Fact, b: &Fact) -> bool {
    let asks = |fact: &Fact| fact.state == State::Ask;
    a.kind == b.kind
        && a.in_shown == b.in_shown
        && a.value == b.value
        && a.unit == b.unit
        && a.two_meanings == b.two_meanings
        && a.also == b.also
        && a.name_id == b.name_id
        && asks(a) == asks(b)
        && (!asks(a) || a.readings == b.readings)
}

struct Check<'a> {
    line: Text<'a>,
    other: Text<'a>,
    facts: &'a [Fact],
    said: &'a [Piece],
    beside: &'a Beside,
    names: &'a NameList,
    /// What the translation says and no fact has asked for yet.
    spare: Vec<bool>,
    soft: Vec<bool>,
    /// Times that stand for a prayer.
    clock: Vec<usize>,
    out: InTranslation,
}

/// The groups of the shared rules: two facts of one group stand for each other.
fn group(kind: &str) -> u8 {
    match kind {
        "amount" | "number" | "percent" | "duration" | "time" | "date" | "code" => 1,
        "month" | "weekday" | "day" | "prayer" | "event" => 2,
        "per" => 3,
        _ => 0,
    }
}

fn is_null(value: Option<&Value>) -> bool {
    value.is_some_and(Value::is_null)
}

impl Check<'_> {
    /// Fact `k` stands at this place.
    fn found(&mut self, k: usize, at: Span) {
        self.out.places[k] = Some(self.other.place(at));
    }

    /// The translation says something else than fact `k` here.
    fn differs(&mut self, k: usize, at: Span) {
        let place = self.other.place(at);
        if place[0] < place[1] {
            self.out.doubt.push((Some(k), place));
        }
        let words = self.words_to_keep(k);
        if !words.is_empty() && !self.out.keep.contains(&words) {
            self.out.keep.push(words);
        }
    }

    /// The words of the fact in the line.
    fn words_to_keep(&self, k: usize) -> String {
        self.line.span(self.facts[k].in_shown).map(|at| self.line.slice(at)).unwrap_or_default()
    }

    /// Fact `k` is not there at all: the doubt covers the word it would change.
    fn left_out(&mut self, k: usize) {
        if !has_lists(self.other.lang) {
            return; // the words of that language are not known here
        }
        let at = self.same_distance(k).unwrap_or((0, self.other.chars.len()));
        self.differs(k, at);
    }

    fn is_free(&self, at: Span) -> bool {
        !self.said.iter().any(|p| overlap(p.at, at))
    }

    /// The word that is as far into the translation as the fact is into the line; one without a fact when there is one.
    fn same_distance(&self, k: usize) -> Option<Span> {
        let words = &self.other.words;
        let here = self.line.words_at(self.line.span(self.facts[k].in_shown)?).0;
        let near = here * words.len() / self.line.words.len().max(1);
        let word = |n: usize| (words[n].start, words[n].end);
        let best = (0..words.len()).min_by_key(|n| (!self.is_free(word(*n)), n.abs_diff(near)))?;
        Some(self.other.whole(word(best)))
    }

    // ---- "15% or 50%?"

    /// Both readings of an open question must stand there.
    fn open_questions(&mut self) {
        for k in 0..self.facts.len() {
            let fact = &self.facts[k];
            if fact.state != State::Ask || fact.readings.len() < 2 {
                continue;
            }
            let Some((a, b)) = say::choice(&fact.kind, &fact.readings) else { continue };
            let not = |r: &Reading| r.kind.as_ref().unwrap_or(&fact.kind) == "not";
            if fact.kind == "not" {
                continue;
            }
            // "Fifty" or "not fifty": only the fifty is looked for here
            let (one, two) = (self.reading_at(k, a), if not(b) { self.reading_at(k, a) } else { self.reading_at(k, b) });
            let place = match (one, two) {
                (Some(a), Some(b)) => Ok((a.0.min(b.0), a.1.max(b.1))),
                (one, two) => Err(one.or(two)),
            };
            // "9, 7,000 rupees or 97,000 rupees?" begins before the first value.
            let place = self.whole_question(k).map_or(place, Ok);
            for n in 0..self.said.len() {
                let at = self.said[n].at;
                let near = place.map_or_else(|one| one.is_some_and(|o| overlap(o, at)), |p| overlap(p, at));
                self.spare[n] &= !near;
            }
            match place {
                Ok(at) => {
                    let end = self.other.chars[at.1..].iter().take_while(|c| matches!(c, '?' | '؟' | ' ')).count();
                    let marks = self.other.slice((at.1, at.1 + end)).trim_end().chars().count();
                    self.found(k, (at.0, at.1 + marks));
                }
                Err(Some(one)) => {
                    self.found(k, one);
                    self.differs(k, one);
                }
                Err(None) => match (0..self.said.len())
                    .find(|n| self.spare[*n] && group(&self.said[*n].kind) > 0 && group(&self.said[*n].kind) == group(&fact.kind))
                {
                    Some(n) => {
                        self.spare[n] = false;
                        self.found(k, self.said[n].at);
                        self.differs(k, self.said[n].at);
                    }
                    None => self.left_out(k),
                },
            }
        }
    }

    /// Where one reading stands: as a value, or in its own words.
    fn reading_at(&self, k: usize, reading: &crate::record::Reading) -> Option<Span> {
        let kind = reading.kind.as_deref().unwrap_or(&self.facts[k].kind);
        let core = reading.value.as_ref().and_then(|v| value::to_core(kind, v, reading.unit.as_deref()));
        let by_value = |p: &Piece| match (&core, &p.core) {
            (Some(a), Some(b)) => kind != "not" && ears::same(a, b),
            _ => p.kind == kind && p.value.is_some() && p.value == reading.value,
        };
        let piece = (0..self.said.len()).find(|n| self.spare[*n] && by_value(&self.said[*n]));
        piece.map(|n| self.said[n].at)
    }

    fn whole_question(&self, k: usize) -> Option<Span> {
        let words: Vec<char> = say::either(&self.facts[k].kind, &self.facts[k].readings, self.other.lang)?.chars().collect();
        let from = self.other.chars.windows(words.len().max(1)).position(|w| w == words)?;
        Some((from, from + words.len()))
    }

    // ---- values

    fn values(&mut self) {
        let open = |f: &Fact| f.state == State::Ask || is_null(f.value.as_ref());
        // "Not 50%" may be one fact, a "not". The translation has to say its 50% as well.
        let nots = self.facts.iter().enumerate().filter(|(_, f)| f.kind == "not" && !open(f));
        let nots: Vec<(usize, Span)> = nots.filter_map(|(k, f)| Some((k, self.line.span(f.in_shown)?))).collect();
        let is_in = |p: &Piece| nots.iter().find(|(_, at)| at.0 <= p.at.0 && p.at.1 <= at.1).map(|(k, _)| *k);
        let inside: Vec<(usize, Core)> = if nots.is_empty() {
            Vec::new()
        } else {
            let pieces = self.beside.line.pieces.get_or_init(|| read(&self.line, self.names));
            pieces.iter().filter_map(|p| Some((is_in(p)?, p.core.clone()?))).collect()
        };
        for g in 1..=3 {
            let mut mine: Vec<(usize, Option<Core>)> = (0..self.facts.len())
                .filter(|k| group(&self.facts[*k].kind) == g && !open(&self.facts[*k]))
                .map(|k| (k, value::whole(&self.facts[k]).map(|c| ears::decided(c, &self.line.read, self.line.lang))))
                .collect();
            mine.extend(inside.iter().filter(|(_, core)| group(&core.kind) == g).map(|(k, core)| (*k, Some(core.clone()))));
            mine.sort_by_key(|(k, _)| *k);
            let theirs: Vec<usize> = (0..self.said.len()).filter(|n| self.spare[*n] && group(&self.said[*n].kind) == g).collect();
            self.one_group(mine, theirs);
        }
    }

    fn one_group(&mut self, mine: Vec<(usize, Option<Core>)>, theirs: Vec<usize>) {
        let (known, unknown): (Vec<_>, Vec<_>) = mine.into_iter().partition(|(_, core)| core.is_some());
        let (mine, a): (Vec<usize>, Vec<Core>) = known.into_iter().filter_map(|(k, core)| Some((k, core?))).unzip();
        let (theirs, b): (Vec<usize>, Vec<Core>) = theirs.into_iter().filter_map(|n| Some((n, self.said[n].core.clone()?))).unzip();
        let hours = Hours {
            mine: mine.iter().map(|k| self.line.span(self.facts[*k].in_shown).is_some_and(|at| plain_hour(&self.line, at))).collect(),
            theirs: theirs.iter().map(|n| plain_hour(&self.other, self.said[*n].at)).collect(),
        };
        let alone = |i: usize, j: usize| match a[i].kind.as_str() {
            "number" => self.line.span(self.facts[mine[i]].in_shown).is_some_and(|at| counts_nothing(&self.line, at)),
            _ => counts_nothing(&self.other, self.said[theirs[j]].at),
        };
        let mut both = Both { a: &a, b: &b, pairs: BTreeMap::new() };
        both.anywhere(&hours, alone);
        let left = both.left();
        let mut wrong: Vec<(usize, usize)> = left.differ;
        for (i, j) in both.pairs.iter().map(|(i, j)| (*i, *j)).chain(wrong.iter().copied()) {
            self.spare[theirs[j]] = false;
            self.found(mine[i], self.said[theirs[j]].at);
        }
        let mut gone = left.gone;
        // The same value at a place it may not have: two percents changed places, and both are wrong.
        gone.retain(|i| {
            let Some(j) = (0..b.len()).find(|j| self.spare[theirs[*j]] && ears::one_kind(&a[*i], &b[*j]) && ears::same(&a[*i], &b[*j]))
            else {
                return true;
            };
            self.spare[theirs[j]] = false;
            self.found(mine[*i], self.said[theirs[j]].at);
            wrong.push((*i, j));
            wrong.extend(
                both.pairs.iter().filter(|(x, y)| (**x < *i) != (**y < j) && ears::one_kind(&a[**x], &a[*i])).map(|(x, y)| (*x, *y)),
            );
            false
        });
        for (i, j) in wrong {
            self.differs(mine[i], self.said[theirs[j]].at);
        }
        for (k, _) in unknown {
            // Heard, but not as a number: what the translation has for it cannot be compared.
            if let Some(n) = theirs.iter().find(|n| self.spare[**n] && self.said[**n].kind == self.facts[k].kind) {
                self.spare[*n] = false;
                self.found(k, self.said[*n].at);
            }
        }
        for k in gone.into_iter().map(|i| mine[i]) {
            if !(self.soft[k] || self.clock_for_prayer(k) || self.other_words(k)) {
                self.left_out(k);
            }
        }
    }

    /// A plain hour or a month that the shared reader leaves out in this language: "at two", "before March".
    fn other_words(&mut self, k: usize) -> bool {
        if self.facts[k].kind == "day" {
            return self.two_days(k);
        }
        let (fact, lists) = (&self.facts[k], lists());
        let words = &self.other.words;
        let number = |name: &str| fact.value.as_ref().and_then(|v| if name.is_empty() { v.as_u64() } else { v.get(name)?.as_u64() });
        let at = match fact.kind.as_str() {
            "time" => number("min").filter(|m| m % 60 == 0).and_then(|m| {
                let hour = if m == 0 { 12 } else { m / 60 };
                (0..words.len()).find(|n| {
                    lists.hours.get(&words[*n].word).is_some_and(|h| u64::from(*h) == hour) && beside_clock(&self.other, (*n, *n + 1))
                })
            }),
            "month" => (0..words.len()).find(|n| lists.months.get(&words[*n].word).is_some_and(|m| Some(u64::from(*m)) == number(""))),
            _ => None,
        };
        let Some(at) = at.map(|n| self.other.whole((words[n].start, words[n].end))) else { return false };
        self.found(k, at);
        true
    }

    /// "In two days" for پرسوں and for "the day after tomorrow", and "two days ago" when it was before today.
    fn two_days(&mut self, k: usize) -> bool {
        let Some(day) = value::whole(&self.facts[k]).map(|c| ears::decided(c, &self.line.read, self.line.lang)) else { return false };
        let may_be = |name: &str| day.value.as_str() == Some(name) || day.two_meanings.iter().any(|other| other == name);
        let (ahead, back) = (may_be("day after tomorrow"), may_be("day before yesterday"));
        let is_two = |p: &Piece| p.kind == "duration" && p.unit.as_deref() == Some("day") && p.number() == Some(2.0);
        let two = (0..self.said.len()).filter(|n| self.spare[*n] && is_two(&self.said[*n])).find_map(|n| Some((n, self.is_ahead(self.said[n].at)?)));
        let Some((n, is_ahead)) = two.filter(|_| ahead || back) else { return false };
        self.spare[n] = false;
        self.found(k, self.said[n].at);
        if !(if is_ahead { ahead } else { back }) {
            self.differs(k, self.said[n].at);
        }
        true
    }

    /// On which side of today a number of days is. `None`: it is only how long something takes.
    fn is_ahead(&self, at: Span) -> Option<bool> {
        let (words, lists) = (&self.other.words, lists().of(self.other.lang));
        let (from, to) = self.other.words_at(at);
        let beside = |before: &Phrases<()>, after: &Phrases<()>| before.before(words, from).is_some() || after.at(words, to).is_some();
        let is_back = beside(&lists.back_before, &lists.back_after);
        (is_back || beside(&lists.ahead_before, &lists.ahead_after)).then_some(!is_back)
    }

    /// "After Maghrib" may come back as its time in both cities. One time alone is a guess.
    fn clock_for_prayer(&mut self, k: usize) -> bool {
        let times: Vec<usize> =
            (0..self.said.len()).filter(|n| self.said[*n].kind == "time" && (self.spare[*n] || self.clock.contains(n))).collect();
        let (Some(first), Some(last)) = (times.first(), times.last()) else { return false };
        if self.facts[k].kind != "prayer" || times.len() < 2 {
            return false;
        }
        self.found(k, (self.said[*first].at.0, self.said[*last].at.1));
        for n in &times {
            self.spare[*n] = false;
        }
        self.clock = times;
        true
    }

    // ---- yes, no, not

    fn answers(&mut self) {
        let strict = self.said.iter().position(|p| p.kind == "yesno");
        let there = strict.map(|n| (self.said[n].value.clone(), self.said[n].at));
        let fact = (0..self.facts.len()).find(|k| self.facts[*k].kind == "yesno" && self.facts[*k].state != State::Ask);
        let Some(k) = fact.filter(|k| !is_null(self.facts[*k].value.as_ref())) else {
            if let (Some(n), Some((Some(value), at))) = (strict, there)
                && self.spare[n]
            {
                self.spare[n] = false;
                let value = value.as_str().unwrap_or_default().to_string();
                let line_says = loose_answers(&self.line).iter().any(|(v, _)| *v == value)
                    || (value != "yes" && self.line_denies())
                    || (praise(&self.other).contains(&at) && !praise(&self.line).is_empty());
                if !line_says {
                    self.nobody(at);
                }
            }
            return;
        };
        if let Some(n) = strict {
            self.spare[n] = false;
        }
        let wanted = self.facts[k].value.as_ref().and_then(Value::as_str).unwrap_or_default().to_string();
        let loose = loose_answers(&self.other);
        let mut places = there.iter().map(|(v, at)| (v.as_ref().and_then(Value::as_str).unwrap_or_default(), *at));
        let found = places.find(|(v, _)| *v == wanted).or_else(|| loose.iter().copied().find(|(v, _)| *v == wanted && there.is_none()));
        let not = self.said.iter().find(|p| p.kind == "not").map(|p| p.at).filter(|_| wanted == "no" && there.is_none());
        let heard = self.line.span(self.facts[k].in_shown);
        let praised = || praise(&self.other).first().copied().filter(|_| heard.is_some_and(|at| praise(&self.line).contains(&at)));
        match (found.map(|(_, at)| at).or(not).or_else(praised), there) {
            (Some(at), _) => {
                for n in 0..self.said.len() {
                    self.spare[n] &= !overlap(self.said[n].at, at); // the "no" of "no problem"
                }
                self.found(k, at);
            }
            (None, Some((_, at))) => {
                self.found(k, at);
                self.differs(k, at);
            }
            (None, None) => match loose.first() {
                Some((_, at)) if wanted != "no" => self.differs(k, *at),
                _ => self.left_out(k),
            },
        }
    }

    /// The line itself says no in some way.
    fn line_denies(&self) -> bool {
        self.facts.iter().any(|f| {
            !is_null(f.value.as_ref())
                && (f.kind == "not" || (f.kind == "yesno" && f.value.as_ref().and_then(Value::as_str) != Some("yes")))
        })
    }

    /// Whether a "not" was lost or made up is decided in services/madad-translate, which looks at the whole text. Here it only
    /// gets its place, when there is one on each side. That crate cannot read a line in a language without lists, so each "not" of
    /// its translation is one that nobody can find there.
    fn nots(&mut self) {
        let mine: Vec<usize> = (0..self.facts.len()).filter(|k| self.facts[*k].kind == "not").collect();
        let theirs: Vec<usize> = (0..self.said.len()).filter(|n| self.said[*n].kind == "not").collect();
        if let ([k], [n]) = (&mine[..], &theirs[..])
            && self.spare[*n]
            && self.facts[*k].state != State::Ask
            && !is_null(self.facts[*k].value.as_ref())
        {
            self.found(*k, self.said[*n].at);
        }
        for n in theirs {
            if self.spare[n] && !has_lists(self.line.lang) {
                self.nobody(self.said[n].at);
            }
            self.spare[n] = false;
        }
    }

    // ---- names

    /// A name of the list is missing only when the list can write it in the letters of this language.
    fn listed_names(&mut self) {
        for k in (0..self.facts.len()).filter(|k| self.facts[*k].kind == "name" && self.facts[*k].state != State::Ask) {
            let fact = &self.facts[k];
            if is_null(fact.value.as_ref()) {
                continue;
            }
            let words = self.line.span(fact.in_shown).map(|s| self.line.slice(s)).unwrap_or_default();
            let same = |p: &Piece| match (&p.name_id, &fact.name_id) {
                (Some(a), Some(b)) => a == b,
                _ => value::alike(&self.other.slice(p.at), &words),
            };
            let names = |n: &usize| self.said[*n].kind == "name";
            let all: Vec<usize> = (0..self.said.len()).filter(names).filter(|n| same(&self.said[*n])).collect();
            if let Some(n) = all.iter().find(|n| self.spare[**n]).or(all.last()).copied() {
                self.spare[n] = false;
                self.found(k, self.said[n].at);
                continue;
            }
            let Some(id) = &fact.name_id else { continue };
            if !has_lists(self.other.lang) || !self.names.has_form(id, self.other.lang) {
                continue;
            }
            let known = |p: &Piece| p.name_id.is_some() && self.facts.iter().any(|f| f.name_id == p.name_id);
            match (0..self.said.len()).filter(names).find(|n| self.spare[*n] && !known(&self.said[*n])) {
                Some(n) => {
                    self.spare[n] = false;
                    self.found(k, self.said[n].at);
                    self.differs(k, self.said[n].at);
                }
                None => self.left_out(k),
            }
        }
    }

    // ---- what nobody said

    /// It stands in the translation, and the line does not show it. Of a line in a language without lists only the digits can be
    /// read: "7,000 euros" for "neuf mille euros" gets its mark here, and so does the right 9,000, because nobody can tell them
    /// apart.
    fn nobody(&mut self, at: Span) {
        self.out.doubt.push((None, self.other.place(at)));
    }

    fn nobody_said(&mut self) {
        for n in 0..self.said.len() {
            let piece = &self.said[n];
            let month = piece.value.as_ref().and_then(Value::as_u64).filter(|_| piece.kind == "month");
            let said =
                month.is_some_and(|m| self.line.words.iter().any(|w| lists().months.get(&w.word).is_some_and(|x| u64::from(*x) == m)));
            if self.spare[n] && !said && group(&piece.kind) > 0 && !piece.core.as_ref().is_some_and(|c| c.soft) {
                self.nobody(piece.at);
            }
        }
    }

    /// No fact is wrong where a limit is turned round, so the doubt belongs to none.
    fn limits(&mut self) {
        for (here, there) in &self.beside.turned {
            self.out.keep.push(self.line.slice(self.line.whole(*here)));
            self.nobody(self.other.whole(*there));
        }
    }

    /// The things that two numbers of one kind belong to: see [`order`].
    fn things(&mut self) {
        if !has_lists(self.line.lang) || !has_lists(self.other.lang) {
            return;
        }
        let both = |k: usize| {
            let fact = &self.facts[k];
            let is_open = fact.state == State::Ask || is_null(fact.value.as_ref()) || self.out.doubt.iter().any(|(of, _)| *of == Some(k));
            if is_open {
                return None;
            }
            Some((k, self.line.span(fact.in_shown)?, self.other.span(self.out.places[k]?)?))
        };
        let known: Vec<(usize, Span, Span)> = (0..self.facts.len()).filter_map(both).collect();
        for kind in order::KINDS {
            let (numbers, others): (Vec<_>, Vec<_>) = known.iter().partition(|(k, ..)| self.facts[*k].kind == kind);
            if numbers.len() < 2 {
                continue;
            }
            let places = |list: &[(usize, Span, Span)]| list.iter().map(|(_, here, there)| (*here, *there)).collect::<Vec<_>>();
            for (a, b, order) in order::beside(&self.line, &self.other, &places(&numbers), &places(&others)) {
                let (a, b) = (numbers[a], numbers[b]);
                match order {
                    _ if value::same(&self.facts[a.0], &self.facts[b.0]) => {}
                    Order::Kept => {}
                    Order::Open => self.out.open.numbers = true,
                    Order::Turned => [a, b].iter().for_each(|(k, _, there)| self.differs(*k, *there)),
                }
            }
        }
        let places: Vec<(Span, Span)> = known.iter().map(|(_, here, there)| (*here, *there)).collect();
        match order::denied(&self.line, &self.other, &places) {
            Some(Order::Turned) => self.nobody((0, self.other.chars.len())),
            Some(Order::Open) => self.out.open.denied = true,
            _ => {}
        }
        // A name that stands there two times can be a giver and a taker.
        let is_name = |k: usize| self.facts[k].kind == "name" && self.facts[k].name_id.is_some();
        let is_once = |k: usize| self.facts.iter().filter(|fact| fact.kind == "name" && fact.name_id == self.facts[k].name_id).count() == 1;
        let names: Vec<(Span, Span)> = known.iter().filter(|(k, ..)| is_name(*k) && is_once(*k)).map(|(_, here, there)| (*here, *there)).collect();
        let is_kept = |two: &[(Span, Span)]| order::people(&self.line, &self.other, two[0], two[1], self.names) == Order::Kept;
        self.out.open.people = !names.windows(2).all(is_kept);
    }

    fn done(self) -> InTranslation {
        let mut out = self.out;
        out.doubt.sort_by_key(|(_, at): &(Option<usize>, Place)| *at);
        out.doubt.dedup();
        out
    }
}

/// Which numbers can be an hour, by the word beside them.
struct Hours {
    mine: Vec<bool>,
    theirs: Vec<bool>,
}

/// "at 3", "تین سے", or nothing more behind it: "3 or 4".
fn plain_hour(text: &Text, at: Span) -> bool {
    counts_nothing(text, at) || beside_clock(text, text.words_at(at))
}

fn beside_clock(text: &Text, (from, to): (usize, usize)) -> bool {
    let word = |k: Option<usize>| k.and_then(|k| text.words.get(k)).map(|w| w.word.as_str());
    let lists = lists();
    word(from.checked_sub(1)).is_some_and(|w| lists.hour_before.contains(w)) || word(Some(to)).is_some_and(|w| lists.hour_after.contains(w))
}

/// The facts of one group in the line and in its translation, matched wherever they stand: Urdu puts the days before the price
/// where English puts them behind it. Only facts of the same kind and unit keep their order.
struct Both<'a> {
    a: &'a [Core],
    b: &'a [Core],
    pairs: BTreeMap<usize, usize>,
}

struct Left {
    differ: Vec<(usize, usize)>,
    gone: Vec<usize>,
}

impl Both<'_> {
    fn anywhere(&mut self, hours: &Hours, alone: impl Fn(usize, usize) -> bool) {
        let (a, b) = (self.a, self.b);
        let hour = |time: &Core, number: &Core| {
            let full = |v: &Core, by: f64| v.value.num().map(|v| py_mod(v * by, 720.0));
            let on_the_clock = number.value.num().is_some_and(|v| (1.0..=12.0).contains(&v));
            time.kind == "time" && number.kind == "number" && on_the_clock && full(time, 1.0) == full(number, 60.0)
        };
        // The hours first, so that "at three" is not taken for the three chairs.
        self.in_order(|kind| kind == "time");
        self.match_all(|i, j| (hours.theirs[j] && hour(&a[i], &b[j])) || (hours.mine[i] && hour(&b[j], &a[i])));
        self.in_order(|kind| kind != "time");
        // "15,000" for "15,000 rupees", but only when one text has a plain number more and the other an amount more: "12 people
        // for 3 days" is not "3 people for 12 days".
        let mut more: HashMap<String, i64> = HashMap::new();
        for (_, fact) in a.iter().enumerate().filter(|(i, _)| !self.pairs.contains_key(i)) {
            *more.entry(fact.kind.clone()).or_default() += 1;
        }
        let taken: Vec<usize> = self.pairs.values().copied().collect();
        for (_, fact) in b.iter().enumerate().filter(|(j, _)| !taken.contains(j)) {
            *more.entry(fact.kind.clone()).or_default() -= 1;
        }
        let count = |more: &HashMap<String, i64>, kind: &str| more.get(kind).copied().unwrap_or_default();
        for (i, mine) in a.iter().enumerate() {
            for (j, theirs) in b.iter().enumerate() {
                let (x, y) = (&mine.kind, &theirs.kind);
                let percent = matches!((x.as_str(), y.as_str()), ("number", "percent") | ("percent", "number"));
                let fits = if percent { mine.value == theirs.value && alone(i, j) } else { ears::same(mine, theirs) };
                let allowed = x == y || (count(&more, x) >= 1 && count(&more, y) <= -1);
                if self.free(i, j) && fits && allowed {
                    self.pairs.insert(i, j);
                    if x != y {
                        *more.entry(x.clone()).or_default() -= 1;
                        *more.entry(y.clone()).or_default() += 1;
                    }
                }
            }
        }
    }

    fn match_all(&mut self, fits: impl Fn(usize, usize) -> bool) {
        for i in 0..self.a.len() {
            for j in 0..self.b.len() {
                if self.free(i, j) && fits(i, j) {
                    self.pairs.insert(i, j);
                }
            }
        }
    }

    /// Neither has a partner, and together they would not swap the places of two of one kind and unit.
    fn free(&self, i: usize, j: usize) -> bool {
        let swaps = |(k, l): (&usize, &usize)| {
            (i < *k) != (j < *l) && (ears::one_kind(&self.a[i], &self.a[*k]) || ears::one_kind(&self.b[j], &self.b[*l]))
        };
        !self.pairs.contains_key(&i) && self.pairs.values().all(|l| *l != j) && !self.pairs.iter().any(swaps)
    }

    /// The longest row of equal facts for each kind and unit, both sides in their order.
    fn in_order(&mut self, wanted: impl Fn(&str) -> bool) {
        let mut seen = vec![false; self.a.len()];
        for i in 0..self.a.len() {
            if seen[i] || !wanted(&self.a[i].kind) {
                continue;
            }
            let of_kind = |list: &[Core]| -> Vec<usize> { (0..list.len()).filter(|k| ears::one_kind(&self.a[i], &list[*k])).collect() };
            let (mut mine, mut theirs) = (of_kind(self.a), of_kind(self.b));
            mine.iter().for_each(|k| seen[*k] = true);
            mine.retain(|k| !self.pairs.contains_key(k));
            theirs.retain(|l| self.pairs.values().all(|x| x != l));
            let same: Vec<Vec<bool>> = mine.iter().map(|k| theirs.iter().map(|l| ears::same(&self.a[*k], &self.b[*l])).collect()).collect();
            self.pairs.extend(longest_row(&same).into_iter().map(|(x, y)| (mine[x], theirs[y])));
        }
    }

    /// The facts without a partner, beside the one that most likely took their place: the same kind and unit between the same
    /// neighbours, then the same kind, then a plain number.
    fn left(&self) -> Left {
        let (a, b) = (self.a, self.b);
        let mut gone: Vec<usize> = (0..a.len()).filter(|i| !self.pairs.contains_key(i)).collect();
        let mut new: Vec<usize> = (0..b.len()).filter(|j| self.pairs.values().all(|l| l != j)).collect();
        let part = |list: &[Core], matched: &mut dyn Iterator<Item = usize>, at: usize| {
            matched.filter(|k| *k < at && ears::one_kind(&list[*k], &list[at])).count()
        };
        let between = |i: usize, j: usize| part(a, &mut self.pairs.keys().copied(), i) == part(b, &mut self.pairs.values().copied(), j);
        let one_number = |i: usize, j: usize| group(&a[i].kind) != 1 || a[i].kind == "number" || b[j].kind == "number";
        let rules: [&dyn Fn(usize, usize) -> bool; 3] = [
            &|i, j| ears::one_kind(&a[i], &b[j]) && between(i, j),
            &|i, j| a[i].kind == b[j].kind && !ears::one_kind(&a[i], &b[j]),
            &|i, j| a[i].kind != b[j].kind && one_number(i, j),
        ];
        let mut differ = Vec::new();
        for took in rules {
            gone.retain(|i| {
                let Some(at) = new.iter().position(|j| took(*i, *j)) else { return true };
                differ.push((*i, new.remove(at)));
                false
            });
        }
        Left { differ, gone }
    }
}

/// The longest row of equal facts, both sides in their order.
fn longest_row(same: &[Vec<bool>]) -> Vec<(usize, usize)> {
    let width = same.first().map_or(0, Vec::len);
    let mut long = vec![vec![0_usize; width + 1]; same.len() + 1];
    for a in (0..same.len()).rev() {
        for b in (0..width).rev() {
            long[a][b] = if same[a][b] { long[a + 1][b + 1] + 1 } else { long[a + 1][b].max(long[a][b + 1]) };
        }
    }
    let (mut a, mut b, mut out) = (0, 0, Vec::new());
    while a < same.len() && b < width {
        if same[a][b] && long[a][b] == long[a + 1][b + 1] + 1 {
            out.push((a, b));
            (a, b) = (a + 1, b + 1);
        } else if long[a + 1][b] >= long[a][b + 1] {
            a += 1;
        } else {
            b += 1;
        }
    }
    out
}

/// The answers a text gives in the wider sense of a translation: "Of course", "God willing".
fn loose_answers(text: &Text) -> Vec<(&'static str, Span)> {
    where_answers_stand(text, &lists().of(text.lang).answers_in_translation)
}

/// "Sounds good", "Great"
fn praise(text: &Text) -> Vec<Span> {
    where_answers_stand(text, &lists().of(text.lang).praise).into_iter().map(|(_, at)| at).collect()
}

fn where_answers_stand<T: Clone>(text: &Text, list: &Phrases<T>) -> Vec<(T, Span)> {
    let words = lists().of(text.lang);
    let mut out = Vec::new();
    let (mut start, mut k) = (true, 0);
    while k < text.words.len() {
        let hit = if start { list.at(&text.words, k) } else { None };
        let filler = if start && hit.is_none() { words.before_answer.at(&text.words, k) } else { None };
        let n = match (hit, filler) {
            (Some((answer, n)), _) => {
                out.extend(text.span_of((k, k + n)).map(|at| (answer, text.whole(at))));
                n
            }
            (None, Some((_, n))) => n,
            _ => 1,
        };
        start = filler.is_some() || Text::pauses(text.behind(k + n - 1));
        k += n;
    }
    out
}

// ---------------------------------------------------------------- one value in the place of another

/// See [`super::swapped`].
pub(super) fn swapped(translation: &str, at: Place, old: &Fact, new: &Fact, lang: &str) -> Option<String> {
    let text = Text::new(translation, lang);
    let at = text.span(at)?;
    let (kind, value) = (new.kind.as_str(), new.value.as_ref()?.as_f64()?);
    if old.kind != kind || !value::counts(kind) || value < 0.0 {
        return None;
    }
    let words = text.slice(at);
    if old.state == State::Ask {
        return answered(&text, at, &words, old, new, value);
    }
    let was = old.value.as_ref()?.as_f64()?;
    if old.unit != new.unit || old.per != new.per {
        return None;
    }
    let (from, to) = only_number(&words, was)?;
    // The same number a second time: nobody can say which one the fact is.
    let rest = [text.slice((0, at.0)), text.slice((at.1, text.chars.len()))];
    if rest.iter().any(|r| madad_core::key_facts::said_numbers(r, Some(text.lang)).contains(&was)) {
        return None;
    }
    let digits = |v: f64| say::digits(v, kind == "number");
    if kind != "percent" && say::plural(was, text.lang) != say::plural(value, text.lang) {
        return None; // 3 days and 1 days
    }
    let written = like(&words[from..to], &digits(value))?;
    Some(format!("{}{}{written}{}{}", rest[0], &words[..from], &words[to..], rest[1]))
}

/// "7,000 أو 9,000 ريال؟" becomes "9,000 ريال".
fn answered(text: &Text, at: Span, words: &str, old: &Fact, new: &Fact, value: f64) -> Option<String> {
    let asked = say::either(&old.kind, &old.readings, text.lang)?;
    let bare = |s: &str| s.trim_end_matches(['?', '؟']).trim_end().to_string();
    if bare(words) != bare(&asked) {
        return None;
    }
    let chosen =
        old.readings.iter().find(|r| r.kind.is_none() && r.unit == new.unit && r.value.as_ref().and_then(Value::as_f64) == Some(value))?;
    let one = say::alone(&old.kind, chosen, text.lang)?;
    // A mark that belongs to the rest of the sentence stays.
    let mut end = at.1;
    if !words.ends_with(['?', '؟']) && matches!(text.chars.get(end), Some('?' | '؟')) {
        end += 1;
    }
    Some(format!("{}{one}{}", text.slice((0, at.0)), text.slice((end, text.chars.len()))))
}

/// The bytes of the only number in these words, when it is this one and written in digits.
fn only_number(words: &str, value: f64) -> Option<(usize, usize)> {
    let digit = |c: char| c.is_numeric();
    let (from, last) = (words.find(digit)?, words.rfind(digit)?);
    let to = last + words[last..].chars().next()?.len_utf8();
    let number: String = words[from..to].chars().filter(|c| !matches!(c, ',' | '٬')).map(|c| if c == '٫' { '.' } else { c }).collect();
    let number: String =
        number.chars().map(|c| madad_core::text::digit_value(c).and_then(|d| char::from_digit(d, 10)).unwrap_or(c)).collect();
    (number.parse::<f64>().ok()? == value).then_some((from, to))
}

/// The new number in the digits and with the commas of the old one.
fn like(old: &str, new: &str) -> Option<String> {
    let first = old.chars().find(|c| c.is_numeric())?;
    let zero = first as u32 - madad_core::text::digit_value(first)?;
    let commas = old.contains([',', '٬']) || old.chars().filter(|c| c.is_numeric()).count() < 4;
    let mut out = String::new();
    for c in new.chars() {
        match c.to_digit(10) {
            Some(d) => out.push(char::from_u32(zero + d)?),
            None if c == ',' && !commas => {}
            None if c == ',' && old.contains('٬') => out.push('٬'),
            None if c == '.' && zero != u32::from('0') => out.push('٫'),
            None => out.push(c),
        }
    }
    Some(out)
}
