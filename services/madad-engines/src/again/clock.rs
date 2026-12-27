//! The clock of the loop. A trait, so that a test runs through six seconds without waiting for them.

use std::fmt;
use std::time::Duration;

use tokio::time::Instant;

use crate::engine::Pending;

pub trait Clock: Send + Sync + fmt::Debug {
    /// Milliseconds since any fixed moment. Never goes back.
    fn now_ms(&self) -> i64;

    /// Ready as soon as [`Clock::now_ms`] is at least `at_ms`.
    fn sleep_until(&self, at_ms: i64) -> Pending<'_, ()>;
}

/// The machine's own steady clock, the one the sleeps are on.
#[derive(Debug, Clone, Copy)]
pub struct Steady(Instant);

impl Steady {
    pub fn new() -> Self {
        Steady(Instant::now())
    }
}

impl Default for Steady {
    fn default() -> Self {
        Steady::new()
    }
}

impl Clock for Steady {
    fn now_ms(&self) -> i64 {
        i64::try_from(self.0.elapsed().as_millis()).unwrap_or(i64::MAX)
    }

    fn sleep_until(&self, at_ms: i64) -> Pending<'_, ()> {
        let at = self.0 + Duration::from_millis(u64::try_from(at_ms).unwrap_or(0));
        Box::pin(tokio::time::sleep_until(at))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    async fn it_wakes_at_the_moment_and_not_before() {
        let clock = Steady::new();
        let from = clock.now_ms();
        clock.sleep_until(from + 20).await;
        assert!(clock.now_ms() >= from + 20);
        clock.sleep_until(-5).await; // long ago: at once
    }
}
