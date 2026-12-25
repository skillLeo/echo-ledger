//! The shared first ear (`madad_ear`) counts milliseconds on a clock its app gives it. This is the computer's.

use std::sync::OnceLock;
use std::time::{Duration, Instant};

/// It begins with the first moment it is asked about; an earlier one counts as that one.
#[derive(Debug, Default)]
pub struct EarClock(OnceLock<Instant>);

impl EarClock {
    pub fn ms(&self, at: Instant) -> u64 {
        at.saturating_duration_since(*self.0.get_or_init(|| at)).as_millis() as u64
    }

    /// The moment that is `ms` on it.
    pub fn at(&self, ms: u64) -> Instant {
        *self.0.get_or_init(Instant::now) + Duration::from_millis(ms)
    }
}
