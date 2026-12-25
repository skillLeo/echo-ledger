//! The worker with an app, windows and a relay that these tests play, on a clock they move by hand. All words are invented.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::channel;
use std::sync::{Mutex, MutexGuard};
use std::time::Instant;

use serde_json::{Value, json};

use super::super::door::MOST_WAITING;
use super::super::relay::Unreachable;
use super::*;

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

// ---- a window

/// What a window got, read as the contract says (section 3): another call starts empty, a number must follow the last one,
/// and a snapshot replaces everything.
#[derive(Default)]
struct Seen {
    all: Vec<Value>,
    call: String,
    last: u64,
}

#[derive(Clone, Default)]
struct Window {
    seen: Arc<Mutex<Seen>>,
    gone: Arc<AtomicBool>,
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
}

// ---- everything together

struct Rig {
    desk: Desk,
    base: Instant,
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
            base: Instant::now(),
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
        Time {
            steady_ms: START + now + self.slept,
            at: self.base + Duration::from_millis(now),
        }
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
        self.begin(at, recorded(recording));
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

fn recorded(recording: &str) -> Recorded {
    Recorded {
        recording: recording.into(),
        paused: false,
        elapsed_ms: 0,
        captions: Captions::On,
        app: Some("Zoom".into()),
        reads: "ar".into(),
        speaks: Some("en".into()),
        with: None,
        keeps_nothing: false,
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
    let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": wall(), "level": "needed", "sides": sides, "app": "Zoom"});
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
    let new: Vec<Value> = window.all()[before..]
        .iter()
        .map(|message| message["data"].clone())
        .collect();
    assert_eq!(new.len(), 3);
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
            ..recorded(name)
        },
    );
    assert_eq!(window.kinds(0), ["live"]);
    assert_eq!(window.state()["checks"], "off", "nobody checks it");
    rig.hear(1_300, name, so_far(1_100, &["Good"]));
    rig.hear(1_900, name, ended(1_100, 1_500, "Good morning"));
    rig.until(8_000);
    assert_eq!(window.lines()[0].1["heard"], "Good morning");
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
        ..recorded(name)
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
    // Without a worker everything is dropped, however much comes.
    drop(orders);
    assert!((0..MOST_WAITING as u64 * 2).all(|k| !door.put(words(k))));
}

/// The real thread on the real clock.
fn real() -> (Door, Arc<Mutex<App>>, Instant) {
    let app = Arc::<Mutex<App>>::default();
    let (asks, base) = (app.clone(), Instant::now());
    let desk = Desk::new(
        Arc::new(|_| Box::new(Unreachable)),
        Box::new(move || Some(lock(&asks).news())),
        wall,
    );
    let door = start(desk, move || real_time(base)).expect("a thread");
    (door, app, base)
}

fn real_time(base: Instant) -> Time {
    let at = Instant::now();
    Time {
        steady_ms: START + at.duration_since(base).as_millis() as u64,
        at,
    }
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
    let (door, app, base) = real();
    let window = Window::default();
    door.put(Order::Follow {
        label: "call".into(),
        from: None,
        lines: None,
        reader: Box::new(window.clone()),
    });
    let recorded = Recorded {
        recording: "r1".into(),
        paused: false,
        elapsed_ms: 0,
        captions: Captions::On,
        app: None,
        reads: "en".into(),
        speaks: None,
        with: None,
        keeps_nothing: false,
    };
    lock(&app).recording = Some(recorded.clone());
    door.put(Order::Recorded(Some(recorded), real_time(base)));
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
    let (door, app, base) = real();
    let (go, waits) = channel();
    door.put(Order::Follow {
        label: "slow".into(),
        from: None,
        lines: None,
        reader: Box::new(Slow(Mutex::new(waits))),
    });
    let recorded = Recorded {
        recording: "r1".into(),
        paused: false,
        elapsed_ms: 0,
        captions: Captions::On,
        app: None,
        reads: "en".into(),
        speaks: None,
        with: None,
        keeps_nothing: false,
    };
    lock(&app).recording = Some(recorded.clone());
    door.put(Order::Recorded(Some(recorded), real_time(base)));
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
