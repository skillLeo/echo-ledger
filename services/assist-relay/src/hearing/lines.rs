//! The lines of one call as the recording app sends them, its jobs, and the results that go back to it.
//!
//! The messages are those of docs/MADAD_CONTRACT.md. The recording app alone gives the numbers (`seq`, `at_ms`, `rev`),
//! holds the whole line, and says with a job what is to be done for it. What the relay sends is a result: the call, the
//! line, and the exact text it was made from.

use std::collections::VecDeque;
use std::time::Duration;

use madad_record::input::{By, Name};
use madad_record::output::{ListenAgain, Translate};
use madad_record::record;
use madad_sound::Side;
use madad_translate::MOST_MARKS;
use serde::{Deserialize, Serialize};
use serde_json::Value;
use serde_json::value::RawValue;
use tokio::time::Instant;

use super::again::{self, AROUND_MS, Chosen, Cleared, Known, Of, Open, Wrote};
use super::compare::LineBefore;
use super::piece::{Announced, OldLine};

/// A line is of no use here once its sound is gone.
const KEPT_FOR: Duration = Duration::from_secs(90);
/// A line that began right behind another one is finished and here so long after that one: no clip is longer than 20 seconds.
const NEXT_LINE_COMES: Duration = Duration::from_secs(30);
/// What is kept of the lines of one call at most: nobody speaks 100 lines in 90 seconds, and their words with the results
/// made from them are a few thousand bytes.
const MAX_LINES: usize = 100;
pub(crate) const MAX_LINES_BYTES: usize = 64 * 1024;
/// The longest text of a line: the contract's 2,000 UTF-16 units, at most 3 bytes each.
const MAX_LINE_BYTES: usize = 6_000;
/// More names than any company listens for.
pub(super) const MAX_NAMES: usize = 500;
/// The ways to write one name, in three alphabets and with a short one, and the longest of them. They are compared with each other.
pub(super) const MAX_FORMS: usize = 16;
pub(super) const MAX_FORM_CHARS: usize = 120;
/// The longest job, and the most words and facts in one. A line of 18 s with all of them is about 6,000 bytes, 70 words and
/// a few facts. A job waits in memory, and is counted there by its length: so its parts must not weigh much more.
const MAX_JOB: usize = 16 * 1024;
const MAX_WORDS: usize = 200;
const MAX_FACTS: usize = 32;
/// A recording's own name: this, and at most so many letters, digits, `-` and `_`.
const NAME: &str = "c_";
const MAX_NAME: usize = 64;
/// The longest id that is given back in an answer.
pub(crate) const MAX_ID_BYTES: usize = 40;

/// One message of the recording app.
pub(super) struct Sent {
    /// The record it belongs to. The app names each one itself, and takes a new name when a record has to begin again. The
    /// `sid` of the ticket is another thing: nobody compares the two. The name never goes into a log.
    pub record: String,
    /// Where the recording is.
    pub at_ms: u64,
    /// Its number and its type, when it is one of the messages that every reader of the call gets.
    pub seq: Option<u64>,
    pub kind: String,
    pub heard: Heard,
    /// A line that settled before its second engine answered, with facts that wait for it ([`again::waits_for_ear2`]).
    pub early: Option<Box<record::Line>>,
}

/// What a message says, as far as this relay uses it.
pub(super) enum Heard {
    /// With whose file the app has open. `None`: nobody's.
    State(State, Option<String>),
    /// The whole line, as it is now.
    Line(Line),
    /// The line is taken back.
    Gone(String),
    /// The line, and the facts in it that are open.
    Open(Line, Vec<Open>),
    /// The line, and a number of it that has become clear.
    Clear(Line, Box<Cleared>),
    /// The names of this call.
    Names(Names),
    /// Hear this line again.
    SecondEar(SecondEar),
    /// Our user wants a fact heard again. With it the line, when the app hands over its sound: it is older than what is kept.
    ListenAgain(Box<Open>, Option<Box<OldLine>>),
    /// A doubt was closed in the app: nobody listens to this fact any more.
    StopListening { fact_id: String, round: u32 },
    /// The line has no translation, or needs another one.
    Translate(Box<Translate>),
    /// A job for a part this relay does not have yet, or one that it cannot read.
    NotHere(NotHere),
    /// A newer ticket for this call.
    Ticket(String),
    /// For another part, or of a type this relay does not know.
    Other,
}

/// What kind of message it is. Never what is in it: a line, or a ticket.
impl std::fmt::Debug for Heard {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(match self {
            Heard::State(..) => "State",
            Heard::Line(_) => "Line",
            Heard::Gone(_) => "Gone",
            Heard::Open(..) => "Open",
            Heard::Clear(..) => "Clear",
            Heard::Names(names) => return std::fmt::Debug::fmt(names, f),
            Heard::SecondEar(_) => "SecondEar",
            Heard::Translate(_) => "Translate",
            Heard::NotHere(_) => "NotHere",
            Heard::ListenAgain(..) => "ListenAgain",
            Heard::StopListening { .. } => "StopListening",
            Heard::Ticket(_) => "Ticket",
            Heard::Other => "Other",
        })
    }
}

/// Why a message was not taken. The answer to the app is a fixed sentence: a parser's own words can quote the message.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum Unread {
    /// Not a message of the contract.
    Broken,
    /// A job that is too long, or has too many words or facts.
    BadJob,
}

/// What the app says about the recording and the checks.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) struct State {
    pub recording: Recording,
    pub checks: Checks,
    /// Without captions there is no line to check, and the app throws away all sound that still waits there.
    pub captions: bool,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum Recording {
    /// It runs, or is about to.
    On,
    /// Paused, or over with its last results still to come, or a state this relay does not know: no sound is taken.
    Still,
    /// The last message of the call.
    Ended,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum Checks {
    On,
    /// Paused, or a word this relay does not know.
    Paused,
    Off,
}

/// A finished line of one side.
#[derive(Clone, PartialEq, Eq)]
pub(super) struct Line {
    pub id: String,
    pub side: Side,
    /// The app's count of its changes. A job does not carry it.
    pub rev: u64,
    pub start_ms: u64,
    pub end_ms: u64,
    pub lang: Option<String>,
    /// The words as the live engine finished them. They never change.
    pub heard: String,
}

/// A line's id and places. Never its words.
impl std::fmt::Debug for Line {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Line")
            .field("id", &self.id)
            .field("rev", &self.rev)
            .field("start_ms", &self.start_ms)
            .field("end_ms", &self.end_ms)
            .finish_non_exhaustive()
    }
}

/// One word of the live engine, with its place in the recording and how sure that engine was.
#[derive(Clone, PartialEq, Deserialize)]
pub struct Word {
    pub text: String,
    pub start_ms: u64,
    pub end_ms: u64,
    pub conf: Option<f64>,
}

/// Its place. Never the word.
impl std::fmt::Debug for Word {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Word")
            .field("start_ms", &self.start_ms)
            .field("end_ms", &self.end_ms)
            .finish_non_exhaustive()
    }
}

/// The names of a call, the likeliest first.
pub(super) struct Names(pub Vec<Name>);

/// How many. Never a name.
impl std::fmt::Debug for Names {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "Names({})", self.0.len())
    }
}

/// The job to hear a line again.
pub(super) struct SecondEar {
    pub line: Line,
    /// The engine that wrote the words live.
    pub ear1: Option<String>,
    pub words: Vec<Word>,
    /// The facts of the line with their ids, each as the app wrote it.
    pub facts: Vec<Box<RawValue>>,
}

impl SecondEar {
    /// Our user said it, and nothing in it can hurt: only the right to all their lines lets it be heard again.
    pub(super) fn is_spare(&self) -> bool {
        super::ears::is_spare(self.line.side, &self.facts, &self.words)
    }
}

impl std::fmt::Debug for SecondEar {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        self.line.fmt(f)
    }
}

/// A job that is done here later: what it asked for, and for what.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub(super) struct NotHere {
    #[serde(skip)]
    pub job: &'static str,
    pub line_id: String,
    pub fact_id: Option<String>,
    pub round: Option<u32>,
    /// The words of a line that the model for every line was asked for: by now the app may have asked for others. `None`: any other job.
    #[serde(skip)]
    pub every_line: Option<String>,
}

#[derive(Deserialize)]
struct Envelope<'m> {
    #[serde(rename = "type")]
    kind: String,
    call: String,
    at_ms: u64,
    seq: Option<u64>,
    /// Of a job. It may be anything.
    #[serde(rename = "do", borrow)]
    job: Option<&'m RawValue>,
}

#[derive(Deserialize)]
struct With<T> {
    data: T,
}

#[derive(Deserialize)]
struct StateData {
    state: String,
    checks: String,
    captions: Option<String>,
    file_id: Option<String>,
}

#[derive(Deserialize)]
struct LineData {
    line: SentLine,
}

#[derive(Deserialize)]
struct SentLine {
    id: String,
    side: String,
    #[serde(default)]
    rev: u64,
    start_ms: u64,
    end_ms: Option<u64>,
    lang: Option<String>,
    heard: Option<SentText>,
}

#[derive(Deserialize)]
struct SentText {
    text: String,
}

#[derive(Deserialize)]
struct DoubtData {
    line: record::Line,
    fact_id: String,
    by: By,
}

#[derive(Deserialize)]
struct SettledData {
    line: record::Line,
}

#[derive(Deserialize)]
struct StopData {
    fact_id: String,
    round: u32,
}

#[derive(Deserialize)]
struct NamesData {
    names: Vec<Name>,
}

#[derive(Deserialize)]
struct GoneData {
    line_id: String,
}

#[derive(Deserialize)]
struct SecondEarData {
    line_id: String,
    side: String,
    start_ms: u64,
    end_ms: u64,
    lang: Option<String>,
    ear1: Option<String>,
    heard: String,
    #[serde(default)]
    words: Vec<Word>,
    #[serde(default)]
    facts: Vec<Box<RawValue>>,
}

#[derive(Deserialize)]
struct WithSound {
    piece: Option<Announced>,
}

/// What a job to listen again says of the line itself, when its sound comes with it.
#[derive(Deserialize)]
struct OldLineData {
    line_id: String,
    side: String,
    start_ms: u64,
    end_ms: u64,
    lang: Option<String>,
    ear1: Option<String>,
    heard: String,
    piece: Announced,
}

#[derive(Deserialize)]
struct TicketData {
    token: String,
}

/// Reads one message.
pub(super) fn read(message: &[u8]) -> Result<Sent, Unread> {
    let envelope: Envelope = parse(message)?;
    if !is_record(&envelope.call) {
        return Err(Unread::Broken);
    }
    let mut early = None;
    let heard = match envelope.kind.as_str() {
        "call.state" => {
            let mut sent = parse::<With<StateData>>(message)?.data;
            let file_id = sent.file_id.take();
            Heard::State(sent.into(), file_id)
        }
        "line.final" | "line.translation" => sent_line(message)?,
        "line.settled" => with_open(message, |message| {
            let line = parse::<With<SettledData>>(message).ok()?.data.line;
            let open = again::open(&line);
            early = again::waits_for_ear2(line).map(Box::new);
            Some(open)
        })?,
        "fact.checking" => with_open(message, |message| {
            let sent = parse::<With<DoubtData>>(message).ok()?.data;
            // When our user asked for it, a job comes for that.
            let is_ours = sent.by == By::Ears;
            is_ours.then(|| {
                again::open_one(&sent.line, &sent.fact_id)
                    .into_iter()
                    .collect()
            })
        })?,
        "fact.clear" => {
            let heard = sent_line(message)?;
            let sent = parse::<With<DoubtData>>(message).ok().map(|sent| sent.data);
            match (heard, sent.and_then(|sent| again::clear_now(sent.line, &sent.fact_id, sent.by))) {
                (Heard::Line(line), Some(cleared)) => Heard::Clear(line, Box::new(cleared)),
                (heard, _) => heard,
            }
        }
        kind if kind.starts_with("fact.") => sent_line(message)?,
        "names" => {
            let mut names = parse::<With<NamesData>>(message)?.data.names;
            names.truncate(MAX_NAMES);
            for name in &mut names {
                name.forms.retain(|form| form.chars().count() <= MAX_FORM_CHARS);
                name.forms.truncate(MAX_FORMS);
            }
            Heard::Names(Names(names))
        }
        "line.gone" => Heard::Gone(parse::<With<GoneData>>(message)?.data.line_id),
        "job" => job(message, envelope.job.map_or("", RawValue::get))?,
        "ticket" => Heard::Ticket(parse::<With<TicketData>>(message)?.data.token),
        _ => Heard::Other,
    };
    Ok(Sent {
        record: envelope.call,
        at_ms: envelope.at_ms,
        seq: envelope.seq,
        kind: envelope.kind,
        heard,
        early,
    })
}

fn parse<'m, T: Deserialize<'m>>(message: &'m [u8]) -> Result<T, Unread> {
    serde_json::from_slice(message).map_err(|_| Unread::Broken)
}

fn sent_line(message: &[u8]) -> Result<Heard, Unread> {
    let sent = parse::<With<LineData>>(message)?.data.line;
    let (Some(end_ms), Some(SentText { text: heard })) = (sent.end_ms, sent.heard) else {
        return Err(Unread::Broken);
    };
    let line = line(
        sent.id,
        &sent.side,
        (sent.start_ms, end_ms),
        sent.lang,
        heard,
    )?;
    Ok(line.map_or(Heard::Other, |line| {
        Heard::Line(Line {
            rev: sent.rev,
            ..line
        })
    }))
}

/// A line, with the facts that `find` finds open in it. A record this relay cannot read has none: the app then ends them
/// itself.
fn with_open(
    message: &[u8],
    find: impl FnOnce(&[u8]) -> Option<Vec<Open>>,
) -> Result<Heard, Unread> {
    let heard = sent_line(message)?;
    let Heard::Line(line) = heard else {
        return Ok(heard);
    };
    Ok(match find(message).filter(|open| !open.is_empty()) {
        Some(open) => Heard::Open(line, open),
        None => Heard::Line(line),
    })
}

/// A job without a known `do` is for another relay, a later one perhaps, and no mistake.
fn job(message: &[u8], job: &str) -> Result<Heard, Unread> {
    let job = match job.trim_matches('"') {
        "second_ear" => {
            if message.len() > MAX_JOB {
                return Err(Unread::BadJob);
            }
            let sent = parse::<With<SecondEarData>>(message)?.data;
            if sent.words.len() > MAX_WORDS || sent.facts.len() > MAX_FACTS {
                return Err(Unread::BadJob);
            }
            let place = (sent.start_ms, sent.end_ms);
            let line = line(sent.line_id, &sent.side, place, sent.lang, sent.heard)?;
            return Ok(line.map_or(Heard::Other, |line| {
                Heard::SecondEar(SecondEar {
                    line,
                    ear1: sent.ear1.filter(|name| is_ear1(name)),
                    words: sent.words,
                    facts: sent.facts,
                })
            }));
        }
        "listen_again" => "listen_again",
        "stop_listening" => "stop_listening",
        "translate" => "translate",
        _ => return Ok(Heard::Other),
    };
    match job {
        "listen_again" => {
            if let Ok(mut sent) = parse::<With<ListenAgain>>(message) {
                let ids = [&sent.data.line_id, &sent.data.fact_id, &sent.data.fact.id];
                if ids.into_iter().any(|id| id.len() > MAX_ID_BYTES) {
                    return Err(Unread::Broken);
                }
                let old = match parse::<With<WithSound>>(message)?.data.piece {
                    None => None,
                    Some(_) => match old_line(message)? {
                        None => return Ok(Heard::Other),
                        old => old,
                    },
                };
                sent.data.ear1 = sent.data.ear1.take().filter(|name| is_ear1(name));
                return Ok(Heard::ListenAgain(Box::new(sent.data.into()), old));
            }
        }
        "stop_listening" => {
            if let Ok(sent) = parse::<With<StopData>>(message) {
                let StopData { fact_id, round } = sent.data;
                return Ok(Heard::StopListening { fact_id, round });
            }
        }
        "translate" => {
            if message.len() > MAX_JOB {
                return Err(Unread::BadJob);
            }
            if let Ok(sent) = parse::<With<Translate>>(message) {
                return translate(sent.data);
            }
        }
        _ => {}
    }
    let asked = parse::<With<NotHere>>(message)?.data;
    let ids = [Some(&asked.line_id), asked.fact_id.as_ref()];
    if ids.into_iter().flatten().any(|id| id.len() > MAX_ID_BYTES) {
        return Err(Unread::Broken);
    }
    Ok(Heard::NotHere(NotHere { job, ..asked }))
}

/// The line may be one of a microphone that hears everybody: a translation needs no side.
fn translate(mut sent: Translate) -> Result<Heard, Unread> {
    if sent.text.len() > MAX_LINE_BYTES || sent.keep.len() > MAX_FACTS {
        return Err(Unread::BadJob);
    }
    // More marks than a line can carry say that all of it is unsure. One more than that says the same, and no more are kept.
    sent.unsure.truncate(MOST_MARKS + 1);
    sent.missing.truncate(MOST_MARKS + 1);
    if sent.line_id.len() > MAX_ID_BYTES || sent.to.is_empty() || !is_name(&sent.to) {
        return Err(Unread::Broken);
    }
    let from = sent.from.filter(|tag| !tag.is_empty() && is_name(tag));
    Ok(Heard::Translate(Box::new(Translate { from, ..sent })))
}

/// The line of a job whose sound comes with it. `None`: as for [`line`].
fn old_line(message: &[u8]) -> Result<Option<Box<OldLine>>, Unread> {
    if message.len() > MAX_JOB {
        return Err(Unread::BadJob);
    }
    let sent = parse::<With<OldLineData>>(message)?.data;
    let place = (sent.start_ms, sent.end_ms);
    let line = line(sent.line_id, &sent.side, place, sent.lang, sent.heard)?;
    Ok(line.map(|line| {
        Box::new(OldLine {
            line,
            ear1: sent.ear1.filter(|name| is_ear1(name)),
            sound: sent.piece,
        })
    }))
}

/// `None`: one microphone that hears everybody, captions only.
fn line(
    id: String,
    side_name: &str,
    (start_ms, end_ms): (u64, u64),
    lang: Option<String>,
    heard: String,
) -> Result<Option<Line>, Unread> {
    let side = match side_name {
        "me" => Side::Me,
        "them" => Side::Them,
        _ => return Ok(None),
    };
    if !is_line_id(&id, side_name) || heard.len() > MAX_LINE_BYTES {
        return Err(Unread::Broken);
    }
    let lang = lang.filter(|tag| is_name(tag));
    Ok(Some(Line {
        id,
        side,
        rev: 0,
        start_ms,
        end_ms,
        lang,
        heard,
    }))
}

/// Whose engine wrote a line live, or both with a `+` between them ([`super::compare::family`]).
fn is_ear1(name: &str) -> bool {
    name.len() <= 35 && name.split('+').all(is_name)
}

/// A language tag, or the name of an engine.
fn is_name(name: &str) -> bool {
    name.len() <= 35
        && name
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || b"-._".contains(&b))
}

fn is_record(name: &str) -> bool {
    name.strip_prefix(NAME).is_some_and(|rest| {
        (1..=MAX_NAME).contains(&rest.len())
            && rest
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || b"-_".contains(&b))
    })
}

/// `<side>-<n>`, so that an id can stand in a log.
fn is_line_id(id: &str, side: &str) -> bool {
    id.strip_prefix(side)
        .and_then(|rest| rest.strip_prefix('-'))
        .is_some_and(|n| (1..=10).contains(&n.len()) && n.bytes().all(|b| b.is_ascii_digit()))
}

impl From<StateData> for State {
    fn from(sent: StateData) -> Self {
        State {
            recording: match sent.state.as_str() {
                "before" | "live" => Recording::On,
                "ended" => Recording::Ended,
                _ => Recording::Still,
            },
            checks: match sent.checks.as_str() {
                "on" => Checks::On,
                "off" => Checks::Off,
                _ => Checks::Paused,
            },
            captions: sent.captions.as_deref() != Some("off"),
        }
    }
}

/// The result of one part for one line.
#[derive(Clone, PartialEq)]
pub struct Answer {
    /// Which part it comes from: `ear2`, or `fact` for news about one fact.
    pub of: &'static str,
    /// What it found, in that part's own shape.
    pub data: Value,
    /// What a second engine wrote. It stays in the relay, for the case that somebody has to listen again.
    pub wrote: Option<Wrote>,
}

/// Which part it comes from. Never what was heard.
impl std::fmt::Debug for Answer {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Answer")
            .field("of", &self.of)
            .finish_non_exhaustive()
    }
}

/// How far the relay is with a line. It cannot be printed, and nor can what has it: the results are words of the call.
#[derive(Clone, PartialEq, Eq)]
enum Work {
    /// No job came for it, or its work was stopped.
    Idle,
    Running,
    /// It was heard.
    Done {
        /// The whole messages with the results. None: no engine had an answer.
        results: Vec<String>,
        /// How many of them the app that is connected now has had.
        told: usize,
    },
    /// The app took the line back.
    Gone,
}

struct Kept {
    line: Line,
    work: Work,
    known: Known,
    /// The line as the app settled it, while facts of it wait for the second engine.
    early: Option<Box<record::Line>>,
    /// The numbers of it that our user has chosen.
    chosen: Vec<Chosen>,
    /// When it came.
    since: Instant,
}

impl Kept {
    fn bytes(&self) -> usize {
        let results = match &self.work {
            Work::Done { results, .. } => results.iter().map(String::len).sum(),
            _ => 0,
        };
        let early = self.early.as_deref().map_or(0, again::bytes);
        let chosen: usize = self.chosen.iter().map(Chosen::bytes).sum();
        self.line.heard.len() + self.known.bytes() + results + early + chosen
    }
}

/// What a job for a line comes to.
#[derive(PartialEq, Eq)]
pub(super) enum Start {
    /// It is heard now.
    Now,
    /// It was heard, and the app that is connected now does not know these results.
    Again(Vec<String>),
    /// The line is gone, it is being heard, or the app has its results.
    No,
}

/// How many results there are. Never what was heard.
impl std::fmt::Debug for Start {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Start::Now => f.write_str("Now"),
            Start::Again(results) => write!(f, "Again({})", results.len()),
            Start::No => f.write_str("No"),
        }
    }
}

/// The lines of the last 90 seconds of one call, the oldest first.
#[derive(Default)]
pub(super) struct Lines(VecDeque<Kept>);

impl Lines {
    /// Keeps the newest state of a line. Its words stay those it ended with: a result is made from them.
    pub(super) fn keep(&mut self, line: Line, now: Instant) {
        match self.find(&line.id) {
            Some(kept) if kept.line.rev < line.rev && kept.work != Work::Gone => {
                let heard = std::mem::take(&mut kept.line.heard);
                kept.line = Line { heard, ..line };
            }
            Some(_) => {}
            None => self.add(line, Work::Idle, now),
        }
    }

    /// A job came for this line. It is heard once, however often the app asks: after a break it asks again for every line
    /// that is still open.
    pub(super) fn start(&mut self, line: &Line, now: Instant) -> Start {
        let Some(kept) = self.find(&line.id) else {
            self.add(line.clone(), Work::Running, now);
            return Start::Now;
        };
        match &mut kept.work {
            Work::Idle => {
                let rev = kept.line.rev;
                (kept.line, kept.work) = (
                    Line {
                        rev,
                        ..line.clone()
                    },
                    Work::Running,
                );
                Start::Now
            }
            Work::Done { results, told } if *told < results.len() => {
                let missed = results.split_off(*told);
                results.extend_from_slice(&missed);
                *told = results.len();
                Start::Again(missed)
            }
            Work::Running | Work::Done { .. } | Work::Gone => Start::No,
        }
    }

    /// The line, when a result for it still counts: it is being heard, or has a result already and gets one more.
    pub(super) fn heard(&mut self, id: &str) -> Option<&Line> {
        self.find(id)
            .filter(|kept| matches!(kept.work, Work::Running | Work::Done { .. }))
            .map(|kept| &kept.line)
    }

    /// The line and what is known of who heard it, for a listen of a fact in it. `None`: its sound is gone, or it was taken
    /// back.
    pub(super) fn listen_to(&mut self, id: &str) -> Option<(&Line, &Known)> {
        self.find(id)
            .filter(|kept| kept.work != Work::Gone)
            .map(|kept| (&kept.line, &kept.known))
    }

    /// Who said this line. `None`: this relay does not know it.
    pub(super) fn side(&self, id: &str) -> Option<Side> {
        let this = self.0.iter().find(|kept| kept.line.id == id)?;
        Some(this.line.side)
    }

    /// The words of the last lines before this one, of both sides, the oldest first: none when this relay does not know
    /// the line. `None`: it was taken back.
    pub(super) fn before(&self, id: &str, most: usize) -> Option<Vec<&str>> {
        let lines = self.said_before(id, most)?;
        Some(lines.into_iter().map(|(_, text)| text).collect())
    }

    /// The same, each with who said it.
    pub(super) fn said_before(&self, id: &str, most: usize) -> Option<Vec<(Side, &str)>> {
        let Some(this) = self.0.iter().find(|kept| kept.line.id == id) else {
            return Some(Vec::new());
        };
        if this.work == Work::Gone {
            return None;
        }
        let is_before = |kept: &&Kept| {
            kept.work != Work::Gone && kept.line.id != id && kept.line.start_ms < this.line.start_ms
        };
        let mut lines: Vec<&Line> = self
            .0
            .iter()
            .filter(is_before)
            .map(|kept| &kept.line)
            .collect();
        lines.sort_by_key(|line| line.start_ms);
        let last = lines.split_off(lines.len().saturating_sub(most));
        Some(last.into_iter().map(|line| (line.side, line.heard.as_str())).collect())
    }

    /// The same person's line before this one. One that was taken back has no words any more, but its place is still known.
    /// `None`: they had not spoken yet, or this relay does not know that line.
    pub(super) fn line_before(&self, id: &str) -> Option<LineBefore> {
        let this = &self.0.iter().find(|kept| kept.line.id == id)?.line;
        let lines = self.0.iter().map(|kept| &kept.line);
        let before =
            lines.filter(|line| line.side == this.side && line.start_ms < this.start_ms);
        let last = before.max_by_key(|line| line.start_ms)?;
        Some(LineBefore::new(last.end_ms, &last.heard))
    }

    /// What ear 1 wrote in the next line of the same person. `None`: that line may still come. Empty: there is none that counts, and none will come.
    /// One that was taken back is none, and one that began when the longest clip of this line was over has nothing of what was heard in that clip.
    pub(super) fn after(&self, id: &str, now: Instant) -> Option<String> {
        let Some(this) = self.0.iter().find(|kept| kept.line.id == id) else {
            return Some(String::new());
        };
        let is_after = |kept: &&Kept| {
            kept.work != Work::Gone
                && kept.line.side == this.line.side
                && kept.line.start_ms > this.line.start_ms
        };
        let next = self.0.iter().filter(is_after).map(|kept| &kept.line);
        match next.min_by_key(|line| line.start_ms) {
            Some(next) if next.start_ms <= this.line.end_ms.saturating_add(AROUND_MS) => {
                Some(next.heard.clone())
            }
            None if now.saturating_duration_since(this.since) < NEXT_LINE_COMES => None,
            _ => Some(String::new()),
        }
    }

    /// Whose model wrote its words live, as the app says it.
    pub(super) fn ear1(&mut self, id: &str, name: Option<&str>) {
        if let Some(kept) = self.find(id) {
            kept.known.ear1 = name.map(str::to_owned);
        }
    }

    /// What a second engine wrote for it.
    pub(super) fn wrote(&mut self, id: &str, wrote: Wrote) {
        if let Some(kept) = self.find(id).filter(|kept| kept.work != Work::Gone) {
            kept.known.wrote(wrote);
        }
        self.fit();
    }

    /// The app settled this line. When there is an answer of a second engine that the app may not have had yet, both have met on their way:
    /// gives the facts that both ears heard in the same way and that nobody has listened to yet. And the numbers that only the second one wrote a
    /// "subah" before.
    pub(super) fn settled_early(&mut self, line: Box<record::Line>) -> Vec<Open> {
        let Some(kept) = self.find(&line.id).filter(|kept| kept.work != Work::Gone) else {
            return Vec::new();
        };
        let results = match &kept.work {
            Work::Done { results, .. } => results.clone(),
            _ => Vec::new(),
        };
        kept.early = Some(line);
        let id = kept.line.id.clone();
        let data = |result: &String| {
            Some(
                serde_json::from_str::<Value>(result)
                    .ok()?
                    .get_mut("data")?
                    .take(),
            )
        };
        let mut open = self.mornings_of_ear2(&id);
        open.extend(results.iter().filter_map(data).flat_map(|data| self.both_heard(&id, &data)));
        self.fit();
        open
    }

    /// A number of this line is clear now ([`again::clear_now`]). An engine may have written a "subah" before it while the app was saying so.
    pub(super) fn is_clear(&mut self, cleared: Cleared) -> Vec<Open> {
        let id = cleared.line.id.clone();
        let Some(kept) = self.find(&id).filter(|kept| kept.work != Work::Gone) else {
            return Vec::new();
        };
        if let Some(chosen) = cleared.chosen() {
            // The last tap counts. A line has no more facts than that.
            kept.chosen.retain(|old| old.id != chosen.id);
            kept.chosen.truncate(MAX_FACTS - 1);
            kept.chosen.push(chosen);
        }
        kept.early = Some(Box::new(cleared.after(kept.early.as_deref())));
        let open = self.mornings_of_ear2(&id);
        self.fit();
        open
    }

    /// Our user is not asked again about a number that they have chosen, when another ear wrote that very number ([`again::leave_chosen`]).
    pub(super) fn leave_chosen(&mut self, id: &str, data: &mut Value, wrote: &str) {
        if let Some(Kept { line, known, chosen, .. }) = self.find(id).filter(|kept| !kept.chosen.is_empty()) {
            again::leave_chosen(data, chosen, wrote, &Of::new(line, known));
        }
    }

    /// First of all: behind a "subah" both numbers are asked, however surely both ears heard the one ([`again::mornings_of_ear2`]).
    pub(super) fn mornings_of_ear2(&mut self, id: &str) -> Vec<Open> {
        let Some(Kept { line, known, early: Some(early), .. }) = self.find(id) else {
            return Vec::new();
        };
        again::mornings_of_ear2(early, &Of::new(line, known))
    }

    /// A second engine says this about a line. Gives the facts that both ears heard in the same way, when the app has settled the line
    /// without it and still wants them checked.
    pub(super) fn both_heard(&mut self, id: &str, data: &Value) -> Vec<Open> {
        let early = self.find(id).and_then(|kept| kept.early.as_deref_mut());
        early.map_or_else(Vec::new, |line| again::both_heard(line, data))
    }

    /// It was heard, with one more result or with none. `told`: an app is there to take it.
    pub(super) fn done(&mut self, id: &str, result: Option<String>, told: bool) {
        let Some(kept) = self.find(id) else { return };
        if kept.work == Work::Running {
            kept.work = Work::Done {
                results: Vec::new(),
                told: 0,
            };
        }
        if let Work::Done {
            results, told: had, ..
        } = &mut kept.work
        {
            results.extend(result);
            if told {
                *had = results.len();
            }
        }
        self.fit();
    }

    /// Another app is connected: it has none of the results yet.
    pub(super) fn untold(&mut self) {
        for kept in &mut self.0 {
            if let Work::Done { told, .. } = &mut kept.work {
                *told = 0;
            }
        }
    }

    /// No result that is there already is given again.
    pub(super) fn forget_results(&mut self) {
        for kept in &mut self.0 {
            if let Work::Done { results, told } = &mut kept.work {
                (*results, *told) = (Vec::new(), 0);
            }
        }
    }

    /// The app took the line back. Its id is kept, so that a job that was on its way is not done.
    pub(super) fn remove(&mut self, id: &str) {
        if let Some(kept) = self.find(id) {
            (kept.work, kept.line.heard, kept.known, kept.early) =
                (Work::Gone, String::new(), Known::default(), None);
        }
    }

    /// What was running does not run any more.
    pub(super) fn stop(&mut self) {
        for kept in &mut self.0 {
            if kept.work == Work::Running {
                kept.work = Work::Idle;
            }
        }
    }

    /// Forgets the lines whose sound is gone.
    pub(super) fn age(&mut self, now: Instant) {
        self.0
            .retain(|kept| now.saturating_duration_since(kept.since) < KEPT_FOR);
    }

    fn find(&mut self, id: &str) -> Option<&mut Kept> {
        self.0.iter_mut().find(|kept| kept.line.id == id)
    }

    fn add(&mut self, line: Line, work: Work, since: Instant) {
        self.0.push_back(Kept {
            line,
            work,
            known: Known::default(),
            early: None,
            chosen: Vec::new(),
            since,
        });
        self.fit();
    }

    fn fit(&mut self) {
        while self.0.len() > MAX_LINES
            || self.0.iter().map(Kept::bytes).sum::<usize>() > MAX_LINES_BYTES
        {
            self.0.pop_front();
        }
    }
}

/// A message of the relay to the recording app. It has no `seq`, no `at_ms` and no `rev`: those are the app's. `call` is the
/// name of the record it belongs to, once the app has named one.
#[derive(Serialize)]
#[serde(tag = "type", rename_all = "snake_case")]
pub(super) enum Reply<'a> {
    /// The first message: whether the relay still knows this call, and what this ticket allows.
    Ready {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        resumed: bool,
        rights: Vec<&'static str>,
        /// How long a line may wait for the model that translates every line, when this ticket has that right and there is one.
        #[serde(skip_serializing_if = "Option::is_none")]
        every_line_ms: Option<u64>,
        sound: bool,
        /// The app may hand over an older line for a job to listen again.
        #[serde(skip_serializing_if = "std::ops::Not::not")]
        piece: bool,
        /// `off`: nobody can write a sentence now. Missing means on.
        #[serde(skip_serializing_if = "Option::is_none")]
        sentences: Option<&'static str>,
        /// `off`: no model looks at the lines now, or a check that finds problems is off for this person. Missing means on.
        #[serde(skip_serializing_if = "Option::is_none")]
        looks: Option<&'static str>,
        /// What the checks have of the file of this call. Missing means that no file is open here.
        #[serde(skip_serializing_if = "Option::is_none")]
        pack: Option<&'static str>,
        /// The file that `pack` is about.
        #[serde(skip_serializing_if = "Option::is_none")]
        file_id: Option<&'a str>,
    },
    /// Whether somebody can write a sentence, when that changes in the middle of a connection.
    Sentences {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        state: &'static str,
    },
    /// The same for the first look at every line.
    Looks {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        state: &'static str,
    },
    /// `used_up`: the first model for the lines has no money any more in this call, and the one that stands in for it goes on alone. `on`,
    /// only after that word: it is there again. Each connection hears the one that is true. A message of its own, because an app that does not
    /// know it leaves it out.
    Translator {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        state: &'static str,
        message: &'static str,
    },
    /// The same as `Looks` for the file: `reading`, `ready`, or `none` when the server cannot give it. A word about the file before can
    /// be on its way when our user picks another one, so each says which file it is about.
    Pack {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        state: &'static str,
        #[serde(skip_serializing_if = "Option::is_none")]
        file_id: Option<&'a str>,
    },
    /// The names this relay works with in this call, for the app's own checks of the same lines. Empty: there are none any more.
    Names {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        /// The file whose names are among them.
        #[serde(skip_serializing_if = "Option::is_none")]
        file_id: Option<&'a str>,
        names: Vec<Name>,
    },
    /// What one part found for one line. `text` is what it was made from: a result for other words is dropped.
    Result {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        line_id: &'a str,
        text: &'a str,
        of: &'static str,
        data: &'a Value,
    },
    /// The same for something that stands on more than one line, and names them itself: a card of the checks (`card`), or its
    /// end (`card_gone`).
    #[serde(rename = "result")]
    Checked {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        of: &'static str,
        data: &'a Value,
    },
    /// The newer ticket is taken: what it allows.
    Ticket {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        rights: Vec<&'static str>,
        /// How long a line may wait for the model that translates every line, when this ticket has that right and there is one.
        #[serde(skip_serializing_if = "Option::is_none")]
        every_line_ms: Option<u64>,
        sound: bool,
    },
    /// The checks of this call pause or go on.
    Checks {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        state: &'static str,
        code: &'static str,
        message: &'static str,
    },
    /// So many web pages follow this call. `whole`: one of them needs the whole call, so the app sends it as
    /// `call.snapshot` (docs/MADAD_CONTRACT.md, section 8), between its other messages.
    Viewers {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        count: usize,
        whole: bool,
    },
    /// Nothing comes of this job here: the app ends it itself.
    NotHere {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        #[serde(rename = "do")]
        job: &'static str,
        line_id: &'a str,
        #[serde(skip_serializing_if = "Option::is_none")]
        fact_id: Option<&'a str>,
        #[serde(skip_serializing_if = "Option::is_none")]
        round: Option<u32>,
        /// The `every_line` of a job to translate, and then also its text.
        #[serde(skip_serializing_if = "std::ops::Not::not")]
        every_line: bool,
        #[serde(skip_serializing_if = "Option::is_none")]
        text: Option<&'a str>,
    },
    Error {
        #[serde(skip_serializing_if = "Option::is_none")]
        call: Option<&'a str>,
        code: &'static str,
        message: &'static str,
    },
}

impl Reply<'_> {
    pub(super) fn text(&self) -> String {
        serde_json::to_string(self).unwrap_or_default()
    }
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;

    fn read_one(message: &Value) -> Result<Heard, Unread> {
        read(message.to_string().as_bytes()).map(|sent| {
            assert_eq!((sent.record.as_str(), sent.at_ms), ("c_1", 5));
            sent.heard
        })
    }

    fn sent(kind: &str, line: Value) -> Value {
        json!({"v": 1, "seq": 9, "type": kind, "call": "c_1", "at_ms": 5, "data": {"line": line}})
    }

    fn finished() -> Value {
        json!({"id": "them-4", "side": "them", "n": 4, "rev": 7, "state": "held", "start_ms": 1000, "end_ms": 2500, "lang": "ar",
               "ears": 1, "heard": {"text": "سبعة آلاف"}, "shown": {"text": "سبعة آلاف", "from": "ear1"}, "facts": []})
    }

    /// The line above with a price two ears heard differently, as the app sends it with `fact.checking`.
    fn doubted(fact_id: &str, by: &str) -> Value {
        let fact = json!({"id": "them-4/f1", "kind": "percent", "value": 15, "state": "checking", "ears": 1, "tries": 1, "in_heard": [10, 25], "in_shown": [10, 25],
            "readings": [{"value": 15, "text": "fifteen percent", "ears": 1}, {"value": 50, "text": "fifty percent", "ears": 1}]});
        let text = "I can pay fifteen percent first.";
        let line = json!({"id": "them-4", "side": "them", "n": 4, "rev": 8, "state": "checking", "start_ms": 1000, "end_ms": 2500, "lang": "en",
            "ears": 2, "heard": {"text": text}, "shown": {"text": text, "from": "ear1", "corrected": false, "spans": []}, "facts": [fact]});
        json!({"v": 1, "seq": 9, "type": "fact.checking", "call": "c_1", "at_ms": 5, "data": {"line": line, "fact_id": fact_id, "by": by}})
    }

    #[test]
    fn a_doubt_of_the_ears_is_open_and_without_a_listener_a_question_with_both_readings() {
        let Ok(Heard::Open(line, open)) = read_one(&doubted("them-4/f1", "ears")) else {
            panic!("a doubt")
        };
        assert_eq!((line.id.as_str(), line.rev), ("them-4", 8));
        assert_eq!(open.len(), 1);
        let question = open[0].stays_open().expect("a question").data;
        assert_eq!(question["fact"]["state"], "ask");
        assert_eq!(question["fact"]["readings"].as_array().unwrap().len(), 2);
        assert_eq!(
            (&question["made_from"], &question["round"]),
            (&json!("I can pay fifteen percent first."), &json!(1))
        );
        assert!(serde_json::from_value::<madad_record::input::FactNews>(question).is_ok());
        // Our user asked for it: a job comes for that. And a fact that is not in the line is no question.
        for message in [doubted("them-4/f1", "user"), doubted("them-4/f9", "ears")] {
            assert!(matches!(read_one(&message), Ok(Heard::Line(_))));
        }
    }

    /// `line.settled` with one word for each of these: its state, and how many readings it has.
    fn settled(words: &[(&str, usize)]) -> Value {
        let fact = |(n, (state, readings)): (usize, &(&str, usize))| {
            let readings: Vec<Value> = ["permit", "payment"][..*readings]
                .iter()
                .map(|text| json!({"value": text, "text": text, "ears": 1}))
                .collect();
            json!({"id": format!("them-4/f{n}"), "kind": "word", "value": "permit", "state": state, "ears": 1, "in_heard": [12, 18], "in_shown": [12, 18],
                "readings": readings})
        };
        let facts: Vec<Value> = words.iter().enumerate().map(fact).collect();
        let text = "We need the permit before the opening.";
        let line = json!({"id": "them-4", "side": "them", "n": 4, "rev": 8, "state": "held", "start_ms": 1000, "end_ms": 2500, "lang": "en",
            "ears": 2, "heard": {"text": text}, "shown": {"text": text, "from": "ear1", "corrected": false, "spans": []}, "facts": facts});
        json!({"v": 1, "seq": 9, "type": "line.settled", "call": "c_1", "at_ms": 5, "data": {"line": line, "changed": false}})
    }

    #[test]
    fn a_word_that_two_ears_heard_differently_is_open_and_without_a_listener_unsure() {
        let words = [("held", 1), ("held", 2), ("clear", 1), ("unsure", 2)];
        let Ok(Heard::Open(_, open)) = read_one(&settled(&words)) else {
            panic!("a doubt")
        };
        assert_eq!(open.len(), 1);
        let question = open[0].stays_open().expect("an answer").data;
        assert_eq!(question["fact"]["id"], "them-4/f1");
        assert_eq!(question["fact"]["state"], "unsure");
        assert!(matches!(
            read_one(&settled(&[("held", 1)])),
            Ok(Heard::Line(_))
        ));
        let Ok(Heard::Open(_, open)) = read_one(&settled(&[("held", 2); 50])) else {
            panic!("a doubt")
        };
        assert_eq!(
            open.len(),
            8,
            "each answer holds the whole text of the line"
        );
    }

    #[test]
    fn a_settled_line_brings_every_fact_that_is_open_and_no_other() {
        let settled = |state: &str, ears: u32| {
            let mut message = doubted("them-4/f1", "ears");
            message["type"] = json!("line.settled");
            let fact = &mut message["data"]["line"]["facts"][0];
            fact["state"] = json!(state);
            fact["ears"] = json!(ears);
            if ears == 2 {
                fact["readings"] = json!([{"value": 15, "text": "fifteen percent", "ears": 2}]);
            }
            read_one(&message)
        };
        for (state, ears) in [("checking", 1), ("held", 2)] {
            let Ok(Heard::Open(_, open)) = settled(state, ears) else {
                panic!("{state}")
            };
            assert_eq!(open.len(), 1, "{state}");
        }
        let mut long = doubted(&"x".repeat(41), "ears");
        long["data"]["line"]["facts"][0]["id"] = json!("x".repeat(41));
        for kind in ["fact.checking", "line.settled"] {
            long["type"] = json!(kind);
            assert!(matches!(read_one(&long), Ok(Heard::Line(_))), "{kind}");
        }
        for state in ["clear", "ask", "unsure", "picked", "kept"] {
            assert!(
                matches!(settled(state, 2), Ok(Heard::Line(_))),
                "{state} is over"
            );
        }
    }

    #[test]
    fn a_job_to_listen_again_brings_the_fact_and_one_to_stop_names_it() {
        let fact = doubted("them-4/f1", "ears")["data"]["line"]["facts"][0].clone();
        let asked = json!({"line_id": "them-4", "side": "them", "sound": [1000, 2500], "lang": "en", "shown": "I can pay fifteen percent first.",
            "fact_id": "them-4/f1", "fact": fact, "round": 2});
        let Ok(Heard::ListenAgain(open, None)) = job(json!("listen_again"), asked.clone()) else {
            panic!("a job")
        };
        assert_eq!(
            (open.line_id.as_str(), open.fact.id.as_str(), open.round),
            ("them-4", "them-4/f1", 2)
        );
        assert!(!format!("{open:?}").contains("fifteen"));
        assert_eq!(open.ear1, None, "an older app does not say it");
        for (name, ear1) in [("assemblyai", Some("assemblyai")), ("assemblyai+soniox", Some("assemblyai+soniox")), ("seven thousand", None)] {
            let mut asked = asked.clone();
            asked["ear1"] = json!(name);
            let Ok(Heard::ListenAgain(open, None)) = job(json!("listen_again"), asked) else {
                panic!("a job")
            };
            assert_eq!(open.ear1.as_deref(), ear1);
        }
        let mut long = asked;
        long["fact_id"] = json!("x".repeat(41));
        assert!(matches!(
            job(json!("listen_again"), long),
            Err(Unread::Broken)
        ));
        let stop = json!({"line_id": "them-4", "fact_id": "them-4/f1", "round": 2});
        let Ok(Heard::StopListening { fact_id, round }) = job(json!("stop_listening"), stop) else {
            panic!("a job")
        };
        assert_eq!((fact_id.as_str(), round), ("them-4/f1", 2));
    }

    /// The spellings of one name are compared with each other. No name has many, and one message may not make every line slow.
    #[test]
    fn a_name_has_a_few_spellings() {
        let many: Vec<String> = (0..5_000).map(|n| format!("n{n}")).collect();
        let long = "k".repeat(MAX_FORM_CHARS + 1);
        let names = json!([{"id": "p1", "kind": "person", "forms": many}, {"id": "p2", "kind": "person", "forms": [long, "Khalid", "خالد"]}]);
        let Heard::Names(Names(names)) = read_one(&json!({"type": "names", "call": "c_1", "at_ms": 5, "data": {"names": names}})).unwrap() else {
            panic!("no names");
        };
        assert_eq!((names[0].forms.len(), names[0].forms[0].as_str()), (MAX_FORMS, "n0"));
        assert_eq!(names[1].forms, ["Khalid", "خالد"]);
    }

    #[test]
    fn names_are_taken_up_to_a_number_and_never_printed() {
        let message = |count: usize| {
            let names: Vec<Value> = (0..count)
                .map(|n| json!({"id": format!("p{n}"), "forms": ["secretword"]}))
                .collect();
            json!({"type": "names", "call": "c_1", "at_ms": 5, "data": {"names": names}})
        };
        for (sent, kept) in [(0, 0), (2, 2), (MAX_NAMES + 1, MAX_NAMES)] {
            let heard = read_one(&message(sent)).unwrap();
            assert_eq!(format!("{heard:?}"), format!("Names({kept})"));
        }
        let broken = json!({"type": "names", "call": "c_1", "at_ms": 5, "data": {"names": [{"forms": "secretword"}]}});
        assert_eq!(read_one(&broken).unwrap_err(), Unread::Broken);
        assert!(!format!("{:?}", read_one(&doubted("them-4/f1", "ears"))).contains("fifteen"));
    }

    #[test]
    fn a_finished_line_is_read_with_the_exact_words_it_ended_with() {
        let Ok(Heard::Line(line)) = read_one(&sent("line.final", finished())) else {
            panic!("a line")
        };
        assert_eq!(
            (line.id.as_str(), line.side, line.rev),
            ("them-4", Side::Them, 7)
        );
        assert_eq!(
            (line.start_ms, line.end_ms, line.lang.as_deref()),
            (1000, 2500, Some("ar"))
        );
        assert_eq!(line.heard, "سبعة آلاف");
        assert!(
            !format!("{line:?}").contains("سبعة"),
            "its words are not printed"
        );
        assert!(matches!(
            read_one(&sent("fact.clear", finished())),
            Ok(Heard::Line(_))
        ));
    }

    fn job(job: Value, data: Value) -> Result<Heard, Unread> {
        read_one(&json!({"type": "job", "call": "c_1", "at_ms": 5, "do": job, "data": data}))
    }

    /// As the app's keeper writes it (services/madad-record/README.md).
    fn second_ear() -> Value {
        json!({"line_id": "them-2", "side": "them", "start_ms": 20400, "end_ms": 23800, "lang": "en",
               "heard": "I can pay fifteen percent first.",
               "words": [{"text": "I", "start_ms": 20400, "end_ms": 20520, "conf": 0.99}, {"text": "fifteen", "start_ms": 21300, "end_ms": 21700, "conf": 0.71}],
               "facts": [{"id": "them-2/f1", "kind": "percent", "value": 15, "state": "held", "ears": 1, "tries": 0, "in_heard": [10, 25], "in_shown": [10, 25], "sound": [21300, 22100]}]})
    }

    #[test]
    fn a_job_for_a_second_ear_brings_the_line_with_its_words_and_facts() {
        let Ok(Heard::SecondEar(asked)) = job(json!("second_ear"), second_ear()) else {
            panic!("a job")
        };
        assert_eq!(
            (
                asked.line.id.as_str(),
                asked.line.start_ms,
                asked.line.end_ms
            ),
            ("them-2", 20_400, 23_800)
        );
        assert_eq!(asked.line.heard, "I can pay fifteen percent first.");
        assert_eq!(
            (asked.words[1].text.as_str(), asked.words[1].conf),
            ("fifteen", Some(0.71))
        );
        let fact: Value = serde_json::from_str(asked.facts[0].get()).unwrap();
        assert_eq!(fact, second_ear()["facts"][0], "as it was sent");
        assert_eq!(asked.ear1, None, "an older app does not say it");
        let printed = format!(
            "{asked:?} {:?} {:?}",
            asked.words,
            job(json!("second_ear"), second_ear())
        );
        assert!(!printed.contains("fifteen") && !printed.contains("pay"));

        let with = |field: &str, value: Value| {
            let mut data = second_ear();
            data[field] = value;
            job(json!("second_ear"), data)
        };
        assert!(matches!(with("side", json!("both")), Ok(Heard::Other)));
        for (name, ear1) in [("soniox", Some("soniox")), ("assemblyai+soniox", Some("assemblyai+soniox")), ("seven thousand", None), ("soniox+seven thousand", None)] {
            let Ok(Heard::SecondEar(asked)) = with("ear1", json!(name)) else {
                panic!("a job")
            };
            assert_eq!(asked.ear1.as_deref(), ear1);
        }
        for (field, value) in [
            ("line_id", json!("me-2")),
            ("heard", json!("x".repeat(6_001))),
            ("end_ms", Value::Null),
            ("words", json!(["fifteen"])),
        ] {
            assert!(matches!(with(field, value), Err(Unread::Broken)), "{field}");
        }
    }

    /// What waits in memory is counted by the length of the job: nothing in it may weigh many times more than that.
    #[test]
    fn a_job_with_more_than_a_line_can_have_is_refused() {
        let with = |field: &str, one: &str, count: usize| {
            let mut data = second_ear();
            data[field] = Value::Array(vec![serde_json::from_str(one).unwrap(); count]);
            job(json!("second_ear"), data)
        };
        let word = r#"{"text": "a", "start_ms": 1, "end_ms": 2, "conf": 1}"#;
        for (field, one, most) in [("facts", "{}", MAX_FACTS), ("words", word, MAX_WORDS)] {
            assert!(
                matches!(with(field, one, most), Ok(Heard::SecondEar(_))),
                "{field}"
            );
            assert!(
                matches!(with(field, one, most + 1), Err(Unread::BadJob)),
                "{field}"
            );
        }
        // 16 KiB of nothing but empty objects, and more than that of anything.
        assert!(matches!(with("facts", "{}", 5_000), Err(Unread::BadJob)));
        assert!(matches!(with("facts", "{}", 6_000), Err(Unread::BadJob)));
        let long = format!("{:?}", "x".repeat(MAX_JOB));
        assert!(matches!(with("facts", &long, 1), Err(Unread::BadJob)));
        // Lists in lists stay the text they are.
        let deep = format!("{}{}", "[".repeat(5_000), "]".repeat(5_000));
        let message = json!({"type": "job", "call": "c_1", "at_ms": 5, "do": "second_ear", "data": second_ear()});
        let message =
            message
                .to_string()
                .replacen("\"facts\":[", &format!("\"facts\":[{deep},"), 1);
        let Ok(Sent {
            heard: Heard::SecondEar(asked),
            ..
        }) = read(message.as_bytes())
        else {
            panic!("a job")
        };
        assert_eq!((asked.facts.len(), asked.facts[0].get().len()), (2, 10_000));
    }

    #[test]
    fn a_job_nobody_here_can_do_is_named_and_an_unknown_one_is_no_mistake() {
        // The first has no fact in it, and the second no round that can be read.
        for (name, round) in [
            ("listen_again", json!(2)),
            ("stop_listening", Value::Null),
            ("translate", json!(2)),
        ] {
            let data = json!({"line_id": "them-2", "fact_id": "them-2/f1", "round": round, "shown": "words"});
            let Ok(Heard::NotHere(asked)) = job(json!(name), data) else {
                panic!("{name}")
            };
            assert_eq!(
                asked,
                NotHere {
                    job: name,
                    line_id: "them-2".into(),
                    fact_id: Some("them-2/f1".into()),
                    round: (name != "stop_listening").then_some(2),
                    every_line: None
                }
            );
            assert!(matches!(
                job(json!(name), json!({"line_id": "x".repeat(41)})),
                Err(Unread::Broken)
            ));
        }
        for unknown in [json!("command"), json!("dance"), json!(7), Value::Null] {
            assert!(matches!(job(unknown, json!(7)), Ok(Heard::Other)));
        }
        let without = json!({"type": "job", "call": "c_1", "at_ms": 5});
        assert!(matches!(read_one(&without), Ok(Heard::Other)));
    }

    fn translation() -> Value {
        json!({"line_id": "them-2", "text": "نعم، سبعة آلاف", "from": "ar", "to": "en", "keep": ["سبعة"], "again": true})
    }

    #[test]
    fn a_line_to_translate_says_which_of_its_words_are_unsure_and_never_more_than_a_line_can_carry() {
        let with = |unsure: Value, missing: Value| {
            let mut data = translation();
            (data["unsure"], data["missing"]) = (unsure, missing);
            job(json!("translate"), data)
        };
        let Ok(Heard::Translate(asked)) = with(json!([[0, 4], [6, 10]]), json!([5])) else {
            panic!("a job")
        };
        assert_eq!((asked.unsure.as_slice(), asked.missing.as_slice()), ([[0, 4], [6, 10]].as_slice(), [5].as_slice()));
        // More than a line can carry: one more than that is kept, and that says that all of it is unsure.
        let many: Vec<[usize; 2]> = (0..300).map(|n| [n, n + 1]).collect();
        let Ok(Heard::Translate(asked)) = with(json!(many), json!((0..300).collect::<Vec<usize>>())) else {
            panic!("a job")
        };
        assert_eq!((asked.unsure.len(), asked.missing.len()), (MOST_MARKS + 1, MOST_MARKS + 1));
        // Thousands of them make a job that is too long, as anything else does.
        let far_too_many: Vec<[usize; 2]> = (0..5_000).map(|n| [n, n + 1]).collect();
        assert!(matches!(with(json!(far_too_many), json!([])), Err(Unread::BadJob)));
        // A place is two numbers, and nothing else: such a job is never one to translate. Nobody here does it, and the live translation stays.
        for broken in [json!([[0]]), json!([[0, 1, 2]]), json!([["a", "b"]]), json!([[-1, 2]]), json!("all")] {
            let read = with(broken.clone(), json!([]));
            assert!(matches!(read, Ok(Heard::NotHere(_)) | Err(_)), "{broken}");
        }
    }

    #[test]
    fn a_line_to_translate_comes_with_its_words_and_both_languages() {
        let Ok(Heard::Translate(asked)) = job(json!("translate"), translation()) else {
            panic!("a job")
        };
        assert_eq!(
            (asked.line_id.as_str(), asked.text.as_str(), asked.again),
            ("them-2", "نعم، سبعة آلاف", true)
        );
        assert_eq!(
            (asked.from.as_deref(), asked.to.as_str()),
            (Some("ar"), "en")
        );
        assert_eq!(asked.keep, ["سبعة"]);
        assert!(asked.unsure.is_empty() && asked.missing.is_empty(), "no word of it is unsure when the app does not say so");
        // A job says what it is, and never what is in it.
        assert_eq!(format!("{:?}", Heard::Translate(asked)), "Translate");
        // A language that is none is as if the app had not said it, and into nothing nobody can translate.
        let with = |field: &str, value: Value| {
            let mut data = translation();
            data[field] = value;
            job(json!("translate"), data)
        };
        for from in [
            Value::Null,
            json!(""),
            json!("seven thousand"),
            json!("x".repeat(36)),
        ] {
            let read = with("from", from.clone());
            assert!(
                matches!(&read, Ok(Heard::Translate(asked)) if asked.from.is_none()),
                "{from}"
            );
        }
        for (field, value) in [
            ("to", json!("")),
            ("to", json!("seven thousand")),
            ("line_id", json!("x".repeat(41))),
        ] {
            assert!(matches!(with(field, value), Err(Unread::Broken)), "{field}");
        }
        for (field, value) in [
            ("text", json!("x".repeat(MAX_LINE_BYTES + 1))),
            ("keep", json!(vec!["a"; MAX_FACTS + 1])),
            ("keep", json!(["x".repeat(MAX_JOB)])),
        ] {
            assert!(matches!(with(field, value), Err(Unread::BadJob)), "{field}");
        }
    }

    #[test]
    fn the_lines_before_one_are_the_last_of_both_sides_that_are_still_there() {
        let now = Instant::now();
        let mut lines = Lines::default();
        let mut keep = |id: &str, start_ms: u64| {
            let side = if id.starts_with("me") {
                Side::Me
            } else {
                Side::Them
            };
            let line = Line {
                id: id.to_owned(),
                side,
                rev: 1,
                start_ms,
                end_ms: start_ms + 500,
                lang: None,
                heard: format!("words of {id}"),
            };
            lines.keep(line, now);
        };
        // They end in another order than they began, and one comes after the line that is asked.
        for (id, start_ms) in [
            ("them-1", 1_000),
            ("me-1", 3_000),
            ("them-2", 2_000),
            ("me-2", 4_000),
        ] {
            keep(id, start_ms);
        }
        for (id, start_ms) in [("them-3", 6_000), ("me-3", 5_000), ("them-4", 7_000)] {
            keep(id, start_ms);
        }
        let words = |ids: &[&str]| -> Vec<String> {
            ids.iter().map(|id| format!("words of {id}")).collect()
        };
        let before = |lines: &Lines, id: &str| -> Option<Vec<String>> {
            Some(
                lines
                    .before(id, 4)?
                    .into_iter()
                    .map(str::to_owned)
                    .collect(),
            )
        };
        assert_eq!(
            before(&lines, "them-3"),
            Some(words(&["them-2", "me-1", "me-2", "me-3"]))
        );
        assert_eq!(before(&lines, "them-1"), Some(Vec::new()));
        assert_eq!(
            before(&lines, "them-9"),
            Some(Vec::new()),
            "nobody knows where it stands"
        );
        // What was taken back is not said to anybody any more.
        lines.remove("me-2");
        assert_eq!(
            before(&lines, "them-3"),
            Some(words(&["them-1", "them-2", "me-1", "me-3"]))
        );
        assert_eq!(before(&lines, "me-2"), None);
    }

    #[test]
    fn the_line_before_is_the_last_one_of_the_same_person() {
        let mut lines = Lines::default();
        let now = Instant::now();
        let mut keep = |id: &str, start_ms: u64| {
            let line = Line {
                id: id.to_owned(),
                side: if id.starts_with("me") { Side::Me } else { Side::Them },
                rev: 1,
                start_ms,
                end_ms: start_ms + 500,
                lang: None,
                heard: format!("words of {id}"),
            };
            lines.keep(line, now);
        };
        for (id, start_ms) in [("them-1", 1_000), ("them-2", 2_000), ("me-1", 3_000), ("them-3", 4_000)] {
            keep(id, start_ms);
        }
        let line = |end_ms: u64, words: &str| Some(LineBefore::new(end_ms, words));
        assert_eq!(lines.line_before("them-3"), line(2_500, "words of them-2"));
        assert_eq!(lines.line_before("me-1"), None, "they had not spoken yet");
        assert_eq!(lines.line_before("them-1"), None);
        assert_eq!(lines.line_before("them-9"), None, "nobody knows that line");
        lines.remove("them-2");
        assert_eq!(lines.line_before("them-3"), line(2_500, ""), "taken back, but it was said there");
    }

    #[test]
    fn what_is_not_a_line_of_one_side_starts_nothing() {
        let with = |field: &str, value: Value| {
            let mut line = finished();
            line[field] = value;
            read_one(&sent("line.final", line))
        };
        assert!(matches!(with("side", json!("both")), Ok(Heard::Other)));
        for (field, value) in [
            ("id", json!("me-4")),
            ("id", json!("them-")),
            ("id", json!("them-4 seven thousand")),
            ("id", json!("them-12345678901")),
            ("end_ms", Value::Null),
            ("heard", Value::Null),
            ("heard", json!({"text": "x".repeat(6_001)})),
            ("start_ms", json!(-1)),
        ] {
            assert!(matches!(with(field, value), Err(Unread::Broken)), "{field}");
        }
        assert!(matches!(
            with("lang", json!("seven thousand")),
            Ok(Heard::Line(Line { lang: None, .. }))
        ));
        assert!(matches!(read(b"seven thousand"), Err(Unread::Broken)));
        assert!(matches!(
            read_one(&json!({"type": "check.card", "call": "c_1", "at_ms": 5, "data": {}})),
            Ok(Heard::Other)
        ));
        assert!(matches!(
            read_one(&json!({"type": "check.card", "call": "c_1", "data": {}})),
            Err(Unread::Broken)
        ));
    }

    #[test]
    fn a_record_has_a_name_of_one_fixed_form() {
        let with = |name: &str| {
            let message = json!({"type": "check.card", "call": name, "at_ms": 5, "data": {}});
            read(message.to_string().as_bytes()).map(|sent| sent.record)
        };
        let longest = format!("c_{}", "x".repeat(64));
        for name in ["c_1", "c_7f3k", "c_0B5e2c7a-1f_3", longest.as_str()] {
            assert_eq!(with(name), Ok(name.to_owned()));
        }
        let too_long = format!("{longest}x");
        for name in [
            "",
            "c",
            "c_",
            "c-1",
            "C_1",
            "r_1",
            " c_1",
            "c_1 ",
            "c_1\n",
            "c_\u{e4}",
            "c_../x",
            "c_a.b",
            too_long.as_str(),
        ] {
            assert_eq!(with(name), Err(Unread::Broken), "{name:?}");
        }
    }

    #[test]
    fn a_state_this_relay_does_not_know_takes_no_sound() {
        let state = |state: &str, checks: &str| {
            let message = json!({"type": "call.state", "call": "c_1", "at_ms": 5, "data": {"state": state, "checks": checks}});
            let Ok(Heard::State(state, _)) = read_one(&message) else {
                panic!("a state")
            };
            (state.recording, state.checks)
        };
        assert_eq!(state("live", "on"), (Recording::On, Checks::On));
        assert_eq!(state("before", "off"), (Recording::On, Checks::Off));
        assert_eq!(
            state("paused", "paused"),
            (Recording::Still, Checks::Paused)
        );
        assert_eq!(state("after", "new"), (Recording::Still, Checks::Paused));
        assert_eq!(state("ended", "on"), (Recording::Ended, Checks::On));
        assert_eq!(state("new", "on"), (Recording::Still, Checks::On));
    }

    fn a_line(id: &str, rev: u64, heard: &str, end_ms: u64) -> Line {
        Line {
            id: id.into(),
            side: Side::Me,
            rev,
            start_ms: 0,
            end_ms,
            lang: None,
            heard: heard.into(),
        }
    }

    #[test]
    fn a_line_keeps_its_words_and_an_older_copy_changes_nothing() {
        let now = Instant::now();
        let mut lines = Lines::default();
        for (rev, heard, end_ms) in [(2, "a", 10), (3, "b", 20), (1, "c", 30)] {
            lines.keep(a_line("me-1", rev, heard, end_ms), now);
        }
        let kept = &lines.find("me-1").unwrap().line;
        assert_eq!((kept.rev, kept.heard.as_str(), kept.end_ms), (3, "a", 20));
    }

    #[test]
    fn a_line_is_heard_once_and_its_result_given_once_to_each_connection() {
        let now = Instant::now();
        let line = a_line("me-1", 0, "a", 10);
        let mut lines = Lines::default();
        assert_eq!(lines.start(&line, now), Start::Now);
        assert_eq!(lines.start(&line, now), Start::No, "it is being heard");
        lines.done("me-1", Some("result".into()), true);
        assert_eq!(lines.start(&line, now), Start::No, "the app has it");
        // The next answer comes while nobody is connected.
        lines.done("me-1", Some("late".into()), false);
        assert_eq!(lines.start(&line, now), Start::Again(vec!["late".into()]));
        lines.untold();
        let both = vec!["result".into(), "late".into()];
        let again = lines.start(&line, now);
        assert_eq!(format!("{again:?}"), "Again(2)", "they are not printed");
        assert_eq!(again, Start::Again(both));
        assert_eq!(lines.start(&line, now), Start::No);

        // A pause stopped it: the app may ask again.
        let line = a_line("me-2", 0, "a", 10);
        lines.keep(a_line("me-2", 4, "a", 10), now);
        assert_eq!(lines.start(&line, now), Start::Now);
        lines.stop();
        assert!(lines.heard("me-2").is_none());
        assert_eq!(lines.start(&line, now), Start::Now);
        assert!(lines.heard("me-2").is_some());
        // Its engine had no answer: it is not paid twice.
        lines.done("me-2", None, true);
        lines.untold();
        assert_eq!(lines.start(&line, now), Start::No);

        // Something it was made from is gone: it does not come again, and the line is not heard again.
        lines.untold();
        lines.forget_results();
        assert_eq!(lines.start(&a_line("me-1", 0, "a", 10), now), Start::No);
        let Work::Done { results, .. } = &lines.find("me-1").unwrap().work else {
            panic!("it was heard")
        };
        assert!(results.is_empty());

        lines.remove("me-2");
        lines.keep(a_line("me-2", 9, "b", 10), now);
        assert_eq!(lines.start(&line, now), Start::No, "it was taken back");
        assert_eq!(lines.find("me-2").unwrap().line.heard, "");
    }

    /// `line.settled` before the second engine answered, with one price in the line that waits for it.
    fn settled_early(state: &str, sound: &str) -> Option<Box<record::Line>> {
        let mut message = doubted("them-4/f1", "ears");
        message["type"] = json!("line.settled");
        let line = &mut message["data"]["line"];
        (line["ears"], line["sound"]) = (json!(1), json!(sound));
        line["facts"][0]["state"] = json!(state);
        line["facts"][0]["readings"] = json!([{"value": 15, "text": "fifteen percent", "ears": 1}]);
        read(message.to_string().as_bytes()).unwrap().early
    }

    /// The answer of the second engine about that price.
    fn answered(state: &str, value: u32, ears: u32) -> Value {
        json!({"ears": 2, "facts": [{"id": "them-4/f1", "kind": "percent", "value": value, "state": state, "ears": ears, "in_heard": [10, 25], "in_shown": [10, 25],
            "readings": [{"value": value, "text": "fifteen percent", "ears": ears}]}]})
    }

    #[test]
    fn a_price_of_a_line_that_settled_early_is_open_when_both_ears_heard_it_alike() {
        let now = Instant::now();
        let with = |early: Option<Box<record::Line>>| {
            let mut lines = Lines::default();
            lines.start(&a_line("them-4", 0, "a", 10), now);
            let open = early.map_or_else(Vec::new, |early| lines.settled_early(early));
            assert!(open.is_empty(), "nobody has answered yet");
            lines
        };
        for (sound, answer, opens) in [
            ("normal", answered("held", 15, 2), true),
            ("quiet", answered("clear", 15, 2), true),
            // Two ears are enough for it, and the app makes it clear itself.
            ("normal", answered("clear", 15, 2), false),
            // Not the same, not two of them, or in doubt, and then the app says so.
            ("quiet", answered("clear", 50, 2), false),
            ("quiet", answered("held", 15, 1), false),
            ("quiet", answered("checking", 15, 2), false),
            ("quiet", json!({"no_clip": "gap"}), false),
        ] {
            let mut lines = with(settled_early("held", sound));
            let open = lines.both_heard("them-4", &answer);
            assert_eq!(open.len(), usize::from(opens), "{sound} {answer}");
            assert!(
                open.iter()
                    .all(|open| open.round == 1 && open.fact.ears == Some(2))
            );

            // The other way round: the answer was there first, and only its message is kept.
            let mut lines = with(None);
            let message = json!({"type": "result", "of": "ear2", "data": answer});
            lines.done("them-4", Some(message.to_string()), true);
            let early = settled_early("held", sound).expect("one that waits");
            assert_eq!(
                lines.settled_early(early).len(),
                usize::from(opens),
                "{sound} {answer}"
            );
        }
        for state in ["clear", "checking", "not_checked"] {
            assert!(
                settled_early(state, "quiet").is_none(),
                "{state} waits for nobody"
            );
        }
        // It is counted, and it goes with its line.
        let mut lines = with(settled_early("held", "quiet"));
        let bytes = lines.find("them-4").unwrap().bytes();
        assert!(bytes > size_of::<record::Fact>(), "{bytes}");
        lines.remove("them-4");
        let answer = answered("held", 15, 2);
        assert!(lines.both_heard("them-4", &answer).is_empty());
        let early = settled_early("held", "quiet").unwrap();
        assert!(lines.settled_early(early).is_empty(), "it was taken back");
        assert!(lines.find("them-4").unwrap().early.is_none());
    }

    #[test]
    fn lines_go_with_their_sound_and_never_take_more_than_their_share() {
        let now = Instant::now();
        let mut lines = Lines::default();
        lines.keep(a_line("me-0", 1, "a", 10), now);
        lines.keep(a_line("me-1", 1, "a", 10), now + Duration::from_secs(1));
        lines.age(now + Duration::from_secs(90));
        assert!(lines.find("me-0").is_none() && lines.find("me-1").is_some());
        for n in 2..=MAX_LINES + 1 {
            lines.keep(a_line(&format!("me-{n}"), 1, "a", 10), now);
        }
        assert_eq!(lines.0.len(), MAX_LINES);
        assert!(lines.find("me-1").is_none(), "the oldest goes first");
        for n in 0..30 {
            let id = format!("them-{n}");
            lines.start(&a_line(&id, 1, &"w".repeat(MAX_LINE_BYTES), 10), now);
            lines.done(&id, Some("r".repeat(3_000)), true);
            assert!(lines.0.iter().map(Kept::bytes).sum::<usize>() <= MAX_LINES_BYTES);
        }
        assert!(lines.find("them-29").is_some());
    }

    #[test]
    fn the_next_line_is_the_first_one_after_it_of_the_same_person() {
        let mut lines = Lines::default();
        let now = Instant::now();
        let put = |lines: &mut Lines, id: &str, side: Side, start_ms: u64| {
            let line = Line {
                id: id.into(),
                rev: 1,
                side,
                start_ms,
                end_ms: start_ms + 900,
                lang: Some("en".into()),
                heard: format!("words of {id}"),
            };
            lines.keep(line, now);
        };
        let next = |lines: &Lines, id: &str| lines.after(id, now);
        let is = |words: &str| Some(words.to_owned());
        // It ends at 1,900, so its longest clip ends at 3,700.
        put(&mut lines, "them-1", Side::Them, 1_000);
        put(&mut lines, "me-1", Side::Me, 2_000);
        assert_eq!(next(&lines, "them-1"), None, "the other person has another line");
        put(&mut lines, "them-3", Side::Them, 3_700);
        put(&mut lines, "them-2", Side::Them, 2_000);
        assert_eq!(next(&lines, "them-1"), is("words of them-2"));
        assert_eq!(next(&lines, "them-3"), None, "what came before it does not count");
        lines.remove("them-2");
        assert_eq!(next(&lines, "them-1"), is("words of them-3"));
        lines.remove("them-3");
        put(&mut lines, "them-4", Side::Them, 3_701);
        assert_eq!(next(&lines, "them-1"), is(""), "nobody heard that one in the clip");
        assert_eq!(next(&lines, "them-9"), is(""), "nobody knows that line here");
    }

    #[test]
    fn nobody_waits_for_a_next_line_when_the_line_itself_is_old() {
        let mut lines = Lines::default();
        let came = Instant::now();
        let line = Line {
            id: "them-1".into(),
            rev: 1,
            side: Side::Them,
            start_ms: 1_000,
            end_ms: 1_900,
            lang: Some("en".into()),
            heard: "words".into(),
        };
        lines.keep(line, came);
        let after = |secs: u64| lines.after("them-1", came + Duration::from_secs(secs));
        assert_eq!((after(0), after(29)), (None, None));
        assert_eq!((after(30), after(600)), (Some(String::new()), Some(String::new())));
    }
}
