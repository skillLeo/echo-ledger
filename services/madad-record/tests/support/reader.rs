//! What a reader of a call knows: the few rules of section 3, and a snapshot (section 8). Every window does exactly this.

use std::collections::{BTreeMap, BTreeSet};

use madad_record::record::{Agreed, AgreedState, CallState, Card, Line, Say};
use serde::Deserialize;
use serde_json::Value;

use super::saved::Envelope;

#[derive(Clone)]
pub struct Reader {
    pub last: u64,
    pub state: Option<CallState>,
    pub agreed: Agreed,
    pub card: Option<Card>,
    pub say: Option<Say>,
    pub lines: BTreeMap<String, Line>,
    in_parts: BTreeSet<String>,
}

#[derive(Debug, PartialEq, Eq)]
pub enum Took {
    Taken,
    Repeat,
    Missing,
    Skipped,
}

/// The `data` of a `call.snapshot`.
#[derive(Clone, Deserialize)]
pub struct Part {
    pub part: u32,
    pub last: bool,
    #[serde(default)]
    pub older: Option<usize>,
    #[serde(default)]
    pub call: Option<CallState>,
    #[serde(default)]
    pub agreed: Option<Agreed>,
    #[serde(default)]
    pub card: Option<Card>,
    #[serde(default)]
    pub say: Option<Say>,
    pub lines: Vec<Line>,
}

impl Default for Reader {
    fn default() -> Self {
        let agreed = Agreed { state: AgreedState::None, agreed_at: None, file_id: None, items: Vec::new() };
        Reader { last: 0, state: None, agreed, card: None, say: None, lines: BTreeMap::new(), in_parts: BTreeSet::new() }
    }
}

fn read<T: for<'de> Deserialize<'de>>(value: &Value) -> Option<T> {
    T::deserialize(value).ok()
}

impl Reader {
    pub fn take(&mut self, message: &Envelope) -> Took {
        let Envelope { seq, kind, data, .. } = message;
        if kind == "call.snapshot" {
            return read(data).map_or(Took::Skipped, |part| self.part(*seq, part));
        }
        if *seq <= self.last {
            return Took::Repeat;
        }
        if *seq > self.last + 1 {
            return Took::Missing;
        }
        self.last = *seq;
        self.replace(kind, data).map_or(Took::Skipped, |()| Took::Taken)
    }

    fn replace(&mut self, kind: &str, data: &Value) -> Option<()> {
        match kind {
            "call.state" => self.state = Some(read(data)?),
            "agreed.changed" => self.agreed = read(data)?,
            "check.card" => self.card = Some(read(&data["card"])?),
            "say.text" => self.say = Some(read(data)?),
            "check.gone" => drop(self.card.take_if(|card| data["card_id"] == card.id.as_str())),
            "say.gone" => drop(self.say.take_if(|say| data["id"] == say.id.as_str())),
            "line.gone" => drop(self.lines.remove(data["line_id"].as_str()?)),
            _ => {
                let line: Line = read(data.get("line")?)?;
                if self.lines.get(&line.id).is_none_or(|old| line.rev > old.rev) {
                    self.lines.insert(line.id.clone(), line);
                }
            }
        }
        Some(())
    }

    /// Old lines stay until the last part is there; then those that were in no part go.
    fn part(&mut self, seq: u64, part: Part) -> Took {
        if part.part == 1 {
            self.last = seq;
            self.state = part.call;
            self.agreed = part.agreed.unwrap_or_else(|| Reader::default().agreed);
            self.card = part.card;
            self.say = part.say;
            self.in_parts.clear();
        }
        for line in part.lines {
            self.in_parts.insert(line.id.clone());
            self.lines.insert(line.id.clone(), line);
        }
        if part.last && part.older == Some(0) {
            self.lines.retain(|id, _| self.in_parts.contains(id));
        }
        Took::Taken
    }

    /// The newest line first: by their start, then by side and number.
    pub fn newest_first(&self) -> Vec<&Line> {
        let mut lines: Vec<&Line> = self.lines.values().collect();
        lines.sort_by_key(|line| std::cmp::Reverse((line.start_ms, line.side as u8, line.n)));
        lines
    }

    /// The names of what another reader of the same call knows in another way. Lines that `self` does not have count only
    /// when it is said to have them all.
    pub fn differs(&self, other: &Reader, all: bool) -> Vec<String> {
        let mut found = Vec::new();
        let mut say = |same: bool, what: &str| {
            if !same {
                found.push(what.to_string());
            }
        };
        // The time of day in a snapshot is the one of its own moment.
        let state = |reader: &Reader| reader.state.clone().map(|state| CallState { wall: String::new(), ..state });
        say(self.last == other.last, "seq");
        say(state(self) == state(other), "call");
        say(self.agreed == other.agreed, "agreed");
        say(self.card == other.card, "card");
        say(self.say == other.say, "say");
        for (id, line) in &self.lines {
            say(other.lines.get(id) == Some(line), id);
        }
        for id in other.lines.keys().filter(|id| all && !self.lines.contains_key(*id)) {
            say(false, id);
        }
        found
    }
}
