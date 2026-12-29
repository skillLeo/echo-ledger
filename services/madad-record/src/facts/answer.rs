//! The side that said it speaks again: does this line close an open question?

use madad_core::key_facts::said_numbers;
use madad_core::names::NameList;
use serde_json::Value;

use super::text::Text;
use super::words::lists;
use super::{ears, value};
use crate::record::{Fact, Reading, State};

/// A part of a sentence: its words, and whether it can answer anything.
struct Part {
    words: (usize, usize),
    /// A question, or something with a "not" in it: "not fifty" does not say fifty.
    asks_or_denies: bool,
    numbers: Vec<f64>,
}

struct Line<'a> {
    text: Text<'a>,
    parts: Vec<Part>,
    facts: &'a [Fact],
}

/// Whether the question is if something was said there at all: a number or nothing, "15 June" or "June", a name of the call or other
/// words. That it is in a later line does not tell that it was in this one too. "Can" or "can't" is another question: "we can't" says
/// which.
fn is_whether(open: &Fact, lang: &str, names: &NameList) -> bool {
    let has = |kind: &str| open.readings.iter().any(|reading| reading.kind.as_deref().unwrap_or(&open.kind) == kind);
    let is_empty = |reading: &Reading| match reading.kind.as_deref().unwrap_or(&open.kind) {
        "not" => false,
        "name" => reading.value.as_ref().and_then(Value::as_str).is_none_or(|name| names.find(name, lang).is_empty()),
        _ => reading.value.as_ref().is_some_and(Value::is_null),
    };
    open.readings.iter().any(is_empty) || (has("month") && has("date"))
}

/// See [`super::answers`].
pub(super) fn answers(open: &Fact, line: &str, lang: &str, facts: &[Fact], names: &NameList) -> Option<usize> {
    if is_whether(open, lang, names) {
        return None;
    }
    let line = Line::new(line, lang, facts);
    let scale = scale(open);
    let mut said = (0..open.readings.len()).filter(|k| line.says(open, &open.readings[*k], scale));
    let one = said.next()?;
    said.next().is_none().then_some(one)
}

/// "تسعة" answers "سبعة أو تسعة؟" about 7,000 and 9,000: the thousand both readings share may be left out.
fn scale(open: &Fact) -> f64 {
    let values: Vec<f64> = open.readings.iter().filter_map(|r| r.value.as_ref()?.as_f64()).collect();
    let fits = |s: &f64| !values.is_empty() && values.iter().all(|v| *v >= *s && v % s == 0.0 && v / s < 100.0);
    [1e9, 1e7, 1e6, 1e5, 1e3].into_iter().find(fits).unwrap_or(1.0)
}

/// Both ears heard it.
fn sure(fact: &Fact) -> bool {
    fact.state == State::Clear && fact.ears.is_some_and(|e| e >= 2)
}

impl<'a> Line<'a> {
    fn new(line: &'a str, lang: &'a str, facts: &'a [Fact]) -> Self {
        let text = Text::new(line, lang);
        let mut parts = Vec::new();
        let mut from = 0;
        for k in 0..text.words.len() {
            let gap = text.behind(k);
            if k + 1 == text.words.len() || Text::pauses(gap) {
                let words = (from, k + 1);
                let at = text.span_of(words).unwrap_or((0, 0));
                let denies = facts.iter().any(|f| f.kind == "not" && text.span(f.in_shown).is_some_and(|s| s.0 < at.1 && at.0 < s.1));
                let numbers = said_numbers(&text.slice(at), Some(text.lang));
                parts.push(Part { words, asks_or_denies: denies || Text::asks(gap), numbers });
                from = k + 1;
            }
        }
        Line { text, parts, facts }
    }

    fn words(&self, fact: &Fact) -> Option<(usize, usize)> {
        self.text.span(fact.in_shown).map(|s| self.text.words_at(s))
    }

    fn part_of(&self, fact: &Fact) -> Option<&Part> {
        let (first, _) = self.words(fact)?;
        self.parts.iter().find(|p| p.words.0 <= first && first < p.words.1)
    }

    fn says(&self, open: &Fact, reading: &Reading, scale: f64) -> bool {
        let kind = reading.kind.as_deref().unwrap_or(&open.kind);
        let Some(value) = reading.value.as_ref().filter(|v| !v.is_null()) else { return false };
        match (kind, value.as_f64()) {
            (kind, Some(v)) if value::counts(kind) => self.says_number(kind, reading, v, scale),
            ("not", _) => self.says_not(reading),
            ("time" | "date", _) => self.says_value(kind, reading, open) || self.says_part(kind, value, open),
            _ => self.says_value(kind, reading, open),
        }
    }

    /// A clear fact of the same kind with the same value. "The 15th" answers "15 or 16 January?", and never "the 14th or 14 August?": that asks for
    /// the month, and only who says it has answered. "Did you say 14 August 2026?" asks for the year in the same way.
    fn says_value(&self, kind: &str, reading: &Reading, open: &Fact) -> bool {
        let asks_for_month = open.readings.iter().any(|other| value::is_month_in_one(&open.kind, reading, other));
        let asks_for_year = open.readings.iter().any(|other| value::is_year_in_one(&open.kind, reading, other));
        self.facts.iter().filter(|f| f.kind == kind && sure(f)).any(|f| {
            let own = Reading { kind: None, value: f.value.clone(), unit: f.unit.clone(), text: String::new(), ears: 2 };
            let wanted = Reading { kind: None, ..reading.clone() };
            let is_same = value::same_reading(kind, &wanted, &own);
            let says_it = if asks_for_month || asks_for_year {
                // "14 August 2026" says the month too, and nobody asked for the year.
                let is_said = is_same || !asks_for_year && value::has_year(&own) && value::is_year_in_one(kind, &wanted, &own);
                is_said && (value::has_month(&own) || !asks_for_month) && (value::has_year(&own) || !asks_for_year)
            } else {
                is_same || value::is_month_in_one(kind, &wanted, &own) || value::is_year_in_one(kind, &wanted, &own)
            };
            let same = f.value.is_some() && says_it;
            same && self.part_of(f).is_some_and(|p| !p.asks_or_denies)
        })
    }

    fn says_number(&self, kind: &str, reading: &Reading, v: f64, scale: f64) -> bool {
        let short = v / scale;
        self.parts.iter().filter(|p| !p.asks_or_denies).any(|part| {
            let here = || self.facts.iter().filter(|f| self.part_of(f).is_some_and(|p| std::ptr::eq(p, part)) && f.value.is_some());
            let number = |f: &Fact| f.value.as_ref().and_then(Value::as_f64).filter(|_| value::counts(&f.kind));
            let carries = |f: &Fact| match number(f) {
                Some(n) if f.kind == "number" => (n == v || n == short) && self.stands_alone(f),
                Some(n) if n == v => {
                    let core = |kind: &str, unit: Option<&str>| value::to_core(kind, &serde_json::json!(v), unit);
                    let both = (core(kind, reading.unit.as_deref()), core(&f.kind, f.unit.as_deref()));
                    matches!(both, (Some(a), Some(b)) if ears::same(&a, &b))
                }
                _ => false,
            };
            if here().any(|f| number(f) == Some(v) || number(f) == Some(short)) {
                return here().any(|f| sure(f) && carries(f));
            }
            // "five-zero": the number is said in digits, each of them a fact of its own
            let said = part.numbers.contains(&v) || part.numbers.contains(&short);
            let digits: Vec<&Fact> = here().filter(|f| number(f).is_some()).collect();
            said && !digits.is_empty() && digits.iter().all(|f| f.kind == "number" && sure(f))
        })
    }

    /// Nothing is counted: "fifty", "fifty is fine", but not "fifty pages".
    fn stands_alone(&self, fact: &Fact) -> bool {
        let Some((_, next)) = self.words(fact) else { return false };
        let words = lists().of(self.text.lang);
        let all = &self.text.words;
        next >= all.len()
            || next == 0
            || Text::pauses(self.text.behind(next - 1))
            || words.after_answer.at(all, next).is_some()
            || words.verbs.at(all, next).is_some()
            || words.soft_after.at(all, next).is_some()
            || words.answers.at(all, next).is_some()
    }

    /// "Five" answers "Five or nine?" about the clock, "thirteen" a question about 13 and 30 January.
    fn says_part(&self, kind: &str, value: &Value, open: &Fact) -> bool {
        let short = |v: &Value| -> Option<f64> {
            if kind == "date" {
                return v.get("day")?.as_f64();
            }
            let min = v.get("min")?.as_f64()?;
            let (hour, rest) = ((min / 60.0).trunc(), min % 60.0);
            Some(if rest != 0.0 {
                rest
            } else if hour == 0.0 {
                12.0
            } else {
                hour
            })
        };
        let all: Vec<Option<f64>> = open.readings.iter().filter_map(|r| r.value.as_ref()).filter(|v| v.is_object()).map(short).collect();
        let Some(wanted) = short(value) else { return false };
        let number = |f: &Fact| f.value.as_ref().and_then(Value::as_f64);
        all.iter().filter(|v| **v == Some(wanted)).count() == 1
            && self.facts.iter().any(|f| {
                let bare = f.kind == "number" && number(f) == Some(wanted) && sure(f) && self.stands_alone(f);
                bare && self.part_of(f).is_some_and(|p| !p.asks_or_denies)
            })
    }

    /// The same words again, and both ears heard their "not". A line without it never answers: "can" is in "can't" too.
    fn says_not(&self, reading: &Reading) -> bool {
        let wanted: Vec<String> = madad_core::text::tokens(&reading.text, self.text.lang).into_iter().map(|t| t.word).collect();
        self.facts.iter().filter(|f| f.kind == "not" && sure(f) && f.value.is_some()).any(|f| {
            let Some((from, to)) = self.words(f) else { return false };
            let same =
                |k: usize| self.text.words.get(k..k + wanted.len()).is_some_and(|w| w.iter().zip(&wanted).all(|(t, x)| t.word == *x));
            let asked = self.part_of(f).is_none_or(|p| Text::asks(self.text.behind(p.words.1 - 1)));
            !wanted.is_empty() && !asked && (from.saturating_sub(wanted.len() - 1)..to).any(same)
        })
    }
}
