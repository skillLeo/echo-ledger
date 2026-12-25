//! The captions of a call and the finished turns it keeps for a while: enough to find a sentence that both channels heard
//! ([`crate::echo`]).

use std::collections::VecDeque;

use crate::echo::PartialGate;
use crate::protocol::SttEvent;

/// Whose sound a stream gets. One track with everybody on it is [`Channel::Mic`].
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Channel {
    /// Our user's microphone.
    Mic,
    /// The other people, as the computer or the phone plays them.
    System,
}

impl Channel {
    pub fn index(self) -> usize {
        match self {
            Channel::Mic => 0,
            Channel::System => 1,
        }
    }
}

/// What a stream says as people read it, its times on the recording's clock.
#[derive(Clone, Debug, PartialEq)]
pub enum Caption {
    Partial { text: String },
    Final { text: String, start_ms: u64, end_ms: u64 },
}

impl Caption {
    /// The caption in what a stream says that began `base_ms` into the recording and has run for `arrived_ms` (none: it is
    /// no caption).
    pub fn of(event: &SttEvent, base_ms: u64, arrived_ms: u64) -> Option<Self> {
        match event {
            SttEvent::Partial { text } => Some(Self::Partial { text: text.clone() }),
            SttEvent::Final { text, start_ms, end_ms } => {
                let (start_ms, end_ms) = turn_times(base_ms, *start_ms, *end_ms, arrived_ms);
                Some(Self::Final { text: text.clone(), start_ms, end_ms })
            }
            _ => None,
        }
    }
}

/// One finished turn.
#[derive(Clone, Debug, PartialEq)]
pub struct FinalTurn {
    /// When it came, in ms on the clock the levels have too ([`crate::levels`]).
    pub wall_ms: u64,
    pub channel: Channel,
    pub text: String,
    /// Milliseconds from the start of the recording (session-relative).
    pub start_ms: u64,
    pub end_ms: u64,
}

/// Recording-timeline times (ms) of a final turn. Provider times count from the stream start, which sits
/// `base_offset` ms into the recording. A turn without provider timing is placed where it arrived (`arrived_ms`
/// after the stream start), so turns from both channels keep their order.
pub fn turn_times(base_offset: u64, start_ms: Option<u64>, end_ms: Option<u64>, arrived_ms: u64) -> (u64, u64) {
    match start_ms {
        Some(start) => (base_offset + start, base_offset + end_ms.unwrap_or(start)),
        None => (base_offset + arrived_ms, base_offset + arrived_ms),
    }
}

/// What became of a turn of a recording ([`Turns::push_heard`]).
#[derive(Clone, Debug, PartialEq)]
pub enum Heard {
    /// Kept: a turn of its own.
    Kept,
    /// Not kept: the echo of `of`, a turn of the other channel where the sentence was said.
    Echo { of: FinalTurn },
    /// Kept, and `echo`, the other channel's turn of the same sentence kept before it, went: that was the echo.
    Replaced { echo: FinalTurn },
}

/// The newest finished turns, each with the recording it was heard in.
#[derive(Default)]
pub struct Turns {
    turns: VecDeque<(String, FinalTurn)>,
    /// Start time given to the last turn that arrived without provider timing.
    last_untimed_start: Option<u64>,
    /// The in-progress lines shown, with the microphone's echoes held back.
    pub gate: PartialGate,
}

impl Turns {
    /// How far back an echo is looked for, in ms. No turn stays longer.
    const KEPT: u64 = 30_000;

    /// At `now`: what is too old to be compared goes.
    pub fn forget(&mut self, now: u64) {
        while self.turns.front().is_some_and(|(_, turn)| turn.wall_ms + Self::KEPT < now) {
            self.turns.pop_front();
        }
    }

    /// A turn heard in the recording `recording`.
    pub fn push_for(&mut self, recording: &str, mut turn: FinalTurn) {
        // A turn without provider timing has no length (ElevenLabs commits carry no word times). Such turns get
        // strictly increasing start times in arrival order, so both channels keep the order of
        // the conversation.
        if turn.end_ms <= turn.start_ms {
            if let Some(last) = self.last_untimed_start
                && turn.start_ms <= last
            {
                turn.start_ms = last + 1;
                turn.end_ms = turn.start_ms;
            }
            self.last_untimed_start = Some(turn.start_ms);
        }
        self.turns.push_back((recording.to_string(), turn));
    }

    /// A turn heard in the recording `recording`, where one sentence heard on both channels is kept once ([`crate::echo`]):
    /// when the other channel kept a line of this recording heard at the same moment, each channel's level over both
    /// lines (`levels`, index [`Channel::index`]) points to one side, and that side's line covers the other's, only that
    /// side's stays. Anything else is kept.
    pub fn push_heard(&mut self, recording: &str, turn: FinalTurn, levels: impl Fn(&FinalTurn) -> [Option<f32>; 2]) -> Heard {
        let horizon = turn.wall_ms.saturating_sub(Self::KEPT);
        let found = self
            .turns
            .iter()
            .enumerate()
            .rev()
            .take_while(|(_, (_, t))| t.wall_ms >= horizon)
            .filter(|(_, (r, t))| r == recording && t.channel != turn.channel)
            .filter_map(|(at, (_, t))| crate::echo::echo_of(&turn, t, &levels).map(|(dropped, cover)| (at, dropped.channel == turn.channel, cover)))
            .max_by(|a, b| a.2.total_cmp(&b.2));
        match found {
            None => {
                self.push_for(recording, turn);
                Heard::Kept
            }
            Some((at, true, _)) => Heard::Echo { of: self.turns[at].1.clone() },
            Some((at, false, _)) => {
                let (_, echo) = self.turns.remove(at).expect("found above");
                self.push_for(recording, turn);
                Heard::Replaced { echo }
            }
        }
    }
}
