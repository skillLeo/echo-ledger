//! "Listen again" on an older line. The relay keeps the last 90 seconds of a call and nothing older, so for one press of our
//! user the app hands over that one line once more, out of its own recording (services/assist-relay/PROTOCOL.md, "An older
//! line"). [`Older`] knows what may go, reads it, and keeps it until the sender takes it ([`super::link::Way`]).
//!
//! - A window names a line and nothing else. Its side and its time are the record's own ([`Older::message`]).
//! - Around the line goes the margin that every listen gets ([`AROUND_MS`]), but no sound of a time in which nobody was to
//!   hear it: captions or checks were off or paused, or the side was muted ([`Times`]).
//! - The recording is only read, a packet at a time, and there is no copy of it on the disk. What was read is zero in
//!   memory once it is packed.
//! - One line at a time, never faster than the connection may carry beside the sound that runs.
//! - Without the relay's word that it can do this nothing of it happens: it gets the job as it is, and says that the line
//!   is too old.
//!
//! A log gets the length of what went and how it ended: no line, no side and no time of the call.

use std::collections::{HashMap, VecDeque};
use std::fs::File;
use std::io::{Read, Seek, SeekFrom};
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::Duration;

use madad_record::keeper::Now;
use madad_record::output::{ListenAgain, Message};
use madad_record::record::{Captions, Checks, Moment, Side as Speaker};
use madad_sound::frame::{PACKETS, write_piece};
use madad_sound::{Encoder, Format, PACKET_MS, PACKET_SAMPLES, SAMPLES_PER_MS, Side, Sound};
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::Notify;
use zeroize::Zeroizing;

use super::hear::sound_begins;
use crate::audio::recorder::IN_THE_ROOM;
use crate::audio::sleep::Reading;

/// The sound that goes with a line, before it and behind it: what the relay itself takes for every listen.
pub const AROUND_MS: u64 = 1_800;
/// The most that goes for one press.
pub const MOST_MS: u64 = 20_000;
/// A line that began this long ago is still in the relay, which keeps 90 seconds. The window counts the same (`again/rule.ts`).
pub const STILL_THERE_MS: u64 = 80_000;
/// When the recording stands still this long, the relay lets go of what it holds: it waits 8 seconds, and its clock is not ours.
const RESTS: Duration = Duration::from_secs(5);
/// One message holds this much, always.
const FRAME_MS: u64 = PACKETS as u64 * PACKET_MS;
/// Silence behind the sound: Opus keeps the end of a packet for the next one.
const BEHIND_MS: u64 = PACKET_MS;
/// The margin keeps this far away from a time in which nobody was to hear: a press and the record's word of it are not the
/// same moment.
const AWAY_MS: u64 = 100;
/// So long after the other side spoke their voice may still be in the microphone's file.
const ROOM_MS: u64 = IN_THE_ROOM / SAMPLES_PER_MS as u64;
/// So many messages go at once, and then a pause: 48 KB a second beside the 12 of the call. A connection may carry 75.
const AT_ONCE: usize = 8;
const PAUSE: Duration = Duration::from_millis(100);
/// The longest text the relay takes.
const MAX_TEXT: usize = 64 * 1024;

// ---- What may go -------------------------------------------------------------------------------------------------

/// A stretch of the recording.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Span {
    pub start_ms: u64,
    pub end_ms: u64,
}

impl Span {
    /// How many messages it takes with the silence behind it.
    pub fn frames(self) -> u64 {
        (self.end_ms - self.start_ms + BEHIND_MS).div_ceil(FRAME_MS)
    }
}

/// Whether the sound of a side may leave this computer.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum May {
    Yes,
    /// The checks stood still, or nobody knows: a line of this time can be asked for, what was said around it cannot.
    NotAround,
    /// Our user had switched it off, or the other side, whom the microphone hears through loudspeakers: nothing of this time
    /// leaves.
    No,
}

/// When each side of a call was to be heard, and when not.
#[derive(Debug)]
pub struct Times {
    /// Each entry holds from its time until the next one's.
    sides: [Vec<(u64, May)>; 2],
    call: May,
    muted: [bool; 2],
    /// Until when the microphone may still hear what was said while their voice was off.
    room_until_ms: u64,
}

impl Default for Times {
    fn default() -> Self {
        // What was before this record began, nobody can say.
        Self { sides: [vec![(0, May::NotAround)], vec![(0, May::NotAround)]], call: May::NotAround, muted: [false; 2], room_until_ms: 0 }
    }
}

impl Times {
    /// From `at_ms` on the captions and the checks are like this.
    pub fn are(&mut self, at_ms: u64, captions: Captions, checks: Checks) {
        self.call = match (captions, checks) {
            (Captions::Off, _) | (_, Checks::Off) => May::No,
            (Captions::On | Captions::Reconnecting, Checks::On) => May::Yes,
            _ => May::NotAround,
        };
        self.note(at_ms);
    }

    /// From `at_ms` on this side is muted, or not any more.
    pub fn mute(&mut self, at_ms: u64, side: Side, muted: bool) {
        let was = std::mem::replace(&mut self.muted[side as usize], muted);
        if side == Side::Them && was && !muted {
            self.room_until_ms = at_ms.saturating_add(ROOM_MS);
        }
        self.note(at_ms);
    }

    fn note(&mut self, at_ms: u64) {
        // The file has what the microphone heard, their voice too, and nobody can take it out again.
        let [me, them] = self.muted;
        let from = [(at_ms.max(self.room_until_ms), me || them), (at_ms, them)];
        for (times, (at_ms, stays)) in self.sides.iter_mut().zip(from) {
            let may = if stays { May::No } else { self.call };
            // The clock of the recording never goes back; what was said about a time stays.
            let last = times.last().map_or((0, May::NotAround), |last| *last);
            if last.1 != may {
                times.push((at_ms.max(last.0), may));
            }
        }
    }

    /// Whether a line of this side may be asked for now. What was said while both voices were on may go also while the other
    /// one is off.
    fn may_now(&self, side: Side) -> bool {
        self.call == May::Yes && !self.muted[side as usize]
    }

    /// The stretches of `side` that are not open, with what they are.
    fn closed(&self, side: Side) -> impl Iterator<Item = (u64, u64, May)> {
        let times = &self.sides[side as usize];
        let ends = times.iter().skip(1).map(|next| next.0).chain([u64::MAX]);
        times.iter().zip(ends).map(|(&(from, may), to)| (from, to, may)).filter(|(from, to, may)| *may != May::Yes && from < to)
    }

    /// The line from `start_ms` to `end_ms` with as much around it as may go. `None`: nothing of it may, or it is too long.
    pub fn around(&self, side: Side, Span { start_ms, end_ms }: Span) -> Option<Span> {
        let room = (MOST_MS - BEHIND_MS).checked_sub(end_ms.checked_sub(start_ms).filter(|long| *long > 0)?)?;
        let (mut from, mut to) = (start_ms.saturating_sub(AROUND_MS), end_ms.saturating_add(AROUND_MS));
        for (closed_from, closed_to, may) in self.closed(side) {
            if may == May::No && closed_from < end_ms && closed_to > start_ms {
                return None;
            }
            let (near_from, near_to) = (closed_from.saturating_sub(AWAY_MS), closed_to.saturating_add(AWAY_MS));
            if near_from < start_ms && near_to > from {
                from = near_to.min(start_ms);
            }
            if near_to > end_ms && near_from < to {
                to = near_from.max(end_ms);
            }
        }
        let (before, after) = (start_ms - from, to - end_ms);
        let before = before.min((room / 2).max(room.saturating_sub(after)));
        Some(Span { start_ms: start_ms - before, end_ms: end_ms + after.min(room - before) })
    }
}

// ---- Reading and packing it --------------------------------------------------------------------------------------

/// A stretch of one side in the recorder's own file, which it may still write.
struct Reader {
    file: File,
    side: Side,
    encoder: Encoder,
    span: Span,
    /// The sound that is not read yet, in samples.
    left: u64,
    /// How many messages were made.
    made: u64,
}

impl Reader {
    /// `line`: what has to be there. Of the margin behind it goes what is written.
    fn open(dir: &Path, side: Side, line: Span, span: Span, format: Format) -> Result<Self, String> {
        let name = match side {
            Side::Me => "mic.wav",
            Side::Them => "system.wav",
        };
        let error = |e: std::io::Error| e.kind().to_string();
        let mut file = File::open(dir.join(name)).map_err(error)?;
        // The head tells an old length while the recorder writes: the sound goes as far as the file does.
        let begins = sound_begins(&mut file)?;
        let written = file.metadata().map_err(error)?.len().saturating_sub(begins) / (2 * SAMPLES_PER_MS as u64);
        if written < line.end_ms {
            return Err("this line is not written".into());
        }
        let span = Span { end_ms: span.end_ms.min(written), ..span };
        file.seek(SeekFrom::Start(begins + span.start_ms * SAMPLES_PER_MS as u64 * 2)).map_err(error)?;
        let encoder = Encoder::new(format).map_err(|e| e.to_string())?;
        Ok(Self { file, side, encoder, span, left: (span.end_ms - span.start_ms) * SAMPLES_PER_MS as u64, made: 0 })
    }

    /// The next message; none after the last one.
    fn message(&mut self) -> Result<Option<Sound>, String> {
        if self.made == self.span.frames() {
            return Ok(None);
        }
        let mut packets = Vec::with_capacity(PACKETS);
        for _ in 0..PACKETS {
            // Behind the sound comes silence, never what the file has there.
            let mut bytes = Zeroizing::new([0u8; PACKET_SAMPLES * 2]);
            let mut samples = Zeroizing::new([0i16; PACKET_SAMPLES]);
            let count = self.left.min(PACKET_SAMPLES as u64) as usize;
            self.file.read_exact(&mut bytes[..count * 2]).map_err(|e| e.kind().to_string())?;
            self.left -= count as u64;
            for (sample, two) in samples.iter_mut().zip(bytes.as_chunks().0) {
                *sample = i16::from_le_bytes(*two);
            }
            packets.push(self.encoder.encode(&samples).map_err(|e| e.to_string())?);
        }
        let start_ms = self.span.start_ms + self.made * FRAME_MS;
        self.made += 1;
        write_piece(self.side, start_ms, &packets).map(Some).map_err(|e| e.to_string())
    }
}

// ---- On its way --------------------------------------------------------------------------------------------------

/// What an older line needs of the call around it.
pub struct Own {
    /// The folder the recorder writes this call into.
    pub folder: PathBuf,
    pub format: Format,
    /// Told whenever older lines can be heard again from now on, or cannot any more.
    pub can: Box<dyn Fn(bool) + Send + Sync>,
}

/// A finished line, as the record has it.
struct Line {
    side: Side,
    at: Span,
    lang: Option<String>,
    /// What ear 1 heard. The places of the facts count in it.
    heard: String,
}

enum Goes {
    Text(String),
    Sound(Sound),
}

/// The line that is being handed over.
struct Run {
    line_id: String,
    side: Side,
    /// The facts that were asked for, with their round.
    jobs: Vec<(String, u32)>,
    /// Asked for before the first job is on its way: they follow it.
    waiting: Vec<String>,
    begun: bool,
    /// Everything of it was put into the row.
    whole: bool,
}

#[derive(Default)]
struct State {
    times: Times,
    lines: HashMap<String, Line>,
    /// Where the recording was, when (on the clock that stands still in a sleep), and whether it runs.
    at: (u64, u64, bool),
    /// The relay said that it takes older lines, and that this call may have a line heard again.
    takes: bool,
    may: bool,
    /// The last word about it.
    said: bool,
    /// The relay has nothing of this call from before this time.
    since_ms: u64,
    /// Since when the recording stands still, by the clock that never does.
    rests: Option<Reading>,
    run: Option<Run>,
    /// Counts them: what was read for one that was stopped is for nobody.
    nr: u64,
    row: VecDeque<Goes>,
}

impl State {
    fn now_ms(&self, steady_ms: u64) -> u64 {
        let (rec_ms, then, runs) = self.at;
        rec_ms.saturating_add(if runs { steady_ms.saturating_sub(then) } else { 0 })
    }

    /// Ends the one that is on its way. What waits of it is dropped, and with that it is zero.
    fn stop(&mut self) -> Option<Run> {
        self.nr += 1;
        self.row.clear();
        self.run.take()
    }

    /// A job for a line whose own job stands in the row, or was taken out of it already: behind that one, before its sound.
    fn follow(&mut self, text: String) {
        let behind = self.row.iter().rposition(|goes| matches!(goes, Goes::Text(_))).map_or(0, |last| last + 1);
        self.row.insert(behind, Goes::Text(text));
    }

    fn ends(&mut self) {
        if self.row.is_empty() && self.run.as_ref().is_some_and(|run| run.whole) {
            self.run = None;
        }
    }
}

/// What came of a wish.
pub enum Asked {
    /// The relay gets the job as it is.
    AsItIs,
    /// It goes from here, with its sound.
    Goes,
    /// Not now. This is the answer for the record.
    Not(String),
}

/// The older lines of one call.
pub struct Older {
    call: Arc<str>,
    own: Option<Own>,
    state: Mutex<State>,
    /// Told when there is something to take.
    news: Arc<Notify>,
}

impl Older {
    /// Without `own` no older line goes anywhere.
    pub fn new(call: Arc<str>, own: Option<Own>, news: Arc<Notify>) -> Arc<Self> {
        Arc::new(Self { call, own, state: Mutex::default(), news })
    }

    fn lock(&self) -> MutexGuard<'_, State> {
        self.state.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// Reads what the record says: how the call is, its finished lines, and which of them are gone. `read`: both clocks of
    /// the computer now.
    pub fn message(&self, now: Now, read: Reading, message: &Message) {
        #[derive(Deserialize)]
        struct Whole<T> {
            data: T,
        }
        #[derive(Deserialize)]
        struct Call {
            state: Moment,
            captions: Captions,
            checks: Checks,
        }
        #[derive(Deserialize)]
        struct Final {
            line: madad_record::record::Line,
        }
        #[derive(Deserialize)]
        struct Gone {
            line_id: String,
        }
        if self.own.is_none() {
            return;
        }
        let mut state = self.lock();
        (state.at.0, state.at.1) = (now.rec_ms, now.steady_ms);
        match message.kind {
            "call.state" => {
                let Ok(Whole { data: call }) = serde_json::from_str::<Whole<Call>>(&message.json) else { return };
                state.at.2 = matches!(call.state, Moment::Before | Moment::Live);
                let rested = match (state.at.2, state.rests) {
                    (true, then) => {
                        state.rests = None;
                        then.is_some_and(|then| read.since(then) >= RESTS)
                    }
                    (false, then) => {
                        state.rests = then.or(Some(read));
                        false
                    }
                };
                // With the checks off it lets go of everything at once.
                if rested || call.checks == Checks::Off {
                    state.since_ms = now.rec_ms;
                }
                state.times.are(now.rec_ms, call.captions, call.checks);
                if call.state == Moment::Ended || call.captions == Captions::Off || call.checks != Checks::On {
                    // The record waits for nothing of it any more.
                    state.stop();
                }
                if call.state == Moment::Ended {
                    state.lines.clear();
                }
            }
            "line.final" => {
                let Ok(Whole { data: Final { line } }) = serde_json::from_str::<Whole<Final>>(&message.json) else { return };
                let side = match line.side {
                    Speaker::Me => Side::Me,
                    Speaker::Them => Side::Them,
                    // One microphone that hears everybody: captions only.
                    Speaker::Both | Speaker::Unknown => return,
                };
                if let (Some(end_ms), Some(heard)) = (line.end_ms, line.heard) {
                    let at = Span { start_ms: line.start_ms, end_ms };
                    state.lines.insert(line.id, Line { side, at, lang: line.lang, heard: heard.text });
                }
            }
            // What was never said, or was the echo of the other side: not one word of it stays here.
            "line.gone" => {
                let Ok(Whole { data: Gone { line_id } }) = serde_json::from_str::<Whole<Gone>>(&message.json) else { return };
                state.lines.remove(&line_id);
                if state.run.as_ref().is_some_and(|run| run.line_id == line_id) {
                    state.stop();
                }
            }
            _ => {}
        }
    }

    /// Our user wants a fact of a line heard again.
    pub fn ask(self: &Arc<Self>, now: Now, job: &ListenAgain) -> Asked {
        let Some(own) = &self.own else { return Asked::AsItIs };
        let mut state = self.lock();
        (state.at.0, state.at.1) = (now.rec_ms, now.steady_ms);
        let Some(line) = state.lines.get(&job.line_id) else { return Asked::AsItIs };
        let (side, at) = (line.side, line.at);
        let with = json!({"start_ms": at.start_ms, "end_ms": at.end_ms, "lang": line.lang, "heard": line.heard});
        let is_there = at.start_ms >= now.rec_ms.saturating_sub(STILL_THERE_MS).max(state.since_ms);
        if is_there || !state.takes || !state.may || !state.times.may_now(side) {
            return Asked::AsItIs;
        }
        if let Some(run) = &mut state.run {
            // Its sound is enough for one more fact of the same line. Another line has to wait.
            if run.line_id != job.line_id {
                return Asked::Not(not_heard(&job.line_id, &job.fact_id, job.round, "busy"));
            }
            let Some(text) = text(&self.call, now.rec_ms, job, None) else { return Asked::AsItIs };
            run.jobs.push((job.fact_id.clone(), job.round));
            if run.begun {
                state.follow(text);
            } else {
                run.waiting.push(text);
            }
            return Asked::Goes;
        }
        let Some(span) = state.times.around(side, at) else { return Asked::AsItIs };
        state.nr += 1;
        let (nr, older, job, folder, format) = (state.nr, self.clone(), job.clone(), own.folder.clone(), own.format);
        let jobs = vec![(job.fact_id.clone(), job.round)];
        state.run = Some(Run { line_id: job.line_id.clone(), side, jobs, waiting: Vec::new(), begun: false, whole: false });
        // Reading waits for the disk, and packing takes a moment: neither happens on the thread of the record.
        let started = std::thread::Builder::new().name("el-older-line".into()).spawn(move || {
            let (ms, how) = match Reader::open(&folder, side, at, span, format) {
                Ok(reader) => older.hand_over(nr, now.rec_ms, &job, with, reader),
                Err(why) => {
                    // As without all this: the relay says that the line is too old.
                    older.put(nr, text(&older.call, now.rec_ms, &job, None).map(Goes::Text), true);
                    (0, why)
                }
            };
            eprintln!("[echoledger] an older line was asked for again: {ms} ms of it, {how}");
        });
        if started.is_err() {
            state.stop();
            return Asked::AsItIs;
        }
        Asked::Goes
    }

    /// The job, and at once its sound. How much of it went into the row, and how that ended.
    fn hand_over(&self, nr: u64, at_ms: u64, job: &ListenAgain, mut with: Value, mut reader: Reader) -> (u64, String) {
        const STOPPED: &str = "stopped";
        with["piece"] = json!({"start_ms": reader.span.start_ms, "frames": reader.span.frames()});
        let Some(text) = text(&self.call, at_ms, job, Some(with)) else { return (0, "its job is too long".into()) };
        if !self.put(nr, Some(Goes::Text(text)), false) {
            return (0, STOPPED.into());
        }
        loop {
            for _ in 0..AT_ONCE {
                let ms = reader.made * FRAME_MS;
                match reader.message() {
                    Ok(Some(sound)) => {
                        if !self.put(nr, Some(Goes::Sound(sound)), false) {
                            return (ms, STOPPED.into());
                        }
                    }
                    Ok(None) => {
                        self.put(nr, None, true);
                        return (ms, "handed over".into());
                    }
                    // The relay waits for the rest and then gives up by itself.
                    Err(why) => {
                        self.put(nr, None, true);
                        return (ms, why);
                    }
                }
            }
            std::thread::sleep(PAUSE);
        }
    }

    /// Puts something of hand-over `nr` into the row. `false`: that one was stopped, and nothing more of it goes.
    fn put(&self, nr: u64, goes: Option<Goes>, whole: bool) -> bool {
        let mut state = self.lock();
        let State { run: Some(run), row, nr: newest, .. } = &mut *state else { return false };
        if *newest != nr {
            return false;
        }
        row.extend(goes);
        if !run.begun {
            run.begun = true;
            row.extend(run.waiting.drain(..).map(Goes::Text));
        }
        run.whole = whole;
        state.ends();
        drop(state);
        self.news.notify_one();
        true
    }

    /// A side is muted from now on, or not any more. The answers for the record: what was on its way does not go.
    pub fn mute(&self, steady_ms: u64, side: Side, muted: bool) -> Vec<String> {
        let mut state = self.lock();
        let now_ms = state.now_ms(steady_ms);
        state.times.mute(now_ms, side, muted);
        if !muted || state.run.as_ref().is_none_or(|run| run.side != side) {
            return Vec::new();
        }
        let run = state.stop();
        run.into_iter().flat_map(|run| run.jobs.into_iter().map(move |(fact_id, round)| not_heard(&run.line_id, &fact_id, round, "gap"))).collect()
    }

    /// The relay's `ready`, or its word about a newer ticket.
    pub fn told(&self, steady_ms: u64, message: &str) {
        #[derive(Deserialize)]
        struct Said {
            #[serde(rename = "type")]
            kind: String,
            resumed: Option<bool>,
            piece: Option<bool>,
            rights: Option<Vec<String>>,
        }
        let Ok(said) = serde_json::from_str::<Said>(message) else { return };
        if !matches!(said.kind.as_str(), "ready" | "ticket") {
            return;
        }
        let mut state = self.lock();
        if said.kind == "ready" {
            state.stop();
            state.takes = said.piece == Some(true);
            if said.resumed != Some(true) {
                state.since_ms = state.now_ms(steady_ms);
            }
        }
        state.may = said.rights.is_some_and(|rights| rights.iter().any(|right| right == "again"));
        self.say(state);
    }

    /// The connection is over, and what was for it.
    pub fn lost(&self) {
        let mut state = self.lock();
        state.stop();
        state.takes = false;
        self.say(state);
    }

    fn say(&self, mut state: MutexGuard<'_, State>) {
        let can = state.takes && state.may;
        let is_new = std::mem::replace(&mut state.said, can) != can;
        drop(state);
        if let Some(own) = self.own.as_ref().filter(|_| is_new) {
            (own.can)(can);
        }
    }

    /// There is something to take.
    pub fn waits(&self) -> bool {
        !self.lock().row.is_empty()
    }

    /// The text that goes next. `None`: nothing waits, or sound comes first.
    pub fn text(&self) -> Option<String> {
        self.take(|goes| matches!(goes, Goes::Text(_))).and_then(|goes| if let Goes::Text(text) = goes { Some(text) } else { None })
    }

    /// The sound that goes next. `None`: nothing waits, or a text comes first.
    pub fn sound(&self) -> Option<Sound> {
        self.take(|goes| matches!(goes, Goes::Sound(_))).and_then(|goes| if let Goes::Sound(sound) = goes { Some(sound) } else { None })
    }

    fn take(&self, is_it: impl FnOnce(&Goes) -> bool) -> Option<Goes> {
        let mut state = self.lock();
        let goes = if state.row.front().is_some_and(is_it) { state.row.pop_front() } else { None };
        state.ends();
        goes
    }
}

/// The job for the relay. `with`: what it has to know of a line it has forgotten, and which sound follows.
fn text(call: &str, at_ms: u64, job: &ListenAgain, with: Option<Value>) -> Option<String> {
    let mut data = serde_json::to_value(job).ok()?;
    if let (Value::Object(data), Some(Value::Object(with))) = (&mut data, with) {
        data.extend(with);
    }
    let text = json!({"type": "job", "call": call, "at_ms": at_ms, "do": "listen_again", "data": data}).to_string();
    (text.len() <= MAX_TEXT).then_some(text)
}

/// Nobody hears this fact again now, in the record's words.
fn not_heard(line_id: &str, fact_id: &str, round: u32, why: &str) -> String {
    json!({"in": "not_heard_again", "data": {"line_id": line_id, "fact_id": fact_id, "round": round, "why": why}}).to_string()
}
