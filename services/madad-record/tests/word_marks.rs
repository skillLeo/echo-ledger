//! A mark of the ears' vote in the keeper of the apps. The relay sends it as news about one fact, with the word `vote`.
//!
//! Two things follow from that word, and both only in an app that knows it (an app of before ignores the word, and for it the news is the
//! news of every other mark):
//!
//! * the finished translation of the line is unsure as a whole for as long as the mark is: the text stays as it was made, and nobody is
//!   asked for another one;
//! * a number, a day, a name or a "not" with such a mark is never clear again by itself, also when its doubt ends with as many readings as
//!   it began with.

mod one_line;

use madad_record::{Job, Now, Out};
use one_line::{Call, START, is_marked};
use serde_json::{Value, json};

const LINE: &str = "We can deliver the blue chairs on Monday morning.";
const ARABIC: &str = "يمكننا توصيل الكراسي الزرقاء صباح الاثنين.";

/// The relay's news of a mark on "blue", which another ear wrote as "new".
fn mark(vote: bool) -> Value {
    let from = LINE.find("blue").expect("the word");
    let fact = json!({"kind": "word", "value": "blue", "state": "unsure", "ears": 1, "in_heard": [from, from + 4], "in_shown": [from, from + 4],
        "readings": [{"value": "blue", "text": "blue", "ears": 1}, {"value": "new", "text": "new", "ears": 1}]});
    let mut news = json!({"line_id": "them-1", "made_from": LINE, "round": 1, "by": "ears", "fact": fact});
    if vote {
        news["vote"] = json!(true);
    }
    news
}

/// The line, heard by two ears in the same way.
fn call() -> Call {
    let mut call = Call::new("en", "ar", &[]);
    call.end_sure(LINE, "en");
    call.heard(2_400, LINE);
    call
}

fn word(line: &Value) -> Option<&Value> {
    line["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "word")
}

/// A number, a weekday, a name and a "not", each in a line that two ears heard in the same way.
const FACTS: [(&str, &str); 4] = [
    ("amount", "The price is fifty riyals for each box."),
    ("weekday", "We deliver on Monday and they pay on Friday."),
    ("name", "Please ask Karim and then call the office."),
    ("not", "They will not open the shop before noon."),
];

/// The line with the first fact of this kind under a mark whose other reading the relay could not write: the doubt begins and ends with
/// the readings that the fact had. Gives back how the fact was before and how it ends.
fn ends(kind: &str, line: &str, vote: bool) -> (Value, Value) {
    let mut call = Call::new("en", "ar", &[vec!["Karim"]]);
    call.end_sure(line, "en");
    call.heard(2_400, line);
    let before = call.now()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == kind).expect("the fact").clone();
    for (at, state) in [(2_600, "checking"), (2_601, "ask")] {
        let mut fact = before.clone();
        fact["state"] = json!(state);
        let mut news = json!({"line_id": "them-1", "made_from": line, "round": 1, "by": "ears", "fact": fact});
        if vote {
            news["vote"] = json!(true);
        }
        call.put(at, "fact", news);
    }
    call.until(60_000);
    let after = call.now()["facts"].as_array().expect("facts").iter().find(|fact| fact["id"] == before["id"]).expect("the fact").clone();
    (before, after)
}

fn whole(fact: &Value) -> Value {
    json!([{"at": [0, ARABIC.encode_utf16().count()], "fact_id": fact["id"]}])
}

/// Point 5 of the card. The translation was made as on every other day. The mark comes: the same text is unsure as a whole, and
/// nobody is asked for another one.
#[test]
fn the_finished_translation_of_a_line_with_a_mark_of_the_vote_is_unsure_as_a_whole() {
    let mut call = call();
    call.answer(2_600, LINE, ARABIC);
    let (before, asked) = (call.now().clone(), call.asked.len());
    assert_eq!((&before["translation"]["text"], is_marked(&before), word(&before)), (&json!(ARABIC), false, None));

    call.put(2_800, "fact", mark(true));
    call.until(60_000);
    let now = call.now();
    let fact = word(now).expect("the mark");
    assert_eq!((&fact["state"], &fact["in_shown"], &fact["readings"][1]["text"]), (&json!("unsure"), &json!([19, 23]), &json!("new")));
    assert_eq!(now["translation"], json!({"lang": "ar", "text": ARABIC, "state": "settled", "doubt": whole(fact)}));
    assert_eq!(call.asked.len(), asked, "nobody is asked for another translation because of a mark");
    assert_eq!((&now["heard"]["text"], &now["shown"]["text"]), (&json!(LINE), &json!(LINE)), "and no word of the line is another one");
}

/// The mark is there before the translation. That one is made from the same words as ever, by the one job that was asked for it,
/// and it is unsure as a whole from the moment it stands there.
#[test]
fn a_translation_that_comes_after_the_mark_is_unsure_as_a_whole_too() {
    let mut call = call();
    let asked = call.asked.len();
    assert_eq!(call.asked.last().map(|job| job.text.as_str()), Some(LINE));
    call.put(2_500, "fact", mark(true));
    assert_eq!(call.asked.len(), asked);
    call.answer(2_900, LINE, ARABIC);
    for line in call.lines("line.translation").filter(|line| line["translation"]["state"] == "settled") {
        assert!(is_marked(line), "it is never shown as sure, not for a moment: {line}");
    }
    call.until(60_000);
    let now = call.now();
    assert_eq!(now["translation"], json!({"lang": "ar", "text": ARABIC, "state": "settled", "doubt": whole(word(now).expect("the mark"))}));
    assert_eq!(call.asked.len(), asked);
}

/// The same news without the word `vote` is what every relay sent until now for a word that somebody heard in another way: the mark
/// is on the word, and the translation is as it was before this change.
#[test]
fn news_without_the_word_is_the_news_of_before() {
    for mark_first in [true, false] {
        let mut call = call();
        if mark_first {
            call.put(2_500, "fact", mark(false));
            call.answer(2_900, LINE, ARABIC);
        } else {
            call.answer(2_600, LINE, ARABIC);
            call.put(2_800, "fact", mark(false));
        }
        call.until(60_000);
        let now = call.now();
        assert_eq!(word(now).expect("the mark")["state"], "unsure");
        assert_eq!(now["translation"], json!({"lang": "ar", "text": ARABIC, "state": "settled"}));
    }
}

/// Only a person ends such a mark. He taps "Listen again" on the word, and it is heard as it stands there: the word is clear, and the
/// translation is what it was before the mark.
#[test]
fn when_a_person_has_the_word_heard_again_the_translation_is_as_it_was_made() {
    let mut call = call();
    call.answer(2_600, LINE, ARABIC);
    call.put(2_800, "fact", mark(true));
    assert!(is_marked(call.now()));

    let command = json!({"command": "line.listen_again", "command_id": "1", "call": "c_1", "data": {"line_id": "them-1", "at": [19, 23]}});
    let out = call.keeper.take(Now { steady_ms: START + 10_000, rec_ms: 10_000 }, serde_json::from_value(json!({"in": "command", "data": command})).expect("a command"));
    let round = out.iter().find_map(|out| if let Out::Do(Job::ListenAgain(job)) = out { Some(job.round) } else { None }).expect("the relay is asked to listen again");
    call.give(out);
    assert_eq!(word(call.now()).expect("the mark")["state"], "checking");
    assert!(is_marked(call.now()), "while the word is heard again, the translation is as unsure as it was");
    let mut fact = word(call.now()).expect("the mark").clone();
    (fact["state"], fact["ears"]) = (json!("clear"), json!(2));
    fact["readings"][0]["ears"] = json!(2);
    call.put(11_000, "fact", json!({"line_id": "them-1", "made_from": LINE, "round": round, "by": "listen_again", "fact": fact}));
    call.until(60_000);
    let now = call.now();
    assert_eq!(word(now).expect("the word")["state"], "clear", "{now}");
    assert_eq!(now["translation"], json!({"lang": "ar", "text": ARABIC, "state": "settled"}));
    assert_eq!(now["shown"]["text"], LINE);
}

/// The trap in the end of a doubt: one that ends with as many readings as it began with is clear again, which is right for a doubt of
/// before and wrong for a mark of the vote, where the other reading may be one that nobody can write. Such a mark ends grey for each
/// kind of fact, and the same news without the word ends as before.
#[test]
fn a_fact_with_a_mark_of_the_vote_is_never_clear_again_by_itself() {
    for (kind, line) in FACTS {
        let (before, after) = ends(kind, line, true);
        assert_eq!((&before["state"], &after["state"]), (&json!("clear"), &json!("not_checked")), "{kind}");
        assert_eq!(after["readings"], before["readings"], "{kind}");
        let (before, after) = ends(kind, line, false);
        assert_eq!((&before["state"], &after["state"]), (&json!("clear"), &json!("clear")), "{kind}: news of before");
    }
}

/// A price, a day and a name that are all of their line, with a translation of one or two words: the place of the fact in the
/// translation is the whole translation, and today's rules lay their own mark for the fact in doubt there. That mark is today's. When
/// the news about the fact carries the word `vote`, the translation has the mark that the same news brings without the word: a
/// translated price never stands there as sure. In both orders, the mark first and the translation first.
#[test]
fn todays_mark_over_a_whole_translation_stays_when_the_news_about_its_fact_is_of_the_vote() {
    for (kind, line, arabic) in [("amount", "Fifty riyals", "خمسون ريالا"), ("weekday", "Monday", "الاثنين"), ("name", "Karim", "كريم")] {
        for mark_first in [false, true] {
            let ends = |vote: bool| {
                let mut call = Call::new("en", "ar", &[vec!["Karim"]]);
                call.end_sure(line, "en");
                call.heard(2_400, line);
                let before = call.now()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == kind).expect("the fact").clone();
                if !mark_first {
                    call.answer(2_500, line, arabic);
                }
                for (at, state) in [(2_600, "checking"), (2_601, "ask")] {
                    let mut fact = before.clone();
                    fact["state"] = json!(state);
                    fact["readings"].as_array_mut().expect("readings").push(json!({"value": null, "text": "…", "ears": 1}));
                    let mut news = json!({"line_id": "them-1", "made_from": line, "round": 1, "by": "ears", "fact": fact});
                    if vote {
                        news["vote"] = json!(true);
                    }
                    call.put(at, "fact", news);
                }
                if mark_first {
                    call.answer(2_900, line, arabic);
                }
                call.until(60_000);
                let now = call.now().clone();
                let fact = now["facts"].as_array().expect("facts").iter().find(|fact| fact["id"] == before["id"]).expect("the fact").clone();
                (fact["state"].clone(), now["translation"].clone())
            };
            let (with, without) = (ends(true), ends(false));
            let what = format!("{kind}, the mark first: {mark_first}");
            assert_eq!(with, without, "{what}");
            assert_eq!(with.0, "ask", "{what}");
            assert_eq!(with.1["doubt"].as_array().map(Vec::len), Some(1), "{what}: {}", with.1);
        }
    }
}

/// Puts a sentence, a card and a point of a deal on the line: each has all its words as its proof, as the relay quotes them. How
/// many of the three the record takes.
fn rests(call: &mut Call, at: u64) -> u64 {
    let proof = json!([{"kind": "this_call", "line_id": "them-1", "start_ms": 1_000, "end_ms": 1_900, "said_by": "them", "quote": LINE, "quote_lang": "en"}]);
    let (why, made_from) = (json!({"line_id": "them-1"}), json!([{"line_id": "them-1", "text": LINE}]));
    let say = json!({"id": format!("say-{at}"), "purpose": "reply", "lang": "en", "text": "Is Monday good for you?", "why": why, "sources": proof});
    let card = json!({"id": format!("card-{at}"), "check": 5, "level": "amber", "title_key": "check.promise", "why": why, "proof": proof});
    let offer = json!({"value": {"kind": "weekday", "value": "monday"}, "by": "them", "state": "proposed", "proof": proof});
    let deal = json!({"state": "draft", "items": [{"id": format!("item-{at}"), "version": 1, "topic": {"id": "t-1", "names": {"en": "Start", "ar": "البداية", "ur": "آغاز"}}, "offer": offer}]});
    let before = call.keeper.counts().old_text;
    for (kind, item) in [("say", say), ("card", card), ("agreed", deal)] {
        call.put(at, kind, json!({"made_from": made_from, "item": item}));
    }
    3 - (call.keeper.counts().old_text - before)
}

/// What the readers have of them now: the sentence, the card and the point.
fn stands(call: &Call, at: u64) -> [bool; 3] {
    let newest = |kinds: [&str; 2]| call.sent.iter().rev().find(|message| kinds.contains(&message["type"].as_str().unwrap()));
    let is_open = |kinds: [&str; 2], id: &str| newest(kinds).is_some_and(|message| message["type"] == kinds[0] && message["data"].to_string().contains(id));
    let deal = newest(["agreed.changed", ""]).is_some_and(|message| message["data"]["items"][0]["offer"].is_object());
    [is_open(["say.text", "say.gone"], &format!("say-{at}")), is_open(["check.card", "check.gone"], &format!("card-{at}")), deal]
}

/// A mark of the vote is a hint beside a word, and today's rules have never read one. What stands on the line stays: a sentence of
/// Madad, a card and a point of a deal that quote the line as their proof are there after the mark as before it, and what the relay
/// sends after the mark is taken as on a line without one. The same news without the word `vote` is the doubt of before, and with it
/// all three go as they always did.
#[test]
fn a_mark_of_the_vote_takes_nothing_away_that_stands_on_the_line() {
    let mut call = call();
    assert_eq!((rests(&mut call, 2_500), stands(&call, 2_500)), (3, [true; 3]));
    call.put(2_600, "fact", mark(true));
    call.until(2_900);
    assert_eq!(word(call.now()).expect("the mark")["state"], "unsure");
    assert_eq!(stands(&call, 2_500), [true; 3], "what stood there before the mark");

    let mut call = call_with_the_mark(true);
    assert_eq!((rests(&mut call, 3_000), stands(&call, 3_000)), (3, [true; 3]), "what comes after the mark");

    let mut call = self::call();
    assert_eq!(rests(&mut call, 2_500), 3);
    call.put(2_600, "fact", mark(false));
    call.until(2_900);
    assert_eq!(stands(&call, 2_500), [false; 3], "a doubt of before");
    let mut call = call_with_the_mark(false);
    assert_eq!(rests(&mut call, 3_000), 0, "a doubt of before");
}

fn call_with_the_mark(vote: bool) -> Call {
    let mut call = call();
    call.put(2_600, "fact", mark(vote));
    call.until(2_900);
    assert_eq!(word(call.now()).expect("the mark")["state"], "unsure");
    call
}
