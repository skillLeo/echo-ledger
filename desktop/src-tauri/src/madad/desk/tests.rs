//! The worker with an app, windows and a relay that these tests play, on a clock they move by hand. All words are invented.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::channel;
use std::sync::{Mutex, MutexGuard};
use std::time::Instant;

use serde_json::{Value, json};

use super::super::door::MOST_WAITING;
use super::super::relay::Unreachable;
use super::*;
use crate::audio::sleep::Reading;

const START: u64 = 5_000_000;
/// The first news of a recording comes this long after it began.
const FIRST_NEWS: u64 = 40;

fn lock<T>(of: &Mutex<T>) -> MutexGuard<'_, T> {
    of.lock().unwrap_or_else(|p| p.into_inner())
}

fn wall() -> String {
    "2026-12-25T11:00:00.000+03:00".into()
}

// ---- the app

/// The recording, and how far it is. `news` is what the app says and what it answers when it is asked.
#[derive(Default)]
struct App {
    recording: Option<Recorded>,
    /// When it last went on, in ms since the start of the test.
    since: u64,
    now: u64,
    switching: bool,
    asked: u32,
}

impl App {
    fn news(&self) -> Option<Recorded> {
        self.recording.clone().map(|recording| {
            let since = if recording.paused {
                0
            } else {
                self.now - self.since
            };
            Recorded {
                elapsed_ms: recording.elapsed_ms + since,
                ..recording
            }
        })
    }
}

/// A recording in its first moment.
fn recorded(recording: &str, reads: &str, speaks: Option<&str>) -> Recorded {
    Recorded {
        recording: recording.into(),
        paused: false,
        elapsed_ms: 0,
        captions: Captions::On,
        app: Some("Zoom".into()),
        reads: reads.into(),
        speaks: speaks.map(Into::into),
        with: None,
        keeps_nothing: false,
    }
}

// ---- a window

/// What a window got, read as the contract says (section 3): another call starts empty, a number must follow the last one,
/// and a snapshot replaces everything.
#[derive(Default)]
struct Seen {
    all: Vec<Value>,
    call: String,
    last: u64,
    /// It asked for a number of a call that is over, and got one of another call: it has to ask again, from 1.
    lost: bool,
}

#[derive(Clone, Default)]
struct Window {
    seen: Arc<Mutex<Seen>>,
    gone: Arc<AtomicBool>,
    /// It may ask for a number of the call before.
    may_be_lost: bool,
}

impl Reader for Window {
    fn is_there(&self) -> bool {
        !self.gone.load(Ordering::SeqCst)
    }

    fn give(&self, message: &Message) -> bool {
        if !self.is_there() {
            return false;
        }
        assert!(message.json.len() <= 64 * 1024);
        let value: Value = serde_json::from_str(&message.json).expect("JSON");
        let mut seen = lock(&self.seen);
        let (call, seq) = (
            value["call"].as_str().expect("a call").to_string(),
            value["seq"].as_u64().expect("a number"),
        );
        let is_first = seq == 1 || value["type"] == "call.snapshot";
        seen.lost = !is_first && (seen.lost || (self.may_be_lost && call != seen.call));
        if seen.lost {
            return true;
        }
        if value["type"] == "call.snapshot" {
            seen.last = seq;
        } else {
            let last = if call == seen.call { seen.last } else { 0 };
            assert_eq!(seq, last + 1, "a gap or a repeat at {}", value["type"]);
            seen.last = seq;
        }
        if call != seen.call {
            assert!(
                matches!(value["type"].as_str(), Some("call.state" | "call.snapshot")),
                "a call begins with its state"
            );
        }
        seen.call = call;
        seen.all.push(value);
        true
    }
}

impl Window {
    fn all(&self) -> Vec<Value> {
        lock(&self.seen).all.clone()
    }

    fn count(&self) -> usize {
        lock(&self.seen).all.len()
    }

    /// The call it is at, and the newest number it has of it.
    fn place(&self) -> (String, u64) {
        let seen = lock(&self.seen);
        (seen.call.clone(), seen.last)
    }

    /// The types of everything from message `from` of this window on, `call.state` with its state.
    fn kinds(&self, from: usize) -> Vec<String> {
        let kind = |message: &Value| match message["type"].as_str() {
            Some("call.state") => message["data"]["state"]
                .as_str()
                .unwrap_or_default()
                .to_string(),
            other => other.unwrap_or_default().to_string(),
        };
        self.all()[from..].iter().map(kind).collect()
    }

    fn state(&self) -> Value {
        self.all()
            .iter()
            .rev()
            .find(|message| message["type"] == "call.state")
            .expect("a state")["data"]
            .clone()
    }

    fn calls(&self) -> Vec<String> {
        let mut calls: Vec<String> = self
            .all()
            .iter()
            .map(|message| message["call"].as_str().unwrap_or_default().to_string())
            .collect();
        calls.dedup();
        calls
    }

    /// The lines as the window paints them after everything it got.
    fn lines(&self) -> Vec<(String, Value)> {
        let mut lines: Vec<(String, Value)> = Vec::new();
        let mut call = String::new();
        for message in self.all() {
            let data = &message["data"];
            if message["call"] != call.as_str()
                || (message["type"] == "call.snapshot" && data["part"] == 1)
            {
                call = message["call"].as_str().unwrap_or_default().to_string();
                lines.clear();
            }
            if message["type"] == "line.gone" {
                lines.retain(|(id, _)| data["line_id"] != id.as_str());
            }
            for line in data["lines"]
                .as_array()
                .into_iter()
                .flatten()
                .chain(data.get("line"))
            {
                let id = line["id"].as_str().unwrap_or_default().to_string();
                lines.retain(|(one, _)| *one != id);
                lines.push((id, line.clone()));
            }
        }
        lines.sort_by(|a, b| a.0.cmp(&b.0));
        lines
    }
}

// ---- a relay

/// What came to the relay of every call, and how it is.
#[derive(Default)]
struct Far {
    calls: Vec<Arc<str>>,
    got: Vec<Value>,
    /// The whole call, each time it was given for the web pages.
    whole: Vec<Vec<Value>>,
    is_away: bool,
    /// It breaks on a thing with one of these words in it, so many times.
    breaks_on: Option<(String, u32)>,
}

struct Wire(Arc<Mutex<Far>>);

impl Link for Wire {
    fn give(&mut self, now: Now, out: &Out) -> bool {
        let mut far = lock(&self.0);
        let value = match out {
            Out::Send(message) => serde_json::from_str(&message.json).expect("a message"),
            Out::Do(job) => json!({"job": job, "at_ms": now.rec_ms}),
        };
        let text = value.to_string();
        if let Some((_, times)) = far
            .breaks_on
            .as_mut()
            .filter(|(word, times)| *times > 0 && text.contains(word.as_str()))
        {
            *times -= 1;
            drop(far);
            panic!("this text must never be told: {text}");
        }
        far.got.push(value);
        !far.is_away
    }

    fn whole(&mut self, parts: Vec<Message>) {
        let read = |part: &Message| serde_json::from_str(&part.json).expect("a message");
        lock(&self.0).whole.push(parts.iter().map(read).collect());
    }
}

// ---- everything together

struct Rig {
    desk: Desk,
    app: Arc<Mutex<App>>,
    far: Arc<Mutex<Far>>,
    /// How long the computer slept: the steady clock went on, the recording's did not.
    slept: u64,
}

impl Rig {
    fn new() -> Self {
        let (app, far) = (Arc::<Mutex<App>>::default(), Arc::<Mutex<Far>>::default());
        let (asks, wire) = (app.clone(), far.clone());
        let look = move || {
            let mut app = lock(&asks);
            app.asked += 1;
            (!app.switching).then(|| app.news())
        };
        let links = move |call: &Arc<str>| {
            lock(&wire).calls.push(call.clone());
            Box::new(Wire(wire.clone())) as Box<dyn Link>
        };
        Self {
            desk: Desk::new(Arc::new(links), Box::new(look), wall),
            app,
            far,
            slept: 0,
        }
    }

    /// A call that runs, and a window that was there before it.
    fn with_call() -> (Self, Window) {
        let mut rig = Self::new();
        let window = rig.follow(0, "call", None);
        rig.record(100, "r1");
        (rig, window)
    }

    fn time(&self) -> Time {
        let now = lock(&self.app).now;
        Time::of(Reading {
            awake_ns: (START + now) * 1_000_000,
            asleep_ns: self.slept * 1_000_000,
        })
    }

    /// Lets the time pass: everything that is due is done when it is due.
    fn until(&mut self, at: u64) {
        let mut before = (0, 0);
        while let Some(due) = self
            .desk
            .due()
            .filter(|due| *due <= START + at + self.slept)
        {
            let now = lock(&self.app).now;
            let next = due.saturating_sub(START + self.slept).max(now);
            before = if before.0 == next {
                (next, before.1 + 1)
            } else {
                (next, 0)
            };
            assert!(before.1 < 20, "it turns round without end at {next}");
            lock(&self.app).now = next;
            self.desk.tick(self.time());
        }
        lock(&self.app).now = at;
    }

    fn put(&mut self, at: u64, order: Order) {
        self.until(at);
        self.desk.take(self.time(), order);
    }

    /// The app says what it records, as it does with every change and every second.
    fn news(&mut self, at: u64) {
        self.until(at);
        let news = lock(&self.app).news();
        let time = self.time();
        self.desk.take(time, Order::Recorded(news, time));
    }

    fn record(&mut self, at: u64, recording: &str) {
        self.begin(at, recorded(recording, "ar", Some("en")));
    }

    fn begin(&mut self, at: u64, recorded: Recorded) {
        self.until(at);
        {
            let mut app = lock(&self.app);
            (app.recording, app.since) = (Some(recorded), at);
        }
        self.news(at + FIRST_NEWS);
    }

    /// Something about the recording changes, and the app says it.
    fn change(&mut self, at: u64, change: impl FnOnce(&mut Recorded)) {
        self.until(at);
        {
            let mut app = lock(&self.app);
            let mut now = app.news().expect("a recording");
            change(&mut now);
            (app.recording, app.since) = (Some(now), at);
        }
        self.news(at);
    }

    fn end(&mut self, at: u64) {
        self.until(at);
        lock(&self.app).recording = None;
        self.news(at);
    }

    fn follow(&mut self, at: u64, label: &str, from: Option<u64>) -> Window {
        let window = Window::default();
        self.put(
            at,
            Order::Follow {
                label: label.into(),
                from,
                lines: None,
                reader: Box::new(window.clone()),
            },
        );
        window
    }

    fn hear(&mut self, at: u64, recording: &str, input: Input) {
        self.put(
            at,
            Order::Heard(Told {
                recording: recording.into(),
                input,
            }),
        );
    }

    /// The other side says one line of `r1`, word by word, and ends it. Its number is its start, so the numbers only grow.
    fn line(&mut self, start: u64, text: &str) {
        let words: Vec<&str> = text.split(' ').collect();
        for k in 1..=words.len() {
            self.hear(start + k as u64 * 200, "r1", so_far(start, &words[..k]));
        }
        let end = start + words.len() as u64 * 200;
        self.hear(end + 50, "r1", ended(start, end, text));
    }
}

fn input(name: &str, data: Value) -> Input {
    serde_json::from_value(json!({"in": name, "data": data})).expect("an input")
}

fn so_far(line: u64, words: &[&str]) -> Input {
    let (fixed, moving) = words.split_at(words.len().saturating_sub(1));
    input(
        "words",
        json!({"side": "them", "ear_line": line, "start_ms": line, "fixed": fixed, "moving": moving, "lang": "en"}),
    )
}

fn ended(line: u64, end: u64, text: &str) -> Input {
    input(
        "end",
        json!({"side": "them", "ear_line": line, "start_ms": line, "end_ms": end, "text": text, "lang": "en"}),
    )
}

fn command(call: &str, id: &str, command: &str, data: Value) -> Order {
    Order::Command(
        serde_json::from_value(
            json!({"command": command, "command_id": id, "call": call, "data": data}),
        )
        .expect("a command"),
    )
}

// ---- the call

#[test]
fn a_call_from_its_first_message_to_its_last() {
    let (mut rig, window) = Rig::with_call();
    let first = &window.all()[0];
    assert_eq!(
        (&first["seq"], &first["at_ms"], &first["v"]),
        (&json!(1), &json!(FIRST_NEWS), &json!(1))
    );
    let sides = json!({"me": {"lang": "ar"}, "them": {"lang": "en"}});
    let state = json!({"contract": madad_record::CONTRACT, "state": "live", "captions": "on", "checks": "on", "wall": wall(), "level": "needed", "sides": sides, "app": "Zoom"});
    assert_eq!(first["data"], state);

    rig.line(1_100, "Good morning to all of you");
    // Its clock stands still in a pause, and the time of day comes with it.
    rig.change(5_100, |now| now.paused = true);
    rig.news(6_100);
    rig.change(8_100, |now| now.paused = false);
    rig.line(9_100, "We can begin now");
    rig.end(12_100);
    rig.until(30_000);

    let kinds = window.kinds(0);
    let mut calm = kinds.clone();
    // When a translation ends is the record's own matter.
    calm.retain(|kind| kind != "line.translation");
    calm.dedup();
    let line = ["line.words", "line.final", "line.settled"];
    let all = [
        &["live"][..],
        &line,
        &["paused", "live"],
        &line,
        &["after", "ended"],
    ]
    .concat();
    assert_eq!(calm, all, "{kinds:?}");
    let at = |state: &str| {
        window
            .all()
            .iter()
            .rev()
            .find(|message| message["data"]["state"] == state)
            .expect(state)
            .clone()
    };
    assert_eq!(
        (at("paused")["at_ms"].as_u64(), at("live")["at_ms"].as_u64()),
        (Some(5_000), Some(5_000))
    );
    assert_eq!(
        (at("after")["at_ms"].as_u64(), at("ended")["at_ms"].as_u64()),
        (Some(9_000), Some(9_000))
    );
    assert_eq!(at("after")["data"]["captions"], "off");
    assert_eq!(
        (
            &at("ended")["data"]["captions"],
            &at("ended")["data"]["checks"]
        ),
        (&json!("off"), &json!("off"))
    );
    assert_eq!(window.calls().len(), 1);
}

#[test]
fn only_what_changed_is_told_and_nothing_when_nothing_did() {
    let (mut rig, window) = Rig::with_call();
    let before = window.count();
    for second in 1..10 {
        rig.news(100 + second * 1_000);
    }
    assert_eq!(window.count(), before, "the news of every second");
    rig.change(10_100, |now| now.captions = Captions::Reconnecting);
    rig.change(11_100, |now| {
        (now.captions, now.with) = (Captions::On, Some("James".into()))
    });
    rig.change(12_100, |now| now.speaks = None);
    rig.change(13_100, |now| now.app = None);
    let new: Vec<Value> = window.all()[before..]
        .iter()
        .map(|message| message["data"].clone())
        .collect();
    assert_eq!(new.len(), 4);
    assert_eq!(
        (&new[0]["captions"], &new[1]["captions"]),
        (&json!("reconnecting"), &json!("on"))
    );
    assert_eq!(
        new[1]["sides"],
        json!({"me": {"lang": "ar"}, "them": {"lang": "en", "name": "James"}})
    );
    assert_eq!(
        new[2]["sides"]["them"],
        json!({"lang": "ar", "name": "James"}),
        "no chosen language: our user's own"
    );
    assert_eq!((&new[2]["app"], new[3].get("app")), (&json!("Zoom"), None));
    // The time of day goes on by itself: ten seconds after the first message.
    assert_eq!(new[0]["wall"], "2026-12-25T11:00:09.960+03:00");
}

#[test]
fn without_a_relay_checks_are_paused_and_a_price_ends_as_not_checked_in_time() {
    let mut rig = Rig::new();
    rig.desk = Desk::new(Arc::new(|_| Box::new(Unreachable)), Box::new(|| None), wall);
    let window = rig.follow(0, "call", None);
    rig.record(100, "r1");
    assert_eq!(window.kinds(0), ["live", "live"]);
    assert_eq!(
        (
            &window.all()[0]["data"]["checks"],
            &window.all()[1]["data"]["checks"]
        ),
        (&json!("on"), &json!("paused"))
    );

    rig.line(1_100, "I can pay fifteen percent first");
    let end = lock(&rig.app).now;
    let facts = |window: &Window| window.lines()[0].1["facts"].clone();
    // It wakes up by itself for both limits (contract, section 5): the line within 1.5 s, the price within 6 s.
    rig.until(end + 1_500);
    assert_eq!(window.kinds(window.count() - 1), ["line.settled"]);
    assert_eq!(
        (
            facts(&window)[0]["kind"].as_str(),
            facts(&window)[0]["value"].as_u64()
        ),
        (Some("percent"), Some(15))
    );
    assert_ne!(
        facts(&window)[0]["state"],
        "clear",
        "one ear alone is never sure of a price"
    );
    rig.until(end + 6_000);
    assert_eq!(facts(&window)[0]["state"], "not_checked");
}

#[test]
fn a_line_whose_end_was_lost_in_a_full_queue_ends_all_the_same() {
    let (mut rig, window) = Rig::with_call();
    rig.hear(1_300, "r1", so_far(1_100, &["We", "begin"]));
    rig.until(60_000);
    assert_eq!(
        window.lines()[0].1["state"],
        "moving",
        "nobody says that it is over"
    );
    let time = rig.time();
    rig.desk.missed(time, 0);
    rig.until(70_000);
    assert_eq!(window.lines()[0].1["state"], "moving", "nothing was lost");
    let time = rig.time();
    rig.desk.missed(time, 3);
    rig.until(70_000 + 2_000 + 1_500);
    let line = &window.lines()[0].1;
    assert_ne!(line["state"], "moving");
    assert_eq!(line["shown"]["text"], "We begin");
}

#[test]
fn it_sleeps_until_something_is_due() {
    let mut rig = Rig::new();
    assert_eq!(rig.desk.due(), None, "without a call it never wakes up");
    let window = rig.follow(0, "call", None);
    rig.record(100, "r1");
    rig.line(1_100, "Good morning");
    let due = rig.desk.due().expect("the line is open");
    assert!(due <= rig.time().steady_ms + 1_500);
    let before = window.count();
    rig.until(due - START - 1);
    assert_eq!(window.count(), before);
    rig.until(due - START);
    assert_eq!(window.kinds(before), ["line.settled"]);
}

#[test]
fn a_sleeping_computer_ends_what_was_open_and_the_recording_stands_still() {
    let (mut rig, window) = Rig::with_call();
    rig.hear(2_100, "r1", so_far(1_000, &["I", "can", "pay"]));
    rig.hear(2_200, "r1", ended(1_000, 2_000, "I can pay five"));
    rig.slept = 3_600_000;
    let before = window.count();
    rig.until(2_201);
    assert!(
        window.kinds(before).contains(&"line.settled".to_string()),
        "at once, not after another second"
    );
    let last = window.all().pop().expect("a message");
    assert!(
        last["at_ms"].as_u64().is_some_and(|at| at <= 2_200),
        "{}",
        last["at_ms"]
    );
}

#[test]
fn what_is_said_after_a_sleep_stands_where_the_recording_is() {
    let (mut rig, window) = Rig::with_call();
    rig.line(1_100, "Good morning");
    rig.until(5_000);
    rig.slept = 60_000;
    let before = window.count();
    rig.line(6_000, "I can pay five");
    let said = window.all().split_off(before);
    assert!(!said.is_empty());
    for message in said {
        let at = message["at_ms"].as_u64().expect("a place");
        assert!((5_000..=8_000).contains(&at), "{message}");
    }
}

// ---- the recordings

#[test]
fn a_new_recording_ends_the_call_before_it() {
    let (mut rig, window) = Rig::with_call();
    rig.line(1_100, "Good morning");
    rig.end(3_100);
    rig.record(3_200, "r2");
    assert_eq!(window.calls().len(), 2);
    let mut states = window.kinds(0);
    states.retain(|kind| !kind.contains('.'));
    assert_eq!(
        states,
        ["live", "after", "ended", "live"],
        "the first one is over before the second begins"
    );
    // What comes late for the first one is nobody's.
    let before = window.count();
    rig.hear(3_300, "r1", so_far(9_000, &["late"]));
    assert_eq!(window.count(), before);
    // And news of it, read before it ended, does not bring it back.
    let old = Recorded {
        elapsed_ms: 3_000,
        recording: "r1".into(),
        ..lock(&rig.app).news().expect("r2")
    };
    rig.end(3_400);
    let at = rig.time();
    let calls = window.calls();
    rig.desk.take(
        at,
        Order::Recorded(
            Some(old),
            Time {
                steady_ms: at.steady_ms - 1,
                ..at
            },
        ),
    );
    assert_eq!(window.calls(), calls);
}

#[test]
fn a_call_that_keeps_nothing_goes_to_no_relay_and_is_nowhere_once_it_is_over() {
    let mut rig = Rig::new();
    let window = rig.follow(0, "call", None);
    let name = "read-only:1";
    rig.begin(
        100,
        Recorded {
            keeps_nothing: true,
            ..recorded(name, "ar", Some("en"))
        },
    );
    assert_eq!(window.kinds(0), ["live"]);
    assert_eq!(window.state()["checks"], "off", "nobody checks it");
    rig.hear(1_300, name, so_far(1_100, &["Good"]));
    rig.hear(1_900, name, ended(1_100, 1_500, "Good morning"));
    rig.until(8_000);
    assert_eq!(window.lines()[0].1["heard"]["text"], "Good morning");
    assert_eq!(window.state()["checks"], "off");
    assert!(
        lock(&rig.far).calls.is_empty() && lock(&rig.far).got.is_empty(),
        "not one word leaves this computer"
    );

    let before = window.count();
    rig.end(9_000);
    let kinds = window.kinds(before);
    assert!(
        kinds.ends_with(&["ended".to_string(), "call.snapshot".to_string()]),
        "{kinds:?}"
    );
    assert!(!kinds.contains(&"after".to_string()), "{kinds:?}");
    assert!(window.lines().is_empty(), "the window lets go of it too");
    // What still comes of it is nobody's, and who comes later finds nothing.
    let over = window.count();
    rig.hear(9_100, name, so_far(8_900, &["late"]));
    let late = rig.follow(9_200, "late", None);
    rig.until(60_000);
    assert_eq!((window.count(), late.count()), (over, 0));

    // The next call is recorded: as every recording, with its relay and its time after the call.
    rig.record(70_000, "r1");
    assert_eq!(window.state()["checks"], "on");
    assert_eq!(lock(&rig.far).calls.len(), 1);
    rig.end(75_000);
    assert_eq!(window.state()["state"], "after");
}

#[test]
fn a_call_that_keeps_nothing_leaves_the_window_empty_however_it_ends() {
    let read_only = |name: &str| Recorded {
        keeps_nothing: true,
        ..recorded(name, "ar", Some("en"))
    };
    let with_a_line = || {
        let mut rig = Rig::new();
        let window = rig.follow(0, "call", None);
        rig.begin(100, read_only("read-only:1"));
        rig.hear(1_900, "read-only:1", ended(1_100, 1_500, "Good morning"));
        rig.until(4_000);
        assert_eq!(window.lines().len(), 1);
        (rig, window)
    };

    // The switch goes off in the middle of it.
    let (mut rig, window) = with_a_line();
    let at = rig.time();
    rig.desk.stop(at);
    assert!(window.lines().is_empty());

    // The next one begins at once: the old call is empty before it.
    let (mut rig, window) = with_a_line();
    rig.begin(5_000, read_only("read-only:2"));
    let kinds = window.kinds(0);
    assert_eq!(
        kinds[kinds.len() - 3..],
        ["ended", "call.snapshot", "live"],
        "{kinds:?}"
    );

    // A recorded call keeps its lines in the window.
    let (mut rig, window) = Rig::with_call();
    let before = window.count();
    rig.end(3_100);
    rig.until(60_000);
    assert!(!window.kinds(before).contains(&"call.snapshot".to_string()));
}

#[test]
fn a_recording_that_ended_does_not_go_on() {
    let (mut rig, window) = Rig::with_call();
    let news = lock(&rig.app).news();
    rig.end(3_100);
    let at = rig.time();
    rig.desk.take(at, Order::Recorded(news, at));
    rig.until(20_000);
    assert_eq!(window.kinds(0), ["live", "after", "ended"]);
}

#[test]
fn lost_news_is_asked_for() {
    let (mut rig, window) = Rig::with_call();
    // The app says nothing for a while, but it still records.
    rig.until(9_000);
    assert_eq!(lock(&rig.app).asked, 2, "every three seconds");
    assert_eq!(window.kinds(0), ["live"]);
    // It ended, and that news never came.
    lock(&rig.app).recording = None;
    rig.until(9_000 + SILENT_MS);
    assert_eq!(window.kinds(0), ["live", "after"]);
    // While a call takes over from a voice note the app can't say anything.
    let (mut rig, window) = Rig::with_call();
    lock(&rig.app).switching = true;
    rig.until(9_000);
    assert_eq!(window.kinds(0), ["live"]);
}

#[test]
fn a_call_that_ran_before_the_switch_went_on_is_left_alone() {
    let mut rig = Rig::new();
    let window = rig.follow(0, "call", None);
    rig.record(0, "r1");
    let (mut rig, late) = {
        let mut fresh = Rig::new();
        let late = fresh.follow(0, "call", None);
        fresh.app = rig.app.clone();
        (fresh, late)
    };
    assert_eq!(window.kinds(0), ["live"]);
    lock(&rig.app).now = 60_000;
    rig.news(60_000);
    rig.news(61_000);
    assert_eq!(late.count(), 0);
    rig.end(62_000);
    assert_eq!(late.count(), 0);
    rig.record(63_000, "r2");
    assert_eq!(late.kinds(0), ["live"], "the next call has its record");
}

#[test]
fn the_last_words_and_results_have_their_time() {
    // Without a relay it ends when every line is done, but not before the last words can have come.
    for open in [false, true] {
        let mut rig = Rig::new();
        rig.desk = Desk::new(Arc::new(|_| Box::new(Unreachable)), Box::new(|| None), wall);
        let window = rig.follow(0, "call", None);
        rig.record(100, "r1");
        if open {
            rig.hear(3_000, "r1", so_far(2_000, &["Until", "tomorrow"]));
        }
        rig.end(3_100);
        rig.hear(3_300, "r1", ended(2_000, 2_900, "Until tomorrow"));
        rig.until(3_100 + LAST_WORDS_MS - 1);
        assert_ne!(window.state()["state"], "ended");
        rig.until(3_100 + LAST_RESULTS_MS);
        assert_eq!(window.state()["state"], "ended");
        assert_eq!(window.lines().len(), 1);
        assert_eq!(
            window.lines()[0].1["shown"]["text"],
            "Until tomorrow",
            "said before the end, heard after it"
        );
    }
    // A relay that is there may still send something.
    let (mut rig, window) = Rig::with_call();
    rig.end(3_100);
    rig.until(3_100 + LAST_RESULTS_MS - 1);
    assert_eq!(window.state()["state"], "after");
    rig.until(3_100 + LAST_RESULTS_MS);
    assert_eq!(window.state()["state"], "ended");
}

// ---- the windows

#[test]
fn a_late_window_gets_what_it_missed_and_then_everything_once() {
    let (mut rig, first) = Rig::with_call();
    let mut late = Vec::new();
    for k in 0..6_u64 {
        let start = 1_100 + k * 4_000;
        // In the middle of a line, and between two.
        for (part, at) in [start + 500, start + 3_000].into_iter().enumerate() {
            if part == 1 {
                rig.line(start, "I can pay fifteen percent now");
            }
            rig.until(at);
            let last = lock(&first.seen).last;
            for from in [None, Some(1), Some(last), Some(last + 1)] {
                // The one that has everything already starts with an empty copy: it says where it goes on.
                let window = Window::default();
                if let Some(from) = from {
                    let mut seen = lock(&window.seen);
                    (seen.call, seen.last) = (first.calls()[0].clone(), from - 1);
                }
                let label = format!("window-{}", late.len());
                rig.put(
                    at,
                    Order::Follow {
                        label,
                        from,
                        lines: None,
                        reader: Box::new(window.clone()),
                    },
                );
                let got = window.count();
                assert_eq!(
                    got as u64,
                    from.map_or(1, |from| last + 1 - from),
                    "{from:?}: everything from there on, or one snapshot"
                );
                late.push((from, window));
            }
        }
    }
    rig.end(26_000);
    rig.until(60_000);
    let last = lock(&first.seen).last;
    let whole = first.lines();
    assert_eq!(whole.len(), 6);
    for (from, window) in late {
        // `Window` itself fails on every gap and every repeat.
        assert_eq!(lock(&window.seen).last, last, "{from:?}");
        if matches!(from, None | Some(1)) {
            assert_eq!(window.lines(), whole, "{from:?}");
        }
    }
}

#[test]
fn a_number_of_another_call_brings_the_whole_call() {
    let (mut rig, _first) = Rig::with_call();
    rig.line(1_100, "Good morning");
    let window = rig.follow(4_000, "late", Some(912));
    assert_eq!(window.kinds(0), ["call.snapshot"]);
    assert_eq!(window.lines().len(), 1);
}

#[test]
fn a_window_that_is_gone_is_dropped_and_the_others_go_on() {
    let (mut rig, first) = Rig::with_call();
    let second = rig.follow(500, "call-bar", None);
    assert_eq!(rig.desk.readers.len(), 2);
    let had = second.count();
    second.gone.store(true, Ordering::SeqCst);
    rig.line(1_100, "Good morning");
    assert_eq!(rig.desk.readers.len(), 1);
    second.gone.store(false, Ordering::SeqCst);
    rig.line(3_100, "Good afternoon");
    assert_eq!(second.count(), had, "it has to ask again");
    assert_eq!(first.lines().len(), 2);
    // One that is gone before it got everything is not kept either.
    let third = Window::default();
    third.gone.store(true, Ordering::SeqCst);
    rig.put(
        6_000,
        Order::Follow {
            label: "third".into(),
            from: None,
            lines: None,
            reader: Box::new(third),
        },
    );
    assert_eq!(rig.desk.readers.len(), 1);
}

#[test]
fn a_page_that_was_loaded_again_takes_the_place_of_the_old_one() {
    let (mut rig, old) = Rig::with_call();
    rig.line(1_100, "Good morning");
    let last = lock(&old.seen).last;
    let new = Window::default();
    {
        let mut seen = lock(&new.seen);
        (seen.call, seen.last) = (old.calls()[0].clone(), last - 2);
    }
    rig.put(
        3_000,
        Order::Follow {
            label: "call".into(),
            from: Some(last - 1),
            lines: None,
            reader: Box::new(new.clone()),
        },
    );
    let had = old.count();
    rig.line(3_100, "Good afternoon");
    assert_eq!(old.count(), had, "nothing comes twice into one window");
    assert_eq!(
        lock(&new.seen).last,
        lock(&rig.far)
            .got
            .iter()
            .filter_map(|got| got["seq"].as_u64())
            .max()
            .expect("numbers")
    );
}

#[test]
fn a_call_that_is_over_stays_for_a_late_window_and_then_goes() {
    let (mut rig, window) = Rig::with_call();
    rig.line(1_100, "Good morning");
    rig.end(3_100);
    rig.until(30_000);
    assert_eq!(window.state()["state"], "ended");
    let late = rig.follow(60_000, "late", None);
    assert_eq!(late.lines(), window.lines());
    // As long as one of them is there it stays.
    late.gone.store(true, Ordering::SeqCst);
    rig.until(3_100 + 2 * KEPT_MS);
    assert!(rig.desk.call.is_some());
    window.gone.store(true, Ordering::SeqCst);
    rig.until(3_100 + 4 * KEPT_MS);
    assert!(rig.desk.call.is_none());
    assert_eq!(rig.desk.due(), None, "and it sleeps for good");
}

#[test]
fn when_the_switch_goes_off_the_call_has_its_last_message() {
    let (mut rig, window) = Rig::with_call();
    rig.line(1_100, "Good morning");
    rig.put(2_000, Order::Stop);
    assert_eq!(window.state()["state"], "ended");
    let had = window.count();
    rig.line(3_100, "Nobody hears this");
    assert_eq!(window.count(), had);
    assert_eq!(rig.desk.due(), None);
}

// ---- what stays after the call

/// What the desk hands over at the end of every call: the recording, and the lines as a late window would paint them.
type Kept = Arc<Mutex<Vec<(String, Vec<(String, Value)>)>>>;

fn keeps(rig: Rig) -> (Rig, Kept) {
    let kept = Kept::default();
    let to = kept.clone();
    let keep = move |last: Last| {
        assert_eq!(last.contract, madad_record::CONTRACT);
        let window = Window::default();
        assert!(last.parts.iter().all(|part| window.give(part)));
        lock(&to).push((last.recording.to_string(), window.lines()));
    };
    let desk = rig.desk.keeps(Box::new(keep));
    (Rig { desk, ..rig }, kept)
}

#[test]
fn a_call_that_is_over_leaves_its_lines_once_as_the_window_has_them() {
    let (rig, window) = Rig::with_call();
    let (mut rig, kept) = keeps(rig);
    rig.line(1_100, "Good morning to all of you");
    rig.line(4_100, "We can begin now");
    rig.end(6_100);
    assert!(
        lock(&kept).is_empty(),
        "the last words can still change them"
    );
    rig.until(30_000);
    assert_eq!(window.state()["state"], "ended");
    let lines = window.lines();
    assert_eq!(lines.len(), 2);
    assert_eq!(*lock(&kept), [("r1".to_string(), lines)]);
    // Not a second time, however long the call stays for a late window, nor when the switch goes off.
    rig.until(6_100 + KEPT_MS + 60_000);
    rig.put(6_100 + KEPT_MS + 61_000, Order::Stop);
    assert_eq!(lock(&kept).len(), 1);
}

#[test]
fn a_new_recording_leaves_the_lines_of_the_call_before_it() {
    let (rig, _window) = Rig::with_call();
    let (mut rig, kept) = keeps(rig);
    rig.line(1_100, "Good morning");
    rig.record(3_100, "r2");
    let kept = lock(&kept);
    assert_eq!(kept.len(), 1);
    assert_eq!((kept[0].0.as_str(), kept[0].1.len()), ("r1", 1));
}

#[test]
fn when_the_switch_goes_off_no_lines_stay() {
    let (rig, window) = Rig::with_call();
    let (mut rig, kept) = keeps(rig);
    rig.line(1_100, "Good morning");
    rig.put(3_000, Order::Stop);
    assert_eq!(window.state()["state"], "ended");
    assert!(lock(&kept).is_empty());
}

#[test]
fn a_call_that_keeps_nothing_hands_over_no_lines() {
    let (mut rig, kept) = keeps(Rig::new());
    let window = rig.follow(0, "call", None);
    rig.begin(
        100,
        Recorded {
            keeps_nothing: true,
            ..recorded("read-only:1", "ar", Some("en"))
        },
    );
    rig.hear(1_900, "read-only:1", ended(1_100, 1_500, "Good morning"));
    rig.until(4_000);
    assert_eq!(window.lines().len(), 1);
    rig.end(5_000);
    rig.until(60_000);
    assert!(lock(&kept).is_empty());
    // The recorded one after it does.
    rig.record(70_000, "r1");
    rig.line(71_100, "Good morning");
    rig.end(75_000);
    rig.until(100_000);
    assert_eq!(lock(&kept).len(), 1);
}

#[test]
fn half_a_call_never_stands_for_the_whole_one() {
    let (rig, window) = Rig::with_call();
    let (mut rig, kept) = keeps(rig);
    rig.line(1_100, "Good morning");
    lock(&rig.far).breaks_on = Some(("Poison".into(), 1));
    rig.line(3_100, "Poison is the first word here");
    rig.line(6_100, "And we go on");
    rig.end(8_100);
    rig.until(30_000);
    assert_eq!((window.calls().len(), window.lines().len()), (2, 1));
    assert!(lock(&kept).is_empty());
}

// ---- the user and the relay

#[test]
fn what_the_user_does_counts_once_and_only_for_this_call() {
    let (mut rig, window) = Rig::with_call();
    let call = window.calls()[0].clone();
    rig.put(
        1_000,
        command("c_other", "k-1", "level.set", json!({"level": "captions"})),
    );
    assert_eq!(window.state()["level"], "needed");
    rig.put(
        1_100,
        command(&call, "k-2", "level.set", json!({"level": "every_line"})),
    );
    rig.put(
        1_200,
        command(&call, "k-2", "level.set", json!({"level": "captions"})),
    );
    assert_eq!(window.state()["level"], "every_line");
    // What the app says about the recording later does not take it back.
    rig.change(2_100, |now| now.paused = true);
    assert_eq!(
        (&window.state()["level"], &window.state()["state"]),
        (&json!("every_line"), &json!("paused"))
    );
}

#[test]
fn the_relay_gets_everything_in_order_and_its_results_come_back() {
    let (mut rig, window) = Rig::with_call();
    assert_eq!(window.kinds(0), ["live"], "the checks were never paused");
    rig.line(1_100, "I can pay fifteen percent now");
    let got = lock(&rig.far).got.clone();
    let place = got
        .iter()
        .position(|got| got["job"]["do"] == "second_ear")
        .expect("the second ear is asked");
    let before = got[..place]
        .iter()
        .rev()
        .find(|got| got["job"].is_null())
        .expect("a message");
    assert_eq!(
        before["type"], "line.final",
        "behind the message of the line, before any other"
    );
    assert_eq!(got[place]["at_ms"], before["at_ms"]);
    let job = got[place]["job"]["data"].clone();

    let mut facts = job["facts"].clone();
    (facts[0]["state"], facts[0]["ears"]) = (json!("clear"), json!(2));
    facts[0]["readings"][0]["ears"] = json!(2);
    let shown = json!({"text": job["heard"], "from": "ear1"});
    let data = json!({"line_id": job["line_id"], "made_from": job["heard"], "shown": shown, "ears": 2, "ear2": {"ms": 900, "agrees": true}, "facts": facts});
    let result = json!({"in": "settled", "data": data}).to_string();
    let call = lock(&rig.far).calls[0].clone();
    let before = window.count();
    rig.put(
        2_700,
        Order::Relay {
            call: "c_other".into(),
            says: FromRelay::Result(result.clone()),
        },
    );
    assert_eq!(window.count(), before, "another call's result");
    rig.put(
        2_800,
        Order::Relay {
            call: call.clone(),
            says: FromRelay::Result(result),
        },
    );
    assert_eq!(window.kinds(before)[0], "line.settled");
    assert_eq!(window.lines()[0].1["facts"][0]["state"], "clear");

    // It is lost: known with the next thing that is given to it. It says itself when it is there again.
    lock(&rig.far).is_away = true;
    rig.line(4_100, "Good morning");
    assert_eq!(window.state()["checks"], "paused");
    lock(&rig.far).is_away = false;
    rig.put(
        6_000,
        Order::Relay {
            call,
            says: FromRelay::Is(Relay::On),
        },
    );
    assert_eq!(window.state()["checks"], "on");
    // The relay has every message the window has, in the same order.
    let far: Vec<u64> = lock(&rig.far)
        .got
        .iter()
        .filter_map(|got| got["seq"].as_u64())
        .collect();
    assert_eq!(far, (1..=lock(&window.seen).last).collect::<Vec<_>>());
}

/// What our user said of the two people goes along with a line that is translated, also in a record that began again, and with no line of
/// another recording. What is said later of our user alone leaves the other person as they are known.
#[test]
fn a_line_that_is_translated_says_how_the_two_are_spoken_to() {
    let form = |form: &str| serde_json::from_value(json!({"me": form})).expect("a form");
    let sara = |me: &str| serde_json::from_value::<SpokenTo>(json!({"file_id": "p_1", "me": me, "people": [{"name": "Sara", "spoken_to_as": "her"}]})).expect("two people");
    let forms = |rig: &Rig| {
        let got = lock(&rig.far).got.clone();
        let job = got.iter().rev().find(|got| got["job"]["do"] == "translate").expect("a line to translate")["job"]["data"].clone();
        (job["said_by"].clone(), job["said_to"].clone())
    };
    let (mut rig, window) = Rig::with_call();
    let call = window.calls()[0].clone();
    rig.line(1_100, "Good morning everybody");
    rig.until(3_000);
    assert_eq!(forms(&rig), (Value::Null, Value::Null), "nobody has said it");
    rig.put(3_000, command(&call, "k-1", "file.pick", json!({"file_id": "p_1"})));
    rig.put(3_100, Order::SpokenTo { recording: "r1".into(), said: sara("him") });
    rig.put(3_200, Order::SpokenTo { recording: "r0".into(), said: form("her") });
    rig.line(4_100, "We send it on Monday");
    rig.until(6_000);
    assert_eq!(forms(&rig), (json!("her"), json!("him")));
    rig.put(6_100, Order::SpokenTo { recording: "r1".into(), said: form("her") });
    // The record breaks, and the new one knows it too.
    lock(&rig.far).breaks_on = Some(("Poison".into(), 1));
    rig.line(7_100, "Poison");
    rig.line(9_100, "And we go on");
    rig.until(12_000);
    assert!(window.calls().len() > 1, "it began again");
    assert_eq!(forms(&rig), (json!("her"), json!("her")));
}

/// The relay knows only the call's name, so it asks for the call and not for a page. What it gets is what a late window gets.
#[test]
fn a_web_page_gets_the_whole_call_as_it_is_now() {
    let (mut rig, window) = Rig::with_call();
    rig.line(1_100, "I can pay fifteen percent now");
    rig.line(3_100, "Good morning");
    let call = lock(&rig.far).calls[0].clone();
    // What the lines still say by themselves comes first. From here on the time stands still.
    rig.until(10_000);
    let (before, got) = (window.count(), lock(&rig.far).got.len());
    for call in ["c_other".into(), call] {
        let says = FromRelay::Whole;
        rig.put(10_000, Order::Relay { call, says });
    }
    let whole = lock(&rig.far).whole.clone();
    assert_eq!(whole.len(), 1, "another call's page gets nothing");
    let late = rig.follow(10_000, "side", None);
    let of = |parts: &[Value]| -> Vec<[Value; 3]> {
        let one = |part: &Value| ["type", "seq", "data"].map(|field| part[field].clone());
        parts.iter().map(one).collect()
    };
    assert_eq!(of(&whole[0]), of(&late.all()), "as a window that comes late");
    assert_eq!(
        whole[0][0]["data"]["lines"].as_array().map(Vec::len),
        Some(2)
    );
    // It is no message of the call: the windows hear nothing of it, and no number is used.
    assert_eq!((window.count(), lock(&rig.far).got.len()), (before, got));
}

/// A deal as the relay makes it: one price with our user's yes. The other side's is still missing.
fn deal(version: u64, price: u64) -> FromRelay {
    let proof = json!([{"kind": "user", "text": "I said it", "at": wall(), "said_by": "me"}]);
    let offer = json!({"value": {"kind": "amount", "value": price, "unit": "SAR"}, "by": "them", "state": "yes_me", "proof": proof});
    let topic = json!({"id": "t-1", "names": {"en": "Point", "ar": "نقطة", "ur": "نکتہ"}});
    let item = json!({"state": "waiting_them", "items": [{"id": "ag-1", "version": version, "topic": topic, "offer": offer}]});
    FromRelay::Result(json!({"in": "agreed", "data": {"made_from": [], "item": item}}).to_string())
}

#[test]
fn a_relay_that_takes_part_again_gets_the_last_deal_right_behind_the_state() {
    let (mut rig, window) = Rig::with_call();
    let call = lock(&rig.far).calls[0].clone();
    let says = |says| Order::Relay {
        call: call.clone(),
        says,
    };
    // What the relay got since `from`: a state in short, a deal with its version, a job.
    let got = |rig: &Rig, from: usize| -> Vec<String> {
        let name = |got: &Value| match got["type"].as_str() {
            Some("call.state") => {
                let state = ["state", "checks", "captions"].map(|name| &got["data"][name]);
                let [state, checks, captions] = state;
                format!("{state}, checks {checks}, captions {captions}").replace('"', "")
            }
            Some("agreed.changed") => format!("deal {}", got["data"]["items"][0]["version"]),
            Some(other) => other.to_string(),
            None => "job".to_string(),
        };
        lock(&rig.far).got[from..].iter().map(name).collect()
    };
    // Only its states and deals.
    let states = |rig: &Rig, from: usize| -> Vec<String> {
        let mut got = got(rig, from);
        got.retain(|got| got.contains("checks") || got.starts_with("deal"));
        got
    };
    let count = |rig: &Rig| lock(&rig.far).got.len();
    rig.line(1_100, "I can pay fifteen percent now");
    rig.put(2_400, says(deal(1, 4_000)));

    // It was away for a moment and still knows the call. What is open is asked behind the deal.
    rig.put(2_500, says(FromRelay::Is(Relay::Away)));
    let from = count(&rig);
    rig.put(2_600, says(FromRelay::Is(Relay::On)));
    let back = "live, checks on, captions on";
    assert_eq!(got(&rig, from)[..3], [back, "deal 1", "job"]);

    // It is lost, and our user says by hand that the other side said yes: a version it never heard of. Then it is there
    // again, and knows nothing of the call.
    lock(&rig.far).is_away = true;
    rig.line(4_100, "Good morning");
    rig.put(
        6_000,
        command(&call, "k-1", "agreed.they_said_yes", json!({})),
    );
    lock(&rig.far).is_away = false;
    let from = count(&rig);
    rig.put(6_500, says(FromRelay::Is(Relay::New)));
    let new = got(&rig, from);
    let state = new.iter().position(|got| got == back).expect("a state");
    assert_eq!(new[state + 1], "deal 2");
    assert!(!new[..state].contains(&"job".to_string()));

    // Without captions there is nothing to check, so the link lets everything go but the state. The deal waits for them.
    let from = count(&rig);
    rig.change(8_000, |change| change.captions = Captions::Off);
    rig.put(8_100, says(FromRelay::Is(Relay::Away)));
    rig.put(8_200, says(FromRelay::Is(Relay::New)));
    rig.change(8_300, |change| change.captions = Captions::Reconnecting);
    assert_eq!(
        states(&rig, from),
        [
            "live, checks on, captions off",
            "live, checks paused, captions off",
            "live, checks on, captions off",
            "live, checks on, captions reconnecting",
            "deal 2"
        ]
    );

    // Every other change of the call brings no deal.
    let from = count(&rig);
    rig.change(8_400, |change| change.captions = Captions::On);
    rig.change(8_500, |change| change.paused = true);
    rig.end(8_600);
    let after = "after, checks on, captions off";
    let paused = "paused, checks on, captions on";
    assert_eq!(states(&rig, from), [back, paused, after]);

    // After the recording the agreement still comes (contract, section 6), though there are no captions any more.
    let from = count(&rig);
    rig.put(8_700, says(FromRelay::Is(Relay::Away)));
    rig.put(8_800, says(FromRelay::Is(Relay::New)));
    let away = "after, checks paused, captions off";
    assert_eq!(states(&rig, from), [away, after, "deal 2"]);

    // It is the message the window has, and no window gets it twice.
    let deals = |all: Vec<Value>| -> Vec<Value> {
        let mut deals = all;
        deals.retain(|message| message["type"] == "agreed.changed");
        deals
    };
    let (seen, far) = (deals(window.all()), deals(lock(&rig.far).got.clone()));
    assert_eq!(seen.len(), 2);
    let again = [0, 0, 1, 1, 1, 1].map(|k: usize| seen[k].clone());
    assert_eq!(far, again);
}

// ---- when it breaks

#[test]
fn a_record_that_breaks_begins_again_as_a_new_call_without_the_lines_that_had_begun() {
    // It breaks on the words themselves, or on words it sent a little later by itself.
    for text in [
        "Poison is the first word here",
        "Here is the Poison of this test",
    ] {
        let (mut rig, window) = Rig::with_call();
        let first = window.calls()[0].clone();
        rig.put(
            500,
            command(&first, "k-1", "level.set", json!({"level": "every_line"})),
        );
        rig.put(
            600,
            command(&first, "k-2", "file.pick", json!({"file_id": "p_1"})),
        );
        rig.line(1_100, "Good morning");
        lock(&rig.far).breaks_on = Some(("Poison".into(), u32::MAX));
        // Our user talks at the same time. Their line had begun too.
        let mine = |words: &[&str]| {
            input(
                "words",
                json!({"side": "me", "ear_line": 3_000, "start_ms": 3_000, "fixed": words, "lang": "ar"}),
            )
        };
        rig.hear(3_050, "r1", mine(&["One"]));
        rig.line(3_100, text);
        assert_eq!(
            window.calls().len(),
            2,
            "one break for the whole line: {text}"
        );
        let state = window.state();
        assert_eq!(
            (&state["state"], &state["captions"], &state["level"]),
            (&json!("live"), &json!("on"), &json!("every_line"))
        );
        assert_eq!(state["file_id"], "p_1", "the same person as before");
        rig.hear(5_000, "r1", mine(&["One", "two"]));
        rig.line(6_100, "And we go on");
        let lines = window.lines();
        assert_eq!(lines.len(), 1, "the window started empty");
        assert_eq!(
            (lines[0].0.as_str(), &lines[0].1["shown"]["text"]),
            ("them-1", &json!("And we go on"))
        );
        assert_eq!(
            lock(&rig.far).calls.len(),
            2,
            "the relay has a new call too"
        );
        assert_ne!(window.calls()[1], first);
        // A late answer for the record that is gone changes nothing.
        let before = window.count();
        rig.until(8_200);
        assert!(!window.kinds(before).contains(&"live".to_string()));
        let before = window.count();
        rig.put(
            8_200,
            Order::Relay {
                call: first.into(),
                says: FromRelay::Is(Relay::Away),
            },
        );
        assert_eq!(window.count(), before);
    }
}

/// The relay says it once in a call, and would not say it again to the record that comes after the broken one.
#[test]
fn a_record_that_begins_again_knows_that_the_answers_are_used_up() {
    let (mut rig, window) = Rig::with_call();
    let used_up = json!({"in": "sentences", "data": {"state": "off", "why": "used_up"}}).to_string();
    let call = window.calls()[0].clone();
    rig.put(
        500,
        Order::Relay {
            call: call.into(),
            says: FromRelay::Result(used_up),
        },
    );
    let says = |state: Value| (state["sentences"].clone(), state["sentences_why"].clone());
    assert_eq!(says(window.state()), (json!("off"), json!("used_up")));
    lock(&rig.far).breaks_on = Some(("Poison".into(), 1));
    rig.line(3_100, "Poison is the first word here");
    assert_eq!(window.calls().len(), 2);
    assert_eq!(says(window.state()), (json!("off"), json!("used_up")));
    // The next recording is another call and has its own.
    rig.end(5_000);
    rig.record(60_000, "r2");
    assert_eq!(says(window.state()), (json!(null), json!(null)));
}

/// It is told once in a call: the record that comes after a broken one has it from the same moment, and the next call does not.
#[test]
fn a_record_that_begins_again_knows_from_when_on_a_simpler_translator_goes_on() {
    let (mut rig, window) = Rig::with_call();
    let used_up = json!({"in": "translator", "data": {"state": "used_up"}}).to_string();
    let call = window.calls()[0].clone();
    rig.put(
        500,
        Order::Relay {
            call: call.into(),
            says: FromRelay::Result(used_up),
        },
    );
    let from = window.state()["translator_used_up_ms"].clone();
    assert!(from.is_u64(), "{from}");
    lock(&rig.far).breaks_on = Some(("Poison".into(), 1));
    rig.line(3_100, "Poison is the first word here");
    assert_eq!(window.calls().len(), 2);
    assert_eq!(window.state()["translator_used_up_ms"], from);
    // The first one is there again: the new record takes the word of the old one back too.
    let call = window.calls()[1].clone();
    rig.put(
        4_800,
        Order::Relay {
            call: call.into(),
            says: FromRelay::Result(json!({"in": "translator", "data": {"state": "on"}}).to_string()),
        },
    );
    assert_eq!(window.state()["translator_used_up_ms"], json!(null));
    rig.end(5_000);
    rig.record(60_000, "r2");
    assert_eq!(window.state()["translator_used_up_ms"], json!(null));
}

#[test]
fn after_too_many_breaks_the_window_is_told_that_there_are_no_captions() {
    let (mut rig, window) = Rig::with_call();
    lock(&rig.far).breaks_on = Some(("poison".into(), u32::MAX));
    for k in 0..=u64::from(BEGINNINGS) {
        assert_eq!(window.state()["captions"], "on", "{k}");
        rig.line(1_100 + k * 2_000, "poison");
    }
    assert_eq!(window.calls().len(), 2 + BEGINNINGS as usize);
    assert_eq!(
        (&window.state()["captions"], &window.state()["state"]),
        (&json!("off"), &json!("live"))
    );
    let before = window.count();
    rig.line(20_000, "These words are in no record");
    assert_eq!(window.count(), before);
    // It still says what the recording does.
    rig.change(22_000, |now| now.paused = true);
    assert_eq!(window.state()["state"], "paused");
    rig.end(23_000);
    // The next recording has captions again.
    rig.record(24_000, "r2");
    assert_eq!(window.state()["captions"], "on");
}

#[test]
fn a_record_that_can_not_even_begin_leaves_everything_else_alone() {
    let mut rig = Rig::new();
    let window = rig.follow(0, "call", None);
    lock(&rig.far).breaks_on = Some(("call.state".into(), u32::MAX));
    rig.record(100, "r1");
    assert_eq!(
        lock(&rig.far).calls.len(),
        2 + BEGINNINGS as usize,
        "it stops trying"
    );
    rig.line(1_100, "Good morning");
    rig.change(3_100, |now| now.paused = true);
    let late = rig.follow(3_200, "late", None);
    rig.end(4_100);
    rig.until(60_000);
    assert_eq!((window.count(), late.count()), (0, 0));
    lock(&rig.far).breaks_on = None;
    rig.record(61_000, "r2");
    assert_eq!(
        (window.kinds(0), late.kinds(0)),
        (vec!["live".into()], vec!["live".into()])
    );
}

#[test]
fn a_break_after_the_end_leaves_the_windows_what_they_have() {
    let (mut rig, window) = Rig::with_call();
    rig.line(1_100, "Good morning");
    lock(&rig.far).breaks_on = Some(("ended".into(), 1));
    rig.end(3_100);
    rig.until(60_000);
    assert_eq!((window.calls().len(), window.lines().len()), (1, 1));
    assert_eq!(window.state()["state"], "after");
}

// ---- the queue and the thread

fn words(k: u64) -> Order {
    Order::Heard(Told {
        recording: "r1".into(),
        input: so_far(k, &["Good"]),
    })
}

#[test]
fn a_full_queue_drops_words_and_nothing_else_and_nobody_waits() {
    let (door, orders) = queue();
    for k in 0..MOST_WAITING as u64 + 5 {
        assert!(door.put(words(k)));
    }
    assert!(door.put(Order::Stop));
    assert_eq!((orders.dropped(), orders.dropped()), (5, 0));
    let mut next = 0;
    while let Next::Order(order) = orders.next(Some(Duration::from_millis(1))) {
        match order {
            Order::Heard(told) => {
                assert_eq!(line_of(&told.input), Some(next), "in the order they came");
                next += 1;
            }
            Order::Stop => assert_eq!(next, MOST_WAITING as u64),
            _ => unreachable!("nothing else was put in"),
        }
    }
    // Room again.
    assert!(door.put(words(1)));
    assert_eq!(orders.dropped(), 0);
    // Without a worker everything is dropped, however much comes: one that broke may still hold its end.
    orders.shutter()();
    assert!(!door.put(words(1)) && !door.put(Order::Stop));
    let (door, orders) = queue();
    drop(orders);
    assert!((0..MOST_WAITING as u64 * 2).all(|k| !door.put(words(k))));
}

/// The real thread on the real clock: a window follows, and a recording begins.
fn real(reader: Box<dyn Reader>) -> (Door, Arc<Mutex<App>>, Instant) {
    let app = Arc::<Mutex<App>>::default();
    let (asks, base) = (app.clone(), Instant::now());
    let desk = Desk::new(
        Arc::new(|_| Box::new(Unreachable)),
        Box::new(move || Some(lock(&asks).news())),
        wall,
    );
    let door = start(desk, move || real_time(base)).expect("a thread");
    door.put(Order::Follow {
        label: "call".into(),
        from: None,
        lines: None,
        reader,
    });
    let recording = recorded("r1", "en", None);
    lock(&app).recording = Some(recording.clone());
    door.put(Order::Recorded(Some(recording), real_time(base)));
    (door, app, base)
}

fn real_time(base: Instant) -> Time {
    Time::of(Reading {
        awake_ns: START * 1_000_000 + base.elapsed().as_nanos() as u64,
        asleep_ns: 0,
    })
}

fn wait_for(what: &str, mut is_so: impl FnMut() -> bool) {
    let from = Instant::now();
    while !is_so() {
        assert!(
            from.elapsed() < Duration::from_secs(60),
            "{what} did not come"
        );
        std::thread::sleep(Duration::from_millis(5));
    }
}

#[test]
fn ten_times_as_many_words_as_two_people_can_say_all_arrive_in_order() {
    const LINES: u64 = 150;
    let window = Window::default();
    let (door, app, base) = real(Box::new(window.clone()));
    // A line of ten words every 20 ms: thirty people talk at the same time.
    let text = "we will send the new plan to all of you";
    let said: Vec<&str> = text.split(' ').collect();
    let mut longest = Duration::ZERO;
    for line in 1..=LINES {
        let before = Instant::now();
        for k in 1..=said.len() {
            door.put(Order::Heard(Told {
                recording: "r1".into(),
                input: so_far(line, &said[..k]),
            }));
        }
        door.put(Order::Heard(Told {
            recording: "r1".into(),
            input: ended(line, line + 1, text),
        }));
        longest = longest.max(before.elapsed());
        std::thread::sleep(Duration::from_millis(20));
    }
    let all = || window.lines();
    wait_for("every line", || {
        all().len() as u64 == LINES && all().iter().all(|(_, line)| line["state"] != "moving")
    });
    assert!(all().iter().all(|(_, line)| line["shown"]["text"] == text));
    // The one who puts them in was never held up by the worker (a window that is slow, a record that is long).
    assert!(longest < Duration::from_secs(1), "{longest:?}");
    lock(&app).recording = None;
    door.put(Order::Recorded(None, real_time(base)));
    wait_for("the end", || window.state()["state"] == "ended");
    door.put(Order::Stop);
    wait_for("the end of the thread", || !door.put(Order::Stop));
}

#[test]
fn a_worker_that_is_held_up_holds_up_nobody() {
    /// A window that does not answer until it is let go.
    struct Slow(Mutex<std::sync::mpsc::Receiver<()>>);
    impl Reader for Slow {
        fn is_there(&self) -> bool {
            true
        }
        fn give(&self, _message: &Message) -> bool {
            lock(&self.0).recv().is_ok()
        }
    }
    let (go, waits) = channel();
    let (door, ..) = real(Box::new(Slow(Mutex::new(waits))));
    let before = Instant::now();
    for k in 0..MOST_WAITING as u64 * 3 {
        assert!(door.put(words(k)));
    }
    assert!(
        before.elapsed() < Duration::from_secs(20),
        "a few microseconds each"
    );
    drop(go);
    door.put(Order::Stop);
    wait_for("the end of the thread", || !door.put(Order::Stop));
}

#[test]
fn a_worker_that_breaks_itself_takes_nobody_with_it() {
    struct Breaks;
    impl Reader for Breaks {
        fn is_there(&self) -> bool {
            true
        }
        fn give(&self, _message: &Message) -> bool {
            panic!("the words of a call")
        }
    }
    let (door, ..) = real(Box::new(Breaks));
    wait_for("the end of the worker", || !door.put(words(1)));
}

// ---- anything, in any order

/// Numbers that look thrown, and are the same in every run.
struct Dice(u64);

impl Dice {
    fn throw(&mut self, sides: u64) -> u64 {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        self.0 % sides
    }

    fn one<T: Copy>(&mut self, of: &[T]) -> T {
        of[self.throw(of.len() as u64) as usize]
    }
}

/// Ear 1 of a pretend call: at most one open line of each side.
#[derive(Default)]
struct Ear {
    newest: u64,
    open: [Option<(u64, u64, Vec<&'static str>)>; 2],
}

impl Ear {
    /// The next thing it says. `None`: it lost the end of a line.
    fn next(&mut self, dice: &mut Dice, now: u64) -> Option<Input> {
        const SAID: [&str; 12] = [
            "we", "can", "pay", "fifteen", "percent", "not", "today", "the", "price", "is", "yes",
            "tomorrow",
        ];
        let k = dice.throw(2) as usize;
        let side = ["me", "them"][k];
        let is_over = self.open[k].is_some() && dice.throw(5) == 0;
        if is_over {
            let (line, start, words) = self.open[k].take()?;
            let of = json!({"side": side, "ear_line": line, "start_ms": start, "end_ms": now.max(start + 1), "text": words.join(" "), "lang": "en"});
            return match dice.throw(5) {
                0 => None,
                1 => Some(input(
                    "gone",
                    json!({"side": side, "ear_line": line, "reason": "echo"}),
                )),
                _ => Some(input("end", of)),
            };
        }
        let newest = &mut self.newest;
        let (line, start, words) = self.open[k].get_or_insert_with(|| {
            *newest += 1;
            (*newest, now, Vec::new())
        });
        words.push(dice.one(&SAID));
        let (fixed, moving) = words.split_at(words.len() - 1);
        Some(input(
            "words",
            json!({"side": side, "ear_line": line, "start_ms": start, "fixed": fixed, "moving": moving, "lang": "en"}),
        ))
    }
}

/// What the relay says about one of its last jobs, also of the call before: a result, that nobody can do it, a doubt that
/// nobody ever ends, or something that can't be read.
fn answer(far: &Far, dice: &mut Dice) -> Option<(Arc<str>, FromRelay)> {
    let jobs = far.got.iter().rev().map(|got| &got["job"]);
    let job = jobs
        .filter(|job| job.is_object())
        .nth(dice.throw(3) as usize)?;
    let (data, is_done) = (&job["data"], dice.throw(2) == 0);
    let line = &data["line_id"];
    let result = match job["do"].as_str()? {
        "second_ear" if is_done => {
            let (heard, mut facts) = (&data["heard"], data["facts"].clone());
            for fact in facts.as_array_mut()? {
                (fact["state"], fact["ears"]) = (json!(dice.one(&["clear", "checking"])), json!(2));
            }
            json!({"in": "settled", "data": {"line_id": line, "made_from": heard, "shown": {"text": heard, "from": "ear1"},
                "ears": 2, "ear2": {"ms": 900, "agrees": true}, "facts": facts}})
        }
        "second_ear" | "listen_again" => {
            let why = dice.one(&["no_ear", "too_old", "gap", "a new word"]);
            json!({"in": "not_heard_again", "data": {"line_id": line, "fact_id": data["fact_id"], "round": data["round"], "why": why}})
        }
        "translate" if is_done => {
            json!({"in": "translation", "data": {"line_id": line, "made_from": data["text"], "text": "translated"}})
        }
        "translate" => json!({"in": "not_translated", "data": {"line_id": line}}),
        _ => json!("nobody can read this"),
    };
    Some((
        far.calls.last()?.clone(),
        FromRelay::Result(result.to_string()),
    ))
}

/// Who asks now gets nothing: the record is gone, because it broke after the end of the recording or once too often. What
/// `first` has by now, to see whether anything comes later.
fn unanswered(desk: &Desk, first: &Window) -> Option<usize> {
    let call = desk.call.as_ref()?;
    call.record.is_none().then(|| first.count())
}

/// Who got a number of another call asks again from the first one, as a reader does.
fn ask_again(
    rig: &mut Rig,
    at: u64,
    first: &Window,
    windows: &[Window],
    asked: &mut [Option<usize>],
) {
    for (k, window) in windows.iter().enumerate() {
        if lock(&window.seen).lost {
            let order = Order::Follow {
                label: format!("window-{k}"),
                from: Some(1),
                lines: None,
                reader: Box::new(window.clone()),
            };
            rig.put(at, order);
            asked[k] = unanswered(&rig.desk, first);
        }
    }
}

/// One call after another in which anything happens at any time. `Window` itself fails on every gap and every repeat.
fn anything(seed: u64) {
    let mut dice = Dice(seed.wrapping_mul(0x9E37_79B9_7F4A_7C15) | 1);
    let mut rig = Rig::new();
    let first = rig.follow(0, "first", None);
    let (mut windows, mut ear) = (Vec::<Window>::new(), Ear::default());
    // Whose last question nobody could answer: as long as nothing new comes, it has less than the others.
    let mut asked = Vec::<Option<usize>>::new();
    let (mut at, mut recordings) = (0, 0);
    for step in 0..150 {
        at += dice.one(&[0, 5, 60, 200, 400, 900, 4_000]);
        let running = lock(&rig.app).news();
        let name = format!("r{recordings}");
        match (dice.throw(30), running) {
            (0..=2, None) => {
                recordings += 1;
                ear.open = Default::default();
                rig.record(at, &format!("r{recordings}"));
                at += FIRST_NEWS;
            }
            (0, Some(_)) => rig.end(at),
            (1 | 2, Some(now)) => rig.change(at, |change| change.paused = !now.paused),
            (3, Some(_)) => {
                let captions = dice.one(&[Captions::On, Captions::Reconnecting, Captions::Off]);
                rig.change(at, |change| change.captions = captions);
            }
            (4, Some(_)) if dice.throw(3) == 0 => {
                // The recording ends, and its news is lost.
                rig.until(at);
                lock(&rig.app).recording = None;
            }
            (5, _) => {
                let mut far = lock(&rig.far);
                far.is_away = !far.is_away;
            }
            (6, _) => {
                lock(&rig.far).is_away = false;
                let call = lock(&rig.far).calls.last().cloned();
                if let Some(call) = call {
                    let says = FromRelay::Is(dice.one(&[Relay::On, Relay::New]));
                    rig.put(at, Order::Relay { call, says });
                }
            }
            (7, _) if dice.throw(3) == 0 => {
                lock(&rig.far).breaks_on =
                    Some((dice.one(&["pay", "is", "ended", "after", "live"]).into(), 1));
            }
            (8, _) => {
                // A window comes, with or without something of this call.
                let window = Window {
                    may_be_lost: true,
                    ..Window::default()
                };
                let label = format!("window-{}", windows.len());
                rig.put(
                    at,
                    Order::Follow {
                        label,
                        from: None,
                        lines: None,
                        reader: Box::new(window.clone()),
                    },
                );
                windows.push(window);
                asked.push(unanswered(&rig.desk, &first));
            }
            (9, _) if !windows.is_empty() => {
                let k = dice.throw(windows.len() as u64) as usize;
                windows[k].gone.store(true, Ordering::SeqCst);
            }
            (10, _) if !windows.is_empty() => {
                // Its page is there again and asks for what it missed.
                let k = dice.throw(windows.len() as u64) as usize;
                rig.until(at);
                windows[k].gone.store(false, Ordering::SeqCst);
                let from = Some(lock(&windows[k].seen).last + 1);
                let reader = Box::new(windows[k].clone());
                rig.put(
                    at,
                    Order::Follow {
                        label: format!("window-{k}"),
                        from,
                        lines: None,
                        reader,
                    },
                );
                asked[k] = unanswered(&rig.desk, &first);
            }
            (11, _) => {
                let call = lock(&rig.far)
                    .calls
                    .last()
                    .map_or("c_none".to_string(), |call| call.to_string());
                let level = dice.one(&["captions", "needed", "every_line"]);
                rig.put(
                    at,
                    command(
                        &call,
                        &format!("k-{step}"),
                        "level.set",
                        json!({"level": level}),
                    ),
                );
            }
            (12, _) if dice.throw(4) == 0 => rig.slept += dice.one(&[300, 5_000, 3_600_000]),
            (13, _) => {
                rig.until(at);
                let time = rig.time();
                rig.desk.missed(time, 2);
            }
            (14, _) => {
                rig.until(at);
                let switching = dice.throw(2) == 0;
                lock(&rig.app).switching = switching;
            }
            (15..=18, _) => {
                rig.until(at);
                let answer = answer(&lock(&rig.far), &mut dice);
                if let Some((call, says)) = answer {
                    rig.put(at, Order::Relay { call, says });
                }
            }
            (19 | 20, _) => {
                // The deal: a new one of the relay, or the other side's yes by hand.
                let call = lock(&rig.far).calls.last().cloned();
                if let Some(call) = call {
                    let order = if dice.throw(2) == 0 {
                        let yes = "agreed.they_said_yes";
                        command(&call, &format!("k-{step}"), yes, json!({}))
                    } else {
                        let says = deal(1 + dice.throw(4), 100 + dice.throw(9));
                        Order::Relay { call, says }
                    };
                    rig.put(at, order);
                }
            }
            (_, now) => {
                let said = ear.next(&mut dice, now.map_or(0, |now| now.elapsed_ms));
                if let Some(said) = said {
                    rig.hear(at, &name, said);
                }
            }
        }
        ask_again(&mut rig, at, &first, &windows, &mut asked);
    }
    lock(&rig.app).switching = false;
    at += 100;
    if lock(&rig.app).recording.is_some() {
        rig.end(at);
    }
    rig.until(at + 30_000);
    ask_again(&mut rig, at + 30_000, &first, &windows, &mut asked);

    // Each call goes the way of the contract, and nothing comes behind its last message.
    let all = first.all();
    for call in first.calls() {
        let of_it: Vec<&Value> = all
            .iter()
            .filter(|message| message["call"] == call.as_str())
            .collect();
        let states: Vec<&str> = of_it
            .iter()
            .filter_map(|message| {
                message["data"]["state"]
                    .as_str()
                    .filter(|_| message["type"] == "call.state")
            })
            .collect();
        for pair in states.windows(2) {
            let is_right = matches!(
                pair,
                ["live" | "paused", "live" | "paused" | "after"] | ["after", "after" | "ended"]
            );
            assert!(is_right, "{pair:?} in {states:?}");
        }
        assert!(
            !states.contains(&"ended")
                || of_it
                    .last()
                    .is_some_and(|last| last["data"]["state"] == "ended")
        );
        // The relay has every message too, but for the one it broke on: each once, and the last deal once more right behind
        // each state with which it takes part again.
        let (mut count, mut takes_part) = (0, false);
        let (mut deal, mut again) = (None::<&Value>, None::<&Value>);
        let far = lock(&rig.far);
        for got in &far.got {
            // A job has no call in it. Behind such a state there is none before the deal, unless the record broke on that.
            let is_ours = got["call"] == call.as_str();
            if let Some(deal) = again.take().filter(|_| is_ours || got["call"].is_null()) {
                assert_eq!(got, deal);
                continue;
            }
            if !is_ours {
                continue;
            }
            count += 1;
            assert_eq!(got["seq"], count);
            if got["type"] == "agreed.changed" {
                deal = Some(got);
            }
            if got["type"] == "call.state" {
                let (data, took_part) = (&got["data"], takes_part);
                takes_part = data["checks"] == "on"
                    && (data["captions"] != "off" || data["state"] == "after");
                again = deal.filter(|_| takes_part && !took_part);
            }
        }
        assert!(count >= of_it.len(), "{count} of {}", of_it.len());
    }
    // It is over, and nothing is left open.
    if let Some(call) = &rig.desk.call {
        assert!(
            call.record.is_none() || first.state()["state"] == "ended",
            "{}",
            first.state()
        );
        if call.record.is_some() {
            for (id, line) in first.lines() {
                assert_ne!(line["state"], "moving", "{id}");
                let facts = line["facts"].as_array().cloned().unwrap_or_default();
                assert!(
                    facts
                        .iter()
                        .all(|fact| fact["state"] != "held" && fact["state"] != "checking"),
                    "{id}"
                );
            }
        }
    }
    // Everybody who is there and follows sees the same, but for who asked when nobody could answer any more.
    for (k, window) in windows.iter().enumerate() {
        let label = format!("window-{k}");
        let follows = rig.desk.readers.iter().any(|(name, _)| *name == label);
        let (call, last) = first.place();
        if !follows || !window.is_there() || window.count() == 0 {
            continue;
        }
        if asked[k] == Some(first.count()) {
            let has = window.place();
            assert!(has.0 != call || has.1 <= last, "{label}: {has:?}");
            continue;
        }
        assert_eq!(window.place(), (call, last), "{label}");
        assert_eq!(window.lines(), first.lines(), "{label}");
    }
    // And when nobody is there any more, it sleeps for good.
    for window in windows.iter().chain([&first]) {
        window.gone.store(true, Ordering::SeqCst);
    }
    rig.until(at + 3 * KEPT_MS);
    assert!(rig.desk.call.is_none() && rig.desk.due().is_none());
}

/// More of them by hand: `RANDOM_CALLS=200`, and the next ones: `RANDOM_CALLS=201-400`.
#[test]
fn whatever_happens_every_window_sees_true_calls_without_a_gap() {
    let asked = std::env::var("RANDOM_CALLS").unwrap_or_default();
    let (from, to) = asked.split_once('-').unwrap_or(("1", &asked));
    for seed in from.parse().unwrap_or(1)..=to.parse().unwrap_or(12) {
        println!("round {seed}");
        anything(seed);
    }
}
