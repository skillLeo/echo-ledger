//! Every rule of docs/MADAD_CONTRACT.md that can be seen in the messages of a call, over a whole stream. It reads the
//! messages as text, like every reader does, and knows nothing of the keeper. What is broken is named with its `seq`, the
//! rule and an id; the words of a call stay out of it.

use std::cell::RefCell;
use std::collections::{BTreeMap, HashMap, HashSet, VecDeque};
use std::fmt;

use madad_core::glued::part;
use madad_core::key_facts::said_numbers;
use madad_core::settle::settle;
use madad_record::record::{
    Agreed, AgreedItem, AgreedState, CallState, Captions, Card, CardLevel, Checks, Ear, Fact, Line, Moment, OfferState, Proof, Purpose, RangeEnd,
    Reading, Say, Side, State, TranslationState, Why,
};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use super::saved::{Clock, Envelope, Sent};
use super::text::{Units, len, words};

/// Every rule with its place in the contract.
pub const RULES: &[(&str, &str)] = &[
    ("shape", "a message holds exactly the fields of its type (3 to 6)"),
    ("size", "a message is at most 64 KiB (3)"),
    ("writing", "letters stand as letters, whole numbers have no decimal point (3)"),
    ("seq", "seq starts at 1 and grows by exactly 1 (3)"),
    ("call-id", "every message has the id of the call (3)"),
    ("clock", "at_ms never goes down and stands still in a pause and after the recording (2, 3)"),
    ("first-last", "the first message is a call.state, the last one the state ended (3, 6.4)"),
    ("state-order", "a call goes from before to live, paused, after and ended, never back (6.4)"),
    ("wall", "wall is the time of day at the message's at_ms (6.4)"),
    ("line-id", "a line is <side>-<n>, n counts from 1 and is never used again (4.1)"),
    ("rev", "rev grows by 1 with every message about a line (4.1)"),
    ("order", "line.words, line.final, line.settled exactly once, then the rest; nothing after line.gone (6)"),
    ("one-moving", "a side has at most one moving line (6)"),
    ("pace", "at most 10 line.words a second for each side (6)"),
    ("ends", "every line that began ends, 2 s after a break, a pause or the end at the latest (6)"),
    ("limit", "settled 1.5 s after the end of the line; held and checking 6.0 s; a translation 6.0 s, a new one 3.0 s (4.2, 5)"),
    ("told", "the first fact.checking follows line.settled at once (6)"),
    ("times", "start_ms and end_ms never change and are not in the future; the sound of a fact is inside its line (4)"),
    ("length", "a line has at most 2,000 units and 18 s (6)"),
    ("echo", "an echo has fewer than 3 words (4.1)"),
    ("cut", "a line that was cut says so from line.final until our user taps a value in it; only that tap makes a value of it clear (4.1, 5)"),
    ("heard", "heard comes with line.final and never changes (2)"),
    ("words", "shown.text changes once at line.settled, then only the words of a fact in doubt (4.2)"),
    ("changed", "changed says whether the text, or the value of the fact, is another one (6)"),
    ("stable", "stable ends after a whole word and never goes down; its text stays, and a moving text never gets shorter (4.2)"),
    ("translation", "a translation is there from the first message; when settled, every fact stands in it or has a doubt (4.2)"),
    ("line-state", "a finished line has the state of its worst fact (5)"),
    ("place", "a place covers whole words of its text and is never empty (2)"),
    ("covers", "the words at a place say the fact (4.3)"),
    ("fact-list", "facts are numbered as they were found, stand in the order of the text and never go away (4.3)"),
    ("readings", "the value of a fact is one of its readings; no reading stands twice, changes or goes away (4.3)"),
    ("ears", "ears counts the engines that heard the value; a not, a yes and a name need two (4.3, 5)"),
    ("tries", "tries counts up one by one to 3, and starts again only for our user (4.3)"),
    ("partners", "the two ends of a range become clear together, an amount not before its per (4.3)"),
    ("round", "every message of a round that our user began names his command, and no other message about a fact names one (6, 7)"),
    ("fact-state", "a fact goes only the ways of section 5, one at a time, and only with the message about it"),
    ("late-doubt", "later than 6.0 s after the line no ear opens a doubt (5)"),
    ("answer", "a question is closed by its own side with exactly one reading that both ears hear, or by a tap (5)"),
    ("one-card", "one card at a time: check.gone comes before the next check.card (6.1)"),
    ("card-pace", "at most one new card in 20 s, except checks 7 and 1 (README)"),
    ("card", "a card has the level, the proof and the reason its check needs (6.1)"),
    ("day-off", "the week on a card is the one of its date, Monday to Sunday, and the better day is none that is off (6.1)"),
    ("say", "a sentence never changes; another one has another id (6.2)"),
    ("missed", "what was missed is one to three points of settled lines of the last 60 s, the oldest first, and nothing else (6.2)"),
    ("used", "only a settled line and a clear fact is used, and nothing of a line with an open not or yes (2)"),
    ("proof", "a proof from this call says what the line says (6.1)"),
    ("withdrawn", "a card, a sentence, an earlier answer and an agreed point go before the fact or line they stand on changes (6)"),
    ("private", "every card of check 6 or with a rule is private, and no sentence holds a rule (6.1)"),
    ("file", "nothing of another file: the old one's card, sentence, earlier answers and deal go first (6.1, 6.4)"),
    ("agreed", "agreed stands only without an offer; a yes counts only inside a read back (6.3)"),
    ("yes-by-hand", "our user says their yes only while ear 2 is off and the yes is waited for (6.3)"),
    ("left-open", "nothing is open when the call ends (5, 6)"),
    ("used-up", "the place from which a simpler translator goes on stays where it is, until the relay says that the first one is there again (6.4)"),
];

pub struct Broken {
    pub seq: u64,
    pub rule: &'static str,
    /// A line, a fact, a card, a sentence, a point of the deal, or the type of the message.
    pub id: String,
    pub what: String,
}

impl fmt::Display for Broken {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "seq {} · {} · {} · {}", self.seq, self.rule, self.id, self.what)
    }
}

/// What the judge must know beside the messages.
#[derive(Clone)]
pub struct Setting {
    /// Where the recording's clock stood still.
    pub clock: Clock,
    /// When the computer slept, on the steady clock: a limit in that time counts from its end.
    pub asleep: Vec<(u64, u64)>,
    /// When ear 1 lost its connection.
    pub breaks: VecDeque<(u64, Side)>,
    /// When the relay said that the first translator is there again.
    pub translator_is_back: Vec<u64>,
    /// The words came in as an engine and the cutter give them, so the length of a line can be judged.
    pub clean: bool,
    /// The keeper can find a fact in a text (`madad_record::facts`). Without it a translation cannot be judged.
    pub facts_read: bool,
}

impl Setting {
    pub fn of(clock: Clock) -> Self {
        Setting { clock, asleep: Vec::new(), breaks: VecDeque::new(), translator_is_back: Vec::new(), clean: true, facts_read: true }
    }
}

const LARGEST: usize = 64 * 1024;
const SETTLED_MS: u64 = 1_500;
/// Words that come so long after the end of their line were held up by a break: all its times count from then.
const HELD_UP_MS: u64 = 1_450;
const OPEN_MS: u64 = 6_000;
const TRANSLATED_MS: u64 = 3_000;
const ENDS_MS: u64 = 2_000;
const AT_ONCE_MS: u64 = 100;
const CARD_MS: u64 = 20_000;
const MISSED_MS: u64 = 60_000;
const WALL_MS: u64 = 1_000;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum Phase {
    Words,
    Final,
    Settled,
    Gone,
}

struct Entry {
    line: Line,
    phase: Phase,
    /// `shown.text` of `line.final`.
    finished: Option<String>,
    /// `cut` of `line.final`.
    was_cut: bool,
    /// When its words came, if a break held them up. Else 0.
    held_up: u64,
    /// The facts that were clear before.
    known: HashSet<String>,
    /// The highest number a fact of this line has had.
    highest: u32,
    /// When it was said to be in its present state.
    since: BTreeMap<String, u64>,
    /// Engines that have heard a fact again and are not in its `tries` any more.
    unseen: BTreeMap<String, u32>,
}

struct Limit {
    until: u64,
    rule: &'static str,
    what: String,
}

/// The `data` of every message with a line, and of the small ones.
#[derive(Serialize, Deserialize)]
struct WithLine {
    line: Line,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    fact_id: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    changed: Option<bool>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    by: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    command_id: Option<String>,
}

#[derive(Serialize, Deserialize)]
struct WithCard {
    card: Card,
}

#[derive(Serialize, Deserialize)]
struct CardGone {
    card_id: String,
    reason: String,
}

#[derive(Serialize, Deserialize)]
struct SayGone {
    id: String,
    reason: String,
}

#[derive(Serialize, Deserialize)]
struct LineGone {
    line_id: String,
    reason: String,
}

const REASONS: [&str; 10] =
    ["replaced", "closed", "not_important", "wrong", "answered", "expired", "fact_changed", "line_gone", "file_changed", "call_ended"];
/// With these a sentence was not right, so it goes from the side panel too. With every other one it only leaves the strip.
const NOT_RIGHT: [&str; 4] = ["wrong", "fact_changed", "line_gone", "file_changed"];
const LINE_KINDS: [&str; 9] =
    ["line.words", "line.final", "line.settled", "line.translation", "fact.checking", "fact.clear", "fact.ask", "fact.unsure", "fact.not_checked"];

pub struct Judge {
    setting: Setting,
    pub broken: Vec<Broken>,
    /// How long after the end of its line each `line.settled` and each settled translation came.
    pub settled_ms: Vec<u64>,
    pub translated_ms: Vec<u64>,
    call: Option<String>,
    seq: u64,
    at_ms: u64,
    now: u64,
    state: Option<CallState>,
    wall: Option<(u64, u64)>,
    lines: BTreeMap<String, Entry>,
    newest: BTreeMap<u8, u32>,
    pace: BTreeMap<u8, VecDeque<u64>>,
    limits: BTreeMap<String, Limit>,
    card: Option<Card>,
    cards: HashSet<String>,
    last_card: Option<u64>,
    /// Cards that went because another one took their place.
    replaced: HashSet<String>,
    say: Option<Say>,
    said: BTreeMap<String, Value>,
    /// The answers that the side panel still shows, also the one in the strip.
    answers: BTreeMap<String, Say>,
    /// The rounds of listening that run now, by their fact, with the command that began each of them.
    rounds: HashMap<String, Option<String>>,
    deal: Agreed,
    /// How often our user has told of the other side's yes to each point.
    told: HashMap<String, usize>,
    secrets: Vec<String>,
}

/// The whole stream at once.
pub fn judge<'a>(sent: impl IntoIterator<Item = &'a Sent>, setting: Setting) -> Judge {
    let mut judge = Judge::new(setting);
    for one in sent {
        judge.next(one);
    }
    judge.end();
    judge
}

fn worst(facts: &[Fact]) -> Option<State> {
    [State::Ask, State::Checking, State::Unsure, State::NotChecked, State::Held, State::Clear]
        .into_iter()
        .find(|s| facts.iter().any(|f| f.state == *s))
}

fn overlap(a: [usize; 2], b: [usize; 2]) -> bool {
    a[0] < b[1] && b[0] < a[1]
}

fn number_of(id: &str) -> Option<u32> {
    id.rsplit_once("/f")?.1.parse().ok()
}

/// A value with its unit, and its kind when that is not the kind of the fact.
#[derive(Clone, Copy, PartialEq)]
pub struct Said<'a> {
    pub value: Option<&'a Value>,
    pub unit: Option<&'a str>,
    pub kind: Option<&'a str>,
}

/// Two readings are the same when what both say is the same: 9,000 and 9,000 riyals, the 15th and 15 January.
pub fn same(a: Said, b: Said) -> bool {
    let unit = a.unit.is_none() || b.unit.is_none() || a.unit == b.unit;
    let value = match (a.value, b.value) {
        (Some(Value::Object(x)), Some(Value::Object(y))) => x.iter().all(|(key, value)| y.get(key).is_none_or(|other| other == value)),
        (Some(x), Some(y)) => x == y || (x.as_f64().is_some() && x.as_f64() == y.as_f64()),
        (x, y) => x == y,
    };
    unit && value && a.kind == b.kind
}

pub fn reads(reading: &Reading) -> Said<'_> {
    Said { value: reading.value.as_ref(), unit: reading.unit.as_deref(), kind: reading.kind.as_deref() }
}

pub fn worth(fact: &Fact) -> Said<'_> {
    Said { value: fact.value.as_ref(), unit: fact.unit.as_deref(), kind: None }
}

/// The numbers in a few words. The same words stand in many records, and reading them takes longer than all the rest.
fn numbers(spoken: &str, lang: Option<&str>) -> Vec<f64> {
    thread_local! {
        static KNOWN: RefCell<HashMap<(String, String), Vec<f64>>> = RefCell::default();
    }
    let key = (spoken.to_string(), lang.unwrap_or_default().to_string());
    KNOWN.with_borrow_mut(|known| known.entry(key).or_insert_with(|| said_numbers(spoken, lang)).clone())
}

/// Whether the words say this number. `None`: they hold no number this reader knows, so nothing can be said against them.
fn says(fact: &Fact, said: Said, spoken: &str, lang: Option<&str>) -> Option<bool> {
    if !["amount", "number", "percent", "duration"].contains(&said.kind.unwrap_or(&fact.kind)) {
        return None;
    }
    let value = said.value?.as_f64()?;
    let numbers = numbers(spoken, lang);
    // The first number of a range may leave out its thousand: 4 to 5 thousand.
    let times: &[f64] = if fact.range.is_some() { &[1.0, 100.0, 1000.0, 100_000.0, 1_000_000.0] } else { &[1.0] };
    // A time of day is read as its minutes: five o'clock also says a plain 5.
    let hour = |n: f64| fact.kind == "number" && n == value * 60.0 && (1.0..=12.0).contains(&value) && !spoken.contains(&n.to_string());
    (!numbers.is_empty()).then(|| numbers.iter().any(|n| times.iter().any(|t| n * t == value) || hour(*n)))
}

/// The words of a reading without what one ear writes in front of them or behind them and another one leaves out: the place
/// says the same with it and without it.
fn bare(text: &str) -> &str {
    let small = |word: &str| ["the", "الساعة", "o'clock", "o’clock"].contains(&word.to_lowercase().as_str());
    let text = text.split_once(' ').filter(|(first, _)| small(first)).map_or(text, |(_, rest)| rest);
    text.rsplit_once(' ').filter(|(_, last)| small(last)).map_or(text, |(rest, _)| rest)
}

/// Whether two texts differ only where these facts stand. `shown.names` allows no more: a name as the user's list has it, a coin in its
/// usual form (750 riyals for "750 reals"), and a "not" as a word of its own. Elsewhere only a word that the shared rules write in one
/// way wherever it stands: a word of numbers ("percent" in Urdu) and a name that everybody knows (لاهور for لهور).
fn only_facts((before, places): (&str, &[[usize; 2]]), (now, their): (&str, &[[usize; 2]]), lang: Option<&str>) -> bool {
    let (before, now) = (Units::new(before).outside(places), Units::new(now).outside(their));
    let usual = |word: &str| settle(word, None, lang.unwrap_or_default(), &[], Some("ear1"), None).shown;
    before.len() == now.len() && before.iter().zip(&now).all(|(old, new)| old == new || usual(old) == *new)
}

/// Ear 1 wrote one number in two pieces, "5000 and 600", and another ear heard it whole: then all but one of the pieces go, and the one that
/// stays covers the words of all of them. Only while every piece is `held`, so nobody has used one. The fact that `piece` went into.
fn whole_of<'a>(piece: &Fact, line: &'a Line, old: &Line) -> Option<&'a Fact> {
    let is_piece = |one: &Fact, now: &Fact| {
        let covers = now.in_heard.zip(one.in_heard).is_some_and(|(all, part)| all[0] <= part[0] && part[1] <= all[1]);
        one.state == State::Held && matches!(one.kind.as_str(), "number" | "amount") && covers
    };
    line.facts.iter().find(|now| {
        let own = old.facts.iter().find(|one| one.id == now.id && one.id != piece.id);
        own.is_some_and(|own| is_piece(own, now) && is_piece(piece, now)) && (now.ears.unwrap_or(1) > 1 || now.readings.len() > 1)
    })
}

/// The place of a fact in what was heard. A "not" shares its place with the word it was written into, so only its own letters count.
fn own_place(heard: &str, fact: &Fact) -> Option<[usize; 2]> {
    let [from, to] = fact.in_heard?;
    let there = Units::new(heard).at([from, to])?.replace('ؤ', "و");
    let own = fact.readings.first().filter(|_| fact.kind == "not").and_then(|first| Some((there.find(&first.text)?, &first.text)));
    let Some((at, words)) = own else { return Some([from, to]) };
    let start = from + len(&there[..at]);
    Some([start, start + len(words)])
}

/// Whether these words are a small number and the tens of a larger one with the Arabic "and" between them, "8 و40,000 ريال", and the larger one is
/// the value. A person reads 48,000 there, so nobody has said this value for sure.
fn is_last_piece(value: Option<&Value>, spoken: &str) -> bool {
    let words: String = spoken.chars().map(|c| c.to_digit(10).or(('٠'..='٩').contains(&c).then(|| c as u32 - '٠' as u32)).and_then(|d| char::from_digit(d, 10)).unwrap_or(c)).collect();
    let Some((small, large)) = words.split_once('و') else { return false };
    let is_small = matches!(small.trim_end_matches([' ', ',', '،']).as_bytes(), [b'1'..=b'9']);
    let digits: String = large.trim_start().chars().take_while(|c| c.is_ascii_digit() || *c == ',').filter(char::is_ascii_digit).collect();
    let tens = digits.trim_end_matches('0');
    let is_tens = matches!(tens.as_bytes(), [b'2'..=b'9']) && matches!((digits.len() - tens.len()) % 3, 1);
    let behind = large.trim_start().trim_start_matches(|c: char| c.is_ascii_digit() || c == ',').trim_start();
    let times = [("ألف", 1_000.0), ("الف", 1_000.0), ("مليون", 1_000_000.0)].into_iter().find(|(word, _)| behind.starts_with(word)).map_or(1.0, |(_, times)| times);
    is_small && is_tens && digits.parse::<f64>().is_ok_and(|number| value.and_then(Value::as_f64) == Some(number * times))
}

fn is_latin(text: &str) -> bool {
    text.chars().any(|c| c.is_ascii_alphabetic())
}

/// What stays of a name when only its sound counts: Hamad and Hammad, Usman and Osman are one, Hamad and Hamid too.
fn name_sound(name: &str) -> String {
    let squeezed = |letters: Vec<char>| {
        let mut letters = letters;
        letters.dedup();
        letters
    };
    if is_latin(name) {
        return squeezed(name.to_lowercase().chars().filter(|c| c.is_ascii_alphabetic() && !"aeiouyhw".contains(*c)).collect()).into_iter().collect();
    }
    let rows = ["تٹط", "دڈ", "رڑ", "سثص", "زذضظج", "کقك", "نں", "یيىےئ", "اآأإٱع", "وؤ"];
    let of = |c: char| rows.iter().find(|row| row.contains(c)).and_then(|row| row.chars().next()).unwrap_or(c);
    let sounds = name.chars().filter(|c| c.is_alphabetic() && !"ءہهةۃحھ".contains(*c)).map(of).collect();
    squeezed(sounds).into_iter().filter(|c| !"اوی".contains(*c)).collect()
}

/// Whether `now` is `before` with other words at a place, or with none there.
fn only_there(before: &str, place: [usize; 2], now: &str) -> bool {
    let units = Units::new(before);
    let (start, end) = (units.before(place[0]).unwrap_or_default(), units.after(place[1]).unwrap_or_default());
    let (start, end) = (start.trim_end(), end.trim_start());
    now.starts_with(start) && now.ends_with(end) && now.len() >= start.len() + end.len()
}

/// `2026-12-25T11:02:10+03:00` in ms.
fn time_of_day(wall: &str) -> Option<u64> {
    let number = |from: usize, to: usize| wall.get(from..to)?.parse::<i64>().ok();
    let (year, month, day) = (number(0, 4)?, number(5, 7)?, number(8, 10)?);
    let (hour, minute, second) = (number(11, 13)?, number(14, 16)?, number(17, 19)?);
    let rest = wall.get(19..)?;
    let (part, zone) = rest.split_at(rest.find(['Z', '+', '-'])?);
    let ms = if part.is_empty() { 0.0 } else { format!("0{part}").parse::<f64>().ok()? * 1000.0 };
    let offset = if zone == "Z" {
        0
    } else {
        let minutes = zone.get(1..3)?.parse::<i64>().ok()? * 60 + zone.get(4..6)?.parse::<i64>().ok()?;
        if zone.starts_with('-') { -minutes } else { minutes }
    };
    // Days since 1970 (the Gregorian calendar, the year beginning in March).
    let (y, m) = if month <= 2 { (year - 1, month + 9) } else { (year, month - 3) };
    let days = 365 * y + y / 4 - y / 100 + y / 400 + (153 * m + 2) / 5 + day - 1 - 719_468;
    u64::try_from(((days * 24 + hour) * 60 + minute - offset) * 60_000 + second * 1000 + ms as i64).ok()
}

impl Judge {
    pub fn new(setting: Setting) -> Self {
        Judge {
            setting,
            broken: Vec::new(),
            settled_ms: Vec::new(),
            translated_ms: Vec::new(),
            call: None,
            seq: 0,
            at_ms: 0,
            now: 0,
            state: None,
            wall: None,
            lines: BTreeMap::new(),
            newest: BTreeMap::new(),
            pace: BTreeMap::new(),
            limits: BTreeMap::new(),
            card: None,
            cards: HashSet::new(),
            last_card: None,
            replaced: HashSet::new(),
            say: None,
            said: BTreeMap::new(),
            answers: BTreeMap::new(),
            rounds: HashMap::new(),
            deal: Agreed { state: AgreedState::None, agreed_at: None, file_id: None, items: Vec::new() },
            told: HashMap::new(),
            secrets: Vec::new(),
        }
    }

    fn broke(&mut self, rule: &'static str, id: &str, what: impl Into<String>) {
        debug_assert!(RULES.iter().any(|known| known.0 == rule), "there is no rule {rule}");
        self.broken.push(Broken { seq: self.seq, rule, id: id.to_string(), what: what.into() });
    }

    fn must(&mut self, name: String, until: u64, rule: &'static str, what: impl Into<String>) {
        let awake = self.setting.asleep.iter().find(|(from, to)| *from <= until && until < *to).map_or(until, |slept| slept.1);
        self.limits.insert(name, Limit { until: awake, rule, what: what.into() });
    }

    fn done(&mut self, name: &str) {
        self.limits.remove(name);
    }

    /// The steady clock has come to `now`: what had to be done before that?
    fn pass(&mut self, now: u64) {
        while let Some((at, side)) = self.setting.breaks.front().copied().filter(|one| one.0 <= now) {
            self.overdue(at);
            self.setting.breaks.pop_front();
            self.end_moving(at, Some(side));
        }
        self.overdue(now);
        self.now = now;
    }

    fn overdue(&mut self, now: u64) {
        let late: Vec<String> = self.limits.iter().filter(|(_, limit)| limit.until < now).map(|(name, _)| name.clone()).collect();
        for name in late {
            let Limit { until, rule, what } = self.limits.remove(&name).expect("it is there");
            let id = name.split(' ').next().unwrap_or_default().to_string();
            self.broke(rule, &id, format!("{what}, {} ms ago", now - until));
        }
    }

    /// Lines that are still spoken now have to end within 2 s.
    fn end_moving(&mut self, at: u64, side: Option<Side>) {
        let moving = |entry: &&Entry| entry.phase == Phase::Words && side.is_none_or(|side| side == entry.line.side);
        let ids: Vec<String> = self.lines.values().filter(moving).map(|entry| entry.line.id.clone()).collect();
        for id in ids {
            // After a break the line may go on, after a pause or the end it may not.
            let (name, what) =
                if side.is_some() { ("breaks", "still moving 2 s after a break") } else { ("ends", "still moving 2 s after a pause or the end") };
            if !self.limits.contains_key(&format!("{id} {name}")) {
                self.must(format!("{id} {name}"), at + ENDS_MS, "ends", what);
            }
        }
    }

    pub fn next(&mut self, sent: &Sent) {
        self.pass(sent.steady_ms.max(self.now));
        let Some(message) = &sent.message else {
            self.seq += 1;
            return self.broke("shape", "message", "not one JSON object with the seven fields");
        };
        self.envelope(message, &sent.text);
        if self.state.as_ref().is_some_and(|state| state.state == Moment::Ended) {
            self.broke("first-last", &message.kind, "comes after the state ended");
        }
        if self.state.is_none() && message.kind != "call.state" {
            self.broke("first-last", &message.kind, "is the first message");
        }
        let taken = self.take(message);
        if !taken {
            self.broke("shape", &message.kind, "its data cannot be read, or a field is lost on the way");
        }
    }

    fn envelope(&mut self, message: &Envelope, text: &str) {
        let Envelope { v, seq, kind, call, at_ms, .. } = message;
        let expected = self.seq + 1;
        self.seq = *seq;
        if *seq != expected {
            self.broke("seq", kind, format!("comes where {expected} is expected"));
        }
        if *v != 1 {
            self.broke("shape", kind, format!("v is {v}"));
        }
        if call != self.call.get_or_insert_with(|| call.clone()) {
            self.broke("call-id", kind, "is of another call");
        }
        if text.len() > LARGEST {
            self.broke("size", kind, format!("has {} bytes", text.len()));
        }
        if ugly(text) {
            self.broke("writing", kind, "a letter is an escape, or a whole number has a point");
        }
        let still = self.state.as_ref().is_some_and(|state| matches!(state.state, Moment::Paused | Moment::After));
        if *at_ms < self.at_ms {
            self.broke("clock", kind, format!("at_ms goes {} ms back", self.at_ms - at_ms));
        } else if still && *at_ms > self.at_ms {
            self.broke("clock", kind, format!("at_ms goes on by {} ms while the recording stands", at_ms - self.at_ms));
        }
        self.at_ms = self.at_ms.max(*at_ms);
    }

    fn take(&mut self, message: &Envelope) -> bool {
        // Whole or not at all: what a type of the contract does not keep would be lost for every reader that uses it.
        fn whole<T: Serialize + for<'de> Deserialize<'de>>(data: &Value) -> Option<T> {
            whole_but("", data)
        }
        // One field may be newer than the type that reads it. Who needs it looks at the message itself.
        fn whole_but<T: Serialize + for<'de> Deserialize<'de>>(field: &str, data: &Value) -> Option<T> {
            let read = T::deserialize(data).ok()?;
            let mut again = serde_json::to_value(&read).ok()?;
            if let Some(newer) = data.get(field) {
                again.as_object_mut()?.entry(field).or_insert_with(|| newer.clone());
            }
            (again == *data).then_some(read)
        }
        let data = &message.data;
        let is_word =
            |field: &str, words: &[&str]| data.get(field).is_none_or(|one| one.as_str().is_some_and(|one| words.is_empty() || words.contains(&one)));
        if !is_word("command_id", &[]) || !is_word("sentences", &["on", "off"]) {
            return false;
        }
        match message.kind.as_str() {
            "call.state" => whole_but("sentences", data).map(|state| self.call_state(state)),
            "line.gone" => whole(data).map(|gone| self.line_gone(&gone)),
            "check.card" => whole(data).map(|WithCard { card }| self.check_card(card)),
            "check.gone" => whole(data).map(|gone| self.check_gone(&gone)),
            "say.text" => whole_but("command_id", data).map(|say| self.say_text(say, data)),
            "say.gone" => whole(data).map(|gone| self.say_gone(&gone)),
            "agreed.changed" => whole(data).map(|deal| self.agreed_changed(deal)),
            kind if LINE_KINDS.contains(&kind) => whole(data).map(|with| self.line(kind, with)),
            // A snapshot takes no number of its own, so it never stands in the stream.
            _ => None,
        }
        .is_some()
    }

    // ---- the call

    fn call_state(&mut self, state: CallState) {
        if !state.contract.starts_with("1.") {
            self.broke("shape", "call.state", "names another contract");
        }
        let order = |moment: Moment| match moment {
            Moment::Before => 0,
            Moment::Live | Moment::Paused => 1,
            Moment::After => 2,
            // A message with a word that nobody knows does not come this far.
            Moment::Ended | Moment::Unknown => 3,
        };
        if let Some(old) = &self.state
            && order(state.state) < order(old.state)
        {
            self.broke("state-order", "call.state", "the call goes back");
        }
        match (time_of_day(&state.wall), self.wall) {
            (None, _) => self.broke("wall", "call.state", "wall is no date and time with offset"),
            (Some(wall), Some((old, at))) if wall.abs_diff(old + (self.now - at)) > WALL_MS => {
                self.broke("wall", "call.state", format!("wall is {} ms off", wall.abs_diff(old + (self.now - at))));
            }
            _ => {}
        }
        self.wall = time_of_day(&state.wall).map(|wall| (wall, self.now));
        if let Some(old) = self.state.as_ref().map(|state| state.file_id.clone())
            && old != state.file_id
        {
            let mut of_old = vec![
                self.card.as_ref().map(|card| (card.id.clone(), card.file_id.clone())),
                self.say.as_ref().map(|say| (say.id.clone(), say.file_id.clone())),
                (!self.deal.items.is_empty()).then(|| ("agreed".to_string(), self.deal.file_id.clone())),
            ];
            of_old.extend(self.earlier().map(|say| Some((say.id.clone(), say.file_id.clone()))));
            for (id, file) in of_old.into_iter().flatten() {
                if file.is_some() && file != state.file_id {
                    self.broke("file", &id, "is still there when the file changes");
                }
            }
            self.answers.retain(|_, say| say.file_id.is_none() || say.file_id == state.file_id);
        }
        // It is told where it began, and stays there. Only the relay takes it back, in the moment of its word.
        if let Some(from) = self.state.as_ref().and_then(|old| old.translator_used_up_ms)
            && state.translator_used_up_ms != Some(from)
            && (state.translator_used_up_ms.is_some() || !self.setting.translator_is_back.contains(&self.now))
        {
            self.broke("used-up", "call.state", "the first translator is there again, or was used up at another time");
        }
        if state.translator_used_up_ms.is_some_and(|from| from > self.at_ms) {
            self.broke("used-up", "call.state", "the first translator is used up later than now");
        }
        if state.captions != Captions::On || matches!(state.state, Moment::Paused | Moment::After) {
            self.end_moving(self.now, None);
        }
        let ended = state.state == Moment::Ended;
        self.state = Some(state);
        if ended {
            self.left_open();
        }
    }

    fn left_open(&mut self) {
        let mut open: Vec<(String, String)> = Vec::new();
        for Entry { line, phase, .. } in self.lines.values() {
            match phase {
                Phase::Gone => continue,
                Phase::Settled => {
                    let waits = line.facts.iter().filter(|fact| matches!(fact.state, State::Held | State::Checking | State::Moving));
                    open.extend(waits.map(|fact| (fact.id.clone(), format!("is {:?}", fact.state))));
                    if line.translation.as_ref().is_some_and(|translation| translation.state == TranslationState::Moving) {
                        open.push((line.id.clone(), "its translation is still moving".into()));
                    }
                }
                _ => open.push((line.id.clone(), "is not settled".into())),
            }
        }
        open.extend(self.card.iter().map(|card| (card.id.clone(), "is still open".into())));
        open.extend(self.say.iter().map(|say| (say.id.clone(), "is still there".into())));
        for (id, what) in open {
            self.broke("left-open", &id, what);
        }
        self.limits.clear();
    }

    /// After the last message.
    pub fn end(&mut self) {
        if self.state.as_ref().is_none_or(|state| state.state != Moment::Ended) {
            self.broke("first-last", "call.state", "the last state of the call is not ended");
        }
    }

    // ---- a line

    fn line(&mut self, kind: &str, with: WithLine) {
        let WithLine { line, fact_id, changed, by, command_id } = with;
        let id = line.id.clone();
        self.fields(kind, &line, fact_id.is_some(), changed.is_some(), by.as_deref());
        let old = self.lines.remove(&id);
        let phase = old.as_ref().map(|entry| entry.phase);
        self.order(kind, &line, phase);
        let rev = old.as_ref().map_or(0, |entry| entry.line.rev);
        if line.rev != rev + 1 {
            self.broke("rev", &id, format!("has rev {} after {rev}", line.rev));
        }
        self.record(&line);
        let unseen = self.engines(kind, &line, fact_id.as_deref(), by.as_deref(), old.as_ref());
        self.round(kind, &line, fact_id.as_deref(), by.as_deref(), command_id, old.as_ref());
        let highest = old.as_ref().map_or(0, |entry| entry.highest);
        self.new_facts(&line, highest);
        if let Some(entry) = &old
            && entry.phase != Phase::Gone
        {
            self.steady_parts(&line, &entry.line);
            match kind {
                "line.words" | "line.final" => self.speaking(&line, &entry.line),
                "line.settled" => self.settled(&line, &entry.line, changed == Some(true)),
                _ => self.later(kind, &line, entry, fact_id.as_deref(), changed, by.as_deref()),
            }
            if entry.phase != Phase::Words {
                self.withdrawn(&entry.line, Some(&line));
            }
        }
        if kind == "line.final" {
            self.final_words(&line);
        }
        let new = || Entry { line: line.clone(), phase: Phase::Words, finished: None, was_cut: false, held_up: 0, known: HashSet::new(), highest: 0, since: BTreeMap::new(), unseen: BTreeMap::new() };
        let mut entry = old.unwrap_or_else(new);
        entry.unseen = unseen;
        self.time(kind, &line, &mut entry);
        entry.highest = highest.max(line.facts.iter().filter_map(|fact| number_of(&fact.id)).max().unwrap_or(0));
        entry.phase = match kind {
            "line.words" => Phase::Words,
            "line.final" => Phase::Final,
            _ => Phase::Settled,
        };
        if kind == "line.final" {
            entry.finished = Some(line.shown.text.clone());
            entry.was_cut = line.cut;
        }
        entry.known.extend(line.facts.iter().filter(|fact| fact.state == State::Clear).map(|fact| fact.id.clone()));
        entry.line = line;
        self.lines.insert(id, entry);
    }

    /// The fields a message of this type has beside its line, and which of the line's own fields belong to its state.
    fn fields(&mut self, kind: &str, line: &Line, names_fact: bool, says_changed: bool, by: Option<&str>) {
        let about_fact = kind.starts_with("fact.");
        let may = |list: &[&str]| by.is_some_and(|by| list.contains(&by));
        let by_fits = match kind {
            "fact.checking" => may(&["ears", "user"]),
            "fact.clear" => may(&["ear2", "listen_again", "answer", "tap"]),
            _ => by.is_none(),
        };
        if names_fact != about_fact || says_changed != matches!(kind, "line.settled" | "fact.clear") || !by_fits {
            self.broke("shape", &line.id, format!("{kind} has other fields beside its line"));
        }
        let moving = kind == "line.words";
        let whole = line.end_ms.is_some() && line.heard.is_some();
        let part = line.end_ms.is_some() || line.heard.is_some() || line.ear2.is_some() || line.shown.corrected || line.echo || line.cut;
        if (line.state == State::Moving) != moving || (moving && part) || (!moving && !whole) || (!moving && line.shown.stable.is_some()) {
            self.broke("shape", &line.id, format!("a {:?} line in a {kind} has the wrong fields", line.state));
        }
        for fact in &line.facts {
            let full = fact.ears.is_some() && fact.tries.is_some() && fact.in_heard.is_some() && fact.sound.is_some() && !fact.readings.is_empty();
            let more = fact.value.is_some() || fact.ears.is_some() || fact.tries.is_some() || fact.in_heard.is_some() || !fact.readings.is_empty();
            if (moving && (more || fact.state != State::Held)) || (!moving && !full) {
                self.broke("shape", &fact.id, format!("a fact of a {kind} has the wrong fields"));
            }
            if fact.question.is_some() && fact.state != State::Ask {
                self.broke("shape", &fact.id, "has a question and is not in ask");
            }
        }
    }

    fn order(&mut self, kind: &str, line: &Line, phase: Option<Phase>) {
        let Line { id, side, n, .. } = line;
        let fits = match kind {
            "line.words" | "line.final" => matches!(phase, None | Some(Phase::Words)),
            "line.settled" => phase == Some(Phase::Final),
            _ => phase == Some(Phase::Settled),
        };
        if !fits {
            self.broke("order", id, format!("{kind} after {}", phase.map_or("nothing".to_string(), |phase| format!("{phase:?}"))));
        }
        let name = match side {
            Side::Me => "me",
            Side::Them => "them",
            Side::Both | Side::Unknown => "both",
        };
        if *id != format!("{name}-{n}") {
            self.broke("line-id", id, "is not its side and its number");
        }
        let newest = self.newest.get(&(*side as u8)).copied().unwrap_or(0);
        if phase.is_none() {
            if *n != newest + 1 {
                self.broke("line-id", id, format!("is new after number {newest}"));
            }
            if self.lines.values().any(|entry| entry.phase == Phase::Words && entry.line.side == *side) {
                self.broke("one-moving", id, "starts while another line of its side is moving");
            }
        }
        self.newest.insert(*side as u8, newest.max(*n));
        if kind == "line.words" {
            let now = self.now;
            let times = self.pace.entry(*side as u8).or_default();
            times.push_back(now);
            if times.len() > 10 && now - times.pop_front().unwrap_or(0) < 1000 {
                self.broke("pace", id, "is the eleventh line.words of its side in one second");
            }
        }
    }

    /// One record by itself.
    fn record(&mut self, line: &Line) {
        let Line { id, state, start_ms, end_ms, ears, ear2, echo, cut, heard, shown, translation, facts, .. } = line;
        if *cut && (*state == State::Clear || facts.iter().any(|fact| fact.state == State::Clear)) {
            self.broke("cut", id, "was cut, and it is clear or something in it is");
        }
        if *start_ms > self.at_ms || end_ms.is_some_and(|end| end > self.at_ms) {
            self.broke("times", id, "is in the future");
        }
        if let Some(end) = end_ms {
            if end < start_ms {
                self.broke("times", id, "ends before it starts");
            } else if self.setting.clean && end - start_ms > 18_000 {
                self.broke("length", id, format!("is {} ms long", end - start_ms));
            }
        }
        let shown_units = Units::new(&shown.text);
        let heard_units = heard.as_ref().map(|heard| Units::new(&heard.text));
        let translated = translation.as_ref().map(|translation| Units::new(&translation.text));
        if shown_units.len().max(heard_units.as_ref().map_or(0, Units::len)) > 2000 {
            self.broke("length", id, "has more than 2,000 units");
        }
        if *echo && heard.as_ref().is_some_and(|heard| words(&heard.text).len() >= 3) {
            self.broke("echo", id, "is an echo and has 3 words or more");
        }
        if ear2.is_some() && *ears < 2 {
            self.broke("ears", id, "ear 2 has answered, and ears is below 2");
        }
        if *state != State::Moving && worst(facts).is_some_and(|worst| worst != *state) {
            self.broke("line-state", id, format!("is {state:?}, its worst fact is {:?}", worst(facts).expect("a fact")));
        }
        if facts.is_empty() && !matches!((state, cut), (State::Moving | State::Held, _) | (State::Clear, false) | (State::NotChecked, true)) {
            self.broke("line-state", id, format!("is {state:?} without a fact"));
        }
        let texts = [
            ("shown", shown.stable, &shown_units),
            ("translation", translation.as_ref().and_then(|t| t.stable), translated.as_ref().unwrap_or(&shown_units)),
        ];
        for (name, stable, units) in texts {
            if stable.is_some_and(|stable| stable > units.len() || !units.edge(stable)) {
                self.broke("stable", id, format!("{name}.stable does not end after a word"));
            }
        }
        if translation.as_ref().is_some_and(|translation| translation.state == TranslationState::Settled && translation.stable.is_some()) {
            self.broke("stable", id, "a settled translation has a stable");
        }

        let (mut seen, mut end) = (HashSet::new(), 0);
        for fact in facts {
            if !fact.id.starts_with(&format!("{id}/f")) || number_of(&fact.id).is_none_or(|k| k == 0) || !seen.insert(fact.id.as_str()) {
                self.broke("fact-list", &fact.id, "its id is not <line>/f<k>, or stands twice");
            }
            let mut right = true;
            for (name, place, units) in [
                ("in_heard", fact.in_heard, heard_units.as_ref()),
                ("in_shown", Some(fact.in_shown), Some(&shown_units)),
                ("in_translation", fact.in_translation, translated.as_ref()),
            ] {
                let wrong = match (place, units) {
                    (Some(place), Some(units)) => units.wrong(place),
                    (Some(_), None) => Some("has no text"),
                    _ => None,
                };
                if let Some(wrong) = wrong {
                    self.broke("place", &fact.id, format!("{name} {wrong}"));
                    right = false;
                }
            }
            if fact.in_shown[0] < end {
                self.broke("fact-list", &fact.id, "does not stand behind the fact before it");
            }
            end = end.max(fact.in_shown[1]);
            if right && *state != State::Moving {
                self.fact(line, fact, &shown_units, heard_units.as_ref());
            }
        }
        if let (Some(translation), Some(units)) = (translation, &translated)
            && *state != State::Moving
        {
            for doubt in &translation.doubt {
                if let Some(wrong) = units.wrong(doubt.at) {
                    self.broke("place", id, format!("a doubt of the translation {wrong}"));
                }
                if doubt.fact_id.as_ref().is_some_and(|fact| !seen.contains(fact.as_str())) {
                    self.broke("fact-list", id, "a doubt of the translation names a fact that is not in the line");
                }
            }
            self.in_translation(line, units);
        }
    }

    /// One fact of a finished line.
    fn fact(&mut self, line: &Line, fact: &Fact, shown: &Units, heard: Option<&Units>) {
        let Fact { id, kind, value, state, ears, tries, readings, missing, range, per, sound, in_heard, in_shown, .. } = fact;
        if let Some([from, to]) = *sound
            && (from >= to || from < line.start_ms || line.end_ms.is_some_and(|end| to > end))
        {
            self.broke("times", id, "its sound is not a part of the line");
        }
        if tries.is_some_and(|tries| tries > 3) {
            self.broke("tries", id, "has more than 3 tries");
        }
        // The user's own list may write a name in another way than the ear did.
        let named = || readings.iter().find(|one| kind == "name" && one.value.as_ref().is_some_and(|value| !value.is_null()));
        match readings.iter().find(|one| same(reads(one), worth(fact))).or_else(named) {
            None => self.broke("readings", id, "no reading has its value"),
            Some(mine) if Some(mine.ears) != *ears => self.broke("ears", id, "its ears are not those of its reading"),
            _ => {}
        }
        // Two that nobody can read are one only in the same words.
        let twice = |one: &Reading, other: &Reading| same(reads(one), reads(other)) && (one.value.is_some() || one.text == other.text);
        if (0..readings.len()).any(|k| readings[..k].iter().any(|one| twice(one, &readings[k]))) {
            self.broke("readings", id, "a reading stands twice");
        }
        if readings.iter().any(|one| is_last_piece(reads(one).value, &one.text) || says(fact, reads(one), &one.text, line.lang.as_deref()) == Some(false)) {
            self.broke("readings", id, "the text of a reading says another number than its value");
        }
        if *state == State::Clear && value.is_none() {
            self.broke("readings", id, "is clear, and its value is not known");
        }
        if *state == State::Ask && (kind == "word" || readings.len() < 2) {
            self.broke("readings", id, "asks without two readings, or about an ordinary word");
        }
        let lang = line.lang.as_deref();
        // In its own words, or in other words for the same number (fifteen percent for 15%).
        let stands = |reading: &Reading, spoken: &str| spoken.contains(bare(&reading.text)) || says(fact, reads(reading), spoken, lang) == Some(true);
        let in_heard = in_heard.and_then(|place| heard?.at(place)).unwrap_or_default();
        // An engine writes a "not" into the word beside it, موكراتشي for مو كراتشي: then the place covers that whole word.
        let apart = |spoken: &str| line.shown.names.then(|| part(spoken, lang.unwrap_or_default(), None).text);
        if readings.first().is_some_and(|first| !stands(first, &in_heard) && !apart(&in_heard).is_some_and(|spoken| stands(first, &spoken))) {
            self.broke("covers", id, "in_heard does not cover the words of reading 0");
        }
        let now = shown.at(*in_shown).unwrap_or_default();
        if *state == State::Clear && is_last_piece(value.as_ref(), &now) {
            self.broke("covers", id, "is clear, and its words are two pieces of another number");
        }
        if *state == State::Ask {
            if readings.iter().any(|one| says(fact, reads(one), &now, lang) == Some(false)) {
                self.broke("covers", id, "one of its readings does not stand at in_shown");
            }
        } else if value.as_ref().is_some_and(Value::is_null) {
            if *state == State::Clear && readings.iter().any(|one| says(fact, reads(one), &now, lang) == Some(true)) {
                self.broke("covers", id, "was never said, and its words still stand there");
            }
        } else if kind != "name" || !line.shown.names {
            let mine = |reading: &&Reading| *state != State::Clear || missing.iter().any(|text| text == "shown") || same(reads(reading), worth(fact));
            let there = readings.iter().filter(mine).any(|reading| stands(reading, &now));
            // Ear 2 may write a value in its own way, so there only another number is wrong.
            if !there && (line.shown.from == Ear::Ear1 || says(fact, worth(fact), &now, lang) == Some(false)) {
                self.broke("covers", id, "in_shown does not cover the words of its reading");
            }
        } else {
            // Written the way the user's list does: the same sound, never another name (4.2). A form in other letters cannot be compared here.
            let own = value.iter().chain(readings.iter().filter_map(|one| one.value.as_ref())).filter_map(Value::as_str);
            let forms: Vec<&str> = own.chain(readings.iter().map(|one| one.text.as_str())).filter(|form| !form.is_empty() && is_latin(form) == is_latin(&now)).collect();
            if !forms.is_empty() && !forms.iter().any(|form| now.contains(form) || name_sound(form) == name_sound(&now)) {
                self.broke("covers", id, "in_shown has another name than an ear heard");
            }
        }
        if let Some(range) = range {
            let other = line.facts.iter().find(|one| one.id == range.with);
            let fits = |other: &Fact| {
                other.range.as_ref().is_some_and(|back| back.with == *id && (back.end == RangeEnd::Low) != (range.end == RangeEnd::Low))
            };
            if !other.is_some_and(fits) {
                self.broke("partners", id, "the other end of its range does not point back");
            } else if other.is_some_and(|other| (other.state == State::Clear) != (*state == State::Clear)) {
                self.broke("partners", id, "is not clear together with the other end of its range");
            }
        }
        if let Some(per) = per
            && *state == State::Clear
        {
            let mut said = line.facts.iter().filter(|one| one.kind == "per" && one.value.as_ref().and_then(Value::as_str) == Some(per)).peekable();
            if said.peek().is_some() && !said.any(|one| one.state == State::Clear) {
                self.broke("partners", id, "is clear before its per");
            }
        }
    }

    /// A settled translation says every fact or has a doubt there; a moving one may be wrong only behind `stable`.
    fn in_translation(&mut self, line: &Line, units: &Units) {
        let Some(translation) = line.translation.as_ref().filter(|translation| !translation.text.is_empty()) else { return };
        let settled = translation.state == TranslationState::Settled;
        for fact in &line.facts {
            let doubted = |place: Option<[usize; 2]>| {
                translation.doubt.iter().any(|doubt| doubt.fact_id.as_ref() == Some(&fact.id) || place.is_some_and(|place| overlap(doubt.at, place)))
            };
            let never = fact.value.as_ref().is_some_and(Value::is_null);
            let Some(place) = fact.in_translation else {
                let told = fact.missing.iter().any(|text| text == "translation") || never;
                if self.setting.facts_read && settled && !told && !doubted(None) {
                    self.broke("translation", &fact.id, "the settled translation leaves it out without a doubt");
                }
                continue;
            };
            if doubted(Some(place)) || (!settled && place[0] >= translation.stable.unwrap_or(0)) {
                continue;
            }
            let now = units.at(place).unwrap_or_default();
            let says = |said: Said| says(fact, said, &now, Some(&translation.lang));
            let wrong = match fact.state {
                State::Ask => fact.readings.iter().any(|one| says(reads(one)) == Some(false)),
                _ if never => fact.readings.iter().any(|one| says(reads(one)) == Some(true)),
                _ => says(worth(fact)) == Some(false),
            };
            if wrong {
                self.broke("translation", &fact.id, "the translation says another number there without a doubt");
            }
        }
    }

    fn new_facts(&mut self, line: &Line, highest: u32) {
        let mut new: Vec<u32> = line.facts.iter().filter_map(|fact| number_of(&fact.id)).filter(|k| *k > highest).collect();
        new.sort_unstable();
        if new.iter().enumerate().any(|(i, k)| *k != highest + 1 + i as u32) {
            self.broke("fact-list", &line.id, format!("a new fact does not have the next number after {highest}"));
        }
    }

    /// A value has never more ears than engines can have heard it: those of its line, and each other one that listened again. That
    /// is not more than one a try. The tries start again when our user wants it heard once more, and the quiet check of a fact that
    /// is still held is in none of them.
    fn engines(&mut self, kind: &str, line: &Line, fact_id: Option<&str>, by: Option<&str>, old: Option<&Entry>) -> BTreeMap<String, u32> {
        let mut unseen = old.map(|entry| entry.unseen.clone()).unwrap_or_default();
        let of = |line: &Line| line.facts.iter().find(|fact| Some(fact.id.as_str()) == fact_id).map(|fact| (fact.tries.unwrap_or(0), fact.state));
        if let (Some(id), Some((had, before)), Some((has, _))) = (fact_id, old.and_then(|entry| of(&entry.line)), of(line)) {
            let more = match (kind, by) {
                ("fact.checking", Some("user")) if has <= had => had,
                ("fact.clear", Some("listen_again")) if before == State::Held => 1,
                // The quiet check of a line that was cut makes nothing clear.
                ("fact.not_checked", _) if before == State::Held && old.is_some_and(|old| old.was_cut) => 1,
                _ => 0,
            };
            *unseen.entry(id.to_string()).or_default() += more;
        }
        for fact in &line.facts {
            let most = line.ears + fact.tries.unwrap_or(0) + unseen.get(&fact.id).copied().unwrap_or(0);
            let counted = fact.readings.iter().map(|reading| reading.ears).chain(fact.ears).max().unwrap_or(1);
            if counted > most {
                self.broke("ears", &fact.id, format!("has ears {counted}, and {most} engines at most can have heard it"));
            }
        }
        unseen
    }

    /// From its first `fact.checking` to the message that ends it, a round names the command that began it.
    fn round(&mut self, kind: &str, line: &Line, fact_id: Option<&str>, by: Option<&str>, command: Option<String>, old: Option<&Entry>) {
        let of = |line: &Line| line.facts.iter().find(|fact| Some(fact.id.as_str()) == fact_id).map(|fact| (fact.state, fact.tries));
        if let Some(id) = fact_id {
            let (before, now, by_user) = (old.and_then(|entry| of(&entry.line)), of(line), by == Some("user"));
            let is_new = before.is_none_or(|before| before.0 != State::Checking || (by_user && now.is_some_and(|now| now.1 <= before.1)));
            if kind == "fact.checking" && is_new {
                self.rounds.insert(id.to_string(), command.clone().filter(|_| by_user));
            }
            if command != self.rounds.get(id).cloned().flatten() {
                let what = if command.is_some() {
                    "names a command that did not begin this round"
                } else {
                    "does not name the command that began this round"
                };
                self.broke("round", id, format!("a {kind} {what}"));
            }
        } else if command.is_some() {
            self.broke("shape", &line.id, format!("a {kind} names a command"));
        }
        for fact in line.facts.iter().filter(|fact| fact.state != State::Checking) {
            self.rounds.remove(&fact.id);
        }
    }

    // ---- from one record to the next

    fn steady_parts(&mut self, line: &Line, old: &Line) {
        let id = &line.id;
        if line.start_ms != old.start_ms || (old.end_ms.is_some() && line.end_ms != old.end_ms) {
            self.broke("times", id, "its start or its end changed");
        }
        if line.ears < old.ears {
            self.broke("ears", id, "its ears went down");
        }
        match (&old.translation, &line.translation) {
            (Some(a), Some(b)) if a.lang == b.lang => {}
            (None, None) => {}
            _ => self.broke("translation", id, "its translation came later, went away or changed its language"),
        }
        if old.heard.is_some() && line.heard != old.heard {
            self.broke("heard", id, "heard changed after line.final");
        }
    }

    /// While the person speaks: what is stable stays, and nothing gets shorter.
    fn speaking(&mut self, line: &Line, old: &Line) {
        let moving = line.state == State::Moving;
        // The user's own list may write a name in another way at line.final, so there the words of ear 1 count.
        let now = line.heard.as_ref().map_or(&line.shown.text, |heard| &heard.text);
        let translations = (old.translation.as_ref(), line.translation.as_ref());
        let mut texts = vec![("shown", (&old.shown.text, old.shown.stable), (now, line.shown.stable))];
        if let (Some(a), Some(b)) = translations {
            texts.push(("translation", (&a.text, a.stable), (&b.text, b.stable)));
        }
        for (name, (before, firm), (now, stable)) in texts {
            let firm = firm.unwrap_or(0);
            if moving && stable.unwrap_or(0) < firm {
                self.broke("stable", &line.id, format!("{name}.stable went down"));
            }
            if Units::new(now).before(firm) != Units::new(before).before(firm) {
                self.broke("stable", &line.id, format!("{name}.text changed in its stable part"));
            }
            if moving && len(now) < len(before) {
                self.broke("stable", &line.id, format!("{name}.text got shorter"));
            }
        }
    }

    /// At `line.final` the words on the screen are the ones ear 1 heard. Only a fact may be written in another way, when `names` says so.
    fn final_words(&mut self, line: &Line) {
        let heard = line.heard.as_ref().map(|heard| heard.text.as_str()).unwrap_or_default();
        let in_heard: Vec<[usize; 2]> = line.facts.iter().filter_map(|fact| own_place(heard, fact)).collect();
        let in_shown: Vec<[usize; 2]> = line.facts.iter().map(|fact| fact.in_shown).collect();
        let same = heard == line.shown.text || (line.shown.names && only_facts((heard, &in_heard), (&line.shown.text, &in_shown), line.lang.as_deref()));
        if !same || line.shown.from != Ear::Ear1 {
            self.broke("words", &line.id, "line.final does not show what ear 1 heard");
        }
        for fact in &line.facts {
            if fact.state != State::Held || fact.tries != Some(0) {
                self.broke("fact-state", &fact.id, format!("is {:?} at line.final", fact.state));
            }
        }
    }

    /// `cleared` is the fact that a `fact.clear` is about: with its value its kind may change. `about` is the one of any later message,
    /// `None` at `line.settled`.
    fn kept(&mut self, line: &Line, old: &Line, cleared: Option<&str>, about: Option<&str>) {
        let went = |fact: &Fact| line.facts.iter().all(|now| now.id != fact.id);
        for before in &old.facts {
            let Some(now) = line.facts.iter().find(|fact| fact.id == before.id) else {
                if !whole_of(before, line, old).is_some_and(|whole| about.is_none_or(|id| id == whole.id)) {
                    self.broke("fact-list", &before.id, "went away");
                }
                continue;
            };
            if old.facts.iter().any(|piece| went(piece) && whole_of(piece, line, old).is_some_and(|whole| whole.id == now.id)) {
                continue; // it has another value now, on the words of both
            }
            fn whole<'a>(fact: &'a Fact, reading: &'a Reading) -> Said<'a> {
                Said { kind: Some(reading.kind.as_deref().unwrap_or(&fact.kind)), ..reads(reading) }
            }
            let lost = |(k, reading): (usize, &Reading)| {
                let is_same = |one: &Reading| same(whole(now, one), whole(before, reading)) && one.text == reading.text && one.ears >= reading.ears;
                !now.readings.get(k).is_some_and(is_same)
            };
            if before.readings.iter().enumerate().any(lost) {
                self.broke("readings", &before.id, "a reading changed or went away");
            }
            let may_change = cleared == Some(before.id.as_str()) && worth(now) != worth(before);
            if (now.kind != before.kind && !may_change) || now.sound != before.sound || now.in_heard != before.in_heard {
                self.broke("fact-list", &before.id, "its kind, its sound or its place in heard changed");
            }
        }
    }

    fn settled(&mut self, line: &Line, old: &Line, changed: bool) {
        let id = &line.id;
        self.kept(line, old, None, None);
        if changed != (line.shown.text != old.shown.text) {
            self.broke("changed", id, format!("changed is {changed}, and the text says otherwise"));
        }
        // A name, a coin or a "not" that is found only now may be written its usual way too, in this one message (4.2). All other words are still
        // the ones that ear 1 heard.
        let heard = line.heard.as_ref().map(|heard| heard.text.as_str()).unwrap_or_default();
        let in_heard: Vec<[usize; 2]> = line.facts.iter().filter_map(|fact| own_place(heard, fact)).collect();
        let in_shown: Vec<[usize; 2]> = line.facts.iter().map(|fact| fact.in_shown).collect();
        let same = || line.shown.names && only_facts((heard, &in_heard), (&line.shown.text, &in_shown), line.lang.as_deref());
        if line.shown.from == Ear::Ear1 && line.shown.text != old.shown.text && !same() {
            self.broke("words", id, "the words changed, and they are still those of ear 1");
        }
        if line.shown.from == Ear::Ear2 && line.facts.iter().any(|fact| fact.state == State::Checking) {
            self.broke("words", id, "has a doubt and does not keep the words of ear 1");
        }
        if line.shown.corrected {
            self.broke("words", id, "is corrected before anybody listened again");
        }
        let ends = if line.cut { State::NotChecked } else { State::Clear };
        if line.facts.is_empty() && line.state != ends {
            self.broke("line-state", id, format!("has no fact and is {:?} after line.settled", line.state));
        }
        if line.cut != old.cut {
            self.broke("cut", id, "was cut, or was not, and line.settled says something else");
        }
        for fact in &line.facts {
            if !matches!(fact.state, State::Held | State::Clear | State::Checking | State::NotChecked) {
                self.broke("fact-state", &fact.id, format!("is {:?} at line.settled", fact.state));
            }
            if fact.tries.unwrap_or(0) > 1 {
                self.broke("tries", &fact.id, "has more than one try at line.settled");
            }
            if fact.state == State::Clear {
                self.two_ears(fact);
            }
        }
    }

    fn two_ears(&mut self, fact: &Fact) {
        if ["not", "yesno", "name"].contains(&fact.kind.as_str()) && fact.ears.unwrap_or(0) < 2 {
            self.broke("ears", &fact.id, format!("is a {} and clear with one ear", fact.kind));
        }
    }

    fn later(&mut self, kind: &str, line: &Line, entry: &Entry, fact_id: Option<&str>, changed: Option<bool>, by: Option<&str>) {
        let old = &entry.line;
        let id = &line.id;
        self.kept(line, old, fact_id.filter(|_| kind == "fact.clear"), Some(fact_id.unwrap_or_default()));
        let is_tap = kind == "fact.clear" && by == Some("tap");
        if line.cut != old.cut && (line.cut || !is_tap) || (line.cut && is_tap) {
            self.broke("cut", id, format!("cut was {}, and is {} in a {kind}", old.cut, line.cut));
        }
        let is_sure = |fact: &&Fact| fact.state == State::Clear && !entry.known.contains(&fact.id);
        if let Some(fact) = line.facts.iter().find(is_sure).filter(|_| entry.was_cut && !is_tap) {
            self.broke("cut", &fact.id, format!("is clear in a line that was cut, by a {kind} that is no tap"));
        }
        let fact = fact_id.and_then(|fact_id| line.facts.iter().find(|fact| fact.id == fact_id));
        if fact_id.is_some() && fact.is_none() {
            return self.broke("fact-list", fact_id.unwrap_or_default(), "is not in the line of its message");
        }
        let is_per = |a: &Fact, b: &Fact| a.kind == "per" && b.per.is_some() && a.value.as_ref().and_then(Value::as_str) == b.per.as_deref();
        let partner = |one: &Fact| {
            fact.is_some_and(|fact| {
                one.id == fact.id || one.range.as_ref().is_some_and(|range| range.with == fact.id) || is_per(one, fact) || is_per(fact, one)
            })
        };
        for now in &line.facts {
            let mine = fact.is_some_and(|fact| fact.id == now.id);
            let Some(before) = old.facts.iter().find(|one| one.id == now.id) else {
                if !mine || kind != "fact.checking" {
                    self.broke("fact-state", &now.id, format!("is new in a {kind}"));
                }
                continue;
            };
            if (now.state != before.state || worth(now) != worth(before)) && !partner(now) {
                self.broke("fact-state", &now.id, format!("changed from {:?} to {:?} in a {kind} about another fact", before.state, now.state));
            }
            let (had, has) = (before.tries.unwrap_or(0), now.tries.unwrap_or(0));
            let again = kind == "fact.checking" && mine;
            if if again { has > had + 1 || (has < had && by != Some("user")) } else { has != had } {
                self.broke("tries", &now.id, format!("had {had} tries, now {has}, in a {kind}"));
            }
        }
        if let Some(fact) = fact {
            self.fact_message(kind, line, entry, fact, changed, by);
        }
        self.later_words(kind, line, entry, fact, &partner);
        if line.shown.from != old.shown.from || line.shown.names != old.shown.names || (old.shown.corrected && !line.shown.corrected) {
            self.broke("words", id, "from, names or corrected changed after line.settled");
        }
    }

    fn fact_message(&mut self, kind: &str, line: &Line, entry: &Entry, fact: &Fact, changed: Option<bool>, by: Option<&str>) {
        let id = &fact.id;
        let before = entry.line.facts.iter().find(|one| one.id == *id).map(|fact| fact.state);
        let (becomes, from): (State, &[State]) = match kind {
            "fact.checking" => (State::Checking, &[State::Held, State::Clear, State::Checking, State::Ask, State::Unsure, State::NotChecked]),
            // Nobody else can say it of a line that was cut.
            "fact.clear" if entry.was_cut && by == Some("tap") => (State::Clear, &[State::Held, State::Checking, State::Ask, State::NotChecked]),
            "fact.clear" => (State::Clear, &[State::Held, State::Checking, State::Ask]),
            "fact.ask" => (State::Ask, &[State::Checking]),
            "fact.unsure" => (State::Unsure, &[State::Held, State::Checking]),
            // From 1.2.1 on: a doubt that only one ear ever read has no "A or B?" to ask, so it may end here too.
            _ if fact.readings.len() == 1 => (State::NotChecked, &[State::Held, State::Checking]),
            _ => (State::NotChecked, &[State::Held]),
        };
        if fact.state != becomes || before.is_some_and(|before| !from.contains(&before)) {
            self.broke("fact-state", id, format!("goes from {before:?} to {:?} in a {kind}", fact.state));
        }
        if kind == "fact.checking" && by == Some("ears") && !matches!(before, Some(State::Held | State::Checking)) {
            let late = self.now.saturating_sub(self.setting.clock.steady(line.end_ms.unwrap_or(0)).max(entry.held_up));
            if late > OPEN_MS {
                self.broke("late-doubt", id, format!("is doubted by the ears {late} ms after the end of its line"));
            }
        }
        if kind != "fact.clear" {
            return;
        }
        let first = fact.readings.first().map(reads);
        if changed.is_some_and(|changed| changed == first.is_some_and(|first| same(first, worth(fact)))) {
            self.broke("changed", id, "changed does not say whether the value is another one than ear 1 wrote");
        }
        if changed == Some(true) && !line.shown.corrected {
            self.broke("words", id, "is not what ear 1 wrote, and corrected is not true");
        }
        let person = matches!(by, Some("answer" | "tap"));
        if before == Some(State::Ask) && !person {
            self.broke("answer", id, "was an open question, and an ear closed it");
        }
        if !person {
            self.two_ears(fact);
        }
        if by == Some("answer") {
            let says = |one: &Fact| one.state == State::Clear && one.ears >= Some(2) && same(worth(one), Said { unit: None, ..worth(fact) });
            let said = |entry: &Entry| {
                let other = &entry.line;
                entry.phase == Phase::Settled && other.side == line.side && other.n > line.n && !other.echo && other.facts.iter().any(says)
            };
            if before != Some(State::Ask) || !self.lines.values().any(said) {
                self.broke("answer", id, "no later line of its side says this value with both ears");
            }
        }
    }

    /// After `line.settled` only the words of the fact in the message change, and its partner's.
    fn later_words(&mut self, kind: &str, line: &Line, entry: &Entry, fact: Option<&Fact>, partner: &dyn Fn(&Fact) -> bool) {
        let old = &entry.line;
        if line.shown.text == old.shown.text {
            return;
        }
        let places = |of: &Line, other: &Line| -> Vec<[usize; 2]> {
            of.facts.iter().filter(|one| partner(one) && other.facts.iter().any(|fact| fact.id == one.id)).map(|one| one.in_shown).collect()
        };
        let place = fact.and_then(|fact| old.facts.iter().find(|one| one.id == fact.id)).map(|fact| fact.in_shown);
        let inside = place.is_some_and(|place| only_there(&old.shown.text, place, &line.shown.text))
            || Units::new(&old.shown.text).around(&places(old, line)) == Units::new(&line.shown.text).around(&places(line, old));
        if !matches!(kind, "fact.ask" | "fact.clear") || !inside {
            self.broke("words", &line.id, format!("shown.text changed outside the words of its fact in a {kind}"));
        }
        // An old number never stands in the translation without a mark.
        let (Some(fact), Some(before), Some(now)) = (fact, &old.translation, &line.translation) else { return };
        let Some(was) = old.facts.iter().find(|one| one.id == fact.id) else { return };
        let marked = now.doubt.iter().any(|doubt| doubt.fact_id.as_ref() == Some(&fact.id));
        if self.setting.facts_read && now.state == TranslationState::Settled && !now.text.is_empty() && now.text == before.text && !marked {
            let number = says(was, worth(was), &Units::new(&now.text).at(was.in_translation.unwrap_or([0, 0])).unwrap_or_default(), Some(&now.lang));
            if worth(was) != worth(fact) && number == Some(true) {
                self.broke("translation", &fact.id, "changed, and its old words stand in a settled translation without a doubt");
            }
        }
    }

    // ---- limits

    fn time(&mut self, kind: &str, line: &Line, entry: &mut Entry) {
        let id = &line.id;
        self.done(&format!("{id} breaks"));
        if kind == "line.words" {
            return;
        }
        self.done(&format!("{id} ends"));
        let now = self.now;
        let spoken = self.setting.clock.steady(line.end_ms.unwrap_or(0));
        if kind == "line.final" && now >= spoken + HELD_UP_MS {
            entry.held_up = now;
        }
        let end = spoken.max(entry.held_up);
        if kind == "line.final" {
            self.must(format!("{id} settled"), now.max(end + SETTLED_MS), "limit", "is not settled 1.5 s after its end");
            if line.translation.as_ref().is_some_and(|translation| translation.state == TranslationState::Moving) {
                self.must(format!("{id} translation"), now.max(end + OPEN_MS), "limit", "its translation is not settled 6.0 s after its end");
            }
        }
        if kind == "line.settled" {
            self.done(&format!("{id} settled"));
            self.settled_ms.push(now.saturating_sub(end));
        }
        for fact in &line.facts {
            let before = entry.line.facts.iter().find(|one| one.id == fact.id).filter(|_| entry.phase != Phase::Words).map(|one| one.state);
            let name = format!("{} open", fact.id);
            let told = format!("{} told", fact.id);
            if kind.starts_with("fact.") {
                self.done(&told);
            }
            let restarts = kind == "fact.checking" && fact.tries == Some(1) && before == Some(State::Checking);
            if before == Some(fact.state) && !restarts {
                continue;
            }
            entry.since.insert(fact.id.clone(), now);
            if matches!(fact.state, State::Held | State::Checking) {
                self.must(name, now + OPEN_MS, "limit", format!("is {:?} for more than 6.0 s", fact.state));
            } else {
                self.done(&name);
            }
            if kind == "line.settled" && fact.state == State::Checking {
                self.must(told, now + AT_ONCE_MS, "told", "is checking since line.settled, and no fact.checking came");
            }
        }
        let Some(translation) = &line.translation else { return };
        let name = format!("{id} translation");
        let was = entry.line.translation.as_ref().map(|translation| translation.state);
        if translation.state == TranslationState::Settled {
            self.done(&name);
            // One that stays empty says that nobody translates this line.
            if was == Some(TranslationState::Moving) && !translation.text.is_empty() && kind != "fact.clear" && kind != "fact.ask" {
                self.translated_ms.push(now.saturating_sub(end));
            }
        } else if kind.starts_with("fact.") && line.shown.text != entry.line.shown.text {
            // Without a single word yet nothing of it is old: it has its 6.0 s from the end of the line.
            if !translation.text.is_empty() || was == Some(TranslationState::Settled) {
                self.must(name, now + TRANSLATED_MS, "limit", "its translation is not settled 3.0 s after its words changed");
            }
        }
    }

    fn line_gone(&mut self, gone: &LineGone) {
        let id = &gone.line_id;
        if !["echo", "empty"].contains(&gone.reason.as_str()) {
            self.broke("shape", id, "goes for a reason the contract does not know");
        }
        let Some(mut entry) = self.lines.remove(id).filter(|entry| entry.phase != Phase::Gone) else {
            return self.broke("order", id, "goes and is not there");
        };
        self.withdrawn(&entry.line, None);
        self.limits.retain(|name, _| name.split([' ', '/']).next() != Some(id));
        entry.phase = Phase::Gone;
        self.lines.insert(id.clone(), entry);
    }

    // ---- cards, sentences and the deal

    /// What stands on a line has to be gone before the line changes there.
    fn withdrawn(&mut self, old: &Line, now: Option<&Line>) {
        let same_fact = |fact: &&Fact| {
            let after = now.and_then(|now| now.facts.iter().find(|one| one.id == fact.id));
            after.is_some_and(|after| after.state == fact.state && worth(after) == worth(fact) && after.per == fact.per)
        };
        let moved: Vec<&Fact> = old.facts.iter().filter(|fact| !same_fact(fact)).collect();
        let text = now.map(|now| now.shown.text.as_str());
        if moved.is_empty() && text == Some(&old.shown.text) {
            return;
        }
        let units = Units::new(&old.shown.text);
        let touched = |line_id: &str, fact_id: Option<&str>, quote: Option<&str>| -> bool {
            if line_id != old.id {
                return false;
            }
            let Some(text) = text else { return true };
            if let Some(fact_id) = fact_id {
                return moved.iter().any(|fact| fact.id == fact_id);
            }
            let Some(quote) = quote else { return text != old.shown.text };
            let place = old.shown.text.find(quote).map(|byte| len(&old.shown.text[..byte])).map(|from| [from, from + len(quote)]);
            let covers = place.is_some_and(|place| units.at(place).is_some() && moved.iter().any(|fact| overlap(place, fact.in_shown)));
            covers || !text.contains(quote)
        };
        let why = |why: &Why| touched(&why.line_id, why.fact_id.as_deref(), None);
        let proof = |list: &[Proof]| {
            list.iter().any(|proof| match proof {
                Proof::ThisCall { line_id, fact_id, quote, .. } => touched(line_id, fact_id.as_deref(), Some(quote)),
                _ => false,
            })
        };
        // A point tells of the whole line: its words, and every fact that was clear.
        let told = text != Some(&old.shown.text) || moved.iter().any(|fact| fact.state == State::Clear);
        let mut stays: Vec<(String, &str)> = Vec::new();
        if let Some(card) = &self.card
            && (card.why.as_ref().is_some_and(why) || card.proof.as_deref().is_some_and(proof))
        {
            stays.push((card.id.clone(), "check.gone"));
        }
        for say in self.say.iter().chain(self.earlier()) {
            if (why(&say.why) && !on_sources(say)) || proof(&say.sources) || (told && say.points.iter().any(|point| point.line_id == old.id)) {
                stays.push((say.id.clone(), "say.gone"));
            }
        }
        for item in &self.deal.items {
            if item.deal.as_ref().is_some_and(|deal| proof(&deal.proof)) || item.offer.as_ref().is_some_and(|offer| proof(&offer.proof)) {
                stays.push((item.id.clone(), "agreed.changed"));
            }
        }
        for (id, first) in stays {
            self.broke("withdrawn", &id, format!("stands on {}, which changes now: {first} comes first", old.id));
        }
    }

    /// The answers that only the side panel shows.
    fn earlier(&self) -> impl Iterator<Item = &Say> {
        self.answers.values().filter(|answer| self.say.as_ref().is_none_or(|say| say.id != answer.id))
    }

    fn of_file(&mut self, id: &str, file: Option<&String>) {
        if file.is_some() && file != self.state.as_ref().and_then(|state| state.file_id.as_ref()) {
            self.broke("file", id, "is of another file than the call");
        }
    }

    /// Whether the line and the fact may be used: settled and clear, or for a question `ask`.
    fn usable(&mut self, id: &str, line_id: &str, fact_id: Option<&str>, may_ask: bool) -> bool {
        let entry = self.lines.get(line_id).filter(|entry| entry.phase != Phase::Gone);
        let wrong = match entry {
            None => Some("a line that is not there".to_string()),
            Some(entry) if entry.phase != Phase::Settled => Some(format!("{line_id} before its line.settled")),
            Some(entry) if entry.line.side == Side::Both => Some(format!("{line_id}, where one microphone hears everybody")),
            Some(entry) => {
                let facts = &entry.line.facts;
                let fact = facts.iter().find(|fact| Some(fact.id.as_str()) == fact_id);
                let open = facts.iter().find(|fact| ["not", "yesno"].contains(&fact.kind.as_str()) && fact.state != State::Clear);
                match (fact_id, fact) {
                    (Some(name), None) => Some(format!("{name}, which is not there")),
                    (_, Some(fact)) if may_ask && fact.state == State::Ask => None,
                    (_, Some(fact)) if fact.state != State::Clear || fact.value.as_ref().is_none_or(Value::is_null) => {
                        Some(format!("{}, which is {:?}", fact.id, fact.state))
                    }
                    _ if entry.line.cut => Some(format!("{line_id}, which was cut")),
                    _ => open.map(|fact| format!("{line_id}, where {} is {:?}", fact.id, fact.state)),
                }
            }
        };
        if let Some(wrong) = &wrong {
            self.broke("used", id, format!("uses {wrong}"));
        }
        wrong.is_none()
    }

    fn proofs(&mut self, id: &str, list: &[Proof]) {
        for proof in list {
            let Proof::ThisCall { line_id, fact_id, start_ms, end_ms, said_by, quote, quote_lang } = proof else { continue };
            if !self.usable(id, line_id, fact_id.as_deref(), false) {
                continue;
            }
            let line = &self.lines[line_id].line;
            let at = line.shown.text.find(quote.as_str()).map(|byte| len(&line.shown.text[..byte])).map(|from| [from, from + len(quote)]);
            let inside = start_ms < end_ms && *start_ms >= line.start_ms && line.end_ms.is_none_or(|end| *end_ms <= end);
            let lang = line.lang.as_ref().is_none_or(|lang| lang == quote_lang);
            let open = at.and_then(|at| line.facts.iter().find(|fact| fact.state != State::Clear && overlap(at, fact.in_shown)));
            let (open, fits) = (open.map(|fact| fact.id.clone()), *said_by == line.side && inside && lang && at.is_some());
            if !fits {
                self.broke("proof", id, format!("its proof is not what {line_id} says, by that side, there"));
            }
            if let Some(open) = open {
                self.broke("used", id, format!("quotes {open}, which is not clear"));
            }
        }
    }

    fn check_card(&mut self, card: Card) {
        let id = card.id.clone();
        let old = self.card.take();
        let new = old.as_ref().is_none_or(|old| old.id != id);
        if let Some(old) = old.filter(|_| new) {
            self.broke("one-card", &id, format!("comes while {} is open", old.id));
        }
        self.of_file(&id, card.file_id.as_ref());
        let level = match card.check {
            1..=6 => CardLevel::Amber,
            7 => CardLevel::Red,
            8 => CardLevel::Teal,
            _ => CardLevel::Green,
        };
        let proof = card.proof.as_deref().unwrap_or_default();
        if card.level != level || !(1..=9).contains(&card.check) || (proof.is_empty() && !matches!(card.check, 7 | 8)) {
            self.broke("card", &id, format!("of check {} has another level or no proof", card.check));
        }
        match &card.why {
            None => self.broke("card", &id, "has no why"),
            Some(why) => drop(self.usable(&id, &why.line_id, why.fact_id.as_deref(), card.check == 7)),
        }
        self.proofs(&id, proof);
        if let Some(wrong) = (card.check == 4).then(|| card.vars.as_ref().and_then(wrong_week)).flatten() {
            self.broke("day-off", &id, wrong);
        }
        if card.since_ms.is_none_or(|since| since > self.at_ms) {
            self.broke("times", &id, "has no since_ms, or one in the future");
        }
        let rules: Vec<String> =
            proof.iter().filter_map(|proof| if let Proof::Rule { text, .. } = proof { Some(text.clone()) } else { None }).collect();
        if !card.private && (card.check == 6 || !rules.is_empty()) {
            self.broke("private", &id, "stands on a rule and is not private");
        }
        self.secrets.extend(rules);
        if card.check == 9 && self.deal.state != AgreedState::Agreed {
            self.broke("agreed", &id, "says that both agreed, and the deal does not");
        }
        // A card that a question took the place of comes back, and that is no new card.
        let is_back = self.replaced.remove(&id);
        if new && !is_back && !matches!(card.check, 1 | 7) {
            if self.last_card.is_some_and(|last| self.now - last < CARD_MS) {
                self.broke("card-pace", &id, "is new less than 20 s after another new one");
            }
            self.last_card = Some(self.now);
        }
        self.cards.insert(id);
        self.card = Some(card);
    }

    fn check_gone(&mut self, gone: &CardGone) {
        if self.card.take_if(|card| card.id == gone.card_id).is_none() {
            self.broke("one-card", &gone.card_id, "goes and is not open");
        }
        if gone.reason == "replaced" {
            self.replaced.insert(gone.card_id.clone());
        }
        self.reason(&gone.card_id, &gone.reason);
    }

    fn reason(&mut self, id: &str, reason: &str) {
        if !REASONS.contains(&reason) {
            self.broke("shape", id, "goes for a reason the contract does not know");
        }
    }

    fn say_text(&mut self, say: Say, data: &Value) {
        let id = say.id.clone();
        if self.said.get(&id).is_some_and(|before| before != data) {
            self.broke("say", &id, "came before with another content");
        }
        if say.card_id.as_ref().is_some_and(|card| !self.cards.contains(card)) {
            self.broke("say", &id, "belongs to a card that never came");
        }
        self.of_file(&id, say.file_id.as_ref());
        if say.purpose == Purpose::Missed {
            self.missed(&say);
        } else {
            if (say.text.is_none() && say.note.is_none()) || !say.points.is_empty() {
                self.broke("say", &id, "has neither a text nor a note, or points that are for what was missed");
            }
            if on_sources(&say) {
                // It may be in doubt just now, and changes nothing about the answer.
                if self.lines.get(&say.why.line_id).is_none_or(|entry| entry.phase != Phase::Settled) {
                    self.broke("say", &id, format!("was asked at {}, which is not settled or not there", say.why.line_id));
                }
            } else {
                self.usable(&id, &say.why.line_id, say.why.fact_id.as_deref(), say.purpose == Purpose::Reply);
            }
        }
        self.proofs(&id, &say.sources);
        let texts = [say.text.as_ref(), say.meaning.as_ref().map(|text| &text.text), say.note.as_ref().map(|text| &text.text)];
        if texts
            .into_iter()
            .flatten()
            .chain(say.points.iter().map(|point| &point.text))
            .any(|text| self.secrets.iter().any(|secret| text.contains(secret)))
        {
            self.broke("private", &id, "holds something from a rule of our user");
        }
        self.said.insert(id.clone(), data.clone());
        if say.purpose == Purpose::Answer {
            self.answers.insert(id, say.clone());
        }
        self.say = Some(say);
    }

    fn missed(&mut self, say: &Say) {
        let id = say.id.as_str();
        let more = say.text.is_some() || say.meaning.is_some() || say.note.is_some() || say.card_id.is_some() || !say.sources.is_empty();
        if more || say.lang.is_none() || !(1..=3).contains(&say.points.len()) || say.points.iter().any(|point| point.text.trim().is_empty()) {
            self.broke("missed", id, format!("has {} points, or an empty one, or carries more than points", say.points.len()));
        }
        let mut wrong = Vec::new();
        let mut before = 0;
        for point in &say.points {
            let entry = self.lines.get(&point.line_id).filter(|entry| entry.phase == Phase::Settled);
            let Some(line) = entry.map(|entry| &entry.line) else {
                wrong.push(format!("tells of {}, which is not settled or not there", point.line_id));
                continue;
            };
            if line.end_ms.is_none_or(|end| end + MISSED_MS < self.at_ms) {
                wrong.push(format!("tells of {}, which ended more than 60 s ago", point.line_id));
            }
            if line.start_ms < before {
                wrong.push(format!("does not tell the oldest first: {}", point.line_id));
            }
            before = line.start_ms;
        }
        if say.points.last().is_some_and(|newest| newest.line_id != say.why.line_id) || say.why.fact_id.is_some() {
            wrong.push("does not name the line of its newest point as its why".into());
        }
        for what in wrong {
            self.broke("missed", id, what);
        }
    }

    fn say_gone(&mut self, gone: &SayGone) {
        let is_answer = NOT_RIGHT.contains(&gone.reason.as_str()) && self.answers.remove(&gone.id).is_some();
        if self.say.take_if(|say| say.id == gone.id).is_none() && !is_answer {
            self.broke("say", &gone.id, "goes and is not there");
        }
        self.reason(&gone.id, &gone.reason);
    }

    fn agreed_changed(&mut self, deal: Agreed) {
        self.of_file("agreed", deal.file_id.as_ref());
        let reads_back = matches!(deal.state, AgreedState::ReadingBack | AgreedState::WaitingThem | AgreedState::WaitingMe);
        if (deal.state == AgreedState::Agreed) != deal.agreed_at.is_some() {
            self.broke("agreed", "agreed", "agreed_at stands only with the state agreed");
        }
        if deal.state == AgreedState::WaitingMe {
            self.broke("agreed", "agreed", "waits for the yes of our user, and no writer of this version sends that");
        }
        if deal.state == AgreedState::Agreed && deal.items.iter().all(|item| item.deal.is_none()) {
            self.broke("agreed", "agreed", "is agreed, and no point has what both said yes to");
        }
        let may_be_told = self.state.as_ref().is_some_and(|state| state.checks != Checks::On) && self.deal.state == AgreedState::WaitingThem;
        for item in &deal.items {
            let id = item.id.as_str();
            let old = self.deal.items.iter().find(|one| one.id == *id);
            let version = old.map_or(item.version, |old| old.version);
            // A point that comes with its deal was agreed before this call. What was told once may be said again.
            let is_known = old.is_some();
            let told = self.told.entry(item.id.clone()).or_insert(0);
            let is_new = told_yes(item) > *told;
            *told = told_yes(item).max(*told);
            if item.version < version || item.version > version + 1 {
                self.broke("agreed", id, format!("goes from version {version} to {}", item.version));
            }
            if !is_known && item.deal.is_none() && item.version != 0 {
                self.broke("agreed", id, format!("has version {} and never had a deal", item.version));
            }
            if deal.state == AgreedState::Agreed && item.offer.is_some() {
                self.broke("agreed", id, "is still an offer, and the deal is agreed");
            }
            if item.offer.as_ref().is_some_and(|offer| offer.state != OfferState::Proposed) && !reads_back {
                self.broke("agreed", id, "has a yes or was read back outside a read back");
            }
            if is_new && is_known && !may_be_told {
                self.broke("yes-by-hand", id, "has a yes that our user heard, and ear 2 is on or nobody waits for it");
            }
            self.proofs(id, item.deal.as_ref().map_or(&[][..], |deal| &deal.proof));
            self.proofs(id, item.offer.as_ref().map_or(&[][..], |offer| &offer.proof));
        }
        self.deal = deal;
    }
}

/// How often our user himself told of the other side's yes to a point.
fn told_yes(item: &AgreedItem) -> usize {
    item.deal.iter().flat_map(|deal| &deal.proof).filter(|proof| matches!(proof, Proof::User { said_by: Some(Side::Them), .. })).count()
}

/// An answer to a question about no line. The line in its `why` says when it was asked, not why it is right (6.2).
fn on_sources(say: &Say) -> bool {
    say.purpose == Purpose::Answer && !say.sources.is_empty() && say.why.fact_id.is_none()
}

/// What is wrong with the week on a card about a day off.
fn wrong_week(vars: &serde_json::Map<String, Value>) -> Option<&'static str> {
    let days: Vec<(u32, bool)> =
        vars.get("days")?.as_array()?.iter().filter_map(|day| Some((day_number(day["date"].as_str()?)?, day["off"].as_bool()?))).collect();
    let day = |name: &str| vars.get(name).and_then(Value::as_str).and_then(day_number);
    let off = |date: u32| days.iter().find(|day| day.0 == date).map(|day| day.1);
    // Day 0 was a Monday.
    if days.len() != 7 || !days[0].0.is_multiple_of(7) || days.windows(2).any(|two| two[1].0 != two[0].0 + 1) {
        return Some("does not hold seven days from Monday to Sunday");
    }
    if day("date").and_then(off) != Some(true) {
        return Some("is about a day that is not in its week, or not off there");
    }
    day("better").and_then(off).unwrap_or(false).then_some("has a better day that is off")
}

/// `2027-01-15` as a number of days since a Monday.
fn day_number(date: &str) -> Option<u32> {
    let mut parts = date.split('-').map(|part| part.parse::<u32>().ok());
    let (year, month, day) = (parts.next()??, parts.next()??, parts.next()??);
    // March is the first month, so that the 29th of February is the last day of a year.
    let (year, month) = if month > 2 { (year, month - 3) } else { (year.checked_sub(1)?, month + 9) };
    // The 1st of March of the year 0 was a Wednesday.
    Some(year * 365 + year / 4 - year / 100 + year / 400 + (153 * month + 2) / 5 + day - 1 + 2)
}

/// A letter as `\u0633`, or a whole number as `7000.0` or `7e3`, outside the texts.
fn ugly(text: &str) -> bool {
    let bytes = text.as_bytes();
    let (mut k, mut inside) = (0, false);
    while k < bytes.len() {
        match bytes[k] {
            b'\\' if inside => {
                // The control characters have no other way.
                if bytes.get(k + 1) == Some(&b'u') && bytes.get(k + 2..k + 5).is_some_and(|code| code != b"000" && code != b"001" && code != b"007") {
                    return true;
                }
                k += 1;
            }
            b'"' => inside = !inside,
            b'.' if !inside => {
                let digits = bytes[k + 1..].iter().take_while(|c| c.is_ascii_digit()).count();
                if bytes[k + 1..k + 1 + digits].iter().all(|c| *c == b'0') {
                    return true;
                }
            }
            b'e' | b'E' if !inside && k > 0 && bytes[k - 1].is_ascii_digit() => return true,
            _ => {}
        }
        k += 1;
    }
    false
}
