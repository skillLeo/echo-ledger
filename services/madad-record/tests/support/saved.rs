//! A saved call (section 10 of the contract) and a file of inputs, read and written.

use std::path::{Path, PathBuf};
use std::sync::Arc;

use madad_record::Input;
use madad_record::record::CallState;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::run::{Begin, Fed, What};

/// The steady clock when the recording is at 0. Not 0 itself: so nobody mixes up the two clocks and gets away with it.
pub const START: u64 = 5_000_000;

/// One message of a call.
#[derive(Clone, Serialize, Deserialize)]
pub struct Envelope {
    pub v: u32,
    pub seq: u64,
    #[serde(rename = "type")]
    pub kind: String,
    pub call: String,
    pub at_ms: u64,
    pub data: Value,
}

/// A message with the moment it left, on the steady clock.
#[derive(Clone)]
pub struct Sent {
    pub steady_ms: u64,
    pub text: Arc<str>,
    /// `None`: this is no message of the contract.
    pub message: Option<Envelope>,
}

impl Sent {
    pub fn new(steady_ms: u64, text: Arc<str>) -> Self {
        let message = serde_json::from_str(&text).ok();
        Sent { steady_ms, text, message }
    }

    /// Put together again after a change, for the tests of the judge.
    pub fn of(steady_ms: u64, message: Envelope) -> Self {
        Sent { steady_ms, text: serde_json::to_string(&message).expect("a message is JSON").into(), message: Some(message) }
    }
}

/// The recording's clock against the steady one: it stands still for `ms` at the place `rec_ms`.
#[derive(Clone, Default)]
pub struct Clock {
    stops: Vec<(u64, u64)>,
}

impl Clock {
    pub fn stop(&mut self, rec_ms: u64, ms: u64) {
        if ms > 0 {
            self.stops.push((rec_ms, ms));
        }
    }

    /// When the recording was at this place.
    pub fn steady(&self, place: u64) -> u64 {
        START + place + self.stops.iter().filter(|stop| stop.0 < place).map(|stop| stop.1).sum::<u64>()
    }
}

pub struct Saved {
    pub name: String,
    pub header: Value,
    pub sent: Vec<Sent>,
    pub clock: Clock,
}

impl Saved {
    pub fn read(text: &str) -> Result<Self, String> {
        let mut rows = text.lines().enumerate().filter(|(_, row)| !row.trim().is_empty());
        let value = |(k, row): (usize, &str)| serde_json::from_str::<Value>(row).map_err(|_| format!("row {} is not JSON", k + 1));
        let header = value(rows.next().ok_or("the file is empty")?)?;
        if header.get("madad_call").is_none() {
            return Err("the first row is not the header of a saved call".into());
        }
        let (mut clock, mut waited, mut sent) = (Clock::default(), 0, Vec::new());
        for (k, row) in rows {
            let mut message = value((k, row))?;
            let at_ms = message["at_ms"].as_u64().ok_or(format!("row {} has no at_ms", k + 1))?;
            // Only a saved call has it: the time the recording stands still before this message.
            let wait = message.as_object_mut().and_then(|fields| fields.remove("wait_ms")).and_then(|ms| ms.as_u64());
            waited += wait.unwrap_or(0);
            clock.stop(at_ms, wait.unwrap_or(0));
            let text = if wait.is_some() { message.to_string() } else { row.to_string() };
            sent.push(Sent::new(START + at_ms + waited, text.into()));
        }
        let name = header["name"].as_str().unwrap_or("a call").to_string();
        Ok(Saved { name, header, sent, clock })
    }
}

/// What came out as a saved call, for the player and its checks.
pub fn write(name: &str, sent: &[Sent]) -> String {
    let messages: Vec<&Envelope> = sent.iter().filter_map(|one| one.message.as_ref()).collect();
    let sides = messages.first().map_or(json!({}), |first| {
        let lang = |side: &str| json!({"lang": first.data["sides"][side]["lang"]});
        json!({"me": lang("me"), "them": lang("them")})
    });
    let contract = messages.first().map_or(Value::Null, |first| first.data["contract"].clone());
    let duration = messages.last().map_or(0, |last| last.at_ms);
    let header = json!({"madad_call": contract, "name": name, "title": name, "duration_ms": duration, "sides": sides, "invented": true});
    let mut out = format!("{header}\n");
    let mut before = (START, 0);
    for one in sent {
        let Some(message) = &one.message else { continue };
        let steady = one.steady_ms.saturating_sub(before.0);
        let stood = steady.saturating_sub(message.at_ms.saturating_sub(before.1));
        before = (one.steady_ms, message.at_ms);
        if stood == 0 {
            out.push_str(&one.text);
        } else {
            // `wait_ms` stands beside `seq`.
            let seq = format!("\"seq\":{},", message.seq);
            out.push_str(&one.text.replacen(&seq, &format!("{seq}\"wait_ms\":{stood},"), 1));
        }
        out.push('\n');
    }
    out
}

/// A state of the call for a file of inputs that brings none, and for the small calls.
pub fn a_state(me: &str, them: &str) -> CallState {
    let state = json!({
        "contract": "1.5.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
        "sides": {"me": {"lang": me, "country": "SA", "city": "riyadh"}, "them": {"lang": them, "country": "GB", "city": "london"}}, "file_id": "p_1", "recording_id": "r_1",
    });
    serde_json::from_value(state).expect("a call.state")
}

/// The moves of a run as a file, one in each row: `{"at_ms", "in", "data"}`, a text that nobody could read as `{"at_ms",
/// "text"}`, a computer that sleeps as `{"at_ms", "sleep_ms"}`. The first row says how the call begins.
pub fn write_moves(begin: &Begin, moves: &[Fed]) -> String {
    let mut out = format!(
        "{}\n",
        json!({"call": begin.call, "state": begin.state, "hear_all_of_me": begin.hear_all_of_me, "doubts_models": begin.doubts_models})
    );
    for Fed { at, what } in moves {
        let mut row = serde_json::Map::from_iter([("at_ms".to_string(), Value::from(*at))]);
        match what {
            What::In(input) => row.extend(serde_json::to_value(input).expect("an input is JSON").as_object().expect("an object").clone()),
            What::Text(text) => drop(row.insert("text".into(), text.as_str().into())),
            What::Sleep(ms) => drop(row.insert("sleep_ms".into(), (*ms).into())),
            What::Tick => drop(row.insert("tick".into(), true.into())),
            What::Late(lines) => drop(row.insert("late_reader".into(), json!({"lines": lines}))),
            What::Tap(..) | What::Strange(..) => continue,
        }
        out.push_str(&Value::Object(row).to_string());
        out.push('\n');
    }
    out
}

pub fn read_moves(text: &str) -> Result<(Begin, Vec<Fed>), String> {
    let mut begin = Begin { call: "c_made".into(), state: a_state("ar", "en"), hear_all_of_me: false, doubts_models: false };
    let mut moves = Vec::new();
    for (k, row) in text.lines().enumerate().filter(|(_, row)| !row.trim().is_empty()) {
        let wrong = |what: &str| format!("row {}: {what}", k + 1);
        let mut value: Value = serde_json::from_str(row).map_err(|_| wrong("not JSON"))?;
        if value.get("state").is_some() && value.get("in").is_none() {
            begin.state = serde_json::from_value(value["state"].take()).map_err(|_| wrong("not a call.state"))?;
            begin.call = value["call"].as_str().unwrap_or("c_made").to_string();
            begin.hear_all_of_me = value["hear_all_of_me"].as_bool().unwrap_or(false);
            begin.doubts_models = value["doubts_models"].as_bool().unwrap_or(false);
            continue;
        }
        let at = value["at_ms"].as_u64().ok_or_else(|| wrong("no at_ms"))?;
        let what = if value.get("in").is_some() {
            value.as_object_mut().expect("an object").remove("at_ms");
            What::In(serde_json::from_value::<Input>(value).map_err(|_| wrong("not an input"))?)
        } else if let Some(text) = value["text"].as_str() {
            What::Text(text.to_string())
        } else if let Some(ms) = value["sleep_ms"].as_u64() {
            What::Sleep(ms)
        } else if let Some(late) = value.get("late_reader") {
            What::Late(late["lines"].as_u64().map(|n| n as usize))
        } else {
            What::Tick
        };
        moves.push(Fed { at, what });
    }
    Ok((begin, moves))
}

/// The calls that lie in the player's folder. One more there needs no line here.
const STORIES: [&str; 3] = ["story-ar", "story-en", "story-ur"];

/// The saved calls: those of the player in this repository, or of the folder in `MADAD_CALLS`. Without them every test about them would be green and
/// have looked at nothing, so a missing one is an error.
pub fn all() -> Vec<Saved> {
    let own = std::env::var_os("MADAD_CALLS").map(PathBuf::from);
    let folder = own.clone().unwrap_or_else(|| Path::new(env!("CARGO_MANIFEST_DIR")).join("../../tools/madad-pretend-call/calls"));
    let mut files: Vec<PathBuf> = std::fs::read_dir(&folder).map_or(Vec::new(), |list| list.flatten().map(|file| file.path()).collect());
    files.retain(|file| file.extension().is_some_and(|end| end == "jsonl"));
    files.sort();
    let is_there = |name: &&str| files.iter().any(|file| file.file_stem().is_some_and(|stem| stem == *name));
    let missing: Vec<&str> = STORIES.into_iter().filter(|name| own.is_none() && !is_there(name)).collect();
    assert!(missing.is_empty() && !files.is_empty(), "saved calls are missing in {}: {missing:?}", folder.display());
    files
        .iter()
        .map(|file| {
            let text = std::fs::read_to_string(file).expect("the saved call can be read");
            Saved::read(&text).unwrap_or_else(|wrong| panic!("{}: {wrong}", file.display()))
        })
        .collect()
}

/// Where `MADAD_OUT` wants what came out and the inputs of what failed.
pub fn keep(name: &str, text: impl FnOnce() -> String) {
    if let Some(folder) = std::env::var_os("MADAD_OUT") {
        std::fs::create_dir_all(&folder).expect("the folder of MADAD_OUT");
        std::fs::write(Path::new(&folder).join(name), text()).expect("a file in MADAD_OUT");
    }
}
