//! The wait for the first words, per model: the latest answers' times, shared by every session of the relay, so the
//! card can say "~0.8 s". Live answers never think, so every thinking level an older card shows has the same wait.
//! Numbers only; nothing anyone said.

use std::collections::{HashMap, VecDeque};
use std::sync::Mutex;

use crate::config::ThinkingConfig;
use crate::domain::Thinking;
use crate::protocol::FirstWords;

#[derive(Debug, Default)]
pub struct LatencyBook {
    samples: Mutex<HashMap<(String, Thinking), VecDeque<u64>>>,
}

impl LatencyBook {
    /// One answer's wait for its first words, in ms. Keeps the latest `window` per model and level.
    pub fn record(&self, model: &str, level: Thinking, ms: u64, window: usize) {
        let Ok(mut samples) = self.samples.lock() else { return };
        let list = samples.entry((model.to_owned(), level)).or_default();
        list.push_back(ms);
        while list.len() > window.max(1) {
            list.pop_front();
        }
    }

    /// The median of the latest answers, once there are at least `min_samples`.
    pub fn median(&self, model: &str, level: Thinking, min_samples: usize) -> Option<u64> {
        let samples = self.samples.lock().ok()?;
        let list = samples.get(&(model.to_owned(), level))?;
        if list.len() < min_samples.max(1) {
            return None;
        }
        let mut sorted: Vec<u64> = list.iter().copied().collect();
        sorted.sort_unstable();
        Some(sorted[(sorted.len() - 1) / 2])
    }

    /// The expected wait for `model`, the same for every level (live answers never think): measured once there are
    /// enough answers, else the settings' estimate.
    pub fn first_words(&self, model: &str, config: &ThinkingConfig) -> FirstWords {
        let measured = self.median(model, Thinking::Less, config.min_samples);
        let ms = measured.unwrap_or(config.first_words_ms.less);
        FirstWords { less: ms, medium: ms, more: ms, measured: measured.is_some() }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_median_of_the_latest_window_replaces_the_estimate_once_there_are_enough() {
        let book = LatencyBook::default();
        let config = ThinkingConfig::default();
        assert_eq!(book.first_words("m", &config), FirstWords { less: 800, medium: 800, more: 800, measured: false });
        for ms in [900, 100, 500, 700] {
            book.record("m", Thinking::Less, ms, config.window);
        }
        assert!(!book.first_words("m", &config).measured, "four answers are not enough");
        book.record("m", Thinking::Less, 300, config.window);
        assert_eq!(book.first_words("m", &config), FirstWords { less: 500, medium: 500, more: 500, measured: true }, "one wait for every level");
        assert_eq!(book.median("other", Thinking::Less, 1), None, "per model");
        for _ in 0..3 {
            book.record("m", Thinking::Less, 10_000, 5);
        }
        assert_eq!(book.median("m", Thinking::Less, 5), Some(10_000), "only the latest window counts");
    }
}
