//! The lines of the call as they stand now, in the order they were spoken.

use std::collections::{BTreeMap, BTreeSet, HashMap, VecDeque};

use madad_record::record::{Fact, Line, Side, State};

use crate::answer::{is_no, takes_all_back};

/// A record of a line can be late by a few lines, never by so many. The ids before these are forgotten: however many lines a
/// program takes back, they need no more memory.
const MOST_GONE: usize = 256;

/// A place in the call: when a line starts, and its id.
pub type Place = (u64, String);

/// A line of theirs that takes a yes back.
#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Back {
    /// "I take that back", at any time.
    All,
    /// A plain "no", which may also answer a question.
    No,
}

#[derive(Default)]
pub struct Lines {
    by_time: BTreeSet<Place>,
    backs: BTreeMap<Place, Back>,
    by_id: HashMap<String, Line>,
    /// The newest lines that went away.
    gone: VecDeque<String>,
}

impl Lines {
    /// Keeps this record. A line that nobody may use (an echo, one microphone for everybody) leaves. `None`: an older record,
    /// or a line that is gone: nothing changed.
    pub fn put(&mut self, line: &Line) -> Option<Place> {
        let is_old = self.get(&line.id).is_some_and(|known| known.rev > line.rev);
        if is_old || self.is_gone(&line.id) {
            return None;
        }
        let before = self.take(&line.id);
        if line.echo || line.side == Side::Both {
            return before;
        }
        let place = (line.start_ms, line.id.clone());
        self.by_id.insert(line.id.clone(), line.clone());
        self.by_time.insert(place.clone());
        if line.side == Side::Them && is_spoken(line) {
            let back = if takes_all_back(line) { Some(Back::All) } else { is_no(line).then_some(Back::No) };
            self.backs.extend(back.map(|back| (place.clone(), back)));
        }
        Some(place)
    }

    /// The line never comes back.
    pub fn remove(&mut self, id: &str) -> Option<Place> {
        if !self.is_gone(id) {
            if self.gone.len() == MOST_GONE {
                self.gone.pop_front();
            }
            self.gone.push_back(id.to_string());
        }
        self.take(id)
    }

    fn is_gone(&self, id: &str) -> bool {
        self.gone.iter().any(|gone| gone == id)
    }

    fn take(&mut self, id: &str) -> Option<Place> {
        let place = (self.by_id.remove(id)?.start_ms, id.to_string());
        self.by_time.remove(&place);
        self.backs.remove(&place);
        Some(place)
    }

    pub fn get(&self, id: &str) -> Option<&Line> {
        self.by_id.get(id)
    }

    /// The lines that start at this moment or later.
    pub fn from(&self, start_ms: u64) -> impl Iterator<Item = &Line> {
        self.by_time
            .range((start_ms, String::new())..)
            .filter_map(|(_, id)| self.get(id))
    }

    /// The lines behind this moment with which they take a yes back.
    pub fn backs(&self, after_ms: u64) -> impl Iterator<Item = (&Place, Back)> {
        let range = self.backs.range((after_ms.saturating_add(1), String::new())..);
        range.map(|(place, back)| (place, *back))
    }

    /// The last line of anybody that starts from this moment on and before this place.
    pub fn last_before(&self, from_ms: u64, place: &Place) -> Option<&Line> {
        let from = (from_ms, String::new());
        let range = (from <= *place).then(|| self.by_time.range(from..place.clone()));
        range?.next_back().and_then(|(_, id)| self.get(id))
    }

    /// The last line of our user that starts in this part of the call.
    pub fn last_of_me(&self, from: u64, to: u64) -> Option<&Line> {
        let range = self
            .by_time
            .range((from, String::new())..(to.max(from), String::new()));
        range
            .rev()
            .filter_map(|(_, id)| self.get(id))
            .find(|line| line.side == Side::Me)
    }
}

/// The ears have not finished with it.
pub fn is_open(line: &Line) -> bool {
    line.end_ms.is_none() || matches!(line.state, State::Moving | State::Held | State::Checking)
}

/// Its words are complete: the person has ended.
pub fn is_spoken(line: &Line) -> bool {
    line.end_ms.is_some() && line.state != State::Moving
}

/// The line, or this fact of it (when it is clear, see `value::stands`), may be used: `line.settled` has come, and no "not" and no yes in it is in doubt.
pub fn fact_in_use<'a>(line: &'a Line, fact_id: Option<&str>) -> Option<Option<&'a Fact>> {
    let turns = |fact: &&Fact| matches!(fact.kind.as_str(), "not" | "yesno");
    if line.state == State::Moving
        || line.end_ms.is_none()
        || line
            .facts
            .iter()
            .filter(turns)
            .any(|f| f.state != State::Clear)
    {
        return None;
    }
    match fact_id {
        Some(id) => line.facts.iter().find(|fact| fact.id == id).map(Some),
        // Without a fact the words of the line are the reason: it must be settled as a whole, but for a name or a word.
        None => {
            let minor = |fact: &Fact| matches!(fact.kind.as_str(), "word" | "name");
            let is_settled = line.state == State::Clear
                || line.facts.iter().any(|fact| fact.state == State::Clear);
            (is_settled
                && line
                    .facts
                    .iter()
                    .all(|fact| fact.state == State::Clear || minor(fact)))
            .then_some(None)
        }
    }
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;

    #[test]
    fn lines_that_come_and_go_need_no_more_memory_and_a_late_record_brings_none_back() {
        let a_line = |n: u64| -> Line {
            let line = json!({"id": format!("them-{n}"), "side": "them", "n": 1, "rev": 1, "state": "clear", "start_ms": n * 1_000,
                "end_ms": n * 1_000 + 900, "ears": 2, "shown": {"text": "Hello.", "from": "ear1"}, "facts": []});
            serde_json::from_value(line).expect("a line")
        };
        let mut lines = Lines::default();
        assert!(lines.put(&a_line(0)).is_some());
        for n in 1..=5_000 {
            assert!(lines.put(&a_line(n)).is_some());
            assert!(lines.remove(&format!("them-{n}")).is_some());
            assert!(lines.put(&a_line(n)).is_none(), "it went away");
            // Said twice: it takes one place.
            lines.remove(&format!("them-{n}"));
        }
        assert_eq!(
            (lines.by_id.len(), lines.by_time.len(), lines.gone.len()),
            (1, 1, MOST_GONE)
        );
        assert!(lines.put(&a_line(4_900)).is_none());
    }
}
