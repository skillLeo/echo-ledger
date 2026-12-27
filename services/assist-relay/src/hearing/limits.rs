//! What one call may send and hold, and what all of them may hold together.

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use serde::Deserialize;
use serde_json::value::RawValue;
use tokio::time::Instant;

/// Allows `rate` bytes a second, and `burst` at once.
#[derive(Debug)]
pub(super) struct Bucket {
    left: f64,
    rate: f64,
    burst: f64,
    at: Instant,
}

impl Bucket {
    pub(super) fn new(rate: u32, burst: u32, now: Instant) -> Self {
        Bucket {
            left: f64::from(burst),
            rate: f64::from(rate),
            burst: f64::from(burst),
            at: now,
        }
    }

    fn fill(&mut self, now: Instant) {
        let since = now.saturating_duration_since(self.at).as_secs_f64();
        self.left = (self.left + since * self.rate).min(self.burst);
        self.at = now;
    }

    /// Whether `bytes` fit now. When they do not, nothing is taken.
    pub(super) fn take(&mut self, bytes: usize, now: Instant) -> bool {
        self.fill(now);
        let fits = bytes as f64 <= self.left;
        if fits {
            self.left -= bytes as f64;
        }
        fits
    }

    /// Takes `bytes` that are here already, and says until when to wait before the next ones when it was too much.
    pub(super) fn owe(&mut self, bytes: usize, now: Instant) -> Option<Instant> {
        self.fill(now);
        self.left -= bytes as f64;
        (self.left < 0.0).then(|| now + Duration::from_secs_f64(-self.left / self.rate))
    }
}

/// What a clip is cut for, the least important first. When little is left of what one call may have heard again, the clips end
/// in this order, and never all at once.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum ClipFor {
    /// The other side paused, and nobody knows yet what is in their line.
    Pause,
    /// A line of ordinary words.
    Words,
    /// A price, a date, a name, a "not".
    Fact,
}

impl ClipFor {
    /// A line with these facts. One that cannot be read counts as one that matters.
    pub(super) fn of(facts: &[Box<RawValue>]) -> Self {
        #[derive(Deserialize)]
        struct Fact {
            kind: String,
        }
        let mut kinds = facts.iter().map(|fact| serde_json::from_str::<Fact>(fact.get()));
        if kinds.all(|fact| fact.is_ok_and(|fact| fact.kind == "word")) {
            ClipFor::Words
        } else {
            ClipFor::Fact
        }
    }

    /// Whether one more may be cut when a call has used `cut_ms` of `most_ms`.
    pub(super) fn goes_on(self, cut_ms: u64, most_ms: u64) -> bool {
        let kept = match self {
            ClipFor::Pause => 20,
            ClipFor::Words => 10,
            ClipFor::Fact => 0,
        };
        cut_ms < most_ms - most_ms / 100 * kept
    }
}

/// Why no more sound fits.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum Full {
    Call,
    Relay,
}

/// Counts the bytes that are held, of sound and of lines: for one call, with the count for all calls behind it. It knows
/// numbers only; the sound itself is nowhere but in its call.
#[derive(Debug)]
pub(super) struct Meter {
    held: AtomicUsize,
    max: usize,
    all: Option<Arc<Meter>>,
}

impl Meter {
    pub(super) fn for_all(max: usize) -> Arc<Self> {
        Arc::new(Meter {
            held: AtomicUsize::new(0),
            max,
            all: None,
        })
    }

    pub(super) fn for_call(max: usize, all: &Arc<Meter>) -> Arc<Self> {
        Arc::new(Meter {
            held: AtomicUsize::new(0),
            max,
            all: Some(all.clone()),
        })
    }

    pub(super) fn held(&self) -> usize {
        self.held.load(Ordering::Acquire)
    }

    /// Whether a call that lost its checks to the ceiling may have them back: with a tenth of it free, so that calls at
    /// the edge do not go on and off.
    pub(super) fn has_room(&self) -> bool {
        self.held() <= self.max - self.max / 10
    }

    fn add(&self, bytes: usize) -> bool {
        let before = self.held.fetch_add(bytes, Ordering::AcqRel);
        let fits = before.saturating_add(bytes) <= self.max;
        if !fits {
            self.held.fetch_sub(bytes, Ordering::AcqRel);
        }
        fits
    }

    fn take(&self, bytes: usize) -> Result<(), Full> {
        // Nothing more always fits, also when another call holds more than there is room for ([`Hold::is_now`]).
        if bytes == 0 {
            return Ok(());
        }
        if !self.add(bytes) {
            return Err(Full::Call);
        }
        if let Some(all) = &self.all
            && !all.add(bytes)
        {
            self.held.fetch_sub(bytes, Ordering::AcqRel);
            return Err(Full::Relay);
        }
        Ok(())
    }

    /// It is in the memory already, whether it fits or not.
    fn must_take(&self, bytes: usize) {
        self.held.fetch_add(bytes, Ordering::AcqRel);
        if let Some(all) = &self.all {
            all.held.fetch_add(bytes, Ordering::AcqRel);
        }
    }

    fn give_back(&self, bytes: usize) {
        self.held.fetch_sub(bytes, Ordering::AcqRel);
        if let Some(all) = &self.all {
            all.held.fetch_sub(bytes, Ordering::AcqRel);
        }
    }
}

/// Bytes counted for as long as this lives, beside the sound they stand for.
#[derive(Debug)]
pub(super) struct Hold {
    meter: Arc<Meter>,
    bytes: usize,
}

impl Hold {
    pub(super) fn none(meter: &Arc<Meter>) -> Self {
        Hold {
            meter: meter.clone(),
            bytes: 0,
        }
    }

    pub(super) fn of(meter: &Arc<Meter>, bytes: usize) -> Result<Self, Full> {
        let mut hold = Hold::none(meter);
        hold.grow(bytes)?;
        Ok(hold)
    }

    pub(super) fn grow(&mut self, bytes: usize) -> Result<(), Full> {
        self.meter.take(bytes)?;
        self.bytes += bytes;
        Ok(())
    }

    pub(super) fn bytes(&self) -> usize {
        self.bytes
    }

    /// From now on it is `bytes`. When so many do not fit, it stays as it was.
    pub(super) fn set(&mut self, bytes: usize) -> Result<(), Full> {
        self.grow(bytes.saturating_sub(self.bytes))?;
        self.shrink_to(bytes);
        Ok(())
    }

    /// So much is there and nothing of it can go. It counts also above the limit: then the others get no more, and the relay
    /// never holds more than it knows of.
    pub(super) fn is_now(&mut self, bytes: usize) {
        let more = bytes.saturating_sub(self.bytes);
        self.meter.must_take(more);
        self.bytes += more;
        self.shrink_to(bytes);
    }

    /// Some of it is gone: `bytes` are left.
    pub(super) fn shrink_to(&mut self, bytes: usize) {
        self.meter.give_back(self.bytes.saturating_sub(bytes));
        self.bytes = self.bytes.min(bytes);
    }
}

impl Drop for Hold {
    fn drop(&mut self) {
        self.shrink_to(0);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_bucket_gives_its_burst_at_once_and_then_its_rate() {
        let start = Instant::now();
        let after = |ms| start + Duration::from_millis(ms);
        let mut bucket = Bucket::new(100, 200, start);
        assert!(bucket.take(200, start));
        assert!(!bucket.take(1, start));
        assert!(bucket.take(50, after(500)));
        assert!(!bucket.take(51, after(1_000)), "50 came back, not 51");
        assert!(bucket.take(50, after(1_000)));
        assert!(
            !bucket.take(201, after(60_000)),
            "never more than the burst"
        );
        assert_eq!(
            bucket.owe(300, after(60_000)),
            Some(after(61_000)),
            "100 over at 100 a second"
        );
        assert_eq!(bucket.owe(0, after(61_000)), None);
    }

    #[test]
    fn little_is_left_first_for_a_pause_then_for_words_and_last_for_a_fact() {
        let goes_on = |cut_ms| {
            [ClipFor::Pause, ClipFor::Words, ClipFor::Fact].map(|what| what.goes_on(cut_ms, 100_000))
        };
        assert_eq!(goes_on(79_999), [true, true, true]);
        assert_eq!(goes_on(80_000), [false, true, true]);
        assert_eq!(goes_on(90_000), [false, false, true]);
        assert_eq!(goes_on(100_000), [false, false, false]);
        // No call of four hours comes near the first step, however fast it goes.
        let most_ms = crate::config::CallsConfig::default().clip_secs_per_call * 1_000;
        assert!(ClipFor::Pause.goes_on(4 * 3_600 * 1_500 + 90_000, most_ms));
    }

    #[test]
    fn a_line_of_ordinary_words_is_one_without_a_fact_that_matters() {
        let of = |facts: &[&str]| {
            let raw = |fact: &&str| RawValue::from_string((*fact).to_owned()).unwrap();
            ClipFor::of(&facts.iter().map(raw).collect::<Vec<_>>())
        };
        assert_eq!(of(&[]), ClipFor::Words);
        assert_eq!(of(&[r#"{"kind": "word"}"#]), ClipFor::Words);
        for kind in ["amount", "date", "name", "not", "of a later app"] {
            let fact = format!(r#"{{"kind": "{kind}"}}"#);
            assert_eq!(of(&[r#"{"kind": "word"}"#, &fact]), ClipFor::Fact, "{kind}");
        }
        assert_eq!(of(&["{}"]), ClipFor::Fact);
    }

    #[test]
    fn what_one_call_holds_counts_for_all_and_comes_back_when_it_is_dropped() {
        let all = Meter::for_all(100);
        let (one, two) = (Meter::for_call(80, &all), Meter::for_call(80, &all));
        let mut first = Hold::of(&one, 60).unwrap();
        assert_eq!(first.grow(21), Err(Full::Call));
        assert_eq!(Hold::of(&two, 41).map(|_| ()), Err(Full::Relay));
        assert_eq!(
            (one.held(), two.held(), all.held()),
            (60, 0, 60),
            "what did not fit is not counted"
        );
        let second = Hold::of(&two, 40).unwrap();
        assert!(!all.has_room());
        first.shrink_to(10);
        assert_eq!((one.held(), all.held()), (10, 50));
        assert!(all.has_room());
        first.set(30).unwrap();
        assert_eq!((one.held(), all.held()), (30, 70));
        assert_eq!(first.set(61), Err(Full::Relay));
        assert_eq!((one.held(), all.held()), (30, 70), "it stays as it was");
        first.set(5).unwrap();
        assert_eq!((one.held(), all.held()), (5, 45));
        first.is_now(70);
        assert_eq!(
            (one.held(), all.held()),
            (70, 110),
            "it is there, so it counts"
        );
        assert_eq!(Hold::of(&two, 1).map(|_| ()), Err(Full::Relay));
        let mut third = Hold::none(&two);
        third.is_now(30);
        third
            .set(20)
            .expect("less always fits, also above the limit");
        assert_eq!((two.held(), all.held()), (60, 130));
        third.set(20).expect("and so does as much as before");
        assert_eq!(third.set(21), Err(Full::Relay));
        drop(third);
        first.is_now(20);
        assert_eq!((one.held(), all.held()), (20, 60));
        drop((first, second));
        assert_eq!((one.held(), two.held(), all.held()), (0, 0, 0));
    }
}
