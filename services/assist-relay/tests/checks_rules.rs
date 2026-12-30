//! What was promised, and our user's own rules, in a running call (checks 5 and 6): from the line of the app to the card.
//!
//! A rule is private. The app of our user gets it on a card that says so, and nobody else gets a sign that there is one: not
//! the model, not the server, not the log, and no other card. The server and the model only pretend, on 127.0.0.1; all
//! names, words and numbers here are invented.

mod checks;
mod common;
mod hearing;

use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::hearing::Until;
use assist_relay::hearing::marks::WordMarks;
use assist_relay::hearing::numbers::NUMBERS_PATH;
use assist_relay::hearing::ticket::CallClaims;
use axum::http::Method;
use checks::{A_MOMENT, World, came_until, cards, file_is_there, james, pack, price, state, total_of, with_file};
use futures_util::future::join_all;
use hearing::{App, Says, Server, number, signed, ticket};
use madad_core::key_facts::guess_lang;
use madad_core::names::NameList;
use madad_record::facts::{HeardLine, finished};
use madad_record::record::State;
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, sleep};

/// What stands in the rule of Sara's file and nowhere else.
const OF_THE_RULE: [&str; 4] = ["MARKRULE", "4567", "4,567", "at_least"];
/// Longer than an app may take to come again.
const AGAIN: Duration = Duration::from_millis(1_100);

// ---- the file and the talk

/// Sara buys. She agreed to 5,000 for the website, our user takes no less than 4,567, and both of them are late with something.
fn sara() -> Value {
    let mut file = pack("p_sara", 5_000);
    let promise = |id: &str, topic: &str, by: &str, name: [&str; 3], quote: &str| {
        let [en, ar, ur] = name;
        json!({"id": id, "topic": topic, "by": by, "what": {"en": en, "ar": ar, "ur": ur}, "due": "2026-12-20", "times": 1,
               "proof": [{"kind": "call", "recording_id": "r_8dec", "start_ms": 224_000, "end_ms": 227_000, "said_by": by, "quote": quote, "quote_lang": "en",
                          "at": "2026-12-08T10:03:44+03:00", "playable": true}]})
    };
    let (logo, photos) = (["Logo payment", "دفعة الشعار", "لوگو کی ادائیگی"], ["New photos", "الصور الجديدة", "نئی تصویریں"]);
    file["promises"] = json!([
        promise("k_logo", "t-logo-payment", "them", logo, "I will pay for the logo next week."),
        promise("k_photos", "t-photos", "me", photos, "You get the new photos before Sunday."),
    ]);
    let topics = file["topics"].as_array_mut().expect("topics");
    for (id, [en, ar, ur], words) in [
        ("t-logo-payment", logo, json!({})),
        ("t-photos", photos, json!({"en": ["photos"], "ar": ["الصور"], "ur": ["تصویریں"]})),
    ] {
        topics.push(json!({"id": id, "kind": "promise", "names": {"en": en, "ar": ar, "ur": ur}, "words": words}));
    }
    file
}

/// The ticket of the invented user 31 with this file open: their choice number `n`.
fn claims(n: u64, file_id: &str) -> CallClaims {
    with_file(n, file_id, ticket("31", "12", "c-1"))
}

/// What the model answers to each line: the act, and the topic of every fact in it.
const KNOWS: [(&str, &str, &str); 16] = [
    ("When will you pay for the logo?", "question", "none"),
    ("The logo payment is coming.", "statement", "none"),
    ("I'll pay for the logo next week.", "promise", "t-logo-payment"),
    ("بدفع الشعار الأسبوع الجاي.", "promise", "t-logo-payment"),
    ("میں لوگو کی ادائیگی اگلے ہفتے کروں گا۔", "promise", "t-logo-payment"),
    ("Did you send the new photos?", "question", "none"),
    ("I'll send you the new photos tomorrow.", "promise", "t-photos"),
    ("I can pay 4,000 riyals for the website.", "offer", "t-website"),
    ("I can do the website for 4,200 riyals.", "offer", "t-website"),
    ("The website for 4,300 riyals is too low.", "refuse", "t-website"),
    ("I can pay 4,900 riyals for the website.", "offer", "t-website"),
    ("الموقع بـ 4,100 ريال.", "offer", "t-website"),
    ("ویب سائٹ کے 4,400 ریال۔", "offer", "t-website"),
    ("What is your lowest price for the website?", "question", "none"),
    ("The mobile app for 2,000 riyals.", "offer", "t-app"),
    ("How are you today?", "small_talk", "none"),
];

fn knows(call: &Value) -> Value {
    let text = call["line"]["text"].as_str().expect("a text");
    let (_, act, topic) = KNOWS.into_iter().find(|(line, ..)| *line == text).unwrap_or_else(|| panic!("nobody thought of this line: {text}"));
    let facts = call["line"]["facts"].as_array().into_iter().flatten();
    let facts: Vec<Value> = facts.map(|fact| json!({"f": fact["f"], "topic": topic, "is": "total", "use": "now", "better": "unknown", "covers": []})).collect();
    json!({"act": act, "use": "now", "facts": facts, "includes": [], "open": [], "new_topics": [], "asks_me": act == "question", "answer_from": "none"})
}

async fn world(file: &Value) -> World {
    let world = World::with(knows).await;
    world.files.has(file);
    world
}

/// Somebody says this, line number `n` of the call, and both ears heard the same. What the app gets for it.
async fn say(app: &mut App<DuplexStream>, side: &str, n: u32, text: &str) -> Vec<Value> {
    let (start_ms, lang) = (u64::from(n) * 2_000, guess_lang(text));
    let end_ms = start_ms + 1_000;
    let (shown, mut facts) = finished(&HeardLine { text, lang, start_ms, end_ms, words: &[] }, &NameList::new(&[]));
    for (fact, k) in facts.iter_mut().zip(1..) {
        (fact.id, fact.state, fact.ears) = (format!("{side}-{n}/f{k}"), State::Clear, Some(2));
    }
    let line = json!({"id": format!("{side}-{n}"), "side": side, "n": n, "rev": 2, "state": "clear", "start_ms": start_ms, "end_ms": end_ms, "lang": lang, "ears": 2,
                      "heard": {"text": text}, "shown": shown, "facts": facts});
    app.at_ms = end_ms;
    app.say("line.settled", json!({"line": line})).await;
    app.stay(A_MOMENT).await
}

/// The open cards of this check among these messages.
fn of_check(messages: &[Value], check: u8) -> Vec<Value> {
    cards(messages).into_iter().filter(|card| card["check"] == check).collect()
}

fn is_private(message: &Value) -> bool {
    message["of"] == "card" && message["data"]["item"]["private"] == true
}

fn tells_the_rule(text: &str) -> Option<&'static str> {
    OF_THE_RULE.into_iter().find(|mark| text.contains(mark))
}

// ---- check 5

#[tokio::test]
async fn a_late_promise_that_comes_up_has_its_card_once_and_goes_when_it_was_kept() {
    let world = world(&sara()).await;
    let mut app = world.call(&claims(1, "p_sara")).await;
    let first = of_check(&say(&mut app, "me", 1, "When will you pay for the logo?").await, 5);
    assert_eq!(first.len(), 1, "{first:?}");
    let card = &first[0];
    assert_eq!(card["vars"], json!({"by": "them", "what": {"en": "Logo payment", "ar": "دفعة الشعار", "ur": "لوگو کی ادائیگی"}, "due": "2026-12-20", "times": 1}));
    assert_eq!((&card["file_id"], &card["why"]["line_id"], &card["title_key"]), (&json!("p_sara"), &json!("me-1"), &json!("check.promise")));
    // It opens the moment in the old call.
    assert_eq!(card["proof"][0]["quote"], "I will pay for the logo next week.");
    assert_ne!(card["private"], true, "what was promised is no secret of our user");
    assert_eq!(of_check(&say(&mut app, "them", 2, "The logo payment is coming.").await, 5), Vec::<Value>::new(), "once in a call");

    // A new connection has the same card, not a second one.
    drop(app);
    sleep(AGAIN).await;
    let mut app = world.relay.open(&claims(2, "p_sara")).await.expect("its place");
    app.at_ms = 5_500;
    app.say("call.state", state(Some("p_sara"))).await;
    // The choice of the file has a new number, so it is read anew. Nothing of it may double the card.
    let again = of_check(&app.stay(A_MOMENT * 2).await, 5);
    assert!(again.len() <= 1, "{again:?}");
}

#[tokio::test]
async fn a_promise_that_was_kept_takes_its_card_back() {
    let world = world(&sara()).await;
    let mut app = world.call(&claims(1, "p_sara")).await;
    assert_eq!(of_check(&say(&mut app, "me", 1, "When will you pay for the logo?").await, 5).len(), 1);
    // Nobody has to ask a model what that means.
    let asked = world.model.times();
    assert_eq!(cards(&say(&mut app, "them", 2, "We have already paid for the logo.").await), [json!("answered")]);
    assert_eq!(world.model.times(), asked);
    assert_eq!(cards(&say(&mut app, "me", 3, "When will you pay for the logo?").await), Vec::<Value>::new(), "it was kept");
}

/// 22 December 2026 and 5 January 2027 are Tuesdays. "Next week" is a day of the calendar, counted from the day of the call and
/// not from the day of this computer.
#[tokio::test]
async fn next_week_said_on_a_tuesday_is_a_real_date_on_the_card() {
    let says = ["I'll pay for the logo next week.", "بدفع الشعار الأسبوع الجاي.", "میں لوگو کی ادائیگی اگلے ہفتے کروں گا۔"];
    for (wall, last_day) in [("2026-12-22T11:00:00+03:00", "2027-01-03"), ("2027-01-05T11:00:00+03:00", "2027-01-17")] {
        for text in says {
            let world = world(&sara()).await;
            let mut app = world.relay.open(&claims(1, "p_sara")).await.expect("a place");
            assert_eq!(app.next().await["type"], "ready");
            let mut on = state(Some("p_sara"));
            on["wall"] = json!(wall);
            app.say("call.state", on).await;
            app.stay(A_MOMENT).await;
            let all = say(&mut app, "them", 1, text).await;
            let came = of_check(&all, 5);
            assert_eq!(came.len(), 1, "{wall}, {text}, {} questions: {all:?}", world.model.times());
            let vars = &came[0]["vars"];
            assert_eq!((&vars["due"], &vars["new_due"], &vars["times"]), (&json!("2026-12-20"), &json!(last_day), &json!(2)), "{wall}, {text}");
        }
    }
}

// ---- check 5, in a relay that begins in the middle of a call

/// What the app's keeper says of an old line when its translation has come, letter for letter. The vote of the ears marked the word "logo" in an
/// earlier relay: one ear wrote nothing there. Nobody has touched that mark, and the translation is unsure as a whole because of it.
fn with_a_mark_of_before() -> Value {
    json!({"id": "them-1", "side": "them", "n": 1, "rev": 5, "state": "unsure", "start_ms": 400, "end_ms": 2_400, "lang": "en", "ears": 2,
           "ear2": {"ms": 303, "agrees": true},
           "heard": {"text": "The logo payment is coming.", "conf": 0.9},
           "shown": {"text": "The logo payment is coming.", "from": "ear1"},
           "translation": {"lang": "ar", "text": "دفعة الشعار في الطريق.", "state": "settled", "doubt": [{"at": [0, 22], "fact_id": "them-1/f1"}]},
           "facts": [{"id": "them-1/f1", "kind": "word", "value": "logo", "state": "unsure", "ears": 1, "tries": 1, "in_heard": [4, 8], "in_shown": [4, 8],
                      "missing": ["translation"], "sound": [685, 1_042],
                      "readings": [{"value": "logo", "text": "logo", "ears": 1}, {"value": null, "text": "…", "ears": 1}]}]})
}

/// The line that brings up the late promise. A relay with this position of the switch begins in the call and hears these messages and jobs about
/// the old line, and then our user asks about the payment. A card comes once in a call: behind the old line where its words are sure, and
/// else behind the question.
async fn brings_it_up(position: WordMarks, said: &[(&str, Value)]) -> String {
    let world = world(&sara()).await;
    let mut config = (*world.relay.config.get()).clone();
    config.ears.word_marks = position;
    world.relay.config.set(config);
    let mut app = world.call(&claims(1, "p_sara")).await;
    app.at_ms = 9_000;
    for (k, (kind, data)) in said.iter().enumerate() {
        let mut data = data.clone();
        // The keeper raises it with every message about a line, and the checks take no message that is not newer than the last one.
        if let Some(rev) = data.pointer_mut("/line/rev") {
            *rev = json!(5 + k);
        }
        match *kind {
            "listen_again" => app.job(kind, data).await,
            _ => app.say(kind, data).await,
        }
    }
    // The first look at the old line, when its words are sure. Of one in doubt there is none.
    let (mut came, end) = (app.has_read().await, Instant::now() + A_MOMENT * 3);
    while (world.model.times() == 0 && Instant::now() < end) || world.is_asked() {
        came.extend(app.stay(Duration::from_millis(10)).await);
    }
    came.extend(app.stay(A_MOMENT).await);
    let is_it = |message: &Value| !of_check(std::slice::from_ref(message), 5).is_empty();
    came.extend(say(&mut app, "me", 5, "When will you pay for the logo?").await);
    if !came.iter().any(is_it) {
        came.extend(came_until(&mut app, is_it).await);
    }
    let id = of_check(&came, 5)[0]["id"].as_str().expect("its name").to_owned();
    ["them-1", "me-5"].into_iter().find(|line| id.contains(line)).unwrap_or_else(|| panic!("{id}")).to_owned()
}

/// A mark that nobody touched is a hint beside a word. This relay has not sent it, and knows it by what the keeper says of the line.
#[tokio::test]
async fn a_mark_from_before_this_relay_is_no_doubt() {
    for position in [WordMarks::AsToday, WordMarks::EveryLine] {
        let said = [("line.translation", json!({"line": with_a_mark_of_before()}))];
        assert_eq!(brings_it_up(position, &said).await, "them-1", "{position:?}");
    }
}

/// One sign is missing, and the same word is one that somebody doubts: our user, who had it heard again, or a relay that is not sure.
#[tokio::test]
async fn what_does_not_look_like_a_mark_in_every_point_is_a_doubt() {
    type Change = fn(&mut Value);
    let not_quite: [(&str, Change); 10] = [
        ("heard again", |line| line["facts"][0]["tries"] = json!(2)),
        ("being heard again", |line| line["facts"][0]["state"] = json!("checking")),
        ("nobody could look", |line| line["facts"][0]["state"] = json!("not_checked")),
        ("a word that our user has tapped: one reading", |line| line["facts"][0]["readings"] = json!([{"value": "logo", "text": "logo", "ears": 1}])),
        ("another word than the live engine wrote", |line| line["facts"][0]["value"] = json!("lego")),
        ("no translation yet", |line| line["translation"] = Value::Null),
        ("a translation that still moves", |line| line["translation"]["state"] = json!("moving")),
        ("a translation that is sure", |line| line["translation"]["doubt"] = json!([])),
        ("unsure in one word of the translation", |line| line["translation"]["doubt"][0]["at"] = json!([5, 11])),
        ("unsure because of something else", |line| line["translation"]["doubt"][0]["fact_id"] = json!("them-1/f2")),
    ];
    let brought_up = join_all(not_quite.iter().map(async |(_, change)| {
        let mut line = with_a_mark_of_before();
        change(&mut line);
        brings_it_up(WordMarks::EveryLine, &[("line.translation", json!({"line": line}))]).await
    }));
    for ((what, _), by) in not_quite.iter().zip(brought_up.await) {
        assert_eq!(by, "me-5", "{what}");
    }
}

/// The keeper brings news about the word itself, or a job: our user had it heard again before the change, and that has ended now with nobody who
/// could say, or it goes on here. It stays a doubt of theirs, also when the translation of the line comes behind it.
#[tokio::test]
async fn a_word_that_the_keeper_has_news_of_is_no_mark_from_before() {
    let about = |line: Value| json!({"fact_id": "them-1/f1", "line": line});
    let of_the_line = json!({"line": with_a_mark_of_before()});
    let job = json!({"line_id": "them-1", "fact_id": "them-1/f1", "round": 2, "side": "them", "lang": "en", "sound": [685, 1_042],
                     "shown": "The logo payment is coming.", "fact": with_a_mark_of_before()["facts"][0]});
    for said in [
        vec![("fact.unsure", about(with_a_mark_of_before()))],
        vec![("fact.unsure", about(with_a_mark_of_before())), ("line.translation", of_the_line.clone())],
        vec![("fact.unsure", about(without_the_translation(with_a_mark_of_before()))), ("line.translation", of_the_line.clone())],
        vec![("listen_again", job), ("line.translation", of_the_line.clone())],
    ] {
        assert_eq!(brings_it_up(WordMarks::EveryLine, &said).await, "me-5", "{said:?}");
    }
    // The news of another fact says nothing about this one.
    let of_another = json!({"fact_id": "them-1/f2", "line": with_a_mark_of_before()});
    assert_eq!(brings_it_up(WordMarks::EveryLine, &[("fact.unsure", of_another)]).await, "them-1");
}

fn without_the_translation(mut line: Value) -> Value {
    line.as_object_mut().expect("a line").remove("translation");
    line
}

/// They named a price, and later in the call another one, and the card about that quotes the sentence of the first. The price in it is clear and
/// another word is in doubt. The app's keeper takes no card that quotes such a word, but it reads one that ever had a mark as a quiet mark for
/// good. So the relay sends no such card when our user has had the word heard again. A mark that nobody touched holds nothing back.
#[tokio::test]
async fn a_card_that_quotes_a_word_in_doubt_is_not_sent_and_one_that_quotes_a_mark_is() {
    for (what, tries, is_sent) in [("a mark that nobody has touched", 1, true), ("a word that our user had heard again", 2, false)] {
        let world = World::with(|_| total_of("t-website")).await;
        let mut file = pack("p_james", 5_000);
        file["topics"][0].as_object_mut().expect("the website").remove("deal");
        world.files.has(&file);
        let mut config = (*world.relay.config.get()).clone();
        config.ears.word_marks = WordMarks::EveryLine;
        world.relay.config.set(config);
        let mut app = world.call(&james()).await;
        let line = |tries: u32| {
            let mut line = price(1, 5_000, "clear", 2 + tries);
            line["state"] = json!("unsure");
            let readings = json!([{"value": "website", "text": "website", "ears": 1}, {"value": "webcam", "text": "webcam", "ears": 1}]);
            let fact = json!({"id": "them-1/f2", "kind": "word", "value": "website", "state": "unsure", "ears": 1, "tries": tries, "in_heard": [4, 11], "in_shown": [4, 11], "readings": readings});
            line["facts"].as_array_mut().expect("its facts").push(fact);
            line
        };
        app.say("line.settled", json!({"line": price(1, 5_000, "clear", 2)})).await;
        app.stay(A_MOMENT).await;
        app.say("line.translation", json!({"line": line(1)})).await;
        if tries > 1 {
            app.say("fact.unsure", json!({"fact_id": "them-1/f2", "line": line(tries)})).await;
        }
        let mut came = app.stay(A_MOMENT).await;
        came.extend(say(&mut app, "me", 2, "How are you today?").await);
        app.say("line.settled", json!({"line": price(3, 7_000, "clear", 2)})).await;
        came.extend(app.stay(A_MOMENT * 3).await);
        assert_eq!(of_check(&came, 2).len(), usize::from(is_sent), "{what}: {came:?}");
    }
}

/// With the switch "off" the relay knows of no marks, and every word in doubt is one.
#[tokio::test]
async fn with_the_switch_off_a_mark_from_before_is_a_word_in_doubt() {
    let said = [("line.translation", json!({"line": with_a_mark_of_before()}))];
    assert_eq!(brings_it_up(WordMarks::Off, &said).await, "me-5");
}

// ---- check 6

#[tokio::test]
async fn a_rule_speaks_on_a_private_card_when_either_side_breaks_it() {
    let file = sara();
    let world = world(&file).await;
    let mut app = world.call(&claims(1, "p_sara")).await;
    // The last one says whether their number is another one than agreed as well: ours is an offer, and 4,400 takes that offer.
    let said = [
        ("them", "I can pay 4,000 riyals for the website.", Some(4_000), true),
        ("me", "I can do the website for 4,200 riyals.", Some(4_200), false),
        // What our user refuses does not break his rule, and neither does a question for the least price.
        ("me", "The website for 4,300 riyals is too low.", None, false),
        ("them", "What is your lowest price for the website?", None, false),
        ("them", "الموقع بـ 4,100 ريال.", Some(4_100), true),
        ("them", "ویب سائٹ کے 4,400 ریال۔", Some(4_400), false),
    ];
    for ((side, text, breaks, is_changed), n) in said.into_iter().zip(1..) {
        let came = say(&mut app, side, n, text).await;
        let private = of_check(&came, 6);
        let now: Vec<Option<u64>> = private.iter().map(|card| card["vars"]["now"]["value"].as_u64()).collect();
        assert_eq!(now, breaks.map(Some).into_iter().collect::<Vec<_>>(), "{text}: {came:?}");
        for card in &private {
            assert_eq!((&card["private"], &card["title_key"], &card["file_id"]), (&json!(true), &json!("check.your_rule"), &json!("p_sara")));
            assert_eq!((&card["vars"]["op"], &card["vars"]["limit"]["value"]), (&json!("at_least"), &json!(4_567)));
            // One number, one card: behind the rule stands the agreed price, and where it is from.
            let agreed = if is_changed { &file["topics"][0]["deal"] } else { &Value::Null };
            let mut proof = vec![json!({"kind": "rule", "rule_id": "r-MARKRULE", "text": "MARKRULE: not below 4,567 for the website"})];
            proof.extend(agreed["proof"].as_array().into_iter().flatten().cloned());
            assert_eq!((&card["proof"], &card["vars"]["agreed"]), (&json!(proof), &agreed["value"]), "{text}");
        }
        for message in came.iter().filter(|message| !is_private(message)) {
            assert_eq!(tells_the_rule(&message.to_string()), None, "{text}: {message}");
        }
    }
    // They come back to a value that is good: the warnings have their answer.
    let came = say(&mut app, "them", 9, "I can pay 4,900 riyals for the website.").await;
    assert_eq!(of_check(&came, 6), Vec::<Value>::new());
    assert!(cards(&came).contains(&json!("answered")), "{came:?}");
}

/// Switched off, as the ticket names them: a late promise and our user's own rule have no card, each alone and both, and what the
/// rule forbids is told nowhere because of it.
#[tokio::test]
async fn a_promise_and_a_rule_that_are_switched_off_have_no_card() {
    for off in [vec![], vec![5], vec![6], vec![5, 6]] {
        let world = world(&sara()).await;
        let mut app = world.call(&CallClaims { quiet: Some(json!(off)), ..claims(1, "p_sara") }).await;
        let asked = say(&mut app, "me", 1, "When will you pay for the logo?").await;
        let price = say(&mut app, "them", 2, "I can pay 4,000 riyals for the website.").await;
        let is_on = |check: u8| usize::from(!off.contains(&check));
        assert_eq!((of_check(&asked, 5).len(), of_check(&price, 6).len()), (is_on(5), is_on(6)), "{off:?}: {asked:?}, {price:?}");
        // The price is another one than agreed too. Without the rule this is its card, and no word of a rule stands on it.
        assert_eq!(of_check(&price, 1).len(), 1 - is_on(6), "{off:?}: {price:?}");
        for message in asked.iter().chain(&price).filter(|message| !is_private(message)) {
            assert_eq!(tells_the_rule(&message.to_string()), None, "{off:?}: {message}");
        }
        assert_eq!(price.iter().any(is_private), is_on(6) == 1, "{off:?}");
        let sentences = |came: &[Value]| came.iter().filter(|message| message["of"] == "say" && message["data"]["item"]["card_id"].is_string()).count();
        assert_eq!((sentences(&asked), sentences(&price)), (is_on(5), 1), "{off:?}: one for each card");
    }
}

/// All that leaves the relay in one call, apart from the private cards.
struct Left {
    /// Every question to the model, and every one to the server, word for word.
    asked: Vec<String>,
    /// What the server is told of the call when it is over, without its times.
    told: Vec<Value>,
    paid: Vec<Value>,
    /// What the app gets: its id, and what it says. Private cards have a number in the ids of the others, so ids are not compared.
    app: Vec<(Value, Value)>,
    private: Vec<Value>,
    log: String,
}

#[derive(Clone, Default)]
struct Paper(Arc<Mutex<Vec<u8>>>);

impl std::io::Write for Paper {
    fn write(&mut self, bytes: &[u8]) -> std::io::Result<usize> {
        self.0.lock().unwrap().extend_from_slice(bytes);
        Ok(bytes.len())
    }

    fn flush(&mut self) -> std::io::Result<()> {
        Ok(())
    }
}

fn without_times(mut told: Value) -> Value {
    fn clean(value: &mut Value) {
        match value {
            Value::Object(fields) => {
                fields.retain(|name, _| !(name.ends_with("_at") || name == "at" || name.starts_with("within_") || name.ends_with("_ms") || name == "part"));
                fields.values_mut().for_each(clean);
            }
            Value::Array(all) => all.iter_mut().for_each(clean),
            _ => {}
        }
    }
    clean(&mut told);
    told
}

async fn whole_call(file: &Value) -> Left {
    let paper = Paper::default();
    let writer = paper.clone();
    // See `our_users_own_rule_stands_only_on_a_private_card` for the second listener.
    let _second = tracing::Dispatch::new(assist_relay::logging::subscriber("trace", std::io::sink));
    let _log = tracing::subscriber::set_default(assist_relay::logging::subscriber("trace", move || writer.clone()));
    let world = world(file).await;
    let numbers = Server::at(Method::POST, NUMBERS_PATH);
    numbers.says(Says::Answer(json!({})));
    world.relay.calls.send_numbers(numbers.start().await);
    let mut app = world.call(&claims(1, "p_sara")).await;
    let mut came = Vec::new();
    for ((text, ..), n) in KNOWS.into_iter().zip(1..) {
        for (side, more) in [("them", 0), ("me", 1)] {
            came.extend(say(&mut app, side, n * 2 + more, text).await);
        }
    }
    let mut over = state(Some("p_sara"));
    (over["state"], over["checks"]) = (json!("ended"), json!("off"));
    app.say("call.state", over).await;
    came.extend(app.until_close().await);
    numbers.is_asked(1).await;
    let id = |message: &Value| message["data"].get("id").unwrap_or(&message["data"]["item"]["id"]).clone();
    let says = |message: &Value| match message["of"].as_str() {
        Some("card") => {
            let item = &message["data"]["item"];
            json!([item["check"], item["level"], item["topic"], item["vars"], item["proof"], item["why"], message["data"]["made_from"]])
        }
        Some("card_gone" | "say_gone") => json!(message["data"]["reason"]),
        // The id of a sentence is the moment it was asked for. Only what it says is here.
        Some("say") => {
            let item = &message["data"]["item"];
            json!([item["purpose"], item["lang"], item["text"], item["meaning"], item["why"], message["data"]["made_from"]])
        }
        _ => message.clone(),
    };
    let private = came.iter().filter(|message| is_private(message)).map(|message| message["data"]["item"].clone()).collect();
    let private_ids: Vec<Value> = came.iter().filter(|message| is_private(message)).map(|message| message["data"]["item"]["id"].clone()).collect();
    let is_of_a_rule = |message: &Value| is_private(message) || (message["of"] == "card_gone" && private_ids.contains(&message["data"]["id"]));
    let paid = world.bills.0.lock().unwrap().iter().map(|line| json!([line.call, line.kind, line.model, line.input, line.cached, line.written, line.output, line.micro_usd, line.how])).collect();
    let mut asked = world.model.asked.lock().unwrap().clone();
    asked.extend(world.files.asked.lock().unwrap().iter().map(Value::to_string));
    Left {
        asked,
        told: numbers.questions().into_iter().map(without_times).collect(),
        paid,
        app: came.iter().filter(|message| !is_of_a_rule(message)).map(|message| (id(message), says(message))).collect(),
        private,
        log: String::from_utf8(paper.0.lock().unwrap().clone()).expect("text"),
    }
}

/// The same call twice, with the rule in the file and without it. Not one letter differs in what the model, the server and the
/// other cards get, so nobody can tell from there that our user has a rule. Only our user's own screen has one card for a number
/// that is another one than agreed and breaks the rule as well: the private one, and it says all that the other one would.
#[tokio::test]
async fn nothing_that_leaves_the_relay_tells_that_there_is_a_rule() {
    let with = whole_call(&sara()).await;
    let mut file = sara();
    file["private"] = json!({"rules": []});
    let without = whole_call(&file).await;

    // The rule was awake, and the call was a real one.
    assert!(with.private.len() >= 4, "{} private cards", with.private.len());
    assert_eq!(without.private, Vec::<Value>::new());
    assert!(with.asked.len() > 12 && with.app.len() > 4, "{} questions, {} messages", with.asked.len(), with.app.len());
    assert!(with.log.contains("checks_ended"), "the log is there: {}", with.log);

    assert_eq!(with.asked, without.asked, "a question");
    assert_eq!(with.told, without.told, "what the server is told");
    assert_eq!(with.paid, without.paid, "the lines about the money");
    let spoken_for: Vec<&Value> = with.private.iter().filter(|card| card["vars"]["agreed"].is_object()).collect();
    let [of_the_rule] = spoken_for[..] else { panic!("one number of this call is both: {spoken_for:?}") };
    let is_spoken_for = |(_, says): &&(Value, Value)| says[0] == 1 && says[5] == of_the_rule["why"];
    let (id, agreed) = without.app.iter().find(is_spoken_for).expect("without the rule it is the card about the price");
    assert_eq!((&agreed[3]["agreed"], &agreed[3]["now"]), (&of_the_rule["vars"]["agreed"], &of_the_rule["vars"]["now"]));
    assert_eq!(agreed[4].as_array().unwrap()[..], of_the_rule["proof"].as_array().unwrap()[1..], "where it was agreed");
    let others: Vec<&Value> = without.app.iter().filter(|(other, _)| other.is_null() || other != id).map(|(_, says)| says).collect();
    let app: Vec<&Value> = with.app.iter().map(|(_, says)| says).collect();
    assert_eq!(app, others, "another message to the app");
    let elsewhere = [&json!(with.asked), &json!(with.told), &json!(with.paid), &json!(app)];
    for text in elsewhere.into_iter().map(Value::to_string).chain([with.log]) {
        assert_eq!(tells_the_rule(&text), None);
    }
}

// ---- when it ends

#[tokio::test]
async fn a_rule_and_a_promise_of_the_old_file_say_nothing_after_a_change() {
    let world = world(&sara()).await;
    let mut james = pack("p_james", 5_000);
    // He is a client too, so 4,000 breaks his rule as it breaks hers.
    james["kind"] = json!("client");
    james["private"] = json!({"rules": [{"id": "r-OTHERRULE", "topic": "t-website", "kind": "price", "op": "at_least",
                                         "value": {"kind": "amount", "value": 4_567, "unit": "SAR"}, "text": "OTHERRULE: not below 4,567 for the website"}]});
    world.files.has(&james);
    let mut app = world.call(&claims(1, "p_sara")).await;
    assert_eq!(of_check(&say(&mut app, "me", 1, "When will you pay for the logo?").await, 5).len(), 1);
    assert_eq!(of_check(&say(&mut app, "them", 2, "I can pay 4,000 riyals for the website.").await, 6).len(), 1);

    app.say("call.state", state(Some("p_james"))).await;
    app.say("ticket", json!({"token": signed(&claims(2, "p_james"))})).await;
    let came = file_is_there(&mut app, "p_james").await;
    let ends = cards(&came);
    assert!(ends.len() >= 2 && ends.iter().all(|end| end == "file_changed"), "{came:?}");
    let is_his = |message: &Value| message.to_string().contains("OTHERRULE");
    let mut came = say(&mut app, "me", 3, "When will you pay for the logo?").await;
    came.extend(say(&mut app, "them", 4, "I can pay 4,000 riyals for the website.").await);
    drop(app);
    sleep(AGAIN).await;
    let mut app = world.relay.open(&number(3, claims(2, "p_james"))).await.expect("its place");
    app.at_ms = 9_500;
    app.say("call.state", state(Some("p_james"))).await;
    // His own rule speaks, and nothing of hers comes behind it.
    if !came.iter().any(is_his) {
        came.extend(came_until(&mut app, is_his).await);
    }
    came.extend(app.stay(A_MOMENT * 2).await);
    assert_eq!(of_check(&came, 5), Vec::<Value>::new(), "James promised nothing");
    assert!(!came.iter().any(|message| message.to_string().contains("MARKRULE")), "{came:?}");
}

#[tokio::test]
async fn without_the_right_the_private_card_goes_and_does_not_come_back() {
    let world = world(&sara()).await;
    let mut app = world.call(&claims(1, "p_sara")).await;
    assert_eq!(of_check(&say(&mut app, "them", 1, "I can pay 4,000 riyals for the website.").await, 6).len(), 1);
    // Nobody else comes into this call: not a colleague, and not the same person from another workspace.
    for (person, workspace) in [("32", "12"), ("31", "13")] {
        assert!(world.relay.open(&with_file(2, "p_sara", ticket(person, workspace, "c-1"))).await.is_err(), "{person} of {workspace}");
    }
    world.relay.calls.take_right("c-1", Until::now(9), "checks");
    let came = cards(&app.stay(A_MOMENT).await);
    assert!(!came.is_empty() && came.iter().all(|end| end == "expired"), "{came:?}");
    drop(app);
    sleep(AGAIN).await;
    let mut app = world.relay.open(&number(2, claims(1, "p_sara"))).await.expect("its place");
    app.at_ms = 5_500;
    app.say("call.state", state(Some("p_sara"))).await;
    let mut came = app.stay(A_MOMENT * 2).await;
    came.extend(say(&mut app, "them", 3, "I can pay 4,200 riyals for the website.").await);
    assert!(!came.iter().any(|message| message["of"] == "card" || tells_the_rule(&message.to_string()).is_some()), "{came:?}");
}
