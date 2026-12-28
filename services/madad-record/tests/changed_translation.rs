//! A person reads a translation, and another model takes its place. Then the line says what stood there before (`translation.was`): the
//! person may have said it already. It says so for every other word, in all languages. All words are invented.

mod one_line;

use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use one_line::{Call, START, is_marked};
use serde_json::{Value, json};

const LINE: &str = "The price is 4000 riyals and we deliver on Monday.";
const WRONG: &str = "السعر 5000 ريال، والتسليم يوم الاثنين.";
const ALSO_WRONG: &str = "السعر 6000 ريال، والتسليم يوم الاثنين.";
const BETTER: &str = "السعر 4000 ريال، والتسليم يوم الاثنين.";
const OTHER: &str = "السعر 4000 ريال ونقوم بالتسليم يوم الاثنين.";
const SPARE: &str = "gpt-6-luna";
const FIRST: &str = "claude-sonnet-5-6";
/// The model that stands in is shown when the first one has not answered 1.95 s after the end of the line.
const OVER: u64 = 3_960;

fn answer(call: &mut Call, at: u64, line: &str, text: &str, by: &str, more: bool) {
    let mut data = json!({"line_id": "them-1", "made_from": line, "text": text, "again": false, "by": by, "every_line": true, "more": more});
    if by == SPARE {
        data["stands_in"] = json!(true);
    }
    call.put(at, "translation", data);
}

/// The line has ended, and what stood there first is the text of the model that stands in.
fn stood_in(from: &str, to: &str, line: &str, own: Option<&str>, text: &str) -> Call {
    let mut call = Call::new(from, to, &[]);
    call.put(0, "translates", json!({"every_line": true}));
    call.end_with(line, from, own);
    call.heard(2_900, line);
    answer(&mut call, 3_000, line, text, SPARE, true);
    call.until(OVER);
    assert_eq!((text_of(&call), was(&call)), (text, None), "{line}");
    call
}

fn late(from: &str, to: &str, line: &str, before: &str, now: &str) -> Call {
    let mut call = stood_in(from, to, line, None, before);
    answer(&mut call, 4_800, line, now, FIRST, false);
    call
}

fn text_of(call: &Call) -> &str {
    call.now()["translation"]["text"].as_str().expect("a text")
}

fn was(call: &Call) -> Option<&str> {
    call.now()["translation"].get("was").map(|was| was.as_str().expect("a text"))
}

/// What our own checks see nothing wrong in, and the two models say differently. In all languages, and both ways.
#[test]
fn what_stood_there_before_is_told_when_it_was_something_else() {
    let cases = [
        // a name
        ("en", "ar", "The bag goes to him tomorrow.", "الحقيبة تروح لخالد بكرة.", "الحقيبة تروح لعمر بكرة."),
        ("en", "ur", "The bag goes to him tomorrow.", "بیگ کل خالد کو جائے گا۔", "بیگ کل عمر کو جائے گا۔"),
        ("ar", "en", "الشنطة تروح له بكرة.", "The bag goes to Khalid tomorrow.", "The bag goes to Omar tomorrow."),
        ("ar", "ur", "الشنطة تروح له بكرة.", "بیگ کل خالد کو جائے گا۔", "بیگ کل عمر کو جائے گا۔"),
        ("ur", "en", "بیگ کل اس کے پاس جائے گا۔", "The bag goes to Khalid tomorrow.", "The bag goes to Omar tomorrow."),
        ("ur", "ar", "بیگ کل اس کے پاس جائے گا۔", "الحقيبة تروح لخالد بكرة.", "الحقيبة تروح لعمر بكرة."),
        // a name that is a word of every day too
        ("ar", "en", "الشنطة تروح له بكرة.", "The bag goes to Hala tomorrow.", "The bag goes to her tomorrow."),
    ];
    for (from, to, line, one, two) in cases {
        for (before, now) in [(one, two), (two, one)] {
            let mut call = late(from, to, line, before, now);
            call.until(20_000);
            assert_eq!((text_of(&call), was(&call)), (now, Some(before)), "{from}-{to}");
        }
    }
    // A number: the first text has our own mark as well, and the second one is right.
    let call = late("en", "ar", LINE, ALSO_WRONG, BETTER);
    assert_eq!((text_of(&call), was(&call)), (BETTER, Some(ALSO_WRONG)));
}

/// Nobody can tell them from another number, name or "not" for sure.
#[test]
fn other_words_for_the_same_are_told_in_every_language() {
    let (one, two) = ("The price is 4000 riyals, and we deliver on Monday.", "The price is 4000 riyals, and delivery is on Monday.");
    for (line, from) in [(BETTER, "ar"), ("قیمت 4000 ریال ہے اور ہم پیر کو ڈیلیور کریں گے۔", "ur")] {
        let mut call = late(from, "en", line, one, two);
        call.until(20_000);
        assert_eq!((text_of(&call), was(&call)), (two, Some(one)), "{from}");
    }
    let urdu = ["قیمت 4000 ریال ہے اور ہم پیر کو ڈیلیور کریں گے۔", "قیمت 4000 ریال ہے اور ڈیلیوری پیر کو ہوگی۔"];
    for (line, from, to, [one, two]) in [(LINE, "en", "ar", [OTHER, BETTER]), (BETTER, "ar", "ur", urdu), (urdu[0], "ur", "ar", [OTHER, BETTER])] {
        let mut call = late(from, to, line, one, two);
        call.until(20_000);
        assert_eq!((text_of(&call), was(&call)), (two, Some(one)), "{from}-{to}");
    }
}

/// The text is the better one and stands there, but nobody read another word.
#[test]
fn capital_letters_and_the_sign_at_the_end_change_quietly() {
    for (from, to, line, one, two) in [
        ("ar", "en", "الشنطة تروح له بكرة.", "The bag goes to Khalid tomorrow.", "The Bag goes to Khalid tomorrow!"),
        ("en", "ar", "The bag goes to him tomorrow.", "الحقيبة تروح لخالد بكرة.", "الحقيبة تروح لخالد بكرة"),
        ("en", "ur", "The bag goes to him tomorrow.", "بیگ کل خالد کو جائے گا۔", "بیگ کل خالد کو جائے گا"),
    ] {
        for (before, now) in [(one, two), (two, one)] {
            let mut call = late(from, to, line, before, now);
            call.until(20_000);
            assert_eq!((text_of(&call), was(&call)), (now, None), "{from}-{to}");
        }
    }
}

/// Sonnet in time, the same answer twice, an answer that comes too late, or none at all.
#[test]
fn nothing_is_told_when_nobody_read_anything_else() {
    // The first model is in time, whoever answers first: only one text was ever finished.
    for spare_at in [2_950, 3_200] {
        let mut call = Call::new("en", "ar", &[]);
        call.put(0, "translates", json!({"every_line": true}));
        call.end_with(LINE, "en", Some(WRONG));
        call.heard(2_900, LINE);
        let mut answers = [(spare_at, ALSO_WRONG, SPARE), (3_100, BETTER, FIRST)];
        answers.sort();
        for (at, text, by) in answers {
            answer(&mut call, at, LINE, text, by, by == SPARE);
        }
        call.until(20_000);
        assert_eq!((text_of(&call), was(&call)), (BETTER, None), "{spare_at}");
    }
    // The same text once more.
    let mut call = late("en", "ar", LINE, OTHER, OTHER);
    call.until(20_000);
    assert_eq!((text_of(&call), was(&call)), (OTHER, None));
    // Too late: the line stays as it was read. Never: the same.
    for at in [Some(9_000), None] {
        let mut call = stood_in("en", "ar", LINE, None, OTHER);
        if let Some(at) = at {
            answer(&mut call, at, LINE, WRONG, FIRST, false);
        }
        call.until(20_000);
        assert_eq!((text_of(&call), was(&call)), (OTHER, None), "{at:?}");
    }
}

/// The answer comes twice, and every message after it still says what stood there: a window that opens now has to know it too.
#[test]
fn it_stays_in_every_message_after_it() {
    let mut call = late("en", "ar", LINE, ALSO_WRONG, BETTER);
    let count = call.sent.len();
    answer(&mut call, 4_900, LINE, BETTER, FIRST, false);
    assert_eq!(call.sent.len(), count, "the same answer twice changes nothing");
    // Three hours later the call is still on.
    call.until(3 * 3_600_000);
    assert_eq!(was(&call), Some(ALSO_WRONG));
    call.put(3 * 3_600_000 + 1, "call", json!({"state": "ended"}));
    assert_eq!((text_of(&call), was(&call)), (BETTER, Some(ALSO_WRONG)));
    for message in call.sent.iter().skip_while(|message| message["data"]["line"]["translation"].get("was").is_none()) {
        let line = &message["data"]["line"];
        assert!(!line.is_object() || line["translation"]["was"] == ALSO_WRONG, "{message}");
    }
}

/// The relay goes and comes back, and a third model is asked: whoever changes the line last, the text before it is told.
#[test]
fn a_break_and_a_third_model_are_told_as_well() {
    let mut call = stood_in("en", "ar", LINE, Some(WRONG), ALSO_WRONG);
    assert!(is_marked(call.now()));
    call.put(4_200, "relay", json!("away"));
    call.put(4_500, "relay", json!("on"));
    call.answer(5_300, LINE, BETTER);
    call.until(20_000);
    assert_eq!((text_of(&call), was(&call), is_marked(call.now())), (BETTER, Some(ALSO_WRONG), false));
}

/// Two changes one after the other: the text that was read last before this one is told.
#[test]
fn two_changes_tell_what_stood_there_last() {
    let spare = "السعر 7000 ريال، والتسليم يوم الاثنين.";
    let mut call = stood_in("en", "ar", LINE, Some(WRONG), spare);
    call.put(4_200, "relay", json!("away"));
    call.put(4_300, "relay", json!("on"));
    answer(&mut call, 4_400, LINE, ALSO_WRONG, FIRST, false);
    let between = text_of(&call).to_string();
    assert_eq!(was(&call), (between != spare).then_some(spare));
    call.answer(5_300, LINE, BETTER);
    call.until(20_000);
    assert_eq!((text_of(&call), was(&call)), (BETTER, Some(between.as_str())));
}

/// When the line itself was heard otherwise, its new translation is of other words. That is told by the line, not here. And what was told
/// before that stays.
#[test]
fn other_words_of_the_line_are_not_the_translators_change() {
    for (before, told) in [(BETTER, None), (OTHER, Some(OTHER)), (ALSO_WRONG, Some(ALSO_WRONG))] {
        let mut call = Call::new("en", "ar", &[]);
        call.put(0, "translates", json!({"every_line": true}));
        call.end_with(LINE, "en", None);
        call.heard(2_900, "The price is 4000 riyals and we deliver on Sunday.");
        answer(&mut call, 3_000, LINE, before, SPARE, true);
        call.until(OVER);
        assert_eq!((text_of(&call), was(&call)), (before, None));
        answer(&mut call, 4_000, LINE, BETTER, FIRST, false);
        assert_eq!((text_of(&call), was(&call)), (BETTER, told));

        let fact = call.now()["facts"].as_array().unwrap().iter().find(|fact| fact["state"] != "clear").expect("a question").clone();
        let sunday = fact["readings"].as_array().unwrap().iter().position(|one| one["value"] == "sunday").expect("both readings");
        let pick = json!({"line_id": "them-1", "fact_id": fact["id"], "reading": sunday});
        call.put(4_300, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": pick}));
        let words = "The price is 4000 riyals and we deliver on Sunday.";
        assert!(call.asked.iter().any(|job| job.text == words), "the new words need a translation");
        call.answer(5_000, words, "السعر 4000 ريال، والتسليم يوم الأحد.");
        call.until(20_000);
        assert!(text_of(&call).contains("الأحد") && call.now()["shown"]["text"].as_str().unwrap().contains("Sunday"), "{}", call.now());
        assert_eq!(was(&call), told);
    }
}

/// Both sides speak in the same second, and both lines change: each has its own.
#[test]
fn two_people_in_the_same_second_keep_their_own() {
    let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
        "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "file_id": "p_1"});
    let (mut keeper, first) = Keeper::new("c_1", Now { steady_ms: START, rec_ms: 0 }, serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: false });
    let mut out = first;
    let mut put = |at: u64, name: &str, data: Value| {
        let input: Input = serde_json::from_value(json!({"in": name, "data": data})).unwrap();
        while let Some(due) = keeper.next_ms().filter(|due| *due <= START + at) {
            out.extend(keeper.tick(Now { steady_ms: due, rec_ms: due - START }));
        }
        out.extend(keeper.take(Now { steady_ms: START + at, rec_ms: at }, input));
    };
    let mine = "السعر 4000 ريال ونسلم يوم الاثنين.";
    put(0, "translates", json!({"every_line": true}));
    for (side, line, lang) in [("them", LINE, "en"), ("me", mine, "ar")] {
        put(2_100, "end", json!({"side": side, "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": line, "lang": lang}));
    }
    let english = ["The price is 6000 riyals, and delivery is on Monday.", "The price is 4000 riyals, and delivery is on Monday."];
    for (at, n, by) in [(3_000, 0, SPARE), (5_800, 1, FIRST)] {
        for (id, line, text) in [("them-1", LINE, [ALSO_WRONG, BETTER][n]), ("me-1", mine, english[n])] {
            put(at, "translation", json!({"line_id": id, "made_from": line, "text": text, "again": false, "by": by, "every_line": true, "stands_in": by == SPARE, "more": n == 0}));
        }
    }
    put(9_000, "call", json!({"state": "ended"}));
    let sent: Vec<Value> = out.iter().filter_map(|out| if let Out::Send(message) = out { serde_json::from_str(&message.json).ok() } else { None }).collect();
    for (id, before, now) in [("them-1", ALSO_WRONG, BETTER), ("me-1", english[0], english[1])] {
        let last = sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line["id"] == id).unwrap();
        assert_eq!((&last["translation"]["text"], &last["translation"]["was"]), (&json!(now), &json!(before)), "{id}");
    }
    assert!(!out.iter().any(|out| matches!(out, Out::Do(Job::Translate(job)) if !job.every_line)), "nobody else was asked");
}

/// Without the switch the same models change the same line, and no message says anything new: everything is as before.
#[test]
fn without_the_switch_no_message_has_it() {
    let mut call = Call::new("en", "ar", &[]);
    call.end_with(LINE, "en", Some(WRONG));
    call.heard(2_900, LINE);
    call.answer(3_100, LINE, ALSO_WRONG);
    call.until(5_000);
    call.answer(5_100, LINE, BETTER);
    call.until(20_000);
    assert!(call.sent.iter().all(|message| message["data"]["line"]["translation"].get("was").is_none()));
}
