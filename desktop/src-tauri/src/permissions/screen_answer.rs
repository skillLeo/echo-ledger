//! Screen Recording's answer for the whole app, asked of macOS at most once every few seconds. Each ask is a round trip
//! to the system's privacy service (about 3 ms of its time, 11 ms of the caller's, and a line in its log), and many
//! parts want the answer: the screen moments' sampler twice a second, the share safety net at each look, a recording's
//! check every 3 s, the pages. The answer is asked again sooner, [`SOONEST`] after the last ask at the soonest, when
//! EchoLedger comes to the front (System Settings may have changed it), when a read that needs it failed, and after the
//! system's prompt.

use std::time::{Duration, Instant};

use super::Access;

/// How long an answer that allows the screen is kept: one ask (CoreGraphics).
pub const KEEP: Duration = Duration::from_secs(5);
/// How long an answer that does not is kept: two asks (CoreGraphics, then the privacy service, which tells "told no"
/// from "not asked yet" and "allowed, open EchoLedger again").
pub const KEEP_WITHOUT: Duration = Duration::from_secs(10);
/// A sooner ask comes this long after the last one at the soonest, however often it is wanted.
pub const SOONEST: Duration = Duration::from_secs(1);

/// What the system says of Screen Recording.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Answer {
    /// CoreGraphics: EchoLedger can capture the screen now.
    pub allowed: bool,
    /// The privacy service's answer, asked only when CoreGraphics says no; `Allowed` otherwise.
    pub privacy: Access,
}

/// The last answer and when it was asked (pure apart from the asks it is handed).
#[derive(Debug, Default)]
pub struct Kept {
    answer: Option<(Answer, Instant)>,
    sooner: bool,
}

impl Kept {
    pub const fn new() -> Self {
        Self { answer: None, sooner: false }
    }

    /// The answer, asked again when it is old or a sooner ask was wanted. `allowed` is CoreGraphics' preflight;
    /// `privacy` the privacy service's, asked only when the first says no.
    pub fn get(&mut self, now: Instant, allowed: impl FnOnce() -> bool, privacy: impl FnOnce() -> Access) -> Answer {
        if let Some((answer, at)) = self.answer {
            let age = now.saturating_duration_since(at);
            let keep = if answer.allowed { KEEP } else { KEEP_WITHOUT };
            if age < keep && !(self.sooner && age >= SOONEST) {
                return answer;
            }
        }
        let allowed = allowed();
        let answer = Answer { allowed, privacy: if allowed { Access::Allowed } else { privacy() } };
        self.answer = Some((answer, now));
        self.sooner = false;
        answer
    }

    /// The next [`Kept::get`] asks again ([`SOONEST`] after the last ask at the soonest).
    pub fn ask_sooner(&mut self) {
        self.sooner = true;
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::cell::Cell;

    /// Every caller of a recorded meeting with screen moments over one minute, in steps of 10 ms: the sampler twice a
    /// second (its gate, then its window search), the share safety net at each look in a meeting (140 ms), the
    /// recording's check every 3 s, the pages every 2 s. Returns the asks the system got.
    fn a_minute(allowed: bool, sooner_at: &[u64]) -> u32 {
        let mut kept = Kept::new();
        let asks = Cell::new(0);
        let t0 = Instant::now();
        for ms in (0..60_000_u64).step_by(10) {
            let now = t0 + Duration::from_millis(ms);
            if sooner_at.contains(&ms) {
                kept.ask_sooner();
            }
            let calls = 2 * u32::from(ms % 1000 == 0) + u32::from(ms % 140 == 0) + u32::from(ms % 3000 == 0) + u32::from(ms % 2000 == 0);
            for _ in 0..calls {
                let answer = kept.get(
                    now,
                    || {
                        asks.set(asks.get() + 1);
                        allowed
                    },
                    || {
                        asks.set(asks.get() + 1);
                        Access::Denied
                    },
                );
                assert_eq!(answer.allowed, allowed);
            }
        }
        asks.get()
    }

    #[test]
    fn a_minute_of_a_recorded_meeting_asks_the_system_at_most_12_times() {
        let allowed = a_minute(true, &[]);
        eprintln!("Screen Recording asks a minute, allowed: {allowed}");
        assert!(allowed <= 12, "{allowed} asks a minute");
        let without = a_minute(false, &[]);
        eprintln!("Screen Recording asks a minute, not allowed: {without}");
        assert!(without <= 12, "two asks each time, kept twice as long: {without}");
    }

    #[test]
    fn coming_to_the_front_asks_again_at_once_but_never_more_than_once_a_second() {
        let mut kept = Kept::new();
        let asks = Cell::new(0);
        let ask = || {
            asks.set(asks.get() + 1);
            true
        };
        let t0 = Instant::now();
        kept.get(t0, ask, || Access::Unknown);
        kept.get(t0 + Duration::from_secs(3), ask, || Access::Unknown);
        assert_eq!(asks.get(), 1, "kept 5 s");
        kept.ask_sooner();
        kept.get(t0 + Duration::from_secs(3), ask, || Access::Unknown);
        assert_eq!(asks.get(), 2, "back from System Settings: asked at once");
        kept.get(t0 + Duration::from_millis(3500), ask, || Access::Unknown);
        assert_eq!(asks.get(), 2, "and kept again");
        // Focus going back and forth between EchoLedger's windows: once a second at most.
        let busy = a_minute(true, &(0..60_000).step_by(50).collect::<Vec<_>>());
        assert!(busy <= 60, "{busy}");
    }

    #[test]
    fn the_privacy_service_is_asked_only_when_coregraphics_says_no() {
        let mut kept = Kept::new();
        let t0 = Instant::now();
        let asked = Cell::new(false);
        let yes = kept.get(t0, || true, || {
            asked.set(true);
            Access::Denied
        });
        assert_eq!(yes, Answer { allowed: true, privacy: Access::Allowed });
        assert!(!asked.get());
        let mut kept = Kept::new();
        assert_eq!(kept.get(t0, || false, || Access::Reopen), Answer { allowed: false, privacy: Access::Reopen });
    }
}
