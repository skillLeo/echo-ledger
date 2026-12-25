//! How each line sounded (`sound` in docs/MADAD_CONTRACT.md 4.1). An app hands over the sound of a call on its way to the
//! speech engine, and a line that ends looks up its own piece. Only numbers are kept, of the last minutes, and they are
//! gone with the last stream of the recording.
//!
//! Sound comes on another thread than words, and it must not wait for them. So this has a lock of its own, held only
//! while one piece is measured or one line is looked up.

use std::sync::{Arc, Mutex, MutexGuard};

use madad_record::record::Sound;
use madad_sound::{Heard, Measured};

use crate::turns::Channel;

/// Both sides of one recording.
pub struct LineSounds {
    recording: Arc<str>,
    sides: [Mutex<Measured>; 2],
}

impl LineSounds {
    pub fn new(recording: &str) -> Self {
        Self { recording: recording.into(), sides: Default::default() }
    }

    pub fn recording(&self) -> &str {
        &self.recording
    }

    fn side(&self, channel: Channel) -> MutexGuard<'_, Measured> {
        self.sides[channel.index()].lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The next sound of `channel`: 16 kHz, the first of `samples` stands `at` samples into the recording.
    pub fn push(&self, channel: Channel, at: u64, samples: impl IntoIterator<Item = i16>) {
        self.side(channel).push(at, samples);
    }

    /// How `channel` sounded from `from_ms` to `to_ms` of the recording. `None`: nobody knows. A piece that is missing says
    /// more than the loudness of the rest.
    pub fn of(&self, channel: Channel, from_ms: u64, to_ms: u64) -> Option<Sound> {
        let side = self.side(channel);
        if side.has_gap(from_ms, to_ms) {
            return Some(Sound::Gaps);
        }
        Some(match side.heard(from_ms, to_ms)? {
            Heard::Normal => Sound::Normal,
            Heard::TooQuiet => Sound::Quiet,
            Heard::Clipped => Sound::Clipped,
        })
    }
}
