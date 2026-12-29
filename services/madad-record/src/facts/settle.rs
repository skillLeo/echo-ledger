//! Ear 2 has heard the line too: which facts both ears heard, which only one, and what the screen shows from now on.

use std::mem::take;

use madad_core::key_facts::{self, Fact as Core, half_a_rate};
use madad_core::names::{NameList, Written};
use madad_core::text::fold;
use serde_json::{Value, json};

use super::ears::{self, Differs, Heard, Said, Together};
use super::line::{Screen, Sounds, alone, end_of, fact, finished, reading, usual, wait_for_partners};
use super::read::{Piece, Span, ask_unclear, overlap, read, read_beside};
use super::text::Text;
use super::{Ear2Words, HeardLine, value};
use crate::input::Settled;
use crate::output::SecondEar;
use crate::record::{Ear, Ear2, Fact, Reading, State};

/// What an ear writes for a word when it hears it badly, and what is something else in another line: "يوم الأربعة وعشرين" is the 24th, and
/// "جمعہ کے روز آنا" is "come on Friday". So no list has them: they are read only beside the right word of ear 1. Language, kind and value of that
/// word, and the two words of ear 2.
const MISSPELT: [(&str, &str, &str, [&str; 2]); 2] = [("ar", "weekday", "wednesday", ["يوم", "الأربعة"]), ("ur", "per", "day", ["روز", "آنا"])];

/// What may stand between a month and its day behind it: "May the 16th", "مئی کی بیس", "مايو يوم 16".
const BEFORE_ITS_DAY: [&str; 6] = ["the", "کی", "کا", "کے", "ki", "يوم"];

/// What may stand between a day and its month behind it, besides one stray letter: "7th of September" in Urdu letters. No word that is counted, as the
/// people of "28 لوگ نومبر میں", and no "in": "We need 16 in May" is no date.
const BEHIND_ITS_DAY: [&str; 2] = ["of", "آف"];

/// The words for the year: "21 أغسطس سنة 2026". The reader has a date and a number there, because "1 يناير سنة 2000 ريال" is a price.
const YEAR_WORDS: [&str; 9] = ["سنة", "عام", "لسنة", "لعام", "سن", "سنہ", "سال", "san", "saal"];

/// One ear's side of something the ears do not agree on.
#[derive(Clone, Copy, PartialEq)]
enum Side {
    /// Its fact with this number.
    Fact(usize),
    /// Other words, where the other ear heard a name.
    Words(Span),
    Nothing,
}

/// Both ears' texts, side by side.
struct Pair<'a> {
    one: Text<'a>,
    two: Text<'a>,
    ones: Vec<Piece>,
    twos: Vec<Piece>,
    /// From the words of ear 1 to those of ear 2, and back.
    there: Together,
    back: Together,
    /// The same for the words that no other way to lay the two upon each other would change, without the "not" of both. See
    /// [`ears::surely_same`].
    surely: [Vec<Option<usize>>; 2],
}

/// What came out of the comparison, by the numbers of the facts.
struct Outcome {
    both: Vec<(usize, usize)>,
    open: Vec<(Side, Side)>,
    /// Facts of ear 1 that ear 2 has no fact for, and no doubt either: it heard the same words ("one thing", "1 thing").
    alone: Vec<usize>,
}

/// See [`super::with_ear2`].
pub(super) fn with_ear2(job: &SecondEar, ear2: &Ear2Words, names: &NameList, late: bool) -> Settled {
    let guess = || madad_core::key_facts::guess_lang(&job.heard);
    let lang = job.lang.as_deref().or(ear2.lang.as_deref()).unwrap_or_else(guess);
    let line = HeardLine { text: &job.heard, lang, start_ms: job.start_ms, end_ms: job.end_ms, words: &job.words };
    let (mut one, mut two) = (Text::heard(&job.heard, lang, names), Text::heard(&ear2.text, lang, names));
    let mut heard = ears::two_ears(&one, &two, &job.words, names, late);
    if heard.nothing {
        return nothing_heard(job, &line, names, heard.word.as_ref());
    }
    if heard.second_lost {
        return one_ear(job, &line, names, Answer::None);
    }
    // "200 and 50 dirhams" becomes one price here when ear 2 wrote 250. Not in a line that has settled: it keeps its facts. And Urdu in
    // Latin letters is read with its own words, which the comparison does not know.
    let is_one_way = one.lang == two.lang;
    let (mut ones, mut twos) = if late || !is_one_way {
        (read(&one, names), read(&two, names))
    } else {
        (read_beside(&one, names, take(&mut heard.ones)), read_beside(&two, names, take(&mut heard.twos)))
    };
    for d in &heard.differs {
        add_doubted(&one, &mut ones, d.first.as_ref());
        add_doubted(&two, &mut twos, d.second.as_ref());
    }
    // A button has the usual words too, whichever ear its value is from.
    let (on_screen, other) = if heard.show_second { ((&mut two, &twos), (&mut one, &ones)) } else { ((&mut one, &ones), (&mut two, &twos)) };
    on_screen.0.usual = usual(&heard.written, on_screen.1);
    if other.1.iter().any(|piece| piece.kind != "name") {
        // The comparison has these words already, unless one ear wrote Urdu in Latin letters.
        let words = Some(take(&mut heard.other)).filter(|words| is_one_way && !words.text.is_empty());
        other.0.usual = usual(&words.unwrap_or_else(|| ears::written(other.0, None, None)), other.1);
    }
    let there = Together::new(&one, &two);
    let back = there.turned();
    let is_not = |text: &Text, pieces: &[Piece], k: usize| {
        let mut nots = pieces.iter().filter(|piece| piece.kind == "not").map(|piece| text.words_at(piece.at));
        text.words[k].word == NOR || nots.any(|(from, to)| from <= k && k < to)
    };
    let surely = ears::surely_same(&one, &two, [&|k| is_not(&one, &ones, k), &|k| is_not(&two, &twos, k)]);
    let mut pair = Pair { back, there, surely, one, two, ones, twos };
    let (first, second) = (pair.nor_alone(false), pair.nor_alone(true));
    pair.ones.extend(first);
    pair.twos.extend(second);
    if heard.first_lost {
        let new = if late { None } else { only_second(job, ear2, &pair, heard.written) };
        return new.unwrap_or_else(|| one_ear(job, &line, names, Answer::Other(ear2.ms)));
    }
    if !is_one_way {
        pair.or_the_other(&heard);
    }
    let is_yes = job.facts.iter().any(|fact| fact.kind == "yesno" && fact.value == Some(json!("yes")));
    ask_unclear(&mut pair.ones, &mut pair.twos, is_yes);
    both_ears(job, ear2, &pair, heard, names)
}

/// "It's" for "it is", "we're", "I'm", "we'll", "they've": one word with the beginning of the first of two and the end of the second. As they
/// stand from a "not" on: `after` it, or before it and then backwards.
fn is_short_for(short: &[&str], long: &[&str], after: bool) -> bool {
    let ([short], [one, two]) = (short, long) else { return false };
    let (first, second) = if after { (one, two) } else { (two, one) };
    let end = short.strip_prefix(first).and_then(|rest| rest.strip_prefix('\''));
    end.is_some_and(|end| !end.is_empty() && second.ends_with(end))
}

/// "Or" and "and not": the shared rules know it as a "not" only behind a comma.
const NOR: &str = "ولا";

/// Something the shared rules doubt and that is no fact by itself: "a thousand" and "a hundred", INV-4721 and INV-4271. Or that
/// is another value for them: the 150 of "this one fifty".
fn add_doubted(text: &Text, pieces: &mut Vec<Piece>, said: Option<&Said>) {
    let Some(said) = said.filter(|s| s.core.kind != "name") else { return };
    let Some(mut piece) = Piece::of_core(said.core.clone()) else { return };
    piece.at = text.whole(piece.at);
    if said.core.kind == "yesno" && pieces.iter().any(|p| p.kind == "yesno") {
        return;
    }
    let there: Vec<usize> = (0..pieces.len()).filter(|k| overlap(pieces[*k].at, piece.at)).collect();
    if let [first, last] = there[..]
        && last == first + 1
        && said.core.pieces.as_ref().is_some_and(|p| said.core.start <= p.at.0)
    {
        // "9 to 7,000" in a line that has settled: one number, or what stands there.
        let gone: Vec<Piece> = pieces.drain(first..=last).collect();
        piece.covers.extend(gone.into_iter().flat_map(|p| p.covers));
        for p in pieces.iter_mut() {
            p.range = p.range.filter(|(k, _)| *k != first && *k != last).map(|(k, end)| (if k > last { k - 1 } else { k }, end));
        }
        pieces.insert(first, piece);
        return;
    }
    if let Some(k) = there.first() {
        let old = &mut pieces[*k];
        // صبح تین لاکھ, when the other ear wrote تین لاکھ: the comparison says 325,000, the other number that it may be. Read anew it is 300,000 once
        // more, and a doubt with one number two times is none.
        let is_the_other = said.core.or_else.is_some_and(|other| said.core.value.num() == Some(other)) && old.number() != said.core.value.num();
        if (said.core.with_one.is_some() || is_the_other) && said.core.kind == old.kind && there.len() == 1 {
            piece.covers.append(&mut old.covers);
            (piece.range, piece.per) = (old.range, old.per.take());
            *old = piece;
        }
        return;
    }
    let place = pieces.partition_point(|p| p.at < piece.at);
    for (other, _) in pieces.iter_mut().filter_map(|p| p.range.as_mut()) {
        *other += usize::from(*other >= place);
    }
    pieces.insert(place, piece);
}

fn answer(ear2: Option<(u64, bool)>) -> (u32, Option<Ear2>) {
    match ear2 {
        Some((ms, agrees)) => (2, Some(Ear2 { ms, agrees, text: None })),
        None => (1, None),
    }
}

/// What came from ear 2 when its words cannot be used.
#[derive(Clone, Copy, PartialEq)]
enum Answer {
    /// None, or in the wrong letters.
    None,
    /// It heard no word.
    Nothing,
    /// Other words, after this time.
    Other(u64),
}

/// An engine can invent a sentence where nobody spoke, so no fact of it is clear. A line without facts has nothing else that
/// waits: then all its words do.
fn nothing_heard(job: &SecondEar, line: &HeardLine, names: &NameList, word: Option<&Differs>) -> Settled {
    let mut settled = one_ear(job, line, names, Answer::Nothing);
    if settled.facts.is_empty()
        && let Some(said) = word.and_then(|w| w.first.as_ref())
    {
        let text = Text::heard(line.text, line.lang, names);
        let at = text.whole(said.at);
        let words = text.slice(at);
        let heard = Reading { kind: None, value: Some(json!(words)), unit: None, text: words.clone(), ears: 1 };
        let piece = Piece::new("word", heard.value.clone(), at);
        let mut one = fact(&piece, State::Held, vec![heard], [line.start_ms, line.end_ms.max(line.start_ms + 1)]);
        // They are all the words of the line.
        let shown = Text::new(&settled.shown.text, line.lang);
        let on_screen = shown.span_of((0, shown.words.len())).map(|all| shown.place(shown.whole(all)));
        (one.in_heard, one.in_shown) = (Some(text.place(at)), on_screen.unwrap_or(text.place(at)));
        settled.facts.push(one);
    }
    settled
}

/// The reading of an ear that did not hear it. `text`: what it heard there instead.
fn not_heard(text: String) -> Reading {
    Reading { kind: None, value: Some(Value::Null), unit: None, text, ears: 1 }
}

/// Ear 2 is no help: the line stays as ear 1 gave it.
fn one_ear(job: &SecondEar, line: &HeardLine, names: &NameList, answered: Answer) -> Settled {
    let (shown, own, _) = finished(line, names);
    let known = !job.facts.is_empty() || own.is_empty();
    let mut facts = if known { job.facts.clone() } else { own };
    if answered == Answer::None {
        facts = alone(line, facts);
    }
    let (ears, ear2) = answer(if let Answer::Other(ms) = answered { Some((ms, false)) } else { None });
    Settled { line_id: job.line_id.clone(), made_from: job.heard.clone(), shown, ears, ear2, facts }
}

/// Ear 1 wrote in the wrong letters: the words are those of ear 2, and every fact waits for one more ear. Nobody can say that
/// ear 1 heard something else, so that is no doubt. `None` when a fact of ear 1 would have no place in them.
fn only_second(job: &SecondEar, ear2: &Ear2Words, pair: &Pair, written: Written) -> Option<Settled> {
    let screen = Screen::new(written);
    let sounds = Sounds::new(&pair.two, &ear2.words, job.start_ms, job.end_ms);
    let words = pair.one.span_of((0, pair.one.words.len())).map(|s| pair.one.whole(s))?;
    let mut facts = Vec::with_capacity(pair.twos.len());
    for (k, piece) in pair.twos.iter().enumerate() {
        let mut one = fact(piece, State::Held, vec![reading(&pair.two, &pair.twos, k, 1)], sounds.of(piece.at));
        one.in_heard = Some(pair.one.place(words));
        one.in_shown = screen.place(piece.at);
        one.missing = vec!["heard".into()];
        facts.push(one);
    }
    for old in &job.facts {
        let same = facts.iter_mut().find(|f| f.id.is_empty() && value::same(f, old))?;
        same.id.clone_from(&old.id);
        same.in_heard = old.in_heard;
        same.missing.clear();
        same.readings[0].text.clone_from(&old.readings.first()?.text);
        same.readings[0].ears = 2;
        same.ears = Some(2);
    }
    link(&pair.twos, &mut facts, Some);
    let (ears, answer) = answer(Some((ear2.ms, false)));
    let shown = screen.shown(&pair.two, Ear::Ear2);
    Some(Settled { line_id: job.line_id.clone(), made_from: job.heard.clone(), shown, ears, ear2: answer, facts })
}

/// The two ends of each range name each other. `find` gives the place of a piece's fact in the list.
fn link(pieces: &[Piece], facts: &mut [Fact], find: impl Fn(usize) -> Option<usize>) {
    for (k, piece) in pieces.iter().enumerate() {
        let Some((other, end)) = piece.range else { continue };
        if let (Some(here), Some(there)) = (find(k), find(other)) {
            facts[here].range = Some(end_of(&facts[there], there, end));
        }
    }
}

fn both_ears(job: &SecondEar, ear2: &Ear2Words, pair: &Pair, mut heard: Heard, names: &NameList) -> Settled {
    let outcome = pair.compare(&heard);
    let old = owners(&job.facts, &pair.ones.iter().map(|p| (p.kind.as_str(), pair.one.place(p.at))).collect::<Vec<_>>());
    let all_there = (0..job.facts.len()).all(|k| old.contains(&Some(k)));
    let one_by_one = outcome.alone.is_empty() && outcome.both.len() == pair.twos.len();
    let second = heard.show_second && outcome.open.is_empty() && heard.word.is_none() && all_there && one_by_one;
    if heard.show_second && !second {
        heard.written = ears::written(&pair.one, Some(&pair.two), Some(names));
    }
    let heard = &heard;
    let mut build = Build {
        pair,
        screen: Screen::new(heard.written.clone()),
        sounds: Sounds::new(&pair.one, &job.words, job.start_ms, job.end_ms),
        facts: Vec::new(),
        taken: pair.ones.iter().map(|p| p.at).collect(),
        of_piece: vec![None; if second { pair.twos.len() } else { pair.ones.len() }],
        second,
    };
    for (i, j) in &outcome.both {
        build.agreed(*i, *j, heard);
    }
    // Before the doubts: a "not" that only ear 2 heard at the words of such a fact ("a week") is one more reading of it, and no second fact there.
    for i in &outcome.alone {
        build.alone(*i, heard);
    }
    for (one, two) in &outcome.open {
        build.open(*one, *two);
    }
    for (one, k) in build.facts.iter_mut().filter_map(|b| b.one.map(|i| (&mut b.fact, old[i]))) {
        if let Some(k) = k {
            one.id.clone_from(&job.facts[k].id);
        }
    }
    let word = heard.word.as_ref().and_then(|w| Some((w.first.as_ref()?, w.second.as_ref()?)));
    let word = word.is_some_and(|(one, two)| build.word(one, two));
    build.keep_old(&job.facts, &old);
    let agrees = outcome.open.is_empty() && !word && heard.same_words;
    let Build { screen, facts, of_piece, .. } = build;
    let (mut facts, moved) = in_order(facts);
    let pieces = if second { &pair.twos } else { &pair.ones };
    link(pieces, &mut facts, |k| of_piece[k].map(|n| moved[n]));
    wait_for_partners(&mut facts);
    let shown = if second { screen.shown(&pair.two, Ear::Ear2) } else { screen.shown(&pair.one, Ear::Ear1) };
    let (ears, answer) = answer(Some((ear2.ms, agrees)));
    Settled { line_id: job.line_id.clone(), made_from: job.heard.clone(), shown, ears, ear2: answer, facts }
}

/// What was said, with the words around it: "ما" as "ما نقدر", "15%" as "15% discount".
fn widened(text: &Text, at: Span, said: &str, words: (usize, usize)) -> String {
    let wide = text.span_of(words).map_or(at, |s| text.whole(s));
    let (before, behind) = (text.slice((wide.0.min(at.0), at.0)), text.slice((at.1, wide.1.max(at.1))));
    format!("{before}{said}{behind}")
}

/// All words of an ear that stand where the other one heard a name (`instead`), when no fact has one of them. Of "Khalid Al Mansoori"
/// it may have heard only the first word in another way: whoever picks one of the two gets the other words once, not twice or never.
fn all_beside(at: Span, (text, pieces): (&Text, &[Piece]), instead: Option<(usize, usize)>) -> Span {
    let own = text.words_at(at);
    let all = instead.filter(|all| all.0 <= own.0 && own.1 <= all.1).and_then(|all| text.span_of(all)).map(|all| text.whole(all));
    all.filter(|all| !pieces.iter().any(|piece| overlap(piece.at, *all))).unwrap_or(at)
}

/// The facts by their place on the screen, and where each one went.
fn in_order(facts: Vec<Built>) -> (Vec<Fact>, Vec<usize>) {
    let mut order: Vec<usize> = (0..facts.len()).collect();
    order.sort_by_key(|k| facts[*k].fact.in_shown);
    let mut moved = vec![0; facts.len()];
    for (new, old) in order.iter().enumerate() {
        moved[*old] = new;
    }
    let mut all: Vec<(usize, Fact)> = facts.into_iter().enumerate().map(|(k, b)| (moved[k], b.fact)).collect();
    all.sort_by_key(|(k, _)| *k);
    (all.into_iter().map(|(_, f)| f).collect(), moved)
}

/// Which fact of `line.final` each of these is. One word can hold two of them, a "not" and the name behind it: an older fact is one
/// of them only, and the one that is most like it comes first.
fn owners(old: &[Fact], new: &[(&str, crate::record::Place)]) -> Vec<Option<usize>> {
    type Is = fn(&Fact, &str, crate::record::Place) -> bool;
    let touches: Is = |f, _, at| f.in_heard.is_some_and(|[from, to]| from < at[1] && at[0] < to);
    let same_kind: Is = |f, kind, at| f.kind == kind && f.in_heard.is_some_and(|[from, to]| from < at[1] && at[0] < to);
    let exact: Is = |f, kind, at| f.kind == kind && f.in_heard == Some(at);
    let mut found: Vec<Option<usize>> = vec![None; new.len()];
    for is_it in [exact, same_kind, touches] {
        for (n, (kind, at)) in new.iter().enumerate() {
            if found[n].is_none() {
                found[n] = (0..old.len()).find(|k| !found.contains(&Some(*k)) && is_it(&old[*k], kind, *at));
            }
        }
    }
    found
}

// ---------------------------------------------------------------- the comparison

/// The groups of the shared rules: a price is compared with a number, a Friday with "tomorrow", never a price with a Friday.
fn group(kind: &str) -> u8 {
    match kind {
        "not" => 0,
        "month" | "weekday" | "day" | "prayer" | "event" => 1,
        "per" => 2,
        "name" => 3,
        "yesno" => 4,
        _ => 5,
    }
}

fn same_piece(a: (&Text, &Piece), b: (&Text, &Piece)) -> bool {
    let words = |(text, piece): (&Text, &Piece)| text.slice(piece.at);
    match (a.1.kind.as_str(), b.1.kind.as_str()) {
        ("name", "name") => match (&a.1.name_id, &b.1.name_id) {
            (Some(x), Some(y)) => x == y,
            (None, None) => value::alike(&words(a), &words(b)),
            _ => false,
        },
        ("yesno", "yesno") => a.1.value == b.1.value,
        // "The 15th" and "15 January" can be one day, and only one ear has heard the month. So it is with a year.
        _ => matches!((&a.1.core, &b.1.core), (Some(x), Some(y)) if ears::same(x, y) && !ears::is_part_in_one(x, y)),
    }
}

/// One ear has "17 May", and what the other one wrote there says only the 17, or only May: it lost the other word, or has it as a fact of its own.
fn is_part_of_date(part: &Piece, date: &Piece) -> bool {
    let of_date = |key: &str| date.value.as_ref().and_then(|value| value.get(key));
    let (Some(day), Some(month), Some(value)) = (of_date("day"), of_date("month"), part.value.as_ref()) else { return false };
    date.kind == "date"
        && match part.kind.as_str() {
            "month" => value == month,
            "number" => part.unit.is_none() && part.number() == day.as_f64(),
            "date" => value.get("day") == Some(day) && value.get("month").is_none(),
            _ => false,
        }
}

fn is_next_to(text: &Text, a: Span, b: Span) -> bool {
    let (a, b) = (text.words_at(a), text.words_at(b));
    a.1 == b.0 || b.1 == a.0
}

/// The same with one word between them, the "and".
fn is_next_to_or_and(text: &Text, a: Span, b: Span) -> bool {
    let (a, b) = (text.words_at(a), text.words_at(b));
    a.1 == b.0 || a.1 + 1 == b.0
}

impl Pair<'_> {
    /// "Subah teen lakh" and صبح تین لاکھ: both ears wrote 300,000, and it may be 325,000. The comparison names the other number itself, but it reads
    /// both ears in the letters of the line, and of the ear with the other letters it knows nothing.
    fn or_the_other(&mut self, heard: &Heard) {
        for (i, j) in self.compare(heard).both {
            let other = |piece: &Piece| piece.core.as_ref()?.or_else;
            let Some(more) = other(&self.ones[i]).or_else(|| other(&self.twos[j])) else { continue };
            let piece = &mut self.twos[j];
            if let Some(core) = piece.core.as_mut() {
                core.value = more.into();
                core.also.clear();
                piece.value = value::of_core(core);
                piece.also.clear();
            }
        }
    }

    fn compare(&self, heard: &Heard) -> Outcome {
        let mut both = self.the_same(heard);
        both.extend(self.nots(heard));
        let (mut left, mut right) = (vec![true; self.ones.len()], vec![true; self.twos.len()]);
        for (i, j) in &both {
            (left[*i], right[*j]) = (false, false);
        }
        let (mut open, mut alone) = (Vec::new(), Vec::new());
        for (j, is_free) in right.iter_mut().enumerate() {
            let said = self.said_twice(j);
            if *is_free && said.len() == 2 && said.iter().all(|i| left[*i]) {
                *is_free = false;
                said.iter().for_each(|i| left[*i] = false);
                alone.extend(said);
            }
        }
        for (i, is_free) in left.iter_mut().enumerate().filter(|(_, is_free)| **is_free) {
            let Some(there) = self.misspelt(i) else { continue };
            let of_it: Vec<usize> = (0..self.twos.len()).filter(|j| overlap(self.two.words_at(self.twos[*j].at), there)).collect();
            if of_it.iter().all(|j| right[*j]) {
                of_it.iter().for_each(|j| right[*j] = false);
                // "الأربعة أو الخميس": one more day of ear 2 at this place, which ear 1 has not, is asked as with the right spelling.
                let (kind, here) = (self.ones[i].kind.as_str(), self.one.words_at(self.ones[i].at));
                let is_other = |other: &Piece| group(&other.kind) == group(kind) || (kind, other.kind.as_str()) == ("weekday", "date");
                *is_free = (0..self.twos.len()).any(|j| right[j] && is_other(&self.twos[j]) && self.there.faces(here, self.two.words_at(self.twos[j].at)));
                alone.extend((!*is_free).then_some(i));
            }
        }
        self.names(heard, &mut left, &mut right, &mut open);
        self.values(heard, &mut left, &mut right, &mut open);
        // Nobody has to choose between a date and its month, or between "May 16" and a "مايو 16" that is read as two facts, whichever ear has them so.
        // The other ear has not heard all of it as one date, so it waits for one more ear and is not sure. The same day without a month is asked:
        // nobody else has heard the month. And so is a day where ear 1 has only the month: the day is not on the screen. And a year that only one ear has.
        let twos_in_open = open.iter().filter_map(|(_, two)| if let Side::Fact(j) = two { Some(*j) } else { None });
        let paired: Vec<usize> = both.iter().map(|pair| pair.1).chain(twos_in_open).collect();
        open.retain_mut(|pair| {
            let (Side::Fact(i), Side::Fact(j)) = *pair else { return true };
            let (one, two) = (&self.ones[i], &self.twos[j]);
            if one.core.as_ref().zip(two.core.as_ref()).is_some_and(|(a, b)| ears::is_year_in_one(a, b)) {
                // Both ears have heard the year, and one of them wrote it as a number of its own. It waits, and nobody is asked for it.
                if let Some(k) = self.year_behind(true, [Some(j), None], one).filter(|k| right[*k]) {
                    right[k] = false;
                } else if let Some(k) = self.year_behind(false, [Some(i), None], two).filter(|k| left[*k]) {
                    left[k] = false;
                    alone.push(k);
                } else {
                    return true;
                }
            } else if is_part_of_date(two, one) {
                let is_free = |k: &Option<usize>| k.is_none_or(|k| !paired.contains(&k));
                let month = if two.kind == "month" { Some(Some(j)) } else { self.month_beside(true, j, one).filter(is_free) };
                let Some(month) = month else { return true };
                if let Some(k) = month {
                    right[k] = false;
                }
                if self.lacks_year(true, [Some(j), month], one) {
                    return true;
                }
            } else if is_part_of_date(one, two) {
                let is_day = |d: &usize| left[*d] && self.ones[*d].kind != "month" && is_part_of_date(&self.ones[*d], two);
                let is_its_day = |d: &usize| is_day(d) && self.month_beside(false, *d, two) == Some(Some(i));
                let is_left = |k: &Option<usize>| k.is_none_or(|k| left[k]);
                let other = if one.kind == "month" { (0..left.len()).find(is_its_day).map(Some) } else { self.month_beside(false, i, two).filter(is_left) };
                let Some(other) = other else { return true };
                other.iter().for_each(|k| left[*k] = false);
                if self.lacks_year(false, [Some(i), other], two) {
                    // The day is asked, and both ears have heard the month.
                    let (day, month) = if one.kind == "month" { (other, Some(i)) } else { (Some(i), other) };
                    pair.0 = day.map_or(pair.0, Side::Fact);
                    alone.extend(month);
                    return true;
                }
                alone.extend(other);
            } else {
                return true;
            }
            alone.push(i);
            false
        });
        // A "no" that is said twice ("لا ما نقدر") needs its partner once. Every other "not" that the other ear has nowhere is a doubt, also
        // where the shared rules see none because that ear wrote a word there that may hold one: nobody has heard it a second time.
        // An answer is its partner only when it is the same word: "No, no, we can't", and never "No, not on Friday".
        let is_twice = |piece: &Piece, own: &Text, shared: &Piece| {
            let word = |at: Span| own.words_at(at).0;
            let is_same = || own.words.get(word(piece.at)).map(|token| &token.word) == own.words.get(word(shared.at)).map(|token| &token.word);
            is_next_to(own, piece.at, shared.at) && (shared.kind == "not" || (shared.kind == "yesno" && is_same()))
        };
        let nowhere = |piece: &Piece, second: bool, shared: &[&Piece]| {
            let own = if second { &self.two } else { &self.one };
            piece.kind == "not" && !shared.iter().any(|one| is_twice(piece, own, one)) && !self.stands_in(piece, second)
        };
        let first_nots: Vec<&Piece> = both.iter().map(|pair| &self.ones[pair.0]).collect();
        let second_nots: Vec<&Piece> = both.iter().map(|pair| &self.twos[pair.1]).collect();
        for i in (0..self.ones.len()).filter(|i| left[*i]) {
            let differs = heard.differs.iter().filter_map(|d| d.first.as_ref());
            if self.settled(&self.ones[i], differs) && !nowhere(&self.ones[i], false, &first_nots) {
                alone.push(i);
            } else {
                open.push((Side::Fact(i), Side::Nothing));
            }
        }
        let second = |j: &usize| self.settled(&self.twos[*j], heard.differs.iter().filter_map(|d| d.second.as_ref()));
        open.extend((0..self.twos.len()).filter(|j| right[*j] && (!second(j) || nowhere(&self.twos[*j], true, &second_nots))).map(|j| (Side::Nothing, Side::Fact(j))));
        Outcome { both, open, alone }
    }

    /// The other ear wrote the same word at the same place, and only a comma makes a "not" of it: "03791، ولا تعطيه" and "03791 ولا تعطيه". Both
    /// have heard it.
    fn stands_in(&self, piece: &Piece, second: bool) -> bool {
        let (own, other, surely, pieces) = if second { (&self.two, &self.one, &self.surely[1], &self.ones) } else { (&self.one, &self.two, &self.surely[0], &self.twos) };
        let (first, end) = own.words_at(piece.at);
        if end != first + 1 {
            return false;
        }
        // The word before it and the one behind it, in the other text; at the beginning and at the end of the line there is none.
        let before = first.checked_sub(1).map(|k| surely[k]);
        let behind = surely.get(end).copied();
        (0..other.words.len()).any(|n| {
            let is_free = !pieces.iter().any(|piece| piece.kind == "not" && overlap(piece.at, (other.words[n].start, other.words[n].end)));
            let is_there = before == n.checked_sub(1).map(Some) && behind == (n + 1 < other.words.len()).then_some(Some(n + 1));
            is_free && is_there && other.words[n].word == own.words[first].word
        })
    }

    /// The shared rules have this fact too, and what only one ear has of it is no doubt for them ("a week", a "no" said twice).
    /// Answers and names, and what this crate reads in another way, they do not know.
    fn settled<'s>(&self, piece: &Piece, mut doubts: impl Iterator<Item = &'s Said>) -> bool {
        self.shared(piece) && !doubts.any(|s| piece.covers.contains(&s.at))
    }

    fn shared(&self, piece: &Piece) -> bool {
        self.one.lang == self.two.lang
            && piece.covers.len() == 1
            && piece.core.as_ref().is_some_and(|c| c.start == piece.covers[0].0 as i64)
    }

    /// What the shared rules still doubt stays a doubt.
    fn doubted(&self, i: usize, j: usize, heard: &Heard) -> bool {
        let (one, two) = (&self.ones[i], &self.twos[j]);
        let is = |p: &Piece, said: &Option<Said>| said.as_ref().is_some_and(|s| s.core.kind == p.kind && p.covers.contains(&s.at));
        self.shared(one) && self.shared(two) && heard.differs.iter().any(|d| is(one, &d.first) || is(two, &d.second))
    }

    /// The longest row of equal facts in each group, as the shared rules find it.
    fn the_same(&self, heard: &Heard) -> Vec<(usize, usize)> {
        let mut out = Vec::new();
        for g in 1..=5 {
            let of = |list: &[Piece]| -> Vec<usize> { (0..list.len()).filter(|k| group(&list[*k].kind) == g).collect() };
            let (a, b) = (of(&self.ones), of(&self.twos));
            let same = |i: usize, j: usize| same_piece((&self.one, &self.ones[i]), (&self.two, &self.twos[j]));
            let equal: Vec<Vec<bool>> = a.iter().map(|i| b.iter().map(|j| same(*i, *j)).collect()).collect();
            let mut long = vec![vec![0_usize; b.len() + 1]; a.len() + 1];
            for x in (0..a.len()).rev() {
                for y in (0..b.len()).rev() {
                    long[x][y] = if equal[x][y] { long[x + 1][y + 1] + 1 } else { long[x + 1][y].max(long[x][y + 1]) };
                }
            }
            let (mut x, mut y) = (0, 0);
            while x < a.len() && y < b.len() {
                if equal[x][y] && long[x][y] == long[x + 1][y + 1] + 1 {
                    if !self.doubted(a[x], b[y], heard) && !self.changed_places(a[x], b[y]) {
                        out.push((a[x], b[y]));
                    }
                    (x, y) = (x + 1, y + 1);
                } else if long[x + 1][y] >= long[x][y + 1] {
                    x += 1;
                } else {
                    y += 1;
                }
            }
        }
        out
    }

    /// 30% and 70% the other way round: where ear 1 has this 30%, ear 2 has another percent.
    fn changed_places(&self, i: usize, j: usize) -> bool {
        let (here, there) = (self.one.words_at(self.ones[i].at), self.two.words_at(self.twos[j].at));
        let other = |list: &[Piece], text: &Text, own: usize, faces: &dyn Fn((usize, usize)) -> bool| {
            (0..list.len()).any(|k| k != own && list[k].kind == list[own].kind && faces(text.words_at(list[k].at)))
        };
        !self.there.faces(here, there)
            && (other(&self.twos, &self.two, j, &|w| self.there.faces(here, w))
                || other(&self.ones, &self.one, i, &|w| self.back.faces(there, w)))
    }

    /// The words from a "not" up to the next one that both ears surely wrote, and where that one is in ear 2's words. `None`: the line ends first.
    fn beside(&self, second: bool, at: (usize, usize), after: bool) -> (Vec<&str>, Option<usize>) {
        let (text, other) = if second { (&self.two, &self.surely[1]) } else { (&self.one, &self.surely[0]) };
        let row: Vec<usize> = if after { (at.1..text.words.len()).collect() } else { (0..at.0).rev().collect() };
        let mut words = Vec::new();
        for k in row {
            if let Some(there) = other[k] {
                return (words, Some(if second { k } else { there }));
            }
            words.push(text.words[k].word.as_str());
        }
        (words, None)
    }

    /// Each [`NOR`] that the other ear has not at the same place: nobody knows whether something was denied there.
    fn nor_alone(&self, second: bool) -> Vec<Piece> {
        let (own, other, pieces) = if second { (&self.two, &self.one, &self.twos) } else { (&self.one, &self.two, &self.ones) };
        let nors = |text: &Text| -> Vec<usize> { (0..text.words.len()).filter(|k| text.words[*k].word == NOR).collect() };
        let theirs = nors(other);
        let word = |k: usize| (k, k + 1);
        let is_alone = |k: &usize| !theirs.iter().any(|n| if second { self.is_one_place(word(*n), word(*k)) } else { self.is_one_place(word(*k), word(*n)) });
        let places = nors(own).into_iter().filter(is_alone).map(|k| (own.words[k].start, own.words[k].end));
        let new = places.filter(|at| !pieces.iter().any(|piece| overlap(piece.at, *at)));
        new.map(|at| Piece { covers: vec![at], ..Piece::new("not", Some(json!("not")), at) }).collect()
    }

    /// Whether these two "not" are one that both ears heard: "We do not agree, but we pay" and "We do agree, but we do not pay" have one each.
    /// It stands between the same two words in both, and beside one of them. On the other side one word may be another one ("not five" and
    /// "not 5") when the other ear has it nowhere else, or the same letters in two words, or the "not" of one ear holds it ("do not", "don't").
    fn at_one_place(&self, i: usize, j: usize) -> bool {
        let (here, there) = (self.one.words_at(self.ones[i].at), self.two.words_at(self.twos[j].at));
        // The shared rules know nothing of a word that may hold a "not", or of one in another language than its line.
        let words = |text: &Text, (from, to): (usize, usize)| text.words[from..to].iter().map(|token| token.word.clone()).collect::<Vec<_>>();
        let (first, second) = (words(&self.one, here), words(&self.two, there));
        // And [`NOR`] may be an "or", which is no "not" at all.
        let is_known = self.ones[i].core.is_some() && self.twos[j].core.is_some() && ![&first, &second].iter().any(|not| not.iter().any(|word| word == NOR));
        self.is_one_place(here, there) && (is_known || first == second)
    }

    fn is_one_place(&self, here: (usize, usize), there: (usize, usize)) -> bool {
        let of = |text: &Text, (from, to): (usize, usize)| text.words[from..to].iter().map(|token| token.word.clone()).collect::<Vec<_>>();
        let (first, second) = (of(&self.one, here), of(&self.two, there));
        let is_other = |word: &&str, text: &Text| !first.iter().chain(&second).any(|own| own == word) && text.words.iter().any(|token| token.word == **word);
        let sides = [false, true].map(|after| (self.beside(false, here, after), self.beside(true, there, after)));
        let is_close = |text: &Text, at: (usize, usize), after: bool| text.behind(if after { at.1 - 1 } else { at.0 - 1 }).iter().all(|c| c.is_whitespace());
        let letters = |words: &[&str], after: bool| if after { words.concat() } else { words.iter().rev().copied().collect::<String>() };
        let fits = sides.iter().zip([false, true]).all(|(((one, a), (two, b)), after)| {
            let is_one_word = one.len() < 2 && two.len() < 2;
            let holds = || self.holds(one, two, (&self.one, here), &second, after) && self.holds(two, one, (&self.two, there), &first, after);
            let is_short = || (is_short_for(one, two, after) || is_short_for(two, one, after)) && is_close(&self.one, here, after) && is_close(&self.two, there, after);
            let is_free = || !one.iter().any(|word| is_other(word, &self.two)) && !two.iter().any(|word| is_other(word, &self.one));
            a == b && (one == two || is_short() || (is_free() && (letters(one, after) == letters(two, after) || (is_one_word && (first == second || holds())))))
        });
        fits && sides.iter().any(|((one, _), (two, _))| one.is_empty() && two.is_empty())
    }

    /// Two ears wrote a "not" in two ways, and `own` is the word that one of them has beside it. The other ear has that word in its "not", at
    /// the same end and with no comma between them: "do not" and "don't", and never "we can, not today" and "we can't, today", or ندفع ما and
    /// ماندفع. Or it has another word there, and no part of this one.
    fn holds(&self, own: &[&str], others: &[&str], (text, at): (&Text, (usize, usize)), not: &[String], after: bool) -> bool {
        let Some(word) = own.first() else { return true };
        if !others.is_empty() {
            return word.chars().count() < 2 || !not.iter().any(|not| not.contains(word));
        }
        let gap = if after { at.1 - 1 } else { at.0 - 1 };
        let is_close = text.behind(gap).iter().all(|c| c.is_whitespace());
        // "Will" and "shall" change their letters in "won't" and "shan't".
        let is_changed = |not: &str| word.ends_with("ll") && not.ends_with('t') && not.chars().next() == word.chars().next();
        is_close && if after { not.last().is_some_and(|not| not.ends_with(word)) } else { not.first().is_some_and(|not| not.starts_with(word) || is_changed(not)) }
    }

    /// Every "not" that both ears heard at one place, and that the shared rules do not doubt.
    fn nots(&self, heard: &Heard) -> Vec<(usize, usize)> {
        let of = |list: &[Piece]| -> Vec<usize> { (0..list.len()).filter(|k| list[*k].kind == "not").collect() };
        let mut free = of(&self.twos);
        let mut out = Vec::new();
        for i in of(&self.ones) {
            if let Some(n) = free.iter().position(|j| self.at_one_place(i, *j) && !self.doubted(i, *j, heard)) {
                out.push((i, free.remove(n)));
            }
        }
        out
    }

    /// Where one ear heard a name of the list and the other one something else.
    fn names(&self, heard: &Heard, left: &mut [bool], right: &mut [bool], open: &mut Vec<(Side, Side)>) {
        for d in heard.differs.iter().filter(|d| [&d.first, &d.second].into_iter().flatten().any(|s| s.core.kind == "name")) {
            let side = |said: &Option<Said>, pieces: &[Piece], free: &[bool], text: &Text| match said {
                None => Side::Nothing,
                Some(s) => match pieces.iter().position(|p| overlap(p.at, s.at)) {
                    Some(k) if free[k] => Side::Fact(k),
                    Some(_) => Side::Nothing, // both ears heard what stands here
                    None => Side::Words(text.whole(s.at)),
                },
            };
            let (one, two) = match (side(&d.first, &self.ones, left, &self.one), side(&d.second, &self.twos, right, &self.two)) {
                (Side::Fact(i), Side::Words(at)) => {
                    (Side::Fact(i), Side::Words(all_beside(at, (&self.two, &self.twos), self.there.instead(self.one.words_at(self.ones[i].at)))))
                }
                (Side::Words(at), Side::Fact(j)) => {
                    (Side::Words(all_beside(at, (&self.one, &self.ones), self.back.instead(self.two.words_at(self.twos[j].at)))), Side::Fact(j))
                }
                both => both,
            };
            if !matches!((one, two), (Side::Fact(_), Side::Fact(_) | Side::Words(_)) | (Side::Words(_), Side::Fact(_))) {
                continue; // one of them alone is found below
            }
            if let Side::Fact(i) = one {
                left[i] = false;
            }
            if let Side::Fact(j) = two {
                right[j] = false;
            }
            open.push((one, two));
        }
    }

    /// Where ear 2 has the [`MISSPELT`] words of this fact of ear 1. Not when they are a part of something longer ("الأربعة عشر"), when a number, an
    /// "and" or an "of" goes on behind them ("الأربعة و 20", "الأربعة من الشهر"), or behind "کے", where the second word is a verb.
    fn misspelt(&self, i: usize) -> Option<(usize, usize)> {
        let (piece, two) = (&self.ones[i], &self.two);
        let of_it = |(lang, kind, value, _): &&(&str, &str, &str, [&str; 2])| *lang == two.lang && piece.kind == *kind && piece.value == Some(json!(value));
        let (lang, _, _, wrong) = MISSPELT.iter().find(of_it)?;
        let wrong = wrong.map(|word| fold(word, lang));
        let here = self.one.words_at(piece.at);
        let is_free = |(from, to): (usize, usize)| {
            let is_longer = |other: &Piece| {
                let at = two.words_at(other.at);
                overlap(at, (from, to)) && (at.0 < from || at.1 > to) || at.0 == to && other.number().is_some()
            };
            let is_word = |k: usize, words: &[&str]| two.words.get(k).is_some_and(|token| words.iter().any(|word| token.word == fold(word, lang)));
            !self.twos.iter().any(is_longer) && !is_word(to, &["و", "من"]) && !(from > 0 && is_word(from - 1, &["کے"]))
        };
        let places = (0..two.words.len().saturating_sub(1)).filter(|k| (0..2).all(|n| two.words[k + n].word == wrong[n])).map(|k| (k, k + 2));
        places.filter(|there| self.there.faces(here, *there)).find(|there| is_free(*there))
    }

    /// The month of this date where one ear has it as a word of its own beside the day. The fact that it is, or no fact.
    fn month_beside(&self, second: bool, day: usize, date: &Piece) -> Option<Option<usize>> {
        self.month_before(second, day, date).or_else(|| self.month_behind(second, day, date).map(Some))
    }

    /// Whether this date has a year that the other ear has not.
    fn lacks_year(&self, second: bool, beside: [Option<usize>; 2], date: &Piece) -> bool {
        date.value.as_ref().is_some_and(|value| value.get("year").is_some()) && self.year_behind(second, beside, date).is_none()
    }

    /// The year of this date where the other ear wrote it as a number of its own: right behind the day or the month, or behind one of [`YEAR_WORDS`].
    /// Another 2026 of that line is of a budget or a price.
    fn year_behind(&self, second: bool, beside: [Option<usize>; 2], date: &Piece) -> Option<usize> {
        let (text, pieces) = if second { (&self.two, &self.twos) } else { (&self.one, &self.ones) };
        let year = date.value.as_ref().and_then(|value| value.get("year")).and_then(Value::as_f64)?;
        let is_year = |piece: &Piece, at: usize| {
            let from = text.words_at(piece.at).0;
            let is_beside = from == at || from == at + 1 && YEAR_WORDS.iter().any(|word| fold(word, text.lang) == text.words[at].word);
            piece.kind == "number" && piece.number() == Some(year) && is_beside && !(at..=from).any(|w| Text::stops(text.behind(w - 1)))
        };
        beside.into_iter().flatten().map(|k| text.words_at(pieces[k].at).1).find_map(|at| pieces.iter().position(|piece| is_year(piece, at)))
    }

    /// Behind the day, and one or two words between them that say nothing: "28 آ نومبر". Not when another day follows the month: "17 آف مئی کی 20" has no
    /// month for the 17.
    fn month_behind(&self, second: bool, day: usize, date: &Piece) -> Option<usize> {
        let (text, pieces) = if second { (&self.two, &self.twos) } else { (&self.one, &self.ones) };
        let to = text.words_at(pieces[day].at).1;
        let is_it = |piece: &Piece| piece.kind == "month" && is_part_of_date(piece, date) && (to..=to + 2).contains(&text.words_at(piece.at).0);
        let k = pieces.iter().position(is_it)?;
        let from = text.words_at(pieces[k].at).0;
        let is_stray = |w: usize| {
            let word = text.words[w].word.as_str();
            let says_nothing = word.chars().count() == 1 && word != "و" || BEHIND_ITS_DAY.iter().any(|of| fold(of, text.lang) == word);
            says_nothing && !pieces.iter().any(|piece| overlap(text.words_at(piece.at), (w, w + 1)))
        };
        let is_a_day = |piece: &Piece| piece.kind != "month" && piece.number().is_none_or(|n| n <= 31.0);
        let has_its_own = (0..pieces.len()).any(|other| other != day && is_a_day(&pieces[other]) && self.month_before(second, other, date) == Some(Some(k)));
        ((to..from).all(is_stray) && (to - 1..from).all(|w| !Text::stops(text.behind(w))) && !has_its_own).then_some(k)
    }

    /// The month of this date where one ear wrote it right before the day, with one word of [`BEFORE_ITS_DAY`] between them or none. The fact that it is,
    /// or no fact: ماي is "my" and "water" too, and the reader takes it for a month only when the day behind it ends its part of the line.
    fn month_before(&self, second: bool, day: usize, date: &Piece) -> Option<Option<usize>> {
        let (text, pieces) = if second { (&self.two, &self.twos) } else { (&self.one, &self.ones) };
        let (from, to) = text.words_at(pieces[day].at);
        let before = |k: usize| k.checked_sub(1).filter(|k| !Text::stops(text.behind(*k)));
        let mut at = before(from)?;
        if BEFORE_ITS_DAY.iter().any(|word| fold(word, text.lang) == text.words[at].word) {
            at = before(at)?;
        }
        // In "the 9th of August, 12th" the month belongs to the 9th.
        if let Some(k) = pieces.iter().position(|piece| overlap(text.words_at(piece.at), (at, at + 1))) {
            return (pieces[k].kind == "month" && is_part_of_date(&pieces[k], date)).then_some(Some(k));
        }
        let words = format!("{} {}", text.words[at].text, text.slice(text.span_of((from, to))?));
        let part_of = |value: &Value| ["day", "month"].map(|part| value.get(part).cloned());
        let is_date = |own: &Core| own.kind == "date" && value::of_core(own).as_ref().map(part_of) == date.value.as_ref().map(part_of);
        key_facts::read(&words, Some(text.lang)).iter().any(is_date).then_some(None)
    }

    /// "Fifteen. One five." and "15.15": ear 1 has one bare number two times, somebody says it again, and ear 2 wrote the same digits with a point
    /// between them. With a coin it may be a price. The two facts of ear 1, or fewer when it is no such number.
    fn said_twice(&self, j: usize) -> Vec<usize> {
        let piece = &self.twos[j];
        let words = self.two.slice(piece.at);
        let twice = words.trim_end_matches('.').split_once('.').filter(|(one, two)| one == two && piece.kind == "number" && piece.unit.is_none());
        let Some(value) = twice.and_then(|(one, _)| one.parse::<f64>().ok()) else { return Vec::new() };
        let is_it = |i: &usize| {
            let own = &self.ones[*i];
            own.kind == "number" && own.unit.is_none() && own.number() == Some(value) && self.there.faces(self.one.words_at(own.at), self.two.words_at(piece.at))
        };
        (0..self.ones.len()).filter(is_it).collect()
    }

    /// The "3" of "3 و 200 ألف درهم", where the other ear wrote 63,000: a piece of one number, and nothing that somebody has to be asked about for
    /// itself. Its number stands right behind it, with the "and" of Arabic between them. `k`: which one that is.
    fn is_front_of(&self, j: usize, k: usize) -> bool {
        let (small, large) = (&self.twos[j], &self.twos[k]);
        let is_small = small.kind == "number" && small.unit.is_none() && small.number().is_some_and(|v| (1.0..10.0).contains(&v) && v.fract() == 0.0);
        let and = || self.two.slice((small.at.1.min(large.at.0), large.at.1)).trim_start().starts_with('و');
        self.two.lang == "ar" && is_small && large.number().is_some_and(|v| v >= 1_000.0) && is_next_to_or_and(&self.two, small.at, large.at) && and()
    }

    /// 15 and 50: two values at the same place of the two texts. Otherwise the pair of the shared rules, when it is near.
    fn values(&self, heard: &Heard, left: &mut [bool], right: &mut [bool], open: &mut Vec<(Side, Side)>) {
        let words = |k: usize, there: bool| if there { self.two.words_at(self.twos[k].at) } else { self.one.words_at(self.ones[k].at) };
        let far = |i: usize, j: usize| self.there.position(words(i, false).0).abs_diff(words(j, true).0);
        let mut close = |i: usize, j: usize, left: &mut [bool], right: &mut [bool]| {
            (left[i], right[j]) = (false, false);
            open.push((Side::Fact(i), Side::Fact(j)));
        };
        let at =
            |pieces: &[Piece], said: &Option<Said>| pieces.iter().position(|p| said.as_ref().is_some_and(|s| p.covers.contains(&s.at)));
        // "The 9th of August, 12th" and "the 9th, 12th of August": the shared rules know which day is which, and the month has moved the places.
        for d in heard.differs.iter().filter(|d| matches!((&d.first, &d.second), (Some(x), Some(y)) if ears::is_part_in_one(&x.core, &y.core))) {
            if let (Some(i), Some(j)) = (at(&self.ones, &d.first), at(&self.twos, &d.second))
                && left[i]
                && right[j]
            {
                close(i, j, left, right);
            }
        }
        for i in 0..self.ones.len() {
            if !left[i] || self.ones[i].kind == "not" {
                continue;
            }
            let here = words(i, false);
            let together = |j: usize| self.there.faces(here, words(j, true));
            let best = (0..self.twos.len())
                .filter(|j| right[*j] && self.twos[*j].kind != "not" && together(*j))
                .min_by_key(|j| (group(&self.twos[*j].kind) != group(&self.ones[i].kind), (0..self.twos.len()).any(|k| right[k] && together(k) && self.is_front_of(*j, k)), far(i, *j)));
            if let Some(j) = best {
                close(i, j, left, right);
                // Ear 1 has one number for the two pieces, or one date for a day and a month, so they are one question or none.
                let is_of_it = |k: usize| self.is_front_of(k, j) || is_part_of_date(&self.twos[j], &self.ones[i]) && is_part_of_date(&self.twos[k], &self.ones[i]);
                if let Some(other) = (0..self.twos.len()).find(|k| right[*k] && together(*k) && is_of_it(*k)) {
                    right[other] = false;
                }
            }
        }
        for d in &heard.differs {
            if let (Some(i), Some(j)) = (at(&self.ones, &d.first), at(&self.twos, &d.second))
                && left[i]
                && right[j]
                && far(i, j) <= 3
            {
                close(i, j, left, right);
            }
        }
        // "yes" and "no" belong together wherever they stand
        let answer = |pieces: &[Piece], free: &[bool]| (0..pieces.len()).find(|k| free[*k] && pieces[*k].kind == "yesno");
        if let (Some(i), Some(j)) = (answer(&self.ones, left), answer(&self.twos, right)) {
            close(i, j, left, right);
        }
    }
}

// ---------------------------------------------------------------- the facts

struct Built {
    fact: Fact,
    /// The fact of ear 1 it comes from.
    one: Option<usize>,
    /// Its place in ear 1's words.
    at: Span,
}

struct Build<'a> {
    pair: &'a Pair<'a>,
    screen: Screen,
    sounds: Sounds,
    facts: Vec<Built>,
    /// Places in ear 1's words that belong to a fact.
    taken: Vec<Span>,
    /// The fact of each piece of the text that is shown.
    of_piece: Vec<Option<usize>>,
    /// The words of ear 2 are shown.
    second: bool,
}

impl Build<'_> {
    fn push(&mut self, mut fact: Fact, one: Option<usize>, at: Span) {
        let pair = self.pair;
        fact.in_heard = Some(pair.one.place(at));
        if !self.second {
            fact.in_shown = self.screen.place(at);
            if let Some(i) = one {
                self.of_piece[i] = Some(self.facts.len());
            }
        }
        self.facts.push(Built { fact, one, at });
    }

    fn agreed(&mut self, i: usize, j: usize, heard: &Heard) {
        let pair = self.pair;
        let piece = &pair.ones[i];
        // What stands on the screen tells the unit and the "about".
        let shown = if self.second { &pair.twos[j] } else { piece };
        let cores = piece.core.as_ref().zip(pair.twos[j].core.as_ref());
        let is_half = cores.is_some_and(|(one, two)| half_a_rate(one, two));
        let quiet = is_half || self.sounds.unsure(piece.at) || heard.quiet.iter().any(|q| overlap(*q, piece.at));
        let state = if quiet || shown.value.is_none() { State::Held } else { State::Clear };
        let nobody = is_half || cores.is_some_and(|(one, two)| ears::nobody_says(one, two));
        let both = reading(&pair.one, &pair.ones, i, if nobody { 1 } else { 2 });
        let mut fact = fact(shown, state, vec![both], self.sounds.of(piece.at));
        if self.second {
            fact.in_shown = self.screen.place(shown.at);
            self.of_piece[j] = Some(self.facts.len());
        }
        self.push(fact, Some(i), piece.at);
    }

    fn open(&mut self, one: Side, two: Side) {
        let pair = self.pair;
        match (one, two) {
            (Side::Fact(i), Side::Nothing) => self.only_first(i),
            (Side::Nothing, Side::Fact(j)) => self.only_second(j),
            (Side::Fact(i), _) => {
                let piece = &pair.ones[i];
                let readings = vec![reading(&pair.one, &pair.ones, i, 1), self.other(two, &piece.kind)];
                let fact = fact(piece, State::Checking, readings, self.sounds.of(piece.at));
                self.push(fact, Some(i), piece.at);
            }
            (Side::Words(at), Side::Fact(j)) => {
                let words = pair.one.slice(at);
                let mut named = pair.twos[j].clone();
                (named.kind, named.value, named.name_id) = ("name".into(), Some(json!(words)), None);
                let first = Reading { kind: None, value: named.value.clone(), unit: None, text: words, ears: 1 };
                let fact = fact(&named, State::Checking, vec![first, self.other(two, "name")], self.sounds.of(at));
                self.add(fact, at);
            }
            _ => {}
        }
    }

    /// The reading of ear 2 beside one of ear 1.
    fn other(&self, side: Side, kind: &str) -> Reading {
        let pair = self.pair;
        let mut out = match side {
            Side::Fact(j) => Reading { kind: Some(pair.twos[j].kind.clone()), ..reading(&pair.two, &pair.twos, j, 1) },
            Side::Words(at) => {
                let words = pair.two.slice(at);
                Reading { kind: Some("name".into()), value: Some(json!(words)), unit: None, text: words, ears: 1 }
            }
            Side::Nothing => not_heard("…".into()),
        };
        out.kind = out.kind.filter(|k| k != kind);
        out
    }

    /// A new fact at ear 1's words. Where another fact stands already it becomes one more reading of that one, so no doubt
    /// is lost and no two facts share a word.
    fn add(&mut self, fact: Fact, at: Span) {
        let Some(other) = self.facts.iter_mut().find(|b| overlap(b.at, at)) else {
            self.taken.push(at);
            self.push(fact, None, at);
            return;
        };
        for mut reading in fact.readings {
            if reading.value.as_ref().is_none_or(Value::is_null) {
                continue;
            }
            let kind = reading.kind.take().unwrap_or_else(|| fact.kind.clone());
            if kind != other.fact.kind {
                reading.kind = Some(kind);
            }
            if other.fact.readings.iter().all(|r| !value::same_reading(&other.fact.kind, r, &reading)) && other.fact.kind != "word" {
                other.fact.readings.push(reading);
                other.fact.state = State::Checking;
            }
        }
    }

    /// Ear 2 has no fact here, and the shared rules do not doubt it: clear when it heard the same words.
    fn alone(&mut self, i: usize, heard: &Heard) {
        let pair = self.pair;
        let piece = &pair.ones[i];
        let at = |list: &[Span]| list.iter().any(|c| piece.covers.contains(c));
        let both = at(&heard.clear) && !at(&heard.quiet) && piece.value.is_some();
        let (state, ears) = if both { (State::Clear, 2) } else { (State::Held, 1) };
        let fact = fact(piece, state, vec![reading(&pair.one, &pair.ones, i, ears)], self.sounds.of(piece.at));
        self.push(fact, Some(i), piece.at);
    }

    /// Only ear 1 heard it. The place takes a word of its neighbours with it when that is needed to say the same without it:
    /// "ما نقدر" and "نقدر" can stand for each other, "ما" and nothing cannot.
    fn only_first(&mut self, i: usize) {
        let pair = self.pair;
        let piece = &pair.ones[i];
        let here = pair.one.words_at(piece.at);
        // the other ear's "not" of another place is not what stands here instead
        let other = |w: &(usize, usize)| (w.0..w.1).any(|k| pair.back.same_word(k).is_none());
        let (wide, there) = match pair.there.instead(here).filter(other) {
            Some(there) => {
                let back = pair.back.instead(there).unwrap_or(here);
                let wide = (back.0.min(here.0), back.1.max(here.1));
                (if self.free_beside(wide, here) { wide } else { here }, Some(there))
            }
            None => match self.free_neighbour(here).and_then(|n| Some((n, pair.there.same_word(n)?))) {
                Some((n, there)) => ((here.0.min(n), here.1.max(n + 1)), Some((there, there + 1))),
                None => (here, None),
            },
        };
        let mut mine = reading(&pair.one, &pair.ones, i, 1);
        mine.text = widened(&pair.one, piece.at, &mine.text, wide);
        let mut second = self.other(Side::Nothing, &piece.kind);
        if let Some(at) = there.and_then(|w| pair.two.span_of(w)) {
            second.text = pair.two.slice(pair.two.whole(at));
        }
        let at = if wide == here { None } else { pair.one.span_of(wide) };
        let at = at.map_or(piece.at, |s| self.grown((s.0.min(piece.at.0), s.1.max(piece.at.1)), piece.at));
        self.taken.push(at);
        let fact = fact(piece, State::Checking, vec![mine, second], self.sounds.of(at));
        self.push(fact, Some(i), at);
    }

    /// Whole words, as far as they belong to no other fact: "7rupay0" is one written word with two of them.
    fn grown(&self, at: Span, own: Span) -> Span {
        let whole = self.pair.one.whole(at);
        if self.taken.iter().any(|t| *t != own && overlap(*t, whole)) { self.pair.one.with_marks(at) } else { whole }
    }

    fn is_free(&self, k: usize) -> bool {
        self.pair.one.words.get(k).is_some_and(|w| !self.taken.iter().any(|t| overlap(*t, (w.start, w.end))))
    }

    /// The words of the fact that word `k` belongs to, or only this word.
    fn fact_around(&self, k: usize) -> (usize, usize) {
        let one = &self.pair.one;
        let around = one.words.get(k).and_then(|w| self.taken.iter().find(|t| overlap(**t, (w.start, w.end))));
        around.map_or((k, k + 1), |at| one.words_at(*at))
    }

    /// Whether the words around these belong to no fact.
    fn free_beside(&self, wide: (usize, usize), own: (usize, usize)) -> bool {
        (wide.0..own.0).chain(own.1..wide.1).all(|k| self.is_free(k))
    }

    /// A word beside these that belongs to no fact, in the same part of the sentence: the next one, otherwise the one before.
    fn free_neighbour(&self, (from, to): (usize, usize)) -> Option<usize> {
        let one = &self.pair.one;
        let next = Some(to).filter(|k| !Text::pauses(one.behind(to.saturating_sub(1))) && self.is_free(*k));
        next.or_else(|| from.checked_sub(1).filter(|k| !Text::pauses(one.behind(*k)) && self.is_free(*k)))
    }

    /// Only ear 2 heard it: the fact stands at the words it would change.
    fn only_second(&mut self, j: usize) {
        let pair = self.pair;
        let piece = &pair.twos[j];
        let there = pair.two.words_at(piece.at);
        // Every word near it may belong to a fact: then it is one more reading of the nearest one, with all of its words. "50% or
        // not 50%?" says what the ears heard, and a "not" at a word further on would not. No line is used while one of its facts may
        // be a "not".
        let nearest = || {
            let next = Some(there.1).filter(|k| !Text::pauses(pair.two.behind(k - 1))).and_then(|k| pair.back.same_word(k));
            Some(self.fact_around(next.unwrap_or_else(|| pair.back.position(there.0)).min(pair.one.words.len().checked_sub(1)?)))
        };
        let instead = pair.back.instead(there).filter(|w| (w.0..w.1).all(|k| self.is_free(k)));
        let Some(words) = instead.or_else(|| self.neighbour_of_new(there).map(|n| (n, n + 1))).or_else(nearest) else { return };
        let Some(at) = pair.one.span_of(words).map(|s| self.grown(s, s)) else { return };
        let most = there.1 - there.0 + words.1 - words.0 + 1;
        let wide = pair.there.instead(words).filter(|w| w.1.max(there.1) - w.0.min(there.0) <= most);
        let wide = wide.map_or(there, |w| (w.0.min(there.0), w.1.max(there.1)));
        let mut mine = reading(&pair.two, &pair.twos, j, 1);
        mine.text = widened(&pair.two, piece.at, &mine.text, wide);
        let mut fact = fact(piece, State::Checking, vec![not_heard(pair.one.slice(at)), mine], self.sounds.of(at));
        fact.missing = vec!["heard".into(), "shown".into()];
        self.add(fact, at);
    }

    /// The word of ear 1 that something new would change: the one behind it, otherwise the one before it, at most two words away.
    fn neighbour_of_new(&self, (from, to): (usize, usize)) -> Option<usize> {
        let pair = self.pair;
        let goes_on = |k: usize| !Text::pauses(pair.two.behind(k));
        let own = |k: usize| pair.back.same_word(k).filter(|n| self.is_free(*n));
        let behind = (to..pair.two.words.len().min(to + 2)).take_while(|k| goes_on(k - 1)).find_map(own);
        let before = || (from.saturating_sub(2)..from).rev().take_while(|k| goes_on(*k)).find_map(own);
        let k = pair.back.position(from);
        behind.or_else(before).or_else(|| [Some(k), k.checked_sub(1)].into_iter().flatten().find(|n| self.is_free(*n)))
    }

    /// An ordinary word that ear 1 was not sure of, and ear 2 heard as another one.
    fn word(&mut self, one: &Said, two: &Said) -> bool {
        let pair = self.pair;
        let at = pair.one.whole(one.at);
        if self.facts.iter().any(|b| overlap(b.at, at)) {
            return false;
        }
        let (first, second) = (pair.one.slice(at), pair.two.slice(pair.two.whole(two.at)));
        if first.trim().is_empty() || second.trim().is_empty() || value::alike(&first, &second) {
            return false;
        }
        let word = Piece::new("word", Some(json!(first)), at);
        let of = |text: String| Reading { kind: None, value: Some(json!(text)), unit: None, text, ears: 1 };
        let fact = fact(&word, State::Held, vec![of(first), of(second)], self.sounds.of(at));
        self.push(fact, None, at);
        true
    }

    /// A fact of `line.final` that was not found again: a fact never goes away by itself.
    fn keep_old(&mut self, old: &[Fact], owners: &[Option<usize>]) {
        let pair = self.pair;
        for (k, lost) in old.iter().enumerate().filter(|(k, _)| !owners.contains(&Some(*k))) {
            let Some(at) = old[k].in_heard.and_then(|p| pair.one.span(p)) else { continue };
            match self.facts.iter_mut().find(|b| overlap(b.at, at)) {
                Some(there) if there.fact.id.is_empty() => there.fact.id.clone_from(&lost.id),
                Some(_) => {}
                None => self.push(Fact { range: None, ..lost.clone() }, None, at),
            }
        }
    }
}
