//! What goes to the relay beside the sound, and in which order. The rules are madad-record's ([`Way`]); here they only get
//! their door for Kotlin (`relay/RelayTalk.kt`), which holds a lock around it: the record of the call puts in, the
//! connection takes out.
//!
//! What the record has to be told comes back as text, one thing in each line: `is on`, `is away`, `is new`, `is used_up`, or `r`
//! and a result as it is; empty for nothing.
//!
//! When the rules break, the talk of this call is over: the relay counts as away and gets no more sound, and the call goes
//! on without it.

use madad_record::input::{Name, Relay};
use madad_record::keeper::Now;
use madad_record::output::{Message, Out};
use madad_record::way::{Next, Says, Sound, Way};

use crate::fault::guarded;

/// The way of one record's texts; without its [`Way`] after a fault.
pub struct Talk {
    way: Option<Way>,
    broke: Option<String>,
}

impl Talk {
    /// For the record `call`, whose name never changes. One that begins again gets a talk and a connection of its own.
    pub fn new(call: &str, steady_ms: u64) -> Self {
        Self { way: Some(Way::new(call.into(), steady_ms)), broke: None }
    }

    /// A message of the record. False: the relay is away.
    pub fn message(&mut self, now: Now, seq: u64, kind: &str, json: &str) -> bool {
        // The rules ask for these two by name; every other one only goes.
        let kind = match kind {
            "call.state" => "call.state",
            "line.words" => "line.words",
            _ => "other",
        };
        self.with(false, |way| way.give(now, &Out::Send(Message { seq, kind, json: json.into() })))
    }

    /// A job of the record. One that nobody can read goes nowhere.
    pub fn job(&mut self, now: Now, json: &str) -> bool {
        self.with(false, |way| match serde_json::from_str(json) {
            Ok(job) => way.give(now, &Out::Do(job)),
            Err(_) => true,
        })
    }

    /// The names of this call, the likeliest first, as JSON.
    pub fn names(&mut self, steady_ms: u64, names: &str) {
        let Ok(names) = serde_json::from_str::<Vec<Name>>(names) else { return };
        self.with((), |way| way.names(steady_ms, names));
    }

    /// 0: it goes, 1: it waits, 2: nobody may have it.
    pub fn sound(&mut self) -> i32 {
        self.with(2, |way| match way.sound() {
            Sound::Goes => 0,
            Sound::Waits => 1,
            Sound::Unwanted => 2,
        })
    }

    /// 0: nothing, 1: a text, 2: a text, after the sound from before it, 3: another part of the whole call, after everything else.
    pub fn next(&mut self, steady_ms: u64) -> i32 {
        self.with(0, |way| match way.next(steady_ms) {
            Next::Nothing => 0,
            // The first part takes its turn as a text does; the others wait until the line is empty.
            Next::Text | Next::FirstPart => 1,
            Next::AfterSound => 2,
            Next::Part => 3,
        })
    }

    /// The whole call as it is now, which `heard` asked for: the record's messages, one in each line of `parts`.
    pub fn whole(&mut self, parts: &str) {
        let parts = parts.lines().map(|json| Message { seq: 0, kind: "part", json: json.into() }).collect();
        self.with((), |way| way.whole(parts));
    }

    pub fn take(&mut self) -> Option<String> {
        self.with(None, Way::take)
    }

    pub fn ready(&mut self, steady_ms: u64, message: &str) -> String {
        self.with(away(), |way| told(Some(way.ready(steady_ms, message))))
    }

    pub fn heard(&mut self, message: &str) -> String {
        self.with(away(), |way| told(way.heard(message)))
    }

    pub fn ticket(&mut self, steady_ms: u64, token: &str) {
        self.with((), |way| way.ticket(steady_ms, token));
    }

    pub fn lost(&mut self) -> String {
        self.with(away(), |way| told(Some(way.lost())))
    }

    /// Numbers for the log: never a word, a name or a value.
    pub fn counts(&self) -> String {
        self.way.as_ref().map_or_else(String::new, |way| format!("{:?}", way.counts()))
    }

    /// Where the rules broke since the last question: the place in the code alone.
    pub fn fault(&mut self) -> Option<String> {
        self.broke.take()
    }

    /// `broken` is the answer once the rules have broken, now or before.
    fn with<T>(&mut self, broken: T, work: impl FnOnce(&mut Way) -> T) -> T {
        let Some(mut way) = self.way.take() else { return broken };
        let done = guarded(move || {
            let answer = work(&mut way);
            (way, answer)
        });
        match done {
            Ok((way, answer)) => {
                self.way = Some(way);
                answer
            }
            Err(place) => {
                self.broke = Some(place);
                broken
            }
        }
    }
}

fn away() -> String {
    told(Some(Says::Is(Relay::Away)))
}

/// A result is JSON as the rules write it, so there is no line break in it.
fn told(says: impl IntoIterator<Item = Says>) -> String {
    let line = |says| match says {
        Says::Is(Relay::On) => "is on".to_string(),
        Says::Is(Relay::Away) => "is away".to_string(),
        Says::Is(Relay::New) => "is new".to_string(),
        Says::Is(Relay::UsedUp) => "is used_up".to_string(),
        // Said by the app that asked for the ticket, never by the relay.
        Says::Is(Relay::Language) => "is language".to_string(),
        Says::Is(Relay::LanguageUnknown) => "is language_unknown".to_string(),
        Says::Result(json) => format!("r{json}"),
        Says::Whole => "whole".to_string(),
    };
    says.into_iter().map(line).collect::<Vec<_>>().join("\n")
}

#[cfg(test)]
mod tests {
    use super::*;

    const LIVE: &str = r#"{"type":"call.state","call":"c_1","seq":1,"at_ms":0,"data":{"contract":"1.4.0","state":"live","captions":"on","checks":"on","wall":"2026-12-25T11:00:00+03:00","level":"needed","sides":{"me":{"lang":"ur"},"them":{"lang":"ar"}}}}"#;
    const READY: &str = r#"{"type":"ready","resumed":false,"rights":["ear2"],"sound":true}"#;

    fn now(ms: u64) -> Now {
        Now { steady_ms: 5_000_000 + ms, rec_ms: ms }
    }

    fn talk() -> Talk {
        Talk::new("c_1", now(0).steady_ms)
    }

    /// As the record does it: away until the connection is there, and then it says how the call stands.
    fn open(talk: &mut Talk) {
        assert_eq!(talk.ready(now(100).steady_ms, READY), "is new");
        assert!(talk.message(now(110), 2, "call.state", LIVE));
        assert_eq!((talk.next(now(120).steady_ms), talk.take().as_deref()), (1, Some(LIVE)));
    }

    /// Somebody follows the call on a web page: the relay asks for all of it. Its first part keeps its turn, the others go last.
    #[test]
    fn the_whole_call_goes_to_who_asks_for_it_and_holds_up_nothing() {
        let mut talk = talk();
        open(&mut talk);
        talk.whole("{\"part\":1}");
        assert_eq!(talk.next(now(200).steady_ms), 0, "nobody asked");
        assert_eq!(talk.heard(r#"{"type":"viewers","call":"c_1","count":1,"whole":true}"#), "whole");
        talk.whole("{\"part\":1}\n{\"part\":2}");
        talk.message(now(210), 3, "line.final", r#"{"type":"line.final"}"#);
        let mut went = Vec::new();
        loop {
            match talk.next(now(220).steady_ms) {
                0 => break,
                kind => went.push((kind, talk.take().expect("a text"))),
            }
        }
        let texts: Vec<_> = went.iter().map(|(kind, text)| (*kind, text.as_str())).collect();
        assert_eq!(texts, [(1, r#"{"part":1}"#), (1, r#"{"type":"line.final"}"#), (3, r#"{"part":2}"#)]);
        assert_eq!(talk.heard(r#"{"type":"viewers","call":"c_1","count":0}"#), "", "they left");
    }

    #[test]
    fn how_the_call_stands_goes_first_and_no_sound_before_it() {
        let mut talk = talk();
        assert!(!talk.message(now(0), 1, "call.state", LIVE), "nobody is connected yet");
        assert_eq!((talk.sound(), talk.next(now(0).steady_ms)), (1, 0));
        talk.ready(now(100).steady_ms, READY);
        talk.message(now(105), 2, "line.final", r#"{"type":"line.final"}"#);
        assert_eq!(talk.next(now(105).steady_ms), 0, "a line waits for the state before it");
        talk.message(now(110), 3, "call.state", LIVE);
        assert_eq!(talk.sound(), 1);
        assert_eq!(talk.take().as_deref(), Some(LIVE));
        assert_eq!(talk.sound(), 0);
        let paused = LIVE.replace("live", "paused");
        talk.message(now(200), 4, "call.state", &paused);
        assert_eq!(talk.next(now(200).steady_ms), 2, "the sound from before the pause goes first");
    }

    #[test]
    fn jobs_names_and_tickets_go_in_the_name_of_the_call() {
        let mut talk = talk();
        open(&mut talk);
        let job = r#"{"do":"stop_listening","data":{"line_id":"L1","fact_id":"L1_f1","round":1}}"#;
        assert!(talk.job(now(300), job));
        talk.names(now(300).steady_ms, r#"[{"id":"n1","forms":["Sara"]}]"#);
        talk.ticket(now(300).steady_ms, "t2");
        for (kind, has) in [("job", "L1_f1"), ("names", "Sara"), ("ticket", "t2")] {
            let text = talk.take().unwrap_or_default();
            assert!(text.contains(&format!(r#""type":"{kind}","call":"c_1""#)) && text.contains(has), "{text}");
        }
        assert!(talk.job(now(300), "no job") && talk.take().is_none(), "one nobody can read goes nowhere");
        talk.names(now(300).steady_ms, "no names");
        assert_eq!(talk.next(now(300).steady_ms), 0);
        assert_eq!(talk.fault(), None);
    }

    #[test]
    fn what_the_relay_says_comes_back_for_the_record() {
        let mut talk = talk();
        open(&mut talk);
        assert_eq!(talk.heard(r#"{"type":"checks","state":"paused"}"#), "is away");
        assert_eq!(talk.heard(r#"{"type":"checks","state":"paused","code":"no_money"}"#), "is used_up");
        assert_eq!(talk.heard(r#"{"type":"checks","state":"on"}"#), "is on");
        assert_eq!(talk.heard(r#"{"type":"something new"}"#), "");
        let unheard = r#"{"type":"not_here","call":"c_1","do":"second_ear","line_id":"them-2"}"#;
        assert_eq!(talk.heard(unheard), r#"r{"in":"not_heard_again","data":{"line_id":"them-2","why":"not_here"}}"#);
        assert_eq!(talk.heard(&unheard.replace("c_1", "c_2")), "", "of another record");
        let both = [Says::Is(Relay::On), Says::Result(r#"{"in":"pack","data":{"state":"none"}}"#.into())];
        assert_eq!(told(both), "is on\nr{\"in\":\"pack\",\"data\":{\"state\":\"none\"}}", "one thing in each line");
        assert_eq!(told([Says::Is(Relay::Language)]), "is language", "as the record reads it");
        assert_eq!(told([Says::Is(Relay::LanguageUnknown)]), "is language_unknown");
        assert_eq!(talk.lost(), "is away");
        assert!(!talk.message(now(900), 9, "line.final", "{}"));
    }

    /// The server decides whether the second ear hears every line of our user, and can take it back in the middle of a call. Kotlin gives
    /// each line on as it is, so the phone needs no word of its own for it.
    #[test]
    fn a_plain_line_of_our_user_is_heard_again_only_while_the_server_lets_it() {
        let (mut talk, mut call) = (talk(), crate::call::Call::default());
        let state = serde_json::from_str::<serde_json::Value>(LIVE).unwrap()["data"].to_string();
        call.open("c_1", now(0), &state, false);
        assert_eq!(talk.ready(now(100).steady_ms, READY), "is new");
        call.app(now(100), r#"{"in":"relay","data":"new"}"#);
        let ticket = |rights: &str| format!(r#"{{"type":"ticket","call":"c_1","rights":{rights},"sound":true}}"#);
        let said = [
            (READY.to_string(), false),
            (ticket(r#"["ear2","ear2_me"]"#), true),
            (ticket(r#"["ear2"]"#), false),
            (READY.replace(r#"["ear2"]"#, r#"["ear2","ear2_me"]"#), true),
        ];
        for (n, (message, lets)) in (1..).zip(said) {
            for told in talk.heard(&message).lines() {
                call.relay(now(n * 10_000), told.strip_prefix('r').expect("a result"));
            }
            let line = format!(
                r#"{{"in":"end","data":{{"side":"me","ear_line":{n},"start_ms":{},"end_ms":{},"text":"That sounds good to me.","lang":"en"}}}}"#,
                n * 10_000 - 2_000,
                n * 10_000 - 100
            );
            let answer = call.app(now(n * 10_000), &line);
            assert!(answer.contains("line.final"), "{answer}");
            assert_eq!(answer.contains(r#""do":"second_ear""#), lets, "{message}: {answer}");
        }
    }

    #[test]
    fn after_a_fault_the_relay_is_away_for_good_and_gets_no_sound() {
        let mut talk = talk();
        open(&mut talk);
        assert_eq!(talk.with(7, |_| panic!("fifty percent on Sunday")), 7);
        let place = talk.fault().expect("a place");
        assert!(place.starts_with("src/way.rs:"), "{place}");
        assert_eq!(talk.fault(), None, "told once");
        assert_eq!((talk.sound(), talk.next(now(0).steady_ms), talk.take()), (2, 0, None));
        assert!(!talk.message(now(1), 5, "call.state", LIVE) && !talk.job(now(1), "{}"));
        assert_eq!((talk.ready(now(2).steady_ms, READY), talk.heard("{}"), talk.lost()), ("is away".into(), "is away".into(), "is away".into()));
        assert_eq!(talk.counts(), "");
    }
}
