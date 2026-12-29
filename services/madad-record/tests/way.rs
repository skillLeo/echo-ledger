//! The way between the record of a call and the relay, with a clock that goes only when a test says so. The app's own tests
//! (`desktop/src-tauri/tests/madad_link.rs`) hold the same rules behind its door, its lock and a real connection. All words
//! are invented.

use madad_record::input::{Input, Name, Relay as There};
use madad_record::keeper::{Keeper, Now, Settings};
use madad_record::output::{Job, Message, Out};
use madad_record::way::{Counts, Next, Says, Sound, Way};
use serde_json::{Value, json};

/// The way as an app holds it: its clock, and what it would hand on to the record.
struct Rig {
    way: Way,
    clock: u64,
    says: Vec<Value>,
}

fn rig() -> Rig {
    let clock = 9_000_000;
    Rig { way: Way::new("c_1".into(), clock), clock, says: Vec::new() }
}

impl Rig {
    fn give(&mut self, rec_ms: u64, out: &Out) -> bool {
        self.way.give(Now { steady_ms: self.clock, rec_ms }, out)
    }
    fn names(&mut self, names: Vec<Name>) {
        self.way.names(self.clock, names);
    }
    fn sound(&self) -> Sound {
        self.way.sound()
    }
    fn next(&mut self) -> Next {
        self.way.next(self.clock)
    }
    fn counts(&self) -> Counts {
        self.way.counts()
    }
    fn is_over(&self) -> bool {
        self.way.is_over()
    }
    fn ready(&mut self, message: &str) {
        let says = self.way.ready(self.clock, message);
        self.hand_on(says);
    }
    fn heard(&mut self, message: &str) {
        for says in self.way.heard(message) {
            self.hand_on(says);
        }
    }
    fn ticket(&mut self, token: &str) {
        self.way.ticket(self.clock, token);
    }
    fn lost(&mut self) {
        let says = self.way.lost();
        self.hand_on(says);
    }
    fn hand_on(&mut self, says: Says) {
        self.says.push(match says {
            Says::Is(There::On) => json!("on"),
            Says::Is(There::Away) => json!("away"),
            Says::Is(There::New) => json!("new"),
            Says::Is(There::UsedUp) => json!("used_up"),
            Says::Is(There::Language) => json!("language"),
            Says::Is(There::LanguageUnknown) => json!("language_unknown"),
            Says::Result(text) => serde_json::from_str(&text).unwrap(),
            Says::Whole => json!("whole"),
        });
    }
    /// What the record was told since the last look.
    fn told(&mut self) -> Vec<Value> {
        std::mem::take(&mut self.says)
    }
    fn taken(&mut self) -> Vec<Value> {
        std::iter::from_fn(|| self.way.take()).map(|text| serde_json::from_str(&text).unwrap()).collect()
    }
    /// The kinds of what goes, in short: `line.final`, and `part 2` of the whole call.
    fn kinds(&mut self) -> Vec<String> {
        let kind = |text: &Value| match text["type"].as_str().unwrap() {
            "call.snapshot" => format!("part {}", text["data"]["part"]),
            other => other.to_string(),
        };
        self.taken().iter().map(kind).collect()
    }
    /// The relay says how many web pages follow, and whether one of them wants the whole call.
    fn pages(&mut self, count: u32, whole: bool) {
        self.heard(&json!({"type": "viewers", "call": "c_1", "count": count, "whole": whole}).to_string());
    }
}

/// The whole call in so many parts, each this long.
fn whole(parts: usize, long: usize) -> Vec<Message> {
    let part = |n: usize| json!({"v": 1, "seq": 40, "type": "call.snapshot", "call": "c_1", "at_ms": 500, "data": {"part": n, "last": n == parts, "lines": ["x".repeat(long)]}});
    (1..=parts).map(|n| Message { seq: 40, kind: "call.snapshot", json: part(n).to_string().into() }).collect()
}

fn state(call: &str, moment: &str, checks: &str) -> Out {
    said("call.state", json!({"v": 1, "seq": 1, "type": "call.state", "call": call, "at_ms": 500, "data": {"state": moment, "captions": "on", "checks": checks}}))
}

fn said(kind: &'static str, message: Value) -> Out {
    Out::Send(Message { seq: 1, kind, json: message.to_string().into() })
}

const READY: &str = r#"{"type":"ready","call":"c_1","resumed":false,"rights":["ear2"],"sound":true}"#;

#[test]
fn the_first_thing_a_relay_hears_is_that_the_call_is_recorded() {
    let mut way = rig();
    let translate = Out::Do(serde_json::from_value::<Job>(json!({"do": "translate", "data": {"line_id": "them-1", "text": "Yes.", "from": "en", "to": "ar", "keep": []}})).unwrap());
    assert!(!way.give(0, &state("c_1", "live", "on")) && !way.give(0, &translate));
    assert_eq!((way.sound(), way.next()), (Sound::Waits, Next::Nothing), "the sound waits for the relay, the messages do not");
    way.ready(READY);
    assert_eq!(way.told(), ["new"]);
    // The record has not heard of it yet, and still says so.
    assert!(way.give(10, &said("line.words", json!({"call": "c_1"}))) && way.give(10, &state("c_1", "live", "paused")) && way.give(10, &translate));
    assert_eq!((way.next(), way.sound()), (Next::Nothing, Sound::Waits));
    way.give(20, &state("c_1", "live", "on"));
    way.give(30, &translate);
    assert_eq!((way.next(), way.sound()), (Next::Text, Sound::Waits), "no sound before the state is on its way");
    let texts = way.taken();
    assert_eq!(texts[1], json!({"type": "job", "call": "c_1", "at_ms": 30, "do": "translate", "data": {"line_id": "them-1", "text": "Yes.", "from": "en", "to": "ar", "keep": []}}));
    assert_eq!((texts[0]["type"].as_str(), texts.len(), way.sound()), (Some("call.state"), 2, Sound::Goes));
    // Lost and found again: the relay still knows the call.
    way.give(40, &translate);
    way.lost();
    assert_eq!((way.told(), way.next(), way.sound()), (vec![json!("away")], Next::Nothing, Sound::Waits));
    way.ready(&READY.replace("false", "true"));
    assert_eq!(way.told(), ["on"]);
    let counts = way.counts();
    assert_eq!((counts.sent, counts.dropped), (2, 4), "what could not go is counted: {counts:?}");
}

#[test]
fn a_relay_that_comes_back_hears_that_the_checks_were_switched_off() {
    let mut way = rig();
    way.ready(READY);
    way.give(0, &state("c_1", "live", "on"));
    way.taken();
    way.lost();
    assert!(!way.give(10, &state("c_1", "live", "off")));
    assert_eq!(way.sound(), Sound::Unwanted, "at once, without a relay too");
    way.ready(READY);
    assert_eq!(way.taken()[0]["data"]["checks"], "off");
    assert_eq!(way.sound(), Sound::Unwanted);
    way.give(20, &state("c_1", "live", "on"));
    assert_eq!((way.taken().len(), way.sound()), (1, Sound::Goes));
}

#[test]
fn sound_goes_only_while_the_call_is_recorded_and_the_relay_takes_it() {
    let mut way = rig();
    way.ready(READY);
    way.give(0, &state("c_1", "live", "on"));
    way.taken();
    for moment in ["paused", "after", "ended"] {
        way.give(10, &state("c_1", moment, "on"));
        assert_eq!(way.next(), Next::AfterSound, "{moment}: what was recorded before goes first");
        assert_eq!(way.sound(), if moment == "ended" { Sound::Unwanted } else { Sound::Goes });
        way.taken();
        assert_eq!(way.sound(), if moment == "ended" { Sound::Unwanted } else { Sound::Waits }, "{moment}");
        assert_eq!(way.is_over(), moment == "ended");
        way.give(10, &state("c_1", "live", "on"));
        assert_eq!((way.next(), way.taken().len(), way.sound()), (Next::Text, 1, Sound::Goes));
    }
    way.heard(r#"{"type":"ticket","call":"c_1","rights":["checks"],"sound":false}"#);
    assert_eq!(way.sound(), Sound::Unwanted, "a right that is gone");
    way.heard(r#"{"type":"ticket","call":"c_1","rights":["ear2"],"sound":true}"#);
    assert_eq!(way.sound(), Sound::Goes);
    // A relay that says nothing about it takes none.
    way.heard(r#"{"type":"ticket","call":"c_1","rights":["ear2"]}"#);
    assert_eq!(way.sound(), Sound::Unwanted);
    way.lost();
    way.ready(r#"{"type":"ready","call":"c_1","resumed":true,"rights":["ear2"]}"#);
    way.give(20, &state("c_1", "live", "on"));
    way.taken();
    assert_eq!(way.sound(), Sound::Unwanted);
}

/// A state of the call with its captions, as an app has it at a pause.
fn state_with(moment: &str, captions: &str, checks: &str) -> Out {
    said("call.state", json!({"v": 1, "seq": 1, "type": "call.state", "call": "c_1", "at_ms": 500, "data": {"state": moment, "captions": captions, "checks": checks}}))
}

/// The sound stopped and goes on, and the relay has heard of neither. What was said meanwhile may be thrown away: sound from after
/// it would say that the call was only quiet there.
#[test]
fn no_sound_from_after_a_stop_goes_before_the_relay_has_heard_of_it() {
    let on = ("live", "on", "on");
    for off in [("live", "off", "on"), ("paused", "off", "on"), ("paused", "on", "on"), ("after", "on", "on"), ("live", "on", "off"), ("live", "on", "paused")] {
        for times in 1..=2 {
            let mut way = rig();
            way.ready(READY);
            way.give(0, &state("c_1", "live", "on"));
            way.taken();
            assert_eq!(way.sound(), Sound::Goes);
            for (moment, captions, checks) in [off, on].repeat(times) {
                way.give(10, &state_with(moment, captions, checks));
            }
            for left in (1..=2 * times).rev() {
                assert_eq!(way.sound(), Sound::Waits, "{off:?}: {left} not told");
                assert_ne!(way.next(), Next::Nothing);
                way.way.take().expect("a text");
            }
            assert_eq!((way.sound(), way.next()), (Sound::Goes, Next::Nothing), "{off:?}: all is told");
        }
    }
}

/// Sound that waits for the news goes as soon as the relay has it, and a stop alone holds up nothing that was recorded before it.
#[test]
fn sound_from_before_a_stop_still_goes_before_it() {
    let mut way = rig();
    way.ready(READY);
    way.give(0, &state("c_1", "live", "on"));
    way.taken();
    // Another state of a call that goes on is no stop.
    way.give(10, &state("c_1", "live", "on"));
    way.give(10, &state("c_1", "paused", "on"));
    assert_eq!((way.next(), way.sound()), (Next::Text, Sound::Goes));
    way.way.take();
    assert_eq!((way.next(), way.sound()), (Next::AfterSound, Sound::Goes));
    // It goes on and stands still again before the relay has heard of the first pause.
    way.give(20, &state("c_1", "live", "on"));
    way.give(30, &state("c_1", "paused", "on"));
    for next in [Next::AfterSound, Next::Text] {
        assert_eq!((way.next(), way.sound()), (next, Sound::Waits));
        way.way.take();
    }
    assert_eq!((way.next(), way.sound()), (Next::AfterSound, Sound::Goes), "from between the two pauses");
    // Captions that come back in a pause: what was said before them was thrown away.
    way.taken();
    way.give(40, &state("c_1", "live", "on"));
    way.taken();
    way.give(50, &state_with("live", "off", "on"));
    way.give(60, &state_with("paused", "on", "on"));
    assert_eq!((way.next(), way.sound()), (Next::Text, Sound::Waits));
    // The news goes with the connection, and the next one begins with the call as it is then.
    way.lost();
    way.ready(READY);
    way.give(70, &state("c_1", "live", "on"));
    assert_eq!((way.next(), way.sound()), (Next::Text, Sound::Waits));
    way.way.take();
    assert_eq!((way.next(), way.sound()), (Next::Nothing, Sound::Goes));
}

/// Checks that are off, or no captions: the relay hears that, and nothing else of the call.
#[test]
fn while_nobody_wants_it_checked_only_the_state_of_the_call_goes() {
    let line = said("line.final", json!({"type": "line.final", "call": "c_1"}));
    let job = Out::Do(serde_json::from_value::<Job>(json!({"do": "translate", "data": {"line_id": "them-1", "text": "Yes.", "from": "en", "to": "ar", "keep": []}})).unwrap());
    let mut no_captions = state("c_1", "live", "on");
    if let Out::Send(message) = &mut no_captions {
        message.json = message.json.replace(r#""captions":"on""#, r#""captions":"off""#).into();
    }
    for off in [state("c_1", "live", "off"), no_captions] {
        let mut way = rig();
        let kinds = |way: &mut Rig| way.taken().iter().map(|text| text["type"].as_str().unwrap().to_string()).collect::<Vec<_>>();
        way.names(vec![Name { id: "n1".into(), kind: None, forms: vec!["Rafid".into()] }]);
        way.ready(READY);
        // From the start.
        way.give(0, &off);
        way.give(1, &line);
        way.give(1, &job);
        assert_eq!(kinds(&mut way), ["call.state"]);
        // Switched on: the names come too. Switched off again: what still waited of the call does not go, a ticket does.
        way.give(2, &state("c_1", "live", "on"));
        way.give(3, &line);
        assert_eq!(kinds(&mut way), ["call.state", "names", "line.final"]);
        way.give(4, &line);
        way.give(4, &job);
        way.ticket("t2");
        way.give(5, &off);
        way.give(6, &line);
        assert_eq!(kinds(&mut way), ["ticket", "call.state"]);
    }
}

#[test]
fn what_the_relay_says_reaches_the_record_as_it_reads_it() {
    let mut way = rig();
    way.ready(READY);
    way.told();
    let mut heard = |message: Value| {
        way.heard(&message.to_string());
        way.told()
    };
    let result = |of: &str, data: Value| json!({"type": "result", "call": "c_1", "line_id": "them-2", "text": "It is 15.", "of": of, "data": data});
    assert_eq!(heard(result("ear2", json!({"ears": 2, "facts": []}))), [json!({"in": "settled", "data": {"line_id": "them-2", "made_from": "It is 15.", "ears": 2, "facts": []}})]);
    let news = json!({"line_id": "them-2", "made_from": "It is 15.", "round": 1, "by": "listen_again", "fact": {}});
    assert_eq!(heard(result("fact", news.clone())), [json!({"in": "fact", "data": news})]);
    // A translation says whether it answers the second try. An older relay does not, and what is no yes and no no is left out.
    let translated = |data: Value| result("translation", data);
    let input = |again: Option<bool>| {
        let mut data = json!({"line_id": "them-2", "made_from": "It is 15.", "text": "إنها 15."});
        if let Some(again) = again {
            data["again"] = json!(again);
        }
        [json!({"in": "translation", "data": data})]
    };
    for again in [true, false] {
        assert_eq!(heard(translated(json!({"text": "إنها 15.", "again": again}))), input(Some(again)));
    }
    for data in [json!({"text": "إنها 15."}), json!({"text": "إنها 15.", "again": "yes"})] {
        assert_eq!(heard(translated(data)), input(None));
    }
    // Which model wrote it goes along, when it is a name.
    for (by, wanted) in [(json!("one"), Some("one")), (json!(7), None), (Value::Null, None)] {
        let said = heard(translated(json!({"text": "إنها 15.", "again": true, "by": by})));
        let mut whole = input(Some(true));
        if let Some(by) = wanted {
            whole[0]["data"]["by"] = json!(by);
        }
        assert_eq!(said, whole, "{by}");
    }
    // And of the translation of every line: which of two models it is, and whether the other one is still at work.
    for (name, value, goes_along) in [
        ("every_line", json!(true), true),
        ("stands_in", json!(true), true),
        ("more", json!(true), true),
        ("stands_in", json!("yes"), false),
        ("more", Value::Null, false),
        ("words", json!(true), false),
    ] {
        let mut data = json!({"text": "إنها 15.", "again": true});
        data[name] = value.clone();
        let mut whole = input(Some(true));
        if goes_along {
            whole[0]["data"][name] = value;
        }
        assert_eq!(heard(translated(data)), whole, "{name}");
    }
    let mut others = translated(json!({"text": "إنها 15.", "again": false}));
    others["call"] = json!("c_2");
    for message in [others, translated(json!({})), translated(json!({"text": 15})), translated(json!("إنها 15."))] {
        assert_eq!(heard(message.clone()), [] as [Value; 0], "{message}");
    }
    // Nothing comes for these: nobody waits any longer.
    for why in ["busy", "no_ear", "gap", "too_old"] {
        assert_eq!(heard(result("ear2", json!({"no_clip": why}))), [json!({"in": "not_heard_again", "data": {"line_id": "them-2", "why": why}})]);
    }
    let not_here = |job: &str| json!({"type": "not_here", "call": "c_1", "do": job, "line_id": "them-2", "fact_id": "them-2/f1", "round": 2});
    assert_eq!(heard(not_here("second_ear")), [json!({"in": "not_heard_again", "data": {"line_id": "them-2", "why": "not_here"}})]);
    assert_eq!(heard(not_here("listen_again")), [json!({"in": "not_heard_again", "data": {"line_id": "them-2", "fact_id": "them-2/f1", "round": 2, "why": "not_here"}})]);
    assert_eq!(heard(not_here("translate")), [json!({"in": "not_translated", "data": {"line_id": "them-2"}})]);
    assert_eq!(heard(not_here("stop_listening")), [] as [Value; 0]);
    let checks = |state: &str, code: &str| json!({"type": "checks", "call": "c_1", "state": state, "code": code, "message": "…"});
    assert_eq!((heard(checks("paused", "too_much_sound")), heard(checks("on", "resumed"))), (vec![json!("away")], vec![json!("on")]));
    assert_eq!(heard(checks("paused", "no_money")), [json!("used_up")]);
    // It speaks of listening again and not of the checks, and can come while they are paused.
    assert_eq!(heard(checks("on", "no_more_tries")), [] as [Value; 0]);
    // For another record, about another line, of an unknown kind, or not to be read: nothing.
    let mut other = result("ear2", json!({"ears": 2, "facts": []}));
    other["call"] = json!("c_2");
    let mixed = result("fact", json!({"line_id": "them-3", "made_from": "It is 15."}));
    for message in [other, mixed, result("weather", json!({})), result("translation", json!({"lang": "ar"})), json!({"type": "result", "call": "c_1"}), json!({"type": "error", "call": "c_1", "code": "bad_message"}), json!({"type": "later"})] {
        assert_eq!(heard(message.clone()), [] as [Value; 0], "{message}");
    }
    way.heard("no JSON");
    way.heard(&format!(r#"{{"type":"result","call":"c_1","line_id":"them-2","text":"{}","of":"ear2","data":{{}}}}"#, "x".repeat(70_000)));
    assert_eq!(way.told(), [] as [Value; 0]);
    let counts = way.counts();
    assert_eq!((counts.results, counts.unread), (15, 12), "{counts:?}");
    // Each by its own name: a line that nobody heard again is something else than a translation that no model gave.
    assert_eq!((counts.unheard, counts.untranslated, counts.undone), (6, 1, 1), "{counts:?}");
}

/// They name their lines themselves, so the message has none.
#[test]
fn cards_sentences_and_the_agreement_reach_the_record_as_the_checks_wrote_them() {
    let mut way = rig();
    way.ready(READY);
    way.told();
    let result = |call: &str, of: &str, data: &Value| json!({"type": "result", "call": call, "of": of, "data": data}).to_string();
    let made_from = json!([{"line_id": "them-2", "text": "It is 15."}]);
    let all = [
        ("card", json!({"made_from": made_from, "item": {"id": "card-1", "check": 1}})),
        ("card_gone", json!({"id": "card-1", "reason": "answered"})),
        ("say", json!({"made_from": made_from, "item": {"id": "say-1", "purpose": "reply"}})),
        ("say_gone", json!({"id": "say-1", "reason": "closed"})),
        ("agreed", json!({"made_from": made_from, "item": {"state": "open", "items": []}, "keeps": ["a-1"]})),
    ];
    for (of, data) in &all {
        way.heard(&result("c_1", of, data));
        assert_eq!(way.told(), [json!({"in": of, "data": data})]);
        way.heard(&result("c_2", of, data));
        way.heard(&result("c_1", of, &json!("no object")));
        assert_eq!(way.told(), [] as [Value; 0], "{of}");
    }
    let counts = way.counts();
    assert_eq!((counts.results, counts.unheard, counts.unread), (5, 0, 10), "{counts:?}");
}

#[test]
fn a_slow_relay_loses_the_moving_words_first_and_never_the_state() {
    let mut way = rig();
    way.ready(READY);
    way.give(0, &state("c_1", "live", "on"));
    let words = said("line.words", json!({"type": "line.words", "call": "c_1"}));
    let last = said("line.final", json!({"type": "line.final", "call": "c_1"}));
    (0..100).for_each(|_| assert!(way.give(1, &words), "never says that the relay is gone"));
    (0..400).for_each(|_| assert!(way.give(1, &last)));
    way.give(2, &state("c_1", "paused", "on"));
    way.give(2, &said("line.final", json!({"type": "line.final", "call": "c_1", "data": "x".repeat(70_000)})));
    let texts = way.taken();
    let count = |kind: &str| texts.iter().filter(|text| text["type"] == kind).count();
    assert_eq!((count("line.words"), count("line.final"), count("call.state")), (15, 240, 2));
    assert_eq!(texts.last().unwrap()["data"]["state"], "paused");
    assert_eq!(way.counts().dropped, 85 + 160 + 1);
    // What waited for too long is of no use to anybody.
    way.give(3, &last);
    way.give(3, &state("c_1", "live", "on"));
    way.give(3, &last);
    way.clock += 4_999;
    assert_eq!(way.next(), Next::Text);
    assert_eq!(way.counts().dropped, 85 + 160 + 1, "not yet");
    way.clock += 1;
    assert_eq!(way.next(), Next::Text);
    let texts = way.taken();
    assert_eq!(texts[0]["type"], "call.state");
}

#[test]
fn names_and_tickets_carry_the_place_of_the_recording() {
    let mut way = rig();
    let name = |id: &str| Name { id: id.into(), kind: None, forms: vec!["Rafid".into()] };
    way.names(vec![name("n1")]);
    way.ticket("t0");
    assert_eq!(way.next(), Next::Nothing, "not without a relay");
    way.ready(READY);
    way.give(60_000, &state("c_1", "live", "on"));
    way.clock += 30;
    way.ticket("t2");
    way.names(vec![name("n2")]);
    let texts = way.taken();
    let kinds: Vec<&str> = texts.iter().map(|text| text["type"].as_str().unwrap()).collect();
    assert_eq!(kinds, ["call.state", "names", "ticket", "names"], "the state first, the names behind it");
    assert_eq!((&texts[1]["data"]["names"][0]["id"], &texts[2]["data"]["token"], &texts[3]["data"]["names"][0]["id"]), (&json!("n1"), &json!("t2"), &json!("n2")));
    for text in &texts[1..] {
        assert_eq!(text["call"], "c_1");
    }
    assert_eq!(texts.iter().skip(1).map(|text| text["at_ms"].as_u64().unwrap()).collect::<Vec<_>>(), [60_000, 60_030, 60_030], "the recording goes on between two messages");
    way.give(70_000, &state("c_1", "paused", "on"));
    way.taken();
    way.clock += 30;
    way.ticket("t3");
    assert_eq!(way.taken()[0]["at_ms"], 70_000, "and stands still in a pause");
}

/// The server gave it while the relay had not heard yet what is recorded: only a state of the call may go then.
#[test]
fn a_ticket_that_comes_before_the_first_state_goes_right_behind_it() {
    let mut way = rig();
    way.ready(READY);
    way.ticket("t2");
    way.ticket("t3");
    assert_eq!(way.next(), Next::Nothing, "the state is the first message of a connection");
    way.give(60_000, &state("c_1", "live", "on"));
    let texts = way.taken();
    assert_eq!(texts.iter().map(|text| text["type"].as_str().unwrap()).collect::<Vec<_>>(), ["call.state", "ticket"], "the newest one, once");
    assert_eq!((&texts[1]["data"]["token"], &texts[1]["at_ms"]), (&json!("t3"), &json!(60_000)));
    // It was for that connection. The next one opens with the newest ticket.
    way.lost();
    way.ready(READY);
    way.ticket("t4");
    way.lost();
    way.ready(READY);
    way.give(70_000, &state("c_1", "live", "on"));
    assert_eq!(way.kinds(), ["call.state"]);
}

#[test]
fn whose_file_is_open_is_read_from_the_state_of_the_call_alone() {
    let picked = |kind, data: Value| Way::picked(&said(kind, json!({"data": data})));
    assert_eq!(picked("call.state", json!({"state": "live", "file_id": "p_james"})), Some(Some("p_james".into())));
    for nobody in [json!({"state": "live"}), json!({"state": "live", "file_id": null})] {
        assert_eq!(picked("call.state", nobody), Some(None));
    }
    assert_eq!(picked("check.card", json!({"file_id": "p_james"})), None);
}

#[test]
fn the_sides_of_a_call_are_read_from_its_state_alone() {
    let sides = json!({"data": {"sides": {"me": {"name": "Me", "lang": "ar"}, "them": {"name": null, "lang": "en"}}}});
    assert!(Way::sides(&said("call.state", sides.clone())).is_some());
    assert!(Way::sides(&said("line.final", sides)).is_none() && Way::sides(&state("c_1", "live", "on")).is_none());
}

/// The person switched the checks off and reads along on the website: the page gets every message, and the relay no work and no
/// sound. When the page is shut, the relay hears no line of the call any more.
#[test]
fn while_a_web_page_follows_every_message_goes_also_with_the_checks_off() {
    let line = said("line.final", json!({"type": "line.final", "call": "c_1"}));
    let job = Out::Do(serde_json::from_value::<Job>(json!({"do": "translate", "data": {"line_id": "them-1", "text": "Yes.", "from": "en", "to": "ar", "keep": []}})).unwrap());
    let mut way = rig();
    way.names(vec![Name { id: "n1".into(), kind: None, forms: vec!["Rafid".into()] }]);
    way.ready(READY);
    way.give(0, &state("c_1", "live", "off"));
    way.give(1, &line);
    assert_eq!(way.kinds(), ["call.state"], "nobody follows");
    way.pages(1, false);
    assert_eq!(way.told(), ["new"], "it has what it needs");
    for _ in 0..2 {
        way.give(2, &line);
        way.give(2, &job);
    }
    assert_eq!((way.kinds(), way.sound()), (vec!["line.final".to_string(); 2], Sound::Unwanted));
    // The checks go off while the page is open: what waited for the checks goes, what the page needs stays.
    way.give(3, &state("c_1", "live", "on"));
    way.kinds();
    way.give(4, &line);
    way.give(4, &job);
    way.give(5, &state("c_1", "live", "off"));
    assert_eq!(way.kinds(), ["line.final", "call.state"]);
    // Nobody follows any more. A line that still waited does not go either.
    way.give(6, &line);
    way.ticket("t2");
    way.pages(0, false);
    way.give(7, &line);
    assert_eq!(way.kinds(), ["ticket"]);
    // A relay that comes back says it anew.
    way.pages(2, false);
    way.lost();
    way.ready(READY);
    way.give(8, &line);
    assert_eq!(way.kinds(), ["call.state"]);
}

/// A page counts the messages: one that is left out costs it the whole call again.
#[test]
fn for_a_web_page_no_message_is_left_out_because_it_is_late() {
    let words = said("line.words", json!({"type": "line.words", "call": "c_1"}));
    let job = Out::Do(serde_json::from_value::<Job>(json!({"do": "translate", "data": {"line_id": "them-1", "text": "Yes.", "from": "en", "to": "ar", "keep": []}})).unwrap());
    for (pages, moving, late) in [(0, 15, 0), (1, 100, 100)] {
        let mut way = rig();
        way.ready(READY);
        way.give(0, &state("c_1", "live", "on"));
        way.pages(pages, false);
        (0..100).for_each(|_| assert!(way.give(1, &words)));
        assert_eq!(way.kinds().len(), 1 + moving, "{pages} pages");
        way.give(2, &job);
        (0..100).for_each(|_| assert!(way.give(2, &words)));
        way.give(2, &job);
        way.clock += 5_000;
        way.next();
        let kinds = way.kinds();
        assert_eq!(kinds.iter().filter(|kind| *kind == "line.words").count(), late, "{pages} pages");
        assert!(kinds.iter().filter(|kind| *kind == "job").count() <= 1, "work that is too late is of no use to anybody: {kinds:?}");
        // There is an end to it: a line that takes nothing for long gets the whole call later.
        (0..600).for_each(|_| assert!(way.give(3, &words)));
        assert_eq!(way.kinds().len(), if pages == 0 { 16 } else { 256 });
    }
}

/// The whole call for a page that opens in the middle: its first part goes in its place between the messages, and each of the
/// others when nothing else waits.
#[test]
fn the_whole_call_goes_in_parts_behind_everything_that_was_said_before_it() {
    let line = said("line.final", json!({"type": "line.final", "call": "c_1"}));
    let mut way = rig();
    way.way.whole(whole(3, 10));
    way.ready(READY);
    way.give(0, &state("c_1", "live", "on"));
    way.way.whole(whole(3, 10));
    assert_eq!((way.next(), way.kinds()), (Next::Text, vec!["call.state".to_string()]), "nobody asked for it");
    way.told();
    way.pages(1, true);
    assert_eq!(way.told(), ["whole"]);
    way.give(1, &line);
    way.way.whole(whole(3, 10));
    assert_eq!(way.next(), Next::Text);
    way.way.take();
    assert_eq!(way.next(), Next::FirstPart);
    assert!(way.way.take().unwrap().contains(r#""part":1"#));
    // It never waits so long that it is of no use, and what is said meanwhile goes between its parts.
    way.clock += 60_000;
    assert_eq!(way.next(), Next::Part);
    way.give(2, &line);
    assert_eq!((way.next(), way.kinds()), (Next::Text, ["line.final", "part 2", "part 3"].map(String::from).to_vec()));
    assert_eq!(way.next(), Next::Nothing);

    // Another page asks before the last part has gone: the newer call takes the place of the rest.
    way.way.whole(whole(5, 10));
    way.way.take();
    way.pages(2, true);
    way.way.whole(whole(2, 10));
    assert_eq!(way.kinds(), ["part 1", "part 2"]);
    // A part the relay would not take: it gets none, so that no page waits for the missing one.
    way.way.whole(whole(2, 70_000));
    assert_eq!(way.next(), Next::Nothing);
    // The pages are shut, or the relay is gone.
    way.way.whole(whole(3, 10));
    way.pages(0, false);
    assert_eq!(way.next(), Next::Nothing);
    way.pages(1, true);
    way.way.whole(whole(3, 10));
    way.lost();
    way.ready(READY);
    way.give(3, &state("c_1", "live", "on"));
    assert_eq!(way.kinds(), ["call.state"]);
}

/// The relay gives a page nothing before the first part, and counts from its number on. A message from after it that came first
/// would be missing there: every page would wait again, and ask for the whole call again, for as long as the line is slow.
#[test]
fn a_message_from_after_the_whole_call_never_goes_before_its_first_part() {
    let of = |kind: &'static str| said(kind, json!({"type": kind, "call": "c_1"}));
    let open = || {
        let mut way = rig();
        way.ready(READY);
        way.give(0, &state("c_1", "live", "on"));
        way.pages(1, true);
        way.kinds();
        way
    };
    let row = |kinds: &[&str]| kinds.iter().map(|kind| kind.to_string()).collect::<Vec<_>>();
    let mut way = open();
    way.give(1, &of("line.final"));
    way.way.whole(whole(3, 10));
    way.give(2, &of("line.settled"));
    // However long it waits: the words of a moving line come too, and it is never too late for it.
    way.clock += 60_000;
    way.give(3, &of("line.words"));
    assert_eq!(way.kinds(), row(&["line.final", "part 1", "line.settled", "line.words", "part 2", "part 3"]));
    // A newer whole call takes the place of all of the older one, wherever its first part stands.
    way.way.whole(whole(3, 10));
    way.give(4, &of("line.final"));
    way.way.whole(whole(2, 10));
    way.give(5, &of("line.settled"));
    assert_eq!(way.kinds(), row(&["line.final", "part 1", "line.settled", "part 2"]));
    // The pages are shut, also with the checks off, or the relay is gone: no part of it goes.
    for checks in ["on", "off"] {
        let mut way = open();
        way.give(1, &state("c_1", "live", checks));
        way.way.whole(whole(3, 10));
        way.pages(0, false);
        assert_eq!(way.kinds(), row(&["call.state"]), "{checks}");
    }
    way.way.whole(whole(3, 10));
    way.lost();
    way.ready(READY);
    way.give(6, &state("c_1", "live", "on"));
    assert_eq!(way.kinds(), row(&["call.state"]));
    // The last word of the call goes behind it as well.
    let mut way = open();
    way.way.whole(whole(1, 10));
    way.give(7, &state("c_1", "ended", "on"));
    assert_eq!((way.next(), way.kinds()), (Next::FirstPart, row(&["part 1", "call.state"])));
}

#[test]
fn pages_of_another_record_or_without_a_number_are_no_pages() {
    let line = said("line.final", json!({"type": "line.final", "call": "c_1"}));
    let mut way = rig();
    way.ready(READY);
    way.give(0, &state("c_1", "live", "off"));
    way.told();
    way.kinds();
    for says in [json!({"call": "c_2", "count": 1, "whole": true}), json!({"count": 1, "whole": true}), json!({"call": "c_1", "whole": true}), json!({"call": "c_1", "count": 0, "whole": true})] {
        let mut says = says;
        says["type"] = json!("viewers");
        way.heard(&says.to_string());
        way.give(1, &line);
        assert_eq!((way.told(), way.kinds()), (vec![], vec![]), "{says}");
    }
    assert_eq!(way.counts().unread, 3);
}

const USED_UP: &str = r#"{"type":"checks","call":"c_1","state":"on","code":"no_more_answers","message":"Suggested answers are used up for this call. Captions and checks continue."}"#;

/// The relay says it in three ways: in `ready`, when it changes, and once with the reason when the call's money for it is used up.
#[test]
fn whether_somebody_can_write_a_sentence_reaches_the_record() {
    let mut way = rig();
    way.ready(READY);
    way.told();
    let mut heard = |message: &str| {
        way.heard(message);
        way.told()
    };
    let is = |data: Value| vec![json!({"in": "sentences", "data": data})];
    assert_eq!(heard(USED_UP), is(json!({"state": "off", "why": "used_up"})), "and not that the relay is back: it was never away");
    assert_eq!(heard(r#"{"type":"sentences","call":"c_1","state":"off"}"#), is(json!({"state": "off"})));
    assert_eq!(heard(r#"{"type":"sentences","state":"on"}"#), is(json!({"state": "on"})), "before the relay knows the name of the call");
    // Each connection says it anew, and says nothing while somebody can.
    assert_eq!(heard(&READY.replace("true}", r#"true,"sentences":"off"}"#))[..1], is(json!({"state": "off"})));
    assert_eq!(heard(READY)[..1], is(json!({"state": "on"})));
    // A state of a later relay: no button that does nothing.
    assert_eq!(heard(r#"{"type":"sentences","call":"c_1","state":"later"}"#), is(json!({"state": "off"})));
    assert_eq!(heard(&READY.replace("true}", r#"true,"sentences":"later"}"#))[..1], is(json!({"state": "off"})));
    for other in [USED_UP.replace("c_1", "c_2"), r#"{"type":"sentences","call":"c_2","state":"off"}"#.into(), r#"{"type":"sentences"}"#.into()] {
        assert_eq!(heard(&other), [] as [Value; 0], "{other}");
    }
}

const SIMPLER: &str = r#"{"type":"translator","call":"c_1","state":"used_up","message":"The best translator is used up for this call. Translation goes on with a simpler one."}"#;

/// The first translator's money is used up. Each connection hears it, and the record says it once, with the moment at which it came.
#[test]
fn a_record_says_once_from_when_on_a_simpler_translator_goes_on() {
    let mut way = rig();
    way.ready(READY);
    way.told();
    let mut heard = |message: &str| {
        way.heard(message);
        way.told()
    };
    let is = vec![json!({"in": "translator", "data": {"state": "used_up"}})];
    assert_eq!(heard(SIMPLER), is);
    assert_eq!(heard(&SIMPLER.replace(r#""call":"c_1","#, "")), is, "before the relay knows the name of the call");
    // Another call, and a word of a later relay.
    for other in [SIMPLER.replace("c_1", "c_2"), SIMPLER.replace("used_up", "nearly"), r#"{"type":"translator","call":"c_1"}"#.into()] {
        assert_eq!(heard(&other), [] as [Value; 0], "{other}");
    }

    let mut call = Joined::new();
    let from = |call: &Joined| call.states.last().unwrap()["translator_used_up_ms"].clone();
    assert_eq!(from(&call), Value::Null);
    call.put(json!({"in": "end", "data": {"side": "them", "ear_line": 1, "start_ms": 100, "end_ms": 900, "text": "We can pay 4,500 on Friday.", "lang": "en"}}));
    let before = call.states.len();
    call.relay(SIMPLER);
    let first = from(&call);
    assert!(first.is_u64(), "{first}");
    assert_eq!(call.states.len(), before + 1);
    // The connection is lost, and the new one hears it again: no second time, and no other moment.
    let lost = call.way.lost();
    call.hand_on(lost);
    call.ready(READY);
    call.put(json!({"in": "end", "data": {"side": "me", "ear_line": 2, "start_ms": 2_000, "end_ms": 2_900, "text": "Friday is good.", "lang": "en"}}));
    let before = call.states.len();
    call.relay(SIMPLER);
    call.relay(SIMPLER);
    assert_eq!((from(&call), call.states.len()), (first, before));
    // Nothing else changes: captions, checks and answers go on.
    let state = call.states.last().unwrap();
    assert_eq!((state["captions"].as_str(), state["checks"].as_str(), state["sentences"].as_str(), state["state"].as_str()), (Some("on"), Some("on"), None, Some("live")));
}

/// Both sides speak Arabic and Urdu after all, and there is more money for that: the relay takes its word back. The record does too, and says
/// the real end when it comes, at its own place.
#[test]
fn a_record_takes_it_back_when_the_first_translator_is_there_again() {
    let back = SIMPLER.replace("used_up", "on");
    let mut way = rig();
    way.ready(READY);
    way.told();
    way.heard(&back);
    assert_eq!(way.told(), vec![json!({"in": "translator", "data": {"state": "on"}})]);
    way.heard(&back.replace("c_1", "c_2"));
    assert_eq!(way.told(), [] as [Value; 0], "another call");

    let mut call = Joined::new();
    let from = |call: &Joined| call.states.last().unwrap()["translator_used_up_ms"].clone();
    let line = |call: &mut Joined, n: u64| call.put(json!({"in": "end", "data": {"side": "them", "ear_line": n, "start_ms": n * 1_000, "end_ms": n * 1_000 + 900, "text": "We can pay on Friday.", "lang": "en"}}));
    line(&mut call, 1);
    let before = call.states.len();
    call.relay(&back);
    assert_eq!((from(&call), call.states.len()), (Value::Null, before), "nobody has heard of an end");
    call.relay(SIMPLER);
    let first = from(&call).as_u64().expect("it is used up");
    // The word is lost with the connection. The next one says it.
    let lost = call.way.lost();
    call.hand_on(lost);
    assert_eq!(from(&call), json!(first));
    call.ready(READY);
    call.relay(&back);
    assert_eq!(from(&call), Value::Null);
    let before = call.states.len();
    call.relay(&back);
    assert_eq!(call.states.len(), before);
    line(&mut call, 2);
    call.relay(SIMPLER);
    let second = from(&call).as_u64().expect("it is used up again");
    assert!(second > first, "{first} {second}");
    call.relay(SIMPLER);
    assert_eq!(from(&call), json!(second));
}

/// The relay says it in `ready`, where a missing word means that it has nothing, and whenever it changes.
#[test]
fn what_the_checks_have_of_the_file_reaches_the_record() {
    let mut way = rig();
    way.ready(READY);
    way.told();
    let mut heard = |message: &str| {
        way.heard(message);
        way.told()
    };
    let is = |data: Value| vec![json!({"in": "pack", "data": data})];
    assert_eq!(heard(READY)[2..], is(json!({"state": "none"})));
    assert_eq!(heard(&READY.replace("true}", r#"true,"pack":"reading","file_id":"p_1"}"#))[2..], is(json!({"state": "reading", "file_id": "p_1"})));
    assert_eq!(heard(r#"{"type":"pack","call":"c_1","state":"ready","file_id":"p_1"}"#), is(json!({"state": "ready", "file_id": "p_1"})));
    assert_eq!(heard(r#"{"type":"pack","state":"none"}"#), is(json!({"state": "none"})), "before the relay knows the name of the call");
    // A state of a later relay: nobody says "nothing to fix" on a word nobody knows.
    assert_eq!(heard(r#"{"type":"pack","call":"c_1","state":"nearly"}"#), is(json!({"state": "reading"})));
    for other in [r#"{"type":"pack","call":"c_2","state":"ready"}"#, r#"{"type":"pack","call":"c_1"}"#] {
        assert_eq!(heard(other), [] as [Value; 0], "{other}");
    }
    assert_eq!(heard(&READY.replace("c_1", "c_2")), [] as [Value; 0]);
}

/// The names stand in the person's file, and the relay has it. Without them here a name that a translation changed has no mark.
#[test]
fn the_names_that_the_relay_has_of_the_file_reach_the_record() {
    let mut way = rig();
    way.ready(READY);
    way.told();
    let mut heard = |message: &str| {
        way.heard(message);
        way.told()
    };
    let list = json!([{"id": "n-c1", "kind": "person", "forms": ["Rafid", "رافد"]}, {"id": "n-2", "forms": ["Zentrix"]}]);
    let said = |call: &str, names: &Value| json!({"type": "names", "call": call, "file_id": "p_1", "names": names}).to_string();
    assert_eq!(heard(&said("c_1", &list)), [json!({"in": "file_names", "data": {"file_id": "p_1", "names": list}})]);
    assert_eq!(heard(r#"{"type":"names","call":"c_1","names":[]}"#), [json!({"in": "file_names", "data": {"names": []}})]);
    for other in [said("c_2", &list), said("c_1", &json!("Rafid")), said("c_1", &json!([{"id": "n-1"}])), r#"{"type":"names","call":"c_1"}"#.into()] {
        assert_eq!(heard(&other), [] as [Value; 0], "{other}");
    }
}

#[test]
fn whether_a_model_looks_at_the_lines_reaches_the_record() {
    let mut way = rig();
    way.ready(READY);
    way.told();
    let mut heard = |message: &str| {
        way.heard(message);
        way.told()
    };
    let is = |state: &str| vec![json!({"in": "looks", "data": {"state": state}})];
    // Each connection says it anew, and says nothing while one does.
    assert_eq!(heard(READY)[1..2], is("on"));
    assert_eq!(heard(&READY.replace("true}", r#"true,"looks":"off"}"#))[1..2], is("off"));
    assert_eq!(heard(r#"{"type":"looks","call":"c_1","state":"on"}"#), is("on"));
    assert_eq!(heard(r#"{"type":"looks","state":"off"}"#), is("off"), "before the relay knows the name of the call");
    assert_eq!(heard(r#"{"type":"looks","call":"c_1","state":"later"}"#), is("off"), "a state of a later relay");
    for other in [r#"{"type":"looks","call":"c_2","state":"off"}"#, r#"{"type":"looks","call":"c_1"}"#] {
        assert_eq!(heard(other), [] as [Value; 0], "{other}");
    }
}

/// A pretend relay and the record of the call, as an app joins them.
struct Joined {
    way: Way,
    keeper: Keeper,
    at: u64,
    states: Vec<Value>,
    /// The kinds of the messages about cards and sentences.
    checks: Vec<&'static str>,
    /// The newest card, as the window gets it.
    card: Value,
    jobs: usize,
    /// The newest line, and the jobs for a translation as the relay reads them.
    line: Value,
    translate: Vec<Value>,
}

impl Joined {
    fn new() -> Self {
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "ur"}, "them": {"lang": "en"}}});
        let (keeper, first) = Keeper::new("c_1", Now { steady_ms: 0, rec_ms: 0 }, serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: true });
        let mut joined = Self { way: Way::new("c_1".into(), 0), keeper, at: 0, states: Vec::new(), checks: Vec::new(), card: Value::Null, jobs: 0, line: Value::Null, translate: Vec::new() };
        joined.take(first);
        joined.ready(READY);
        joined
    }
    fn now(&mut self) -> Now {
        self.at += 100;
        Now { steady_ms: self.at, rec_ms: self.at }
    }
    fn take(&mut self, outs: Vec<Out>) {
        let now = Now { steady_ms: self.at, rec_ms: self.at };
        for out in outs {
            self.way.give(now, &out);
            match out {
                Out::Send(message) if message.kind == "call.state" => self.states.push(serde_json::from_str::<Value>(&message.json).unwrap()["data"].take()),
                Out::Send(message) if message.kind.starts_with("check.") || message.kind.starts_with("say.") => {
                    self.checks.push(message.kind);
                    if message.kind == "check.card" {
                        self.card = serde_json::from_str::<Value>(&message.json).unwrap()["data"]["card"].take();
                    }
                }
                Out::Send(message) => {
                    let line = serde_json::from_str::<Value>(&message.json).unwrap()["data"]["line"].take();
                    if line.is_object() {
                        self.line = line;
                    }
                }
                Out::Do(job) => {
                    let job = serde_json::to_value(&job).unwrap();
                    if job["do"] == "translate" {
                        self.translate.push(job["data"].clone());
                    }
                    self.jobs += 1;
                }
            }
        }
    }
    /// The relay answers the newest job for a translation, as it does: the words of the job, and its `again`.
    fn translated(&mut self, text: &str) {
        let job = self.translate.last().expect("a job").clone();
        let data = json!({"text": text, "again": job["again"] == true});
        self.relay(&json!({"type": "result", "call": "c_1", "line_id": job["line_id"], "text": job["text"], "of": "translation", "data": data}).to_string());
    }
    /// The translation that stands there: its text, its state, and whether it has a mark.
    fn shown(&self) -> (&str, &str, bool) {
        let translation = &self.line["translation"];
        (translation["text"].as_str().unwrap(), translation["state"].as_str().unwrap(), translation.get("doubt").is_some())
    }
    fn hand_on(&mut self, says: Says) {
        let now = self.now();
        let outs = match says {
            Says::Is(relay) => self.keeper.take(now, Input::Relay(relay)),
            Says::Result(text) => self.keeper.take_json(now, &text),
            Says::Whole => Vec::new(),
        };
        self.take(outs);
    }
    fn ready(&mut self, message: &str) {
        let says = self.way.ready(self.at, message);
        self.hand_on(says);
        self.relay(message);
    }
    fn relay(&mut self, message: &str) {
        for says in self.way.heard(message) {
            self.hand_on(says);
        }
    }
    fn put(&mut self, input: Value) {
        let now = self.now();
        let outs = self.keeper.take(now, serde_json::from_value(input).unwrap());
        self.take(outs);
    }
    /// The jobs that go out for a press on "Help me".
    fn ask(&mut self) -> usize {
        let (before, id) = (self.jobs, format!("k-{}", self.at));
        self.put(json!({"in": "command", "data": {"v": 1, "command": "say.ask", "command_id": id, "call": "c_1", "data": {"text": "When can they start?"}}}));
        self.jobs - before
    }
    fn command(&mut self, command: &str, data: Value) {
        let id = format!("k-{}", self.at);
        self.put(json!({"in": "command", "data": {"v": 1, "command": command, "command_id": id, "call": "c_1", "data": data}}));
    }
    /// Our user picks whose file it is, or that it is nobody's.
    fn pick(&mut self, file_id: Option<&str>) {
        self.command("file.pick", json!({"file_id": file_id}));
    }
    fn has(&mut self, state: &str, file_id: Option<&str>) {
        self.relay(&json!({"type": "pack", "call": "c_1", "state": state, "file_id": file_id}).to_string());
    }
    fn pack(&self) -> &str {
        self.states.last().unwrap()["pack"]["state"].as_str().unwrap_or("none")
    }
    /// The files for which a reader may have said that nothing has to be fixed, since the state number `from`.
    fn were_checked(&self, from: usize) -> Vec<Option<&str>> {
        let is_checked = |state: &&Value| state["checks"] == "on" && state["pack"]["state"] == "ready";
        self.states[from..].iter().filter(is_checked).map(|state| state["file_id"].as_str()).collect()
    }
    fn sentences(&self) -> (Option<&str>, Option<&str>) {
        let state = self.states.last().unwrap();
        (state["sentences"].as_str(), state["sentences_why"].as_str())
    }
    fn checks(&self) -> (Option<&str>, Option<&str>) {
        let state = self.states.last().unwrap();
        (state["checks"].as_str(), state["checks_why"].as_str())
    }
    /// The relay says something about the checks.
    fn checks_are(&mut self, state: &str, code: &str) {
        self.relay(&json!({"type": "checks", "call": "c_1", "state": state, "code": code, "message": "…"}).to_string());
    }
}

#[test]
fn checks_that_are_used_up_say_so_until_a_ticket_brings_more() {
    const PAUSED: (Option<&str>, Option<&str>) = (Some("paused"), None);
    const NONE_LEFT: (Option<&str>, Option<&str>) = (Some("paused"), Some("used_up"));
    const ON: (Option<&str>, Option<&str>) = (Some("on"), None);
    let mut call = Joined::new();
    call.checks_are("paused", "too_much_sound");
    assert_eq!(call.checks(), PAUSED, "a pause for a moment has no reason that our user is told");
    call.checks_are("on", "resumed");
    let before = call.states.len();
    call.checks_are("paused", "no_money");
    assert_eq!((call.checks(), call.states.len()), (NONE_LEFT, before + 1));
    // Said again, a line that nobody could hear again, and a connection that is lost bring none back.
    call.checks_are("paused", "no_money");
    call.checks_are("on", "no_more_tries");
    let lost = call.way.lost();
    call.hand_on(lost);
    assert_eq!((call.checks(), call.states.len()), (NONE_LEFT, before + 1), "it is said once");
    // Everything else goes on: the captions, and the sentences for as long as there are some.
    let state = call.states.last().unwrap();
    assert_eq!((state["captions"].as_str(), state["state"].as_str(), call.sentences()), (Some("on"), Some("live"), (None, None)));
    // A new connection says it anew.
    call.ready(READY);
    assert_eq!(call.checks(), ON);
    call.checks_are("paused", "no_money");
    assert_eq!(call.checks(), NONE_LEFT);
    // Our user switches them off and on again: the reason belongs only to the pause.
    call.put(json!({"in": "call", "data": {"checks": "off"}}));
    assert_eq!(call.checks(), (Some("off"), None));
    call.put(json!({"in": "call", "data": {"checks": "on"}}));
    assert_eq!(call.checks(), NONE_LEFT);
    // Only the relay knows the reason, whatever the app writes there.
    call.checks_are("on", "resumed");
    call.put(json!({"in": "call", "data": {"checks_why": "used_up"}}));
    assert_eq!(call.checks(), ON);
    // The ticket ended it: what stops for a moment after it is only that.
    call.checks_are("paused", "too_much_sound");
    assert_eq!(call.checks(), PAUSED);
}

#[test]
fn a_language_that_is_not_open_is_said_until_the_relay_takes_the_call_again() {
    const NOT_OPEN: (Option<&str>, Option<&str>) = (Some("paused"), Some("language"));
    let mut call = Joined::new();
    let before = call.states.len();
    call.hand_on(Says::Is(There::Language));
    assert_eq!((call.checks(), call.states.len()), (NOT_OPEN, before + 1));
    // The connection ends after it, and the server says it again: it is said once, and the captions go on.
    let lost = call.way.lost();
    call.hand_on(lost);
    call.hand_on(Says::Is(There::Language));
    assert_eq!((call.checks(), call.states.len()), (NOT_OPEN, before + 1));
    assert_eq!(call.states.last().unwrap()["captions"], "on");
    // The call is in an open language now.
    call.ready(READY);
    assert_eq!(call.checks(), (Some("on"), None));
    // The newest reason counts.
    call.checks_are("paused", "no_money");
    call.hand_on(Says::Is(There::Language));
    assert_eq!(call.checks(), NOT_OPEN);
}

#[test]
fn while_nobody_knows_the_language_that_is_said_and_not_that_it_is_not_ready() {
    const UNKNOWN: (Option<&str>, Option<&str>) = (Some("paused"), Some("language_unknown"));
    let mut call = Joined::new();
    let before = call.states.len();
    call.hand_on(Says::Is(There::LanguageUnknown));
    call.hand_on(Says::Is(There::LanguageUnknown));
    assert_eq!((call.checks(), call.states.len()), (UNKNOWN, before + 1), "said once");
    assert_eq!(call.states.last().unwrap()["captions"], "on");
    // It is heard, and it is a closed one.
    call.hand_on(Says::Is(There::Language));
    assert_eq!((call.checks(), call.states.len()), ((Some("paused"), Some("language")), before + 2));
    // Then nobody is sure of it any more, and then it is an open one.
    call.hand_on(Says::Is(There::LanguageUnknown));
    assert_eq!(call.checks(), UNKNOWN);
    call.ready(READY);
    assert_eq!(call.checks(), (Some("on"), None));
}

#[test]
fn a_card_and_a_sentence_of_the_relay_come_into_the_window_and_leave_it() {
    let mut call = Joined::new();
    let text = "We can pay 4,500 on Friday.";
    call.put(json!({"in": "end", "data": {"side": "them", "ear_line": 1, "start_ms": 100, "end_ms": 900, "text": text, "lang": "en"}}));
    let settled = json!({"shown": {"text": text, "from": "ear1"}, "ears": 2, "facts": []});
    call.relay(&json!({"type": "result", "call": "c_1", "line_id": "them-1", "text": text, "of": "ear2", "data": settled}).to_string());
    let item = json!({"id": "card-1", "check": 5, "level": "amber", "title_key": "check.promise", "why": {"line_id": "them-1"},
        "proof": [{"kind": "user", "text": "x", "at": "2026-12-01"}]});
    let card = json!({"made_from": [{"line_id": "them-1", "text": text}], "item": item});
    call.relay(&json!({"type": "result", "call": "c_1", "of": "card", "data": card}).to_string());
    assert_eq!(call.checks, ["check.card"]);
    call.relay(&json!({"type": "result", "call": "c_1", "of": "card_gone", "data": {"id": "card-1", "reason": "answered"}}).to_string());
    assert_eq!(call.checks, ["check.card", "check.gone"]);
    let item = json!({"id": "say-1", "purpose": "reply", "lang": "en", "text": "Friday is fine for us.", "why": {"line_id": "them-1"}});
    let say = json!({"made_from": [{"line_id": "them-1", "text": text}], "item": item});
    call.relay(&json!({"type": "result", "call": "c_1", "of": "say", "data": say}).to_string());
    call.relay(&json!({"type": "result", "call": "c_1", "of": "say_gone", "data": {"id": "say-1", "reason": "closed"}}).to_string());
    assert_eq!(call.checks[2..], ["say.text", "say.gone"]);
}

/// The word "test" on a card is written by the relay alone: the record hands it on, and puts it on no other card.
#[test]
fn a_card_that_is_only_tried_says_so_in_the_window() {
    for trial in [None, Some(true)] {
        let mut call = Joined::new();
        let text = "We can pay 4,500 on Friday.";
        call.put(json!({"in": "end", "data": {"side": "them", "ear_line": 1, "start_ms": 100, "end_ms": 900, "text": text, "lang": "en"}}));
        let settled = json!({"shown": {"text": text, "from": "ear1"}, "ears": 2, "facts": []});
        call.relay(&json!({"type": "result", "call": "c_1", "line_id": "them-1", "text": text, "of": "ear2", "data": settled}).to_string());
        let mut item = json!({"id": "card-1", "check": 5, "level": "amber", "title_key": "check.promise", "why": {"line_id": "them-1"},
            "proof": [{"kind": "user", "text": "x", "at": "2026-12-01"}]});
        if let Some(trial) = trial {
            item["trial"] = json!(trial);
        }
        let card = json!({"made_from": [{"line_id": "them-1", "text": text}], "item": item});
        call.relay(&json!({"type": "result", "call": "c_1", "of": "card", "data": card}).to_string());
        assert_eq!((call.card["id"].as_str(), call.card.get("trial").and_then(Value::as_bool)), (Some("card-1"), trial));
    }
}

/// The whole way of a translation: the record gives the job, the relay answers, and the line has it. When the first one may have
/// lost a "not", the second job goes out, and only its answer is shown.
#[test]
fn a_translation_of_the_relay_comes_into_the_line() {
    let line = |call: &mut Joined, text: &str| {
        call.put(json!({"in": "end", "data": {"side": "them", "ear_line": 1, "start_ms": 100, "end_ms": 900, "text": text, "lang": "en"}}));
        let settled = json!({"shown": {"text": text, "from": "ear1"}, "ears": 2, "facts": []});
        call.relay(&json!({"type": "result", "call": "c_1", "line_id": "them-1", "text": text, "of": "ear2", "data": settled}).to_string());
    };
    let mut call = Joined::new();
    line(&mut call, "We will send the goods.");
    assert_eq!((call.translate.len(), call.shown()), (1, ("", "moving", false)));
    call.translated("ہم سامان بھیجیں گے۔");
    assert_eq!((call.translate.len(), call.shown()), (1, ("ہم سامان بھیجیں گے۔", "settled", false)));

    let mut call = Joined::new();
    line(&mut call, "We don't have the drawings and we can't start.");
    call.translated("ہمارے پاس نقشے نہیں ہیں اور ہم شروع کر سکتے ہیں۔");
    assert_eq!(call.shown().1, "moving", "one of its two nots may be lost");
    assert_eq!(call.translate.iter().map(|job| job["again"] == true).collect::<Vec<_>>(), [false, true]);
    let right = "ہمارے پاس نقشے نہیں ہیں اور ہم شروع نہیں کر سکتے۔";
    call.translated(right);
    assert_eq!(call.shown(), (right, "settled", false));
}

#[test]
fn answers_that_are_used_up_stay_so_until_the_call_ends_and_everything_else_goes_on() {
    let mut call = Joined::new();
    assert_eq!((call.ask(), call.sentences()), (1, (None, None)), "a call begins with sentences");
    let before = call.states.len();
    call.relay(USED_UP);
    assert_eq!((call.sentences(), call.states.len()), ((Some("off"), Some("used_up")), before + 1));
    assert_eq!(call.ask(), 0, "nobody is asked for what cannot come");
    // The relay says it once more without the reason, comes back, and even takes it back: it is said once, and stays.
    for again in [r#"{"type":"sentences","call":"c_1","state":"off"}"#, USED_UP, r#"{"type":"sentences","call":"c_1","state":"on"}"#] {
        call.relay(again);
    }
    assert_eq!((call.sentences(), call.states.len()), ((Some("off"), Some("used_up")), before + 1));
    let lost = call.way.lost();
    call.hand_on(lost);
    call.ready(READY);
    assert_eq!((call.ask(), call.sentences()), (0, (Some("off"), Some("used_up"))));
    // Captions and checks go on.
    let state = call.states.last().unwrap();
    assert_eq!((state["captions"].as_str(), state["checks"].as_str(), state["state"].as_str()), (Some("on"), Some("on"), Some("live")));
    let jobs = call.jobs;
    call.put(json!({"in": "end", "data": {"side": "them", "ear_line": 1, "start_ms": 100, "end_ms": 900, "text": "We can pay 4,500 on Friday.", "lang": "en"}}));
    assert!(call.jobs > jobs, "a line is still heard again and translated");
    call.put(json!({"in": "call", "data": {"state": "ended"}}));
    assert_eq!(call.sentences(), (Some("off"), Some("used_up")));
    assert_eq!(Joined::new().sentences(), (None, None), "the next call begins with sentences");
}

#[test]
fn sentences_that_nobody_can_write_for_now_come_back() {
    let mut call = Joined::new();
    let off = READY.replace("true}", r#"true,"sentences":"off"}"#);
    call.ready(&off);
    assert_eq!((call.ask(), call.sentences()), (0, (Some("off"), None)), "without a reason nobody is told that they are used up");
    call.relay(r#"{"type":"sentences","call":"c_1","state":"on"}"#);
    assert_eq!((call.ask(), call.sentences()), (1, (Some("on"), None)));
}

/// The state says it for the windows. The second ear needs no model, so it goes on, and nobody has to say their "yes" for them.
#[test]
fn a_line_is_still_heard_again_while_no_model_looks_at_it() {
    let mut call = Joined::new();
    let looks = |call: &Joined| call.states.last().unwrap()["looks"].as_str().map(str::to_string);
    let say = |call: &mut Joined, state: &str| call.relay(&json!({"type": "looks", "call": "c_1", "state": state}).to_string());
    let before = call.states.len();
    say(&mut call, "on");
    assert_eq!((looks(&call), call.states.len()), (None, before), "nobody has to be told of what was never off");
    say(&mut call, "off");
    say(&mut call, "off");
    assert_eq!((looks(&call).as_deref(), call.states.len()), (Some("off"), before + 1));
    let state = call.states.last().unwrap();
    assert_eq!((state["checks"].as_str(), state["captions"].as_str(), call.sentences()), (Some("on"), Some("on"), (None, None)));
    let jobs = call.jobs;
    call.put(json!({"in": "end", "data": {"side": "them", "ear_line": 1, "start_ms": 100, "end_ms": 900, "text": "We can pay 4,500 on Friday.", "lang": "en"}}));
    assert!(call.jobs > jobs);
    say(&mut call, "on");
    assert_eq!(looks(&call).as_deref(), Some("on"));
    // A connection that comes back begins it anew.
    say(&mut call, "off");
    let lost = call.way.lost();
    call.hand_on(lost);
    call.ready(READY);
    assert_eq!(looks(&call).as_deref(), Some("on"));
}

/// "Nothing to fix" stands on it, so no state of the call says more than the relay has.
#[test]
fn the_file_is_ready_only_while_the_relay_has_it() {
    let mut call = Joined::new();
    let before = call.states.len();
    call.relay(READY);
    assert_eq!((call.pack(), call.states.len()), ("none", before), "a relay that says nothing of a file changes nothing");
    call.pick(Some("p_james"));
    assert_eq!(call.pack(), "none", "picked, and nobody has it yet");
    call.has("reading", None);
    assert_eq!(call.pack(), "reading");
    call.has("ready", Some("p_james"));
    assert_eq!((call.pack(), call.were_checked(0)), ("ready", vec![Some("p_james")]));
    let before = call.states.len();
    call.has("ready", None);
    assert_eq!(call.states.len(), before, "nothing is said twice");
    // The server is away for a moment, and there again.
    call.has("none", None);
    assert_eq!(call.pack(), "none");
    call.has("ready", None);
    assert_eq!(call.pack(), "ready");
}

#[test]
fn another_file_is_not_ready_because_the_old_one_was() {
    let mut call = Joined::new();
    call.pick(Some("p_james"));
    call.has("ready", Some("p_james"));
    let before = call.states.len();
    call.pick(Some("p_sara"));
    assert_eq!((call.states.last().unwrap()["file_id"].as_str(), call.pack()), (Some("p_sara"), "reading"));
    // What the relay said before it heard of the new one.
    call.has("ready", Some("p_james"));
    assert_eq!((call.pack(), call.were_checked(before)), ("reading", vec![]));
    call.has("ready", Some("p_sara"));
    assert_eq!(call.were_checked(before), [Some("p_sara")]);
    call.pick(None);
    assert_eq!(call.pack(), "none");
    call.pick(Some("p_james"));
    assert_eq!((call.pack(), call.were_checked(before)), ("none", vec![Some("p_sara")]));
    // The same when the app says it.
    call.has("ready", None);
    let before = call.states.len();
    call.put(json!({"in": "call", "data": {"file_id": "p_sara"}}));
    assert_eq!((call.pack(), call.were_checked(before)), ("reading", vec![]));
}

#[test]
fn a_relay_that_comes_back_without_the_file_makes_nothing_ready() {
    let mut call = Joined::new();
    call.pick(Some("p_james"));
    call.has("ready", None);
    let before = call.states.len();
    // It takes nothing for a while, and still has everything.
    for state in ["paused", "on"] {
        call.relay(&json!({"type": "checks", "call": "c_1", "state": state}).to_string());
    }
    assert_eq!((call.pack(), call.were_checked(before)), ("ready", vec![Some("p_james")]));
    let before = call.states.len();
    let lost = call.way.lost();
    call.hand_on(lost);
    call.ready(READY);
    assert_eq!((call.pack(), call.were_checked(before)), ("none", vec![]), "it does not know the call, and nobody hears otherwise for a moment");
    call.has("ready", None);
    let lost = call.way.lost();
    call.hand_on(lost);
    call.ready(&READY.replace("false", "true").replace("true}", r#"true,"pack":"ready"}"#));
    assert_eq!(call.pack(), "ready", "it kept the call");
}

/// The app may know how much of the file is read. The less of the two counts.
#[test]
fn the_app_and_the_relay_both_have_to_be_ready() {
    let mut call = Joined::new();
    let app = |state: &str, read: u64| json!({"in": "call", "data": {"pack": {"state": state, "read": read, "of": 7}}});
    call.pick(Some("p_james"));
    call.put(app("ready", 7));
    assert_eq!(call.pack(), "none", "the relay has nothing yet");
    call.has("reading", None);
    assert_eq!(call.states.last().unwrap()["pack"], json!({"state": "reading", "read": 7, "of": 7}));
    call.has("ready", None);
    assert_eq!(call.states.last().unwrap()["pack"], json!({"state": "ready", "read": 7, "of": 7}));
    call.put(app("reading", 4));
    assert_eq!(call.states.last().unwrap()["pack"], json!({"state": "reading", "read": 4, "of": 7}));
    call.has("ready", None);
    assert_eq!(call.pack(), "reading");
    // Without a word of the relay the app's own counts, as before.
    let state = json!({"contract": "1.7.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
        "sides": {"me": {"lang": "ur"}, "them": {"lang": "en"}}, "file_id": "p_james", "pack": {"state": "reading"}});
    let (mut alone, _) = Keeper::new("c_1", Now { steady_ms: 0, rec_ms: 0 }, serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: true });
    let out = alone.take(Now { steady_ms: 5, rec_ms: 5 }, serde_json::from_value(app("ready", 7)).unwrap());
    assert!(matches!(&out[..], [Out::Send(message)] if message.json.contains(r#""pack":{"state":"ready","read":7,"of":7}"#)));
}
