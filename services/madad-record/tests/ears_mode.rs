//! Which lines of our user the second ear hears (`ears.mode`): only one with a fact, a name or an unsure word, until the server lets it hear
//! all of them. It says so with the ticket of the call, the relay passes it on, and it can be taken back in the middle of a call.
//! All words are invented.

use madad_record::way::{Says, Way};
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use serde_json::{Value, json};

const START: u64 = 5_000_000;
/// Nothing in them can hurt, as ear 1 wrote them. In the second one our user said "not".
const PLAIN: [&str; 3] = ["That sounds good to me.", "We will and send the papers.", "Let me look at it again."];
const WITH_A_FACT: &str = "I can pay 4000 riyals.";

fn ready(rights: &str) -> String {
    format!(r#"{{"type":"ready","call":"c_1","resumed":true,"rights":{rights},"sound":true}}"#)
}

fn ticket(rights: &str) -> String {
    format!(r#"{{"type":"ticket","call":"c_1","rights":{rights},"sound":true}}"#)
}

struct Call {
    keeper: Keeper,
    way: Way,
    lines: u64,
    /// The messages of the record, and the lines that ear 2 was asked for.
    sent: Vec<Value>,
    asked: Vec<String>,
}

impl Call {
    fn new() -> Self {
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "en"}, "them": {"lang": "ar"}}, "file_id": "p_1"});
        let (keeper, first) = Keeper::new("c_1", Now { steady_ms: START, rec_ms: 0 }, serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: false });
        let mut call = Call { keeper, way: Way::new("c_1".into(), START), lines: 0, sent: Vec::new(), asked: Vec::new() };
        call.give(first);
        call
    }

    fn now(&self) -> Now {
        let at = self.lines * 10_000;
        Now { steady_ms: START + at, rec_ms: at }
    }

    fn give(&mut self, outs: Vec<Out>) {
        for out in outs {
            match out {
                Out::Send(message) => self.sent.push(serde_json::from_str(&message.json).unwrap()),
                Out::Do(Job::SecondEar(job)) => self.asked.push(job.heard),
                Out::Do(_) => {}
            }
        }
    }

    fn says(&mut self, says: Vec<Says>) {
        for says in says {
            let out = match says {
                Says::Is(relay) => self.keeper.take(self.now(), Input::Relay(relay)),
                Says::Result(text) => self.keeper.take_json(self.now(), &text),
                Says::Whole => Vec::new(),
            };
            self.give(out);
        }
    }

    fn connects(&mut self, rights: &str) {
        let message = ready(rights);
        let is = self.way.ready(self.now().steady_ms, &message);
        self.says(vec![is]);
        self.hears(&message);
    }

    fn hears(&mut self, message: &str) {
        let says = self.way.heard(message);
        self.says(says);
    }

    fn lost(&mut self) {
        let says = self.way.lost();
        self.says(vec![says]);
    }

    /// A line of ours of which ear 1 was sure of every word, and all the time until nothing of it is open any more. Whether ear 2 was asked.
    fn say(&mut self, line: &str) -> bool {
        self.lines += 1;
        let (now, asked) = (self.now(), self.asked.len());
        let count = line.split_whitespace().count() as u64;
        let time = |n: u64| now.rec_ms - 1_100 + 1_000 * n / count;
        let words: Vec<Value> = line.split_whitespace().zip(0..).map(|(word, n)| json!({"text": word, "start_ms": time(n), "end_ms": time(n + 1), "conf": 0.99})).collect();
        let end = json!({"in": "end", "data": {"side": "me", "ear_line": self.lines, "start_ms": time(0), "end_ms": time(count), "text": line, "lang": "en", "words": words}});
        let out = self.keeper.take(now, serde_json::from_value(end).unwrap());
        self.give(out);
        while let Some(due) = self.keeper.next_ms().filter(|due| *due < now.steady_ms + 9_000) {
            let out = self.keeper.tick(Now { steady_ms: due, rec_ms: due - START });
            self.give(out);
        }
        self.asked.len() > asked
    }

    /// The last thing that was said of the newest line, without the numbers of the messages.
    fn line(&self) -> Value {
        let id = format!("me-{}", self.lines);
        self.sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line["id"] == id.as_str()).expect("the line").clone()
    }
}

#[test]
fn a_server_that_says_nothing_leaves_all_as_it_is_today() {
    for rights in [r#"["ear2"]"#, r#"["ear2","again","checks","sentences","web","agreed","translate"]"#, r#"["ear2","ear2_you"]"#, "[]", "null", "7"] {
        let mut call = Call::new();
        call.connects(rights);
        assert_eq!(call.way.heard(&ready(rights)).len(), 3, "{rights}: sentences, looks and the file, as ever");
        assert!(call.way.heard(&ticket(rights)).is_empty(), "{rights}");
        assert!(PLAIN.iter().all(|line| !call.say(line)) && call.say(WITH_A_FACT), "{rights}: {:?}", call.asked);
        assert_eq!(call.keeper.counts().unreadable, 0, "{rights}");
    }
}

#[test]
fn every_line_of_our_user_is_heard_again_when_the_server_lets_it() {
    let mut call = Call::new();
    call.connects(r#"["ear2","ear2_me"]"#);
    assert!(PLAIN.iter().all(|line| call.say(line)) && call.say(WITH_A_FACT), "{:?}", call.asked);
    // The same again is no news.
    assert!(call.way.heard(&ticket(r#"["ear2","ear2_me"]"#)).is_empty());
    assert_eq!(call.keeper.counts().unreadable, 0);
}

#[test]
fn the_right_is_nothing_without_the_second_ear_itself() {
    let mut call = Call::new();
    call.connects(r#"["ear2_me","again"]"#);
    assert!(PLAIN.iter().all(|line| !call.say(line)));
}

#[test]
fn a_ticket_in_the_middle_of_the_call_counts_from_the_next_line_on() {
    let mut call = Call::new();
    assert!(!call.say(PLAIN[0]), "no relay yet");
    call.connects(r#"["ear2"]"#);
    assert!(!call.say(PLAIN[0]));
    call.hears(&ticket(r#"["ear2","ear2_me"]"#));
    assert!(call.say(PLAIN[1]));
    // Taken back, and nothing but that changes.
    call.hears(&ticket(r#"["ear2"]"#));
    assert!(!call.say(PLAIN[2]) && call.say(WITH_A_FACT));
    // A ticket of another call says nothing about this one.
    call.hears(&ticket(r#"["ear2","ear2_me"]"#).replace("c_1", "c_2"));
    assert!(!call.say(PLAIN[0]));
    assert_eq!(call.keeper.counts().unreadable, 0);
}

#[test]
fn a_relay_that_goes_or_comes_back_without_the_right_ends_it() {
    let mut call = Call::new();
    call.connects(r#"["ear2","ear2_me"]"#);
    assert!(call.say(PLAIN[0]));
    call.lost();
    assert!(!call.say(PLAIN[1]) && !call.say(WITH_A_FACT), "nobody is there to hear it");
    call.connects(r#"["ear2"]"#);
    assert!(!call.say(PLAIN[1]) && call.say(WITH_A_FACT));
    call.lost();
    call.connects(r#"["ear2","ear2_me"]"#);
    assert!(call.say(PLAIN[1]));
}

/// The second ear is asked and never answers: the line stands there as it does today, in the same words, with nothing open.
#[test]
fn a_line_that_nobody_answers_for_is_the_same_as_without_the_question() {
    for line in PLAIN {
        let [without, with] = [r#"["ear2"]"#, r#"["ear2","ear2_me"]"#].map(|rights| {
            let mut call = Call::new();
            call.connects(rights);
            assert_eq!(call.say(line), rights.contains("ear2_me"));
            assert_eq!(call.keeper.next_ms().filter(|due| *due < START + 19_000), None, "{line}: nothing waits");
            call.line()
        });
        let same = |name: &str| assert_eq!(without[name], with[name], "{line}: {name}");
        ["id", "shown", "facts", "heard", "cut", "phase"].into_iter().for_each(same);
    }
}
