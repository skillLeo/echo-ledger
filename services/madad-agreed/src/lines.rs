//! The lines of the call as they stand now, in the order they were spoken.

use std::collections::{BTreeSet, HashMap, HashSet};

use madad_record::record::{Fact, Line, Side, State};

/// A place in the call: when a line starts, and its id.
pub type Place = (u64, String);

#[derive(Default)]
pub struct Lines {
    by_time: BTreeSet<Place>,
    by_id: HashMap<String, Line>,
    gone: HashSet<String>,
}

impl Lines {
    /// Keeps this record. A line that nobody may use (an echo, one microphone for everybody) leaves. `None`: an older record,
    /// or a line that is gone: nothing changed.
    pub fn put(&mut self, line: &Line) -> Option<Place> {
        let is_old = self.get(&line.id).is_some_and(|known| known.rev > line.rev);
        if is_old || self.gone.contains(&line.id) {
            return None;
        }
        let before = self.take(&line.id);
        if line.echo || line.side == Side::Both {
            return before;
        }
        let place = (line.start_ms, line.id.clone());
        self.by_id.insert(line.id.clone(), line.clone());
        self.by_time.insert(place.clone());
        Some(place)
    }

    /// The line never comes back.
    pub fn remove(&mut self, id: &str) -> Option<Place> {
        self.gone.insert(id.to_string());
        self.take(id)
    }

    fn take(&mut self, id: &str) -> Option<Place> {
        let place = (self.by_id.remove(id)?.start_ms, id.to_string());
        self.by_time.remove(&place);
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
