//! A line against its translation: where it says each fact, what it left out or changed, and what nobody said.

use madad_core::key_facts::Fact as Core;
use madad_core::names::NameList;
use serde_json::Value;

use super::read::{Piece, Span, can_write, overlap, read};
use super::text::{Text, has_lists};
use super::words::lists;
use super::{InTranslation, ears, say, value};
use crate::record::{Fact, Place, State};

/// See [`super::translated`].
pub(super) fn translated(shown: &str, facts: &[Fact], from: &str, translation: &str, to: &str, names: &NameList) -> InTranslation {
    let (line, other) = (Text::new(shown, from), Text::new(translation, to));
    let said = read(&other, names);
    let mut check = Check {
        spare: vec![true; said.len()],
        out: InTranslation { places: vec![None; facts.len()], doubt: Vec::new(), keep: Vec::new() },
        soft: soft_places(&line, facts),
        line,
        other,
        facts,
        said,
        names,
    };
    check.open_questions();
    check.values();
    check.answers();
    check.nots();
    check.listed_names();
    check.nobody_said();
    check.done()
}

/// Facts the shared rules never miss when they are gone: the "a" of "a week".
fn soft_places(line: &Text, facts: &[Fact]) -> Vec<bool> {
    if facts.is_empty() {
        return Vec::new();
    }
    let read = madad_core::key_facts::read(line.raw, Some(line.lang));
    let is_soft = |at: Span| read.iter().any(|f| f.soft && (f.start as usize) < at.1 && at.0 < f.end as usize);
    facts.iter().map(|f| line.span(f.in_shown).is_some_and(is_soft)).collect()
}

struct Check<'a> {
    line: Text<'a>,
    other: Text<'a>,
    facts: &'a [Fact],
    said: Vec<Piece>,
    names: &'a NameList,
    /// What the translation says and no fact has asked for yet.
    spare: Vec<bool>,
    soft: Vec<bool>,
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

    /// The words of the fact in the line. A "not" by itself says nothing, so the word it changes comes with it.
    fn words_to_keep(&self, k: usize) -> String {
        let line = &self.line;
        let Some(mut at) = line.span(self.facts[k].in_shown) else { return String::new() };
        let (_, next) = line.words_at(at);
        if self.facts[k].kind == "not"
            && next > 0
            && !Text::pauses(line.behind(next - 1))
            && let Some(word) = line.words.get(next)
        {
            at.1 = at.1.max(word.end);
        }
        line.slice(at)
    }

    /// Fact `k` is not there at all: the doubt covers the word it would change.
    fn left_out(&mut self, k: usize) {
        if !has_lists(self.other.lang) {
            return; // the words of that language are not known here
        }
        let verb = if self.facts[k].kind == "not" { self.first_verb() } else { None };
        let at = verb.or_else(|| self.same_distance(k)).unwrap_or((0, self.other.chars.len()));
        self.differs(k, at);
    }

    fn first_verb(&self) -> Option<Span> {
        let verbs = &lists().of(self.other.lang).verbs;
        let words = &self.other.words;
        let k = (0..words.len()).find(|k| verbs.at(words, *k).is_some() && self.is_free((words[*k].start, words[*k].end)))?;
        Some(self.other.whole((words[k].start, words[k].end)))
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
            let place = match (self.reading_at(k, a), self.reading_at(k, b)) {
                (Some(a), Some(b)) => Ok((a.0.min(b.0), a.1.max(b.1))),
                (one, two) => Err(one.or(two)),
            };
            let place = place.or_else(|one| self.whole_question(k).ok_or(one));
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
                Err(None) => self.left_out(k),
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
        for g in 1..=3 {
            let open = |f: &Fact| f.state == State::Ask || is_null(f.value.as_ref());
            let mine: Vec<(usize, Option<Core>)> = (0..self.facts.len())
                .filter(|k| group(&self.facts[*k].kind) == g && !open(&self.facts[*k]))
                .map(|k| (k, value::whole(&self.facts[k]).map(|c| ears::decided(c, self.line.raw, self.line.lang))))
                .collect();
            let theirs: Vec<usize> = (0..self.said.len()).filter(|n| self.spare[*n] && group(&self.said[*n].kind) == g).collect();
            self.one_group(mine, theirs);
        }
    }

    fn one_group(&mut self, mine: Vec<(usize, Option<Core>)>, theirs: Vec<usize>) {
        let same: Vec<Vec<bool>> = mine.iter().map(|(k, c)| theirs.iter().map(|n| self.same(*k, c.as_ref(), *n)).collect()).collect();
        let mut pairs = longest_row(&same);
        let mut lost: Vec<usize> = (0..mine.len()).filter(|a| pairs.iter().all(|(x, _)| x != a)).collect();
        let mut extra: Vec<usize> = (0..theirs.len()).filter(|b| pairs.iter().all(|(_, y)| y != b)).collect();
        // Another language puts "on 1 December" before the price: a pair may cross pairs of other things. Two percents that
        // changed places are both wrong.
        let sort = |fact: &Fact| (fact.kind.clone(), fact.unit.clone());
        let row = pairs.clone();
        let mut swapped = Vec::new();
        lost.retain(|a| {
            let Some(at) = extra.iter().position(|b| same[*a][*b]) else { return true };
            let b = extra.remove(at);
            let crossed = |(x, y): &&(usize, usize)| (x < a) != (y < &b);
            for (x, y) in row.iter().filter(crossed).filter(|(x, _)| sort(&self.facts[mine[*x].0]) == sort(&self.facts[mine[*a].0])) {
                swapped.push((*x, *y));
                swapped.push((*a, b));
            }
            pairs.push((*a, b));
            false
        });
        for (a, b) in &pairs {
            self.spare[theirs[*b]] = false;
            self.found(mine[*a].0, self.said[theirs[*b]].at);
        }
        swapped.sort_unstable();
        swapped.dedup();
        for (a, b) in swapped {
            self.differs(mine[a].0, self.said[theirs[b]].at);
        }
        let mut left: Vec<usize> = lost.into_iter().map(|a| mine[a].0).collect();
        let mut free: Vec<usize> = extra.into_iter().map(|b| theirs[b]).collect();
        self.others(&mut left, &mut free, true);
        self.others(&mut left, &mut free, false);
        for k in left {
            if self.soft[k] || self.facts[k].value.is_none() || self.clock_for_prayer(k) {
                continue;
            }
            self.left_out(k);
        }
    }

    fn same(&self, k: usize, fact: Option<&Core>, n: usize) -> bool {
        let (Some(fact), Some(other)) = (fact, self.said[n].core.as_ref()) else { return false };
        if ears::same(fact, other) {
            return true;
        }
        // "Fifty." is an answer about a percent, and a translation may write the sign.
        let bare = fact.kind == "number" && other.kind == "percent" && fact.value == other.value;
        bare && self.stands_alone(k)
    }

    /// The fact is the only thing its part of the sentence says.
    fn stands_alone(&self, k: usize) -> bool {
        let at = self.line.span(self.facts[k].in_shown).map(|at| self.line.words_at(at));
        at.is_some_and(|(from, to)| self.is_a_part(from, to))
    }

    /// Before and behind these words of the line is a pause, or nothing.
    fn is_a_part(&self, from: usize, to: usize) -> bool {
        let line = &self.line;
        (from == 0 || Text::pauses(line.behind(from - 1))) && to > 0 && (to == line.words.len() || Text::pauses(line.behind(to - 1)))
    }

    /// What is left on both sides stands for each other in its order: first the same kind, then any kind of the group.
    fn others(&mut self, left: &mut Vec<usize>, free: &mut Vec<usize>, same_kind: bool) {
        left.retain(|k| {
            let fits = |n: &usize| !same_kind || self.said[*n].kind == self.facts[*k].kind;
            let Some(at) = free.iter().position(fits) else { return true };
            if self.said[free[at]].core.as_ref().is_some_and(|c| c.soft) != self.soft[*k] {
                return true;
            }
            let n = free.remove(at);
            self.spare[n] = false;
            let place = self.said[n].at;
            self.found(*k, place);
            if self.facts[*k].value.is_some() {
                self.differs(*k, place);
            }
            false
        });
    }

    /// "Between Maghrib and Isha" may come back as two times of the clock. One time alone is a guess.
    fn clock_for_prayer(&mut self, k: usize) -> bool {
        let times: Vec<usize> = (0..self.said.len()).filter(|n| self.spare[*n] && self.said[*n].kind == "time").collect();
        let prayers = self.facts.iter().filter(|f| f.kind == "prayer").count();
        if self.facts[k].kind != "prayer" || prayers < 2 || times.len() < prayers {
            return false;
        }
        let nth = self.facts[..k].iter().filter(|f| f.kind == "prayer").count();
        self.found(k, self.said[times[nth]].at);
        if nth + 1 == prayers {
            times.iter().for_each(|n| self.spare[*n] = false);
        }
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
                let line_says = loose_answers(&self.line).iter().any(|(v, _)| *v == value) || (value != "yes" && self.line_denies());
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
        match (found.map(|(_, at)| at).or(not), there) {
            (Some(at), _) => self.found(k, at),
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
            !is_null(f.value.as_ref()) && (f.kind == "not" || (f.kind == "yesno" && f.value.as_ref().and_then(Value::as_str) != Some("yes")))
        })
    }

    /// The "not" of a polite phrase that is a part of the line for itself: ما عليك أمر is "please", and nobody misses its "not".
    /// "Not more than 5,000" and "there is no problem with the contract" need theirs.
    fn is_polite(&self, k: usize) -> bool {
        let (words, polite) = (&self.line.words, &lists().of(self.line.lang).polite_not);
        let Some((at, _)) = self.line.span(self.facts[k].in_shown).map(|span| self.line.words_at(span)) else { return false };
        (0..=at).any(|from| polite.at(words, from).is_some_and(|(_, n)| at < from + n && self.is_a_part(from, from + n)))
    }

    /// Languages put a "not" at other places and in other numbers, so only having one or none is compared.
    fn nots(&mut self) {
        let mine: Vec<usize> = (0..self.facts.len())
            .filter(|k| self.facts[*k].kind == "not" && self.facts[*k].state != State::Ask && !is_null(self.facts[*k].value.as_ref()))
            .collect();
        let theirs: Vec<usize> = (0..self.said.len()).filter(|n| self.said[*n].kind == "not").collect();
        for (nth, k) in mine.iter().enumerate() {
            match theirs.get(nth).or(theirs.last()) {
                Some(n) => self.found(*k, self.said[*n].at),
                None => match self.said.iter().position(|p| p.kind == "yesno" && p.value.as_ref().and_then(Value::as_str) != Some("yes")) {
                    Some(n) => self.found(*k, self.said[n].at),
                    None if self.is_polite(*k) => {}
                    None => self.left_out(*k),
                },
            }
        }
        let asked = self.facts.iter().any(|f| f.state == State::Ask && f.readings.iter().any(|r| r.kind.as_ref().unwrap_or(&f.kind) == "not"));
        for n in theirs {
            let spare = std::mem::replace(&mut self.spare[n], false);
            if spare && mine.is_empty() && !asked && !self.line_denies() {
                self.nobody(self.said[n].at);
            }
        }
    }

    // ---- names

    /// A name of the list is missing only when the list can write it in the letters of this language.
    fn listed_names(&mut self) {
        let arabic = matches!(self.other.lang, "ar" | "ur");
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
            if !has_lists(self.other.lang) || !can_write(self.names, id, arabic) {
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

    fn nobody(&mut self, at: Span) {
        if has_lists(self.line.lang) {
            self.out.doubt.push((None, self.other.place(at)));
        }
    }

    fn nobody_said(&mut self) {
        for n in 0..self.said.len() {
            let piece = &self.said[n];
            if self.spare[n] && group(&piece.kind) > 0 && !piece.core.as_ref().is_some_and(|c| c.soft) {
                self.nobody(piece.at);
            }
        }
    }

    fn done(self) -> InTranslation {
        let mut out = self.out;
        out.doubt.sort_by_key(|(_, at): &(Option<usize>, Place)| *at);
        out.doubt.dedup();
        out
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
    let words = lists().of(text.lang);
    let mut out = Vec::new();
    let (mut start, mut k) = (true, 0);
    while k < text.words.len() {
        let hit = if start { words.answers_in_translation.at(&text.words, k) } else { None };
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
    let chosen = old.readings.iter().find(|r| {
        r.kind.is_none() && r.unit == new.unit && r.value.as_ref().and_then(Value::as_f64) == Some(value)
    })?;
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
    let number: String = number.chars().map(|c| madad_core::text::digit_value(c).and_then(|d| char::from_digit(d, 10)).unwrap_or(c)).collect();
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
