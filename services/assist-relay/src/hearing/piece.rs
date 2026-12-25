//! An older line that our user wants heard again (PROTOCOL.md, "An older line").
//!
//! No sound of a call stays here for more than 90 seconds, and this changes nothing of that: the app hands over this one
//! line once more, for one job. The job comes first and says which line and how much sound; without such a job nothing is
//! taken. The sound has a place of its own beside the sound that runs ([`super::ring`]) and never gets in there, so nobody
//! can read a call back from the relay. It is gone with the answer, ten seconds after its first message at the latest, and
//! at every end of the call, of the connection, of the checks or of the right.

use std::collections::VecDeque;
use std::sync::Arc;
use std::time::Duration;

use madad_sound::frame::{self, Message};
use madad_sound::{Format, Side};
use serde::Deserialize;
use tokio::time::Instant;

use super::again::{AROUND_MS, Cut, Known, Open};
use super::call::PIECE_HEAD;
use super::limits::{Full, Meter};
use super::lines::Line;
use super::ring::{CallSound, Cutter, NotKept};

/// Each message of it holds this much.
const FRAME_MS: u64 = 100;
/// The most that one job may announce: 20 seconds.
pub(super) const MAX_FRAMES: u64 = 200;
/// How far behind the line and its margin the last message may end: it is a full one, and the last packet of an Opus run
/// needs one more behind it.
const ROUNDED_MS: u64 = FRAME_MS + 20;
/// The first message has to be here this long after the job.
const FIRST_WAIT: Duration = Duration::from_secs(5);
/// And this long after it everything is gone, with an answer or without.
const LAST: Duration = Duration::from_secs(10);
/// Facts of one line that are listened to on the same sound.
const MAX_JOBS: usize = 8;
/// Announced sound of jobs that were not taken, which is still on its way.
const MAX_UNWANTED: usize = 8;

/// The sound that follows a job.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
pub struct Announced {
    /// Where it starts on the recording clock.
    pub start_ms: u64,
    /// How many messages of 100 ms.
    pub frames: u64,
}

impl Announced {
    fn end_ms(self) -> u64 {
        self.start_ms
            .saturating_add(self.frames.saturating_mul(FRAME_MS))
    }
}

/// An older line as its job describes it: the relay has forgotten it.
#[derive(Clone, PartialEq, Eq)]
pub(super) struct OldLine {
    pub line: Line,
    /// Whose model wrote its words live.
    pub ear1: Option<String>,
    pub sound: Announced,
}

impl OldLine {
    /// Why this sound is not taken: it is not this line with at most its margin on both sides.
    pub(super) fn is_wrong(&self) -> Option<&'static str> {
        let (line, sound) = (&self.line, self.sound);
        if sound.frames > MAX_FRAMES {
            return Some("too_long");
        }
        let starts = line.start_ms.saturating_sub(AROUND_MS)..=line.start_ms;
        let ends = line.end_ms..=line.end_ms.saturating_add(AROUND_MS + ROUNDED_MS);
        let is_it = starts.contains(&sound.start_ms) && ends.contains(&sound.end_ms());
        (!is_it || sound.frames == 0).then_some("gap")
    }
}

/// What a message of an older line comes to.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum Took {
    /// There is more to come.
    More,
    /// That was the last one.
    All,
    /// Nobody waits for it: it is thrown away.
    Unasked,
    /// The sound is not what was announced, so all of it goes. For the app.
    Wrong(&'static str),
}

/// The one older line that is handed over now, from its job to its last answer.
#[allow(missing_debug_implementations, reason = "sound is never printed")]
pub(super) struct Handover {
    pub(super) line: Line,
    pub(super) known: Known,
    /// The facts that wait for the sound.
    jobs: Vec<Open>,
    announced: Announced,
    /// How many messages are here.
    came: u64,
    sound: CallSound,
    /// What every listen gets, once all of it is here.
    cut: Option<Arc<Cut>>,
    /// Then everything goes.
    until: Instant,
}

impl Handover {
    pub(super) fn is_of(&self, line_id: &str) -> bool {
        self.line.id == line_id
    }

    /// How much of it came.
    pub(super) fn ms(&self) -> u64 {
        self.came * FRAME_MS
    }

    /// The sound itself, to be cut, and which line it is.
    pub(super) fn sound_and_place(&mut self) -> (&mut CallSound, Side, (u64, u64)) {
        let at = (self.line.start_ms, self.line.end_ms);
        (&mut self.sound, self.line.side, at)
    }

    /// The clip is made: the sound it was made from goes now. Gives the facts that waited.
    pub(super) fn is_cut(&mut self, cut: Arc<Cut>) -> Vec<Open> {
        self.sound.clear();
        self.cut = Some(cut);
        std::mem::take(&mut self.jobs)
    }

    /// One more fact of this line. The clip, when it is there already; `Err`: too many wait for it.
    pub(super) fn join(&mut self, open: Open) -> Result<Option<(Open, Arc<Cut>)>, Box<Open>> {
        if let Some(cut) = &self.cut {
            return Ok(Some((open, Arc::clone(cut))));
        }
        self.jobs.retain(|job| job.fact.id != open.fact.id);
        if self.jobs.len() == MAX_JOBS {
            return Err(Box::new(open));
        }
        self.jobs.push(open);
        Ok(None)
    }

    /// The sound goes, and the facts that still waited for it are given back.
    pub(super) fn ends(self) -> Vec<Open> {
        self.jobs
    }
}

/// The place of one older line, and what is known of the sound that may still come.
#[allow(missing_debug_implementations, reason = "sound is never printed")]
#[derive(Default)]
pub(super) struct OlderLines {
    now: Option<Handover>,
    /// What was announced by jobs that were not taken. It comes all the same, and must not end the one that was.
    unwanted: VecDeque<(Side, Announced)>,
}

impl OlderLines {
    pub(super) fn now(&self) -> Option<&Handover> {
        self.now.as_ref()
    }

    pub(super) fn of(&mut self, line_id: &str) -> Option<&mut Handover> {
        self.now.as_mut().filter(|now| now.is_of(line_id))
    }

    pub(super) fn is_free(&self) -> bool {
        self.now.is_none()
    }

    /// When everything of the line that is here has to be gone.
    pub(super) fn until(&self) -> Option<Instant> {
        self.now.as_ref().map(|now| now.until)
    }

    /// The door opens for this line. Nothing is set aside for sound that is not here yet.
    pub(super) fn begin(
        &mut self,
        old: OldLine,
        known: Known,
        open: Open,
        (meter, cutter): (&Arc<Meter>, Cutter),
        now: Instant,
    ) {
        self.now = Some(Handover {
            line: old.line,
            known,
            jobs: vec![open],
            announced: old.sound,
            came: 0,
            sound: CallSound::new(meter, cutter),
            cut: None,
            until: now + FIRST_WAIT,
        });
    }

    /// The job was not taken: its sound is thrown away when it comes.
    pub(super) fn is_unwanted(&mut self, side: Side, sound: Announced) {
        if self.unwanted.len() == MAX_UNWANTED {
            self.unwanted.pop_front();
        }
        self.unwanted.push_back((side, sound));
    }

    /// One message. `has_room`: whether so many bytes more leave enough for the sound that runs.
    pub(super) fn take(
        &mut self,
        bytes: &[u8],
        has_room: impl Fn(usize) -> bool,
        now: Instant,
    ) -> Took {
        let Some(older) = &mut self.now else {
            return Took::Unasked;
        };
        let message = frame::read_piece(bytes)
            .ok()
            .filter(|message| message.format() == Format::Opus);
        let Some(message) = message else {
            return Took::Wrong("gap");
        };
        let next_ms = older.announced.start_ms.saturating_add(older.ms());
        let is_next = older.came < older.announced.frames
            && message.side() == older.line.side
            && message.start_ms() == next_ms
            && message.end_ms() == next_ms.saturating_add(FRAME_MS);
        if !is_next {
            let is_known = |(side, sound): &(Side, Announced)| is_in(&message, *side, *sound);
            return match self.unwanted.iter().any(is_known) {
                true => Took::Unasked,
                false => Took::Wrong("gap"),
            };
        }
        if older.came == 0 {
            older.until = now + LAST;
        }
        if !has_room(bytes.len()) {
            return Took::Wrong("busy");
        }
        match older.sound.push(message, bytes.len() - PIECE_HEAD, now) {
            Ok(()) => older.came += 1,
            Err(NotKept::Place) => return Took::Wrong("gap"),
            Err(NotKept::Full(Full::Call | Full::Relay)) => return Took::Wrong("busy"),
        }
        if older.came == older.announced.frames {
            Took::All
        } else {
            Took::More
        }
    }

    /// For the time of a cut, which needs the whole call. It comes back with [`OlderLines::goes_on`].
    pub(super) fn lend(&mut self) -> Option<Handover> {
        self.now.take()
    }

    pub(super) fn goes_on(&mut self, older: Handover) {
        self.now = Some(older);
    }

    /// The connection is a new one: nothing that an older one announced comes any more.
    pub(super) fn no_more_comes(&mut self) {
        self.unwanted.clear();
    }

    /// The app closed the doubt of this fact while its sound was on its way.
    pub(super) fn stop(&mut self, fact_id: &str, round: u32) {
        if let Some(older) = &mut self.now {
            older
                .jobs
                .retain(|job| job.fact.id != fact_id || job.round > round);
        }
    }

    /// Whether the line that is here waits for nothing any more, once none of its facts is listened to.
    pub(super) fn waits_for_nothing(&self) -> bool {
        self.now.as_ref().is_some_and(|now| now.jobs.is_empty())
    }

    /// Its sound is still on its way.
    pub(super) fn is_coming(&self) -> bool {
        self.now.as_ref().is_some_and(|now| now.cut.is_none())
    }
}

fn is_in(message: &Message, side: Side, sound: Announced) -> bool {
    message.side() == side
        && sound.start_ms <= message.start_ms()
        && message.end_ms() <= sound.end_ms()
}
