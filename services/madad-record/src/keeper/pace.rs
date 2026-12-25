//! At most so many messages in any second, and none waits for its turn while there are few: a new word goes at once.

use std::collections::VecDeque;

const SECOND_MS: u64 = 1000;

/// At most 10 `line.words` in any second for each side (contract, section 6).
const MOST: usize = 10;
/// So many go one directly behind the other. What is left of the second is shared out evenly, so nothing ever stands still
/// for long.
const AT_ONCE: usize = 6;

#[derive(Default)]
pub struct Pace {
    /// When the messages of the last second were sent.
    sent: VecDeque<u64>,
}

impl Pace {
    pub fn sent(&mut self, now: u64) {
        while self.sent.front().is_some_and(|first| first + SECOND_MS <= now) {
            self.sent.pop_front();
        }
        self.sent.push_back(now);
    }

    /// The next message may go from here on.
    pub fn next_at(&self) -> u64 {
        let (Some(first), Some(last)) = (self.sent.front(), self.sent.back()) else { return 0 };
        if self.sent.len() < AT_ONCE {
            return *last;
        }
        let left = MOST - self.sent.len().min(MOST);
        last + (first + SECOND_MS - last).div_ceil(left as u64 + 1)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// When everything that comes at these times is sent. What comes while something waits goes with it.
    fn sent(comes: impl IntoIterator<Item = u64>) -> Vec<(u64, u64)> {
        let (mut pace, mut all) = (Pace::default(), Vec::<(u64, u64)>::new());
        for at in comes {
            if all.last().is_some_and(|(_, went)| at <= *went) {
                continue;
            }
            let goes = pace.next_at().max(at);
            pace.sent(goes);
            all.push((at, goes));
        }
        all
    }

    #[test]
    fn a_word_goes_at_once_while_there_are_few() {
        for between in [120, 150, 200, 400] {
            assert!(sent((1..200).map(|n| n * between)).iter().all(|(at, goes)| at == goes), "one word every {between} ms");
        }
        // Five that come almost together, and then nobody speaks for a moment.
        let bursts = (0..50).flat_map(|n| (0..5).map(move |k| 1 + n * 1100 + k * 30));
        assert!(sent(bursts).iter().all(|(at, goes)| at == goes));
    }

    #[test]
    fn six_go_one_behind_the_other_and_the_seventh_waits() {
        let all = sent(1..=7);
        assert!(all[..6].iter().all(|(at, goes)| at == goes) && all[6].1 > all[6].0, "{all:?}");
    }

    #[test]
    fn never_more_than_ten_in_a_second_and_nothing_stands_still() {
        for between in [1, 7, 20, 33, 60, 90] {
            let all = sent((1..60_000 / between).map(|n| n * between));
            let most = all.windows(MOST + 1).filter(|eleven| eleven[MOST].1 < eleven[0].1 + SECOND_MS).count();
            let longest = all.iter().map(|(at, goes)| goes - at).max().unwrap();
            assert_eq!(most, 0, "{between} ms: eleven in one second");
            assert!(longest <= 200, "{between} ms: one waited {longest} ms");
        }
    }
}
