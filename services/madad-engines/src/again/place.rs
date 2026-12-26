//! One doubtful place of a line, and what an engine's answer says about it.
//!
//! An engine that hears more of the call writes more. So its answer is lined up with the line first, word by word, and
//! only what stands at the place counts ([`heard_at`]). When the words around the place are not there, the answer is no
//! vote: a cut answer never says "nobody said it".

use std::fmt;
use std::ops::Range;

use madad_core::compare::{Doubt, TOO_DIFFERENT, nearly, same, sounds_like_another, two_ears};
use madad_core::data::{number_words, strings};
use madad_core::difflib::SequenceMatcher;
use madad_core::key_facts::{Fact, answer, language, read, wrong_script};
use madad_core::names::sounds;
use madad_core::settle::alike;
use madad_core::text::{Token, arabic_letters, fold, slice, tokens};

use crate::clip::Clip;
use crate::engine::{self, Pending};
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

    /// Where the clip that was asked from `from_ms` on really begins: later when the call has no older sound. The times of its words count from
    /// there.
    fn begins_ms(&self, side: Side, from_ms: i64) -> i64;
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
    /// When the words at the place were said, in the same time, as ear 1 heard it. `None`: nobody knows.
    pub said_ms: Option<(i64, i64)>,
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
    /// It wrote other numbers, and nobody can say which one stands at the place or whether two are one: "7,000, sorry, 8,000", "6000 and 900".
    /// That is no other number to ask about, but the ears' number is not clear any more.
    OtherNumbers,
    /// It wrote a number that an ear heard, and wrote it in two pieces: "200 and 50 thousand" for 250,000. That is no yes and no other
    /// number.
    InPieces,
}

impl NoVote {
    pub(super) fn name(self) -> &'static str {
        match self {
            NoVote::Empty => "empty",
            NoVote::WrongLetters => "wrong_letters",
            NoVote::Elsewhere | NoVote::OtherNumbers => "elsewhere",
            NoVote::InPieces => "in_pieces",
        }
    }
}

/// What an engine heard at the place.
pub(super) struct Heard {
    /// `None`: it heard the words around it, and nothing there.
    pub(super) vote: Option<Fact>,
    /// Another number than the ears', with one more right beside it: "8000 riyals and 900" where they wrote 4000. That is a "no" to theirs, and
    /// no yes for the 8,000: it may be a piece of another number.
    pub(super) is_only_a_no: bool,
}

/// What an engine wrote, and when it heard each word.
pub(super) struct Written {
    text: String,
    /// Each word with its start and end in the call. Empty for an engine that gives no times.
    words: Vec<(String, i64, i64)>,
}

impl Written {
    /// `begins_ms`: where the clip begins in the call. When a word stands behind the end of the clip, the times are not those of this
    /// clip, and they say nothing.
    pub(super) fn new(text: String, words: &[engine::Word], begins_ms: i64, clip_ms: u64) -> Self {
        /// The last word may end so far behind the clip: its end is often rounded up.
        const ROUNDED_MS: u64 = 300;
        let words = if words.iter().any(|word| word.end_ms > clip_ms.saturating_add(ROUNDED_MS)) { &[] } else { words };
        let in_call = |ms: u64| begins_ms.saturating_add(i64::try_from(ms).unwrap_or(i64::MAX));
        let words = words.iter().map(|word| (word.text.clone(), in_call(word.start_ms), in_call(word.end_ms))).collect();
        Written { text, words }
    }

    /// When each of these words of the text was said. `None` when the engine gave no times, not for every word, or times that go back: then the
    /// words alone count.
    fn times(&self, tokens: &[Token]) -> Option<Times> {
        /// So far on in the text the next word of the engine may stand: it may leave out a sign, never a sentence.
        const FAR: usize = 40;
        let chars: Vec<char> = self.text.chars().collect();
        let mut placed: Vec<(Range<usize>, i64, i64)> = Vec::with_capacity(self.words.len());
        for (word, start, end) in &self.words {
            let letters: Vec<char> = word.trim().chars().collect();
            let (from, before) = placed.last().map_or((0, i64::MIN), |(at, start, _)| (at.end, *start));
            if letters.is_empty() {
                continue;
            }
            let near = chars.get(from..chars.len().min(from + letters.len() + FAR))?;
            let at = from + near.windows(letters.len()).position(|there| there == letters)?;
            if start > end || *start < before {
                return None;
            }
            placed.push((at..at + letters.len(), *start, *end));
        }
        let of = |token: &Token| {
            let mut its = placed.iter().filter(|(at, ..)| at.start < token.end && token.start < at.end);
            let (_, start, end) = its.next()?;
            Some((*start, its.next_back().map_or(*end, |(_, _, last)| *last)))
        };
        tokens.iter().map(of).collect::<Option<Vec<_>>>().filter(|times| !times.is_empty()).map(Times)
    }
}

/// The length. Never the words.
impl fmt::Debug for Written {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Written({} bytes, {} times)", self.text.len(), self.words.len())
    }
}

/// When each word of an answer was said, in the time of the call.
struct Times(Vec<(i64, i64)>);

/// A number at the same moment of the sound is the same place, one that begins a second later is another one.
const ANOTHER_MS: i64 = 1_000;

impl Times {
    fn of(&self, words: &Range<usize>) -> Option<(i64, i64)> {
        Some((self.0.get(words.start)?.0, self.0.get(words.end.checked_sub(1)?)?.1))
    }

    /// Whether a second or more lies between the two.
    fn are_apart(&self, one: &Range<usize>, two: &Range<usize>) -> bool {
        self.of(one).zip(self.of(two)).is_some_and(|(one, two)| far(one, two) >= ANOTHER_MS)
    }
}

/// How long it is from one to the other. 0 when they were said at the same moment.
fn far(one: (i64, i64), two: (i64, i64)) -> i64 {
    two.0.saturating_sub(one.1).max(one.0.saturating_sub(two.1)).max(0)
}

/// What an engine heard at the place.
pub(super) fn heard_at(place: &Place, written: &Written) -> Result<Heard, NoVote> {
    let text = written.text.as_str();
    let plain = |vote: Option<Fact>| Heard { vote, is_only_a_no: false };
    let lang = language(&place.language);
    let all = tokens(text, lang);
    if all.is_empty() {
        return Err(NoVote::Empty);
    }
    if wrong_script(text, lang) {
        return Err(NoVote::WrongLetters);
    }
    let chars: Vec<char> = text.chars().collect();
    let mut best: Option<(f64, &Ear, &Fact, Range<usize>)> = None;
    for (ear, fact) in place.facts() {
        let piece = cut(&tokens(&ear.text, lang), &all, text, lang);
        let near = alike(&ear.text, &slice(&chars, piece.start, piece.end), lang);
        if best.as_ref().is_none_or(|(so_far, ..)| near > *so_far) {
            best = Some((near, ear, fact, piece));
        }
    }
    let (near, ear, fact, mut piece) = best.ok_or(NoVote::Elsewhere)?;
    let times = written.times(&all);
    if let Some(times) = &times
        && let Some(other) = other_at_that_moment(place, (ear, fact), text, &all, times, lang)?
    {
        return Ok(Heard { vote: Some(other), is_only_a_no: true });
    }
    // "The price for 2 shops is 6000 riyals": so many more words, and still this line. That is good for a "no", never for a yes.
    let is_far = near < TOO_DIFFERENT;
    let whole = if is_far && is_counted(fact) { line_with_more(ear, fact, text, lang) } else { None };
    if let Some(whole) = &whole {
        piece = piece.start.min(whole.start)..piece.end.max(whole.end);
    }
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
            return yes_or_no_in(place, &all, &said, &at, is_other).map(|vote| plain(Some(vote))).ok_or(NoVote::Elsewhere);
        }
    }
    if is_counted(fact) && in_pieces(text, lang).iter().any(|whole| place.facts().any(|(_, reading)| same(whole, reading))) {
        return Err(NoVote::InPieces);
    }
    if is_far {
        if let Some(vote) = only_a_number(place, text, &all, lang) {
            return Ok(plain(Some(vote)));
        }
        if whole.is_none() {
            // Nobody knows where the line is in it. Another number of that sort is still a "no" to the ears', with a coin or without one.
            let other = another_number(place, (ear, fact), text, true, lang)?;
            return other.map(|other| Heard { vote: Some(other), is_only_a_no: true }).ok_or(NoVote::Elsewhere);
        }
    }
    let more = another_number(place, (ear, fact), &own, is_far, lang)?;
    if is_far && more.is_none() {
        // "Five thousand people were there" beside "Nine thousand.": another line.
        return Err(NoVote::Elsewhere);
    }
    let mut is_only_a_no = more.is_some();
    let vote = if more.is_some() {
        more
    } else if is_words(fact) { words_at(ear, fact, &own, lang)? } else { fact_at(ear, fact, &own, lang)? };
    if let Some(number) = vote.as_ref().filter(|vote| is_counted(vote)) {
        // The ear's own fact comes back when the reader makes none of the same words, and they were compared already.
        let is_read = number.uid != fact.uid;
        let at = |place: i64| place + piece.start as i64;
        let words = span(&all, &Fact { start: at(number.start), end: at(number.end), ..number.clone() });
        let is_alone = !is_read || words.as_ref().is_some_and(|words| is_alone_there(place, number, (text, &all, times.as_ref()), words, lang));
        // Only a yes can be taken away by a number beside it: another value is a "no" with or without one.
        let is_yes = place.facts().any(|(_, reading)| same(number, reading));
        let is_sure = is_alone && stands_once(number, (ear, fact), &own, lang);
        let is_then = !is_read || !times.as_ref().zip(words.as_ref()).is_some_and(|(times, words)| is_at_another_moment(place, times, words));
        if is_yes && !(is_sure && is_then) {
            return Err(NoVote::Elsewhere);
        }
        if !is_yes && is_piece(number, &read(&own, Some(lang))) {
            return Err(NoVote::OtherNumbers);
        }
        is_only_a_no |= !is_sure || is_far;
    }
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
        return Ok(plain(vote));
    }
    // "15 percent?" "No, 50 percent": both readings are in the longer clip, and nobody knows which one is the place
    let other_reading = |f: &Fact| place.facts().any(|(_, reading)| same(f, reading)) && vote.as_ref().is_none_or(|v| !same(f, v));
    let outside = |f: &Fact| f.end <= piece.start as i64 || f.start >= piece.end as i64;
    if fact.kind != "not" && read(text, Some(lang)).iter().any(|f| outside(f) && other_reading(f)) {
        return Err(NoVote::Elsewhere);
    }
    Ok(Heard { vote, is_only_a_no })
}

/// Another number that stands at the very moment of the number in doubt, when the ears' own one was said a second or more before or after it:
/// "The old price was 5000 riyals and the new one is 6000 riyals". The words alone take the 5000 for the place.
fn other_at_that_moment(place: &Place, (ear, fact): (&Ear, &Fact), text: &str, all: &[Token], times: &Times, lang: &str) -> Result<Option<Fact>, NoVote> {
    let Some(said) = place.said_ms.filter(|_| is_counted(fact)) else { return Ok(None) };
    let numbers = read(text, Some(lang));
    let of_the_line = read(&ear.text, Some(lang));
    let far_off = |own: &Fact| Some(far(times.of(&span(all, own)?)?, said));
    let (ours, others): (Vec<&Fact>, Vec<&Fact>) = numbers.iter().filter(|own| is_counted(own) && sort(own) == sort(fact)).partition(|own| place.facts().any(|(_, reading)| same(own, reading)));
    let is_other = |own: &&Fact| far_off(own) == Some(0) && !counts_a_thing(own, text, lang) && !of_the_line.iter().any(|known| same(own, known));
    if ours.is_empty() || ours.iter().any(|own| far_off(own).is_none_or(|far| far < ANOTHER_MS)) {
        return Ok(None);
    }
    match others.into_iter().filter(is_other).collect::<Vec<_>>()[..] {
        [] => Ok(None),
        [one] if !is_piece(one, &numbers) => Ok(Some(one.clone())),
        _ => Err(NoVote::OtherNumbers),
    }
}

/// Whether the number was said a second or more before or after the one in doubt, and at that moment the engine heard other words.
fn is_at_another_moment(place: &Place, times: &Times, words: &Range<usize>) -> bool {
    let is_far = |said| times.of(words).is_some_and(|own| far(own, said) >= ANOTHER_MS);
    place.said_ms.is_some_and(|said| is_far(said) && times.0.iter().any(|word| far(*word, said) == 0))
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
        // "5000 and 900" may be one number, "4000 and 3 shops" are two.
        let first = fact.pieces.as_ref().filter(|_| !is_apart(&fact, text, lang)).map_or(fact.start, |pieces| pieces.at.0);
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

/// The other number of an answer with more numbers than the ear's line, or with other words (`is_far`), when none of them is what an ear wrote:
/// "The price for 2 shops is 6000 riyals" where they wrote 5000. `None`: there is no such answer, or an ear's number is in it.
fn another_number(place: &Place, (ear, fact): (&Ear, &Fact), heard: &str, is_far: bool, lang: &str) -> Result<Option<Fact>, NoVote> {
    if !is_counted(fact) {
        return Ok(None);
    }
    let is_more = |doubt: &Doubt| doubt.first.is_none() && doubt.second.as_ref().is_some_and(is_counted);
    let numbers_of = |text: &str| read(text, Some(lang)).into_iter().filter(is_counted).collect::<Vec<_>>();
    let (numbers, of_the_ear) = (numbers_of(heard), numbers_of(&ear.text));
    let is_of_an_ear = |own: &Fact| place.facts().any(|(_, reading)| same(own, reading));
    let has_more = is_far || numbers.len() > of_the_ear.len() || two_ears(&ear.text, heard, lang).doubts.iter().any(is_more);
    if !has_more || numbers.iter().chain(&in_pieces(heard, lang)).any(is_of_an_ear) {
        return Ok(None);
    }
    // The rent stands beside the fee in both, and "in 2027" is no price.
    let words = tokens(heard, lang);
    let is_beside = |own: &Fact| of_the_ear.iter().any(|other| other.start != fact.start && same(own, other));
    let is_parted = |own: &Fact| own.unit.is_none() && words.iter().rfind(|word| word.end as i64 <= own.start).is_some_and(|word| is_one_of(PARTS, word, lang));
    let of_it: Vec<&Fact> = numbers.iter().filter(|own| sort(own) == sort(fact) && !counts_a_thing(own, heard, lang) && !is_beside(own)).collect();
    let has_coin = of_it.iter().any(|own| own.unit.is_some());
    let of_it: Vec<&Fact> = of_it.into_iter().filter(|own| !(has_coin && is_parted(own))).collect();
    match of_it[..] {
        [] => Ok(None),
        // "6000 riyals and 900": the first one is whole.
        [one, ref more @ ..] if !is_piece(one, &numbers) && (more.is_empty() || one.unit.is_some() && more.iter().all(|other| other.unit.is_none())) => Ok(Some(one.clone())),
        _ => Err(NoVote::OtherNumbers),
    }
}

/// Where the line stands in an answer with many more words: all words of the ear beside its number are there, in their order. A line with no more
/// than two of them ("So 5000 riyals") is the whole answer.
fn line_with_more(ear: &Ear, fact: &Fact, heard: &str, lang: &str) -> Option<Range<usize>> {
    let line = tokens(&ear.text, lang);
    let own = span(&line, fact)?;
    let there = tokens(heard, lang);
    if line.len() - own.len() <= 2 {
        return Some(there.first()?.start..there.last()?.end);
    }
    let mut found: Vec<usize> = Vec::new();
    for (_, word) in line.iter().enumerate().filter(|(at, _)| !own.contains(at)) {
        let from = found.last().map_or(0, |last| last + 1);
        found.push(from + there.get(from..)?.iter().position(|one| one.word == word.word)?);
    }
    Some(there.get(*found.first()?)?.start..there.get(*found.last()?)?.end)
}

/// Whether this number may be one with the number beside it: "5000 and 900 dirhams". `all`: the numbers of the same text.
fn is_piece(number: &Fact, all: &[Fact]) -> bool {
    all.iter().any(|last| last.pieces.as_ref().is_some_and(|two| number.start < last.end && number.end > two.at.0))
}

/// Two kinds that say the same thing: "5000" and "5000 riyals".
fn sort(fact: &Fact) -> &str {
    if fact.kind == "amount" { "number" } else { &fact.kind }
}

/// The fact that stands in `heard` where `fact` stands in the ear's text.
fn fact_at(ear: &Ear, fact: &Fact, heard: &str, lang: &str) -> Result<Option<Fact>, NoVote> {
    let lined = two_ears(&ear.text, heard, lang);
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
        // Where it stands in the answer goes with it, so that a number beside it is seen.
        Some(words) if folded(&words, lang) == folded(fact, lang) => Ok(Some(Fact { uid: words.uid, start: words.start, end: words.end, ..fact.clone() })),
        _ => Err(NoVote::Elsewhere),
    }
}

/// The numbers of `text` that may be one number in two pieces, "200 and 50 thousand", each as the one number.
fn in_pieces(text: &str, lang: &str) -> Vec<Fact> {
    let of_two = |last: Fact| last.pieces.as_ref().map(|two| two.value).map(|value| Fact { value: value.into(), also: Vec::new(), ..last });
    read(text, Some(lang)).into_iter().filter_map(of_two).collect()
}

/// Whether right behind the number stands a word that is surely a thing. Another word ("4000 and 5 monthly") says nothing.
fn counts_a_thing(number: &Fact, text: &str, lang: &str) -> bool {
    tokens(text, lang).iter().find(|word| word.start as i64 >= number.end).is_some_and(|word| word.gap.trim().is_empty() && is_thing(word, lang))
}

/// One of the shared list, or a word that ends as many things do.
fn is_thing(word: &Token, lang: &str) -> bool {
    const NO_THINGS: &[&str] = &["this", "thanks", "plus", "minus", "less", "unless", "always", "perhaps", "sometimes", "does", "yours", "guys", "ہیں", "میں", "نہیں", "ہوں", "کریں", "دیں", "ملیں"];
    let ends: &[&str] = match lang {
        "en" => &["s"],
        "ar" => &["ات"],
        "ur" => &["یں", "وں", "یاں"],
        _ => &[],
    };
    let is_many = || word.word.chars().count() > 3 && ends.iter().any(|end| word.word.ends_with(&fold(end, lang)));
    is_known_thing(word, lang) || is_many() && !is_one_of(NO_THINGS, word, lang)
}

fn is_known_thing(word: &Token, lang: &str) -> bool {
    let one = ["es", "s"].iter().filter_map(|end| word.word.strip_suffix(end)).filter(|_| lang == "en").any(|one| THINGS.contains(&one));
    one || is_one_of(THINGS, word, lang) || strings(&number_words()["numbers"][lang]["counted"]["words"]).iter().any(|known| fold(known, lang) == word.word)
}

/// "4000 and 3 shops": a price and a count, when a thing stands right behind the small number. "4000 and 5." may be 4,005, "5000 and 600" may be
/// one number, and so may "200 and 5". `text`: where `last` stands.
pub fn is_apart(last: &Fact, text: &str, lang: &str) -> bool {
    let is_small = last.pieces.as_ref().is_some_and(|two| !two.alone && two.value >= 1_000.0) && last.value.num().is_some_and(|value| value < 10.0);
    is_small && counts_a_thing(last, text, lang)
}

/// Only a number that stands in the answer one time says something about the place: of "20 for 20 riyals" nobody knows which one is meant.
/// `own`: the words of the answer that belong to the line.
fn stands_once(vote: &Fact, (ear, fact): (&Ear, &Fact), own: &str, lang: &str) -> bool {
    // Somebody who says a price two times ("4,000, 4,000 riyals") says it two times in the ear's line too.
    let times = |text: &str, one: &Fact| read(text, Some(lang)).iter().filter(|other| same(other, one)).count();
    times(own, vote) <= times(&ear.text, fact).max(1)
}

/// Whether no other number stands beside this one in the answer that may belong to it, or an ear's line has that one there too. "5000 and 900", "1
/// year and about 6 months", "2 hours and a half": nobody knows whether it is the same number, whatever joins the two. `at`: the words of `vote`
/// among `all`.
fn is_alone_there(place: &Place, vote: &Fact, (text, all, times): (&str, &[Token], Option<&Times>), at: &Range<usize>, lang: &str) -> bool {
    let of_ear = |(ear, fact): (&Ear, &Fact)| {
        let line = tokens(&ear.text, lang);
        let own = span(&line, fact)?;
        // Those near it, and all others on that side of the line.
        let mut sides = numbers_beside((&ear.text, &line, None), &own, fact, lang).map(|side| side.into_iter().map(|one| one.number).collect::<Vec<_>>());
        let others = read(&ear.text, Some(lang)).into_iter().filter(|other| other.end <= fact.start || other.start >= fact.end);
        others.for_each(|other| sides[usize::from(other.start >= fact.end)].push(other));
        Some(sides)
    };
    let ears: Vec<[Vec<Fact>; 2]> = place.facts().filter_map(of_ear).collect();
    let there = numbers_beside((text, all, times), at, vote, lang);
    // "900 and 15 dirhams" is the 915 of an ear, when the number in doubt is no piece of it.
    let wholes = in_pieces(text, lang);
    let chars = |words: &Range<usize>| (all[words.start].start as i64, all[words.end - 1].end as i64);
    let covers = |whole: &Fact, words: &Range<usize>| {
        let from = whole.pieces.as_ref().map_or(whole.start, |two| two.at.0);
        from < chars(words).1 && chars(words).0 < whole.end
    };
    let has_too = |side: usize, one: &Beside| {
        let whole = wholes.iter().find(|whole| covers(whole, &one.at) && !covers(whole, at));
        // A "9" somewhere is no "9 days".
        let is_that = |own: &Fact| sort(own) == sort(&one.number) && (same(own, &one.number) || whole.is_some_and(|whole| same(own, whole)));
        ears.iter().any(|ear| ear[side].iter().any(is_that))
    };
    there.iter().enumerate().all(|(side, there)| there.iter().all(|one| one.is_another || has_too(side, one)))
}

/// A number that stands near another one.
struct Beside {
    number: Fact,
    /// Its words in the answer.
    at: Range<usize>,
    /// It counts something else, so it is no piece of that one ([`are_two`]).
    is_another: bool,
}

/// Words that stand between two pieces of one number: "5000 and then 900", "1 year and about 6 months". They do not part them.
const JOINS: &[&str] = &[
    "a", "an", "the", "and", "but", "as", "then", "also", "plus", "with", "another", "more", "extra", "additional", "about", "around", "roughly", "approximately", "nearly", "almost", "maybe", "perhaps", "probably", "only",
    "just", "exactly", "like", "say", "so", "well", "i", "think", "mean", "guess", "yes", "yeah", "okay", "ok", "uh", "um", "uhm", "er", "erm", "eh", "ah", "hmm", "or", "on", "top", "of", "that", "it", "you", "know", "besides", "addition", "little", "bit", "over", "later",
    "ثم", "بعدين", "بعدها", "كمان", "أيضا", "برضو", "زائد", "زيادة", "حوالي", "تقريبا", "يمكن", "ربما", "فقط", "بس", "يعني", "حدود", "أكثر", "أو", "آه", "نعم", "طيب", "فوق", "فوقها", "فوقه", "هذا", "هذي", "ذلك", "إلى", "إضافة", "بالإضافة", "علاوة", "الحين",
    "اور", "پھر", "بھی", "مزید", "جمع", "تقریباً", "تقریبا", "قریب", "قریباً", "شاید", "صرف", "بس", "یعنی", "کوئی", "تو", "یا", "ہاں", "جی", "زیادہ", "اوپر", "سے",
    "aur", "phir", "bhi", "mazeed", "jama", "taqreeban", "taqriban", "qareeb", "shayad", "sirf", "bas", "yani", "koi", "to", "ya", "haan", "ji", "zyada", "ziada", "upar", "se",
];

/// Words that part a price from what it is for, also when no coin stands there: "5000 for 12 months", "5000 in 3 parts".
const PARTS: &[&str] = &["for", "in", "every", "each", "per", "within", "during", "after", "before", "until", "لمدة", "كل", "لكل", "في", "خلال", "بعد", "قبل", "على", "ہر", "فی", "har", "fi"];

fn is_one_of(list: &[&str], word: &Token, lang: &str) -> bool {
    list.iter().any(|known| fold(known, lang) == word.word)
}

/// A word that does not part two pieces of a number: one of [`JOINS`], also with an Arabic "and" on it, or a coin.
fn joins(word: &Token, lang: &str) -> bool {
    let and = strings(&number_words()["numbers"][lang]["and"]);
    let rest = and.iter().find_map(|and| word.word.strip_prefix(&fold(and, lang)));
    let is_coin = || read(&format!("5000 {}", word.text), Some(lang)).iter().any(|fact| fact.kind == "amount");
    is_one_of(JOINS, word, lang) || rest.is_some_and(|rest| rest.is_empty() || JOINS.iter().any(|known| fold(known, lang) == rest)) || is_coin()
}

/// "And", also on the word itself in Arabic.
fn is_and(word: &Token, lang: &str) -> bool {
    let and = strings(&number_words()["numbers"][lang]["and"]);
    let begins = |and: &String| lang == "ar" && word.word.strip_prefix(&fold(and, lang)).is_some_and(|rest| rest.is_empty() || rest.starts_with(|c: char| c.is_ascii_digit()) || rest.chars().count() > 2);
    and.iter().any(|and| fold(and, lang) == word.word || begins(and)) || is_one_of(&["and", "plus", "then", "besides", "زائد", "ثم", "إضافة", "بالإضافة", "پھر", "مزید", "علاوہ", "phir", "with", "together", "مع", "ساتھ", "saath", "sath"], word, lang) || is_or(word, lang)
}

fn is_or(word: &Token, lang: &str) -> bool {
    // "يا" calls somebody in Arabic.
    is_one_of(&["or", "أو", "ya"], word, lang) || lang == "ur" && is_one_of(&["یا"], word, lang)
}

/// Words of somebody who corrects a number: "5000, no wait, 7000".
const TURNS: &[&str] = &[
    "no", "nope", "sorry", "excuse", "wait", "minute", "moment", "second", "actually", "rather", "instead", "correction", "make", "خليها", "خلها", "چلیں", "چلو", "دقيقة", "لحظة", "منٹ", "سیکنڈ", "آسف", "آسفة", "عفوا", "قصدي", "أقصد", "معليش", "معاف", "معذرت", "سوری", "maaf", "الصحيح", "الأصح",
    // "Instead of".
    "بدل", "بدلا",
];
/// The "no" of these languages is a "not" too: "I cannot give more than 5000", "do not give him 400".
const NOTS: &[&str] = &["لا", "نہیں", "nahi", "nahin"];

/// How many words may stand between two numbers when somebody corrects the first one there. `None`: nobody does.
fn turned(between: &[Token], is_over: bool, lang: &str) -> Option<usize> {
    let nots = between.iter().filter(|word| is_one_of(NOTS, word, lang)).count();
    if between.iter().any(|word| is_one_of(TURNS, word, lang)) { Some(if is_over { 3 } else { 6 }) } else { (nots > 0).then_some(nots + 1) }
}

/// What a number counts.
#[derive(Debug, PartialEq)]
enum Of {
    /// Nobody can say it.
    Unknown,
    Money,
    Percent,
    Duration,
    Clock,
    Day,
    Thing(String),
}

/// A number and its words in the answer.
struct Counted<'a> {
    number: &'a Fact,
    at: Range<usize>,
}

impl Counted<'_> {
    /// `behind`: the words behind it, up to the next number. `is_parted`: a word of [`PARTS`] stands before it.
    fn of(&self, behind: &[Token], is_parted: bool, lang: &str) -> Of {
        match self.number.kind.as_str() {
            "amount" => Of::Money,
            // "Six years and a half for the money" is no 50 percent.
            "percent" if tokens(&self.number.text, lang).last().is_some_and(|word| is_half(word, lang)) => Of::Unknown,
            "percent" => Of::Percent,
            "duration" => Of::Duration,
            "time" => Of::Clock,
            "date" | "day" | "weekday" | "month" | "prayer" => Of::Day,
            "number" if self.number.coin.is_none() => {
                let Some(word) = behind.first().filter(|word| word.gap.trim().is_empty()) else { return Of::Unknown };
                // "900 somethings" may be a coin that nobody knows: a big number is a count only when it is a known thing or stands apart.
                let is_sure = is_parted || self.number.value.num().is_some_and(|value| value < 100.0);
                // "نو لگیں گے": a verb ends like many things.
                let is_verb = behind.get(1).is_some_and(|next| is_one_of(&["گے", "گی", "گا"], next, lang));
                let is_it = is_known_thing(word, lang) || self.is_one_of_something(behind, lang) || is_sure && is_thing(word, lang) && !is_verb && !is_like_a_unit(&word.word, lang);
                if is_it { Of::Thing(word.word.clone()) } else { Of::Unknown }
            }
            _ => Of::Unknown,
        }
    }
}

impl Counted<'_> {
    /// "One moment please", "one more thing": a word and no digit, and nothing behind it that could make a number with it.
    fn is_one_of_something(&self, behind: &[Token], lang: &str) -> bool {
        const PARTS_OF_ONE: &[&str] = &["quarter", "third", "ربع", "ثلث", "چوتھائی", "پاؤ", "تہائی"];
        let is_number = |word: &Token| weak_number(word, self.number, lang).is_some() || read(&word.text, Some(lang)).iter().any(is_counted);
        let may_be_one = |word: &Token| is_number(word) || is_one_of(PARTS_OF_ONE, word, lang) || is_like_a_unit(&word.word, lang);
        let next: Vec<&Token> = behind.iter().take(2).take_while(|word| word.gap.trim().is_empty() && !is_and(word, lang)).collect();
        let is_word = self.number.value.num() == Some(1.0) && !self.number.text.chars().any(char::is_numeric);
        is_word && next.iter().any(|word| !joins(word, lang)) && !next.into_iter().any(may_be_one)
    }
}

/// Things that people rent and buy, and that do not end like many things.
const THINGS: &[&str] = &[
    "shop", "box", "piece", "room", "chair", "worker", "people", "محل", "دكان", "صندوق", "غرفة", "قطعة", "كرسي", "عامل", "عمال", "دکان", "دکانوں", "ڈبہ", "ڈبے", "کمرہ", "کمرے", "مزدور", "لوگ", "آدمی", "پیزز", "پیسز", "dukan", "dukanon", "dukanen", "kamre", "mazdoor", "log",
];

/// A coin, a small one ("fils"), hundreds or minutes, or a word that an engine may have written for one ("durhams", "rupies", "minuts").
fn is_like_a_unit(word: &str, lang: &str) -> bool {
    const ALIKE: f64 = 0.75;
    let words = number_words();
    let of_each = |list: &serde_json::Value| list.as_object().into_iter().flat_map(|all| all.values()).flat_map(strings).collect::<Vec<_>>();
    let small = words["units"]["small_money"].as_object().into_iter().flat_map(|coins| coins.values()).flat_map(|coin| strings(&coin["words"]));
    let units = [of_each(&words["units"]["currency"]), strings(&words["units"]["same_currency"]), of_each(&words["units"]["duration"])].concat();
    let numbers = ["hundred", "scale", "scale_plural"].into_iter().flat_map(|list| strings(&words["numbers"][lang][list])).chain(["مئات", "سینکڑوں", "سیکڑوں"].map(String::from));
    let letters = |word: &str| word.chars().collect::<Vec<_>>();
    let is_alike = |unit: String| {
        let unit = fold(&unit, lang);
        unit.chars().count() > 3 && SequenceMatcher::new(&letters(word), &letters(&unit)).ratio() >= ALIKE
    };
    small.map(|coin| fold(&coin, lang)).any(|coin| coin == word) || units.into_iter().chain(numbers).any(is_alike)
}

/// A price with its coin, or a percent: no piece of another number.
fn is_whole_price(number: &Fact) -> bool {
    number.kind == "percent" || number.kind == "amount" && number.unit.is_some() && number.value.num().is_some_and(|value| value >= 100.0)
}

/// Whether two numbers beside each other are two for sure, because each counts something else: "5000 riyals for 12 months", "4000 and 3 shops". Not
/// "5000 riyals and 900", "1 year and 6 months", "100 and 20 days", "at 5 and 30 minutes".
fn are_two(first: &Counted<'_>, second: &Counted<'_>, words: &[Token], lang: &str) -> bool {
    let between = words.get(first.at.end..second.at.start).unwrap_or_default();
    let is_parted = between.iter().any(|word| is_one_of(PARTS, word, lang));
    let behind = words.get(second.at.end..).unwrap_or_default();
    let (one, two) = (first.number.value.num(), second.number.value.num());
    // Two whole prices, each with its coin, and the second one is that of something new: "5000 riyals and the deposit is 900 riyals". Everything
    // else stands in place of the first one ("5000 dirhams, let me check, 7000 dirhams").
    let is_open = turned(between, false, lang).is_some() || between.iter().any(|word| is_or(word, lang));
    let is_new = names_something_new(words, first.at.end..second.at.start, lang);
    if is_whole_price(first.number) && is_whole_price(second.number) && is_new && !is_open {
        return true;
    }
    match (first.of(between, false, lang), second.of(behind, is_parted, lang)) {
        (_, Of::Unknown) | (Of::Unknown, Of::Money) => false,
        // Nobody says 4,003 shops or 5,006 months like this.
        (Of::Unknown, _) => is_parted || one.is_some_and(|one| one >= 1_000.0) && two.is_some_and(|two| two < 10.0),
        // "3 months after 7 months".
        (Of::Duration, Of::Duration) if lang != "ur" => between.last().is_some_and(|word| is_one_of(&["after", "before", "بعد", "قبل"], word, lang)),
        (Of::Clock, Of::Duration) => is_parted || second.number.unit.as_deref() != Some("minute"),
        (one, two) => one != two,
    }
}

/// Whether a sentence ends right before this word.
fn ends_before(word: &Token) -> bool {
    word.gap.contains(['.', '?', '!', '؟', '۔'])
}

/// What has a price of its own beside the price that is spoken about. Only what stands here parts two numbers of one sort: nobody can list what
/// people say when they correct a number. A word that is missing costs a red line for nothing, and never makes a wrong number clear. So no word
/// for the price itself belongs here (price, cost, amount, total).
const PRICED: &[&str] = &[
    "deposit", "salary", "salaries", "rent", "fee", "commission", "tax", "vat", "insurance", "installation", "delivery", "shipping", "transport", "maintenance", "repair", "rest", "remaining", "remainder", "discount", "bonus", "penalty", "advance", "license", "visa",
    "عربون", "راتب", "رواتب", "إيجار", "عمولة", "ضريبة", "تأمين", "تركيب", "توصيل", "شحن", "صيانة", "تصليح", "باقي", "متبقي", "خصم", "رسوم", "قسط", "غرامة", "رخصة", "سالري", "ديبوزت",
    "ایڈوانس", "تنخواہ", "سیلری", "کرایہ", "کرائے", "فیس", "ٹیکس", "کمیشن", "ڈپازٹ", "ڈپوزٹ", "بیعانہ", "انشورنس", "مرمت", "ڈیلیوری", "باقی", "بقایا", "ڈسکاؤنٹ", "جرمانہ",
    "tankhwah", "kiraya", "baqi", "bayana",
];

/// The thing of [`PRICED`] that this word names: also of many, and with an Arabic "and", "the" or "for" on it.
fn priced(word: &Token, lang: &str) -> Option<&'static str> {
    let without = |word: &str, before: &[&str]| -> Vec<String> { std::iter::once(word).chain(before.iter().filter_map(|one| word.strip_prefix(&fold(one, lang)))).map(str::to_owned).collect() };
    let forms: Vec<String> = match lang {
        "ar" => without(&word.word, &["و"]).iter().flat_map(|word| without(word, &["ال", "لل", "بال", "ل", "ب"])).collect(),
        "en" => std::iter::once(word.word.as_str()).chain(word.word.strip_suffix('s')).map(str::to_owned).collect(),
        _ => vec![word.word.clone()],
    };
    PRICED.iter().find(|known| forms.contains(&fold(known, lang))).copied()
}

/// Whether these words name something with a price of its own that was not named before them. Not "the rent is 5000 riyals, the rent is 7000".
fn names_something_new(words: &[Token], between: Range<usize>, lang: &str) -> bool {
    let is_named = |thing: &str| words[..between.start].iter().any(|word| priced(word, lang) == Some(thing));
    words[between.clone()].iter().filter_map(|word| priced(word, lang)).any(|thing| !is_named(thing))
}

/// The price itself, as people name it.
const THE_PRICE: &[&str] = &["price", "سعر", "السعر", "والسعر", "قیمت", "qeemat"];

/// Whether these words name the price, or a thing with one, while the number before them is that of another thing of [`PRICED`].
fn names_the_price_behind_another(words: &[Token], between: Range<usize>, lang: &str) -> bool {
    let is_the_price = |word: &Token| THE_PRICE.iter().any(|known| fold(known, lang) == word.word);
    let is_of_a_thing = words[..between.start].iter().any(|word| priced(word, lang).is_some());
    is_of_a_thing && (words[between.clone()].iter().any(is_the_price) || names_something_new(words, between, lang))
}

/// The numbers near `at`, before it and behind it.
fn numbers_beside(answer: (&str, &[Token], Option<&Times>), at: &Range<usize>, own: &Fact, lang: &str) -> [Vec<Beside>; 2] {
    [false, true].map(|is_behind| numbers_on_side(answer, at, own, is_behind, lang))
}

/// The numbers on one side of `at` that stand near it ([`is_near`]). Beyond a full stop only one of the same sort counts: "1 year. And 6 months."
/// may be one number, "15 percent. And 40 boxes." is two.
fn numbers_on_side((text, words, times): (&str, &[Token], Option<&Times>), at: &Range<usize>, own: &Fact, is_behind: bool, lang: &str) -> Vec<Beside> {
    // So many words are read together, because a number may have some of its own.
    const TOGETHER: usize = 14;
    let part = if is_behind { at.end..(at.end + TOGETHER).min(words.len()) } else { at.start.saturating_sub(TOGETHER)..at.start };
    let (Some(first), Some(last)) = (words.get(part.start), part.end.checked_sub(1).and_then(|k| words.get(k))) else { return Vec::new() };
    // Without the number beside them: with it the reader says nothing about "1 year and a half".
    let facts = read(&slice(&text.chars().collect::<Vec<_>>(), first.start, last.end), Some(lang));
    let covers = |fact: &Fact, word: &Token| fact.start < (word.end - first.start) as i64 && ((word.start - first.start) as i64) < fact.end;
    let is_number = |fact: &Fact| matches!(sort(fact), "number" | "percent" | "duration");
    let is_known = |k: usize| facts.iter().any(|fact| is_number(fact) && covers(fact, &words[k]));
    let joining: Vec<bool> = part.clone().map(|k| !is_known(k) && joins(&words[k], lang)).collect();
    let is_joining = |k: usize| k.checked_sub(part.start).and_then(|k| joining.get(k)).is_some_and(|joins| *joins);
    let between = |its: &Range<usize>| if is_behind { at.end..its.start } else { its.end..at.start };
    // Each number with its words. A word that may be a number and may be none ("سو" is a hundred, or "so") is one only when nothing but joining
    // words stands between, or an "and" right beside it.
    let its_words = |fact: &Fact| {
        let mut own = part.clone().filter(|k| covers(fact, &words[*k]));
        own.next().map(|from| from..own.next_back().unwrap_or(from) + 1)
    };
    let is_joined = |k: usize| {
        let next = if is_behind { k.checked_sub(1).filter(|next| *next >= at.end) } else { Some(k + 1).filter(|next| *next < at.start) };
        next.is_some_and(|next| is_and(&words[next], lang)) || between(&(k..k + 1)).all(is_joining)
    };
    let known = facts.iter().filter_map(|fact| Some((fact.clone(), its_words(fact)?))).filter(|(fact, its)| !fact.bare || its.len() > 1 || is_joined(its.start));
    // The "5" of "5 January" and of "5 pm" is no number of its own.
    let is_dated = |k: usize| facts.iter().any(|fact| matches!(fact.kind.as_str(), "date" | "time") && !fact.bare && covers(fact, &words[k]) && its_words(fact).is_some_and(|its| its.len() > 1));
    let weak = part.clone().filter(|k| !is_known(*k) && !is_dated(*k) && is_joined(*k)).filter_map(|k| Some((weak_number(&words[k], own, lang)?, k..k + 1)));
    let is_stop = |k: usize| words.get(k).is_some_and(ends_before);
    let beside = |(number, its): (Fact, Range<usize>)| {
        let between = between(&its);
        let is_over = (between.start..=between.end).any(is_stop);
        // An "and" behind another number belongs to that one, and one before a full stop to nobody.
        let and = between.clone().find(|k| is_and(&words[*k], lang)).filter(|_| !is_over && !between.clone().any(is_known));
        // "One minute" is said by somebody who corrects it.
        let is_pause = |fact: &Fact| fact.kind == "duration" && fact.value.num() == Some(1.0) && matches!(fact.unit.as_deref(), Some("minute" | "second"));
        let is_clear = !between.clone().any(|k| facts.iter().any(|fact| is_number(fact) && !is_pause(fact) && covers(fact, &words[k])));
        let turned = turned(&words[between.clone()], is_over, lang).filter(|_| is_clear);
        let (it, this) = (Counted { number: &number, at: its.clone() }, Counted { number: own, at: at.clone() });
        // "And for the rest 900" a second later is a number of its own, also without a coin. "And 900" and "hold on, 900" are not, however slowly
        // somebody speaks.
        let is_new = names_something_new(words, between.clone(), lang);
        let is_later = is_new && turned.is_none() && !between.clone().any(|k| is_or(&words[k], lang)) && times.is_some_and(|times| times.are_apart(at, &its));
        // Before it stands the price of something else, and ours is named: "the deposit is 900 riyals and the price is 5000 riyals". Without both names
        // it can be what was corrected: "7000 riyals instead of 5000 riyals".
        let is_first = || !is_behind && is_whole_price(&number) && is_whole_price(own) && turned.is_none() && !between.clone().any(|k| is_or(&words[k], lang)) && names_the_price_behind_another(words, between.clone(), lang);
        let is_another = is_later || is_first() || if is_behind { are_two(&this, &it, words, lang) } else { are_two(&it, &this, words, lang) };
        let is_alike = sort(&number) == sort(own);
        // "5000 dirhams, let me see, 7000": nobody can list what people say when they correct a number. One with its own coin is often another price.
        // It counts nothing and is no "4" beside 4,200.
        let is_size = || number.value.num().zip(own.value.num()).is_none_or(|(one, two)| one * 20.0 >= two && two * 20.0 >= one);
        let is_bare = || number.kind == "number" && number.unit.is_none() && it.of(words.get(its.end..).unwrap_or_default(), false, lang) == Of::Unknown;
        // One of the same sort and size behind it, whatever the words between are, is a correction, unless they name something new, also behind a
        // full stop ("5000 dirhams. Let me check. 7000 dirhams.").
        let is_in_its_place = is_behind && is_alike && !is_another && !is_new && is_clear && is_size();
        let more = if is_in_its_place || is_alike && !is_another && !is_over && is_clear && is_bare() && is_size() { 3 } else { 1 };
        // "5 pm, make it 6 pm", "Monday or Tuesday".
        let has_or = is_clear && between.clone().any(|k| is_or(&words[k], lang));
        let is_other_one = is_alike && (turned.is_some() || has_or || is_in_its_place);
        let is_it = (is_number(&number) || is_other_one) && (!is_over || is_alike) && is_near(between, and, turned.unwrap_or(1).max(more), &is_joining);
        is_it.then(|| Beside { is_another, number: number.clone(), at: its.clone() })
    };
    known.chain(weak).filter_map(beside).collect()
}

/// Whether so little stands between two numbers that they may be one, or the second one in place of the first: no more than `most` words, or an
/// "and" with up to three on each side of it ("5000 for the big one and then 900", "5000 and in the end 900"). [`JOINS`] and coins are not counted.
fn is_near(between: Range<usize>, and: Option<usize>, most: usize, is_joining: &dyn Fn(usize) -> bool) -> bool {
    let many = |part: Range<usize>| part.filter(|k| !is_joining(*k)).count();
    many(between.clone()) <= most || and.is_some_and(|and| many(between.start..and) <= 3 && many(and..between.end) <= 3)
}

fn is_half(word: &Token, lang: &str) -> bool {
    strings(&number_words()["numbers"][lang]["half"]).iter().any(|half| fold(half, lang) == word.word)
}

/// A word that is a number only beside another one, so that the reader leaves it out: "nine" in some languages, a half, and "a year" in a
/// language that says no "a".
fn weak_number(word: &Token, own: &Fact, lang: &str) -> Option<Fact> {
    let read_with = |text: String| read(&text, Some(lang)).into_iter().next();
    let nine = || read_with(format!("{} %", word.text)).and_then(|fact| fact.value.num());
    let half = || is_half(word, lang).then_some(0.5);
    let year = || read_with(format!("1 {}", word.text)).filter(|fact| own.kind == "duration" && fact.kind == "duration").map(|_| 1.0);
    nine().or_else(half).or_else(year).map(|value| Fact { text: word.text.clone(), ..Fact::new("number", value, None) })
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

#[cfg(test)]
mod tests {
    use super::*;

    fn times(text: &str, words: &[(&str, u64, u64)]) -> Option<Vec<(i64, i64)>> {
        let words: Vec<_> = words.iter().map(|(text, start_ms, end_ms)| engine::Word { text: (*text).to_owned(), start_ms: *start_ms, end_ms: *end_ms, confidence: None }).collect();
        Written::new(text.to_owned(), &words, 1_000, 2_000).times(&tokens(text, "en")).map(|times| times.0)
    }

    #[test]
    fn times_count_only_when_every_word_has_one_and_they_go_on() {
        let text = "It is 5000 riyals.";
        let all = [("It", 0, 200), ("is", 200, 400), ("5000", 400, 900), ("riyals.", 900, 2_300)];
        assert_eq!(times(text, &all), Some(vec![(1_000, 1_200), (1_200, 1_400), (1_400, 1_900), (1_900, 3_300)]), "in the time of the call");
        assert_eq!(times(text, &[]), None, "an engine without times");
        assert_eq!(times(text, &all[..3]), None, "a word without its time");
        assert_eq!(times(text, &[all[0], all[1], ("6000", 400, 900), all[3]]), None, "a word that is not in the text");
        assert_eq!(times(text, &[all[0], all[1], ("5000", 100, 900), all[3]]), None, "back in time");
        assert_eq!(times(text, &[all[0], all[1], ("5000", 900, 400), all[3]]), None, "it ends before it begins");
        assert_eq!(times(text, &[all[0], all[1], all[2], ("riyals.", 900, 2_301)]), None, "behind the end of the clip");
        // One word of the engine may be two of ours, and the other way round.
        assert_eq!(times("It is 5000.", &[("It is", 0, 400), ("5000.", 400, 900)]), Some(vec![(1_000, 1_400), (1_000, 1_400), (1_400, 1_900)]));
        assert_eq!(times("It is 5 000.", &[("It", 0, 200), ("is", 200, 400), ("5", 400, 500), ("000.", 500, 900)]).map(|times| times.last().copied()), Some(Some((1_500, 1_900))));
    }

    #[test]
    fn how_far_two_moments_are() {
        assert_eq!([far((0, 500), (300, 900)), far((0, 500), (1_500, 1_900)), far((1_500, 1_900), (0, 500))], [0, 1_000, 1_000]);
    }
}
