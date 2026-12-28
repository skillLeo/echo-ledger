//! The call that is recorded, as the app knows it at one moment, and what of it stands in `call.state` (contract, 6.4).

use std::sync::Arc;

use madad_record::record::{CallState, Captions, Checks, Level, MissingSound, Moment, Side, SideOf, Sides};
use serde_json::{Map, Value};

use crate::audio::sleep::{Awake, Reading};

/// One moment on both clocks.
#[derive(Clone, Copy, Debug)]
pub struct Time {
    /// The computer's clock in ms, one that also goes on while it sleeps: every limit runs on it.
    pub steady_ms: u64,
    /// The clock the recording counts with (`audio::clock`), which stands still while the computer sleeps.
    pub at: Awake,
}

impl Time {
    pub fn of(read: Reading) -> Self {
        Self {
            steady_ms: read.awake_ns.saturating_add(read.asleep_ns) / 1_000_000,
            at: read.awake(),
        }
    }
}

/// None of this has `Debug`: a name stands in it.
#[derive(Clone, PartialEq)]
pub struct Recorded {
    /// Its client_ref.
    pub recording: Arc<str>,
    pub paused: bool,
    /// The recording's own clock: paused time does not count.
    pub elapsed_ms: u64,
    pub captions: Captions,
    /// The app of the call ("Zoom").
    pub app: Option<String>,
    /// The language our user reads.
    pub reads: String,
    /// The language the call was set to, when one was chosen.
    pub speaks: Option<String>,
    /// Who the call is with, once that is known.
    pub with: Option<String>,
    /// "Read only" (`read_only`): nothing records it, nothing is checked, and nothing of it stays once it is over.
    pub keeps_nothing: bool,
}

impl Recorded {
    /// The state of the call while it is recorded. The level, the file and what else comes from others are left as they are at the
    /// start of a call.
    pub fn state(&self, wall: String) -> CallState {
        let side = |lang: &String, name: Option<&String>| SideOf {
            lang: lang.clone(),
            name: name.cloned(),
            tz: None,
            country: None,
            city: None,
        };
        CallState {
            contract: madad_record::CONTRACT.to_string(),
            state: if self.paused {
                Moment::Paused
            } else {
                Moment::Live
            },
            captions: self.captions,
            checks: if self.keeps_nothing {
                Checks::Off
            } else {
                Checks::On
            },
            checks_why: None,
            sentences: None,
            sentences_why: None,
            looks: None,
            translator_used_up_ms: None,
            wall,
            level: Level::Needed,
            // Without a chosen language each line says its own, and it is translated when that is not our user's.
            sides: Sides {
                me: side(&self.reads, None),
                them: side(
                    self.speaks.as_ref().unwrap_or(&self.reads),
                    self.with.as_ref(),
                ),
            },
            file_id: None,
            pack: None,
            recording_id: None,
            app: self.app.clone(),
            device: None,
            missing: missing(&self.recording),
            message_key: None,
            vars: None,
        }
    }
}

/// The holes of the computer's sound in this recording so far (`audio::missing_sound`), none when there is none.
fn missing(recording: &str) -> Option<Vec<MissingSound>> {
    let holes = crate::audio::missing_sound::of(recording);
    (!holes.is_empty()).then(|| holes.iter().map(|hole| MissingSound { side: Side::Them, start_ms: hole.from_ms, end_ms: hole.to_ms, maybe: hole.maybe }).collect())
}

/// What is different in `now`, `null` for what is gone: an `Input::Call`.
pub fn changed(before: &CallState, now: &CallState) -> Map<String, Value> {
    let fields = |state: &CallState| match serde_json::to_value(state) {
        Ok(Value::Object(fields)) => fields,
        _ => Map::new(),
    };
    let before = fields(before);
    let mut now = fields(now);
    for name in before.keys() {
        now.entry(name.clone()).or_insert(Value::Null);
    }
    now.retain(|name, value| before.get(name) != Some(value));
    now
}

/// How far the recording is, also between two moments at which it was heard of.
#[derive(Clone, Copy)]
pub struct Place {
    ms: u64,
    at: Awake,
    runs: bool,
}

impl Place {
    pub fn of(recorded: &Recorded, time: Time) -> Self {
        Self {
            ms: recorded.elapsed_ms,
            at: time.at,
            runs: !recorded.paused,
        }
    }

    pub fn ms(&self, time: Time) -> u64 {
        let since = if self.runs {
            time.at.since(self.at).as_millis()
        } else {
            0
        };
        self.ms
            .saturating_add(u64::try_from(since).unwrap_or(u64::MAX))
    }

    /// The recording is over: it stands still from here on.
    pub fn stop(&mut self, time: Time) {
        *self = Self {
            ms: self.ms(time),
            at: time.at,
            runs: false,
        };
    }
}
