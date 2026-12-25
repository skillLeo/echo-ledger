//! How many calls a company takes from one account, and how many of them the clips may use. The transcripts of our
//! customers may run in the same account, and they come first: the clips stay under half of every limit the company
//! names, and stop at once when it says that it is busy.

use std::collections::VecDeque;
use std::sync::{Arc, Mutex, PoisonError};
use std::time::{Duration, Instant};

use serde::Serialize;
use tokio::sync::{OwnedSemaphorePermit, Semaphore};

use crate::error::EngineError;
use crate::http::LONGEST_WAIT;

/// The company's own limits for one account, as its pages say. `None` where they say nothing.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
pub struct Quota {
    /// Calls that are open at the same time.
    pub at_once: Option<u32>,
    pub a_minute: Option<u32>,
    pub a_day: Option<u32>,
}

impl Quota {
    pub const UNKNOWN: Quota = Quota { at_once: None, a_minute: None, a_day: None };
}

/// Open calls of one engine when the company names no limit. Each one holds its sound, for up to
/// [`crate::engine::Driver::linger`] after its time limit when the company hangs.
const USUAL_AT_ONCE: u32 = 16;
const MINUTE: Duration = Duration::from_secs(60);
const DAY: Duration = Duration::from_secs(24 * 60 * 60);
/// How long the clips stay away after a 429 that names no wait.
const GIVE_WAY: Duration = Duration::from_secs(30);

/// Under half of a company's limit, split over the relays that share the account. At least one question, or the engine
/// could never be asked.
fn share(limit: u32, relays: u32, calls: u32) -> u32 {
    (limit.saturating_sub(1) / 2 / relays.max(1)).max(calls)
}

/// Lets a question pass, or says that the engine is busy. One for each engine; its clones are the same gate.
#[derive(Clone)]
pub(crate) struct Gate {
    /// Calls one question makes: a judge is asked twice.
    calls: u32,
    places: Arc<Semaphore>,
    /// So many calls in so long a time.
    rates: [(Duration, Option<u32>); 2],
    times: Arc<Mutex<Times>>,
}

#[derive(Default)]
struct Times {
    /// When the calls of the last day began.
    began: VecDeque<Instant>,
    shut_until: Option<Instant>,
}

/// A question's place among the open ones. It is free again when this is dropped.
pub(crate) struct Pass(#[allow(dead_code)] OwnedSemaphorePermit);

impl Gate {
    pub(crate) fn new(quota: &Quota, relays: Option<u32>, calls: u32) -> Self {
        let share = |limit: u32| share(limit, relays.unwrap_or(1), calls);
        Gate {
            calls,
            places: Arc::new(Semaphore::new(quota.at_once.map_or(USUAL_AT_ONCE, share) as usize)),
            rates: [(MINUTE, quota.a_minute.map(share)), (DAY, quota.a_day.map(share))],
            times: Arc::default(),
        }
    }

    pub(crate) fn enter(&self) -> Result<Pass, EngineError> {
        self.enter_at(Instant::now())
    }

    fn enter_at(&self, now: Instant) -> Result<Pass, EngineError> {
        let busy = |wait: Duration| EngineError::RateLimited { retry_after: Some(wait.min(LONGEST_WAIT)) };
        let mut times = self.times.lock().unwrap_or_else(PoisonError::into_inner);
        if let Some(wait) = times.shut_until.and_then(|until| until.checked_duration_since(now)).filter(|wait| !wait.is_zero()) {
            return Err(busy(wait));
        }
        while times.began.front().is_some_and(|began| now.duration_since(*began) >= DAY) {
            times.began.pop_front();
        }
        for (time, most) in self.rates {
            let Some(most) = most else { continue };
            let old = times.began.partition_point(|began| now.duration_since(*began) >= time);
            let inside = times.began.len() - old;
            if inside + self.calls as usize > most as usize {
                let first = times.began.get(old).map_or(Duration::ZERO, |began| now.duration_since(*began));
                return Err(busy(time.saturating_sub(first)));
            }
        }
        let place = Arc::clone(&self.places).try_acquire_many_owned(self.calls);
        let place = place.map_err(|_| EngineError::RateLimited { retry_after: None })?;
        if self.rates.iter().any(|(_, most)| most.is_some()) {
            times.began.extend((0..self.calls).map(|_| now));
        }
        Ok(Pass(place))
    }

    /// The same for a program that has time: it waits for its turn.
    pub(crate) async fn wait(&self) -> Pass {
        loop {
            match self.enter() {
                Ok(pass) => return pass,
                Err(EngineError::RateLimited { retry_after: Some(wait) }) => tokio::time::sleep(wait).await,
                Err(_) => tokio::time::sleep(Duration::from_millis(20)).await,
            }
        }
    }

    /// Nothing passes for this long.
    pub(crate) fn give_way(&self, wait: Duration) {
        let until = Instant::now() + wait.min(LONGEST_WAIT);
        let mut times = self.times.lock().unwrap_or_else(PoisonError::into_inner);
        times.shut_until = times.shut_until.max(Some(until));
    }

    /// Gives way when this answer says that the company is busy.
    pub(crate) fn watch<T>(&self, answer: &Result<T, EngineError>) {
        if let Err(EngineError::RateLimited { retry_after }) = answer {
            self.give_way(retry_after.unwrap_or(GIVE_WAY));
        }
    }
}

#[cfg(test)]
#[allow(clippy::unwrap_used)]
mod tests {
    use super::*;

    fn busy(wait: u64) -> Option<EngineError> {
        Some(EngineError::RateLimited { retry_after: Some(Duration::from_secs(wait)) })
    }

    #[test]
    fn the_clips_stay_under_half_of_a_limit_and_the_relays_share_that() {
        assert_eq!([100, 10, 8, 5, 3].map(|limit| share(limit, 1, 1)), [49, 4, 3, 2, 1]);
        assert_eq!([100, 10].map(|limit| share(limit, 4, 1)), [12, 1]);
        assert_eq!((share(1, 1, 1), share(1, 3, 2)), (1, 2), "one question at least");
    }

    #[test]
    fn so_many_calls_a_minute_and_a_day_and_no_more() {
        let gate = Gate::new(&Quota { at_once: Some(100), a_minute: Some(10), a_day: Some(20) }, None, 1); // 4 and 9
        let start = Instant::now();
        let at = |seconds: u64| gate.enter_at(start + Duration::from_secs(seconds)).err();
        for second in [0, 10, 20, 30] {
            assert_eq!(at(second), None);
        }
        assert_eq!(at(40), busy(20), "until the first one is a minute old");
        assert_eq!(at(60), None);
        assert_eq!(at(61), busy(9));
        for second in [120, 121, 122, 123] {
            assert_eq!(at(second), None, "the ninth is the last of the day");
        }
        assert_eq!(at(1_000), busy(300), "hours, but nobody is told to wait more than five minutes");
        assert_eq!(at(24 * 60 * 60), None);
        assert_eq!(at(24 * 60 * 60 + 1), busy(9));
    }

    #[test]
    fn a_judge_counts_twice() {
        let gate = Gate::new(&Quota { at_once: Some(9), a_minute: Some(11), a_day: None }, None, 2); // 4 and 5
        let now = Instant::now();
        let (one, two) = (gate.enter_at(now).unwrap(), gate.enter_at(now).unwrap());
        assert!(gate.enter_at(now).is_err());
        drop((one, two));
        assert_eq!(gate.enter_at(now).err(), busy(60), "four of the five calls of this minute are used");
    }

    #[test]
    fn when_the_company_is_busy_the_clips_stay_away() {
        let gate = Gate::new(&Quota::UNKNOWN, None, 1);
        gate.watch(&Ok(()));
        gate.watch::<()>(&Err(EngineError::Refused(500)));
        assert!(gate.enter().is_ok());
        gate.watch::<()>(&Err(EngineError::RateLimited { retry_after: Some(Duration::from_secs(7)) }));
        gate.give_way(Duration::from_secs(1)); // shorter: the longer one counts
        let after = |seconds: u64| gate.enter_at(Instant::now() + Duration::from_secs(seconds)).err();
        assert!(matches!(after(0), Some(EngineError::RateLimited { retry_after: Some(wait) }) if wait > Duration::from_secs(5)));
        assert_eq!(after(8), None);
        gate.watch::<()>(&Err(EngineError::RateLimited { retry_after: None }));
        assert!(after(20).is_some() && after(31).is_none());
        gate.give_way(Duration::MAX);
        assert!(after(299).is_some() && after(301).is_none(), "never for more than five minutes");
    }
}
