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
    /// It wrote a number that an ear heard, and wrote it in two pieces: "200 and 50 thousand" for 250,000. That is no yes and no other
    /// number.
    InPieces,
}

impl NoVote {
    pub(super) fn name(self) -> &'static str {
        match self {
            NoVote::Empty => "empty",
            NoVote::WrongLetters => "wrong_letters",
            NoVote::Elsewhere => "elsewhere",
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

/// What an engine that wrote `text` heard at the place.
pub(super) fn heard_at(place: &Place, text: &str) -> Result<Heard, NoVote> {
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
            return yes_or_no_in(place, &all, &said, &at, is_other).map(|vote| plain(Some(vote))).ok_or(NoVote::Elsewhere);
        }
    }
    if is_counted(fact) && in_pieces(text, lang).iter().any(|whole| place.facts().any(|(_, reading)| same(whole, reading))) {
        return Err(NoVote::InPieces);
    }
    if near < TOO_DIFFERENT {
        return only_a_number(place, text, &all, lang).map(|vote| plain(Some(vote))).ok_or(NoVote::Elsewhere);
    }
    let mut is_only_a_no = false;
    let vote = if is_words(fact) { words_at(ear, fact, &own, lang)? } else { fact_at(ear, fact, &own, lang)? };
    if let Some(number) = vote.as_ref().filter(|vote| is_counted(vote)) {
        // The ear's own fact comes back when the reader makes none of the same words, and they were compared already.
        let is_read = number.uid != fact.uid;
        let at = |place: i64| place + piece.start as i64;
        let words = span(&all, &Fact { start: at(number.start), end: at(number.end), ..number.clone() });
        let is_alone = !is_read || words.is_some_and(|words| is_alone_there(place, number, text, &all, &words, lang));
        // Only a yes can be taken away by a number beside it: another value is a "no" with or without one.
        let is_yes = place.facts().any(|(_, reading)| same(number, reading));
        if !stands_once(number, (ear, fact), &own, lang) || (is_yes && !is_alone) {
            return Err(NoVote::Elsewhere);
        }
        is_only_a_no = !is_alone;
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
        Some(words) if folded(&words, lang) == folded(fact, lang) => Ok(Some(fact.clone())),
        _ => Err(NoVote::Elsewhere),
    }
}

/// The numbers of `text` that may be one number in two pieces, "200 and 50 thousand", each as the one number.
fn in_pieces(text: &str, lang: &str) -> Vec<Fact> {
    let of_two = |last: Fact| last.pieces.as_ref().map(|two| two.value).map(|value| Fact { value: value.into(), also: Vec::new(), ..last });
    read(text, Some(lang)).into_iter().filter_map(of_two).collect()
}

/// Whether right behind the number stands a word that is surely a thing: one of the shared list, or one that ends as many things do. Another
/// word ("4000 and 5 monthly") says nothing.
fn counts_a_thing(number: &Fact, text: &str, lang: &str) -> bool {
    const NO_THINGS: &[&str] = &["this", "thanks", "plus", "minus", "less", "unless", "always", "perhaps", "sometimes", "does", "yours", "guys", "ہیں", "میں", "نہیں", "ہوں", "کریں", "دیں", "ملیں"];
    let words = tokens(text, lang);
    let Some(word) = words.iter().find(|word| word.start as i64 >= number.end).filter(|word| word.gap.trim().is_empty()) else { return false };
    let is_known = || strings(&number_words()["numbers"][lang]["counted"]["words"]).iter().any(|known| fold(known, lang) == word.word);
    let ends: &[&str] = match lang {
        "en" => &["s"],
        "ar" => &["ات"],
        "ur" => &["یں", "وں"],
        _ => &[],
    };
    let is_many = || word.word.chars().count() > 3 && ends.iter().any(|end| word.word.ends_with(&fold(end, lang)));
    is_known() || is_many() && !NO_THINGS.iter().any(|known| fold(known, lang) == word.word)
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

/// Whether no other number stands right beside this one in the answer, or an ear's line has that one there too. "5000 and 900", "1 year, 6
/// months", "2 hours and a half": nobody knows whether it is the same number, whatever joins the two. `at`: the words of `vote` among `all`.
fn is_alone_there(place: &Place, vote: &Fact, text: &str, all: &[Token], at: &Range<usize>, lang: &str) -> bool {
    let of_ear = |(ear, fact): (&Ear, &Fact)| {
        let line = tokens(&ear.text, lang);
        let own = span(&line, fact)?;
        Some(numbers_beside(&ear.text, &line, &own, fact, lang))
    };
    let ears: Vec<[Vec<Fact>; 2]> = place.facts().filter_map(of_ear).collect();
    let there = numbers_beside(text, all, at, vote, lang);
    there.iter().enumerate().all(|(side, there)| there.iter().all(|one| ears.iter().any(|ear| ear[side].iter().any(|own| same(own, one)))))
}

/// The numbers within two words before `at`, and behind it. Beyond a full stop only one of the same sort counts: "1 year. And 6 months." may be
/// one number, "15 percent. And 40 boxes." is two.
fn numbers_beside(text: &str, words: &[Token], at: &Range<usize>, own: &Fact, lang: &str) -> [Vec<Fact>; 2] {
    // So many words are read together, because a number may have some of its own.
    const TOGETHER: usize = 6;
    let chars: Vec<char> = text.chars().collect();
    let sort = |fact: &Fact| if fact.kind == "amount" { "number".to_owned() } else { fact.kind.clone() };
    let is_stop = |k: usize| words.get(k).is_some_and(|word| word.gap.contains(['.', '?', '!', '؟', '۔']));
    let side = |near: &mut dyn Iterator<Item = usize>, part: Range<usize>, gap: usize| {
        let (Some(first), Some(last)) = (words.get(part.start), part.end.checked_sub(1).and_then(|k| words.get(k))) else { return Vec::new() };
        // Without the number beside them: with it the reader says nothing about "1 year and a half".
        let facts = read(&slice(&chars, first.start, last.end), Some(lang));
        let covers = |fact: &&Fact, word: &Token| fact.start < (word.end - first.start) as i64 && ((word.start - first.start) as i64) < fact.end;
        let (mut found, mut is_over, mut seen) = (Vec::new(), false, 0);
        for k in near {
            is_over |= is_stop(k + gap);
            let word = &words[k];
            // "And a half"
            if word.word == "a" {
                continue;
            }
            let known = facts.iter().find(|fact| covers(fact, word)).cloned();
            found.extend(known.or_else(|| weak_number(word, own, lang)).filter(|fact| matches!(sort(fact).as_str(), "number" | "percent" | "duration") && (!is_over || sort(fact) == sort(own))));
            seen += 1;
            if seen == 2 {
                break;
            }
        }
        found
    };
    let (from, to) = (at.start.saturating_sub(TOGETHER), (at.end + TOGETHER).min(words.len()));
    [side(&mut (from..at.start).rev(), from..at.start, 1), side(&mut (at.end..to), at.end..to, 0)]
}

/// A word that is a number only beside another one, so that the reader leaves it out: "nine" in some languages, a half, and "a year" in a
/// language that says no "a".
fn weak_number(word: &Token, own: &Fact, lang: &str) -> Option<Fact> {
    let read_with = |text: String| read(&text, Some(lang)).into_iter().next();
    let nine = || read_with(format!("{} %", word.text)).and_then(|fact| fact.value.num());
    let half = || strings(&number_words()["numbers"][lang]["half"]).iter().any(|half| fold(half, lang) == word.word).then_some(0.5);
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
