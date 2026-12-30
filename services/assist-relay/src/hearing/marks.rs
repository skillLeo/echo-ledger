//! Where the ears do not agree on a word, the word gets a mark (rule M1), in a live call. Behind `[ears] word_marks`, which is off.
//!
//! The rule is one function of the shared crate, `madad_core::word_marks`: it gets a finished line as three ears wrote it and gives places.
//! Here is what only the relay knows: whose answer is ear 2 and whose ear 3, what today's rules have marked already, and how a mark is said
//! to the app.
//!
//! - **No word changes, in no message.** A mark goes out as news about one fact ([`FactNews`]), which the keeper of today's apps takes: a new
//!   fact of the kind `word` that is `unsure`, with what each ear wrote there. Nobody listens again because of a mark, and nothing but a
//!   person makes it clear.
//! - **Today's rules come first, and they keep all they have.** A number, a day, a name and a "not" are theirs alone: the vote never
//!   touches a fact of the line, in whatever state it is, so every check that today's rules make and every answer they get is what it is
//!   with the switch off. And the ears vote once, when no engine hears the line any more: what a later ear brings finds no mark in its way.
//! - **An answer is never later than today.** What an engine heard goes to the app as it always did. The vote runs behind the last answer,
//!   on a thread of its own, never on the task that passes sound and lines; a line that is too long for that gets today's marks only, and
//!   so does one whose engines are not through while today's keeper still takes a mark.
//! - Only AssemblyAI (ear 2) and OpenAI (ear 3) vote: the weights of the rule were learnt with these two. Any other engine is left out like
//!   an ear that gave no answer, and its marks of today stay as they are.
//! - An answer in the wrong letters, or with very many more words than the line, is handed to the rule as an ear that is missing
//!   ([`stays_out`]): the others vote.
//!
//! Nothing here writes a word, a name or a number into a log.

use std::collections::{HashMap, HashSet};
use std::pin::Pin;
use std::sync::Arc;
use std::time::Duration;

use madad_core::difflib::{Opcode, SequenceMatcher};
use madad_core::key_facts::wrong_script;
use madad_core::word_marks::{self, Changed, Ear, Lang, Mark, Word};
use madad_engines::Heard;
use madad_record::input::{By, FactNews, HeardWord, Settled};
use madad_record::record::{self, Fact, Place, Reading, State, TranslationState};
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::{Semaphore, mpsc};

use super::compare::family;
use super::lines::{Answer, MAX_ID_BYTES};

/// So many words in one ear at most. The vote lines the ears up word against word, so its time grows with the square of this: 26 to 36 ms
/// for 1,000 words were measured, which is 3 ms here. A line of a call is at most 18 seconds long and has about 60.
pub const MOST_WORDS: usize = 300;
/// A vote that takes longer than this is given up: the line keeps today's marks.
const LONGEST_VOTE: Duration = Duration::from_millis(500);
/// Votes at the same time, for all calls of this relay: they take a core each, and the calls need the others.
static VOTING: Semaphore = Semaphore::const_new(2);
/// The keeper of today's apps takes a new mark until so long after the end of its line.
const KEEPER_TAKES_MS: u64 = 5_950;
/// What the app writes for a reading nobody has words for.
const NO_WORDS: &str = "…";
/// A line has no more facts than this in the app (`madad_record`), so no more marks are kept for one.
const MOST_MARKS: usize = 32;
/// So many words that our user had heard again are known in one record. When there are more, every mark is a word in doubt.
const MOST_TAPPED: usize = 256;
/// So many lines with a word in doubt are kept, and so many bytes of them ([`Doubted`]).
const MOST_DOUBTED: usize = 256;
const MOST_DOUBTED_BYTES: usize = 64 * 1024;

/// relay.toml, `[ears] word_marks`.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum WordMarks {
    /// Nothing of this file runs.
    #[default]
    Off,
    /// The ears vote on the lines that they hear today.
    AsToday,
    /// The third ear also hears every line of the other side in which ears 1 and 2 differ.
    EveryLine,
}

/// The rule. A test puts another one in its place.
#[derive(Clone, Copy)]
pub struct Rule {
    pub marks: fn(&word_marks::Line<'_>) -> Vec<Mark>,
    pub needs_ear3: fn(Lang, &[Word<'_>], &[Word<'_>]) -> bool,
}

impl Default for Rule {
    fn default() -> Self {
        Rule { marks: word_marks::marks, needs_ear3: word_marks::needs_ear3 }
    }
}

impl std::fmt::Debug for Rule {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("Rule")
    }
}

/// One answer of an engine for a line, as today's rules compared it ([`super::compare`]).
#[allow(missing_debug_implementations, reason = "words are never printed")]
pub struct Answered {
    pub engine: &'static str,
    /// How long the line had waited for it.
    pub after_ms: u64,
    /// Its words of the line, without those of the lines beside it; their times are those of the recording.
    pub text: String,
    pub words: Vec<HeardWord>,
    /// The line by today's rules: the words that are shown, and each fact with its state.
    pub line: Settled,
}

/// Whose engines are the second and the third ear of the rule, as [`family`] names them.
pub const EAR2: &str = "assemblyai";
pub const EAR3: &str = "openai";

/// The place of the vote for an engine: ear 2 or ear 3. `None`: it does not vote.
fn ear_of(engine: &str) -> Option<Ear> {
    match family(Some(engine)).as_str() {
        EAR2 => Some(Ear::Two),
        EAR3 => Some(Ear::Three),
        _ => None,
    }
}

/// So many words more than twice the line's own may an ear write. One with more did not hear this line alone, or went on by itself.
const FAR_MORE: usize = 20;

/// The language as the reader of the letters names it.
fn tag(lang: Lang) -> &'static str {
    match lang {
        Lang::En => "en",
        Lang::Ur => "ur",
        Lang::Ar => "ar",
    }
}

/// Whether an answer is handed to the rule as an ear that is missing. In the wrong letters (Urdu talk in Hindi ones): the rule lays
/// such words behind those of another ear and never against them, so with it as the second ear the line got no mark whatever the third
/// one heard, and the third one was not asked. With very many more words than the line: beside such an ear the rule's table grows to
/// where it stops early and gives no mark at all. With the limit of a line it never does: (300 + 300 + 1) × (300 + 1) cells are fewer
/// than its 250,000.
fn stays_out(lang: Lang, ear1: usize, text: &str, words: &[Own]) -> bool {
    const _: () = assert!((MOST_WORDS + MOST_WORDS + 1) * (MOST_WORDS + 1) < 250_000, "the rule would stop early");
    let written = || words.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" ");
    words.len() > MOST_WORDS || words.len() > 2 * ear1 + FAR_MORE || wrong_script(text, tag(lang)) || wrong_script(&written(), tag(lang))
}

/// A word of an ear, kept.
#[derive(Clone)]
struct Own {
    text: String,
    start_ms: Option<i64>,
    end_ms: Option<i64>,
    sure: Option<f64>,
}

impl Own {
    fn plain(text: &str) -> Self {
        Own { text: text.to_owned(), start_ms: None, end_ms: None, sure: None }
    }
}

fn lent(words: &[Own]) -> Vec<Word<'_>> {
    words.iter().map(|word| Word { text: &word.text, start_ms: word.start_ms, end_ms: word.end_ms, sure: word.sure }).collect()
}

fn ms(ms: Option<u64>) -> Option<i64> {
    ms.and_then(|ms| i64::try_from(ms).ok())
}

/// Where each word of a text begins and ends, in bytes: what stands between two blanks.
fn spans(text: &str) -> Vec<(usize, usize)> {
    let mut found = Vec::new();
    let mut from = None;
    for (at, c) in text.char_indices() {
        match (c.is_whitespace(), from) {
            (true, Some(start)) => {
                found.push((start, at));
                from = None;
            }
            (false, None) => from = Some(at),
            _ => {}
        }
    }
    found.extend(from.map(|start| (start, text.len())));
    found
}

/// The words of ear 1's line, each with the time and the sureness of its pieces: as sure as its least sure one. When fewer than 70 of 100
/// words find a piece, no word has a time or a sureness.
fn of_ear1(heard: &str, pieces: &[HeardWord]) -> Vec<Own> {
    let spans = spans(heard);
    let mut words: Vec<Own> = spans.iter().map(|(from, to)| Own::plain(&heard[*from..*to])).collect();
    let mut found = vec![false; words.len()];
    let (mut at, mut k, mut fits) = (0, 0, true);
    for piece in pieces {
        let text = piece.text.trim();
        if text.is_empty() {
            continue;
        }
        let Some(start) = heard[at..].find(text).map(|found| at + found) else {
            fits = false;
            break;
        };
        at = start + text.len();
        while spans.get(k).is_some_and(|(_, to)| *to <= start) {
            k += 1;
        }
        let Some(word) = words.get_mut(k) else {
            fits = false;
            break;
        };
        let (from, to) = (ms(piece.start_ms), ms(piece.end_ms));
        word.start_ms = word.start_ms.map_or(from, |known| Some(from.map_or(known, |from| known.min(from))));
        word.end_ms = word.end_ms.map_or(to, |known| Some(to.map_or(known, |to| known.max(to))));
        let sure = piece.conf.filter(|conf| conf.is_finite());
        word.sure = word.sure.map_or(sure, |known| Some(sure.map_or(known, |sure| known.min(sure))));
        found[k] = true;
    }
    let with_a_piece = found.iter().filter(|found| **found).count();
    if !fits || with_a_piece * 100 < words.len() * 70 {
        return spans.iter().map(|(from, to)| Own::plain(&heard[*from..*to])).collect();
    }
    words
}

/// The words of a second engine. A list with fewer than 70 of 100 of the words of its text is no list: then the text, cut at its blanks,
/// without times.
fn of_engine(text: &str, listed: &[HeardWord]) -> Vec<Own> {
    let of_text: Vec<&str> = text.split_whitespace().collect();
    let part = |word: &HeardWord, text: &str| Own {
        text: text.to_owned(),
        start_ms: ms(word.start_ms),
        end_ms: ms(word.end_ms),
        sure: word.conf.filter(|conf| conf.is_finite()),
    };
    let words: Vec<Own> = listed.iter().flat_map(|word| word.text.split_whitespace().map(move |text| part(word, text))).collect();
    if words.len() * 100 < of_text.len() * 70 {
        return of_text.into_iter().map(Own::plain).collect();
    }
    words
}

/// A sign at the end of a word that is no part of it, seen or unseen. Whatever else stands there stays with the word.
fn is_sign(c: char) -> bool {
    matches!(
        c,
        '.' | ',' | ';' | ':' | '!' | '?' | '"' | '\'' | '(' | ')' | '[' | ']' | '-' | '…' | '،' | '؛' | '؟' | '۔' | '“' | '”' | '‘' | '’' | '«' | '»'
            | '—' | '–' | '¿' | '¡' | '।' | '\u{61c}' | '\u{200b}' | '\u{200e}' | '\u{200f}' | '\u{202a}'..='\u{202e}' | '\u{2060}' | '\u{2066}'..='\u{2069}' | '\u{feff}'
    )
}

/// Whether two readings are the same words, whatever signs and capitals they have.
fn is_same(a: &str, b: &str) -> bool {
    bare(a).to_lowercase() == bare(b).to_lowercase()
}

/// Words without the signs at their ends, for showing them and for knowing two readings as one.
fn bare(words: &str) -> &str {
    let inner = words.trim_matches(|c: char| is_sign(c) || c.is_whitespace());
    if inner.is_empty() { words.trim() } else { inner }
}

pub(super) fn units(text: &str) -> usize {
    text.encode_utf16().count()
}

/// A text, cut into its words, with the place of each in UTF-16 units: the places of a fact are counted in these.
struct Text<'a> {
    text: &'a str,
    spans: Vec<(usize, usize)>,
    places: Vec<Place>,
}

impl<'a> Text<'a> {
    fn of(text: &'a str) -> Self {
        let spans = spans(text);
        let mut places = Vec::with_capacity(spans.len());
        let (mut byte, mut unit) = (0, 0);
        for (from, to) in &spans {
            unit += units(&text[byte..*from]);
            let first = unit;
            unit += units(&text[*from..*to]);
            byte = *to;
            places.push([first, unit]);
        }
        Text { text, spans, places }
    }

    fn words(&self) -> Vec<&'a str> {
        self.spans.iter().map(|(from, to)| &self.text[*from..*to]).collect()
    }

    /// The words that a place touches, `from..to`.
    fn words_at(&self, at: Place) -> Option<(usize, usize)> {
        let first = self.places.iter().position(|word| overlap(*word, at))?;
        let last = self.places.iter().rposition(|word| overlap(*word, at))?;
        Some((first, last + 1))
    }

    /// The words `from..to` as they stand there, and their place: whole words, without the signs at the two ends.
    fn at(&self, (from, to): (usize, usize)) -> Option<(&'a str, Place)> {
        let (start, end) = (self.spans.get(from)?.0, self.spans.get(to.checked_sub(1)?)?.1);
        let words = self.text.get(start..end)?;
        let inner = words.trim_matches(is_sign);
        if inner.is_empty() {
            return Some((words, [self.places[from][0], self.places[to - 1][1]]));
        }
        let first = self.places[from][0] + units(&words[..words.len() - words.trim_start_matches(is_sign).len()]);
        Some((inner, [first, first + units(inner)]))
    }
}

pub(super) fn overlap(a: Place, b: Place) -> bool {
    a[0] < b[1] && b[0] < a[1]
}

/// The words `from..to` of the screen as ear 1 has them (`to_ear1`), or ear 1's words as the screen has them: the same words where
/// both have the same, and all of a stretch in which they differ. Words that only one of them has stand for the word before them.
fn across(opcodes: &[Opcode], (from, to): (usize, usize), to_ear1: bool) -> Option<(usize, usize)> {
    let sides = |(_, i1, i2, j1, j2): &Opcode| if to_ear1 { ((*j1, *j2), (*i1, *i2)) } else { ((*i1, *i2), (*j1, *j2)) };
    let most = opcodes.iter().map(|opcode| sides(opcode).1.1).max().unwrap_or(0);
    let mut found: Option<(usize, usize)> = None;
    for opcode in opcodes {
        let ((a1, a2), (b1, b2)) = sides(opcode);
        if a1 >= to || a2 <= from {
            continue;
        }
        let (start, end) = match opcode.0 {
            "equal" => (b1 + (from.max(a1) - a1), b1 + (to.min(a2) - a1)),
            _ if b1 < b2 => (b1, b2),
            _ => (b1.saturating_sub(1), b1.max(1).min(most)),
        };
        found = Some(found.map_or((start, end), |(first, last)| (first.min(start), last.max(end))));
    }
    found.filter(|(start, end)| start < end)
}

/// One line and what was sent for it.
struct Line {
    rule: Rule,
    lang: Lang,
    /// Ear 1's text.
    heard: String,
    ear1: Vec<Own>,
    ear2: Option<Vec<Own>>,
    ear3: Option<Vec<Own>>,
    /// The engines that have voted: each once.
    voted: Vec<&'static str>,
    /// The line as today's rules made it with the first answer: the app shows these words, and a late answer leaves them.
    today: Option<Settled>,
    /// Ear 1's words that are a fact of today, in any state and from any answer, as places in its text. The vote never touches one.
    of_today: Vec<Place>,
    /// The places in ear 1's text of the marks that were sent.
    sent: Vec<Place>,
}

/// What a vote found, as counts. Never a word.
#[derive(Debug, Default, Clone, Copy, PartialEq, Eq)]
struct Count {
    ears: u8,
    marks: u32,
    /// Sent after the time in which today's keeper takes a new mark.
    late: u32,
    /// At no word of ear 1: not sent.
    no_place: u32,
}

impl Line {
    fn new(rule: Rule, lang: Lang, heard: &str, words: &[HeardWord]) -> Option<Self> {
        let ear1 = of_ear1(heard, words);
        if ear1.is_empty() || ear1.len() > MOST_WORDS {
            return None;
        }
        Some(Line {
            rule,
            lang,
            heard: heard.to_owned(),
            ear1,
            ear2: None,
            ear3: None,
            voted: Vec::new(),
            today: None,
            of_today: Vec::new(),
            sent: Vec::new(),
        })
    }

    /// Takes one answer in. True when there is something new to vote on.
    fn takes(&mut self, answered: Answered) -> bool {
        // Every fact that today's rules know with this answer stays out of the vote, whoever heard it and in whatever state it is: red,
        // held for a check, clear or not checked. A number, a day, a name and a "not" are today's alone.
        self.of_today.extend(answered.line.facts.iter().filter_map(|fact| fact.in_heard));
        self.of_today.truncate(8 * MOST_MARKS);
        let Answered { engine, text, words, line, .. } = answered;
        if self.today.is_none() {
            self.today = Some(line);
        }
        let Some(ear) = ear_of(engine).filter(|_| !self.voted.contains(&engine)) else {
            return false;
        };
        let words = of_engine(&text, &words);
        if stays_out(self.lang, self.ear1.len(), &text, &words) {
            // As if it had said nothing: the other ears vote, and what today's rules made of this answer stays.
            return false;
        }
        match ear {
            Ear::Two if self.ear2.is_none() => self.ear2 = Some(words),
            Ear::Three if self.ear3.is_none() => self.ear3 = Some(words),
            _ => return false,
        }
        self.voted.push(engine);
        true
    }

    /// The vote on what is there, and the news of every mark that is new.
    fn votes(&mut self, after_ms: u64) -> (Vec<Answer>, Count) {
        let mut count = Count { ears: 1 + u8::from(self.ear2.is_some()) + u8::from(self.ear3.is_some()), ..Count::default() };
        let Some(today) = self.today.clone() else {
            return (Vec::new(), count);
        };
        let (own, screen) = (Text::of(&self.heard), Text::of(&today.shown.text));
        if screen.spans.len() > MOST_WORDS {
            return (Vec::new(), count);
        }
        let opcodes = SequenceMatcher::new(&own.words(), &screen.words()).get_opcodes();
        let other = |(_, i1, i2, j1, j2): &Opcode| Changed {
            from: *i1,
            to: *i2,
            words: if j1 < j2 { &screen.text[screen.spans[*j1].0..screen.spans[*j2 - 1].1] } else { "" },
        };
        let changed: Vec<Changed<'_>> = opcodes.iter().filter(|opcode| opcode.0 != "equal").map(other).collect();
        // Today's facts and the marks that were sent, as words of the line on the screen.
        let on_screen = |at: &Place| across(&opcodes, own.words_at(*at)?, false);
        let mut taken: Vec<(usize, usize)> = self.of_today.iter().filter_map(on_screen).collect();
        taken.extend(today.facts.iter().filter_map(|fact| screen.words_at(fact.in_shown)));
        let mut marked = taken.clone();
        marked.extend(self.sent.iter().filter_map(on_screen));
        marked.sort_unstable();
        marked.dedup();

        let (ear1, ear2, ear3) = (lent(&self.ear1), self.ear2.as_deref().map(lent), self.ear3.as_deref().map(lent));
        let vote = word_marks::Line { lang: self.lang, ear1: Some(&ear1), ear2: ear2.as_deref(), ear3: ear3.as_deref(), changed: &changed, marked: &marked };
        let marks = (self.rule.marks)(&vote);

        let mut news = Vec::new();
        let mut sent: Vec<Place> = Vec::new();
        for mark in &marks {
            let (from, to) = mark.on;
            // The words of ear 1 under the mark, and all that the screen shows for them.
            let under = (from < to && to <= screen.spans.len()).then(|| across(&opcodes, (from, to), true)).flatten();
            let Some((in_heard, (stands, in_shown))) = under.and_then(|under| Some((own.at(under)?.1, screen.at(across(&opcodes, under, false)?)?))) else {
                count.no_place += 1;
                continue;
            };
            let touches = |(from, to): &(usize, usize)| screen.places.get(*from..*to).is_some_and(|words| words.iter().any(|word| overlap(*word, in_shown)));
            if taken.iter().any(touches) || today.facts.iter().any(|fact| overlap(fact.in_shown, in_shown)) {
                // A fact of today stands there. It stays as it is, and so does every check that today's rules make of it.
                continue;
            }
            if self.sent.iter().chain(&sent).any(|known| overlap(*known, in_heard)) || self.sent.len() + sent.len() >= MOST_MARKS {
                continue;
            }
            // The mark of a word, where today's rules have nothing.
            let readings = readings(mark, &vote);
            let sound = self.ear1.get(under.map_or(0, |under| under.0)).and_then(|word| word.start_ms).zip(self.ear1.get(under.map_or(0, |under| under.1.saturating_sub(1))).and_then(|word| word.end_ms));
            news.extend(said(screen.text, word(stands, (in_heard, in_shown), &readings, sound)));
            sent.push(in_heard);
            count.marks += 1;
        }
        if after_ms > KEEPER_TAKES_MS {
            count.late = count.marks;
        }
        self.sent.extend(sent);
        (news, count)
    }
}

/// What some ears wrote at a mark.
struct Wrote {
    /// Their own words, without the signs around them. Empty: no word, or words that may not be shown.
    words: String,
    ears: u32,
}

/// What each ear wrote at a mark. An ear that wrote nothing there, and one whose words may not be shown, has no words.
fn readings(mark: &Mark, vote: &word_marks::Line<'_>) -> Vec<Wrote> {
    let ears = |ears: usize| u32::try_from(ears).unwrap_or(1).max(1);
    let mut readings: Vec<Wrote> = Vec::new();
    for reading in &mark.readings {
        let words: Vec<&str> = reading.words(vote).iter().map(|word| word.text.trim()).filter(|word| !word.is_empty()).collect();
        readings.push(Wrote { words: bare(&words.join(" ")).to_owned(), ears: ears(reading.ears.len()) });
    }
    if !mark.hidden.is_empty() {
        readings.push(Wrote { words: String::new(), ears: ears(mark.hidden.len()) });
    }
    readings
}

/// A new fact for the ordinary words at a mark. Its first reading is what stands on the screen.
fn word(stands: &str, (in_heard, in_shown): (Place, Place), readings: &[Wrote], sound: Option<(i64, i64)>) -> Fact {
    let reading = |text: &str, ears: u32| match text.is_empty() {
        true => Reading { kind: None, value: Some(Value::Null), unit: None, text: NO_WORDS.to_owned(), ears },
        false => Reading { kind: None, value: Some(json!(text)), unit: None, text: text.to_owned(), ears },
    };
    let stand = |wrote: &&Wrote| is_same(&wrote.words, stands);
    let own = readings.iter().filter(stand).map(|wrote| wrote.ears).sum::<u32>().max(1);
    let mut all = vec![reading(stands, own)];
    for wrote in readings.iter().filter(|wrote| !stand(wrote)) {
        match all.iter_mut().skip(1).find(|known| if wrote.words.is_empty() { known.text == NO_WORDS } else { is_same(&known.text, &wrote.words) }) {
            Some(known) => known.ears += wrote.ears,
            None => all.push(reading(&wrote.words, wrote.ears)),
        }
    }
    if all.len() < 2 {
        // The ears wrote the same letters and still do not agree, or the other words may not be shown.
        all.push(reading("", 1));
    }
    let sound = sound.and_then(|(first, last)| Some([u64::try_from(first).ok()?, u64::try_from(last).ok()?])).filter(|[first, last]| first < last);
    Fact {
        id: String::new(),
        kind: "word".to_owned(),
        value: Some(json!(stands)),
        unit: None,
        per: None,
        range: None,
        soft: false,
        two_meanings: Vec::new(),
        also: Vec::new(),
        name_id: None,
        state: State::Unsure,
        ears: Some(own),
        tries: None,
        in_heard: Some(in_heard),
        in_shown,
        in_translation: None,
        missing: Vec::new(),
        sound,
        readings: all,
        question: None,
    }
}

/// News about one fact, in the text that its places belong to. The call writes the line beside it.
fn said(made_from: &str, fact: Fact) -> Option<Answer> {
    let news = FactNews { line_id: String::new(), made_from: made_from.to_owned(), fact, words: None, round: 1, by: By::Ears, vote: true };
    Some(Answer { of: "fact", data: serde_json::to_value(news).ok()?, wrote: None })
}

/// The vote of one line: it takes the answers of the engines as they come, and when it is dropped, because no engine hears the line any
/// more, it votes once and gives the news of each mark.
#[derive(Debug)]
pub struct Voter {
    answers: mpsc::UnboundedSender<Answered>,
}

impl Voter {
    /// For a finished line of ear 1. `None`: its language has no table, or it is too long for a vote. Then nothing runs.
    pub fn new(rule: Rule, lang: Option<&str>, heard: &str, words: &[HeardWord]) -> Option<(Self, mpsc::UnboundedReceiver<Answer>)> {
        let lang = Lang::of(lang?)?;
        let mut line = Line::new(rule, lang, heard, words)?;
        let runtime = tokio::runtime::Handle::try_current().ok()?;
        let (answers, mut answered) = mpsc::unbounded_channel::<Answered>();
        let (tell, told) = mpsc::unbounded_channel();
        runtime.spawn(async move {
            // The answers of the engines, as they come. Today's rules have each of them first, and nothing is said here before the last
            // one: what a later ear brings (another number, a new number, a "not") must never find a mark in its way.
            let mut first: Option<(tokio::time::Instant, u64)> = None;
            let mut votes = false;
            while let Some(answer) = answered.recv().await {
                first.get_or_insert((tokio::time::Instant::now(), answer.after_ms));
                votes |= line.takes(answer);
            }
            // No engine hears the line any more ([`Voter`] is gone). One vote, on all that came.
            let Some((since, after_ms)) = first.filter(|_| votes) else { return };
            let after_ms = after_ms.saturating_add(u64::try_from(since.elapsed().as_millis()).unwrap_or(u64::MAX));
            // Its turn and the vote together have this long. A vote that hangs keeps its turn, so never more than two threads hang.
            let vote = async {
                let turn = VOTING.acquire().await.ok()?;
                let vote = tokio::task::spawn_blocking(move || {
                    let _turn = turn;
                    line.votes(after_ms)
                });
                vote.await.ok()
            };
            // A vote that broke or hangs: the line keeps today's marks, and nothing more is said about it.
            let Ok(Some((news, count))) = tokio::time::timeout(LONGEST_VOTE, vote).await else {
                tracing::warn!(target: "assist_relay::telemetry", event = "word_marks_broke");
                return;
            };
            if count.marks > 0 || count.no_place > 0 {
                tracing::info!(target: "assist_relay::telemetry", event = "word_marks", ears = count.ears, marks = count.marks, late = count.late, no_place = count.no_place, after_ms);
            }
            if count.late > 0 {
                // Today's keeper takes no new mark so long after the line: the app would not show it, so nobody is told.
                return;
            }
            for news in news {
                if tell.send(news).is_err() {
                    return;
                }
            }
        });
        Some((Voter { answers }, told))
    }

    pub fn heard(&self, answered: Answered) {
        // When the line is over, nobody takes it.
        let _ = self.answers.send(answered);
    }
}

/// Says, for the first answer of a line, whether one more engine should hear it ([`super::row::Row::hear_and`]).
pub type More = Box<dyn FnOnce(Heard) -> Pin<Box<dyn Future<Output = bool> + Send>> + Send>;

/// For a line of the other side: the third ear hears it too when the second one has answered first and the two differ. `of_line`: the
/// words of an answer that belong to this line.
pub fn asks_ear3(
    rule: Rule,
    lang: Option<&str>,
    heard: &str,
    words: &[HeardWord],
    of_line: impl FnOnce(&Heard) -> (String, Vec<HeardWord>) + Send + 'static,
) -> Option<More> {
    let lang = Lang::of(lang?)?;
    let ear1 = Arc::new(of_ear1(heard, words));
    if ear1.is_empty() || ear1.len() > MOST_WORDS {
        return None;
    }
    Some(Box::new(move |answer: Heard| {
        Box::pin(async move {
            if ear_of(answer.engine) != Some(Ear::Two) {
                // The third ear has answered, or an engine that does not vote: nobody else is asked.
                return false;
            }
            let needs = async {
                let turn = VOTING.acquire().await.ok()?;
                let needs = tokio::task::spawn_blocking(move || {
                    let _turn = turn;
                    let (text, words) = of_line(&answer);
                    let mut ear2 = of_engine(&text, &words);
                    if stays_out(lang, ear1.len(), &text, &ear2) {
                        // The second ear does not vote on this line. The rule says whether the third one is the only other ear then.
                        ear2.clear();
                    }
                    (rule.needs_ear3)(lang, &lent(&ear1), &lent(&ear2))
                });
                needs.await.ok()
            };
            matches!(tokio::time::timeout(LONGEST_VOTE, needs).await, Ok(Some(true)))
        }) as Pin<Box<dyn Future<Output = bool> + Send>>
    }))
}

/// What a line has to remember of its marks ([`super::lines`]): where they stand in ear 1's text. The app says each of them back as a
/// word that the ears doubt, and nobody listens to that again by itself.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Marked {
    words: Vec<Place>,
    /// The ids that the app's keeper gave them.
    ids: Vec<String>,
}

impl Marked {
    /// News of a mark that goes to the app.
    pub(super) fn takes(&mut self, news: &Value) {
        let Ok(FactNews { fact, .. }) = FactNews::deserialize(news) else { return };
        if fact.kind == "word" && self.words.len() < MOST_MARKS {
            self.words.extend(fact.in_heard);
        }
    }

    /// Whether this is such a mark, as the app's keeper named it: a word where a mark was sent. A number, a day, a name or a "not" is
    /// never one, wherever it stands: today's rules check those as they always did.
    pub(super) fn has(&self, fact: &Fact) -> bool {
        fact.kind == "word" && fact.in_heard.is_some_and(|at| self.words.iter().any(|known| overlap(*known, at)))
    }

    /// Whether this fact of the app's own record of the line is such a mark, by the id that the keeper gave it. `brought`: the keeper
    /// says that the ears doubt this very fact now. When that is its first word about the fact ([`is_quiet`]), a word where a mark was
    /// sent is that mark, and from now on its id says so. A word that our user tapped at the same place, when the keeper did not take
    /// the mark, is their own doubt and never one of these: what the ears say of it are later tries.
    pub(super) fn names(&mut self, fact: &Fact, brought: bool) -> bool {
        let is_known = self.ids.contains(&fact.id);
        if brought && !is_known && !fact.id.is_empty() && is_quiet(fact, true) && self.has(fact) && self.ids.len() < 4 * MOST_MARKS {
            self.ids.push(fact.id.clone());
            return true;
        }
        is_known
    }

    pub(super) fn bytes(&self) -> usize {
        self.words.len() * size_of::<Place>() + self.ids.iter().map(|id| size_of::<String>() + id.len()).sum::<usize>()
    }
}

/// The words that our user had heard again ("Listen again") in this record, by the ids that the app's keeper gave them. From the tap on
/// such a word is their own doubt and no quiet hint any more, whatever comes of it. A line and its marks are forgotten after a while
/// ([`super::lines`]), and this is not.
#[derive(Debug, Default)]
pub(super) struct Tapped {
    ids: HashSet<String>,
    /// There were more than are kept, or one with an id that is too long to keep. Nobody can say any more which mark was left alone, so
    /// none was.
    is_full: bool,
}

impl Tapped {
    pub(super) fn takes(&mut self, fact_id: &str) {
        if self.has(fact_id) {
            return;
        }
        if self.ids.len() < MOST_TAPPED && fact_id.len() <= MAX_ID_BYTES {
            self.ids.insert(fact_id.to_owned());
        } else {
            self.is_full = true;
        }
    }

    pub(super) fn has(&self, fact_id: &str) -> bool {
        self.is_full || self.ids.contains(fact_id)
    }
}

/// The words that somebody doubts and that are more than a quiet mark, line by line, as the app has them now. The app's keeper takes no card
/// that quotes a word in doubt. Once a word had a mark, it takes it all the same, also when our user has had that word heard again since. So
/// the relay does not send it. Of a deal only the offer with such a word is left out ([`super::agreed`]).
#[derive(Debug, Default)]
pub(super) struct Doubted {
    lines: HashMap<String, InDoubt>,
    /// Above the limit the oldest lines go. Nobody can say any more what of the recording up to here was in doubt, so all of it is.
    forgotten_ms: u64,
}

/// A line with words in doubt.
#[derive(Debug)]
pub(super) struct InDoubt {
    /// What the screen shows, and its words in doubt.
    pub(super) shown: String,
    pub(super) places: Vec<Place>,
    /// Where it stands in the recording.
    pub(super) start_ms: u64,
    pub(super) end_ms: u64,
}

impl Doubted {
    /// This is how the line stands now.
    pub(super) fn line(&mut self, id: &str, now: InDoubt) {
        if now.places.is_empty() {
            self.lines.remove(id);
            return;
        }
        self.lines.insert(id.to_owned(), now);
        while self.lines.len() > MOST_DOUBTED || self.bytes() > MOST_DOUBTED_BYTES {
            let oldest = self.lines.iter().min_by_key(|(_, line)| line.start_ms).map(|(id, _)| id.clone());
            let Some(gone) = oldest.and_then(|id| self.lines.remove(&id)) else { return };
            self.forgotten_ms = self.forgotten_ms.max(gone.end_ms);
        }
    }

    fn bytes(&self) -> usize {
        self.lines.iter().map(|(id, line)| id.len() + line.shown.len() + size_of_val(line.places.as_slice())).sum()
    }

    /// Whether something of this card stands on such a word: a proof from this call whose quote has it.
    pub(super) fn carries(&self, said: &Value) -> bool {
        if self.lines.is_empty() && self.forgotten_ms == 0 {
            return false;
        }
        match said {
            Value::Array(all) => all.iter().any(|one| self.carries(one)),
            Value::Object(all) => self.is_quoted(said) || all.values().any(|one| self.carries(one)),
            _ => false,
        }
    }

    fn is_quoted(&self, proof: &Value) -> bool {
        let text = |key: &str| proof.get(key).and_then(Value::as_str);
        let (Some("this_call"), Some(id), Some(quote)) = (text("kind"), text("line_id"), text("quote")) else { return false };
        let Some(InDoubt { shown, places, .. }) = self.lines.get(id) else {
            return proof.get("start_ms").and_then(Value::as_u64).unwrap_or(0) < self.forgotten_ms;
        };
        // A quote that is not in the line any more: the keeper refuses that by itself.
        let from = shown.find(quote).map(|at| units(&shown[..at]));
        from.is_some_and(|from| places.iter().any(|place| overlap(*place, [from, from + units(quote)])))
    }
}

/// Whether this word is as the keeper leaves a mark that nobody touches: in doubt, and the vote was the only try. `brought`: the keeper says
/// that the ears doubt this very fact now. Its first word about a mark is that it is being checked, and the next one that it is in doubt.
pub(super) fn is_quiet(fact: &Fact, brought: bool) -> bool {
    let is_in_doubt = fact.state == State::Unsure || (brought && fact.state == State::Checking);
    fact.kind == "word" && is_in_doubt && fact.tries.unwrap_or(1) <= 1
}

/// Whether a word that this relay has not marked looks like a mark all the same: nobody has touched it, and it has what two ears wrote
/// there, the word of the line first ([`word`]).
pub(super) fn looks_like_a_mark(fact: &Fact) -> bool {
    is_quiet(fact, false) && !fact.id.is_empty() && fact.readings.len() >= 2 && fact.readings[0].value == fact.value
}

/// Whether this word has a mark of a relay that was in the call before this one, or of this one, which has forgotten the line since. The
/// keeper says so in the line: while such a mark is there, the finished translation is unsure as a whole because of this very fact. It says
/// that of another word only when its text was changed, and then it is not what the first ear wrote. While one of these signs is missing, the
/// word is one that somebody doubts.
pub(super) fn is_from_before(line: &record::Line, fact: &Fact) -> bool {
    looks_like_a_mark(fact)
        && line.translation.as_ref().is_some_and(|now| {
            let is_its_own = |doubt: &record::TranslationDoubt| doubt.at == [0, units(&now.text)] && doubt.fact_id.as_deref() == Some(fact.id.as_str());
            now.state == TranslationState::Settled && !now.text.is_empty() && now.doubt.iter().any(is_its_own)
        })
}

#[cfg(test)]
mod tests {
    use madad_core::word_marks::Reading as Read;

    use super::*;

    /// A stand-in for the rule: a mark on each word that another ear wrote in another way at the same place of its line.
    fn differ(line: &word_marks::Line<'_>) -> Vec<Mark> {
        let ear1 = line.ear(Ear::One);
        let mut marks: Vec<Mark> = Vec::new();
        for ear in [Ear::Two, Ear::Three] {
            let other = line.ear(ear);
            for k in 0..ear1.len().min(other.len()) {
                let is_free = !line.marked.iter().any(|(from, to)| *from <= k && k < *to) && !marks.iter().any(|mark| mark.on.0 == k);
                if ear1[k].text != other[k].text && is_free {
                    let readings = vec![Read { ears: vec![Ear::One], from: k, to: k + 1 }, Read { ears: vec![ear], from: k, to: k + 1 }];
                    marks.push(Mark { on: (k, k + 1), columns: (k, k + 1), readings, hidden: Vec::new(), hard: Vec::new(), chance: None });
                }
            }
        }
        marks
    }

    const RULE: Rule = Rule { marks: differ, needs_ear3: |_, _, _| true };
    const EAR1: &str = "the green door of the long hall stays closed";

    fn answered(engine: &'static str, text: &str) -> Answered {
        answered_for(EAR1, engine, text)
    }

    fn answered_for(ear1: &str, engine: &'static str, text: &str) -> Answered {
        let line = json!({"line_id": "them-1", "made_from": ear1, "shown": {"text": ear1, "from": "ear1"}, "ears": 2, "facts": []});
        Answered { engine, after_ms: 400, text: text.to_owned(), words: Vec::new(), line: serde_json::from_value(line).expect("a settled line") }
    }

    /// The words on the screen under each mark of some news.
    fn on(news: &[Answer]) -> Vec<String> {
        let place = |answer: &Answer| {
            let at = &answer.data["fact"]["in_shown"];
            let units: Vec<u16> = EAR1.encode_utf16().collect();
            String::from_utf16(&units[at[0].as_u64().expect("from") as usize..at[1].as_u64().expect("to") as usize]).expect("whole letters")
        };
        news.iter().inspect(|answer| assert_eq!(answer.of, "fact")).map(place).collect()
    }

    /// The tests that vote for real, one after the other: there are two turns for all of them together, and a rule that hangs keeps
    /// its turn for a while after its test.
    static ALONE: tokio::sync::Mutex<()> = tokio::sync::Mutex::const_new(());

    async fn free_turns() -> tokio::sync::MutexGuard<'static, ()> {
        let alone = ALONE.lock().await;
        while VOTING.available_permits() < 2 {
            tokio::time::sleep(Duration::from_millis(50)).await;
        }
        alone
    }

    fn words(n: usize) -> String {
        (0..n).map(|k| format!("w{k}")).collect::<Vec<_>>().join(" ")
    }

    /// The lead's point 5: a line too long to measure as safe gets today's marks only. The limit is 300 words, of ear 1 and of every other ear.
    #[tokio::test]
    async fn a_line_of_more_than_300_words_has_no_vote() {
        assert_eq!(MOST_WORDS, 300);
        assert!(Line::new(RULE, Lang::En, &words(300), &[]).is_some());
        assert!(Line::new(RULE, Lang::En, &words(301), &[]).is_none());
        assert!(Voter::new(RULE, Some("en"), &words(300), &[]).is_some());
        assert!(Voter::new(RULE, Some("en"), &words(301), &[]).is_none());
        assert!(Voter::new(RULE, Some("en"), "", &[]).is_none());

        let mut line = Line::new(RULE, Lang::En, EAR1, &[]).expect("a line");
        assert!(!line.takes(answered("assemblyai-sync", &words(301))), "an ear that wrote more does not vote");
        assert!(line.ear2.is_none());
        assert_eq!(line.votes(400), (Vec::new(), Count { ears: 1, ..Count::default() }));
    }

    /// Too late, twice, in the wrong order: an engine votes once, a mark is sent once, and the ear that comes later only adds.
    #[test]
    fn an_engine_votes_once_and_a_mark_is_sent_once() {
        let mut line = Line::new(RULE, Lang::En, EAR1, &[]).expect("a line");
        assert_eq!(line.votes(100).0.len(), 0, "nobody has answered");
        assert!(line.takes(answered("gpt-transcribe", "the grey door of the long hall stays closed")));
        let (news, count) = line.votes(300);
        assert_eq!((on(&news), count), (vec!["green".to_owned()], Count { ears: 2, marks: 1, late: 0, no_place: 0 }));

        assert!(!line.takes(answered("gpt-transcribe", "the green door of the wide hall stays closed")), "the same engine once more");
        assert_eq!(line.votes(350), (Vec::new(), Count { ears: 2, ..Count::default() }));

        assert!(line.takes(answered("assemblyai-sync", "the grey floor of the long wall stays closed")));
        let (news, count) = line.votes(1_300);
        assert_eq!((on(&news), count), (vec!["door".to_owned(), "hall".to_owned()], Count { ears: 3, marks: 2, late: 0, no_place: 0 }));
        assert_eq!(line.votes(1_400), (Vec::new(), Count { ears: 3, ..Count::default() }));
    }

    /// An engine that is neither the second nor the third ear of the rule is left out like one that gave no answer.
    #[test]
    fn an_engine_that_is_no_ear_of_the_rule_does_not_vote() {
        let mut line = Line::new(RULE, Lang::En, EAR1, &[]).expect("a line");
        for engine in ["scribe-v3", "mai-2.5", "sada", "groq-whisper"] {
            assert!(!line.takes(answered(engine, "the grey door of the long hall stays closed")), "{engine}");
        }
        assert_eq!(line.votes(400), (Vec::new(), Count { ears: 1, ..Count::default() }));
    }

    /// The lead's point F. Today's keeper takes a new mark until 5.95 s after the end of its line. What is sent later is counted apart.
    #[test]
    fn a_mark_that_comes_after_the_keepers_time_is_counted_as_late() {
        for (after_ms, late) in [(5_950, 0), (5_951, 1)] {
            let mut line = Line::new(RULE, Lang::En, EAR1, &[]).expect("a line");
            assert!(line.takes(answered("assemblyai-sync", "the grey door of the long hall stays closed")));
            assert_eq!(line.votes(after_ms).1, Count { ears: 2, marks: 1, late, no_place: 0 });
        }
    }

    fn heard_by(engine: &'static str, text: &str) -> Heard {
        Heard { engine, model: "a-model", text: text.to_owned(), words: Vec::new(), confidence: None, ms: 400, billed_ms: 0, cost_micro_usd: 0, terms_dropped: 0 }
    }

    fn hangs(_: &word_marks::Line<'_>) -> Vec<Mark> {
        std::thread::sleep(Duration::from_millis(1_500));
        Vec::new()
    }

    fn breaks(_: &word_marks::Line<'_>) -> Vec<Mark> {
        panic!("the stand-in for a rule that breaks")
    }

    /// The lead's point 5: the vote never runs on the task that passes sound or lines, and it has half a second. A rule that hangs or
    /// breaks says nothing about its line, and nobody waits for it: the news of the line ends long before the rule comes back.
    #[tokio::test]
    async fn a_vote_that_hangs_or_breaks_says_nothing_and_nobody_waits_for_it() {
        let _alone = ALONE.lock().await;
        for marks in [hangs as fn(&word_marks::Line<'_>) -> Vec<Mark>, breaks] {
            let (voter, mut news) = Voter::new(Rule { marks, needs_ear3: |_, _, _| true }, Some("en"), EAR1, &[]).expect("a voter");
            voter.heard(answered("assemblyai-sync", "the grey door of the long hall stays closed"));
            voter.heard(answered("gpt-transcribe", "the green door of the long hall stays open"));
            // No engine hears the line any more: now the ears vote.
            let from = std::time::Instant::now();
            drop(voter);
            assert!(news.recv().await.is_none());
            assert!(from.elapsed() < Duration::from_millis(1_200), "{:?}", from.elapsed());
        }
    }

    /// The ears vote once for a line, when no engine hears it any more. While one still may answer, nothing is said: what a later ear
    /// brings to today's rules (another number, a new number, a "not") must never find a mark in its way. Then one vote on all that came.
    #[tokio::test]
    async fn the_ears_vote_once_when_no_engine_hears_the_line_any_more() {
        let _alone = free_turns().await;
        let (voter, mut news) = Voter::new(RULE, Some("en"), EAR1, &[]).expect("a voter");
        voter.heard(answered("assemblyai-sync", "the grey door of the long hall stays closed"));
        let early = tokio::time::timeout(Duration::from_millis(300), news.recv()).await;
        assert!(early.is_err(), "a mark while an engine may still answer");
        voter.heard(answered("gpt-transcribe", "the green door of the long hall stays open"));
        assert!(tokio::time::timeout(Duration::from_millis(300), news.recv()).await.is_err());
        drop(voter);
        let mut all = Vec::new();
        while let Some(answer) = news.recv().await {
            all.push(answer);
        }
        assert_eq!(on(&all), ["green", "closed"]);

        // An answer that was a long time on its way: today's keeper takes no new mark so late, so nobody is told.
        let (voter, mut news) = Voter::new(RULE, Some("en"), EAR1, &[]).expect("a voter");
        voter.heard(Answered { after_ms: KEEPER_TAKES_MS + 1, ..answered("assemblyai-sync", "the grey door of the long hall stays closed") });
        drop(voter);
        assert!(news.recv().await.is_none());
        // And a line that nobody answered has no vote.
        let (voter, mut news) = Voter::new(RULE, Some("en"), EAR1, &[]).expect("a voter");
        drop(voter);
        assert!(news.recv().await.is_none());
    }

    /// The vote never touches a fact of today, in whatever state it is: clear, held for a check, not checked or red, and from whichever
    /// answer today's rules know it. A number, a day, a name and a "not" are today's alone. The word beside it still gets its mark.
    #[test]
    fn a_fact_of_today_is_never_marked_by_the_vote_in_any_state() {
        let other = "the grey door of the long hall stays open";
        let fact = |state: &str| json!({"id": "them-1/f1", "kind": "word", "value": "closed", "state": state, "ears": 2, "in_heard": [38, 44], "in_shown": [38, 44], "readings": [{"value": "closed", "text": "closed", "ears": 2}]});
        let with = |facts: Value, engine: &'static str| {
            let line = json!({"line_id": "them-1", "made_from": EAR1, "shown": {"text": EAR1, "from": "ear1"}, "ears": 2, "facts": facts});
            Answered { line: serde_json::from_value(line).expect("a settled line"), ..answered(engine, other) }
        };
        for state in ["clear", "held", "not_checked", "checking", "ask", "unsure"] {
            let mut line = Line::new(RULE, Lang::En, EAR1, &[]).expect("a line");
            assert!(line.takes(with(json!([fact(state)]), "assemblyai-sync")));
            assert_eq!(on(&line.votes(400).0), ["green"], "{state}");
            // Today's rules know the fact only with the later answer.
            let mut line = Line::new(RULE, Lang::En, EAR1, &[]).expect("a line");
            assert!(line.takes(answered("assemblyai-sync", EAR1)));
            assert!(line.takes(with(json!([fact(state)]), "gpt-transcribe")));
            assert_eq!(on(&line.votes(900).0), ["green"], "{state}, from the later answer");
        }
        // Without a fact there, the word is marked.
        let mut line = Line::new(RULE, Lang::En, EAR1, &[]).expect("a line");
        assert!(line.takes(with(json!([]), "assemblyai-sync")));
        assert_eq!(on(&line.votes(400).0), ["green", "closed"]);
    }

    /// The question whether the third ear should hear a line too: yes when the second ear has answered and the rule wants it. No when
    /// another engine answered, when the two agree, and when the rule hangs or breaks.
    #[tokio::test]
    async fn the_third_ear_is_wanted_only_when_the_rule_says_so_in_time() {
        let _alone = free_turns().await;
        let differ = |_: Lang, ear1: &[Word<'_>], ear2: &[Word<'_>]| !ear1.iter().map(|word| word.text).eq(ear2.iter().map(|word| word.text));
        let ask = |needs_ear3: fn(Lang, &[Word<'_>], &[Word<'_>]) -> bool, lang: &str| asks_ear3(Rule { marks: differ_marks(), needs_ear3 }, Some(lang), EAR1, &[], |heard: &Heard| (heard.text.clone(), Vec::new()));
        let other = "the grey door of the long hall stays closed";
        assert!(ask(differ, "en").expect("a question")(heard_by("assemblyai-sync", other)).await);
        assert!(!ask(differ, "en").expect("a question")(heard_by("assemblyai-sync", EAR1)).await, "the two agree");
        assert!(!ask(differ, "en").expect("a question")(heard_by("gpt-transcribe", other)).await, "the third ear has answered itself");
        assert!(!ask(differ, "en").expect("a question")(heard_by("scribe-v3", other)).await, "an engine that does not vote");
        // A second ear with very many more words is handed to the rule as missing, and the rule says whether the third one is wanted.
        let alone = |_: Lang, _: &[Word<'_>], ear2: &[Word<'_>]| ear2.is_empty();
        assert!(ask(alone, "en").expect("a question")(heard_by("assemblyai-sync", &words(301))).await, "handed in as missing");
        assert!(!ask(|_, _, _| false, "en").expect("a question")(heard_by("assemblyai-sync", &words(301))).await, "and the rule decides");
        assert!(ask(differ, "fr").is_none(), "a language without a table");

        let from = std::time::Instant::now();
        let slow = |_: Lang, _: &[Word<'_>], _: &[Word<'_>]| {
            std::thread::sleep(Duration::from_millis(1_500));
            true
        };
        assert!(!ask(slow, "en").expect("a question")(heard_by("assemblyai-sync", other)).await);
        assert!(from.elapsed() < Duration::from_millis(1_200), "{:?}", from.elapsed());
        assert!(!ask(|_, _, _| panic!("the stand-in for a rule that breaks"), "en").expect("a question")(heard_by("assemblyai-sync", other)).await);
    }

    fn differ_marks() -> fn(&word_marks::Line<'_>) -> Vec<Mark> {
        differ
    }

    // Invented: the same sentence about a sum of money in Urdu letters, with another sum in Hindi letters, and with that sum in Urdu ones.
    const URDU: &str = "میں نے پانچ سو روپے دیے تھے";
    const HINDI: &str = "मैं ने नौ सौ रुपये दिए थे";
    const OTHER: &str = "میں نے نو سو روپے دیے تھے";

    fn has_hindi(news: &[Answer]) -> bool {
        news.iter().any(|answer| answer.data.to_string().chars().any(|c| ('\u{0900}'..='\u{097f}').contains(&c)))
    }

    /// Urdu talk that the second ear wrote in Hindi letters. The rule lays such an ear behind the others and never against them, so
    /// with it the line got no mark whatever the third ear heard. It is handed in as missing: the first and the third ear vote, the sum
    /// has its mark, and no Hindi letter is in any news. The same for the third ear, for one word in Hindi letters, and for Arabic talk
    /// in other letters.
    #[test]
    fn an_ear_in_the_wrong_letters_is_handed_to_the_rule_as_missing() {
        let mut line = Line::new(RULE, Lang::Ur, URDU, &[]).expect("a line");
        assert!(!line.takes(answered_for(URDU, "assemblyai-sync", HINDI)), "nothing new to vote on");
        assert!(line.ear2.is_none() && line.voted.is_empty());
        assert_eq!(line.votes(400), (Vec::new(), Count { ears: 1, ..Count::default() }));
        assert!(line.takes(answered_for(URDU, "gpt-transcribe", OTHER)));
        let (news, count) = line.votes(900);
        assert_eq!((count.ears, count.marks), (2, 1), "the first and the third ear vote");
        assert_eq!(news.len(), 1);
        let readings: Vec<&str> = news[0].data["fact"]["readings"].as_array().expect("readings").iter().filter_map(|reading| reading["text"].as_str()).collect();
        assert_eq!(readings, ["پانچ", "نو"]);
        assert!(!has_hindi(&news));

        // As the third ear beside a second one.
        let mut line = Line::new(RULE, Lang::Ur, URDU, &[]).expect("a line");
        assert!(line.takes(answered_for(URDU, "assemblyai-sync", OTHER)));
        let (first, _) = line.votes(400);
        assert!(!line.takes(answered_for(URDU, "gpt-transcribe", HINDI)));
        assert!(line.ear3.is_none());
        let (late, count) = line.votes(900);
        assert_eq!((first.len(), late.len(), count.ears), (1, 0, 2));
        assert!(!has_hindi(&first));

        // One word in Hindi letters is enough, in the text or in the list of words.
        let mixed = "میں نے नौ سو روپے دیے تھے";
        let mut line = Line::new(RULE, Lang::Ur, URDU, &[]).expect("a line");
        assert!(!line.takes(answered_for(URDU, "assemblyai-sync", mixed)));
        let listed: Vec<HeardWord> = mixed.split(' ').map(|word| serde_json::from_value(json!({"text": word})).expect("a word")).collect();
        assert!(!line.takes(Answered { words: listed, ..answered_for(URDU, "assemblyai-sync", OTHER) }));
        assert!(line.ear2.is_none());

        // Arabic talk in Latin letters, and with letters that only Urdu has.
        let arabic = "نرسل البضاعة يوم الخميس مع الفاتورة";
        for wrong in ["nursil al bidaa yawm al khamis", "ہم سامان جمعرات کو بھیجیں گے"] {
            let mut line = Line::new(RULE, Lang::Ar, arabic, &[]).expect("a line");
            assert!(!line.takes(answered_for(arabic, "assemblyai-sync", wrong)), "{}", wrong.len());
        }
        let mut line = Line::new(RULE, Lang::Ar, arabic, &[]).expect("a line");
        assert!(line.takes(answered_for(arabic, "assemblyai-sync", "نرسل البضاعة يوم الجمعة مع الفاتورة")));
    }

    /// An ear that went on by itself, or heard much more than this line: more than twice the line's words and twenty. Beside such an
    /// ear the rule can stop early and take every new mark away, also those of the other ear. It is handed in as missing.
    #[test]
    fn an_ear_with_very_many_more_words_than_the_line_is_handed_to_the_rule_as_missing() {
        let ear1 = EAR1.split(' ').count();
        assert_eq!((ear1, FAR_MORE), (9, 20));
        let grown = |n: usize| format!("{EAR1} {}", vec!["closed"; n - ear1].join(" "));
        for engine in ["assemblyai-sync", "gpt-transcribe"] {
            let mut line = Line::new(RULE, Lang::En, EAR1, &[]).expect("a line");
            assert!(!line.takes(answered(engine, &grown(39))), "{engine}");
            assert!(line.ear2.is_none() && line.ear3.is_none() && line.voted.is_empty());
            assert!(line.takes(answered(engine, &grown(38))), "{engine}: twice and twenty more are still an ear");
        }
        // The other ear's marks stay when the third one has run away.
        let mut line = Line::new(RULE, Lang::En, EAR1, &[]).expect("a line");
        assert!(line.takes(answered("assemblyai-sync", "the grey door of the long hall stays closed")));
        assert_eq!(on(&line.votes(400).0), ["green"]);
        assert!(!line.takes(answered("gpt-transcribe", &grown(400))));
        assert_eq!(line.votes(900), (Vec::new(), Count { ears: 2, ..Count::default() }));
    }

    /// The question about the third ear, when the second one is in the wrong letters: the rule gets no second ear at all, and says
    /// (the rule of the product: yes) whether the third one is the only other ear then.
    #[tokio::test]
    async fn for_a_second_ear_in_the_wrong_letters_the_rule_is_asked_without_it() {
        let _alone = free_turns().await;
        let alone = |_: Lang, ear1: &[Word<'_>], ear2: &[Word<'_>]| !ear1.is_empty() && ear2.is_empty();
        let ask = |needs_ear3: fn(Lang, &[Word<'_>], &[Word<'_>]) -> bool| asks_ear3(Rule { marks: differ_marks(), needs_ear3 }, Some("ur"), URDU, &[], |heard: &Heard| (heard.text.clone(), Vec::new())).expect("a question");
        assert!(ask(alone)(heard_by("assemblyai-sync", HINDI)).await, "handed in as missing");
        assert!(!ask(alone)(heard_by("assemblyai-sync", OTHER)).await, "handed in with its words");
        // The rule of the product itself: asked without a second ear, and when the two differ; not when they agree.
        let own = word_marks::needs_ear3;
        assert!(ask(own)(heard_by("assemblyai-sync", HINDI)).await);
        assert!(ask(own)(heard_by("assemblyai-sync", OTHER)).await);
        assert!(!ask(own)(heard_by("assemblyai-sync", URDU)).await);
    }
    /// The app's keeper gives a mark its id, and the relay knows the mark by it from the keeper's first word about the fact: a word
    /// where a mark was sent, brought by the ears. A word that our user tapped at the same place, when the keeper did not take the
    /// mark, is their own doubt, and Madad's rules read it as they do today.
    #[test]
    fn a_mark_is_known_by_the_id_that_the_keeper_gave_it() {
        let sent = word("closed", ([38, 44], [38, 44]), &[], None);
        let mut marked = Marked::default();
        marked.takes(&json!({"line_id": "them-1", "made_from": "", "round": 1, "by": "ears", "vote": true, "fact": sent}));
        let fact = |id: &str, at: Place| Fact { id: id.to_owned(), state: State::Checking, in_heard: Some(at), in_shown: at, ..sent.clone() };
        assert!(marked.has(&fact("", [38, 44])));

        assert!(!marked.names(&fact("them-1/f2", [38, 44]), false), "our user's own word there");
        assert!(!marked.names(&fact("them-1/f3", [10, 14]), true), "no mark was sent there");
        assert!(!marked.names(&Fact { kind: "amount".to_owned(), ..fact("them-1/f3", [38, 44]) }, true), "a number is never one");
        assert!(marked.names(&fact("them-1/f3", [38, 44]), true), "the keeper's first word about the mark");
        assert!(marked.names(&fact("them-1/f3", [38, 44]), false), "from now on its id says so");
        assert!(!marked.names(&fact("them-1/f2", [38, 44]), false), "and the other word is still no mark");
    }

    /// Our user was faster than the vote: they had the word heard again already, so the keeper left its mark out. What the ears say of that word
    /// later is one more try of the same listen, also where a mark was sent. The keeper's first word about a mark knows of one try.
    #[test]
    fn a_later_try_of_a_word_that_is_heard_again_is_never_known_as_a_mark() {
        let sent = word("closed", ([38, 44], [38, 44]), &[], None);
        let mut marked = Marked::default();
        marked.takes(&json!({"line_id": "them-1", "made_from": "", "round": 1, "by": "ears", "vote": true, "fact": sent}));
        let after = |tries: u32| Fact { id: format!("them-1/f{tries}"), state: State::Checking, tries: Some(tries), ..sent.clone() };
        for tries in [2, 3] {
            assert!(!marked.names(&after(tries), true), "try {tries}");
            assert!(!marked.names(&after(tries), false), "try {tries}, and later");
        }
        assert!(marked.names(&after(1), true), "the mark");
    }

    /// What our user had heard again stays known, as long as the record is the same. When there is no room for one more, every mark is a word in
    /// doubt, and never the other way round.
    #[test]
    fn a_word_that_was_heard_again_is_never_forgotten() {
        let id = |k: usize| format!("them-1/f{k}");
        let mut tapped = Tapped::default();
        for k in 0..MOST_TAPPED {
            assert!(!tapped.has(&id(k)), "nobody has touched it yet");
            tapped.takes(&id(k));
            tapped.takes(&id(0));
        }
        assert!((0..MOST_TAPPED).all(|k| tapped.has(&id(k))) && !tapped.has("them-2/f2"));
        tapped.takes("them-2/f3");
        assert!(tapped.has("them-2/f3") && tapped.has("them-2/f2"), "one too many: nobody can say any more which mark was left alone");

        let mut tapped = Tapped::default();
        tapped.takes(&"f".repeat(MAX_ID_BYTES));
        assert!(!tapped.has("them-1/f2"));
        tapped.takes(&"f".repeat(MAX_ID_BYTES + 1));
        assert!(tapped.has("them-1/f2"), "one that is too long to keep");
    }

    /// What quotes a word in doubt is held back, wherever the quote stands in it, and nothing else is.
    #[test]
    fn only_what_quotes_a_word_in_doubt_carries_it() {
        // "Größe 😀 " has nine units, so the word stands at 9 to 16.
        let shown = "Größe 😀 website costs 5000";
        let said = |kind: &str, line: &str, quote: &str| json!({"items": [{"offer": {"proof": [{"kind": "user"}, {"kind": kind, "line_id": line, "quote": quote}]}}]});
        let in_doubt = |n: u64, places| InDoubt { shown: shown.to_owned(), places, start_ms: n * 1_000, end_ms: n * 1_000 + 900 };
        let mut doubted = Doubted::default();
        assert!(!doubted.carries(&said("this_call", "them-1", shown)), "nothing is in doubt");
        doubted.line("them-1", in_doubt(0, vec![[9, 16]]));
        for quote in [shown, "website", "😀 website", "site costs"] {
            assert!(doubted.carries(&said("this_call", "them-1", quote)), "{quote}");
        }
        for (kind, line, quote) in [
            ("this_call", "them-1", "costs 5000"),
            ("this_call", "them-1", "Größe 😀"),
            ("this_call", "them-1", "webcam"),
            ("this_call", "them-2", "website"),
            ("file", "them-1", "website"),
        ] {
            assert!(!doubted.carries(&said(kind, line, quote)), "{kind} {line} {quote}");
        }
        doubted.line("them-2", in_doubt(1, vec![[9, 16]]));
        doubted.line("them-1", in_doubt(0, Vec::new()));
        assert!(!doubted.carries(&said("this_call", "them-1", shown)), "the word is clear again");
        assert!(doubted.carries(&said("this_call", "them-2", shown)), "and the other line is not");
    }

    /// Of a very long call the relay keeps the newest lines in doubt. What it does not know any more it holds back.
    #[test]
    fn above_the_limit_the_oldest_lines_in_doubt_stay_in_doubt() {
        let in_doubt = |n: usize, shown: &str| InDoubt { shown: shown.to_owned(), places: vec![[0, 3]], start_ms: n as u64 * 1_000, end_ms: n as u64 * 1_000 + 900 };
        let said = |n: usize, quote: &str| json!({"proof": [{"kind": "this_call", "line_id": format!("them-{n}"), "quote": quote, "start_ms": n * 1_000}]});
        let mut doubted = Doubted::default();
        for n in 0..MOST_DOUBTED {
            doubted.line(&format!("them-{n}"), in_doubt(n, "The website costs"));
        }
        assert!(!doubted.carries(&said(0, "website")) && doubted.carries(&said(0, "The website")), "all of them are here");
        doubted.line("them-300", in_doubt(300, "The website costs"));
        assert_eq!(doubted.lines.len(), MOST_DOUBTED);
        assert!(doubted.carries(&said(0, "website")), "nobody knows any more which word of it was in doubt");
        assert!(!doubted.carries(&said(1, "website")) && !doubted.carries(&said(301, "The website")), "of the others the relay knows it");

        // Long lines are few.
        for n in 400..440 {
            doubted.line(&format!("them-{n}"), in_doubt(n, &"The website costs ".repeat(200)));
        }
        assert!(doubted.bytes() <= MOST_DOUBTED_BYTES && doubted.lines.len() < 40, "{} lines", doubted.lines.len());
        assert!(doubted.carries(&said(300, "website")) && !doubted.carries(&said(439, "website")));
    }

    /// A line as the app's keeper leaves it with a mark on "closed" that nobody touches.
    fn left_alone() -> (record::Line, Fact) {
        let fact = Fact { id: "them-1/f2".to_owned(), tries: Some(1), ..word("closed", ([38, 44], [38, 44]), &[], None) };
        let translation = json!({"lang": "de", "text": "die grüne Tür bleibt zu", "state": "settled", "doubt": [{"at": [0, 23], "fact_id": fact.id}]});
        let line = json!({"id": "them-1", "side": "them", "n": 1, "rev": 5, "state": "unsure", "start_ms": 0, "end_ms": 3_000, "ears": 3,
            "heard": {"text": EAR1}, "shown": {"text": EAR1, "from": "ear1"}, "translation": translation, "facts": [fact]});
        (serde_json::from_value(line).expect("a line"), fact)
    }

    /// A relay that begins in the middle of a call has sent no mark yet. A word of before is a mark only when nothing speaks against it.
    #[test]
    fn a_mark_from_before_has_every_sign_of_one() {
        type Change = fn(&mut record::Line, &mut Fact);
        fn translated(line: &mut record::Line) -> &mut record::Translation {
            line.translation.as_mut().expect("a translation")
        }
        let (line, fact) = left_alone();
        assert!(is_from_before(&line, &fact));
        let changes: [(&str, Change); 18] = [
            ("heard again", |_, fact| fact.tries = Some(2)),
            ("being heard again", |_, fact| fact.state = State::Checking),
            ("not looked at yet", |_, fact| fact.state = State::Held),
            ("settled", |_, fact| fact.state = State::Clear),
            ("a question", |_, fact| fact.state = State::Ask),
            ("not checked", |_, fact| fact.state = State::NotChecked),
            ("a number", |_, fact| fact.kind = "amount".to_owned()),
            ("one ear alone", |_, fact| fact.readings.truncate(1)),
            ("no ear at all", |_, fact| fact.readings.clear()),
            ("another word than the first ear's", |_, fact| fact.value = fact.readings[1].value.clone()),
            ("no translation", |line, _| line.translation = None),
            ("a translation on its way", |line, _| translated(line).state = TranslationState::Moving),
            ("a translation without a word", |line, _| (translated(line).text, translated(line).doubt[0].at) = (String::new(), [0, 0])),
            ("a sure translation", |line, _| translated(line).doubt.clear()),
            ("unsure at one place", |line, _| translated(line).doubt[0].at = [0, 13]),
            ("unsure because of another fact", |line, _| translated(line).doubt[0].fact_id = Some("them-1/f3".to_owned())),
            ("unsure because of no fact", |line, _| translated(line).doubt[0].fact_id = None),
            ("without an id", |line, fact| (translated(line).doubt[0].fact_id, fact.id) = (Some(String::new()), String::new())),
        ];
        for (what, change) in changes {
            let (mut line, mut fact) = left_alone();
            change(&mut line, &mut fact);
            assert!(!is_from_before(&line, &fact), "{what}");
        }
    }
}
