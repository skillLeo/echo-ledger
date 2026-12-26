//! How long the call window's page stood still, for as long as the window stands ([`super::stands`]). A timer in the page is
//! due every 10 ms; one that comes more than [`PAGE_MS`] late was held up. A machine that others share stands still too now
//! and then, and that is no fault of the page: a thread of the app watches a timer of its own at the same time. Both are said
//! with their place in the test; what is the page's own is judged from outside (verdict.mjs, `long`).

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use serde_json::{Value, json};

use super::stands;

/// "No freeze over 0.05 s".
pub const PAGE_MS: u64 = 50;
/// Windows wakes a thread up to 16 ms late in an ordinary second.
const MACHINE_MS: u64 = 25;
const TURN: Duration = Duration::from_millis(10);

/// What was late since the last time it was asked, as [how long ago it was due, how late it came]; `null` when this page was
/// not watched yet, and from now on it is.
const LATE: &str = r#"JSON.stringify((() => {
  if (window.smokeLate) return window.smokeLate.splice(0).map(([due, ms]) => [Math.round(performance.now() - due), ms]);
  const late = window.smokeLate = [];
  let due = performance.now() + 10;
  const turn = () => {
    const ms = Math.round(performance.now() - due);
    if (ms > PAGE_MS) late.push([due, ms]);
    due = performance.now() + 10;
    setTimeout(turn, 10);
  };
  setTimeout(turn, 10);
  return null;
})())"#;

/// Both as [when it was due, how late it came], in ms, the first one since the watch began.
type Late = Vec<[u64; 2]>;

pub struct Watch {
    from: Instant,
    machine: Arc<Mutex<Late>>,
    is_over: Arc<AtomicBool>,
}

impl Watch {
    pub fn begin() -> Self {
        let watch = Self { from: Instant::now(), machine: Arc::default(), is_over: Arc::default() };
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

    /// What was late in the page since the last time. Null: it was not watched, so nobody knows.
    pub fn page(&self, app: &tauri::AppHandle) -> Value {
        let answer = stands::page_answers(app, &LATE.replace("PAGE_MS", &PAGE_MS.to_string()));
        placed(&answer, self.from.elapsed().as_millis() as u64).map_or(Value::Null, |late| json!(late))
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
