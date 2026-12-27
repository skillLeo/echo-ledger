//! How long the call window's page stood still, for as long as the window stands ([`super::stands`]). The page looks at its
//! clock every 10 ms. When more than [`PAGE_MS`] lie between two looks it is said, with all of that time: the page stood still
//! at most so long, and no freeze over the limit fits between two looks unseen. A machine that others share stands still too
//! now and then, and that is no fault of the page: a thread of the app watches a timer of its own at the same time, and says
//! only how much too late it came, so never too much. Both are said with their place in the test; what is the page's own is
//! judged from outside (verdict.mjs, `long`).

use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use serde_json::{Value, json};

use super::stands;

/// "No freeze over 0.05 s".
pub const PAGE_MS: u64 = 50;
/// Windows wakes a thread up to 16 ms late in an ordinary second.
const MACHINE_MS: u64 = 25;
const TURN: Duration = Duration::from_millis(10);

/// How many times it stood still so far, and those after the first `SEEN` as [how long ago it began, how long at most]. `null`
/// for them when this page was not watched yet, and from now on it is. The page keeps them all: an answer that comes too late
/// to be read is asked for again.
const LATE: &str = r#"JSON.stringify((() => {
  const kept = window.smokeLate;
  if (kept) return [kept.length, kept.slice(SEEN).map(([from, ms]) => [Math.round(performance.now() - from), ms])];
  const late = window.smokeLate = [];
  let last = performance.now();
  const look = () => {
    const now = performance.now(), ms = Math.ceil(now - last);
    if (ms > PAGE_MS) late.push([last, ms]);
    last = now;
    setTimeout(look, 10);
  };
  setTimeout(look, 10);
  return [0, null];
})())"#;

/// Both as [when it began, how long it was], in ms, the first one since the watch began.
type Late = Vec<[u64; 2]>;

pub struct Watch {
    from: Instant,
    /// So many of the page's were read.
    seen: AtomicU64,
    machine: Arc<Mutex<Late>>,
    is_over: Arc<AtomicBool>,
}

impl Watch {
    pub fn begin() -> Self {
        let watch = Self { from: Instant::now(), seen: AtomicU64::new(0), machine: Arc::default(), is_over: Arc::default() };
        let (from, machine, is_over) = (watch.from, watch.machine.clone(), watch.is_over.clone());
        std::thread::spawn(move || {
            while !is_over.load(Ordering::SeqCst) {
                let due = Instant::now() + TURN;
                std::thread::sleep(TURN);
                let late = due.elapsed().as_millis() as u64;
                if late > MACHINE_MS {
                    machine.lock().unwrap_or_else(|p| p.into_inner()).push([(due - from).as_millis() as u64, late]);
                }
            }
        });
        watch
    }

    /// How the page stood still since the last answer. Null: it did not answer, or was not watched yet. Then the next answer has
    /// it, as long as it is the same page.
    pub fn page(&self, app: &tauri::AppHandle) -> Value {
        let asks = LATE.replace("PAGE_MS", &PAGE_MS.to_string()).replace("SEEN", &self.seen.load(Ordering::SeqCst).to_string());
        let answer = stands::page_answers(app, &asks);
        if let Some(seen) = answer[0].as_u64() {
            self.seen.store(seen, Ordering::SeqCst);
        }
        placed(&answer[1], self.from.elapsed().as_millis() as u64).map_or(Value::Null, |late| json!(late))
    }

    pub fn machine(&self) -> Value {
        json!(std::mem::take(&mut *self.machine.lock().unwrap_or_else(|p| p.into_inner())))
    }
}

impl Drop for Watch {
    fn drop(&mut self) {
        self.is_over.store(true, Ordering::SeqCst);
    }
}

/// The page's answer with "ago" as a place in the test, which is at `now` (pure). `None`: no answer.
fn placed(answer: &Value, now: u64) -> Option<Late> {
    answer.as_array()?.iter().map(|one| Some([now.saturating_sub(one[0].as_u64()?), one[1].as_u64()?])).collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn what_was_late_has_its_place_and_a_page_that_is_not_watched_never_counts_as_calm() {
        assert_eq!(placed(&json!([]), 5_000), Some(vec![]));
        assert_eq!(placed(&json!([[1_000, 80], [20, 51]]), 5_000), Some(vec![[4_000, 80], [4_980, 51]]));
        for no in [json!(null), json!("late"), json!([[1]]), json!([["a", 2]])] {
            assert_eq!(placed(&no, 5_000), None, "{no}");
        }
        assert!(LATE.contains("ms > PAGE_MS"));
    }

    #[test]
    fn a_machine_that_stands_still_is_seen_and_the_watch_ends_with_its_owner() {
        let watch = Watch::begin();
        let is_over = watch.is_over.clone();
        watch.machine.lock().unwrap().push([7, 90]);
        assert!(watch.machine().as_array().unwrap().contains(&json!([7, 90])));
        drop(watch);
        assert!(is_over.load(Ordering::SeqCst));
    }
}
