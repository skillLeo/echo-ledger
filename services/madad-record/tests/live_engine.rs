//! Whose engine wrote a line live goes with every job about it: the relay never lets the same company hear it a second time. An app that
//! does not know it says nothing, and then nothing is said of it.

use madad_record::{Keeper, Now, Out, Settings};
use serde_json::{Value, json};

const START: u64 = 5_000_000;

fn now(at: u64) -> Now {
    Now { steady_ms: START + at, rec_ms: at }
}

/// A live call whose jobs are read as the relay reads them.
struct Call {
    keeper: Keeper,
    jobs: Vec<Value>,
}

impl Call {
    fn new() -> Self {
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "file_id": "p_1"});
        let state = serde_json::from_value(state).expect("a call.state");
        let (keeper, first) = Keeper::new("c_1", now(0), state, Settings { hear_all_of_me: true });
        let mut call = Self { keeper, jobs: Vec::new() };
        call.give(first);
        call
    }

    /// `at` ms after the start, and everything that was due before.
    fn put(&mut self, at: u64, name: &str, data: Value) {
        self.until(at);
        let input = serde_json::from_value(json!({"in": name, "data": data})).expect("an input");
        let outs = self.keeper.take(now(at), input);
        self.give(outs);
    }

    fn until(&mut self, at: u64) {
        while let Some(due) = self.keeper.next_ms().filter(|due| *due <= START + at) {
            let outs = self.keeper.tick(now(due - START));
            self.give(outs);
        }
    }

    fn give(&mut self, outs: Vec<Out>) {
        for out in outs {
            if let Out::Do(job) = out {
                self.jobs.push(serde_json::to_value(job).expect("a job"));
            }
        }
    }

    /// `side` says `text` for a second from `start` on. Its number is its start.
    fn line(&mut self, side: &str, start: u64, text: &str, ear1: Option<&str>) {
        let mut end = json!({"side": side, "ear_line": start, "start_ms": start, "end_ms": start + 1_000, "text": text, "lang": "en"});
        if let Some(ear1) = ear1 {
            end["ear1"] = json!(ear1);
        }
        self.put(start + 1_100, "end", end);
    }

    /// The jobs of this name: of which line, and who wrote it live.
    fn who(&self, job: &str) -> Vec<(&str, Option<&str>)> {
        let of = self.jobs.iter().filter(|one| one["do"] == job).map(|one| &one["data"]);
        of.map(|data| (data["line_id"].as_str().expect("a line"), data["ear1"].as_str())).collect()
    }
}

#[test]
fn each_line_goes_to_the_second_ear_with_the_engine_that_wrote_it() {
    let mut call = Call::new();
    // Each side has its own stream, and either of them can change its engine at any time.
    call.line("them", 1_000, "We can pay fifteen percent first.", Some("soniox"));
    call.line("me", 3_000, "That sounds good to me.", Some("assemblyai"));
    call.line("them", 5_000, "The rest comes on Friday.", Some("assemblyai"));
    call.line("them", 7_000, "And not one day later.", Some("soniox"));
    call.line("me", 9_000, "Then we agree.", None);
    let wanted = [("them-1", Some("soniox")), ("me-1", Some("assemblyai")), ("them-2", Some("assemblyai")), ("them-3", Some("soniox")), ("me-2", None)];
    assert_eq!(call.who("second_ear"), wanted);
}

#[test]
fn a_number_that_our_user_has_heard_again_goes_with_it_too() {
    for ear1 in [Some("assemblyai"), None] {
        let mut call = Call::new();
        call.line("them", 1_000, "We can pay fifteen percent first.", ear1);
        // Nobody answers for the line, and the next one is of another engine already.
        call.line("them", 9_000, "The rest comes on Friday.", Some("soniox"));
        let tap = json!({"command": "line.listen_again", "command_id": "k-1", "call": "c_1", "data": {"line_id": "them-1", "at": [11, 26]}});
        call.put(12_000, "command", tap);
        assert_eq!(call.who("listen_again"), [("them-1", ear1)]);
    }
}

/// The engine says who it is while the line is spoken. When its stream breaks, nobody ends the line, and the record does it itself.
#[test]
fn a_line_that_the_record_has_to_end_itself_says_it_too() {
    let mut call = Call::new();
    let words = |fixed: &[&str], ear1: &str| json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "fixed": fixed, "lang": "en", "ear1": ear1});
    call.put(1_500, "words", words(&["We", "can"], "soniox"));
    // In the middle of it another company took over.
    call.put(2_000, "words", words(&["We", "can", "pay", "fifteen"], "assemblyai+soniox"));
    call.put(2_100, "break", json!({"side": "them"}));
    call.until(6_000);
    assert_eq!(call.who("second_ear"), [("them-1", Some("assemblyai+soniox"))]);

    // Its end comes after all: what is new in it is a line of its own.
    let end = json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 6_000, "text": "We can pay fifteen percent first.", "lang": "en", "ear1": "assemblyai+soniox"});
    call.put(6_100, "end", end);
    call.line("them", 7_000, "The rest comes on Friday.", Some("assemblyai"));
    let wanted = [("them-1", Some("assemblyai+soniox")), ("them-2", Some("assemblyai+soniox")), ("them-3", Some("assemblyai"))];
    assert_eq!(call.who("second_ear"), wanted);
}

/// What the end of a line leaves out, its words have said before.
#[test]
fn an_end_that_does_not_say_it_has_it_from_the_words() {
    let mut call = Call::new();
    call.put(1_500, "words", json!({"side": "them", "ear_line": 1_000, "start_ms": 1_000, "fixed": ["We", "can"], "lang": "en", "ear1": "assemblyai"}));
    call.line("them", 1_000, "We can pay fifteen percent first.", None);
    assert_eq!(call.who("second_ear"), [("them-1", Some("assemblyai"))]);
}

/// An older app, or a stream whose engine nobody knows: the job is the very same text as ever.
#[test]
fn without_it_the_jobs_are_as_they_were() {
    let mut call = Call::new();
    call.line("them", 1_000, "We can pay fifteen percent first.", None);
    call.until(9_000);
    let tap = json!({"command": "line.listen_again", "command_id": "k-1", "call": "c_1", "data": {"line_id": "them-1", "at": [11, 26]}});
    call.put(9_500, "command", tap);
    let names = |job: &str| {
        let job = call.jobs.iter().find(|one| one["do"] == job).unwrap_or_else(|| panic!("no {job}"));
        let mut names: Vec<&str> = job["data"].as_object().expect("fields").keys().map(String::as_str).collect();
        names.sort_unstable();
        names
    };
    assert_eq!(names("second_ear"), ["end_ms", "facts", "heard", "lang", "line_id", "side", "start_ms", "words"]);
    assert_eq!(names("listen_again"), ["fact", "fact_id", "lang", "line_id", "round", "shown", "side", "sound"]);
}
