//! The other side has stopped speaking for a moment: a second engine starts then, and the line, which the live engine
//! finishes up to a second later, finds its answers there.
//!
//! Only for the other side: a clip that is thrown away is paid too, and of our user's lines only those with a fact or an unsure word are
//! heard again, unless the ticket has the right `ear2_me`. A person who goes on is heard once more, as a whole. What was heard of them
//! until then counts only when nobody hears the whole line after all, and only for the numbers in it ([`super::compare::of_the_part`]).

use std::panic::{AssertUnwindSafe, catch_unwind};
use std::time::Duration;

use madad_sound::{Loudness, Message, Side};
use tokio::time::Instant;

use super::call::MAX_CLIP_MS;
use super::ears::{Speech, Started};
use super::lines::{Line, SecondEar};
use super::pause::{Pauses, Turn, is_the_line};

/// Without a finished line after this long, there is none for this pause.
const LINE_WAIT: Duration = Duration::from_secs(6);

/// The pauses of the other side in one call, and the clip that is being heard since the last one.
#[derive(Default)]
#[allow(
    missing_debug_implementations,
    reason = "it holds sound, which is never printed"
)]
pub(super) struct Pausing {
    loudness: Loudness,
    pauses: Pauses,
    /// Where the last line of this side ends, and how it was spoken: the next one is probably the same.
    last: Option<(u64, Speech)>,
    ear1: Option<String>,
    running: Option<Running>,
    /// The person went on after this one.
    part: Option<Running>,
}

/// The beginning of a line, as it was heard while the person was still speaking.
pub struct Part {
    /// Where its last voice ends.
    pub(super) until_ms: u64,
    pub(super) started: Started,
}

struct Running {
    /// First and last voice.
    voice: (u64, u64),
    speech: Speech,
    started: Started,
    until: Instant,
}

impl Pausing {
    /// The next piece of the call's sound. When the other side has just stopped speaking: their first and last voice.
    pub(super) fn hear(&mut self, piece: &Message) -> Option<(u64, u64)> {
        if piece.side() != Side::Them {
            return None;
        }
        // Also before the first line is over, when nobody knows the language yet and nobody is asked: how loud the room is
        // shows in the sound before a voice, and who goes on at once has begun before that line came.
        let loudness = &mut self.loudness;
        // As for a clip: whatever a packet does to the decoder, the call goes on.
        let levels = catch_unwind(AssertUnwindSafe(|| loudness.of(piece)));
        let Ok(Ok(levels)) = levels else {
            self.forget();
            return None;
        };
        match self.pauses.hear(piece.start_ms(), &levels)? {
            Turn::Paused { from_ms, to_ms } => Some((from_ms, to_ms)),
            Turn::GoesOn => {
                self.goes_on();
                None
            }
        }
    }

    /// The newest one is the longest.
    fn goes_on(&mut self) {
        if let Some(running) = self.running.take() {
            running.started.asks_nobody_more();
            self.part = Some(running);
        }
    }

    /// How the person who paused speaks, by their last line.
    pub(super) fn speech(&self) -> Option<&Speech> {
        self.last.as_ref().map(|(_, speech)| speech)
    }

    pub(super) fn started(
        &mut self,
        voice: (u64, u64),
        speech: Speech,
        started: Started,
        now: Instant,
    ) {
        self.running = Some(Running {
            voice,
            speech,
            started,
            until: now + LINE_WAIT,
        });
    }

    /// The app has a finished line, or says it again with a change.
    pub(super) fn line(&mut self, line: &Line) {
        if line.side != Side::Them || self.last.as_ref().is_some_and(|last| line.end_ms <= last.0) {
            return;
        }
        self.pauses.line_ended(line.end_ms);
        self.last = Some((line.end_ms, self.speech_of(line)));
    }

    fn speech_of(&self, line: &Line) -> Speech {
        Speech::of(line.lang.as_deref(), &line.heard, self.ear1.as_deref())
    }

    /// What was started for this line, when that is the whole of it and nothing else. Any other is thrown away: the live
    /// engine is further than that pause.
    pub(super) fn take(&mut self, asked: &SecondEar) -> Option<Started> {
        let line = &asked.line;
        if line.side != Side::Them {
            return None;
        }
        self.ear1.clone_from(&asked.ear1);
        let speech = self.speech_of(line);
        if let Some((_, last)) = self.last.as_mut().filter(|last| last.0 == line.end_ms) {
            // Only a job says which engine writes the words live.
            last.clone_from(&speech);
        }
        let running = self.running.take()?;
        let fits = is_the_line(running.voice, (line.start_ms, line.end_ms))
            && running.speech.is_good_for(&speech);
        if fits {
            return Some(running.started);
        }
        self.running = Some(running);
        // Else it is for the next line, which is still to come.
        if self.running.as_ref().is_some_and(|running| running.voice.0 < line.end_ms) {
            self.goes_on();
        }
        None
    }

    /// What was heard of the beginning of this line, when it is not heard as a whole ([`Pausing::take`]).
    pub(super) fn part_of(&mut self, line: &Line) -> Option<Part> {
        let begins = |part: &mut Running| {
            let (from_ms, until_ms) = part.voice;
            line.side == Side::Them && is_the_line((from_ms, line.end_ms), (line.start_ms, line.end_ms)) && until_ms < line.end_ms
        };
        let part = self.part.take_if(begins)?;
        part.speech.is_good_for(&self.speech_of(line)).then_some(Part { until_ms: part.voice.1, started: part.started })
    }

    /// Once a second.
    pub(super) fn age(&mut self, now: Instant) {
        self.running.take_if(|running| running.until <= now);
        // Its line may still go on for as long as a line can be.
        self.part.take_if(|part| part.until + Duration::from_millis(MAX_CLIP_MS) <= now);
    }

    /// All sound goes now, and what was heard of it.
    pub(super) fn forget(&mut self) {
        self.running = None;
        self.part = None;
        self.loudness = Loudness::new();
        self.pauses = Pauses::default();
    }
}
