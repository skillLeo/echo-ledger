//! Every fact of one text, with its place: what the shared reader finds, the names of the call, and the answers yes, no and
//! "not yet". No two of them stand at the same place.

use madad_core::key_facts::{self, Fact as Core};
use madad_core::names::NameList;
use madad_core::text::arabic_letters;
use serde_json::{Value, json};

use super::text::Text;
use super::value;
use super::words::{Answer, lists};
use crate::record::{Also, RangeEnd};

/// A place in characters.
pub(super) type Span = (usize, usize);

/// One fact of a text.
#[derive(Clone)]
pub(super) struct Piece {
    pub kind: String,
    /// `None`: heard, but no value can be given to it.
    pub value: Option<Value>,
    pub unit: Option<String>,
    pub per: Option<String>,
    /// The other end of the range: its number in the same list, and which end this one is.
    pub range: Option<(usize, RangeEnd)>,
    pub soft: bool,
    pub two_meanings: Vec<String>,
    pub also: Vec<Also>,
    pub name_id: Option<String>,
    /// Whole words.
    pub at: Span,
    /// As the shared rules compare it.
    pub core: Option<Core>,
    /// Every place the shared reader has a fact at that this one stands for.
    pub covers: Vec<Span>,
}

impl Piece {
    pub fn new(kind: &str, value: Option<Value>, at: Span) -> Self {
        Piece {
            kind: kind.to_string(),
            value,
            unit: None,
            per: None,
            range: None,
            soft: false,
            two_meanings: Vec::new(),
            also: Vec::new(),
            name_id: None,
            at,
            core: None,
            covers: Vec::new(),
        }
    }

    fn of_core(core: Core) -> Option<Self> {
        let at = (usize::try_from(core.start).ok()?, usize::try_from(core.end).ok()?);
        if at.0 >= at.1 {
            return None;
        }
        Some(Piece {
            unit: value::unit_of(&core),
            two_meanings: if core.two_meanings.len() > 1 { core.two_meanings.clone() } else { Vec::new() },
            also: value::also_of(&core),
            covers: vec![at],
            ..Piece::new(&core.kind.clone(), value::of_core(&core), at)
        })
        .map(|p| Piece { core: Some(core), ..p })
    }

    pub fn number(&self) -> Option<f64> {
        if value::counts(&self.kind) { self.value.as_ref()?.as_f64() } else { None }
    }

    fn letters(&self) -> usize {
        self.at.1 - self.at.0
    }
}

pub(super) fn overlap(a: Span, b: Span) -> bool {
    a.0 < b.1 && b.0 < a.1
}

/// All facts of the text, in its order.
pub(super) fn read(text: &Text, names: &NameList) -> Vec<Piece> {
    let mut found: Vec<Piece> = key_facts::read(text.raw, Some(text.lang)).into_iter().filter_map(Piece::of_core).collect();
    drop_words_like_numbers(text, &mut found);
    digit_by_digit(text, &mut found);
    if let Some(answer) = answer(text) {
        put(&mut found, answer);
    }
    for name in names_in(text, names) {
        put(&mut found, name);
    }
    found.sort_by_key(|p| p.at);
    whole_words(text, &mut found);
    said_twice(text, &mut found);
    ranges(text, &mut found);
    how_often(text, &mut found);
    soft(text, &mut found);
    found
}

/// Where the facts of a text that is not finished stand: the same places, without what the end of the line decides.
pub(super) fn places(text: &Text, names: &NameList) -> Vec<(String, Span)> {
    read(text, names).into_iter().map(|p| (p.kind, p.at)).collect()
}

/// Adds a name or an answer. The longer of two at one place stays: "Five Star Trading" is a name, a Friday stays a Friday.
fn put(found: &mut Vec<Piece>, mut new: Piece) {
    if found.iter().any(|p| overlap(p.at, new.at) && (p.letters() > new.letters() || (p.letters() == new.letters() && p.kind != "not"))) {
        return;
    }
    found.retain(|p| {
        let inside = overlap(p.at, new.at);
        if inside {
            new.covers.extend(&p.covers);
        }
        !inside
    });
    found.push(new);
}

/// اسی means 80, and in "اسی ہفتے" it means "this very".
fn drop_words_like_numbers(text: &Text, found: &mut Vec<Piece>) {
    let not_a_number = &lists().of(text.lang).not_a_number;
    found.retain(|p| !(value::counts(&p.kind) && not_a_number.at(&text.words, text.words_at(p.at).0).is_some()));
}

/// "five-zero" is 50. The shared reader stops at the five, except for the four digits and more of a phone number.
fn digit_by_digit(text: &Text, found: &mut Vec<Piece>) {
    let digits = &lists().of(text.lang).digits;
    let mut k = 0;
    while k < text.words.len() {
        let mut said = String::new();
        let mut hyphens = true;
        while let Some(digit) = text.words.get(k + said.len()).and_then(|w| digits.get(&w.word)) {
            if !said.is_empty() {
                let gap = text.behind(k + said.len() - 1);
                if !matches!(gap, [' '] | ['-'] | [] | [' ', '-', ' ']) {
                    break;
                }
                hyphens &= gap == ['-'];
            }
            said.push(*digit);
        }
        let n = said.len();
        if (2..=3).contains(&n)
            && let Some(at) = text.span_of((k, k + n))
        {
            let next_to_each_other = n == 2 && said.as_bytes()[0] + 1 == said.as_bytes()[1];
            let number: f64 = said.parse().unwrap_or_default();
            let repeats = found.iter().any(|p| p.number() == Some(number) && only_signs(text.between(p.at.1, at.0)) && p.at.1 <= at.0);
            if !said.starts_with('0') && (said.contains('0') || (hyphens && !next_to_each_other) || repeats) {
                spell(found, at, number);
            }
        }
        k += n.max(1);
    }
}

fn spell(found: &mut Vec<Piece>, at: Span, number: f64) {
    let mut core = Core::new("number", number, None);
    let (mut end, mut covers) = (at.1, Vec::new());
    // "five-zero percent": the shared reader has "zero percent"
    if let Some(last) = found.iter().rev().find(|p| overlap(p.at, at) && p.number().is_some()).and_then(|p| p.core.as_ref())
        && last.end as usize > at.1
    {
        (core.kind, core.unit, end) = (last.kind.clone(), last.unit.clone(), last.end as usize);
    }
    found.retain(|p| {
        let inside = overlap(p.at, (at.0, end));
        if inside {
            covers.extend(&p.covers);
        }
        !inside
    });
    (core.start, core.end) = (at.0 as i64, end as i64);
    if let Some(piece) = Piece::of_core(core) {
        covers.push(piece.at);
        found.push(Piece { covers, ..piece });
        found.sort_by_key(|p| p.at);
    }
}

fn only_signs(gap: &[char]) -> bool {
    gap.len() <= 6 && !gap.iter().any(|c| c.is_alphanumeric())
}

/// "Fifty. Five-zero." and "خمسون، 50%" say one number twice. The one that says more stays, and stands for both.
fn said_twice(text: &Text, found: &mut Vec<Piece>) {
    let mut k = 0;
    while k + 1 < found.len() {
        let (a, b) = (&found[k], &found[k + 1]);
        let once = a.number().is_some()
            && a.number() == b.number()
            && only_signs(text.between(a.at.1, b.at.0))
            && (a.kind == b.kind && a.unit == b.unit || a.kind == "number" || b.kind == "number");
        if once {
            let away = if a.kind == "number" && b.kind != "number" { k } else { k + 1 };
            let gone = found.remove(away);
            found[k].covers.extend(gone.covers);
        } else {
            k += 1;
        }
    }
}

/// Grows every place to whole words. Two facts of one written word ("four-five thousand") meet at the sign between them.
fn whole_words(text: &Text, found: &mut [Piece]) {
    let before: Vec<Span> = found.iter().map(|p| p.at).collect();
    for (k, piece) in found.iter_mut().enumerate() {
        let (from, to) = text.whole(piece.at);
        let from = if k > 0 && from < before[k - 1].1 { before[k].0 } else { from };
        let to = if before.get(k + 1).is_some_and(|next| to > next.0) { before[k].1 } else { to };
        piece.at = (from, to);
    }
    for k in 1..found.len() {
        if found[k].at.0 < found[k - 1].at.1 {
            found[k].at.0 = before[k].0;
            found[k - 1].at.1 = before[k - 1].1;
        }
    }
}

// ---------------------------------------------------------------- yes, no, not yet

/// The answer the text gives, when it gives one: at most one for each line. A yes with a condition is "not yet".
fn answer(text: &Text) -> Option<Piece> {
    let mut found: Vec<(&'static str, Span)> = Vec::new();
    for (k, answer, n) in answers(text) {
        let mut value = answer.value;
        let Some(mut at) = text.span_of((k, k + n)) else { continue };
        if value == "yes"
            && let Some((condition, wider)) = condition(text, k, k + n)
        {
            value = "not yet";
            at = match (wider, text.span_of(condition)) {
                (true, Some(end)) => (at.0, end.1),
                (false, Some(alone)) => alone,
                _ => at,
            };
        }
        found.push((value, at));
    }
    let (value, at) = ["not yet", "no", "yes"].iter().find_map(|v| found.iter().find(|(value, _)| value == v))?;
    Some(Piece::new("yesno", Some(json!(value)), *at))
}

/// The answers that stand where an answer stands: at the start of a part of a sentence, and not in a question. "The deal is
/// 5,000" and "we agreed on Friday" give none.
fn answers(text: &Text) -> Vec<(usize, Answer, usize)> {
    let words = lists().of(text.lang);
    let mut out = Vec::new();
    let mut start = true;
    let mut k = 0;
    while k < text.words.len() {
        if start && let Some((answer, n)) = words.answers.at(&text.words, k) {
            let end = behind_answer(text, k + n);
            let gap = text.behind(end - 1);
            let alone = end >= text.words.len() || Text::pauses(gap);
            let asked = if alone { Text::asks(gap) } else { !answer.plain && in_question(text, k + n) };
            if !asked && (alone || answer.first) {
                out.push((k, answer, n));
            }
            start = Text::pauses(text.behind(k + n - 1));
            k += n;
            continue;
        }
        let filler = if start { words.before_answer.at(&text.words, k).map(|(_, n)| n) } else { None };
        let n = filler.unwrap_or(1);
        start = filler.is_some() || Text::pauses(text.behind(k + n - 1));
        k += n;
    }
    out
}

/// "Yes sir", "نعم يا أخي": up to three words that change nothing.
fn behind_answer(text: &Text, mut k: usize) -> usize {
    let words = lists().of(text.lang);
    for _ in 0..3 {
        if Text::pauses(text.behind(k - 1)) || words.after_answer.at(&text.words, k).is_none() {
            break;
        }
        k += 1;
    }
    k
}

fn in_question(text: &Text, from: usize) -> bool {
    (from..text.words.len()).map(|k| text.behind(k)).find(|gap| Text::pauses(gap)).is_some_and(Text::asks)
}

/// What turns a yes into "not yet": "but", "if", "inshallah" in the same sentence, or a "but" that starts the next one.
/// The words, and whether they stand right behind the yes.
fn condition(text: &Text, yes: usize, from: usize) -> Option<((usize, usize), bool)> {
    let words = lists().of(text.lang);
    let mut start = true;
    let mut k = from;
    let mut sentences = usize::from(Text::stops(text.behind(from - 1)));
    let one_sentence = sentences == 0;
    while k < text.words.len() && sentences < 2 {
        let but = if start { words.but.at(&text.words, k) } else { None };
        let if_ = if sentences == 0 { words.if_.at(&text.words, k) } else { None };
        if let Some((_, n)) = but.or(if_) {
            return Some(if k == from && one_sentence { ((k, k + n), true) } else { ((yes, from), false) });
        }
        if sentences == 0
            && let Some((_, n)) = words.answers.at(&text.words, k).filter(|(a, _)| a.god_willing)
        {
            return Some(((k, k + n), false));
        }
        if sentences == 1 {
            return None; // only its first word can be a "but"
        }
        start = Text::pauses(text.behind(k));
        sentences += usize::from(Text::stops(text.behind(k)));
        k += 1;
    }
    None
}

// ---------------------------------------------------------------- names

/// The names of the list. A name with the same sound has its id and the value the list writes; one that is only near keeps
/// the words that were heard; one that could be two names of the list has no value, so nobody uses it by mistake.
fn names_in(text: &Text, names: &NameList) -> Vec<Piece> {
    let mut out: Vec<(&'static str, Piece)> = Vec::new();
    let mut add = |found: Vec<madad_core::names::Found>, only_same: bool| {
        for f in found.into_iter().filter(|f| !only_same || f.how == "same") {
            let at = (f.start, f.end);
            if only_same {
                if out.iter().any(|(how, p)| overlap(p.at, at) && *how == "same" && p.letters() >= at.1 - at.0) {
                    continue;
                }
                out.retain(|(_, p)| !overlap(p.at, at));
            }
            let mut piece = Piece::new("name", None, at);
            match f.how {
                "same" => {
                    piece.value = Some(json!(names.write(&f.text, text.lang)));
                    piece.name_id = f.ids.into_iter().next();
                }
                _ if f.ids.len() == 1 => piece.value = Some(json!(f.text)),
                _ => {}
            }
            out.push((f.how, piece));
        }
    };
    add(names.find(text.raw, text.lang), false);
    if let Some(loose) = without_joined_letters(text) {
        add(names.find(&loose, text.lang), true);
    }
    out.into_iter().map(|(_, p)| p).collect()
}

/// The text with a space for each letter that is written in one piece with the next word (لخالد, وخالد) and for the English
/// 's, every character at its place: the shared list knows names only as whole words.
fn without_joined_letters(text: &Text) -> Option<String> {
    let mut chars = text.chars.clone();
    let mut changed = false;
    for word in &text.words {
        let letters = &text.chars[word.start..word.end];
        if text.lang == "ar" && letters.len() >= 4 && matches!(letters[0], 'و' | 'ف' | 'ب' | 'ل' | 'ك') {
            chars[word.start] = ' ';
            changed = true;
        }
        if let [.., sign @ ('\'' | '’'), 's' | 'S'] = letters
            && letters.len() > 3
        {
            let _ = sign;
            chars[word.end - 2] = ' ';
            chars[word.end - 1] = ' ';
            changed = true;
        }
    }
    changed.then(|| chars.into_iter().collect())
}

/// What the list writes in another way than it was heard: place and new words. All together they give `names.write(text)`.
pub(super) fn rewritten(text: &Text, names: &NameList) -> Vec<(Span, String)> {
    let mut out = Vec::new();
    for f in names.find(text.raw, text.lang).into_iter().filter(|f| f.how == "same") {
        let new = names.write(&f.text, text.lang);
        if new != f.text {
            out.push(((f.start, f.end), new));
        }
    }
    out
}

/// Whether the list has this name in Arabic or in Latin letters. The list keeps its forms to itself, and only its debug text
/// has them: a line in `NameList` would be better, and until it is there this is the only place that knows.
pub(super) fn can_write(names: &NameList, id: &str, arabic: bool) -> bool {
    let list = format!("{names:?}");
    let row = format!("Row {{ id: {id:?}, form: \"");
    list.split(row.as_str()).skip(1).any(|rest| {
        let mut escaped = false;
        let form: String = rest
            .chars()
            .take_while(|c| {
                let end = *c == '"' && !escaped;
                escaped = *c == '\\' && !escaped;
                !end
            })
            .collect();
        arabic_letters(&form) == arabic
    })
}

// ---------------------------------------------------------------- ranges, "a month", "about"

/// "4 to 5 thousand", "between 10 and 15%", "دس پندرہ ہزار": two ends of one range.
fn ranges(text: &Text, found: &mut [Piece]) {
    let mut k = 0;
    while k + 1 < found.len() {
        if !one_range(text, &found[k], &found[k + 1]) {
            k += 1;
            continue;
        }
        let (left, right) = found.split_at_mut(k + 1);
        let (low, high) = (&mut left[k], &mut right[0]);
        if high.kind == "number" && low.kind == "amount" {
            // SAR 4,000 to 5,000: the money is said once
            high.kind.clone_from(&low.kind);
            high.unit.clone_from(&low.unit);
            if let (Some(a), Some(b)) = (&low.core, &mut high.core) {
                (b.kind, b.unit) = (a.kind.clone(), a.unit.clone());
            }
        }
        low.range = Some((k + 1, RangeEnd::Low));
        high.range = Some((k, RangeEnd::High));
        k += 2;
    }
}

fn one_range(text: &Text, a: &Piece, b: &Piece) -> bool {
    let same_kind = a.kind == b.kind || (a.kind == "amount" && b.kind == "number");
    if !same_kind || !(value::counts(&a.kind) || matches!(a.kind.as_str(), "time" | "date" | "weekday" | "month")) {
        return false;
    }
    if value::counts(&a.kind) {
        let (Some(x), Some(y)) = (a.number(), b.number()) else { return false };
        if x >= y || (a.unit.is_some() && b.unit.is_some() && a.unit != b.unit) {
            return false;
        }
    }
    let lists = lists().of(text.lang);
    let (from, to) = (text.words_at(a.at).1, text.words_at(b.at).0);
    let gap = text.between(a.at.1, b.at.0);
    if Text::stops(gap) || gap.iter().any(|c| matches!(c, ',' | '،')) || from > to {
        return false;
    }
    let is = |list: &super::words::Phrases<()>| list.at(&text.words, from).is_some_and(|(_, n)| from + n == to);
    if from == to {
        // "10-15" and, where people leave the word out, دو تین
        let sign = gap.iter().any(|c| matches!(c, '-' | '–' | '—' | '−'));
        return sign || (value::counts(&a.kind) && a.kind == b.kind && next_to_each_other(a, b) && !gap.is_empty());
    }
    let between = (1..=2).any(|n| {
        let first = text.words_at(a.at).0;
        first >= n && lists.between.at(&text.words, first - n).is_some()
    });
    is(&lists.to) || (between && is(&lists.and)) || (is(&lists.or) && next_to_each_other(a, b) && !in_question(text, to))
}

/// 2 and 3, 4,000 and 5,000, 10 and 15: said together they mean "about".
fn next_to_each_other(a: &Piece, b: &Piece) -> bool {
    let (Some(x), Some(y)) = (a.number(), b.number()) else { return false };
    let step = [1e7, 1e6, 1e5, 1e3, 1.0].into_iter().find(|s| y >= *s).unwrap_or(1.0);
    let (x, y) = (x / step, y / step);
    x + 1.0 == y || (x % 5.0 == 0.0 && y == x + 5.0 && x >= 5.0)
}

/// "a month" belongs to the nearest amount of its sentence, and to both ends of a range.
fn how_often(text: &Text, found: &mut [Piece]) {
    for k in 0..found.len() {
        if found[k].kind != "per" {
            continue;
        }
        let Some(per) = found[k].value.as_ref().and_then(Value::as_str).map(str::to_string) else { continue };
        let here = text.words_at(found[k].at);
        let distance = |p: &Piece| -> Option<usize> {
            let there = text.words_at(p.at);
            let (gap, words) = if p.at.1 <= found[k].at.0 {
                (text.between(p.at.1, found[k].at.0), here.0.saturating_sub(there.1) * 2)
            } else {
                (text.between(found[k].at.1, p.at.0), there.0.saturating_sub(here.1) * 2 + 1)
            };
            (!Text::stops(gap) && words <= 12).then_some(words)
        };
        let nearest = (0..found.len())
            .filter(|n| found[*n].kind == "amount" && found[*n].per.is_none())
            .filter_map(|n| distance(&found[n]).map(|d| (d, n)))
            .min();
        if let Some((_, n)) = nearest {
            if let Some((other, _)) = found[n].range {
                found[other].per = Some(per.clone());
            }
            found[n].per = Some(per);
        }
    }
}

/// "about 5,000", "5,000 or so", "حوالي أسبوعين".
fn soft(text: &Text, found: &mut [Piece]) {
    let lists = lists().of(text.lang);
    for k in 0..found.len() {
        if !(value::counts(&found[k].kind) || matches!(found[k].kind.as_str(), "time" | "date")) {
            continue;
        }
        let (from, to) = text.words_at(found[k].at);
        let before = from > 0 && !Text::pauses(text.behind(from - 1)) && lists.soft_before.before(&text.words, from).is_some();
        let after = to > 0 && !Text::pauses(text.behind(to - 1)) && lists.soft_after.at(&text.words, to).is_some();
        if before || after {
            found[k].soft = true;
            if let Some((other, _)) = found[k].range {
                found[other].soft = true;
            }
        }
    }
}
