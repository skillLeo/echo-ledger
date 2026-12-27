//! Check 5: a promise that was not kept. Its last day is over and it comes up again, or it gets a later day.
//!
//! The card says that somebody did not keep their word, so every doubt keeps it away. That a promise was kept can be said in
//! many ways and by both sides; code reads that by itself (`data/promise_words.json`), also in a line no model has seen.
//!
//! That the thing is named says nothing: "The contract is two pages long." Beside its name there must be words that say that it
//! is still missing, and nothing unknown in between. "I'll send you my sales report" is another report, "I'll call you about the
//! invoice" is a call.

use std::collections::HashSet;
use std::ops::Range;
use std::sync::OnceLock;

use madad_core::data::strings;
use madad_core::text::tokens;
use madad_days::date::Date;
use madad_days::said::last_moment;
use madad_record::record::{Names, Side};
use serde_json::Value;

use crate::card::{Finding, Proofs, What};
use crate::checks::{Case, Found};
use crate::days::{Places, said_days};
use crate::known::Known;
use crate::line::Seen;
use crate::look::{Act, Answer, Is, Use};
use crate::pack::{self, TopicKind, TopicWords, text};
use crate::words::{self, List, Phrases};

/// "I'll do it next week": what "it" is must have been named in one of so many lines before.
const LINES_BACK: usize = 3;
/// "I have not yet paid": so many words may stand between a "not" and the word it takes back.
const WORDS_BETWEEN: usize = 2;
/// "Pay you for the logo": so many other words may stand among those of a name.
const WORDS_BESIDE: usize = 4;

/// An open promise of the file.
pub(crate) struct Promise {
    pub id: String,
    pub by: Side,
    pub what: Names,
    /// The last day that fits the words, worked out on the day it was said. Without one nobody can say that it is late.
    pub due: Date,
    /// How often it was promised.
    pub times: Option<u32>,
    /// Without one nothing tells when somebody speaks about it.
    pub topic: Option<String>,
    pub proof: Proofs,
    /// Its names as they are written, beside the words of its topic.
    named: TopicWords,
    /// The same names word by word: "I will pay for the logo" is "Logo payment".
    in_parts: Vec<InParts>,
    /// "New photos": then "the new photos" are these, and no other ones.
    is_new: bool,
}

/// The words of a name that say what it is about, each with its other forms, and how many they are.
struct InParts {
    words: TopicWords,
    count: usize,
}

impl InParts {
    fn new(name: &str, lang: &str) -> Option<Self> {
        let table = NameWords::of(lang);
        let (mut words, mut count) = (TopicWords::default(), 0);
        for word in tokens(name, lang).into_iter().map(|token| token.word) {
            let bare = word.strip_prefix("ال").unwrap_or(&word);
            if table.small.contains(&word) || table.small.contains(bare) {
                continue;
            }
            words.put(&word, count);
            if lang == "en" {
                words.put(&word.strip_suffix('s').map_or_else(|| format!("{word}s"), str::to_string), count);
            }
            for (_, family) in table.families.iter().filter(|(folded, _)| folded.contains(&word) || folded.contains(bare)) {
                family.iter().for_each(|other| words.put(other, count));
            }
            count += 1;
        }
        (count > 0).then_some(InParts { words, count })
    }

    /// Where words of it stand, and which one each is. A word that says something else in Arabic is none there.
    fn all(&self, seen: &Seen) -> Vec<(Range<usize>, usize)> {
        let mut found = self.words.of(seen.lang).find(&seen.words);
        if seen.lang == "ar" {
            let others = &NameWords::of("ar").not_in_arabic;
            found.retain(|(at, _)| at.len() > 1 || !others.contains(&seen.words[at.start].word));
        }
        found
    }

    /// All of them close together in one sentence, in any order.
    fn find(&self, seen: &Seen) -> Option<Range<usize>> {
        let found = self.all(seen);
        found.iter().find_map(|(first, _)| {
            let sentence = seen.sentence_of(first.start)?.words.end;
            let end = sentence.min(first.start + self.count + WORDS_BESIDE);
            let near: Vec<_> = found.iter().filter(|(at, _)| first.start <= at.start && at.end <= end).collect();
            let mut taken = Vec::new();
            each_its_own(&near, 0, self.count, &mut taken).then_some(())?;
            Some(first.start..taken.iter().map(|at| at.end).max()?).filter(|words| seen.is_sure(words))
        })
    }
}

/// Finds a word for each part from this one on. "Money" alone is no "invoice payment", although it can stand for both words.
fn each_its_own(near: &[&(Range<usize>, usize)], part: usize, count: usize, taken: &mut Vec<Range<usize>>) -> bool {
    if part == count {
        return true;
    }
    near.iter().filter(|(_, is)| *is == part).any(|(at, _)| {
        let is_free = taken.iter().all(|other| other.end <= at.start || at.end <= other.start);
        is_free && {
            taken.push(at.clone());
            each_its_own(near, part + 1, count, taken) || {
                taken.pop();
                false
            }
        }
    })
}

/// The words that a name is read with, made ready once for each way of writing: a file may hold a hundred promises.
struct NameWords {
    /// "The", "of": they say nothing about what it is.
    small: HashSet<String>,
    /// "Of", حق, کا: the word on their other side says whose it is.
    links: HashSet<String>,
    /// Words for one thing, folded to compare with and as they are written.
    families: Vec<(HashSet<String>, Vec<String>)>,
    /// Those that are another word in Arabic: رقم is an amount in Urdu and a number in Arabic.
    not_in_arabic: HashSet<String>,
}

impl NameWords {
    fn of(lang: &str) -> &'static Self {
        static ALL: OnceLock<[NameWords; 4]> = OnceLock::new();
        let all = ALL.get_or_init(|| {
            WRITINGS.map(|lang| {
                let fold = |text: &String| tokens(text, lang).into_iter().map(|token| token.word).collect::<Vec<_>>().join(" ");
                let family = |words: &Value| (strings(words).iter().map(fold).collect(), strings(words));
                NameWords { small: strings(&table()["small"]).iter().map(fold).collect(), links: strings(&table()["links"][lang]).iter().map(fold).collect(), not_in_arabic: strings(&table()["families_not_in"]["ar"]).iter().map(fold).collect(), families: pack::list(&table()["families"]).map(family).collect() }
            })
        });
        &all[WRITINGS.iter().position(|known| *known == lang).unwrap_or(0)]
    }
}

/// How a line names a promise.
#[derive(Clone)]
enum Named {
    /// A word of its topic, or its whole name.
    Whole(Range<usize>),
    /// The words of its name, in another order or another form. That may be something else, so it needs more beside it.
    InParts(Range<usize>),
}

impl Named {
    fn words(&self) -> &Range<usize> {
        let (Named::Whole(words) | Named::InParts(words)) = self;
        words
    }
}

impl Promise {
    pub fn read(entry: &Value) -> Option<Self> {
        let (what, as_written) = pack::names(&entry["what"])?;
        let mut named = TopicWords::default();
        as_written.values().for_each(|name| named.put(name, 0));
        Some(Promise {
            id: text(entry, "id")?,
            by: match entry["by"].as_str()? {
                "me" => Side::Me,
                "them" => Side::Them,
                _ => return None,
            },
            what,
            due: Date::parse(entry["due"].as_str()?)?,
            times: entry["times"].as_u64().and_then(|times| times.try_into().ok()),
            topic: text(entry, "topic"),
            proof: pack::proofs(&entry["proof"])?,
            named,
            in_parts: as_written.iter().filter_map(|(lang, name)| InParts::new(name, lang)).collect(),
            is_new: as_written.iter().any(|(lang, name)| phrases_of(lang).find(&tokens(name, lang)).iter().any(|(_, word)| *word == Word::Another)),
        })
    }

    /// Where the line names it.
    fn named_in(&self, known: &Known, seen: &Seen) -> Option<Named> {
        let topic = self.topic.as_deref()?;
        let topics = known.named(seen);
        // "The photos on the website": that is not the draft of the website, which was promised.
        let by_topic = topics.iter().find(|named| named.topic.id == topic && self.is_all_there_is_to_its_topic(known)).map(|named| named.words.clone());
        let whole = by_topic.or_else(|| self.named.of(seen.lang).find(&seen.words).into_iter().map(|(at, _)| at).find(|at| seen.is_sure(at)));
        // "The payment for the website, and the logo": the word of another topic in between.
        let is_only_this = |words: &Range<usize>| topics.iter().all(|other| other.topic.id == topic || other.words.end <= words.start || words.end <= other.words.start);
        let in_parts = || self.in_parts.iter().filter_map(|name| name.find(seen)).find(is_only_this);
        whole.map(Named::Whole).or_else(|| in_parts().map(Named::InParts))
    }

    /// Named in this line or just before it.
    fn came_up(&self, known: &Known, at: usize) -> bool {
        known.lines[at.saturating_sub(LINES_BACK)..=at].iter().any(|seen| self.named_in(known, seen).is_some())
    }

    /// "Did you get the photos?" from the one who promised them: he means that he sent them, so a day after that is for something else.
    fn sounded_kept(&self, known: &Known, at: usize) -> bool {
        let is_so = |seen: &Seen| seen.line.side == self.by && self.named_in(known, seen).is_some() && kept(seen) != Kept::No;
        known.lines[at.saturating_sub(LINES_BACK)..at].iter().any(is_so)
    }

    /// People speak of their website for many reasons, but of their "logo payment" only when they mean the promise.
    fn is_all_there_is_to_its_topic(&self, known: &Known) -> bool {
        let topic = self.topic.as_deref().and_then(|id| known.topic(id));
        topic.is_some_and(|topic| matches!(topic.kind, TopicKind::Promise | TopicKind::Payment))
    }

    fn is_pointed_at(&self, answer: &Answer) -> bool {
        answer.facts.iter().any(|pointed| pointed.topic == self.topic)
    }

    /// The first look says that its thing is still to come.
    fn is_read_as_open(&self, answer: &Answer) -> bool {
        self.topic.as_ref().is_some_and(|topic| answer.open.contains(topic))
    }

    /// The later day its own side promises in this line, with the fact that names it. `None` as soon as anything about it is
    /// open: two days, "maybe", a "not", a question, only a part of it, or a day on which something else is done.
    fn new_day(&self, case: &Case, answer: &Answer, places: &Places) -> Option<(Date, usize)> {
        let seen = case.seen;
        let is_promised = matches!(answer.act, Act::Promise | Act::Accept) && answer.when == Use::Now;
        if seen.line.side != self.by || !is_promised || seen.holds(List::Maybe) || !self.came_up(case.known, case.at) || self.sounded_kept(case.known, case.at) {
            return None;
        }
        let its: Vec<_> = answer.facts.iter().filter(|pointed| pointed.topic == self.topic).collect();
        if its.iter().any(|pointed| pointed.when != Use::Now || matches!(pointed.is, Is::Part | Is::Change)) {
            return None;
        }
        let days: Vec<usize> = its.iter().map(|pointed| pointed.fact).filter(|fact| says_a_day(seen, *fact)).collect();
        let (first, last) = (*days.first()?, *days.last()?);
        let words = seen.sentence_of(seen.places[first].start)?.words.start..seen.sentence_of(seen.places[last].end.checked_sub(1)?)?.words.end;
        // "No, next week" is a day. "I can't do it next week" is none.
        let clause = seen.clause(&(seen.places[first].start..seen.places[last].end));
        if seen.every_not().any(|not| clause.start <= not.start && not.end <= clause.end) || seen.is_asked(&seen.places[last], false) {
            return None;
        }
        let named = self.named_in(case.known, seen);
        let is_beside = named.as_ref().is_some_and(|named| clause.contains(&named.words().start) && Beside::new(self, seen, named).will_come(true));
        // "The dyeing takes longer, so the sample goes to you next week": the first look says that the thing is still to come, and that the
        // day is its day.
        let is_read = self.is_read_as_open(answer);
        // "I'll do it next week": every word is known, so nothing else is done on that day.
        let is_said_alone = || {
            let marks = Marks::new(self, seen);
            let is_here = named.as_ref().is_none_or(|named| words.contains(&named.words().start) && !clause.contains(&named.words().start));
            is_here && (marks.are_known(words.clone(), true) || (marks.are_known(clause.clone(), true) && marks.does_it(&clause)))
        };
        let is_done_then = is_read || is_beside || is_said_alone();
        let day = last_moment(&said_days(seen, &words, places.of(self.by))?).filter(|_| is_done_then)?;
        (day > self.due).then_some((day, first))
    }
}

/// The kinds that can name a day.
fn says_a_day(seen: &Seen, fact: usize) -> bool {
    matches!(seen.line.facts[fact].kind.as_str(), "date" | "month" | "weekday" | "day" | "event" | "duration")
}

// ---- was it kept?

#[derive(Clone, Copy, PartialEq, Eq)]
enum Word {
    Kept,
    PerhapsKept,
    Ahead,
    Happened,
    /// The others say something about a name only beside it, see [`Beside`].
    Asks,
    News,
    Lacks,
    Promised,
    Told,
    Wants,
    Requests,
    WillYou,
    Ourselves,
    Again,
    Late,
    Gets,
    Comes,
    Does,
    Another,
    Between,
    Follows,
    Filler,
}

impl Word {
    const ALL: [(&'static str, Word); 22] = [
        ("kept", Word::Kept),
        ("perhaps_kept", Word::PerhapsKept),
        ("ahead", Word::Ahead),
        ("happened", Word::Happened),
        ("asks", Word::Asks),
        ("news", Word::News),
        ("lacks", Word::Lacks),
        ("promised", Word::Promised),
        ("told", Word::Told),
        ("wants", Word::Wants),
        ("requests", Word::Requests),
        ("will_you", Word::WillYou),
        ("ourselves", Word::Ourselves),
        ("again", Word::Again),
        ("late", Word::Late),
        ("gets", Word::Gets),
        ("comes", Word::Comes),
        ("does", Word::Does),
        ("another", Word::Another),
        ("between", Word::Between),
        ("follows", Word::Follows),
        ("filler", Word::Filler),
    ];

    /// The words that say whether it was kept.
    fn is_of_the_past(self) -> bool {
        matches!(self, Word::Kept | Word::PerhapsKept | Word::Ahead | Word::Happened)
    }
}

const WRITINGS: [&str; 4] = ["en", "ar", "ur", "ur-Latn"];

fn table() -> &'static Value {
    static TABLE: OnceLock<Value> = OnceLock::new();
    TABLE.get_or_init(|| serde_json::from_str(include_str!("../data/promise_words.json")).unwrap_or_default())
}

pub(crate) fn ready() {
    NameWords::of("en");
    phrases();
}

/// Every word of the table, for lines in English, Arabic, Urdu and Urdu in Latin letters. English words count in every language.
fn phrases() -> &'static [Phrases<Word>; 4] {
    static WORDS: OnceLock<[Phrases<Word>; 4]> = OnceLock::new();
    WORDS.get_or_init(|| {
        WRITINGS.map(|lang| {
            let mut phrases = Phrases::default();
            for (list, word) in Word::ALL {
                for writing in if lang == "en" { vec!["en"] } else { vec!["en", lang] } {
                    strings(&table()[list][writing]).iter().for_each(|phrase| phrases.put(phrase, lang, false, word));
                }
            }
            phrases
        })
    })
}

fn phrases_of(lang: &str) -> &'static Phrases<Word> {
    &phrases()[WRITINGS.iter().position(|known| *known == lang).unwrap_or(0)]
}

/// Every word of the table in the line. What is done or came is also found with a "not" in its middle: "ادا نہیں ہوئی" is "ادا ہوئی"
/// with its "not".
fn all_words(seen: &Seen) -> Vec<(Range<usize>, Word)> {
    let phrases = phrases_of(seen.lang);
    let mut found = phrases.find(&seen.words);
    let (words, places) = seen.without_its_nots();
    if words.len() < seen.words.len() {
        let is_split = |at: &Range<usize>| places[at.end - 1] + 1 - places[at.start] > at.len();
        let is_done = |word: Word| matches!(word, Word::Does | Word::Gets | Word::Comes | Word::Kept | Word::PerhapsKept);
        found.extend(phrases.find(&words).into_iter().filter(|(at, word)| is_done(*word) && is_split(at)).map(|(at, word)| (places[at.start]..places[at.end - 1] + 1, word)));
    }
    found
}

/// Where words of this kind stand. Of two phrases that say whether it was kept, one inside the other, the longer one counts:
/// "کب ملے گا" is "when will it come", and "کب ملے" alone "when did it come".
fn find(seen: &Seen, word: Word) -> Vec<Range<usize>> {
    let found = all_words(seen);
    let is_inside = |at: &Range<usize>| found.iter().any(|(other, is)| is.is_of_the_past() && other.start <= at.start && at.end <= other.end && other.len() > at.len());
    found.iter().filter(|(at, is)| *is == word && !(word.is_of_the_past() && is_inside(at))).map(|(at, _)| at.clone()).collect()
}

/// What a line says about any promise it speaks of.
#[derive(Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
enum Kept {
    /// Nothing that sounds like it.
    No,
    /// Something in it is over, and nothing says that it was this.
    Past,
    /// Something in it is done. No card, but nobody knows for sure.
    Perhaps,
    Yes,
}

fn kept(seen: &Seen) -> Kept {
    let is_question = seen.answer().is_some_and(|answer| answer.act == Act::Question);
    let ahead = find(seen, Word::Ahead);
    // "When can we expect it to be paid?": nothing is paid yet.
    let comes = find(seen, Word::Comes);
    let is_to_come = |at: &Range<usize>| comes.iter().any(|word| word.start < at.start && at.end <= word.end);
    let is_over = |at: &Range<usize>| !is_taken_back(seen, at) && !is_to_come(at);
    let is_sure = |at: &Range<usize>| {
        let clause = seen.clause(at);
        !seen.is_asked(at, is_question) && !ahead.iter().any(|word| clause.start <= word.start && word.end <= clause.end)
    };
    let surely: Vec<_> = find(seen, Word::Kept).into_iter().filter(is_over).collect();
    if surely.iter().any(is_sure) {
        return Kept::Yes;
    }
    // "I was going to pay" is no past of the promise.
    let undone = words::find(List::LeftUndone, &seen.words, seen.lang);
    let is_past = |at: &Range<usize>| !is_taken_back(seen, at) && !undone.iter().any(|(word, _)| word.start < at.end && at.start < word.end);
    let past = [List::Past, List::HasDone].into_iter().flat_map(|list| words::find(list, &seen.words, seen.lang)).any(|(at, _)| is_past(&at));
    let perhaps = !surely.is_empty() || find(seen, Word::PerhapsKept).iter().any(is_over) || !find(seen, Word::Happened).is_empty();
    match (perhaps, past) {
        (true, _) => Kept::Perhaps,
        (_, true) => Kept::Past,
        _ => Kept::No,
    }
}

/// "Not paid", "ما وصلت", "نہیں بھیجی": a "not" close to these words and in the same part of the sentence.
fn is_taken_back(seen: &Seen, at: &Range<usize>) -> bool {
    let clause = seen.clause(at);
    seen.every_not().any(|not| {
        let between = if not.end <= at.start { at.start - not.end } else { not.start.saturating_sub(at.end) };
        clause.start <= not.start && not.end <= clause.end && between <= WORDS_BETWEEN
    })
}

// ---- what stands beside its name

/// The words of a line as this promise knows them.
struct Marks<'a> {
    seen: &'a Seen,
    found: Vec<(Range<usize>, Word)>,
    /// The words of its own names.
    own: Vec<Range<usize>>,
    /// Whether its name says "new" itself.
    is_new: bool,
}

impl<'a> Marks<'a> {
    fn new(promise: &Promise, seen: &'a Seen) -> Self {
        let parts = promise.in_parts.iter().flat_map(|name| name.all(seen));
        Marks { seen, found: all_words(seen), own: parts.map(|(at, _)| at).collect(), is_new: promise.is_new }
    }

    /// The same words around something that nobody promised.
    fn around(name: &Range<usize>, seen: &'a Seen) -> Self {
        Marks { seen, found: all_words(seen), own: vec![name.clone()], is_new: false }
    }

    fn of(&self, word: Word) -> impl Iterator<Item = &Range<usize>> {
        self.found.iter().filter(move |(_, is)| *is == word).map(|(at, _)| at)
    }

    /// Nothing unknown is among these words: only what a promise is spoken of with, its own names and days.
    /// `is_all`: also what stands around such a sentence ("yes", "I promise").
    fn are_known(&self, words: Range<usize>, is_all: bool) -> bool {
        let says_nothing_else = |is: Word| matches!(is, Word::Between | Word::Does | Word::Gets | Word::Comes | Word::Asks) || (is_all && matches!(is, Word::Filler | Word::Ahead));
        let small = &NameWords::of(self.seen.lang).small;
        let known: Vec<&Range<usize>> = self.own.iter().chain(self.found.iter().filter(|(_, is)| says_nothing_else(*is)).map(|(at, _)| at)).collect();
        words.into_iter().all(|word| known.iter().any(|at| at.contains(&word)) || self.is_a_day(word) || small.contains(&self.seen.words[word].word))
    }

    fn does_it(&self, clause: &Range<usize>) -> bool {
        self.of(Word::Does).chain(self.of(Word::Comes)).any(|at| clause.contains(&at.start))
    }

    fn is_a_day(&self, word: usize) -> bool {
        (0..self.seen.places.len()).any(|fact| says_a_day(self.seen, fact) && self.seen.places[fact].contains(&word))
    }

    /// These words with a "not" close to them: "don't have", "نہیں ملی".
    fn with_a_not(&self, word: Word) -> impl Iterator<Item = Range<usize>> {
        self.of(word).flat_map(|at| {
            let clause = self.seen.clause(at);
            let is_close = move |not: &&Range<usize>| {
                let between = if not.end <= at.start { at.start - not.end } else { not.start.saturating_sub(at.end) };
                clause.start <= not.start && not.end <= clause.end && between <= WORDS_BETWEEN
            };
            self.seen.every_not().filter(is_close).map(|not| not.start.min(at.start)..not.end.max(at.end))
        })
    }
}

/// The name of a promise in a line, and what stands beside it.
struct Beside<'a> {
    marks: Marks<'a>,
    name: Range<usize>,
    clause: Range<usize>,
    is_whole: bool,
}

/// How a line says that the promise is still open.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Open {
    /// "Where are the photos?"
    Asked,
    /// "Are the photos sent?": the answer says it.
    Whether,
    /// "We haven't got the photos", "you promised me the photos last week": what is over in it is not the promise.
    Missing,
    /// "I'm still waiting for the photos"
    Waited,
    /// "I need the photos", "the photos are late"
    Said,
}

impl<'a> Beside<'a> {
    fn new(promise: &Promise, seen: &'a Seen, named: &Named) -> Self {
        let name = named.words().clone();
        Beside { marks: Marks::new(promise, seen), clause: seen.clause(&name), name, is_whole: matches!(named, Named::Whole(_)) }
    }

    /// It is this thing and nothing beside it: no "next invoice", no "invoice number", no "invoice for the ads".
    fn is_itself(&self) -> bool {
        let (name, clause) = (&self.name, &self.clause);
        // "The next invoice"; in Arabic الفاتورة الجاية.
        let lang = self.marks.seen.lang;
        let is_another = |at: &Range<usize>| if lang == "ar" { at.start == name.end } else { at.end == name.start } && !self.marks.is_a_day(at.start);
        let is_open = |word: usize| self.is_open(word);
        let (words, table) = (&self.marks.seen.words, NameWords::of(lang));
        let is_link = |word: usize| table.links.contains(&words[word].word);
        let is_small = |word: &usize| table.small.contains(&words[*word].word);
        // کرائے کا معاہدہ, "the contract for the office": whose it is says that it is another one.
        let before = name.start.checked_sub(1).filter(|word| clause.contains(word));
        let is_open_before = before.is_none_or(|word| is_open(word) && (!is_link(word) || (clause.start..word).rev().find(|word| !is_small(word)).is_none_or(is_open)));
        let behind = Some(name.end).filter(|word| clause.contains(word));
        let is_open_behind = behind.is_none_or(|word| {
            let is_its_own = !is_link(word) || (word + 1..clause.end).find(|word| !is_small(word)).is_none_or(is_open);
            match lang {
                // In English the word behind a noun can make another thing of it.
                "en" => is_open(word) && is_its_own,
                // عقد الإيجار
                "ar" => is_its_own && (is_open(word) || !words[word].word.starts_with("ال") || words[word - 1].word.starts_with("ال")),
                _ => true,
            }
        });
        // "Page three of the contract", "the logo on the contract": what is spoken of is only something in it.
        let is_in_it = |word: usize| is_link(word) || (lang == "en" && matches!(words[word].word.as_str(), "on" | "in"));
        let is_a_part = (clause.start..name.start).rev().find(|word| is_in_it(*word) || !is_small(word)).filter(|word| is_in_it(*word));
        let is_a_part = is_a_part.is_some_and(|link| (clause.start..link).rev().find(|word| !is_small(word)).is_some_and(|word| !is_open(word)));
        !self.marks.of(Word::Another).filter(|at| !(self.marks.is_new && is_small(&at.start))).any(is_another) && !is_a_part && is_open_before && is_open_behind && (self.is_whole || self.marks.are_known(name.clone(), false))
    }

    /// A word that may stand beside the name without making another thing of it.
    fn is_open(&self, word: usize) -> bool {
        self.marks.are_known(word..word + 1, true) || self.marks.of(Word::Follows).any(|at| at.contains(&word)) || self.says_it_is_open(word)
    }

    /// "Where are the photos from?", الصور من وين, تصویریں کہاں کی ہیں: they are there.
    fn asks_from_where(&self, at: &Range<usize>) -> bool {
        let word = |at: Option<usize>| at.filter(|word| self.clause.contains(word)).map(|word| self.marks.seen.words[word].word.as_str());
        let is_link = |word: Option<&str>| self.marks.seen.lang.starts_with("ur") && word.is_some_and(|word| NameWords::of(self.marks.seen.lang).links.contains(word));
        word(self.clause.end.checked_sub(1)) == Some("from") || word(at.start.checked_sub(1)) == Some("من") || is_link(word(Some(at.end)))
    }

    fn says_it_is_open(&self, word: usize) -> bool {
        let is_so = |is: Word| matches!(is, Word::News | Word::Lacks | Word::Promised | Word::Told | Word::Wants | Word::Requests | Word::WillYou | Word::Late | Word::PerhapsKept | Word::Kept);
        self.marks.found.iter().any(|(at, is)| is_so(*is) && at.contains(&word)) || self.marks.seen.every_not().any(|not| not.contains(&word))
    }

    /// These words and the name belong together: nothing unknown and no sign stands between.
    fn is_beside(&self, at: &Range<usize>) -> bool {
        let (name, clause) = (&self.name, &self.clause);
        let gap = if at.end <= name.start { at.end..name.start } else { name.end..at.start.max(name.end) };
        clause.start <= at.start && at.end <= clause.end && self.marks.are_known(gap, false)
    }

    fn is_before(&self, at: &Range<usize>) -> bool {
        at.start < self.name.start && self.is_beside(at)
    }

    /// "I'll send you the photos", "the contract comes on Monday"; with a day also "it is delayed to Monday".
    fn will_come(&self, has_a_day: bool) -> bool {
        let words = [Word::Does, Word::Comes, Word::PerhapsKept].into_iter().chain(has_a_day.then_some(Word::Late));
        self.is_itself() && words.flat_map(|word| self.marks.of(word)).any(|at| self.is_beside(at))
    }

    /// What the one who waits says of it.
    fn is_waited_for(&self, is_asked: bool) -> Option<Open> {
        // "I don't have the contract in front of me", "where can I see the photos on your site?": with a word that nobody knows
        // behind it, the line may be about something else.
        let is_promised = self.marks.of(Word::Promised).any(|at| self.is_beside(at));
        if !self.is_itself() || !(is_promised || (self.name.end..self.clause.end).all(|word| self.is_open(word))) {
            return None;
        }
        let is_english = self.marks.seen.lang == "en";
        let any = |word: Word| self.marks.of(word).any(|at| self.is_beside(at));
        if is_asked {
            let from_the_start = |at: &Range<usize>| self.is_beside(at) && self.marks.are_known(self.clause.start..at.start.min(self.name.start), true);
            let done = [Word::Does, Word::Gets, Word::Comes, Word::Kept, Word::PerhapsKept].into_iter().flat_map(|word| self.marks.of(word));
            let when = self.marks.of(Word::Asks).any(|at| self.is_beside(at) && !self.asks_from_where(at)) && (is_english || self.marks.are_known(self.name.end..self.clause.end, true) || self.says_it_comes());
            let whether = done.into_iter().any(from_the_start).then_some(Open::Whether);
            return (when || any(Word::News) || self.is_requested(true, from_the_start)).then_some(Open::Asked).or(whether);
        }
        // "The invoice doesn't have our address" is no "we don't have the invoice".
        let has_not = self.marks.with_a_not(Word::Gets).any(|at| if is_english { self.is_before(&at) } else { self.is_beside(&at) });
        let came_not = [Word::Comes, Word::Kept, Word::PerhapsKept].into_iter().flat_map(|word| self.marks.with_a_not(word)).any(|at| self.is_beside(&at));
        if has_not || came_not || any(Word::Promised) || (self.is_told() && self.is_still_open()) {
            return Some(Open::Missing);
        }
        // "I want the photos in a bigger size": he has them.
        let is_all = self.marks.are_known(self.name.end..self.clause.end, true);
        let wants = self.is_whole && is_all && self.marks.of(Word::Wants).any(|at| if is_english { self.is_before(at) } else { self.is_beside(at) });
        let asks_for_it = self.is_whole && is_all && self.is_requested(false, |at| self.is_beside(at));
        // "The payment is not unpaid", "the report is still open here".
        let is_here = |at: &Range<usize>| self.marks.seen.words.get(at.end).is_some_and(|next| next.word == "here");
        let lacks = self.marks.of(Word::Lacks).any(|at| self.is_beside(at) && !self.is_denied(at) && !is_here(at));
        lacks.then_some(Open::Waited).or_else(|| asks_for_it.then_some(Open::Asked)).or_else(|| (wants || any(Word::Late)).then_some(Open::Said))
    }

    /// "App ka test version": its own words and nothing between them.
    fn is_in_one_piece(&self) -> bool {
        let small = &NameWords::of(self.marks.seen.lang).small;
        self.name.clone().all(|word| self.marks.own.iter().any(|at| at.contains(&word)) || small.contains(&self.marks.seen.words[word].word))
    }

    /// "Could you send the list?", "can we get the list?", "list bhej dein": who asks for it has not got it. "Did you send it?" may
    /// have it, "can you see it?" has it, and "send it again" had it. `is_its`: the word for what is done belongs to the name.
    /// With a "not" it is no request, and neither is what they will do themselves: "hum photos bhejenge", "photos denge".
    fn is_requested(&self, is_asked: bool, is_its: impl Fn(&Range<usize>) -> bool) -> bool {
        let (seen, is_urdu) = (self.marks.seen, self.marks.seen.lang.starts_with("ur"));
        let is_here = |at: &&Range<usize>| self.clause.start <= at.start && at.end <= self.clause.end;
        if self.marks.of(Word::Ourselves).any(|at| is_here(&at)) || seen.every_not().any(|not| self.clause.start <= not.start && not.end <= self.clause.end) {
            return false;
        }
        // "Send us the list" is an order, "did you send us the list?" is none. In Urdu the order stands at the end.
        let is_no_order = |at: &&Range<usize>| !is_urdu && !seen.begins_a_part(at.start) && self.marks.of(Word::Wants).any(|order| order.start == at.start);
        let is_done = self.marks.of(Word::Does).chain(self.marks.of(Word::Wants)).any(&is_its);
        // In Urdu one word can ask and say what for: "bhejein". "Please" alone says nothing.
        let says_it = |request: &Range<usize>| is_urdu && is_its(request) && !self.marks.of(Word::Between).any(|at| at == request);
        let gets_it = |request: &Range<usize>| self.marks.of(Word::Gets).any(|at| request.start < at.start && at.end <= request.end && is_its(at));
        let will_you = self.marks.of(Word::WillYou).filter(|_| is_asked);
        // "بھیج دیں" is an order, "بھیج دیں گے" only a request when it is asked.
        let is_will = |request: &Range<usize>| self.marks.of(Word::WillYou).any(|will| will.start <= request.start && request.end < will.end);
        self.marks.of(Word::Requests).filter(|at| !is_will(at)).chain(will_you).filter(is_here).filter(|at| !is_no_order(at)).any(|request| is_done || says_it(request) || gets_it(request)) && !self.marks.of(Word::Again).any(|at| is_here(&at))
    }

    /// "You said we'd have the photos", but not "you said we'd have to pay for the photos".
    fn is_told(&self) -> bool {
        self.marks.of(Word::Told).any(|at| self.is_beside(at) && self.marks.seen.words.get(at.end).is_none_or(|next| next.word != "to"))
    }

    /// "You said we'd have the photos by now, and we do": what follows says that it came, or nobody knows what. Only the end of the
    /// line, or a word that it is missing, leaves it open.
    fn is_still_open(&self) -> bool {
        let seen = self.marks.seen;
        let is_behind = |at: &Range<usize>| self.name.end <= at.start;
        let is_missing = [Word::Asks, Word::Lacks, Word::Late, Word::Wants].into_iter().flat_map(|word| self.marks.of(word)).any(is_behind) || seen.every_not().any(is_behind);
        // In English the verb stands before the name: another one behind it is what came of it.
        let goes_on = seen.words[self.name.end..].iter().any(|word| word.word == "and");
        let came = seen.lang == "en" && (goes_on || [Word::Does, Word::Gets, Word::Comes, Word::Kept].into_iter().flat_map(|word| self.marks.of(word)).any(is_behind));
        is_missing || (self.clause.end == seen.words.len() && !came)
    }

    /// A "not" close to these words, and none of their own: "isn't unpaid", but not "ما زالت مفتوحة".
    fn is_denied(&self, at: &Range<usize>) -> bool {
        let is_near = |not: &Range<usize>| if not.end <= at.start { at.start - not.end <= WORDS_BETWEEN } else { not.start >= at.end && not.start - at.end <= WORDS_BETWEEN };
        self.marks.seen.every_not().any(|not| self.clause.start <= not.start && not.end <= self.clause.end && is_near(not))
    }

    /// Behind the name nothing but that it comes: "photos kab bhejenge aap?"
    fn says_it_comes(&self) -> bool {
        [Word::Does, Word::Comes, Word::Gets].into_iter().flat_map(|word| self.marks.of(word)).any(|at| at.start >= self.name.end && self.is_beside(at))
    }

    /// What the one who promised it says of it, without a new day.
    fn is_put_off(&self, is_promised: bool) -> Option<Open> {
        if !self.is_itself() {
            return None;
        }
        let not_yet = [Word::Does, Word::Comes, Word::Kept, Word::PerhapsKept].into_iter().flat_map(|word| self.marks.with_a_not(word)).any(|at| self.is_beside(&at));
        if not_yet {
            return Some(Open::Missing);
        }
        let is_late = self.marks.of(Word::Late).any(|at| self.is_beside(at));
        (is_late || (is_promised && self.will_come(false))).then_some(Open::Said)
    }
}

/// "Can you send us the source code?": they ask to get what stands at `name`, and nothing else is spoken of with it.
pub(crate) fn is_asked_for(seen: &Seen, name: &Range<usize>, is_question: bool) -> bool {
    let beside = Beside { marks: Marks::around(name, seen), name: name.clone(), clause: seen.clause(name), is_whole: true };
    let is_all = (name.end..beside.clause.end).all(|word| beside.is_open(word));
    is_all && beside.is_itself() && beside.is_requested(seen.is_asked(name, is_question), |at| beside.is_beside(at))
}

// ---- the check

/// What the check remembers in one call: promises by their id, each with the line it was.
#[derive(Default)]
pub(crate) struct Promises {
    /// They had their card.
    told: Vec<(String, String)>,
    /// Somebody said that it was kept.
    kept: Vec<(String, String)>,
}

impl Promises {
    /// Another file is open: everything it remembers belongs to the old one.
    pub fn forget(&mut self) {
        *self = Self::default();
    }

    /// Whether this line needs the first look because of a promise: one that is over is named, or its own side names a day
    /// while it is spoken of.
    pub fn asks(&self, known: &Known, seen: &Seen) -> bool {
        let Some((pack, places)) = known.pack.as_ref().zip(Places::new(known, seen.line.start_ms)).filter(|_| known.may_speak()) else { return false };
        let Some(at) = known.position(&seen.line.id) else { return false };
        let has_day = (0..seen.line.facts.len()).any(|fact| says_a_day(seen, fact));
        // As in `check`: a line that went away, and this line as it was heard before, have told nothing.
        let still_says = |line: &str| line != seen.line.id && known.line(line).is_some();
        let is_open = |promise: &&Promise| self.told.iter().chain(&self.kept).all(|(id, line)| *id != promise.id || !still_says(line));
        kept(seen) != Kept::Yes
            && pack.promises.iter().filter(is_open).any(|promise| {
                let is_over = places.of(promise.by).today.0 > promise.due;
                // An answer needs no name: "No, the manager puts it off every day."
                let is_answer = || known.lines[..at].iter().rev().find(|line| line.is_spoken()).is_some_and(|line| line.line.side != seen.line.side && promise.named_in(known, line).is_some());
                (is_over && (promise.named_in(known, seen).is_some() || (seen.line.side == Side::Them && is_answer()))) || (has_day && seen.line.side == promise.by && promise.came_up(known, at))
            })
    }

    pub fn check(&mut self, case: &Case) -> Found {
        let mut found = Found::default();
        let (known, seen) = (case.known, case.seen);
        let line_id = &seen.line.id;
        for known_by_line in [&mut self.told, &mut self.kept] {
            known_by_line.retain(|(_, line)| line != line_id && known.line(line).is_some());
        }
        let Some((pack, places)) = known.pack.as_ref().zip(Places::new(known, seen.line.start_ms)) else { return found };
        let mut spoken_of: Vec<&str> = Vec::new();
        for promise in in_order(&pack.promises, seen) {
            let Some(topic) = promise.topic.as_deref() else { continue };
            if says_it_was_kept(promise, case) {
                let card = self.told.iter().find(|(id, _)| *id == promise.id).map(|(_, line)| line);
                let is_its_card = |open: &&crate::checks::Open| Some(&open.line_id) == card && matches!(open.finding.what, What::Promise { .. });
                found.answered.extend(case.cards.iter().filter(is_its_card).map(|open| open.id.clone()));
                self.kept.push((promise.id.clone(), line_id.clone()));
                continue;
            }
            match finding(promise, case, &places) {
                // Both sides promised something for one topic: one card a line.
                Ok(_) if spoken_of.contains(&topic) => {}
                Ok(_) if self.kept.iter().any(|(id, _)| *id == promise.id) => found.kept_quiet.push("promise_was_kept"),
                Ok(_) if self.told.iter().any(|(id, _)| *id == promise.id) => found.kept_quiet.push("promise_told_before"),
                Ok(finding) => {
                    spoken_of.push(topic);
                    self.told.push((promise.id.clone(), line_id.clone()));
                    found.cards.push(finding);
                }
                Err(rule) => found.kept_quiet.extend(rule),
            }
        }
        found
    }
}

/// A question is about the other side's promise first, everything else about the speaker's own.
fn in_order<'a>(promises: &'a [Promise], seen: &Seen) -> Vec<&'a Promise> {
    let is_question = seen.answer().is_some_and(|answer| answer.act == Act::Question);
    let mut all: Vec<&Promise> = promises.iter().collect();
    all.sort_by_key(|promise| (promise.by == seen.line.side) == is_question);
    all
}

/// "I paid it yesterday", "Got the photos, thanks": from the one who promised or the one who waited.
fn says_it_was_kept(promise: &Promise, case: &Case) -> bool {
    let (known, seen) = (case.known, case.seen);
    if kept(seen) != Kept::Yes {
        return false;
    }
    let is_meant = promise.named_in(known, seen).is_some() || seen.answer().is_some_and(|answer| promise.is_pointed_at(answer));
    // "It", and nothing else is named: what the lines before were about.
    is_meant || (known.named(seen).is_empty() && promise.came_up(known, case.at))
}

/// The card for this promise, or the rule that keeps it away. `Err(None)`: the line has nothing to do with it.
fn finding(promise: &Promise, case: &Case, places: &Places) -> Result<Finding, Option<&'static str>> {
    let (known, seen) = (case.known, case.seen);
    let Some(answer) = seen.answer() else { return Err(None) };
    let card = |new: Option<(Date, usize)>| Finding {
        topic: None,
        fact_id: new.map(|(_, fact)| seen.line.facts[fact].id.clone()),
        what: What::Promise {
            by: promise.by,
            what: promise.what.clone(),
            due: promise.due.to_string(),
            new_due: new.map(|(day, _)| day.to_string()),
            times: promise.times.map(|times| times + u32::from(new.is_some())),
            proof: promise.proof.clone(),
        },
    };
    if let Some(new) = promise.new_day(case, answer, places) {
        return Ok(card(Some(new)));
    }
    let is_over = places.of(promise.by).today.0 > promise.due;
    if is_over && promise.is_read_as_open(answer) && answer.when == Use::Now {
        // No list holds all the ways to say that something has not come: "the owners still haven't signed it", «عند المكتب، بشوف وين وقفت».
        let is_question = answer.act == Act::Question || seen.holds_a_question();
        return match (seen.line.side, promise.by) {
            _ if kept(seen) == Kept::Yes => Err(Some("promise_perhaps_kept")),
            (Side::Me, Side::Me) => Err(Some("promise_said_by_us")),
            // Behind our question comes their answer, perhaps with a new day.
            (Side::Me, _) if is_question => Err(Some("promise_said_by_us")),
            _ => Ok(card(None)),
        };
    }
    let Some(named) = promise.named_in(known, seen).filter(|_| is_over) else { return Err(None) };
    let is_another_time = answer.facts.iter().any(|pointed| pointed.topic == promise.topic && pointed.when != Use::Now);
    if matches!(answer.act, Act::SmallTalk | Act::Condition) || answer.when != Use::Now || is_another_time {
        return Err(Some("promise_not_meant"));
    }
    let is_asked = seen.is_asked(named.words(), answer.act == Act::Question);
    let beside = Beside::new(promise, seen, &named);
    let open = match seen.line.side == promise.by {
        false => beside.is_waited_for(is_asked),
        // The one who promised it asks for something else: "Can you send the invoice in January?"
        true if is_asked => None,
        true => beside.is_put_off(matches!(answer.act, Act::Promise | Act::Accept) && !seen.holds(List::Maybe)),
    };
    // A question asks whether it was done: "did you send the photos?" Of our own user it says so only with the whole name.
    let is_named = beside.is_whole || (seen.line.side == Side::Them && beside.is_in_one_piece());
    let may_sound_done = match open {
        Some(Open::Asked | Open::Whether) if is_named && find(seen, Word::Happened).is_empty() => Kept::Yes,
        Some(Open::Missing) => Kept::Past,
        _ => Kept::No,
    };
    if kept(seen) > may_sound_done {
        Err(Some("promise_perhaps_kept"))
    } else if seen.line.side == Side::Me && (promise.by == Side::Me || matches!(open, Some(Open::Said | Open::Whether))) {
        // Our user knows it, and may be speaking to somebody beside them. What they wait for or miss, they say to the other
        // side; and after "is it paid?" comes the answer, perhaps with a new day.
        Err(Some("promise_said_by_us"))
    } else if open.is_none() {
        Err(Some("promise_not_spoken_of"))
    } else {
        Ok(card(None))
    }
}

#[cfg(test)]
mod tests {
    use madad_core::names::NameList;
    use madad_record::facts::{HeardLine, finished};
    use serde_json::json;

    use super::*;

    /// "Money" can stand for the invoice and for the payment, but one word is not both.
    #[test]
    fn a_name_of_two_words_needs_two() {
        for (lang, name, said, only_one) in [
            ("en", "Invoice payment", "When do you pay the invoice?", "The money for the ads has not come."),
            ("en", "Invoice payment", "The invoice payment is late.", "Where is the money?"),
            ("ar", "دفع الفاتورة", "متى تدفع الفاتورة؟", "وين الفلوس؟"),
            ("ur", "بل کی ادائیگی", "بل کی رقم کب آئے گی؟", "پیسے کہاں ہیں؟"),
        ] {
            let name = InParts::new(name, lang).expect("a name");
            let is_there = |text: &str| {
                let (shown, facts) = finished(&HeardLine { text, lang, start_ms: 0, end_ms: 900, words: &[] }, &NameList::new(&[]));
                let line = json!({"id": "me-1", "side": "me", "n": 1, "rev": 1, "state": "clear", "start_ms": 0, "end_ms": 900, "lang": lang, "ears": 2, "shown": shown, "facts": facts});
                name.find(&Seen::new(&serde_json::from_value(line).expect("a line"))).is_some()
            };
            assert_eq!((is_there(said), is_there(only_one)), (true, false), "{said} | {only_one}");
        }
    }
}
