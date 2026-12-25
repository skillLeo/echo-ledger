//! Recording clock: the time the computer was awake since the start minus the time spent paused. Paused audio is
//! neither captured nor streamed, and the recorder takes a sleep out of the file, so the file, the pill timer and
//! caption times all follow this clock (A3.3, A5.3).

use std::time::Duration;

use super::sleep::{Awake, Reading};

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct RecordingClock {
    pub started: Awake,
    pub paused_total: Duration,
    pub paused_at: Option<Reading>,
}

impl RecordingClock {
    pub fn new(started: Reading) -> Self {
        Self { started: started.awake(), paused_total: Duration::ZERO, paused_at: None }
    }

    /// Stops the clock at `now`; pausing while paused changes nothing.
    pub fn pause(&mut self, now: Reading) {
        if self.paused_at.is_none() {
            self.paused_at = Some(now);
        }
    }

    /// Runs the clock again from `now`; resuming while running changes nothing.
    pub fn resume(&mut self, now: Reading) {
        if let Some(at) = self.paused_at.take() {
            self.paused_total += now.awake().since(at.awake());
        }
    }

    pub fn is_paused(&self) -> bool {
        self.paused_at.is_some()
    }

    /// Recorded time at `now`, paused spans and sleep excluded (frozen while paused).
    pub fn elapsed_ms(&self, now: Reading) -> u64 {
        let end = self.paused_at.unwrap_or(now).awake();
        end.since(self.started).saturating_sub(self.paused_total).as_millis() as u64
    }

    /// How long the pause it is in has lasted at `now`, 0 while it runs. A sleep in the pause counts: the notes keep its
    /// wall length, which the console shows and by which the server knows the time of day of what was said after it.
    pub fn paused_ms(&self, now: Reading) -> u64 {
        self.paused_at.map_or(0, |at| now.since(at).as_millis() as u64)
    }
}
