//! When the call window had the keyboard on a Mac, for the whole of its own test. Somebody types in another program meanwhile
//! (scripts/madad-real-window, typing), and a number that did not arrive there went either into our window or nowhere: only
//! this says which. It changes no result, it only says what was seen.

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::thread::JoinHandle;
use std::time::{Duration, SystemTime, UNIX_EPOCH};

/// Far shorter than a key press.
const EVERY: Duration = Duration::from_millis(4);

/// From when to when, in ms of the computer's clock, as the typist writes down their own times.
type Spans = Vec<[u64; 2]>;

pub struct Watch {
    is_over: Arc<AtomicBool>,
    looks: Option<JoinHandle<Spans>>,
}

impl Watch {
    pub fn begin(app: &tauri::AppHandle) -> Self {
        let is_over = Arc::<AtomicBool>::default();
        let (app, over) = (app.clone(), is_over.clone());
        let looks = std::thread::spawn(move || {
            let (mut spans, mut had) = (Spans::new(), false);
            while !over.load(Ordering::SeqCst) {
                let asked = clock();
                let has = crate::overlay::call::has_keyboard(&app);
                add(&mut spans, had, has, [asked, clock()]);
                had = has;
                std::thread::sleep(EVERY);
            }
            spans
        });
        Self { is_over, looks: Some(looks) }
    }
}

/// Said also when the test stops at a failure.
impl Drop for Watch {
    fn drop(&mut self) {
        self.is_over.store(true, Ordering::SeqCst);
        let Some(Ok(spans)) = self.looks.take().map(JoinHandle::join) else { return };
        super::say(&format!("  the call window had the keyboard at {}", serde_json::json!(spans)));
    }
}

pub fn clock() -> u64 {
    SystemTime::now().duration_since(UNIX_EPOCH).unwrap_or_default().as_millis() as u64
}

/// One look more, asked and answered at `look` (pure). A window that has it still, had it all the time between.
fn add(spans: &mut Spans, had: bool, has: bool, look: [u64; 2]) {
    match spans.last_mut() {
        Some(last) if had && has => last[1] = look[1],
        _ if has => spans.push(look),
        _ => {}
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn looks_that_follow_each_other_are_one_time_with_the_keyboard() {
        let (mut spans, mut had) = (Spans::new(), false);
        for (has, look) in [(false, [0, 1]), (true, [5, 6]), (true, [10, 90]), (false, [95, 96]), (false, [100, 101]), (true, [105, 107])] {
            add(&mut spans, had, has, look);
            had = has;
        }
        assert_eq!(spans, [[5, 90], [105, 107]]);
    }
}
