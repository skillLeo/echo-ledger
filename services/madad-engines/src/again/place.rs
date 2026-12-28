//! One doubtful place of a line, and what an engine's answer says about it.
//!
//! An engine that hears more of the call writes more. So its answer is lined up with the line first, word by word, and
//! only what stands at the place counts ([`heard_at`]). When the words around the place are not there, the answer is no
//! vote: a cut answer never says "nobody said it".

use std::fmt;
use std::ops::Range;

use madad_core::compare::{Doubt, TOO_DIFFERENT, is_month_in_one, nearly, same, sounds_like_another, two_ears, two_prices};
use madad_core::data::{number_words, strings};
use madad_core::difflib::SequenceMatcher;
use madad_core::key_facts::{Fact, answer, language, read, wrong_script};
use madad_core::names::sounds;
use madad_core::settle::alike;
use madad_core::short_answers::{self, Short};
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

    /// What ear 1 wrote in the next line of this person, as soon as it is there. Empty: nobody will ever know it.
    fn next_line(&self, side: Side) -> Pending<'_, String>;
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
        // "The 14th" and "14 August" do not sound alike: a word is missing.
        let is_month = doubt.first.as_ref().zip(doubt.second.as_ref()).is_some_and(|(one, two)| is_month_in_one(one, two));
        self.sounds_alike = !is_month && sound_alike(doubt.first.as_ref(), doubt.second.as_ref(), &self.language);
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
    pub(super) fn facts(&self) -> impl Iterator<Item = (&Ear, &Fact)> {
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
            // "روز" behind a price may be "a day": no vote for the "daily" that somebody else wrote.
            let is_half = one.kind == "per" && two.kind == "per" && one.maybe != two.maybe;
            return same(one, two) && !two_prices(one, two) && !is_half;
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
    /// It wrote the ears' number and, behind the line, another one that may stand in its place. That is a yes only when ear 1 has the other
    /// one in its next line, and that line is not there yet.
    NextLine,
}

impl NoVote {
    pub(super) fn name(self) -> &'static str {
        match self {
            NoVote::Empty => "empty",
            NoVote::WrongLetters => "wrong_letters",
            NoVote::Elsewhere | NoVote::OtherNumbers | NoVote::NextLine => "elsewhere",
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
}

/// How long it is from one to the other. 0 when they were said at the same moment.
fn far(one: (i64, i64), two: (i64, i64)) -> i64 {
    two.0.saturating_sub(one.1).max(one.0.saturating_sub(two.1)).max(0)
}

/// The longest answer that is read, in characters: twice the longest line of a call. Nobody says more in one clip, so an engine that writes more
/// has made it up, and reading it would hold up everybody else.
const LONGEST_ANSWER: usize = 4_000;

/// What an engine heard at the place. `next`: what ear 1 wrote in the next line of this person, `None` as long as nobody knows it.
pub(super) fn heard_at(place: &Place, written: &Written, next: Option<&str>) -> Result<Heard, NoVote> {
    let text = written.text.as_str();
    if text.chars().nth(LONGEST_ANSWER).is_some() {
        return Err(NoVote::Elsewhere);
    }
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
        if let Some(vote) = short_answer(place, text, lang, says("yes"))? {
            return Ok(plain(Some(vote)));
        }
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
    let mut waits = false;
    let vote = if more.is_some() {
        more
    } else if is_words(fact) { words_at(ear, fact, &own, lang)? } else { fact_at(ear, fact, &own, lang)? };
    if let Some(number) = vote.as_ref().filter(|vote| is_counted(vote)) {
        // The ear's own fact comes back when the reader makes none of the same words, and they were compared already.
        let is_read = number.uid != fact.uid;
        let at = |place: i64| place + piece.start as i64;
        let words = span(&all, &Fact { start: at(number.start), end: at(number.end), ..number.clone() });
        let line_end = all.iter().rposition(|word| word.start < piece.end).map_or(0, |last| last + 1);
        let alone = |next| !is_read || words.as_ref().is_some_and(|words| is_alone_there(place, number, (text, &all, line_end), words, next, lang));
        // Only a yes can be taken away by a number beside it: another value is a "no" with or without one.
        let is_yes = place.facts().any(|(_, reading)| same(number, reading));
        let is_alone = alone(Some(next.unwrap_or_default()));
        waits = is_yes && !is_alone && next.is_none() && alone(None);
        let is_sure = (is_alone || waits) && stands_once(number, (ear, fact), &own, lang);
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
    if waits { Err(NoVote::NextLine) } else { Ok(Heard { vote, is_only_a_no }) }
}

/// Another number that stands at the very moment of the number in doubt, when the ears' own one was said a second or more before or after it:
/// "The old price was 5000 riyals and the new one is 6000 riyals". The words alone take the 5000 for the place.
fn other_at_that_moment(place: &Place, (ear, fact): (&Ear, &Fact), text: &str, all: &[Token], times: &Times, lang: &str) -> Result<Option<Fact>, NoVote> {
    let Some(said) = place.said_ms.filter(|_| is_counted(fact)) else { return Ok(None) };
    let numbers = read(text, Some(lang));
    let of_the_line = read(&ear.text, Some(lang));
    let far_off = |own: &Fact| Some(far(times.of(&span(all, own)?)?, said));
    let (ours, others): (Vec<&Fact>, Vec<&Fact>) = numbers.iter().filter(|own| is_counted(own) && sort(own) == sort(fact)).partition(|own| place.facts().any(|(_, reading)| same(own, reading)));
    let is_other = |own: &&Fact| far_off(own) == Some(0) && !of_the_line.iter().any(|known| same(own, known));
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

/// Answers with a "no" in them that are no "no", and no yes for sure either: "no worries", لا مانع. They are no vote. They stand in the
/// list that every reader has.
fn not_a_no(lang: &str) -> Vec<Vec<String>> {
    let meaning = &number_words()["meaning"];
    let known = [&meaning["answer"]["not a no"], &meaning["answer_never_mind"]["words"]].map(strings).concat();
    known.iter().map(|known| tokens(known, lang).into_iter().map(|word| word.word).collect()).collect()
}

const UNCLEAR: &str = "unclear";

/// An answer with a yes word and a no word in it ([`short_answers`]): "absolutely not" and جی بالکل نہیں are no yes, whatever word stands first.
/// The vote when all ears heard this answer. No vote at all where nobody can know it, where it says something else than its first word, and
/// where the two ears do not agree and one of them heard such an answer: that is always asked. `None`: the words decide.
fn short_answer(place: &Place, text: &str, lang: &str, has_yes: bool) -> Result<Option<Fact>, NoVote> {
    if !place.facts().any(|(_, reading)| reading.kind == "yesno") {
        return Ok(None);
    }
    let of = |text: &str| short_answers::of(text, Some(lang));
    let all = |value: &str| place.ears().all(|ear| ear.fact.as_ref().is_some_and(|fact| fact.kind == "yesno" && fact.value.as_str() == Some(value)));
    let is_mixed = |ear: &Ear| matches!(of(&ear.text), Some(Short::No | Short::Ask | Short::WhyNot | Short::GoesOn));
    if !all("yes") && !all("no") && place.ears().any(is_mixed) {
        return Err(NoVote::Elsewhere);
    }
    let known = || Ok(place.facts().next().map(|(_, reading)| reading.clone()));
    match of(text) {
        Some(Short::No) if all("no") => known(),
        // The line before decided what the ears' "why not" is.
        Some(Short::Yes | Short::WhyNot) if all("yes") => known(),
        Some(Short::No | Short::GoesOn) if !has_yes => Ok(None),
        Some(Short::Yes) | None => Ok(None),
        Some(_) => Err(NoVote::Elsewhere),
    }
}

/// Every "yes", "no" and [`UNCLEAR`] one among these words, and which words say it. A "no" is read last, when no longer
/// answer begins there: "no problem" is a yes. "No, problem is the price" has a comma in it and is a no.
fn answers(words: &[Token], lang: &str) -> Vec<(&'static str, Range<usize>)> {
    let not_a_no = not_a_no(lang);
    let mut said = Vec::new();
    let mut at = 0;
    while at < words.len() {
        let run = |many: usize| words.get(at..at + many).filter(|run| run.iter().skip(1).all(|word| word.gap.trim().is_empty()));
        let of = |many: usize| answer(&run(many)?.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" "), Some(lang));
        let is_unclear = |many: usize| run(many).is_some_and(|run| not_a_no.iter().any(|known| known.iter().eq(run.iter().map(|word| &word.word))));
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
    // "For 3 shops 6000 riyals": the price is meant. "7000 room rent" alone may be one.
    let (things, prices): (Vec<&Fact>, Vec<&Fact>) = numbers.iter().filter(|own| sort(own) == sort(fact) && !is_beside(own)).partition(|own| counts_a_thing(own, heard, lang));
    let of_it = if prices.is_empty() { things } else { prices };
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

/// Whether right behind the number stands a word that is surely a thing. Another word says nothing: "7000 works" and "7000 laptops" look alike.
fn counts_a_thing(number: &Fact, text: &str, lang: &str) -> bool {
    tokens(text, lang).iter().find(|word| word.start as i64 >= number.end).is_some_and(|word| word.gap.trim().is_empty() && is_known_thing(word, lang))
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

/// Whether no other number stands in the answer that may stand in the place of this one or be a piece of it ([`are_alike`]), or ear 1 itself has
/// that one too: on the same side of its line, or in its next line when it stands behind this one. Then our user sees both, and nothing is
/// hidden. It does not matter how far away it stands and which words are between: nobody can list what people say when they correct a number.
/// `at`: the words of `vote` among `all`, `line_end`: where the words of the line end there. `next`: `None` takes every number behind the line
/// for one of the next line.
fn is_alone_there(place: &Place, vote: &Fact, (text, all, line_end): (&str, &[Token], usize), at: &Range<usize>, next: Option<&str>, lang: &str) -> bool {
    // Ear 1's numbers beside its own one, each in one piece.
    let of_ear = |text: &str| {
        let own = place.ear1.fact.as_ref()?;
        let line = tokens(text, lang);
        let at = span(&line, own)?;
        let wholes: Vec<Beside> = put_together(text, &line, lang).into_iter().filter(|whole| !whole.covers(&at)).collect();
        let [before, behind] = numbers_beside((text, &line), &at, own, lang).map(|numbers| numbers.into_iter().filter(|one| !wholes.iter().any(|whole| whole.covers(&one.at))).collect::<Vec<_>>());
        let (first, last): (Vec<_>, Vec<_>) = wholes.into_iter().partition(|whole| whole.at.start < at.start);
        Some([before.into_iter().chain(first).collect::<Vec<_>>(), behind.into_iter().chain(last).collect()])
    };
    let line = of_ear(&place.ear1.text).unwrap_or_default();
    let with_next = next.map(|next| (of_ear(&format!("{}. {next}", place.ear1.text)).unwrap_or_default(), tokens(&place.ear1.text, lang).len()));
    let wholes = put_together(text, all, lang);
    let is_there = |side: usize, one: &Beside| {
        let whole = wholes.iter().find(|whole| whole.covers(&one.at));
        // "5000 and" in this line and "900 dirhams" in the next one: nobody has said 5,000. And "900 and 15 dirhams" is the 915 of an ear, when
        // the number in doubt is no piece of it.
        let is_one = whole.is_some_and(|whole| whole.covers(at));
        let one = whole.filter(|_| !is_one).unwrap_or(one);
        // A "9" somewhere is no "9 days".
        let is_same = |own: &Beside| sort(&own.number) == sort(&one.number) && same(&own.number, &one.number);
        let goes_on = |(sides, from): &([Vec<Beside>; 2], usize)| sides[side].iter().any(|own| own.at.start >= *from && is_same(own) && own.is_said_again(one));
        line[side].iter().any(|own| is_same(own) && own.may_be(one)) || one.at.start >= line_end && !is_one && with_next.as_ref().is_none_or(goes_on)
    };
    // Said once more it is no other number, unless it has another coin than an ear's.
    let is_ours = |number: &Fact| same(number, vote) && place.facts().all(|(_, reading)| !same(vote, reading) || same(number, reading));
    let this = Beside::new(vote.clone(), at.clone(), all, lang);
    let [before, behind] = numbers_beside((text, all), at, vote, lang);
    // Each piece by itself: "7000 and 30 days to pay" may be a price and a time.
    before.iter().all(|one| !are_alike(one, &this, all, lang) || is_ours(&one.number) || is_there(0, one))
        && behind.iter().all(|one| !are_alike(&this, one, all, lang) || is_ours(&one.number) || is_there(1, one))
}

/// The numbers of [`in_pieces`] with all their words: "7000 and 500" is compared as 7,500.
fn put_together(text: &str, words: &[Token], lang: &str) -> Vec<Beside> {
    let of_two = |whole: Fact| {
        let start = whole.pieces.as_ref()?.at.0;
        let at = span(words, &Fact { start, ..whole.clone() })?;
        Some(Beside::new(whole, at, words, lang))
    };
    in_pieces(text, lang).into_iter().filter_map(of_two).collect()
}

/// A number of an answer or a line.
struct Beside {
    number: Fact,
    /// Its words.
    at: Range<usize>,
    /// The word before it, and the two behind it.
    before: Option<String>,
    next: [Option<String>; 2],
    /// A word stands right behind a number without a coin and a unit: it is what is counted, or a verb, or a coin that nobody knows.
    is_count: bool,
}

/// Words that part a price from what it is for, also when no coin stands there: "5000 for 12 months", "5000 in 3 parts".
const PARTS: &[&str] = &["for", "in", "every", "each", "per", "within", "during", "after", "before", "until", "لمدة", "كل", "لكل", "في", "خلال", "بعد", "قبل", "على", "ہر", "فی", "har", "fi"];

fn is_one_of(list: &[&str], word: &Token, lang: &str) -> bool {
    list.iter().any(|known| fold(known, lang) == word.word)
}

/// What a number counts, as far as it is sure. A thing behind it is not: "7000 shops", and "7000 shop rent".
#[derive(Debug, PartialEq)]
enum Of {
    /// Nobody can say it.
    Unknown,
    Money,
    Percent,
    Duration,
    Clock,
    Day,
}

impl Beside {
    fn new(number: Fact, at: Range<usize>, words: &[Token], lang: &str) -> Self {
        let word = |at: Option<usize>| at.and_then(|at| words.get(at)).map(|word| word.word.clone());
        let is_count = number.kind == "number" && words.get(at.end).is_some_and(|word| word.gap.trim().is_empty() && !is_like_a_unit(&word.word, lang));
        Beside { before: word(at.start.checked_sub(1)), next: [word(Some(at.end)), word(Some(at.end + 1))], number, at, is_count }
    }

    /// Whether ear 1's own line means the same as another engine with these digits. Both wrote the same sound, so each may have its own word for the
    /// thing, written nearly alike ("boxes", "boxis") or with the same word beside it. A price is no count, unless both go on with the same word:
    /// then one of them has left out the coin ("7000 for you", "7000 riyals for you"). A number with nothing behind it is all that ear 1 has
    /// understood of either.
    fn may_be(&self, other: &Beside) -> bool {
        let is_same = |one: &Option<String>, two: &Option<String>| one.is_some() && one == two;
        let goes_on = is_same(&self.next[0], &other.next[0]);
        let is_alike = self.next[0].as_deref().zip(other.next[0].as_deref()).is_some_and(|(one, two)| are_nearly_alike(one, two));
        match (self.is_count, other.is_count) {
            (true, true) => goes_on || is_alike || is_same(&self.before, &other.before) || is_same(&self.next[1], &other.next[1]),
            (false, false) => true,
            _ => goes_on || !self.is_count && self.number.kind == "number",
        }
    }

    /// Whether ear 1's next line says the number of another engine once more, and not something else with the same digits: "We have 7000 people",
    /// "Extension 7000." Only a coin says it, no same word behind both and no other sort: "I have lived here 3 years", and the Urdu word for
    /// tomorrow is yesterday and "in total" too.
    fn is_said_again(&self, other: &Beside) -> bool {
        [self, other].iter().all(|one| one.number.kind == "amount" && one.number.unit.is_some())
    }

    fn covers(&self, words: &Range<usize>) -> bool {
        self.at.start < words.end && words.start < self.at.end
    }

    fn of(&self, lang: &str) -> Of {
        match self.number.kind.as_str() {
            "amount" => Of::Money,
            // "Six years and a half for the money" is no 50 percent.
            "percent" if tokens(&self.number.text, lang).last().is_some_and(|word| is_half(word, lang)) => Of::Unknown,
            "percent" => Of::Percent,
            "duration" => Of::Duration,
            "time" | "prayer" => Of::Clock,
            "date" | "day" | "weekday" | "month" => Of::Day,
            _ => Of::Unknown,
        }
    }
}

/// Things that people rent and buy. They excuse no second number, they only say which of two numbers is the price.
const THINGS: &[&str] = &[
    "shop", "box", "piece", "room", "chair", "worker", "people", "part", "payment", "installment", "instalment", "item", "unit", "carton", "bag", "table", "car", "truck", "floor", "apartment", "employee", "guest", "seat", "ticket",
    "محل", "محلات", "دكان", "دكاكين", "صندوق", "صناديق", "غرفة", "غرف", "قطعة", "قطع", "كرسي", "كراسي", "عامل", "عمال", "دفعات", "سيارات", "شقق",
    "دکان", "دکانیں", "دکانوں", "ڈبہ", "ڈبے", "کمرہ", "کمرے", "کمروں", "مزدور", "مزدوروں", "لوگ", "آدمی", "کرسیاں", "کرسیوں", "گاڑیاں", "گاڑیوں", "قسطیں", "قسطوں", "پیزز", "پیسز", "dukan", "dukanon", "dukanen", "kamre", "mazdoor", "log",
];

/// One word in two spellings ("durham", "dirham").
fn are_nearly_alike(one: &str, two: &str) -> bool {
    const ALIKE: f64 = 0.75;
    let letters = |word: &str| word.chars().collect::<Vec<_>>();
    SequenceMatcher::new(&letters(one), &letters(two)).ratio() >= ALIKE
}

/// A coin, a small one ("fils"), hundreds or minutes, or a word that an engine may have written for one ("durhams", "rupies", "minuts").
fn is_like_a_unit(word: &str, lang: &str) -> bool {
    let words = number_words();
    let of_each = |list: &serde_json::Value| list.as_object().into_iter().flat_map(|all| all.values()).flat_map(strings).collect::<Vec<_>>();
    let small = words["units"]["small_money"].as_object().into_iter().flat_map(|coins| coins.values()).flat_map(|coin| strings(&coin["words"]));
    let units = [of_each(&words["units"]["currency"]), strings(&words["units"]["same_currency"]), of_each(&words["units"]["duration"])].concat();
    let numbers = ["hundred", "scale", "scale_plural"].into_iter().flat_map(|list| strings(&words["numbers"][lang][list])).chain(["مئات", "سینکڑوں", "سیکڑوں"].map(String::from));
    let is_alike = |unit: String| {
        let unit = fold(&unit, lang);
        unit.chars().count() > 3 && are_nearly_alike(word, &unit)
    };
    small.map(|coin| fold(&coin, lang)).any(|coin| coin == word) || units.into_iter().chain(numbers).any(is_alike)
}

/// Whether one of two numbers may stand in the place of the other one, or be a piece of it: any price for any price, any day for any day, however
/// much bigger one of them is. A number without a coin and a unit may be any of them.
fn are_alike(first: &Beside, second: &Beside, words: &[Token], lang: &str) -> bool {
    let is_parted = second.at.start.checked_sub(1).filter(|before| *before >= first.at.end).is_some_and(|before| is_one_of(PARTS, &words[before], lang));
    match (first.of(lang), second.of(lang)) {
        (_, Of::Unknown) | (Of::Unknown, Of::Money) => true,
        // "5000 for 12 months", "4000 and 3 months": nobody says 4,003 months like this.
        (Of::Unknown, _) => !(is_parted || first.number.value.num().is_some_and(|one| one >= 1_000.0) && second.number.value.num().is_some_and(|two| two < 10.0)),
        // "At 5 and 30 minutes".
        (Of::Clock, Of::Duration) => !is_parted && second.number.unit.as_deref() == Some("minute"),
        (one, two) => one == two,
    }
}

/// All numbers before `at` and behind it, also a word that may be one and may be none: "one", a half, "سو" (a hundred, or "so"). Ear 1 has written
/// the same word when it is none.
fn numbers_beside((text, words): (&str, &[Token]), at: &Range<usize>, own: &Fact, lang: &str) -> [Vec<Beside>; 2] {
    let letters: Vec<char> = text.chars().collect();
    [0..at.start, at.end..words.len()].map(|part| {
        let (Some(first), Some(last)) = (words.get(part.start), part.end.checked_sub(1).and_then(|k| words.get(k))) else { return Vec::new() };
        // Without the number beside them: with it the reader says nothing about "1 year and a half".
        let facts = read(&slice(&letters, first.start, last.end), Some(lang));
        let covers = |fact: &Fact, word: &Token| fact.start < (word.end - first.start) as i64 && ((word.start - first.start) as i64) < fact.end;
        let sure: Vec<(Fact, Range<usize>)> = facts.into_iter().filter(is_counted).filter_map(|fact| {
            let mut its = part.clone().filter(|k| covers(&fact, &words[*k]));
            let from = its.next()?;
            let to = its.next_back().unwrap_or(from) + 1;
            Some((fact, from..to))
        }).collect();
        let is_known = |k: usize| sure.iter().any(|(_, its)| its.contains(&k));
        let weak: Vec<_> = part.clone().filter(|k| !is_known(*k)).filter_map(|k| Some((weak_number(&words[k], own, lang)?, k..k + 1))).collect();
        sure.into_iter().chain(weak).map(|(number, at)| Beside::new(number, at, words, lang)).collect()
    })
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
