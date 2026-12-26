//! One doubtful place of a line, and what an engine's answer says about it.
//!
//! An engine that hears more of the call writes more. So its answer is lined up with the line first, word by word, and
//! only what stands at the place counts ([`heard_at`]). When the words around the place are not there, the answer is no
//! vote: a cut answer never says "nobody said it".

use std::fmt;
use std::ops::Range;

use madad_core::compare::{Compared, Doubt, TOO_DIFFERENT, nearly, same, sounds_like_another, two_ears};
use madad_core::difflib::SequenceMatcher;
use madad_core::key_facts::{Fact, answer, language, read, wrong_script};
use madad_core::names::sounds;
use madad_core::settle::alike;
use madad_core::text::{Token, arabic_letters, slice, tokens};

use crate::clip::Clip;
use crate::engine::Pending;
use crate::judge::GAP;

/// The person who speaks: each has a track of sound of its own.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash)]
pub enum Side {
    Me,
    Them,
}

/// The sound of the call, as long as it is kept.
pub trait Clips: Send + Sync {
    /// One person's sound between two moments of the call. The ends may be shorter where the call has no sound (yet).
    /// `None`: the sound of the line is gone.
    fn clip(&self, side: Side, from_ms: i64, to_ms: i64) -> Pending<'_, Option<Clip>>;
}

/// What one engine heard of the line.
#[derive(Clone, PartialEq)]
pub struct Ear {
    /// The engine's family ([`crate::Info::family`]). Engines of one family make the same mistakes: they are one vote.
    pub family: String,
    /// The whole line as it wrote it.
    pub text: String,
    /// What stands at the place, with its position in `text`. `None`: this ear did not hear it.
    pub fact: Option<Fact>,
}

impl fmt::Debug for Ear {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Ear({}, {})", self.family, if self.fact.is_some() { "heard" } else { "not there" })
    }
}

/// One doubtful place: the line, both readings and who heard them. There is no field for what the person's file says,
/// and there must never be one: the file knows what was agreed, not what was said now.
#[derive(Clone, PartialEq)]
pub struct Place {
    pub line_id: String,
    pub side: Side,
    /// The line in the call, in milliseconds.
    pub start_ms: i64,
    pub end_ms: i64,
    /// `ar`, `ur`, `en`, ... (also `ar-AE`, `ur-Latn`, `ar-mixed`).
    pub language: String,
    pub english_inside: bool,
    /// Its words stand on the screen.
    pub ear1: Ear,
    /// `None`: no second ear has answered yet.
    pub ear2: Option<Ear>,
    /// The two readings are easily taken for each other (7 and 9, 15 and 50). [`sound_alike`] gives the careful answer.
    pub sounds_alike: bool,
    /// Nobody sees the check unless an engine hears something else: both ears agree, but ear 1 was not sure.
    pub quiet: bool,
    /// 1, and one more each time the user asks to listen again.
    pub round: u32,
}

impl fmt::Debug for Place {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Place")
            .field("side", &self.side)
            .field("ms", &(self.end_ms.saturating_sub(self.start_ms)))
            .field("language", &self.language)
            .field("ear1", &self.ear1)
            .field("ear2", &self.ear2)
            .field("sounds_alike", &self.sounds_alike)
            .field("quiet", &self.quiet)
            .field("round", &self.round)
            .finish_non_exhaustive()
    }
}

/// Whether one of the two readings sounds like some other value. More than is needed: 7,000 and 12,000 do not sound
/// alike, but 7,000 sounds like 9,000. A place that is taken for such a pair needs one more vote, never one less.
///
/// Always for a name, a "not", a yes and a no: every engine loses a short "not" more often than it invents one, and takes
/// Samir for Samira.
pub fn sound_alike(first: Option<&Fact>, second: Option<&Fact>, lang: &str) -> bool {
    first.into_iter().chain(second).any(|fact| matches!(fact.kind.as_str(), "name" | "not" | "yesno") || sounds_like_another(fact, lang))
}

/// The sound around a line that ear 2 heard; the longer clip has [`MORE_MS`] more on both sides.
const AROUND_MS: i64 = 300;
const MORE_MS: i64 = 1_500;
/// The longest clip that leaves, with the sound around it. Somebody who speaks for minutes without a pause makes one long
/// line, and nobody may hear all of that for one price.
const LONGEST_MS: i64 = 30_000;

impl Place {
    /// The same line at the place of `doubt`: what each ear heard there.
    pub fn at(mut self, doubt: &Doubt) -> Self {
        self.sounds_alike = sound_alike(doubt.first.as_ref(), doubt.second.as_ref(), &self.language);
        self.ear1.fact = doubt.first.clone();
        if let Some(ear2) = &mut self.ear2 {
            ear2.fact = doubt.second.clone();
        }
        self
    }

    /// The sound of the line, with more around it for a longer clip.
    pub(super) fn sound(&self, longer: bool) -> (i64, i64) {
        let around = if longer { AROUND_MS + MORE_MS } else { AROUND_MS };
        (self.start_ms.saturating_sub(around).max(0), self.end_ms.saturating_add(around))
    }

    pub(super) fn is_too_long(&self) -> bool {
        let (from, to) = self.sound(true);
        to.saturating_sub(from) > LONGEST_MS
    }

    /// An ordinary word is no fact: when it stays open there is no question.
    pub(super) fn is_ordinary(&self) -> bool {
        self.facts().next().is_some_and(|(_, fact)| fact.kind == "word")
    }

    fn ears(&self) -> impl Iterator<Item = &Ear> {
        std::iter::once(&self.ear1).chain(&self.ear2)
    }

    /// The ears that heard something at the place, with what they heard.
    fn facts(&self) -> impl Iterator<Item = (&Ear, &Fact)> {
        self.ears().filter_map(|ear| Some((ear, ear.fact.as_ref()?)))
    }
}

/// Which readings are one and the same.
#[derive(Debug, Clone, Copy)]
pub(super) struct Sameness<'a> {
    lang: &'a str,
    /// The two readings of the place are nearly the same word ("Samir", "Samira"): then only the same letters count.
    letters: bool,
}

impl<'a> Sameness<'a> {
    pub(super) fn of(place: &'a Place) -> Self {
        let lang = language(&place.language);
        let mut facts = place.facts().map(|(_, fact)| fact);
        let letters = facts.next().zip(facts.next()).is_some_and(|(one, two)| is_words(one) && one.text != two.text && spelled_alike(one, two, lang));
        Sameness { lang, letters }
    }

    #[cfg(test)]
    pub(super) fn plain(lang: &'a str) -> Self {
        Sameness { lang, letters: false }
    }

    pub(super) fn same(self, one: &Fact, two: &Fact) -> bool {
        if !is_words(one) && !is_words(two) {
            return same(one, two);
        }
        is_words(one) && is_words(two) && (folded(one, self.lang) == folded(two, self.lang) || (!self.letters && spelled_alike(one, two, self.lang)))
    }
}

/// Names and ordinary words are compared by their letters, everything else by its value.
fn is_words(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "word" | "name")
}

fn folded(fact: &Fact, lang: &str) -> String {
    joined(&tokens(&fact.text, lang))
}

fn joined(words: &[Token]) -> String {
    words.iter().map(|token| token.word.as_str()).collect::<Vec<_>>().join(" ")
}

/// The same word with another ending, or the same name in two spellings or alphabets.
fn spelled_alike(one: &Fact, two: &Fact, lang: &str) -> bool {
    let name = || {
        let sound = sounds(&one.text);
        one.kind == "name" && !sound.is_empty() && sound == sounds(&two.text) && !(arabic_letters(&one.text) && arabic_letters(&two.text))
    };
    nearly(&folded(one, lang), &folded(two, lang)) || name()
}

/// Why an answer is no vote.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum NoVote {
    /// It heard no words.
    Empty,
    /// It wrote in the letters of another language.
    WrongLetters,
    /// It heard other words, or both readings, or not what stands around the place.
    Elsewhere,
}

impl NoVote {
    pub(super) fn name(self) -> &'static str {
        match self {
            NoVote::Empty => "empty",
            NoVote::WrongLetters => "wrong_letters",
            NoVote::Elsewhere => "elsewhere",
        }
    }
}

/// What an engine that wrote `text` heard at the place. `Ok(None)`: it heard the words around it, and nothing there.
pub(super) fn heard_at(place: &Place, text: &str) -> Result<Option<Fact>, NoVote> {
    let lang = language(&place.language);
    let all = tokens(text, lang);
    if all.is_empty() {
        return Err(NoVote::Empty);
    }
    if wrong_script(text, lang) {
        return Err(NoVote::WrongLetters);
    }
    let chars: Vec<char> = text.chars().collect();
    // A number that an ear wrote in two pieces: the answer may have two as well, or one.
    let mut ears: Vec<(Ear, Fact)> = place.facts().map(|(ear, fact)| (ear.clone(), fact.clone())).collect();
    ears.extend(place.facts().filter_map(|(ear, fact)| in_one_number(ear, fact)));
    let mut best: Option<(f64, &Ear, &Fact, Range<usize>)> = None;
    for (ear, fact) in &ears {
        let piece = cut(&tokens(&ear.text, lang), &all, text, lang);
        let near = alike(&ear.text, &slice(&chars, piece.start, piece.end), lang);
        if best.as_ref().is_none_or(|(so_far, ..)| near > *so_far) {
            best = Some((near, ear, fact, piece));
        }
    }
    let (near, ear, fact, piece) = best.ok_or(NoVote::Elsewhere)?;
    let own = slice(&chars, piece.start, piece.end);
    if fact.kind == "yesno" || (fact.kind == "not" && fact.reply) {
        let said = answers(&all, lang);
        let says = |word: &str| said.iter().any(|(said, _)| *said == word);
        // "Yes. No.": which of them is the answer? And where one ear heard only a "no", a yes is something else.
        if (says("yes") && (says("no") || fact.kind == "not")) || (says(UNCLEAR) && !says("yes")) {
            return Err(NoVote::Elsewhere);
        }
        if fact.kind == "yesno" && !said.is_empty() {
            // Another word for it is another line when the line is nothing but this word.
            let is_other = near < TOO_DIFFERENT;
            let at = if is_other {
                0..chars.len()
            } else {
                let there = between(ear, fact, &own, lang).ok_or(NoVote::Elsewhere)?.1;
                let (Some(first), Some(last)) = (there.first(), there.last()) else { return Err(NoVote::Elsewhere) };
                piece.start + first.start..piece.start + last.end
            };
            return yes_or_no_in(place, &all, &said, &at, is_other).map(Some).ok_or(NoVote::Elsewhere);
        }
    }
    if near < TOO_DIFFERENT {
        return only_a_number(place, text, &all, lang).map(Some).ok_or(NoVote::Elsewhere);
    }
    let vote = if is_words(fact) { words_at(ear, fact, &own, lang)? } else { fact_at(ear, fact, &own, lang)? };
    if vote.is_none() {
        // At the edge of the line: only an engine that went on past it knows that nothing was there. A cut answer does not.
        let line = tokens(&ear.text, lang);
        let at = span(&line, fact).ok_or(NoVote::Elsewhere)?;
        let more_before = all.first().is_some_and(|word| word.start < piece.start);
        let more_after = all.last().is_some_and(|word| word.end > piece.end);
        if (at.start == 0 && !more_before) || (at.end == line.len() && !more_after) {
            return Err(NoVote::Elsewhere);
        }
    }
    if is_words(fact) {
        return Ok(vote);
    }
    // "15 percent?" "No, 50 percent": both readings are in the longer clip, and nobody knows which one is the place
    let other_reading = |f: &Fact| place.facts().any(|(_, reading)| same(f, reading)) && vote.as_ref().is_none_or(|v| !same(f, v));
    let outside = |f: &Fact| f.end <= piece.start as i64 || f.start >= piece.end as i64;
    if fact.kind != "not" && read(text, Some(lang)).iter().any(|f| outside(f) && other_reading(f)) {
        return Err(NoVote::Elsewhere);
    }
    Ok(vote)
}

/// The characters of `text` that belong to the line: the run of words that is nearest to it. Never the half of a number.
fn cut(line: &[Token], all: &[Token], text: &str, lang: &str) -> Range<usize> {
    // For each word of `all`: how many words differ when the line ends there, and where it then begins.
    let mut row: Vec<(usize, usize)> = (0..=all.len()).map(|at| (0, at)).collect();
    for (i, own) in line.iter().enumerate() {
        let mut before = row[0];
        row[0] = (i + 1, 0);
        for (j, there) in all.iter().enumerate() {
            let (left, up) = (row[j], row[j + 1]);
            let differs = usize::from(own.word != there.word);
            // The first of the best ones: another word at the edge of the line belongs to it.
            let ways = [(before.0 + differs, before.1), (left.0 + 1, left.1), (up.0 + 1, up.1)];
            row[j + 1] = ways.into_iter().min_by_key(|way| way.0).unwrap_or(ways[0]);
            before = up;
        }
    }
    let end = (0..row.len()).rev().min_by_key(|at| row[*at].0).unwrap_or(0);
    let (Some(first), Some(last)) = (all.get(row[end].1), end.checked_sub(1).and_then(|at| all.get(at))) else {
        return 0..0;
    };
    let mut piece = first.start..last.end.max(first.start);
    for fact in read(text, Some(lang)) {
        // "5000 and 900" may be one number.
        let first = fact.pieces.as_ref().map_or(fact.start, |pieces| pieces.at.0);
        let (Ok(start), Ok(stop)) = (usize::try_from(first), usize::try_from(fact.end)) else { continue };
        if start < piece.end && stop > piece.start {
            piece = piece.start.min(start)..piece.end.max(stop);
        }
    }
    piece
}

/// The most words of an answer such as "no problem", which is a yes with a "no" in it.
const ANSWER_WORDS: usize = 4;

/// Answers with a "no" in them that are no "no", and that the list of `madad_core` does not know as a yes. They are no vote.
const NOT_A_NO: &[&str] = &[
    "no worries",
    "no objection",
    "no trouble",
    "no big deal",
    "ما في مانع",
    "ما فيه مانع",
    "لا مانع",
    "لا بأس",
    "کوئی بات نہیں",
    "کوئی حرج نہیں",
    "کوئی اعتراض نہیں",
    "koi harj nahi",
    "koi aitraz nahi",
];
const UNCLEAR: &str = "unclear";

/// Every "yes", "no" and [`UNCLEAR`] one among these words, and which words say it. A "no" is read last, when no longer
/// answer begins there: "no problem" is a yes. "No, problem is the price" has a comma in it and is a no.
fn answers(words: &[Token], lang: &str) -> Vec<(&'static str, Range<usize>)> {
    let mut said = Vec::new();
    let mut at = 0;
    while at < words.len() {
        let run = |many: usize| words.get(at..at + many).filter(|run| run.iter().skip(1).all(|word| word.gap.trim().is_empty()));
        let of = |many: usize| answer(&run(many)?.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" "), Some(lang));
        let is_unclear = |many: usize| run(many).is_some_and(|run| NOT_A_NO.iter().any(|known| tokens(known, lang).iter().map(|word| &word.word).eq(run.iter().map(|word| &word.word))));
        let longer = || (2..=ANSWER_WORDS).rev();
        let (one, many) = if let Some(many) = longer().find(|many| of(*many) == Some("yes")) {
            (Some("yes"), many)
        } else if let Some(many) = longer().find(|many| is_unclear(*many)) {
            (Some(UNCLEAR), many)
        } else {
            (of(1).filter(|one| matches!(*one, "yes" | "no")), 1)
        };
        if let Some(one) = one {
            said.push((one, at..at + many));
        }
        at += many;
    }
    said
}

/// The yes or the no that stands at these characters of the whole answer, also in another word than the ear's ("yeah").
/// It is read in the whole answer, because the line may end in the middle of it: the ear's "no" lies in "no problem".
/// `alone`: there may be no other word.
fn yes_or_no_in(place: &Place, words: &[Token], said: &[(&'static str, Range<usize>)], chars: &Range<usize>, alone: bool) -> Option<Fact> {
    let stands = |at: &Range<usize>| words[at.start].start < chars.end && words[at.end - 1].end > chars.start;
    let (one, at) = said.iter().find(|(one, at)| *one != UNCLEAR && stands(at)).filter(|_| !alone || said.iter().map(|(_, at)| at.len()).sum::<usize>() == words.len())?;
    let known = place.facts().find(|(_, reading)| reading.kind == "yesno" && reading.value.as_str() == Some(one));
    let new = || Fact { text: words[at.clone()].iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" "), ..Fact::new("yesno", *one, None) };
    Some(known.map_or_else(new, |(_, reading)| reading.clone()))
}

/// "How much?" "Nine thousand." There is no word beside the number that could be the same in another reading. So a number
/// alone is taken when the line is one too.
fn only_a_number(place: &Place, text: &str, all: &[Token], lang: &str) -> Option<Fact> {
    let is_alone = |words: &[Token], fact: &Fact| span(words, fact) == Some(0..words.len());
    let mut facts = read(text, Some(lang)).into_iter();
    let (fact, None) = (facts.next()?, facts.next()) else { return None };
    let is_line = |(ear, own): (&Ear, &Fact)| is_counted(own) && own.kind == fact.kind && is_alone(&tokens(&ear.text, lang), own);
    (is_alone(all, &fact) && place.facts().any(is_line)).then_some(fact)
}

/// A number, a day or a time.
fn is_counted(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "amount" | "number" | "percent" | "duration" | "time" | "date" | "day" | "weekday" | "month" | "prayer" | "code")
}

/// The number that `last` is the second piece of, "5000 and 600 dirhams", as one fact on the words of both. `text`: where it stands.
pub fn in_one(last: &Fact, text: &str) -> Option<Fact> {
    let pieces = last.pieces.as_ref().filter(|pieces| pieces.at.0 != last.start)?;
    let (start, end) = (usize::try_from(pieces.at.0).ok()?, usize::try_from(last.end).ok()?);
    let words = slice(&text.chars().collect::<Vec<_>>(), start, end);
    Some(Fact { value: pieces.value.into(), start: pieces.at.0, text: words, with_one: None, also: Vec::new(), ..last.clone() })
}

/// Whether this is a number that [`in_one`] put together.
pub fn is_in_pieces(fact: &Fact) -> bool {
    fact.pieces.as_ref().is_some_and(|pieces| pieces.at.0 == fact.start && fact.value.num() == Some(pieces.value))
}

/// The words of a number in two pieces with the number in one: "5600 dirhams". `text`: where it stands.
fn one_number(fact: &Fact, text: &str) -> Option<String> {
    let pieces = fact.pieces.as_ref().filter(|_| is_in_pieces(fact))?;
    let behind = slice(&text.chars().collect::<Vec<_>>(), usize::try_from(pieces.at.1).ok()?, usize::try_from(fact.end).ok()?);
    Some(format!("{}{behind}", pieces.value))
}

/// The ear with "5600 dirhams" where it wrote "5000 and 600 dirhams". Beside a "5,900 dirhams" the two pieces would be other words.
fn in_one_number(ear: &Ear, fact: &Fact) -> Option<(Ear, Fact)> {
    let (start, behind) = (usize::try_from(fact.start).ok()?, usize::try_from(fact.end).ok()?);
    let text = one_number(fact, &ear.text)?;
    let chars: Vec<char> = ear.text.chars().collect();
    let line = format!("{}{text}{}", slice(&chars, 0, start), slice(&chars, behind, chars.len()));
    let end = fact.start + text.chars().count() as i64;
    Some((Ear { text: line, ..ear.clone() }, Fact { text, end, pieces: None, ..fact.clone() }))
}

/// The number that `heard` has in two pieces where `fact` stands in the ear's text. The shared rules make one of them only when the other
/// ear says the same, and here it may say another number. `None`: there is no such number, or its words belong to something else too.
fn in_pieces(lined: &Compared, fact: &Fact, heard: &str) -> Option<Fact> {
    let is_within = |f: &Fact, all: &Fact| all.start <= f.start && f.end <= all.end;
    let at = lined.places.in_second((usize::try_from(fact.start).ok()?, usize::try_from(fact.end).ok()?))?;
    let is_there = |one: &Fact| one.start < at.1 as i64 && (at.0 as i64) < one.end;
    let mut found = lined.second.iter().filter_map(|last| in_one(last, heard)).filter(is_there);
    let (one, None) = (found.next()?, found.next()) else { return None };
    // What stands beside `own` in the answer.
    let partner = |own: &Fact| {
        let of_pair = || lined.pairs.iter().find(|(uid, _)| *uid == own.uid).and_then(|(_, uid)| lined.second.iter().find(|f| f.uid == *uid));
        let of_doubt = || lined.doubts.iter().find(|doubt| doubt.first.as_ref().is_some_and(|first| first.uid == own.uid))?.second.as_ref();
        of_pair().or_else(of_doubt)
    };
    let of_others: Vec<&Fact> = lined.first.iter().filter(|own| !is_within(own, fact)).filter_map(partner).collect();
    let is_of_another = of_others.iter().any(|there| is_within(there, &one));
    // "5000 and 900 dirhams, 7,000 dirhams": one number more than the ear has.
    let is_new = |there: &Fact| is_counted(there) && !is_within(there, &one) && !of_others.iter().any(|other| other.uid == there.uid);
    if is_of_another || lined.second.iter().any(is_new) {
        return None;
    }
    // Whoever reads "5000 and 900 dirhams" alone takes it for two numbers.
    Some(Fact { text: one_number(&one, heard)?, ..one })
}

/// The fact that stands in `heard` where `fact` stands in the ear's text.
fn fact_at(ear: &Ear, fact: &Fact, heard: &str, lang: &str) -> Result<Option<Fact>, NoVote> {
    let lined = two_ears(&ear.text, heard, lang);
    if matches!(fact.kind.as_str(), "amount" | "number")
        && let Some(one) = in_pieces(&lined, fact, heard)
    {
        return Ok(Some(one));
    }
    // "5,000, sorry, 8,000": one number more than the ear has. Nobody knows which of them stands at the place.
    if is_counted(fact) && lined.doubts.iter().any(|doubt| doubt.first.is_none() && doubt.second.as_ref().is_some_and(is_counted)) {
        return Err(NoVote::Elsewhere);
    }
    let here = |f: &Fact| f.kind == fact.kind && (f.start, f.end) == (fact.start, fact.end);
    if let Some(doubt) = lined.doubts.iter().find(|doubt| doubt.first.as_ref().is_some_and(here)) {
        return match &doubt.second {
            Some(other) => Ok(Some(other.clone())),
            // Not there: only when the words before and after it are, and nothing between them that nobody can read
            // ("ninetausend"). In the place of a "not" stands a word that is none.
            None => between(ear, fact, heard, lang).filter(|(_, there)| there.is_empty() || fact.kind == "not").map(|_| None).ok_or(NoVote::Elsewhere),
        };
    }
    if let Some(own) = lined.first.iter().find(|f| here(f))
        && let Some((_, partner)) = lined.pairs.iter().find(|(uid, _)| *uid == own.uid)
    {
        // Beside itself: the other one heard the same words.
        return Ok(Some(lined.second.iter().find(|f| f.uid == *partner).unwrap_or(fact).clone()));
    }
    // The words make no fact there (a code with letters, "unavailable"): they must be the same ones.
    match words_at(ear, fact, heard, lang)? {
        Some(words) if folded(&words, lang) == folded(fact, lang) => Ok(Some(fact.clone())),
        _ => Err(NoVote::Elsewhere),
    }
}

/// The words that stand in `heard` where `fact` stands in the ear's text.
fn words_at(ear: &Ear, fact: &Fact, heard: &str, lang: &str) -> Result<Option<Fact>, NoVote> {
    let (own, there) = between(ear, fact, heard, lang).ok_or(NoVote::Elsewhere)?;
    let (Some(first), Some(last)) = (there.first(), there.last()) else {
        return Ok(None);
    };
    if there.len() > own + 2 {
        return Err(NoVote::Elsewhere);
    }
    let mut words = Fact::new(&fact.kind, joined(&there), None);
    words.text = slice(&heard.chars().collect::<Vec<_>>(), first.start, last.end);
    (words.start, words.end) = (first.start as i64, last.end as i64);
    Ok(Some(words))
}

/// How many words `fact` has in the ear's text, and the words of `heard` between the same word before it and the same
/// word after it. `None` when one of these two is not there.
fn between(ear: &Ear, fact: &Fact, heard: &str, lang: &str) -> Option<(usize, Vec<Token>)> {
    let (line, other) = (tokens(&ear.text, lang), tokens(heard, lang));
    let own = span(&line, fact)?;
    let words = |list: &[Token]| list.iter().map(|token| token.word.clone()).collect::<Vec<_>>();
    let (a, b) = (words(&line), words(&other));
    let blocks = SequenceMatcher::new(&a, &b).get_matching_blocks();
    let partner = |at: usize| blocks.iter().find(|m| (m.a..m.a + m.size).contains(&at)).map(|m| m.b + (at - m.a));
    let from = if own.start == 0 { 0 } else { partner(own.start - 1)? + 1 };
    let to = if own.end == line.len() { other.len() } else { partner(own.end)? };
    (from <= to).then(|| (own.len(), other[from..to].to_vec()))
}

/// The words of a line that a fact covers.
fn span(line: &[Token], fact: &Fact) -> Option<Range<usize>> {
    let start = line.iter().position(|token| token.end as i64 > fact.start)?;
    let end = line.iter().rposition(|token| (token.start as i64) < fact.end)? + 1;
    (start < end).then_some(start..end)
}

/// So many letters of the line go to a judge on each side of the place, in whole words. It refuses a long sentence.
const AROUND: usize = 180;

/// The two readings for a judge or for the question, and the ear's sentence with a gap where they stand.
pub(super) struct Choices {
    pub(super) sentence: String,
    pub(super) a: String,
    pub(super) b: String,
}

/// `None` when there are no two readings to choose from. A reading that is "not there" takes the word beside it: "not
/// deliver" or "deliver".
pub(super) fn choices(place: &Place, one: Option<&Fact>, two: Option<&Fact>) -> Option<Choices> {
    let lang = language(&place.language);
    let (ear, fact) = place.facts().next()?;
    let line = tokens(&ear.text, lang);
    let mut own = span(&line, fact)?;
    let (mut before, mut after) = ("", "");
    if one.is_none() || two.is_none() {
        if let Some(next) = line.get(own.end) {
            after = &next.text;
            own.end += 1;
        } else {
            before = &line.get(own.start.checked_sub(1)?)?.text;
            own.start -= 1;
        }
    }
    let write = |reading: Option<&Fact>| {
        let text = reading.map_or("", |fact| fact.text.trim());
        [before, text, after].into_iter().filter(|part| !part.is_empty()).collect::<Vec<_>>().join(" ")
    };
    let chars: Vec<char> = ear.text.chars().collect();
    let (start, end) = (line.get(own.start)?.start, line.get(own.end - 1)?.end);
    let from = if start <= AROUND { 0 } else { line.iter().map(|word| word.start).find(|from| from + AROUND >= start)? };
    let to = if chars.len() <= end + AROUND { chars.len() } else { line.iter().rev().map(|word| word.end).find(|to| *to <= end + AROUND)? };
    let sentence = format!("{}{GAP}{}", slice(&chars, from, start), slice(&chars, end, to));
    let (a, b) = (write(one), write(two));
    (a != b && !a.is_empty() && !b.is_empty()).then_some(Choices { sentence, a, b })
}

/// "15% or 50%?" in the language of the line; "15%?" when there is only one to say.
pub(super) fn question(place: &Place, one: Option<&Fact>, two: Option<&Fact>) -> String {
    let (or, mark) = match language(&place.language) {
        "ar" => ("أو", "؟"),
        "ur" => ("یا", "؟"),
        "ur-Latn" => ("ya", "?"),
        "en" => ("or", "?"),
        _ => ("/", "?"),
    };
    match choices(place, one, two) {
        Some(Choices { a, b, .. }) => format!("{a} {or} {b}{mark}"),
        None => format!("{}{mark}", one.or(two).map_or("", |fact| fact.text.trim())),
    }
}
