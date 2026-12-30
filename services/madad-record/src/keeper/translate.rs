//! The translation of a line. Only the text comes from outside. Here every fact and every "not" is compared with it before it is
//! settled, whoever wrote it. It is asked for once more when something is missing, and what still does not fit is marked
//! (contract, section 4.2).

use std::collections::hash_map::DefaultHasher;
use std::collections::{HashSet, VecDeque};
use std::hash::{Hash, Hasher};
use std::sync::Arc;

use madad_core::names::NameList;

use super::doubts::{Asked, Change};
use super::line::{is_said, put_words, standing, with_reading};
use super::places::{at, bare, ends_word, fits, overlap, put, tidy, units, word_places};
use super::{About, Entry, Keeper, Phase, limit};
use crate::facts::{self, InTranslation};
use crate::input::{NotTranslated, OwnTranslation, Relay, SpokenAs, Translated};
use crate::output::{Job, Translate};
use crate::record::{Fact, Line, Place, Side, State, Translation, TranslationDoubt, TranslationState};

/// No translation is longer than this, so a message stays far below 64 KiB.
const MOST_UNITS: usize = 4000;
/// A model that has not answered after this time will not do it any more.
const ANSWER_MS: u64 = 6000;
/// How long a line waits for the model that translates every line, while the server says nothing else, and what it may say. The relay lets
/// no question run longer than the last one.
pub(super) const EVERY_MS: u64 = 2_000;
pub(super) const LEAST_MS: u64 = 500;
pub(super) const MOST_MS: u64 = 3_000;
/// The way there and back, for a line whose words have changed: nobody counts from its end then.
const ON_THE_WAY_MS: u64 = 500;

/// Asks about a translation: the line, what ear 1 wrote when this one is a model's, the translation, from and to which language,
/// the names.
pub type Trusts = fn(&str, Option<&str>, &str, &str, &str, &NameList) -> bool;

#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Translator {
    /// The engine that hears.
    Ear1,
    /// The one that was asked first.
    Model,
    /// The one that was asked because an answer before it did not look right.
    Second,
}

/// What is known about a settled translation.
#[derive(Clone, Copy, Default, PartialEq, Eq)]
pub enum Trust {
    /// It is whole, and it says what the line says.
    #[default]
    Right,
    /// The time was over: a finished translation that comes later is better.
    Replaceable,
    /// A finished one in which something does not fit. One that comes later is better, but see `Trust::keeps_mark`.
    Marked,
    /// The same, but a second engine wrote it: only what is marked in it does not fit.
    Seconded,
    /// The model that translates every line wrote it, and our check does not like something in it. A right one of another model is
    /// better, and nothing else: also not what ear 1 has.
    Model,
    /// A model wrote something nobody can believe, so all of the translation that stays carries the mark.
    Doubted,
    /// It says what the line says, but the mark stays over all of it, see `Trust::keeps_mark`. Like a right one it stays as it is.
    Kept,
}

impl Trust {
    /// A finished translation of the line has got a mark. In a line with two prices no other engine takes it away: it can have both prices
    /// right and the door and the gate in each other's place, and nobody sees that here.
    fn keeps_mark(self) -> bool {
        matches!(self, Trust::Marked | Trust::Seconded | Trust::Model | Trust::Doubted | Trust::Kept)
    }
}

/// How far the model that translates every line is with these words.
#[derive(Clone, Copy, Default, PartialEq, Eq)]
enum Every {
    #[default]
    Not,
    /// Its answer may be there and wait, until the line is settled or until ear 1's whole translation can be held against it.
    Asked,
    /// Its text stands there, or nothing came of it.
    Over,
}

/// What the models for every line have written about these words, and which of them did. First the one that the server names, then the
/// one that stands in for it.
#[derive(Default)]
struct Answers {
    texts: [Option<(String, Option<String>)>; 2],
    /// One of them is still at work.
    more: bool,
    /// The time of the line is over: nobody waits for the other one, and not for ear 1.
    is_over: bool,
}

impl Answers {
    fn are_none(&self) -> bool {
        self.texts.iter().all(Option::is_none)
    }
}

/// What an answer is worth.
enum Worth {
    Take,
    /// It is right, but ear 1 was not finished and began in another way, or it has to say whether two amounts have changed places.
    Wait,
    /// Our check does not like something in it.
    Mark,
    /// Ear 1's stays.
    Own,
}

/// What becomes of the line: the number says whose answer it is.
enum Verdict {
    Wait,
    Take(usize),
    Mark(usize),
    Own,
    Nothing,
}

/// What is still open about the translation of one line.
#[derive(Default)]
pub struct Translating {
    every: Every,
    answers: Answers,
    /// The words that the models for every line were asked about, and until when a late answer may still take the place of a mark, or that of
    /// the model that stood in for the first one.
    late: Option<(String, u64)>,
    /// The relay went away before anybody else was asked about the mark of the one that stood in. So long that is still done when it is back.
    owed: Option<u64>,
    /// It was asked although nothing was wrong with what ear 1 wrote, and that is held back so long.
    is_extra: bool,
    /// Ear 1's own live translation, to compare a model's text with.
    live: Option<String>,
    /// The same when it is whole, and about the words the line has now.
    own: Option<String>,
    /// A finished translation that waits for `line.settled`.
    ready: Option<(String, Translator)>,
    /// What a model was asked for, and how long its answer is waited for.
    asked: Option<(Translate, u64)>,
    /// The words that a first try left out or changed: the next request names them, and it is the last one.
    keep: Vec<String>,
    is_last: bool,
    first: Option<First>,
    /// A finished translation of these words got a mark, or would have got one.
    was_marked: bool,
    /// What the engine that was asked first has answered, and which model that was.
    answered: Option<String>,
    answered_by: Option<String>,
    /// When it has to be settled with what is there.
    until: Option<u64>,
    pub pending: Option<Pending>,
    /// The facts that have other words since the translation was made, and nobody can see in it whether it still fits: an ordinary
    /// word, or a name that is not in the list.
    changed: Vec<String>,
}

/// The first try. It is shown when there is no better one.
#[derive(Clone)]
struct First {
    text: String,
    /// The words of the line then.
    made_from: String,
    by: Translator,
    mistakes: usize,
}

/// Facts that are clear and wait for the translation of their new words, so that a reader never sees the one without the
/// other.
pub struct Pending {
    pub changes: Vec<Change>,
    /// The words of the line with all of them.
    pub made_from: String,
    pub until: u64,
}

/// Whether two names are the very same one, titles included: only capital letters and the spaces around it do not count, and in a number only
/// the digits do. The server compares them alike (App\Services\Madad\SpeakTo), and both are held to tests/same_name.json.
fn is_same_name(one: &str, other: &str) -> bool {
    trimmed(one).to_lowercase() == trimmed(other).to_lowercase() || number_in(one).is_some_and(|number| number_in(other) == Some(number))
}

/// Without the spaces around it, as the server has it.
fn trimmed(name: &str) -> &str {
    name.trim_matches([' ', '\n', '\r', '\t', '\u{b}', '\0'])
}

fn words_in(name: &str) -> impl Iterator<Item = &str> {
    let is_between = |c: char| {
        (c.is_ascii() && !c.is_ascii_alphanumeric())
            || matches!(c, '\u{a0}' | '\u{b7}' | '\u{200e}' | '\u{200f}' | '\u{2013}' | '\u{2014}' | '\u{202a}'..='\u{202e}' | '\u{2066}'..='\u{2069}')
    };
    name.split(is_between).filter(|word| !word.is_empty())
}

fn is_digits(word: &str) -> bool {
    word.chars().all(|c| matches!(c, '0'..='9' | '٠'..='٩' | '۰'..='۹'))
}

/// The digits of a number that somebody calls from, or of a meeting. Fewer than seven can be what somebody is called ("786").
fn number_in(name: &str) -> Option<String> {
    let all: String = words_in(name).collect();
    (is_digits(&all) && all.chars().count() > 6).then_some(all)
}

/// What an unknown caller or a meeting has where others have a name. No word is here that is the name of a person, a firm or a group by
/// itself ("Daily", "Google", "Team"). The server has the same words.
const NO_NAMES: [&str; 20] = [
    "meeting", "meetings", "sync", "standup", "kickoff", "weekly", "monthly", "review", "planning", "interview", "incoming",
    "outgoing", "missed", "unknown", "caller", "number", "private", "اجتماع", "الاجتماع", "میٹنگ",
];

/// Whether what a call has for the other side is no person's name: nothing, a number, a code of Google Meet or Zoom, or a title made only
/// of [`NO_NAMES`] and digits. Everything else may name somebody. The server decides alike, and both are held to tests/same_name.json.
fn names_nobody(name: &str) -> bool {
    let name = trimmed(name);
    let parts: Vec<&str> = name.split('-').collect();
    let is_code = parts.iter().map(|part| part.len()).eq([3, 4, 3]) && parts.iter().all(|part| part.chars().all(|c| c.is_ascii_lowercase()));
    let lower = name.to_lowercase();
    let is_known = |word: &str| NO_NAMES.contains(&word);
    let is_title = lower == "zoom meeting" || (words_in(&lower).any(is_known) && words_in(&lower).all(|word| is_known(word) || is_digits(word)));
    name.is_empty() || is_code || is_title || number_in(name).is_some()
}

/// Whether two numbers, two percents, two days or two times stand in the line: then the things beside them can change places.
fn has_two_of_a_kind(line: &Line) -> bool {
    const KINDS: [&[&str]; 5] = [&["amount", "number"], &["percent"], &["date", "weekday", "month", "day"], &["time"], &["duration"]];
    KINDS.iter().any(|kinds| line.facts.iter().filter(|fact| kinds.contains(&fact.kind.as_str())).count() > 1)
}

impl Translating {
    pub fn due(&self, line: &Line) -> Option<u64> {
        let is_moving = line.translation.as_ref().is_some_and(|translation| translation.state == TranslationState::Moving);
        let pending = self.pending.as_ref().map(|pending| pending.until);
        let asked = self.asked.as_ref().map(|(_, until)| *until);
        let late = self.late.as_ref().map(|(_, until)| *until);
        [pending, asked, late, self.owed, self.until.filter(|_| is_moving)].into_iter().flatten().min()
    }

    fn was_asked_for(&self, text: &str) -> bool {
        self.asked.as_ref().is_some_and(|(asked, _)| asked.text == text)
    }

    /// What ear 1 wrote, to hold the text of a model against.
    fn live_for(&self, by: Translator) -> Option<&str> {
        self.own.as_deref().or(self.live.as_deref()).filter(|_| by != Translator::Ear1)
    }

    /// Another text has to be translated: what was tried for the old one says nothing about it.
    fn start_again(&mut self) {
        (self.first, self.answered, self.answered_by, self.own, self.keep, self.is_last, self.was_marked) = (None, None, None, None, Vec::new(), false, false);
        self.forget_every();
    }

    fn forget_every(&mut self) {
        (self.every, self.is_extra, self.answers, self.late, self.owed) = (Every::Not, false, Answers::default(), None, None);
    }

    /// Nobody waits any more for the models for every line.
    fn close_every(&mut self) {
        (self.every, self.is_extra) = (Every::Over, false);
        self.asked.take_if(|(job, _)| job.every_line);
        self.late.take_if(|_| !self.answers.more);
    }

    /// What ear 1 wrote is not called finished yet.
    fn is_held(&self) -> bool {
        self.is_extra && self.every == Every::Asked
    }

    /// Whose answer this is. The relay says it; one that does not yet gives the same words twice only when the same engine wrote
    /// them. `None`: the first one says it once more (after a break its job went out twice), and a second one is asked already.
    /// Nothing waits for that. The second try of the model that wrote the first one is no other opinion: it counts as the first one's.
    fn whose(&self, said: &Translated) -> Option<Translator> {
        let (text, made_from) = (tidy(&said.text), tidy(&said.made_from));
        let asked = self.asked.as_ref().map(|(job, _)| job).filter(|job| job.text == made_from);
        let answered = self.answered.as_deref();
        let is_second = said.again.unwrap_or_else(|| match asked {
            Some(job) => job.again && answered != Some(text.as_str()),
            None => self.is_last && answered.is_some_and(|first| first != text.as_str()),
        });
        let is_too_late = asked.map_or(self.is_last && answered.is_some(), |job| job.again);
        match (is_second, is_too_late) {
            (true, _) if said.by.is_some() && said.by == self.answered_by => Some(Translator::Model),
            (true, _) => Some(Translator::Second),
            (false, false) => Some(Translator::Model),
            (false, true) => None,
        }
    }

    /// Remembers a try that does not fit everywhere.
    fn miss(&mut self, text: &str, made_from: &str, by: Translator, fit: &Fit) {
        self.keep.clone_from(&fit.keep);
        // Also when only ear 1's live text says something else: somebody else is asked then, and nobody can say which one is right.
        self.was_marked |= !fit.is_right();
        let mistakes = fit.mistakes();
        if self.first.as_ref().is_none_or(|first| mistakes < first.mistakes) {
            self.first = Some(First { text: text.to_string(), made_from: made_from.to_string(), by, mistakes });
        }
    }

    /// One more fact that waits for the translation of these words.
    pub fn wait_for(&mut self, change: Change, made_from: String, until: u64) {
        let pending = self.pending.get_or_insert_with(|| Pending { changes: Vec::new(), made_from: String::new(), until });
        pending.changes.push(change);
        pending.made_from = made_from;
        pending.until = pending.until.min(until);
    }
}

/// What services/madad-translate says about a translation: its "not", its yes, its agreement, its names.
#[derive(Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
enum Words {
    Certain,
    /// Nothing in the words looks wrong, but nobody is sure: only what ear 1 wrote while they were spoken says something else, and
    /// that was never finished. Or the line is in a language that nobody can read here; each value of its translation has a mark.
    Unproven,
    /// Something looks different: one "not" of two may be lost. It can be right, but one engine alone is not enough for it.
    Possible,
    /// Something was lost or made up.
    Wrong,
}

/// A translation against its line.
struct Fit {
    places: Vec<Option<Place>>,
    /// Whether the words it was made from say the fact: a "not" that only one ear heard may be in none of them.
    is_said: Vec<bool>,
    doubts: Vec<TranslationDoubt>,
    keep: Vec<String>,
    words: Words,
    /// All of it carries the mark, whatever its words say.
    is_doubted: bool,
    /// The same, but it is as good as a right one.
    is_kept: bool,
    /// Its words are only possible, and no second engine wrote it. When nobody else does, all of it carries the mark.
    is_alone: bool,
}

/// Whether this is an ordinary word with a mark of the ears' vote. Only for such a word a mark is laid over the whole translation here.
/// A number, a day or a name has the mark that today's rules lay on its own place, also when that place is all of the translation, and
/// that one is never touched here, whatever the news about the fact said.
fn is_voted_word(facts: &[Fact], voted: &HashSet<String>, id: &str) -> bool {
    voted.contains(id) && facts.iter().any(|fact| fact.id == id && fact.kind == "word")
}

/// The ears do not agree on a word of this line, and it has a mark of their vote. The word is somewhere in the translation, and nobody
/// knows where: a finished translation is unsure as a whole for as long as the mark is. The text stays as it was made, and nobody is asked
/// for another one.
pub(super) fn unsure_as_a_whole(line: &mut Line, voted: &HashSet<String>) {
    let is_made = |now: &&mut Translation| now.state == TranslationState::Settled && !now.text.is_empty();
    let Some(now) = line.translation.as_mut().filter(is_made) else { return };
    let whole = [0, units(&now.text)];
    // Also while a person has the word heard again: nobody knows it better yet.
    let is_open = |id: &str| line.facts.iter().any(|fact| fact.id == id && fact.kind == "word" && fact.state != State::Clear);
    // A mark that a person has settled since says nothing any more. Only a mark that was laid here is taken away.
    now.doubt.retain(|doubt| !(doubt.at == whole && doubt.fact_id.as_deref().is_some_and(|id| is_voted_word(&line.facts, voted, id) && !is_open(id))));
    for fact in line.facts.iter().filter(|fact| voted.contains(&fact.id) && is_open(&fact.id)) {
        let mark = TranslationDoubt { at: whole, fact_id: Some(fact.id.clone()) };
        if !now.doubt.contains(&mark) {
            now.doubt.push(mark);
        }
    }
}

/// Whether all of a translation carries a mark for what it says. The mark of a word that the ears do not agree on
/// ([`unsure_as_a_whole`]) says nothing about its words, so it does not count.
fn is_marked_as_a_whole(now: &Translation, facts: &[Fact], voted: &HashSet<String>) -> bool {
    let is_of_a_vote = |doubt: &TranslationDoubt| doubt.fact_id.as_deref().is_some_and(|id| is_voted_word(facts, voted, id));
    now.doubt.iter().any(|doubt| doubt.at == [0, units(&now.text)] && !is_of_a_vote(doubt))
}

impl Fit {
    /// Nobody else has to be asked.
    fn is_right(&self) -> bool {
        self.words == Words::Certain && self.doubts.is_empty() && !self.is_doubted
    }

    /// Whether a mistake about this fact would be seen here.
    fn sees(&self, plain: &Line, fact_id: &str) -> bool {
        let Some((k, fact)) = plain.facts.iter().enumerate().find(|(_, fact)| fact.id == fact_id) else { return true };
        let is_nothing = !is_said(fact) && !matches!(fact.kind.as_str(), "word" | "name" | "code");
        let is_marked = || self.doubts.iter().any(|doubt| doubt.fact_id.as_deref() == Some(fact_id));
        fact.kind == "not" || is_nothing || self.places[k].is_some() || is_marked()
    }

    /// The mark stands where something does not fit. When only the check beside another text has seen that, all of it carries the mark.
    fn with_a_mark(mut self) -> Self {
        self.is_doubted |= self.words != Words::Wrong && self.doubts.is_empty() && !self.is_alone;
        self
    }

    /// The better one of two tries has fewer.
    fn mistakes(&self) -> usize {
        if self.words == Words::Wrong { usize::MAX } else { self.doubts.len() }
    }
}

/// The last lines and translations that were held against each other, and what was found. While a line settles and its facts change their
/// state, the same words are compared again and again: that would be most of the work of the whole record.
#[derive(Default)]
pub struct Compared {
    seen: VecDeque<Seen>,
    /// The line that was finished last, as it was heard.
    last: Option<Arc<facts::Spoken>>,
}

struct Seen {
    beside: facts::Beside,
    /// It is the ready translation of the whole line.
    is_ready: bool,
    /// What was found for these facts.
    found: Vec<(Vec<Fact>, InTranslation)>,
    /// What its words are worth beside those of ear 1.
    words: Vec<(Option<String>, Words)>,
}

impl Compared {
    /// The last lines of two sides, each with a translation or two.
    const MOST: usize = 12;
    /// The facts of a line, before and after a change.
    const FACTS: usize = 4;

    /// This line was read just now, and its translations are held against it next.
    pub(super) fn was_read(&mut self, line: facts::Spoken) {
        self.last = Some(Arc::new(line));
    }

    fn of(&mut self, [line, from, text, to]: [&str; 4], names: &NameList, is_ready: impl FnOnce() -> bool) -> &mut Seen {
        let known = self.seen.iter().position(|seen| seen.beside.is(line, from, text, to));
        let seen = known.and_then(|k| self.seen.remove(k)).unwrap_or_else(|| Seen {
            beside: facts::Beside::new(line, from, text, to, names, self.last.iter().chain(self.seen.iter().map(|seen| seen.beside.line()))),
            is_ready: is_ready(),
            found: Vec::new(),
            words: Vec::new(),
        });
        self.seen.truncate(Self::MOST - 1);
        self.seen.push_front(seen);
        &mut self.seen[0]
    }
}

impl Seen {
    fn facts(&mut self, facts: &[Fact], names: &NameList) -> InTranslation {
        let is_same = |old: &[Fact]| old.len() == facts.len() && old.iter().zip(facts).all(|(a, b)| facts::is_same_to_translate(a, b));
        if let Some((_, found)) = self.found.iter().find(|(old, _)| is_same(old)) {
            debug_assert!(*found == self.beside.translated(facts, names), "the comparison looks at more than `is_same_to_translate` does");
            return found.clone();
        }
        let found = self.beside.translated(facts, names);
        self.found.truncate(Compared::FACTS - 1);
        self.found.insert(0, (facts.to_vec(), found.clone()));
        found
    }

    fn words(&mut self, live: Option<&str>, find: impl FnOnce() -> Words) -> Words {
        if let Some((_, words)) = self.words.iter().find(|(old, _)| old.as_deref() == live) {
            return *words;
        }
        let words = find();
        self.words.truncate(Compared::FACTS - 1);
        self.words.insert(0, (live.map(str::to_string), words));
        words
    }
}

/// About where a translation says a fact in its own way: the word that is as far into it as the fact is into the line. One that no
/// other fact has, when there is one.
fn near(line: &str, place: Place, text: &str, taken: &[Option<Place>]) -> Option<Place> {
    let (line, words) = (word_places(line), word_places(text));
    let before = line.iter().filter(|word| word[1] <= place[0]).count() * words.len() / line.len().max(1);
    let is_taken = |word: Place| taken.iter().flatten().any(|other| overlap(*other, word));
    let words = words.into_iter().enumerate().filter_map(|(n, word)| Some((n, bare(text, word)?)));
    words.min_by_key(|(n, word)| (is_taken(*word), n.abs_diff(before))).map(|(_, word)| word)
}

/// `ur-Latn` and `ur`, `en-GB` and `en` are one language to somebody who reads it.
fn is_same_language(a: &str, b: &str) -> bool {
    let first = |lang: &str| lang.split('-').next().unwrap_or_default().to_ascii_lowercase();
    first(a) == first(b)
}

impl Entry {
    /// The line as it would be without its open questions: this is what a translation is made from. A fact that is not clear
    /// has the value of the words that stand there, not a better one that is not sure yet.
    pub(super) fn plain_line(line: &Line, asked: &[Asked]) -> Line {
        let mut line = line.clone();
        for question in asked {
            // The words stood there before, so they always fit again.
            let _ = put_words(&mut line, &question.id, &question.words);
        }
        for k in 0..line.facts.len() {
            let fact = &line.facts[k];
            if fact.state != State::Clear {
                let state = if fact.state == State::Ask { State::Checking } else { fact.state };
                let as_written = standing(&line, fact).and_then(|k| with_reading(fact, k)).unwrap_or_else(|| fact.clone());
                line.facts[k] = Fact { state, question: None, ..as_written };
            }
        }
        line
    }

    fn plain_translation(&self) -> &str {
        match (&self.plain, &self.line.translation) {
            (Some(plain), _) => plain,
            (None, Some(translation)) => &translation.text,
            (None, None) => "",
        }
    }
}

/// A finished translation as somebody read it. Each line of a call keeps one, so it holds no text twice.
pub(super) struct Read {
    /// Which words of the line it is made from, without an open question: only whether they are the same ones is asked.
    words: u64,
    text: String,
    /// The same without its open question, when there was one.
    plain: Option<String>,
    /// What stood there before it, if that had other words.
    was: Option<String>,
}

impl Read {
    fn plain(&self) -> &str {
        self.plain.as_deref().unwrap_or(&self.text)
    }
}

/// A number for these words, the same one each time.
fn mark_of(words: &str) -> u64 {
    let mut hasher = DefaultHasher::new();
    words.hash(&mut hasher);
    hasher.finish()
}

impl Keeper {
    /// The language a line of this side is translated into, when the side spoke `side_lang` as it began. `None`: both sides speak
    /// the same one, so it has one row.
    pub(super) fn needs_translation(&self, side: Side, side_lang: &str, lang: Option<&str>) -> Option<String> {
        let target = match side {
            Side::Me => &self.state.sides.them.lang,
            Side::Them | Side::Both | Side::Unknown => &self.state.sides.me.lang,
        };
        let differs = !is_same_language(side_lang, target) || lang.is_some_and(|lang| !is_same_language(lang, target));
        differs.then(|| target.clone())
    }

    /// The translation of a line that is nothing but "yes", "thank you" or a greeting: nobody has to be asked for it. It ends as
    /// the line does, like every other translation: "Okay." is "تمام." and "ٹھیک ہے۔".
    fn ready(&self, line: &Line, to: &str) -> Option<String> {
        let is_her = self.spoken_in(line.side, to).map(|form| form == Some(SpokenAs::Her));
        let text = madad_translate::ready_for(&line.shown.text, &self.lang_of(line), to, is_her)?;
        let end = match line.shown.text.trim_end().chars().next_back() {
            _ if !text.ends_with(char::is_alphanumeric) => "", // "How are you?" has its own
            Some('.' | '۔') if is_same_language(to, "ur") => "۔",
            Some('.' | '۔') => ".",
            Some('!') => "!",
            _ => "",
        };
        Some(format!("{text}{end}"))
    }

    /// Every fact and every "not" of a line without questions against its translation. `live`: what ear 1 wrote, for the text of a
    /// model.
    fn compare(&self, plain: &Line, text: &str, to: &str, live: Option<&str>) -> Fit {
        let from = self.lang_of(plain);
        let line = &plain.shown.text;
        let mut compared = self.compared.borrow_mut();
        let seen = compared.of([line, &from, text, to], &self.names, || self.ready(plain, to).as_deref() == Some(text));
        let mut found = seen.facts(&plain.facts, &self.names);
        if seen.is_ready {
            // It is the translation of the whole line, also of a "yes" that is no fact here ("jee haan").
            (found.doubt, found.keep) = (Vec::new(), Vec::new());
        }
        let trusts = |k: usize, live| self.trusts[k](line, live, text, &from, to, &self.names);
        let is_ready = seen.is_ready;
        let words = seen.words(live, || match is_ready || trusts(0, live) {
            true => Words::Certain,
            false if !trusts(1, live) => Words::Wrong,
            false if madad_translate::says("", &from).is_none() || (live.is_some() && trusts(0, None)) => Words::Unproven,
            false => Words::Possible,
        });
        let places: Vec<_> = (0..plain.facts.len()).map(|k| found.places.get(k).copied().flatten().filter(|place| fits(text, *place))).collect();
        let whole = [0, units(text)];
        let doubts = found.doubt.into_iter().map(|(k, place)| TranslationDoubt {
            at: if fits(text, place) { place } else { whole },
            fact_id: k.and_then(|k| plain.facts.get(k)).map(|fact| fact.id.clone()),
        });
        let doubts = doubts.collect();
        if words != Words::Certain {
            // Whoever is asked next has to keep these too.
            let nots = plain.facts.iter().zip(&places).filter(|(fact, place)| fact.kind == "not" && is_said(fact) && place.is_none());
            found.keep.extend(nots.filter_map(|(fact, _)| at(&plain.shown.text, fact.in_shown)).map(str::to_string));
        }
        Fit { places, is_said: plain.facts.iter().map(is_said).collect(), doubts, keep: found.keep, words, is_doubted: false, is_kept: false, is_alone: false }
    }

    /// What this engine wrote about the words of the line.
    fn compare_new(&self, i: usize, plain: &Line, text: &str, to: &str, by: Translator) -> Fit {
        let live = self.lines[i].work.as_ref().and_then(|work| work.translating.live_for(by));
        let fit = self.compare(plain, text, to, live);
        Fit { is_alone: fit.words == Words::Possible && by != Translator::Second, ..fit }
    }

    /// The translation that stands there against the line as it is now: also what was found out about it since it was made.
    fn compare_old(&self, i: usize, plain: &Line, to: &str) -> (String, Fit) {
        let entry = &self.lines[i];
        let text = entry.plain_translation().to_string();
        let mut fit = self.compare(plain, &text, to, None);
        fit.is_doubted = entry.trust == Trust::Doubted;
        fit.is_kept = entry.trust == Trust::Kept;
        // What a second engine wrote is believed, but only about the words it was made from.
        let is_settled = entry.line.translation.as_ref().is_some_and(|now| now.state == TranslationState::Settled);
        let is_believed = is_settled && matches!(entry.trust, Trust::Right | Trust::Kept | Trust::Seconded);
        let is_same = || Entry::plain_line(&entry.line, &entry.asked).shown.text == plain.shown.text;
        fit.is_alone = fit.words == Words::Possible && !(is_believed && is_same());
        for id in entry.work.iter().flat_map(|work| &work.translating.changed) {
            fit.doubts.push(TranslationDoubt { at: [0, units(&text)], fact_id: Some(id.clone()) });
        }
        (text, if entry.trust == Trust::Model { fit.with_a_mark() } else { fit })
    }

    /// Whoever reads along may have said already what stood under this line. So when somebody else's translation of the same words has other
    /// ones, the line keeps what stood there before, and every message after it says it too.
    pub(super) fn tell_change(&mut self, i: usize, line: &mut Line) {
        let entry = &self.lines[i];
        let words = mark_of(&Entry::plain_line(line, &entry.asked).shown.text);
        let Some(now) = line.translation.as_mut() else { return };
        let before = entry.read.as_deref();
        now.was = before.and_then(|before| before.was.clone());
        if now.state != TranslationState::Settled || now.text.is_empty() {
            return;
        }
        let plain = entry.plain.as_deref().unwrap_or(&now.text);
        if before.is_some_and(|before| before.plain() == plain) {
            // The words may be others now, or a question stands in it: that is no change of the translator.
            return;
        }
        if let Some(before) = before.filter(|before| before.words == words && madad_translate::changed(before.plain(), plain)) {
            now.was = Some(before.text.clone());
        }
        now.was.take_if(|was| *was == now.text);
        let read = Read { words, text: now.text.clone(), plain: (plain != now.text).then(|| plain.to_string()), was: now.was.clone() };
        self.lines[i].read = Some(Box::new(read));
    }

    /// Writes the translation into the record of a line: where each fact stands in it, both readings of an open question,
    /// and, when it is settled, a mark at everything that does not fit. `is_whole`: it is a finished one, so of a moving one
    /// everything up to the first mistake may be called stable. Returns the text without the questions when there are any.
    fn write_translation(line: &mut Line, asked: &[Asked], text: &str, fit: Fit, state: TranslationState, is_whole: bool) -> Option<String> {
        let before = line.translation.as_ref()?;
        let lang = before.lang.clone();
        let most = match before.state {
            TranslationState::Moving if !is_whole => before.stable.unwrap_or(0),
            // Somebody else is asked, and nobody knows how much of this one stays.
            _ if fit.words != Words::Certain => 0,
            _ => usize::MAX,
        };
        let Fit { mut places, mut doubts, .. } = fit;
        let mut now = text.to_string();
        for (k, fact) in line.facts.iter().enumerate().filter(|(_, fact)| fact.state == State::Ask) {
            let both = facts::either(&fact.kind, &fact.readings, &lang).zip(places[k]).and_then(|(words, place)| put(&now, place, &words));
            if let Some((with_both, place, edit)) = both {
                doubts.retain(|doubt| doubt.fact_id.as_deref() != Some(fact.id.as_str()));
                for doubt in &mut doubts {
                    doubt.at = edit.around(doubt.at).unwrap_or(place);
                }
                for (other, at) in places.iter_mut().enumerate() {
                    *at = if other == k { Some(place) } else { at.and_then(|at| edit.moved(at)) };
                }
                now = with_both;
            } else if fact.kind != "not" && !doubts.iter().any(|doubt| doubt.fact_id.as_deref() == Some(fact.id.as_str())) {
                doubts.push(TranslationDoubt { at: places[k].unwrap_or([0, units(&now)]), fact_id: Some(fact.id.clone()) });
            }
        }
        let is_settled = state == TranslationState::Settled;
        if fit.is_doubted || fit.is_kept || (is_settled && (fit.words == Words::Wrong || fit.is_alone)) {
            // Its only "not" is lost, or something else in it is wrong and no fact says what, or one engine alone says so.
            let mut nots = line.facts.iter().enumerate().filter(|(k, fact)| fact.kind == "not" && fit.is_said[*k]);
            let lost = nots.next().filter(|(k, _)| fit.words == Words::Wrong && places[*k].is_none() && nots.next().is_none());
            doubts.push(TranslationDoubt { at: [0, units(&now)], fact_id: lost.map(|(_, fact)| fact.id.clone()) });
        }
        doubts.retain(|doubt| fits(&now, doubt.at));
        // What is not right yet, and all that comes after it, is painted as still being made.
        let first_doubt = doubts.iter().map(|doubt| doubt.at[0]).min();
        let stable = first_doubt.map_or(units(&now), |from| at(&now, [0, from]).map_or(0, |before| units(before.trim_end()))).min(most);
        for k in 0..line.facts.len() {
            let fact = &line.facts[k];
            let is_marked = doubts.iter().any(|doubt| doubt.fact_id.as_deref() == Some(fact.id.as_str()));
            let is_somewhere = is_settled && places[k].is_none() && !is_marked && is_said(fact) && !now.is_empty();
            // The translation says it in its own way, or it is a word nobody looks for. While it is open that is said, except for a
            // "not": the whole text was looked at because of it.
            let is_there = fact.state == State::Clear || (fact.kind == "not" && fit.is_said[k]);
            if is_somewhere && is_there {
                places[k] = near(&line.shown.text, fact.in_shown, &now, &places);
            }
            let fact = &mut line.facts[k];
            fact.in_translation = places[k];
            fact.missing.retain(|text| text != "translation");
            if is_somewhere && !is_there {
                fact.missing.push("translation".to_string());
            }
        }
        line.translation = Some(Translation {
            lang,
            state,
            stable: (!is_settled && stable > 0 && ends_word(&now, stable)).then_some(stable),
            doubt: if is_settled { doubts } else { Vec::new() },
            text: now,
            was: None,
        });
        (!asked.is_empty()).then(|| text.to_string())
    }

    /// The translation at `line.final`: ear 1's live one, or its finished one when that is there already.
    pub(super) fn translate_final(&self, line: &mut Line, ended_at: u64, live: &str, whole: Option<&str>) -> Translating {
        let Some(before) = line.translation.clone() else { return Translating::default() };
        let whole = whole.map(tidy).filter(|text| !text.is_empty() && units(text) <= MOST_UNITS);
        let settled = |text: String| Translation { lang: before.lang.clone(), text, state: TranslationState::Settled, stable: None, doubt: Vec::new(), was: None };
        if live.is_empty() && whole.is_none() && is_same_language(&self.lang_of(line), &before.lang) {
            line.translation = Some(settled(String::new()));
            return Translating::default();
        }
        let live_one = (!live.is_empty()).then(|| live.to_string());
        let is_extra = self.asks_for_every(line, &before.lang);
        // A timer comes late, never early.
        let within = if is_extra { self.every_line_ms - 50 } else { limit::TRANSLATED };
        let mut translating = Translating { live: live_one, own: whole.clone(), until: Some(ended_at + within), is_extra, ..Translating::default() };
        // The readers were told that this much of it does not change any more.
        let stable = at(&before.text, [0, before.stable.unwrap_or(0)]).unwrap_or_default();
        if is_extra {
            let text = whole.as_deref().filter(|text| text.starts_with(stable)).unwrap_or(live);
            let fit = self.compare(line, text, &before.lang, None);
            Self::write_translation(line, &[], text, fit, TranslationState::Moving, false);
            return translating;
        }
        let ready = self.ready(line, &before.lang).map(|text| {
            // Ear 1 may have written the same "yes" in another word. What was read of it stays then.
            let is_right = || self.compare(line, live, &before.lang, None).is_right();
            if !text.starts_with(stable) && is_right() { live.to_string() } else { text }
        });
        if let Some(text) = ready.or(whole) {
            let fit = self.compare(line, &text, &before.lang, None);
            let is_right = fit.is_right();
            if !is_right {
                translating.miss(&text, &line.shown.text, Translator::Ear1, &fit);
            }
            if text.starts_with(stable) {
                let state = if is_right { TranslationState::Settled } else { TranslationState::Moving };
                Self::write_translation(line, &[], &text, fit, state, true);
                return translating;
            }
            translating.ready = Some((text, Translator::Ear1));
        }
        let fit = self.compare(line, live, &before.lang, None);
        Self::write_translation(line, &[], live, fit, TranslationState::Moving, false);
        translating
    }

    /// After `line.final`: a model is asked when ear 1 has no translation, or one with a mistake in it.
    pub(super) fn ask_for_translation(&mut self, i: usize) {
        let entry = &self.lines[i];
        let (Some(work), Some(translation)) = (&entry.work, &entry.line.translation) else { return };
        let is_wrong = work.translating.first.is_some() || work.translating.is_extra;
        let is_nothing_there = translation.text.is_empty() && work.translating.ready.is_none();
        if translation.state == TranslationState::Moving && (is_wrong || is_nothing_there) {
            let text = entry.line.shown.text.clone();
            self.ask_model(i, text);
        }
    }

    /// Asks a model for a translation of these words. `false`: nobody is there to ask, or it was the last try already.
    fn ask_model(&mut self, i: usize, text: String) -> bool {
        let entry = &self.lines[i];
        let from = entry.line.lang.clone();
        let line_id = entry.line.id.clone();
        let side = entry.line.side;
        let (Some(to), true) = (entry.line.translation.as_ref().map(|translation| translation.lang.clone()), self.relay == Relay::On) else { return false };
        let until = self.now.steady_ms + ANSWER_MS;
        let late = until.min(self.ended(i) + limit::HELD);
        let [said_by, said_to] = self.spoken_in(side, &to);
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return false };
        if translating.was_asked_for(&text) || translating.is_last {
            return translating.was_asked_for(&text);
        }
        let keep = std::mem::take(&mut translating.keep);
        translating.is_last = !keep.is_empty() || translating.first.is_some();
        let every_line = self.every_line && !translating.is_last && translating.every == Every::Not;
        let job = Translate { line_id, text, from, to, keep, again: translating.is_last, every_line, said_by, said_to };
        let until = match every_line {
            true if translating.is_extra => translating.until.unwrap_or(until),
            true => self.now.steady_ms + self.every_line_ms + ON_THE_WAY_MS,
            false => until,
        };
        if every_line {
            translating.every = Every::Asked;
            translating.answers = Answers { more: true, ..Answers::default() };
            translating.late = Some((job.text.clone(), late));
            self.counts.every_line.asked += 1;
        }
        translating.asked = Some((job.clone(), until));
        self.hand_out(Job::Translate(job));
        true
    }

    /// Whether the one who says a line of this side and the one it is said to are a woman or a man, as far as our user has said it. English
    /// has no such forms, so nothing of it leaves this computer for a translation into it.
    fn spoken_in(&self, side: Side, to: &str) -> [Option<SpokenAs>; 2] {
        if is_same_language("en", to) {
            return [None, None];
        }
        let (me, them) = (self.spoken_to.me, self.them_spoken_to());
        match side {
            Side::Me => [me, them],
            Side::Them => [them, me],
            _ => [None, None],
        }
    }

    /// Nobody of another file. Of this one, which our user picked, it is the person whose very name the call has, also when nobody else is in
    /// it: another caller is somebody else. A call that names nobody is with the one person of the file, when that one has a name: whoever
    /// stands there as a number is not another number. With more people nobody can tell.
    fn them_spoken_to(&self) -> Option<SpokenAs> {
        let said = &self.spoken_to;
        if said.file_id.is_none() || said.file_id != self.state.file_id {
            return None;
        }
        let name = self.state.sides.them.name.as_deref().unwrap_or_default();
        let person = said.people.iter().find(|person| is_same_name(&person.name, name)).or(match said.people.as_slice() {
            [only] if names_nobody(name) && !names_nobody(&only.name) => Some(only),
            _ => None,
        });
        person.and_then(|person| person.spoken_to_as)
    }

    /// The relay is back: what it was asked for may be lost, so the same job goes out once more.
    pub(super) fn ask_model_again(&mut self, i: usize) {
        let asked = self.lines[i].work.as_ref().and_then(|work| work.translating.asked.as_ref());
        if let Some((job, _)) = asked.cloned() {
            return self.hand_out(Job::Translate(job));
        }
        let owed = self.lines[i].work.as_mut().and_then(|work| work.translating.owed.take());
        if owed.is_some() && self.lines[i].trust == Trust::Model {
            self.ask_another(i);
        }
    }

    /// The translation inside `line.settled`. `changed`: ear 2's words were taken, so the old one is about other words.
    pub(super) fn translate_settled(&mut self, i: usize, line: &mut Line, changed: bool) {
        let Some(before) = line.translation.clone() else { return };
        let plain = Entry::plain_line(line, &[]);
        if !changed {
            match self.verdict(i, &plain, &before.lang) {
                Some(Verdict::Take(who)) => {
                    let Some(text) = self.take_every(i, &plain, &before.lang, who) else { return };
                    self.offer(i, line, &[], &text, Translator::Second);
                    return;
                }
                Some(Verdict::Mark(who)) => {
                    self.mark_every(i, line, &[], who);
                    return;
                }
                // Ear 1's own one is looked at instead, as if nobody had been asked.
                Some(Verdict::Own | Verdict::Nothing) => {
                    self.counts.every_line.refused += 1;
                    if let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) {
                        translating.close_every();
                        translating.ready = translating.own.clone().map(|own| (own, Translator::Ear1));
                    }
                }
                Some(Verdict::Wait) | None => {}
            }
        }
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        if !changed && translating.is_held() {
            let stable = at(&before.text, [0, before.stable.unwrap_or(0)]).unwrap_or_default();
            let text = translating.own.clone().filter(|own| own.starts_with(stable)).unwrap_or_else(|| before.text.clone());
            let fit = self.compare(&plain, &text, &before.lang, None);
            Self::write_translation(line, &[], &text, fit, TranslationState::Moving, false);
            return;
        }
        let ready = translating.ready.take();
        if changed {
            let ended_at = self.ended(i);
            let translating = &mut self.lines[i].work_from(ended_at).translating;
            translating.start_again();
            translating.until = Some(ended_at + limit::TRANSLATED_AGAIN);
            if before.text.is_empty() && before.state == TranslationState::Settled {
                return;
            }
            let ready = self.ready(&plain, &before.lang);
            if ready.is_some_and(|text| self.offer(i, line, &[], &text, Translator::Ear1)) {
                return;
            }
        } else {
            let first = translating.first.clone().map(|first| (first.text, first.by));
            // One that was settled at the end of the line is looked at once more: the facts may be others now.
            let settled = (before.state == TranslationState::Settled && !before.text.is_empty()).then(|| (before.text.clone(), Translator::Ear1));
            let finished = ready.or(first).or(settled);
            if finished.is_some_and(|(text, by)| self.offer(i, line, &[], &text, by)) {
                return;
            }
        }
        // It is not whole yet, or it has a mistake and somebody else is asked.
        let fit = self.compare(&plain, &before.text, &before.lang, None);
        let state = if before.text.is_empty() { before.state } else { TranslationState::Moving };
        Self::write_translation(line, &[], &before.text, fit, state, false);
    }

    /// After `line.settled`: a line with other words needs another translation, and so does one whose translation does not fit so
    /// far.
    pub(super) fn ask_after_settled(&mut self, i: usize, changed: bool) {
        if self.lines[i].trust == Trust::Model {
            return self.ask_another(i);
        }
        let entry = &self.lines[i];
        let Some(translation) = entry.line.translation.as_ref().filter(|translation| translation.state == TranslationState::Moving) else { return };
        if entry.work.as_ref().is_some_and(|work| work.translating.is_held()) {
            return;
        }
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let is_wrong = entry.work.as_ref().is_some_and(|work| work.translating.first.is_some());
        if changed || is_wrong || !self.compare(&plain, &translation.text, &translation.lang, None).is_right() {
            self.ask_model(i, plain.shown.text);
        }
    }

    /// Takes a finished translation into the record: settled when everything fits, and otherwise only when there is nothing
    /// more to wait for. `false`: it has a mistake, and it is worth another try.
    fn offer(&mut self, i: usize, line: &mut Line, asked: &[Asked], text: &str, by: Translator) -> bool {
        let Some(before) = line.translation.clone() else { return true };
        let Some(translating) = self.lines[i].work.as_ref().map(|work| &work.translating) else { return true };
        let plain = Entry::plain_line(line, asked);
        let fit = self.compare_new(i, &plain, text, &before.lang, by);
        // The answer of a model that is still at work may be better than what ear 1 wrote.
        let is_waited_for = by == Translator::Ear1 && translating.asked.is_some();
        let is_worth_another = self.relay == Relay::On && by != Translator::Second && (!translating.is_last || is_waited_for);
        // The first one has to be sure, or somebody else is asked. What only may be right has to come from a second engine.
        let is_believed = match fit.words {
            Words::Certain => true,
            Words::Unproven => !is_worth_another,
            Words::Possible => !is_worth_another && !fit.is_alone,
            Words::Wrong => false,
        };
        let is_right = is_believed && fit.doubts.is_empty();
        let keeps_mark = (translating.was_marked || self.lines[i].trust.keeps_mark()) && has_two_of_a_kind(&plain);
        if !is_right && is_worth_another {
            if let Some(work) = &mut self.lines[i].work {
                work.translating.miss(text, &plain.shown.text, by, &fit);
            }
            // What is open about the line may be forgotten before the next answer comes.
            if before.state == TranslationState::Settled && self.lines[i].trust == Trust::Replaceable {
                self.lines[i].trust = Trust::Marked;
            }
            return false;
        }
        let (text, fit, trust) = if is_right && keeps_mark {
            // The first one stays when it is no worse: this one proves nothing, and nobody has to read it again.
            let first = translating.first.as_ref().filter(|first| first.mistakes == 0 && first.made_from == plain.shown.text);
            let first = first.map(|first| (first.text.clone(), self.compare_new(i, &plain, &first.text, &before.lang, first.by)));
            let (text, fit) = first.filter(|(_, at_first)| at_first.words <= fit.words).unwrap_or_else(|| (text.to_string(), fit));
            (text, Fit { is_kept: true, ..fit }, Trust::Kept)
        } else if is_right {
            (text.to_string(), fit, Trust::Right)
        } else if by != Translator::Ear1 && fit.words == Words::Wrong {
            let (text, fit) = self.doubted(i, &plain, &before.lang);
            (text, fit, Trust::Doubted)
        } else {
            let first = translating.first.as_ref().filter(|first| first.mistakes < fit.mistakes());
            let (text, fit, by) = match first {
                Some(first) => (first.text.clone(), self.compare_new(i, &plain, &first.text, &before.lang, first.by), first.by),
                None => (text.to_string(), fit, by),
            };
            (text, fit, if by == Translator::Second { Trust::Seconded } else { Trust::Marked })
        };
        let entry = &mut self.lines[i];
        entry.plain = Self::write_translation(line, asked, &text, fit, TranslationState::Settled, true);
        entry.trust = trust;
        if let Some(translating) = entry.work.as_mut().map(|work| &mut work.translating) {
            if matches!(trust, Trust::Right | Trust::Kept) {
                translating.asked.take_if(|(asked, _)| asked.text == plain.shown.text);
            }
            if trust != Trust::Doubted || translating.own.is_some() {
                translating.changed.clear();
            }
        }
        true
    }

    /// Nobody can believe what a model wrote. So what ear 1 wrote about these words stays, or what stands there, marked as a whole.
    fn doubted(&self, i: usize, plain: &Line, to: &str) -> (String, Fit) {
        let own = self.lines[i].work.as_ref().and_then(|work| work.translating.own.clone());
        let (text, fit) = match own {
            Some(own) => {
                let fit = self.compare(plain, &own, to, None);
                (own, fit)
            }
            None => self.compare_old(i, plain, to),
        };
        (text, Fit { is_doubted: true, ..fit })
    }

    /// Ear 1's own translation came after the end of its line. It goes under the line that has the words it was made from, and nowhere
    /// else: a line that was cut here has only some of them.
    pub(super) fn own_translation(&mut self, own: &OwnTranslation) {
        if self.waits_with_its_line(own) {
            return;
        }
        let Some((i, heard)) = self.with_words(own.side, own.ear_line, &own.made_from) else {
            self.counts.late += 1;
            return;
        };
        if own.part && self.relay == Relay::On {
            // A part never stands there as the whole translation. The line is finished, so somebody translates all of it.
            let entry = &self.lines[i];
            let is_held = entry.work.as_ref().is_some_and(|work| work.translating.is_held());
            if !is_held && entry.line.translation.as_ref().is_some_and(|translation| translation.state == TranslationState::Moving) {
                self.ask_model(i, Entry::plain_line(&entry.line, &entry.asked).shown.text);
            }
            return;
        }
        self.finished_translation(i, &own.text, &heard, Translator::Ear1);
    }

    /// The answer of a model came.
    pub(super) fn translation(&mut self, translated: &Translated) {
        if translated.every_line {
            self.every_answer(translated);
            return;
        }
        let whose = self.by_id.get(&translated.line_id).and_then(|&i| {
            let by = match &self.lines[i].work {
                Some(work) => work.translating.whose(translated),
                None => Translating::default().whose(translated),
            };
            Some((i, by?))
        });
        match whose {
            Some((i, by)) => {
                self.finished_translation(i, &translated.text, &translated.made_from, by);
                let translating = self.lines[i].work.as_mut().map(|work| &mut work.translating);
                if let Some(translating) = translating.filter(|now| by == Translator::Model && now.answered.is_some()) {
                    translating.answered_by.clone_from(&translated.by);
                }
            }
            None => self.counts.late += 1,
        }
    }

    /// Nobody translates this line: what waits for it ends now, and not at its limit.
    pub(super) fn not_translated(&mut self, said: &NotTranslated) {
        if said.every_line {
            match self.asked_every(&said.line_id, said.made_from.as_deref().unwrap_or_default()) {
                Some(i) => self.no_more_of_every(i),
                None => {
                    self.counts.late += 1;
                    self.first_is_over(&said.line_id, said.made_from.as_deref().unwrap_or_default());
                }
            }
            return;
        }
        let now = self.now.steady_ms;
        let work = self.by_id.get(&said.line_id).copied().and_then(|i| self.lines[i].work.as_mut());
        let is_asked = |translating: &&mut Translating| translating.asked.as_ref().is_some_and(|(job, _)| !job.every_line);
        let Some(translating) = work.map(|work| &mut work.translating).filter(is_asked) else {
            self.counts.late += 1;
            return;
        };
        translating.asked = None;
        translating.is_last = true;
        translating.until = translating.until.map(|until| until.min(now));
        if let Some(pending) = &mut translating.pending {
            pending.until = now;
        }
    }

    // ---- the model that translates every line

    /// Whether it is asked for this line although nobody has found a mistake. Nobody has to be asked for a "yes".
    fn asks_for_every(&self, line: &Line, to: &str) -> bool {
        self.every_line && self.relay == Relay::On && !line.echo && !line.shown.text.is_empty() && self.ready(line, to).is_none()
    }

    /// How much of ear 1's live translation is told to be fixed. Nothing while a model translates every line: all of it may still be
    /// exchanged. What a reader was told before the switch came on stays.
    pub(super) fn fixed_of(&self, told: Option<usize>, live: Option<usize>) -> Option<usize> {
        live.filter(|_| told.is_some() || !(self.every_line && self.relay == Relay::On))
    }

    /// The line for which it was asked with these words, while nothing has come.
    fn asked_every(&self, line_id: &str, made_from: &str) -> Option<usize> {
        let i = *self.by_id.get(line_id)?;
        let (job, _) = self.lines[i].work.as_ref()?.translating.asked.as_ref()?;
        (job.every_line && job.text == tidy(made_from)).then_some(i)
    }

    /// Its answer. One for older words finds no question any more, and one that comes too late may still be better than a mark.
    fn every_answer(&mut self, said: &Translated) {
        let (text, made_from) = (tidy(&said.text), tidy(&said.made_from));
        let Some(i) = self.asked_every(&said.line_id, &said.made_from) else {
            if !self.late_answer(said, &text, &made_from) {
                self.counts.late += 1;
                if !said.stands_in {
                    self.first_is_over(&said.line_id, &said.made_from);
                }
            }
            return;
        };
        let is_one = self.is_translation(i, &made_from, &text);
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        translating.answers.more = said.more;
        if is_one {
            translating.answers.texts[usize::from(said.stands_in)] = Some((text, said.by.clone()));
        }
        self.look_at_every(i);
    }

    /// Nothing more comes for this job. What is there already counts.
    fn no_more_of_every(&mut self, i: usize) {
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        translating.answers.more = false;
        if translating.answers.are_none() {
            self.counts.every_line.nobody += 1;
            self.end_every(i);
        } else {
            self.look_at_every(i);
        }
    }

    /// Whether anybody may read it, with a mark or without.
    fn is_translation(&self, i: usize, made_from: &str, text: &str) -> bool {
        let line = &self.lines[i].line;
        let to = line.translation.as_ref().map_or("", |translation| &translation.lang);
        units(text) <= MOST_UNITS && !madad_translate::is_no_translation(made_from, text, &self.lang_of(line), to)
    }

    /// What this text may be for the line. Alone it has to be right in everything, and beside ear 1's own one nothing in it may be wrong for
    /// sure. When both look right and share only a few words, it is taken: of 600 lines of invented calls that were 12, and in none of
    /// them ear 1 had the better one (tests/hard_lines.rs has some of them). Two amounts can change places, and nobody sees it: then a
    /// right one of ear 1 stays, unless they stand in the same places there. Who gives and who gets can change places too, "we were paid" and
    /// "we paid": where the two say the opposite nobody knows which one is right, and the mark says so.
    fn worth(&self, i: usize, plain: &Line, to: &str, text: &str) -> Worth {
        let own = self.is_own_right(i, plain, to);
        let live = self.lines[i].work.as_ref().and_then(|work| work.translating.live_for(Translator::Model));
        let beside = self.compare(plain, text, to, live);
        let has_two = has_two_of_a_kind(plain);
        let translating = self.lines[i].work.as_ref().map(|work| &work.translating);
        let own_text = translating.and_then(|translating| translating.own.as_ref());
        let is_in_same_places = |own: &String| madad_translate::is_in_same_places(own, text, to);
        let is_turned_round = |own: &String| madad_translate::turns_round(own, text, to);
        let has_amount = || plain.facts.iter().any(|fact| ["amount", "percent", "number"].contains(&fact.kind.as_str()));
        if !self.compare(plain, text, to, None).is_right() {
            Worth::Mark
        } else if has_two && own == Some(true) && !own_text.is_some_and(is_in_same_places) {
            Worth::Own
        } else if own == Some(true) && own_text.is_some_and(is_turned_round) {
            Worth::Mark
        } else if own.is_none() && (has_two || !beside.is_right() || has_amount() && madad_translate::says_who(text, to)) {
            // Beside half of ear 1's text nobody can say how much they share.
            Worth::Wait
        } else if beside.is_right() || beside.words == Words::Unproven {
            Worth::Take
        } else {
            Worth::Mark
        }
    }

    /// `None`: nobody was asked, or it is over. The first one that is right stands there. When none is, the first one of all does, with the
    /// mark.
    fn verdict(&self, i: usize, plain: &Line, to: &str) -> Option<Verdict> {
        let translating = self.lines[i].work.as_ref().map(|work| &work.translating).filter(|translating| translating.is_held())?;
        let Answers { texts, more, is_over } = &translating.answers;
        let mut marked = None;
        for (who, answer) in texts.iter().enumerate() {
            let Some((text, _)) = answer else {
                if *more && !is_over {
                    return Some(Verdict::Wait);
                }
                continue;
            };
            match self.worth(i, plain, to, text) {
                Worth::Take => return Some(Verdict::Take(who)),
                Worth::Own => return Some(Verdict::Own),
                Worth::Wait if !is_over => return Some(Verdict::Wait),
                Worth::Wait if !has_two_of_a_kind(plain) => return Some(Verdict::Take(who)),
                Worth::Wait | Worth::Mark => marked = marked.or(Some(who)),
            }
        }
        Some(match marked {
            Some(who) => Verdict::Mark(who),
            None if *more && !is_over => Verdict::Wait,
            None => Verdict::Nothing,
        })
    }

    /// Whether ear 1's whole translation is right. `None`: there is none yet.
    fn is_own_right(&self, i: usize, plain: &Line, to: &str) -> Option<bool> {
        let own = self.lines[i].work.as_ref()?.translating.own.as_ref()?;
        Some(self.compare(plain, own, to, None).is_right())
    }

    /// This model's text takes its place. It was held against everything already, so nobody else has to be asked: it counts like a second
    /// one, and like after any second one two of a kind keep their mark when ear 1 had a mistake.
    fn take_every(&mut self, i: usize, plain: &Line, to: &str, who: usize) -> Option<String> {
        let is_own_wrong = self.is_own_right(i, plain, to) == Some(false);
        let translating = self.lines[i].work.as_mut().map(|work| &mut work.translating)?;
        let (text, _) = translating.answers.texts[who].clone()?;
        translating.close_every();
        // The line is the first model's: while the other one only stands in for it, its answer is still waited for.
        translating.late.take_if(|_| who == 0);
        translating.was_marked |= is_own_wrong;
        self.counts.every_line.taken += 1;
        self.counts.every_line.stood_in += who as u64;
        Some(text)
    }

    /// This model's text takes its place with the mark. Of 800 hard lines our check did not like 221, and at least 151 of them were right:
    /// ear 1's one was wrong more often (28 December 2026).
    fn mark_every(&mut self, i: usize, line: &mut Line, asked: &[Asked], who: usize) {
        self.write_marked(i, line, asked, who);
        self.counts.every_line.marked += 1;
        self.counts.every_line.stood_in += who as u64;
    }

    fn write_marked(&mut self, i: usize, line: &mut Line, asked: &[Asked], who: usize) {
        let plain = Entry::plain_line(line, asked);
        let Some(to) = line.translation.as_ref().map(|translation| translation.lang.clone()) else { return };
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        let Some((text, by)) = translating.answers.texts[who].clone() else { return };
        translating.close_every();
        translating.changed.clear();
        // Another try is another opinion only when another model writes it.
        (translating.answered, translating.answered_by) = (Some(text.clone()), by);
        let fit = self.compare_new(i, &plain, &text, &to, Translator::Model);
        if let Some(work) = &mut self.lines[i].work {
            work.translating.miss(&text, &plain.shown.text, Translator::Model, &fit);
        }
        let fit = self.compare(&plain, &text, &to, None);
        let fit = Fit { is_alone: fit.words == Words::Possible, ..fit }.with_a_mark();
        self.lines[i].plain = Self::write_translation(line, asked, &text, fit, TranslationState::Settled, true);
        self.lines[i].trust = Trust::Model;
    }

    /// The model's text stands there with a mark. When ear 1 has no right one either, and no second model has written one, the engine for
    /// doubtful lines is asked, as it is without the switch.
    /// Not while the first model is still at work on a line in which the other one stood in: its answer is there sooner, and the line would
    /// change a second time.
    fn ask_another(&mut self, i: usize) {
        let entry = &self.lines[i];
        if self.stood_in(i).is_some() && entry.work.as_ref().is_some_and(|work| work.translating.answers.more && work.translating.late.is_some()) {
            return;
        }
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let Some(to) = entry.line.translation.as_ref().map(|translation| translation.lang.clone()) else { return };
        let Some(translating) = entry.work.as_ref().map(|work| &work.translating) else { return };
        let is_alone = translating.answers.texts.iter().flatten().count() < 2;
        if is_alone && self.is_own_right(i, &plain, &to) != Some(true) {
            self.ask_model(i, plain.shown.text);
        }
    }

    fn look_at_every(&mut self, i: usize) {
        let entry = &self.lines[i];
        if !entry.work.as_ref().is_some_and(|work| work.translating.is_extra) {
            return self.look_at_new_words(i);
        }
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let (is_settled, to) = (entry.phase == Phase::Settled, entry.line.translation.as_ref().map(|translation| translation.lang.clone()));
        let Some(to) = to else { return };
        match self.verdict(i, &plain, &to) {
            Some(Verdict::Own | Verdict::Nothing) => {
                self.counts.every_line.refused += 1;
                self.end_every(i);
            }
            // Before the line is settled nothing in it moves.
            Some(Verdict::Take(who)) if is_settled => {
                if let Some(text) = self.take_every(i, &plain, &to, who) {
                    self.take_translation(i, &text, Translator::Second, plain.shown.text);
                }
            }
            Some(Verdict::Mark(who)) if is_settled => {
                let (mut line, asked) = (self.lines[i].line.clone(), self.lines[i].asked.clone());
                self.mark_every(i, &mut line, &asked, who);
                self.track(i);
                self.send_line(i, "line.translation", line, About::default());
                self.ask_another(i);
            }
            _ => {}
        }
    }

    /// The words of the line have changed since ear 1 wrote its translation: this is the first try for them, like any other. The second
    /// model stands in only when nothing comes of the first.
    fn look_at_new_words(&mut self, i: usize) {
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        let is_waiting = translating.answers.more && !translating.answers.is_over;
        let who = match &translating.answers.texts {
            [Some(_), _] => 0,
            [None, Some(_)] if !is_waiting => 1,
            [None, None] if !is_waiting => {
                self.counts.every_line.refused += 1;
                return self.end_every(i);
            }
            _ => return,
        };
        let made_from = translating.asked.as_ref().map(|(job, _)| job.text.clone());
        let (Some((text, by)), Some(made_from)) = (translating.answers.texts[who].clone(), made_from) else { return };
        translating.every = Every::Over;
        self.finished_translation(i, &text, &made_from, Translator::Model);
        let translating = self.lines[i].work.as_mut().map(|work| &mut work.translating);
        let is_refused = translating.as_ref().is_some_and(|now| now.first.is_some());
        self.counts.every_line.refused += u64::from(is_refused);
        self.counts.every_line.taken += u64::from(!is_refused);
        self.counts.every_line.stood_in += if is_refused { 0 } else { who as u64 };
        if let Some(translating) = translating.filter(|now| now.answered.is_some()) {
            translating.answered_by = by;
        }
    }

    /// Nothing comes any more from the first model, whose line has the text of the other one: when that has a mark, a third one is asked now.
    fn first_is_over(&mut self, line_id: &str, made_from: &str) {
        let Some(i) = self.by_id.get(line_id).copied() else { return };
        let late = self.lines[i].work.as_mut().and_then(|work| work.translating.late.take_if(|(words, _)| *words == tidy(made_from)));
        if late.is_some() && self.lines[i].trust == Trust::Model {
            self.ask_another(i);
        }
    }

    /// The text of the one that stood in has a mark, and nobody was asked about it yet, because the first model may still answer.
    fn owes_another(&self, i: usize) -> bool {
        let is_waiting = self.lines[i].work.as_ref().is_some_and(|work| work.translating.late.is_some() && work.translating.asked.is_none());
        is_waiting && self.lines[i].trust == Trust::Model && self.stood_in(i).is_some()
    }

    /// The text of the model that stood in, when it stands there and the first one, whose line it is, has not answered yet.
    fn stood_in(&self, i: usize) -> Option<&str> {
        let entry = &self.lines[i];
        match &entry.work.as_ref()?.translating.answers.texts {
            [None, Some((text, _))] => Some(text.as_str()).filter(|text| *text == entry.plain_translation()),
            _ => None,
        }
    }

    /// An answer after the time of its line. A right one takes the place of one that has a mark or is not whole. The first model also takes its
    /// line back from the one that stood in for it: from a good text only with one that is right as well, and from one with a mark with
    /// whatever it has, as if both had been in time. When our user has decided about something in the line, only a right one still takes the
    /// place of a mark. All of that once: after it nobody is waited for. `false`: nobody can use it.
    fn late_answer(&mut self, said: &Translated, text: &str, made_from: &str) -> bool {
        let Some(i) = self.by_id.get(&said.line_id).copied() else { return false };
        let entry = &self.lines[i];
        let is_asked = entry.work.as_ref().and_then(|work| work.translating.late.as_ref()).is_some_and(|(words, until)| words == made_from && self.now.steady_ms <= *until);
        let is_good = matches!(entry.trust, Trust::Right | Trust::Kept);
        let stood_in = self.stood_in(i).filter(|_| !said.stands_in && entry.picked.is_empty()).map(str::to_string);
        let is_open = entry.phase == Phase::Settled && (!is_good || stood_in.is_some());
        let is_third_asked = entry.work.as_ref().is_some_and(|work| work.translating.asked.is_some());
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let Some(to) = entry.line.translation.as_ref().map(|translation| translation.lang.clone()) else { return false };
        if !is_asked || !is_open || plain.shown.text != made_from || !self.is_translation(i, made_from, text) {
            return false;
        }
        let is_right = match self.worth(i, &plain, &to, text) {
            Worth::Take => true,
            Worth::Wait => !has_two_of_a_kind(&plain),
            Worth::Mark | Worth::Own => false,
        };
        // Beside what ear 1 wrote it may still get a mark, and a good text never gives way to that.
        let has_mark = || {
            let fit = self.compare_new(i, &plain, text, &to, Translator::Second);
            fit.words == Words::Wrong || !fit.doubts.is_empty()
        };
        // Of two good ones that say the opposite about who pays, nobody knows which one is right: the mark says so.
        let is_opposite = is_good && stood_in.as_ref().is_some_and(|other| madad_translate::turns_round(other, text, &to));
        let marked = match is_right {
            true if is_opposite => Some(1),
            true if is_good && has_mark() => return false,
            true => None,
            // A third one is asked already after a break of the relay: with one more mark in between, the line would change twice.
            false if stood_in.is_some() && !is_good && !is_third_asked => Some(0),
            false => return false,
        };
        if let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) {
            (translating.late, translating.asked, translating.owed, translating.answers.more) = (None, None, None, false);
            translating.answers.texts[usize::from(said.stands_in)] = Some((text.to_string(), said.by.clone()));
        }
        self.counts.every_line.after += 1;
        match marked {
            Some(who) => {
                let (mut line, asked) = (self.lines[i].line.clone(), self.lines[i].asked.clone());
                self.write_marked(i, &mut line, &asked, who);
                self.track(i);
                self.send_line(i, "line.translation", line, About::default());
            }
            None => self.take_translation(i, text, Translator::Second, plain.shown.text),
        }
        true
    }

    /// Ear 1's whole translation came while the model is at work. It is shown, but nobody is told that it stays.
    fn hold_own(&mut self, i: usize, text: &str) {
        self.look_at_every(i);
        let entry = &self.lines[i];
        let is_held = entry.work.as_ref().is_some_and(|work| work.translating.is_held());
        let Some(before) = entry.line.translation.as_ref().filter(|_| is_held && entry.phase == Phase::Settled) else { return };
        if before.text == text || !text.starts_with(at(&before.text, [0, before.stable.unwrap_or(0)]).unwrap_or_default()) {
            return;
        }
        let (mut line, asked) = (entry.line.clone(), entry.asked.clone());
        let fit = self.compare(&Entry::plain_line(&line, &asked), text, &before.lang, None);
        self.lines[i].plain = Self::write_translation(&mut line, &asked, text, fit, TranslationState::Moving, false);
        self.send_line(i, "line.translation", line, About::default());
    }

    /// Nobody waits for it any more: the relay is away, or the call is over. An answer that is there counts as at the end of its time.
    pub(super) fn leave_every(&mut self, i: usize) {
        let (now, is_owed) = (self.now.steady_ms, self.owes_another(i));
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        if is_owed || translating.owed.is_some() {
            // Its answer may be lost with the connection. A third one is asked when the relay is back.
            translating.answers.more = false;
            translating.owed.get_or_insert(now + ANSWER_MS);
            return;
        }
        translating.late = None;
        if !translating.is_held() {
            return;
        }
        translating.answers.is_over = true;
        self.no_more_of_every(i);
    }

    /// Nothing comes of it, or nothing that may stand there. From here on all goes as it does without it.
    fn end_every(&mut self, i: usize) {
        let entry = &self.lines[i];
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let is_final = entry.phase == Phase::Final;
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        let asked = translating.asked.take_if(|(job, _)| job.every_line);
        let was_extra = translating.is_extra;
        translating.close_every();
        if !was_extra {
            let pending = translating.pending.as_ref().map(|pending| pending.made_from.as_str());
            let words = asked.map(|(job, _)| job.text).filter(|text| *text == plain.shown.text || pending == Some(text.as_str()));
            if let Some(words) = words {
                self.ask_model(i, words);
            }
            return;
        }
        match translating.own.clone() {
            Some(own) if is_final => self.wait_for_settled(i, &plain, own, Translator::Ear1),
            Some(own) => self.take_translation(i, &own, Translator::Ear1, plain.shown.text),
            None if is_final => self.ask_for_translation(i),
            None => self.ask_after_settled(i, false),
        }
    }

    fn finished_translation(&mut self, i: usize, text: &str, made_from: &str, by: Translator) {
        let text = tidy(text);
        let entry = &self.lines[i];
        if matches!(entry.phase, Phase::Speaking | Phase::Gone) || entry.line.translation.is_none() {
            self.counts.late += 1;
            return;
        }
        if text.is_empty() || units(&text) > MOST_UNITS {
            self.counts.unreadable += 1;
            return;
        }
        let made_from = tidy(made_from);
        // A settled translation that is right stays: nobody wants words to change that he has read.
        let is_done = matches!(entry.trust, Trust::Right | Trust::Kept) && entry.line.translation.as_ref().is_some_and(|now| now.state == TranslationState::Settled && !now.text.is_empty());
        let pending = entry.work.as_ref().and_then(|work| work.translating.pending.as_ref());
        if pending.is_some_and(|pending| pending.made_from == made_from) {
            self.job_done(i, &text, &made_from, by);
            self.release(i, Some((text, by)));
            return;
        }
        if is_done && pending.is_none() {
            return;
        }
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let heard = entry.line.heard.as_ref().map_or("", |heard| heard.text.as_str());
        let are_ear1s = plain.shown.from == crate::record::Ear::Ear1 && !plain.shown.corrected;
        if made_from != plain.shown.text && !(are_ear1s && made_from == heard) {
            self.counts.old_text += 1;
            return;
        }
        // A model's text that stands there with its mark gives way only to one of another model that has no mistake.
        let is_models = entry.trust == Trust::Model && {
            let to = entry.line.translation.as_ref().map_or("", |translation| &translation.lang);
            let fit = self.compare_new(i, &plain, &text, to, by);
            by == Translator::Ear1 || fit.words == Words::Wrong || fit.is_alone || !fit.doubts.is_empty()
        };
        let ended_at = self.ended(i);
        let is_held = self.lines[i].work_from(ended_at).translating.is_held();
        self.job_done(i, &text, &made_from, by);
        if is_models {
            return;
        }
        if by == Translator::Ear1 && is_held {
            self.hold_own(i, &text);
            return;
        }
        if self.lines[i].phase == Phase::Final {
            self.wait_for_settled(i, &plain, text, by);
        } else {
            self.take_translation(i, &text, by, plain.shown.text);
        }
    }

    /// The job of a model is done, so another one can be asked.
    fn job_done(&mut self, i: usize, text: &str, made_from: &str, by: Translator) {
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        match by {
            Translator::Ear1 => translating.own = Some(text.to_string()),
            Translator::Model => translating.answered = Some(text.to_string()),
            Translator::Second => {}
        }
        if by != Translator::Ear1 {
            translating.asked.take_if(|(asked, _)| asked.text == made_from);
        }
    }

    /// It is shown with `line.settled`. When ear 1's own one does not fit, a model is asked now and not only then.
    fn wait_for_settled(&mut self, i: usize, plain: &Line, text: String, by: Translator) {
        let Some(to) = self.lines[i].line.translation.as_ref().map(|translation| translation.lang.clone()) else { return };
        let fit = (by == Translator::Ear1).then(|| self.compare(plain, &text, &to, None)).filter(|fit| !fit.is_right());
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        let Some(fit) = fit else {
            translating.ready = Some((text, by));
            return;
        };
        translating.miss(&text, &plain.shown.text, by, &fit);
        if translating.ready.is_none() {
            self.ask_model(i, plain.shown.text.clone());
        }
    }

    fn take_translation(&mut self, i: usize, text: &str, by: Translator, made_from: String) {
        let mut line = self.lines[i].line.clone();
        let asked = self.lines[i].asked.clone();
        if !self.offer(i, &mut line, &asked, text, by) {
            self.ask_model(i, made_from);
            return;
        }
        self.track(i);
        if line != self.lines[i].line {
            self.send_line(i, "line.translation", line, About::default());
        }
    }

    /// The time for the translation is over.
    pub(super) fn end_translation(&mut self, i: usize) {
        let now = self.now.steady_ms;
        let entry = &self.lines[i];
        let Some(work) = entry.work.as_deref() else { return };
        if work.translating.pending.as_ref().is_some_and(|pending| pending.until <= now) {
            self.release(i, None);
            return;
        }
        let is_over = work.translating.until.is_some_and(|until| until <= now);
        let is_late = work.translating.asked.as_ref().is_some_and(|(job, until)| job.every_line && *until <= now);
        if is_late || (is_over && work.translating.is_held()) {
            let translating = self.lines[i].work.as_mut().map(|work| &mut work.translating);
            let is_nothing_there = translating.is_none_or(|translating| {
                translating.answers.is_over = true;
                translating.answers.are_none()
            });
            if is_nothing_there {
                self.counts.every_line.late += 1;
                self.end_every(i);
            } else {
                self.look_at_every(i);
            }
        }
        let mut late = None;
        if let Some(work) = &mut self.lines[i].work {
            work.translating.asked.take_if(|(_, until)| *until <= now);
            work.translating.owed.take_if(|until| *until <= now);
            late = work.translating.late.take_if(|(_, until)| *until <= now);
        }
        if late.is_some() && self.lines[i].trust == Trust::Model {
            self.ask_another(i);
        }
        if is_over {
            self.settle_translation(i, false);
            self.ask_for_whole(i);
        }
    }

    /// The time is over and nobody has said that the translation is whole: a model writes one, and it takes its place.
    fn ask_for_whole(&mut self, i: usize) {
        let entry = &self.lines[i];
        let is_whole = entry.work.as_ref().is_none_or(|work| work.translating.first.is_some() || work.translating.own.is_some());
        let is_there = entry.line.translation.as_ref().is_some_and(|now| now.state == TranslationState::Settled && !now.text.is_empty());
        if !is_whole && is_there && matches!(entry.trust, Trust::Replaceable | Trust::Marked) {
            self.ask_model(i, Entry::plain_line(&entry.line, &entry.asked).shown.text);
        }
    }

    /// Settles a translation that is still moving, with what is there. `for_good`: the call is over.
    pub(super) fn settle_translation(&mut self, i: usize, for_good: bool) {
        if let Some(work) = self.lines[i].work.as_mut().filter(|_| for_good) {
            (work.translating.late, work.translating.owed) = (None, None);
        }
        let entry = &self.lines[i];
        let Some(translation) = entry.line.translation.as_ref().filter(|translation| translation.state == TranslationState::Moving) else { return };
        let Some(work) = entry.work.as_deref().filter(|_| entry.phase == Phase::Settled) else { return };
        let to = &translation.lang;
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        // Nobody else has answered, so the first one has to do, if anybody can believe it. What only may be right gets the mark.
        let first = work.translating.first.as_ref().map(|first| {
            let fit = self.compare_new(i, &plain, &first.text, to, first.by);
            match first.by != Translator::Ear1 && fit.words == Words::Wrong {
                true => self.doubted(i, &plain, to),
                false => (first.text.clone(), fit),
            }
        });
        let is_another = first.is_some();
        let (text, fit) = first.unwrap_or_else(|| self.compare_old(i, &plain, to));
        let latest = work.ended_at + limit::HELD;
        if text.is_empty() && !for_good && latest > self.now.steady_ms {
            // There is nothing to show yet. A late translation is better than none, so this one may still come.
            if let Some(work) = &mut self.lines[i].work {
                work.translating.until = Some(latest);
            }
            return;
        }
        let trust = match fit.is_doubted {
            true => Trust::Doubted,
            false if work.translating.was_marked || entry.trust.keeps_mark() => Trust::Marked,
            false => Trust::Replaceable,
        };
        let mut line = entry.line.clone();
        let asked = entry.asked.clone();
        let entry = &mut self.lines[i];
        entry.plain = Self::write_translation(&mut line, &asked, &text, fit, TranslationState::Settled, false);
        entry.trust = trust;
        if let Some(work) = entry.work.as_mut().filter(|_| is_another && trust != Trust::Doubted) {
            work.translating.changed.clear();
        }
        self.send_line(i, "line.translation", line, About::default());
    }

    /// The translation of a line in which only the state of its facts changes: the same words, with other marks.
    pub(super) fn translate_same(&mut self, i: usize, line: &mut Line, asked: &[Asked]) {
        let Some(before) = line.translation.clone().filter(|_| !self.lines[i].plain_translation().is_empty()) else { return };
        let (text, fit) = self.compare_old(i, &Entry::plain_line(line, asked), &before.lang);
        self.lines[i].plain = Self::write_translation(line, asked, &text, fit, before.state, false);
    }

    /// The names came after these lines. A settled translation that has another name in it gets its mark now, and somebody else
    /// is asked for a better one. Marks are only added here, also beside those of a number, and only in the newest lines: the list
    /// comes soon after the file.
    pub(super) fn hold_against_new_names(&mut self) {
        const MOST: usize = 60;
        for i in self.lines.len().saturating_sub(MOST)..self.lines.len() {
            let entry = &self.lines[i];
            // A name that is wrong marks the whole text.
            let is_marked = |now: &Translation| is_marked_as_a_whole(now, &entry.line.facts, &self.voted);
            // One that keeps its mark says nothing by it about the name.
            let is_kept = entry.trust == Trust::Kept;
            let has_wrong_name = |now: &Translation| self.compare_old(i, &Entry::plain_line(&entry.line, &entry.asked), &now.lang).1.words == Words::Wrong;
            let is_known = |now: &Translation| if is_kept { !has_wrong_name(now) } else { is_marked(now) };
            let is_open = |now: &&Translation| now.state == TranslationState::Settled && !now.text.is_empty() && !is_known(now);
            let Some(before) = entry.line.translation.as_ref().filter(is_open).filter(|_| entry.phase == Phase::Settled) else { continue };
            let marks = before.doubt.clone();
            let (mut line, asked, plain) = (entry.line.clone(), entry.asked.clone(), entry.plain.clone());
            self.translate_same(i, &mut line, &asked);
            let facts = &line.facts;
            let Some(now) = line.translation.as_mut().filter(|now| is_marked_as_a_whole(now, facts, &self.voted)) else {
                self.lines[i].plain = plain;
                continue;
            };
            let gone: Vec<_> = marks.into_iter().filter(|mark| !now.doubt.contains(mark)).collect();
            now.doubt.extend(gone);
            let ended_at = self.passed(line.end_ms.unwrap_or(self.at_ms));
            let words = Entry::plain_line(&line, &asked).shown.text;
            self.lines[i].trust = Trust::Marked;
            self.lines[i].work_from(ended_at).translating.start_again();
            self.send_line(i, "line.translation", line, About::default());
            self.ask_model(i, words);
            self.track(i);
        }
    }

    /// The translation of a line in which this fact has other words now. `text`: a new one, when it is there.
    pub(super) fn translate_changed(&mut self, i: usize, line: &mut Line, asked: &[Asked], fact_id: &str, text: Option<(String, Translator)>) {
        let Some(before) = line.translation.clone() else { return };
        if before.text.is_empty() && before.state == TranslationState::Settled {
            return;
        }
        let ended_at = self.ended(i);
        let mut until = self.now.steady_ms + limit::TRANSLATED_AGAIN;
        if before.text.is_empty() {
            // Without a single word yet nothing of it is old: it has its time from the end of the line, and no more.
            until = until.min(ended_at + limit::HELD);
        }
        let can_ask = self.relay == Relay::On;
        let plain = Entry::plain_line(line, asked);
        let ready = || self.ready(&plain, &before.lang).map(|text| (text, Translator::Ear1));
        let text = text.or_else(ready);
        let translating = &mut self.lines[i].work_from(ended_at).translating;
        translating.own = None;
        translating.forget_every();
        if text.is_none() {
            translating.start_again();
        }
        translating.until = Some(until);
        if text.as_ref().is_some_and(|(text, by)| self.offer(i, line, asked, text, *by)) {
            return;
        }
        let (old, mut fit) = self.compare_old(i, &plain, &before.lang);
        let is_seen = fit.sees(&plain, fact_id);
        if !is_seen {
            // The old words may still stand there, and nobody can find them.
            fit.doubts.push(TranslationDoubt { at: [0, units(&old)], fact_id: Some(fact_id.to_string()) });
        }
        // Somebody else is asked because no check is certain about the new one. Until then it stands here all the same when it has
        // fewer mistakes than the old one, which is about other words: nobody reads the old number beside the new one.
        let new = text.and_then(|(text, by)| {
            let new = self.compare_new(i, &plain, &text, &before.lang, by);
            (new.words != Words::Wrong && (fit.is_doubted || new.mistakes() < fit.mistakes())).then_some((text, new))
        });
        let is_new = new.is_some();
        let (text, fit) = new.unwrap_or((old, fit));
        let is_right = fit.is_right() && before.state == TranslationState::Settled;
        let state = if is_right || !can_ask { TranslationState::Settled } else { TranslationState::Moving };
        let entry = &mut self.lines[i];
        entry.plain = Self::write_translation(line, asked, &text, fit, state, is_new);
        if is_new || (!is_right && matches!(entry.trust, Trust::Right | Trust::Kept | Trust::Seconded)) {
            entry.trust = if entry.trust.keeps_mark() { Trust::Marked } else { Trust::Replaceable };
        }
        let changed = &mut entry.work_from(ended_at).translating.changed;
        if is_new {
            changed.clear();
        } else if !is_seen {
            changed.push(fact_id.to_string());
        }
    }

    /// Asks for the translation of the words that a line will have.
    pub(super) fn ask_for_words(&mut self, i: usize, words: String) {
        if let Some(work) = &mut self.lines[i].work {
            work.translating.start_again();
        }
        self.ask_model(i, words);
    }

    /// Asks for the translation of the line as it is now.
    pub(super) fn ask_after_change(&mut self, i: usize) {
        let entry = &self.lines[i];
        if entry.line.translation.as_ref().is_some_and(|translation| translation.state == TranslationState::Moving) {
            let text = Entry::plain_line(&entry.line, &entry.asked).shown.text;
            self.ask_model(i, text);
        }
    }

    /// The translation of a line when these changes are in it, if it is certain without anybody: only a number changes in it, or
    /// nothing is left of it but a "yes".
    pub(super) fn swap(&self, i: usize, line: &Line, asked: &[Asked], fact_id: &str) -> Option<String> {
        let entry = &self.lines[i];
        let to = &entry.line.translation.as_ref()?.lang;
        let plain = Entry::plain_line(line, asked);
        if let Some(text) = self.ready(&plain, to) {
            return Some(text);
        }
        let old_line = Entry::plain_line(&entry.line, &entry.asked);
        let k = old_line.facts.iter().position(|fact| fact.id == fact_id)?;
        let (old, fit) = self.compare_old(i, &old_line, to);
        let before = old_line.facts.get(k)?;
        let now = plain.facts.iter().find(|fact| fact.id == fact_id)?;
        let text = tidy(&facts::swapped(&old, fit.places[k]?, before, now, to)?);
        let is_as_good = !fit.is_doubted && entry.work.as_ref().is_none_or(|work| work.translating.changed.is_empty());
        (is_as_good && self.compare(&plain, &text, to, None).is_right()).then_some(text)
    }

    /// Whether a new translation can be asked for when words change.
    pub(super) fn is_translated(&self, i: usize) -> bool {
        self.relay == Relay::On && self.lines[i].line.translation.as_ref().is_some_and(|translation| !translation.text.is_empty())
    }
}

#[cfg(test)]
mod tests {
    use madad_core::names::NameList;
    use serde_json::{Value, json};

    use super::Trusts;
    use crate::keeper::testing::Call;
    use crate::output::{Job, Translate};

    const TEXT: &str = "Good morning, let us begin.";
    const LIVE: &str = "صباح الخير";
    const FIRST: &str = "صباح الخير، لنبدأ.";
    const SECOND: &str = "صباح النور، هيا نبدأ.";

    fn yes(_: &str, _: Option<&str>, _: &str, _: &str, _: &str, _: &NameList) -> bool {
        true
    }

    fn no(_: &str, _: Option<&str>, _: &str, _: &str, _: &str, _: &NameList) -> bool {
        false
    }

    /// Only what a model wrote is held against ear 1's text.
    fn of_a_model(_: &str, live: Option<&str>, _: &str, _: &str, _: &str, _: &NameList) -> bool {
        live.is_some()
    }

    fn answer_of(says: bool) -> Trusts {
        if says { yes } else { no }
    }

    /// A settled line with ear 1's own live translation. The checks say this about every text.
    fn settled(certain: Trusts, believable: Trusts) -> Call {
        let mut call = Call::new();
        call.keeper.trust_with(certain, believable);
        let live = json!({"fixed": LIVE.split(' ').collect::<Vec<_>>()});
        call.put(1_500, "words", json!({"side": "them", "ear_line": 1_000, "start_ms": 1_000, "fixed": ["Good"], "lang": "en", "translation": live}));
        call.line(1_000, TEXT, json!([]));
        assert_eq!(call.newest("line.settled")["line"]["translation"]["state"], "moving");
        call
    }

    /// The same with the first answer of a model. `is_away`: before it comes, the relay goes.
    fn first_answer(certain: bool, believable: bool, is_away: bool) -> Call {
        let mut call = settled(answer_of(certain), answer_of(believable));
        if is_away {
            call.put(2_950, "relay", json!("away"));
        }
        answer(&mut call, 3_000, FIRST);
        call
    }

    fn answer(call: &mut Call, at: u64, text: &str) {
        call.put(at, "translation", json!({"line_id": "them-1", "made_from": TEXT, "text": text}));
    }

    /// The same from a relay that says whether it is the answer of the second job.
    fn answer_of_try(call: &mut Call, at: u64, text: &str, again: bool) {
        call.put(at, "translation", json!({"line_id": "them-1", "made_from": TEXT, "text": text, "again": again}));
    }

    fn answer_by(call: &mut Call, at: u64, text: &str, again: bool, by: Option<&str>) {
        call.put(at, "translation", json!({"line_id": "them-1", "made_from": TEXT, "text": text, "again": again, "by": by}));
    }

    fn own(call: &mut Call, at: u64) {
        call.put(at, "own_translation", json!({"side": "them", "ear_line": 1_000, "made_from": TEXT, "text": SECOND}));
    }

    /// The settled translation: its text, and whether all of it is marked.
    fn shown(call: &Call) -> (String, bool) {
        let translation = &call.newest("line.translation")["line"]["translation"];
        assert_eq!(translation["state"], "settled");
        let text = translation["text"].as_str().expect("a text").to_string();
        let whole = json!([{"at": all_of(&text)}]);
        (text, translation.get("doubt") == Some(&whole))
    }

    fn all_of(text: &str) -> Value {
        json!([0, text.encode_utf16().count()])
    }

    fn asked(call: &Call) -> Vec<&Translate> {
        call.jobs.iter().filter_map(|job| if let Job::Translate(job) = job { Some(job) } else { None }).collect()
    }

    /// Whether each request said that somebody has tried already.
    fn again(call: &Call) -> Vec<bool> {
        asked(call).iter().map(|job| job.again).collect()
    }

    #[test]
    fn a_first_answer_that_is_certain_is_shown_at_once() {
        let call = first_answer(true, false, false);
        assert_eq!((shown(&call), again(&call)), ((FIRST.to_string(), false), vec![]));
    }

    #[test]
    fn otherwise_a_second_engine_is_asked_and_its_answer_only_has_to_be_possible() {
        for (believable, wanted) in [(true, (SECOND, false)), (false, (LIVE, true))] {
            let mut call = first_answer(false, believable, false);
            // What ear 1 wrote while the line was spoken was not certain either.
            assert_eq!(again(&call), [false, true]);
            assert!(!call.kinds(0).contains(&"line.translation"), "nothing is shown yet");
            answer(&mut call, 3_100, SECOND);
            assert_eq!(shown(&call), (wanted.0.to_string(), wanted.1));
        }
    }

    #[test]
    fn without_a_second_engine_an_answer_that_is_only_possible_is_shown_with_a_mark() {
        for (believable, wanted) in [(true, (FIRST, true)), (false, (LIVE, true))] {
            // Nobody is there to ask.
            let call = first_answer(false, believable, true);
            assert_eq!((shown(&call), again(&call)), ((wanted.0.to_string(), wanted.1), vec![false]));
            // Or the second one says nothing until the time is over, or the call.
            let mut call = first_answer(false, believable, false);
            call.until(4_100);
            assert_eq!(shown(&call), (wanted.0.to_string(), wanted.1));
            let mut call = first_answer(false, believable, false);
            call.put(3_050, "call", json!({"state": "ended"}));
            assert_eq!(shown(&call), (wanted.0.to_string(), wanted.1));
        }
    }

    #[test]
    fn what_the_engine_that_hears_wrote_is_held_to_the_same_rules() {
        // Certain: it is shown at once.
        let mut call = settled(yes, no);
        own(&mut call, 2_950);
        assert_eq!((shown(&call), again(&call)), ((SECOND.to_string(), false), vec![]));
        // Not certain: a model that is asked may do better, and when nobody answers it stands there with a mark.
        for believable in [true, false] {
            for nobody in [None, Some("not_translated"), Some("relay"), Some("call")] {
                let mut call = settled(no, answer_of(believable));
                own(&mut call, 2_950);
                assert!(!call.kinds(0).contains(&"line.translation") && again(&call) == [false], "it waits for the model");
                let data = match nobody {
                    Some("relay") => json!("away"),
                    Some("call") => json!({"state": "ended"}),
                    _ => json!({"line_id": "them-1"}),
                };
                if let Some(name) = nobody {
                    call.put(3_000, name, data);
                }
                call.until(4_100);
                assert_eq!(shown(&call), (SECOND.to_string(), true), "{believable} {nobody:?}");
            }
        }
        let mut call = settled(of_a_model, no);
        own(&mut call, 2_950);
        answer(&mut call, 3_000, FIRST);
        assert_eq!((shown(&call), again(&call)), ((FIRST.to_string(), false), vec![false]));
    }

    /// The words are right as far as anybody can see, and only what ear 1 wrote while they were spoken is far from them.
    #[test]
    fn a_live_text_that_says_something_else_is_no_reason_for_a_mark() {
        fn but_for_live(_: &str, live: Option<&str>, _: &str, _: &str, _: &str, _: &NameList) -> bool {
            live.is_none()
        }
        for is_away in [true, false] {
            let mut call = settled(but_for_live, yes);
            if is_away {
                call.put(2_950, "relay", json!("away"));
            }
            answer_of_try(&mut call, 3_000, FIRST, false);
            call.until(4_100);
            assert_eq!(shown(&call), (FIRST.to_string(), false), "{is_away}");
        }
    }

    /// After a break the first job goes out twice. Its two answers are one opinion, whatever the relay says about them.
    #[test]
    fn the_first_engine_twice_is_no_second_engine() {
        for says_again in [true, false] {
            let first = |call: &mut Call, at: u64| match says_again {
                true => answer_of_try(call, at, FIRST, false),
                false => answer(call, at, FIRST),
            };
            let twice = || {
                let mut call = settled(no, yes);
                first(&mut call, 3_000);
                assert_eq!(again(&call), [false, true]);
                let (sent, due) = (call.sent.len(), call.keeper.next_ms());
                first(&mut call, 3_050);
                assert_eq!((call.sent.len(), call.keeper.next_ms(), call.keeper.counts().late), (sent, due, 1), "nothing changes, and the second one is waited for");
                call
            };
            // The second engine comes in time.
            let mut call = twice();
            answer_of_try(&mut call, 3_500, SECOND, true);
            assert_eq!((shown(&call), again(&call).len()), ((SECOND.to_string(), false), 2));
            // Or later: until then the first one stands there with a mark.
            let mut call = twice();
            call.until(4_100);
            assert_eq!(shown(&call), (FIRST.to_string(), true));
            first(&mut call, 4_200);
            assert_eq!((shown(&call), call.keeper.counts().late), ((FIRST.to_string(), true), 2));
            answer_of_try(&mut call, 5_000, SECOND, true);
            assert_eq!(shown(&call), (SECOND.to_string(), false));
            // Two engines that write the same.
            let mut call = twice();
            answer_of_try(&mut call, 3_500, FIRST, true);
            assert_eq!(shown(&call), (FIRST.to_string(), false));
        }
    }

    /// The first try and the second one may be set to the same engine. Its two answers are one opinion: what only may be right keeps its
    /// mark, also when it wrote the same twice. The relay says who wrote each.
    #[test]
    fn one_engine_that_is_asked_for_both_tries_is_no_second_opinion() {
        let play = |first: &str, second: &str, certain: Trusts| {
            let mut call = settled(certain, yes);
            answer_by(&mut call, 3_000, FIRST, false, Some(first));
            assert_eq!(again(&call), [false, true], "{first} {second}");
            answer_by(&mut call, 3_500, SECOND, true, Some(second));
            call.until(20_000);
            assert_eq!(again(&call).len(), 2, "{first} {second}: it was the last try");
            shown(&call)
        };
        assert_eq!(play("one", "two", no), (SECOND.to_string(), false));
        assert!(play("one", "one", no).1, "the same engine twice");
        // It says every fact now, and nothing in it looks different: that is seen by code, whoever wrote it.
        fn only_the_second(_: &str, _: Option<&str>, text: &str, _: &str, _: &str, _: &NameList) -> bool {
            text == SECOND
        }
        assert_eq!(play("one", "one", only_the_second), (SECOND.to_string(), false));
        // Ear 1's own one did not fit either. It is no model: the first one that is asked counts as the first try.
        for (second, is_marked) in [("two", false), ("one", true)] {
            let mut call = settled(no, yes);
            own(&mut call, 2_900);
            assert_eq!(again(&call), [false]);
            answer_by(&mut call, 3_000, FIRST, false, Some("one"));
            assert_eq!(again(&call), [false, true]);
            answer_by(&mut call, 3_500, FIRST, true, Some(second));
            call.until(20_000);
            assert_eq!(shown(&call), (FIRST.to_string(), is_marked), "{second}");
        }
    }

    /// Our user wants a word heard again, and the line keeps its words: what was found out about the translation stays true.
    #[test]
    fn what_two_engines_wrote_stays_without_a_mark_and_what_one_wrote_keeps_it() {
        for engines in ["a model", "two models", "ear 1"] {
            let mut call = settled(no, yes);
            if engines == "ear 1" {
                // Nobody can be asked while it comes, and later the line is finished.
                call.put(2_950, "relay", json!("away"));
                own(&mut call, 3_000);
                call.until(9_000);
                call.put(9_000, "relay", json!("on"));
            } else {
                answer_of_try(&mut call, 3_000, FIRST, false);
            }
            if engines == "two models" {
                answer_of_try(&mut call, 3_100, FIRST, true);
            }
            call.until(9_500);
            let (text, is_marked) = (if engines == "ear 1" { SECOND } else { FIRST }, engines != "two models");
            assert_eq!(shown(&call), (text.to_string(), is_marked), "{engines}");
            let data = json!({"line_id": "them-1", "at": [0, 4]});
            call.put(10_000, "command", json!({"command": "line.listen_again", "command_id": "k-1", "call": "c_1", "data": data}));
            let translation = &call.newest("fact.checking")["line"]["translation"];
            let mark = json!([{"at": all_of(text)}]);
            assert_eq!((&translation["text"], &translation["state"], translation.get("doubt")), (&json!(text), &json!("settled"), is_marked.then_some(&mark)), "{engines}");
        }
    }

    #[test]
    fn its_translation_goes_when_ear_2_heard_other_words() {
        let mut call = Call::new();
        call.put(2_100, "end", json!({"side": "them", "ear_line": 1_000, "start_ms": 1_000, "end_ms": 2_000, "text": "Good morning, let us bargain.", "lang": "en"}));
        let shown = json!({"text": TEXT, "from": "ear2"});
        let ear2 = json!({"ms": 900, "agrees": false});
        call.put(2_900, "settled", json!({"line_id": "them-1", "made_from": "Good morning, let us bargain.", "shown": shown, "ears": 1, "ear2": ear2, "facts": []}));
        call.put(3_000, "own_translation", json!({"side": "them", "ear_line": 1_000, "made_from": "Good morning, let us bargain.", "text": SECOND}));
        assert_eq!((call.keeper.counts().old_text, call.kinds(0).contains(&"line.translation")), (1, false));
    }

    // ---- after a change

    /// A settled line of the other side with its own translation, that fits.
    fn translated(text: &str, facts: Value, own: &str) -> Call {
        let mut call = Call::new();
        call.line(1_000, text, facts);
        call.put(2_950, "own_translation", json!({"side": "them", "ear_line": 1_000, "made_from": text, "text": own}));
        let line = &call.sent.last().expect("a message")["data"]["line"];
        assert_eq!((&line["translation"]["text"], &line["translation"]["state"], line["translation"].get("doubt")), (&json!(own), &json!("settled"), None));
        call
    }

    /// News about one fact of the line, made from the words it has now.
    fn news(call: &mut Call, at: u64, made_from: &str, words: Option<&str>, fact: &Value) {
        let by = if fact["state"] == "checking" { "ears" } else { "listen_again" };
        call.put(at, "fact", json!({"line_id": "them-1", "made_from": made_from, "round": 1, "by": by, "words": words, "fact": fact}));
    }

    fn now(call: &Call) -> &Value {
        call.sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line.is_object()).expect("a line")
    }

    const WE_CAN: &str = "We can send the goods.";
    const WE_CANNOT: &str = "We can't send the goods.";
    const NOT_IN_IT: &str = "نستطيع إرسال البضاعة.";

    /// Listening again finds the "not" that both ears had lost.
    fn a_not_comes_in() -> Call {
        let mut call = translated(WE_CAN, json!([]), NOT_IN_IT);
        let readings = json!([{"value": null, "text": "can", "ears": 1}, {"value": "can't", "text": "can't", "ears": 1}]);
        let mut not = json!({"id": "", "kind": "not", "value": "can't", "state": "checking", "ears": 1, "in_heard": [3, 6], "in_shown": [3, 6], "readings": readings});
        news(&mut call, 3_000, WE_CAN, None, &not);
        assert_eq!(call.newest("fact.checking")["line"]["facts"][0]["kind"], "not");
        (not["id"], not["state"], not["ears"]) = (json!("them-1/f1"), json!("clear"), json!(2));
        not["readings"][1]["ears"] = json!(2);
        news(&mut call, 3_500, WE_CAN, Some("can't"), &not);
        call
    }

    #[test]
    fn a_not_that_is_found_later_marks_the_old_translation_until_a_new_one_comes() {
        let mut call = a_not_comes_in();
        assert_eq!(asked(&call).last().map(|job| job.text.as_str()), Some(WE_CANNOT));
        // The model has it in time: the words and their translation change together.
        let mut answered = a_not_comes_in();
        let right = "لا نستطيع إرسال البضاعة.";
        answered.put(4_000, "translation", json!({"line_id": "them-1", "made_from": WE_CANNOT, "text": right}));
        let line = now(&answered);
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"], line["translation"].get("doubt")), (&json!(WE_CANNOT), &json!(right), None));
        // Nobody translates it: the old one says the opposite, and the mark names the "not".
        call.until(20_000);
        let line = now(&call);
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"]), (&json!(WE_CANNOT), &json!(NOT_IN_IT)));
        assert_eq!((&line["translation"]["state"], &line["translation"]["doubt"]), (&json!("settled"), &json!([{"at": all_of(NOT_IN_IT), "fact_id": "them-1/f1"}])));
    }

    const TWO_NOTS: &str = "We have no plan and we can send the goods.";
    const ONE_OF_THEM: &str = "ليس لدينا خطة ونستطيع إرسال البضاعة.";

    /// The same with another "not" in the line: the old translation has one, and the line has two now.
    fn a_second_not_comes_in(relay: &str) -> (Call, &'static str) {
        let mut call = translated(TWO_NOTS, json!([]), ONE_OF_THEM);
        call.put(2_970, "relay", json!(relay));
        let readings = json!([{"value": null, "text": "can", "ears": 1}, {"value": "can't", "text": "can't", "ears": 1}]);
        let mut not = json!({"id": "", "kind": "not", "value": "can't", "state": "checking", "ears": 1, "in_heard": [23, 26], "in_shown": [23, 26], "readings": readings});
        news(&mut call, 3_000, TWO_NOTS, None, &not);
        not = call.newest("fact.checking")["line"]["facts"].as_array().unwrap().iter().find(|fact| fact["in_shown"] == json!([23, 26])).expect("the new one").clone();
        (not["state"], not["ears"]) = (json!("clear"), json!(2));
        not["readings"][1]["ears"] = json!(2);
        news(&mut call, 3_500, TWO_NOTS, Some("can't"), &not);
        (call, "We have no plan and we can't send the goods.")
    }

    #[test]
    fn an_old_translation_that_may_have_lost_a_not_is_marked_when_nobody_can_be_asked() {
        let (call, words) = a_second_not_comes_in("away");
        let line = now(&call);
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"]), (&json!(words), &json!(ONE_OF_THEM)));
        assert_eq!((&line["translation"]["state"], line["translation"].get("doubt")), (&json!("settled"), Some(&json!([{"at": all_of(ONE_OF_THEM)}]))));
    }

    #[test]
    fn a_second_engine_is_asked_about_changed_words_too() {
        let (mut call, words) = a_second_not_comes_in("on");
        let right = "ليس لدينا خطة ولا نستطيع إرسال البضاعة.";
        assert_eq!(asked(&call).last().map(|job| (job.text.as_str(), job.again)), Some((words, false)));
        let mut say = |at: u64, text: &str, again: bool| {
            call.put(at, "translation", json!({"line_id": "them-1", "made_from": words, "text": text, "again": again}));
            let job = asked(&call).last().map(|job| (job.text.clone(), job.again));
            (now(&call)["translation"].clone(), job)
        };
        let (translation, job) = say(3_800, ONE_OF_THEM, false);
        assert_eq!((&translation["state"], job), (&json!("moving"), Some((words.to_string(), true))));
        let (translation, _) = say(4_300, right, true);
        assert_eq!((&translation["text"], &translation["state"], translation.get("doubt")), (&json!(right), &json!("settled"), None));
    }

    /// A fact is corrected when the line has no translation yet. That is no new wait: 6.0 s after its end the line has one, or none.
    #[test]
    fn a_line_without_a_translation_waits_no_longer_because_a_fact_of_it_changed() {
        for (at, settled) in [(3_500, 6_450), (5_200, 7_950), (6_500, 7_950)] {
            let mut call = Call::new();
            call.line(1_000, GLASS, json!([amount(5_000, "checking")]));
            news(&mut call, at, GLASS, Some("9,000 riyals"), &amount(9_000, "clear"));
            assert_eq!(now(&call)["translation"]["state"], "moving", "{at}");
            call.until(settled - 1);
            assert_eq!(now(&call)["translation"]["state"], "moving", "{at}");
            call.until(7_950);
            assert_eq!(now(&call)["translation"]["state"], "settled", "{at}");
        }
    }

    const GLASS: &str = "The glass costs 5,000 riyals.";
    const OF_GLASS: &str = "الزجاج يكلف 5,000 ريال.";

    fn amount(value: u64, state: &str) -> Value {
        let reading = |value: u64, text: &str, ears: u64| json!({"value": value, "unit": "riyal", "text": text, "ears": ears});
        let mut readings = vec![reading(5_000, "5,000 riyals", if value == 5_000 { 2 } else { 1 })];
        if value != 5_000 {
            // Both ears had heard the 5,000, so three have to hear another one.
            readings.push(reading(value, "9,000 riyals", if state == "clear" { 3 } else { 1 }));
        }
        json!({"id": "them-1/f1", "kind": "amount", "value": value, "unit": "riyal", "state": state, "ears": readings.last().unwrap()["ears"],
            "tries": 1, "in_heard": [16, 28], "in_shown": [16, 28], "readings": readings})
    }

    /// The line has an amount and an ordinary word that our user wants to hear again, and it is another one.
    fn another_word() -> Call {
        let mut call = translated(GLASS, json!([amount(5_000, "clear")]), OF_GLASS);
        let data = json!({"line_id": "them-1", "at": [4, 9]});
        call.put(3_000, "command", json!({"command": "line.listen_again", "command_id": "k-1", "call": "c_1", "data": data}));
        let mut word = call.newest("fact.checking")["line"]["facts"][0].clone();
        assert_eq!(word["kind"], "word");
        word["readings"] = json!([{"value": "glass", "text": "glass", "ears": 1}, {"value": "brass", "text": "brass", "ears": 2}]);
        (word["value"], word["state"], word["ears"]) = (json!("brass"), json!("clear"), json!(2));
        call.put(3_500, "fact", json!({"line_id": "them-1", "made_from": GLASS, "round": 2, "by": "listen_again", "words": "brass", "fact": word}));
        call
    }

    #[test]
    fn the_translation_of_corrected_words_comes_with_them_also_when_a_second_engine_is_asked() {
        let mut call = translated(GLASS, json!([amount(5_000, "clear")]), OF_GLASS);
        // No check is certain about a translation of this line, so nobody can write the number into the old one either.
        call.keeper.trust_with(no, yes);
        news(&mut call, 3_000, GLASS, None, &amount(9_000, "checking"));
        news(&mut call, 3_200, GLASS, Some("9,000 riyals"), &amount(9_000, "clear"));
        let (words, right) = ("The glass costs 9,000 riyals.", "الزجاج يكلف 9,000 ريال.");
        let last = |call: &Call| asked(call).last().map(|job| (job.text.clone(), job.again));
        assert_eq!((last(&call), &now(&call)["shown"]["text"]), (Some((words.to_string(), false)), &json!(GLASS)), "the words wait for their translation");
        let answer = |call: &mut Call, at: u64, again: bool| call.put(at, "translation", json!({"line_id": "them-1", "made_from": words, "text": right, "again": again}));

        answer(&mut call, 3_900, false);
        let line = now(&call);
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"]), (&json!(words), &json!(right)), "never the old number beside the new one");
        assert_eq!((&line["translation"]["state"], last(&call)), (&json!("moving"), Some((words.to_string(), true))), "somebody else is asked at once");

        answer(&mut call, 4_600, true);
        let line = now(&call);
        assert_eq!((&line["translation"]["text"], &line["translation"]["state"], line["translation"].get("doubt")), (&json!(right), &json!("settled"), None));
    }

    #[test]
    fn another_ordinary_word_is_marked_until_a_new_translation_comes() {
        let word = json!([{"at": all_of(OF_GLASS), "fact_id": "them-1/f2"}]);
        let mut call = another_word();
        call.until(5_100);
        let line = now(&call);
        assert_eq!((&line["shown"]["text"], &line["translation"]["state"]), (&json!("The brass costs 5,000 riyals."), &json!("moving")), "a new one is asked for: {line}");
        call.until(20_000);
        assert_eq!((&now(&call)["translation"]["state"], &now(&call)["translation"]["doubt"]), (&json!("settled"), &word));

        // Another number is written into a translation that nobody has to be asked for, but not into this one: it says "glass".
        let news_of_the_price = |call: &mut Call, at: u64| {
            let text = now(call)["shown"]["text"].as_str().unwrap().to_string();
            news(call, at, &text, None, &amount(9_000, "checking"));
            news(call, at + 200, &text, Some("9,000 riyals"), &amount(9_000, "clear"));
        };
        let mut clean = translated(GLASS, json!([amount(5_000, "clear")]), OF_GLASS);
        news_of_the_price(&mut clean, 5_000);
        assert_eq!((&now(&clean)["translation"]["text"], now(&clean)["translation"].get("doubt")), (&json!("الزجاج يكلف 9,000 ريال."), None));
        let mut call = another_word();
        call.until(5_100);
        news_of_the_price(&mut call, 5_200);
        call.until(20_000);
        let line = now(&call);
        assert_eq!(line["shown"]["text"], "The brass costs 9,000 riyals.");
        let marked: Vec<&Value> = line["translation"]["doubt"].as_array().unwrap().iter().map(|doubt| &doubt["fact_id"]).collect();
        assert!(marked.contains(&&json!("them-1/f2")), "{line}");
    }
}
