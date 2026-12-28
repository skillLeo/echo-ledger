//! Every fact of one text, with its place: what the shared reader finds, the names of the call, and the answers yes, no and
//! "not yet". No two of them stand at the same place.

use std::collections::HashMap;

use madad_core::key_facts::{self, End, Fact as Core};
use madad_core::names::{NameList, Written};
use madad_core::short_answers::{self, Short};
use madad_core::text::slice;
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
    /// An answer that nobody can know, "ok نہیں" or "why not" ([`short_answers`]). Its value is a "no", so it never counts as a yes, and the two
    /// ears ask for it ([`ask_unclear`]).
    pub unclear: Option<Short>,
    /// Where the "no" of an unclear answer stands: beside a plain answer of ear 1 the screen shows only this, نعم أو لا.
    pub no_at: Option<Span>,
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
            unclear: None,
            no_at: None,
        }
    }

    pub fn of_core(core: Core) -> Option<Self> {
        let at = (usize::try_from(core.start).ok()?, usize::try_from(core.end).ok()?);
        if at.0 >= at.1 {
            return None;
        }
        Some(Piece {
            unit: value::unit_of(&core),
            per: core.per.clone().filter(|_| core.kind == "amount"),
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

/// All that one look at a text gives.
pub(super) struct Look {
    pub pieces: Vec<Piece>,
    /// See [`soft_facts`].
    pub soft: Vec<Span>,
}

/// All facts of the text, in its order.
pub(super) fn read(text: &Text, names: &NameList) -> Vec<Piece> {
    let shared = key_facts::read(&text.read, Some(text.lang));
    all(text, names, &[], shared).pieces
}

/// The same for one of two ears, with the facts of the shared rules as they were compared with those of the other one.
pub(super) fn read_beside(text: &Text, names: &NameList, shared: Vec<Core>) -> Vec<Piece> {
    all(text, names, &[], shared).pieces
}

/// The facts of what one ear heard, with every word that may hold a "not" (مديفيد): like each other "not" it waits for one more ear. When
/// both ears have heard the line the shared rules doubt such a word themselves.
pub(super) fn read_alone(text: &Text, names: &NameList) -> Look {
    let shared = key_facts::read(&text.read, Some(text.lang));
    all(text, names, &text.maybe, shared)
}

fn all(text: &Text, names: &NameList, maybe: &[Span], shared: Vec<Core>) -> Look {
    let soft_facts = soft_of(&shared);
    let mut found: Vec<Piece> = shared.into_iter().filter_map(Piece::of_core).collect();
    for at in maybe {
        put(&mut found, Piece { covers: vec![*at], ..Piece::new("not", Some(json!("not")), *at) });
    }
    for at in &text.nots {
        // Beside what the line has in its own language, never in place of it.
        if !found.iter().any(|piece| overlap(piece.at, *at)) {
            put(&mut found, Piece { covers: vec![*at], ..Piece::new("not", Some(json!("not")), *at) });
        }
    }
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
    soft(text, &mut found);
    Look { pieces: found, soft: soft_facts }
}

/// Where the shared rules find a fact that they never miss when it is gone: the "a" of "a week".
pub(super) fn soft_facts(text: &Text) -> Vec<Span> {
    soft_of(&key_facts::read(&text.read, Some(text.lang)))
}

fn soft_of(facts: &[Core]) -> Vec<Span> {
    facts.iter().filter(|f| f.soft).map(|f| (f.start as usize, f.end as usize)).collect()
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
    let mut before: Vec<Span> = found.iter().map(|p| text.with_marks(p.at)).collect();
    // A mark belongs to the letter before it, also where the shared rules begin the next fact with it: "9,000\u{64b}بعد المغرب".
    for k in 1..before.len() {
        if before[k].0 < before[k - 1].1 && before[k - 1].1 < before[k].1 {
            before[k].0 = before[k - 1].1;
        }
    }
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
    // "Not yet" and where it is said, when a condition stands behind these words of a yes.
    let not_yet = |(from, to): (usize, usize)| {
        let ((words, wider), at) = (condition(text, from, to)?, text.span_of((from, to))?);
        let at = match (wider, text.span_of(words)) {
            (true, Some(end)) => (at.0, end.1),
            (false, Some(alone)) => alone,
            _ => at,
        };
        Some(("not yet", at))
    };
    // "Yeah, no", طبعًا لا, "no problem at all": a yes word and a no word that are one answer.
    let tail: String = text.words.len().checked_sub(1).map(|last| text.behind(last).iter().collect()).unwrap_or_default();
    let short = short_answers::read(&text.words, &tail, text.lang).map(|said| (said.value, (said.words.start, said.words.end)));
    if let Some((said, words)) = short
        && let Some(at) = text.span_of(words)
    {
        let one = match said {
            Short::No => Some(("no", at)),
            Short::Yes => Some(not_yet(words).unwrap_or(("yes", at))),
            // Only its "not" stays, a fact of its own.
            Short::GoesOn => None,
            // "Why not, but" is half a yes. "Okay, no, but thank you" may be none: it stays a question.
            Short::Ask | Short::WhyNot => match not_yet(words).filter(|_| said == Short::WhyNot) {
                Some(one) => Some(one),
                None => {
                    let is_in = |(k, answer, n): &(usize, Answer, usize)| answer.value == "no" && *k < words.1 && words.0 < k + n;
                    let no_at = answers(text).into_iter().find(is_in).and_then(|(k, _, n)| text.span_of((k, k + n)));
                    return Some(Piece { unclear: Some(said), no_at, ..Piece::new("yesno", Some(json!("no")), at) });
                }
            },
        };
        found.extend(one);
    }
    for (k, answer, n) in answers(text) {
        if short.is_some_and(|(_, (from, to))| k < to && from < k + n) {
            continue;
        }
        let Some(at) = text.span_of((k, k + n)) else { continue };
        found.push(if answer.value == "yes" { not_yet((k, k + n)).unwrap_or(("yes", at)) } else { (answer.value, at) });
    }
    let (value, at) = ["not yet", "no", "yes"].iter().find_map(|v| found.iter().find(|(value, _)| value == v))?;
    Some(Piece::new("yesno", Some(json!(value)), *at))
}

/// Two ears that both heard "ok نہیں" agree on the words and not on what they mean, so one of them gets the yes: that is a red line with both
/// readings, and the question "Yes or no?". `is_yes`: the line before asked for a yes, and then "why not" is one.
pub(super) fn ask_unclear(ones: &mut [Piece], twos: &mut [Piece], is_yes: bool) {
    let answer = |pieces: &[Piece]| pieces.iter().position(|piece| piece.kind == "yesno");
    let (Some(i), Some(j)) = (answer(ones), answer(twos)) else { return };
    let (one, two) = (&mut ones[i], &mut twos[j]);
    let is_no = |piece: &Piece| piece.value == Some(json!("no"));
    let yes = || Some(json!("yes"));
    if is_yes && one.unclear == Some(Short::WhyNot) {
        one.value = yes();
        if two.unclear == Some(Short::WhyNot) {
            two.value = yes();
        }
        return;
    }
    match (one.unclear, two.unclear) {
        (Some(_), Some(_)) => two.value = yes(),
        // "No, agreed" or "why not" beside a plain no: it may be a yes.
        (Some(_), None) if is_no(two) => one.value = yes(),
        (None, Some(_)) if is_no(one) => two.value = yes(),
        (None, Some(Short::Ask)) => two.at = two.no_at.unwrap_or(two.at),
        _ => {}
    }
}

/// The answers that stand where an answer stands: at the start of a part of a sentence, and not in a question. "The deal is
/// 5,000" and "we agreed on Friday" give none.
fn answers(text: &Text) -> Vec<(usize, Answer, usize)> {
    let words = lists().of(text.lang);
    // No "no problem" whose words a comma or a full stop keeps apart: "No. Problem is the price."
    let together = |k: usize| {
        let mut end = text.words.len();
        loop {
            let (answer, n) = words.answers.at(&text.words[..end], k)?;
            if answer.value != "yes" || !short_answers::is_apart(&text.words[k..k + n], text.lang) {
                return Some((answer, n));
            }
            end = k + n - 1;
        }
    };
    let mut out = Vec::new();
    let mut start = true;
    let mut k = 0;
    while k < text.words.len() {
        if start && let Some((answer, n)) = together(k) {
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
    let mut add = |line: &str, only_same: bool| {
        let found = names.search(line, text.lang);
        let written = changes(&found.write());
        for f in found.found().iter().filter(|f| !only_same || f.how == "same") {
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
                    let own = written.iter().find(|(place, _)| *place == at).map_or(&f.text, |(_, words)| words);
                    piece.value = Some(json!(own));
                    piece.name_id = f.ids.first().cloned();
                }
                _ if f.ids.len() == 1 => piece.value = Some(json!(f.text)),
                _ => {}
            }
            out.push((f.how, piece));
        }
    };
    add(&text.read, false);
    if let Some(loose) = without_joined_letters(text) {
        add(&loose, true);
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

/// What is written in another way than it was heard: place and new words.
pub(super) fn changes(new: &Written) -> Vec<(Span, String)> {
    let chars: Vec<char> = new.text.chars().collect();
    new.changes.iter().map(|c| (c.from, slice(&chars, c.to.0, c.to.1))).collect()
}

// ---------------------------------------------------------------- ranges, "a month", "about"

/// "4 to 5 thousand", "between 10 and 15%", "Monday to Wednesday": two ends of one range. The shared reader links two numbers;
/// what has its unit on both sides, days, months and "two or three days" are linked here.
fn ranges(text: &Text, found: &mut [Piece]) {
    let places: HashMap<u64, usize> = found.iter().enumerate().filter_map(|(k, p)| Some((p.core.as_ref()?.uid, k))).collect();
    for piece in found.iter_mut() {
        let link = piece.core.as_ref().and_then(|c| c.range);
        piece.range =
            link.and_then(|(other, end)| Some((*places.get(&other)?, if end == End::Low { RangeEnd::Low } else { RangeEnd::High })));
    }
    let mut k = 0;
    while k + 1 < found.len() {
        let (left, right) = found.split_at_mut(k + 1);
        let (low, high) = (&mut left[k], &mut right[0]);
        if low.range.is_none() && high.range.is_none() && one_range(text, low, high) {
            share(low, high);
            low.range = Some((k + 1, RangeEnd::Low));
            high.range = Some((k, RangeEnd::High));
            k += 1;
        }
        k += 1;
    }
}

/// What is said once for both ends: 10% to 15, 4,000 riyals to 5,000, 5 to 10 January.
fn share(low: &mut Piece, high: &mut Piece) {
    let per = [&*low, &*high].into_iter().find_map(|p| p.core.as_ref()?.per.clone());
    let (piece, core) = match (low.kind.as_str(), high.kind.as_str()) {
        ("amount" | "percent" | "duration", "number") => {
            let Some(v) = high.number() else { return };
            let unit = low.core.as_ref().and_then(|c| c.unit.clone());
            high.unit.clone_from(&low.unit);
            (&mut *high, Core::new(&low.kind, v, unit.as_deref()))
        }
        ("number", "date") => {
            let Some(value) = low.number().zip(high.value.as_ref()).and_then(|(v, end)| day_before(v, end)) else { return };
            let Some(core) = value::to_core("date", &value, None) else { return };
            (&mut *low, core)
        }
        _ => return,
    };
    piece.kind.clone_from(&core.kind);
    piece.value = value::of_core(&core);
    piece.core = Some(Core { odd: piece.core.as_ref().is_some_and(|c| c.odd), ..core });
    if low.kind == "amount" {
        (low.per, high.per) = (per.clone(), per);
    }
}

/// 5 before "10 January" is the 5th of January.
fn day_before(v: f64, end: &Value) -> Option<Value> {
    let last = end.get("day")?.as_f64()?;
    let mut date = end.as_object()?.clone();
    date.insert("day".into(), json!(v as u8));
    (v.fract() == 0.0 && v >= 1.0 && v < last).then_some(Value::Object(date))
}

fn one_range(text: &Text, a: &Piece, b: &Piece) -> bool {
    let fits = match (a.kind.as_str(), b.kind.as_str()) {
        ("number", "date") => a.number().zip(b.value.as_ref()).is_some_and(|(v, end)| day_before(v, end).is_some()),
        ("amount" | "percent" | "duration", "number") => rises(a, b) && counts_nothing(text, b.at),
        ("amount" | "percent" | "duration", _) => a.kind == b.kind && a.unit == b.unit && rises(a, b),
        ("number", "number") => a.unit == b.unit && rises(a, b),
        ("time" | "date" | "weekday" | "month", _) => a.kind == b.kind,
        _ => false,
    };
    let (from, to) = (text.words_at(a.at).1, text.words_at(b.at).0);
    let gap = text.between(a.at.1, b.at.0);
    if !fits || Text::stops(gap) || gap.iter().any(|c| matches!(c, ',' | '،')) || from > to {
        return false;
    }
    let numbers = a.kind == "number" && b.kind == "number"; // the shared reader has linked the ones that belong together
    if from == to {
        return !numbers && gap.iter().any(|c| matches!(c, '-' | '–' | '—' | '−'));
    }
    let lists = lists().of(text.lang);
    let is = |list: &super::words::Phrases<()>| list.at(&text.words, from).is_some_and(|(_, n)| from + n == to);
    let first = text.words_at(a.at).0;
    let between = (1..=2).any(|n| first >= n && lists.between.at(&text.words, first - n).is_some());
    let about = is(&lists.or) && next_to_each_other(a, b) && !in_question(text, to);
    about || (!numbers && (is(&lists.to) || (between && is(&lists.and))))
}

/// 2 and 3, 4,000 and 5,000, 10 and 15: with an "or" they mean "about". 15 or 50 are two different things.
fn next_to_each_other(a: &Piece, b: &Piece) -> bool {
    let (Some(x), Some(y)) = (a.number(), b.number()) else { return false };
    let step = [1e7, 1e6, 1e5, 1e3].into_iter().find(|s| y >= *s).unwrap_or(1.0);
    let (x, y) = (x / step, y / step);
    x + 1.0 == y || (x % 5.0 == 0.0 && x >= 5.0 && y == x + 5.0)
}

fn rises(a: &Piece, b: &Piece) -> bool {
    a.number().zip(b.number()).is_some_and(|(x, y)| x < y)
}

/// No other word follows: "Shall we keep fifty?" is about the percent, "fifty pages" is not.
pub(super) fn counts_nothing(text: &Text, at: Span) -> bool {
    let (_, next) = text.words_at(at);
    next > 0 && (next >= text.words.len() || Text::pauses(text.behind(next - 1)))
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
