//! What to say, in the running call: a card has its sentence, our user's taps have theirs, and one that is not right any more is
//! taken back. The app sends its lines to the relay, and the server and the models only pretend, on 127.0.0.1. How a sentence is
//! asked for and checked has its own tests (`say_it.rs`). All words, names and numbers here are invented.

mod checks;
mod common;
mod hearing;

use std::sync::atomic::Ordering;
use std::time::Duration;

use assist_relay::checks::say;
use assist_relay::checks::used::NO_MORE_ANSWERS;
use checks::{A_MOMENT, World, cards, james, price, said, say_price, state, total_of, with_file};
use hearing::{App, number, ticket};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, sleep};

const KEEP: &str = "For the website we agreed on 5,000 riyals. Shall we stay with that?\nاتفقنا على 5,000 ريال للموقع. هل نبقى على اتفاقنا؟";
const FINE: &str = "I’m well, thank you. And you?\nبخير، شكرًا لك. وأنت؟";
/// However busy this machine is, by then it is there.
const AT_LAST: Duration = Duration::from_secs(20);

/// The kinds of result among these messages, and what is in them. What was agreed, and a word that was listened to again, have their
/// own tests (`agreed.rs`, `listen_again.rs`).
fn results(messages: &[Value]) -> Vec<(String, Value)> {
    let of = |message: &Value| Some((message["of"].as_str()?.to_owned(), message["data"].clone()));
    messages.iter().filter_map(of).filter(|(of, _)| !["agreed", "fact"].contains(&of.as_str())).collect()
}

fn of<'r>(results: &'r [(String, Value)], kind: &str) -> Vec<&'r Value> {
    results.iter().filter(|(of, _)| of == kind).map(|(_, data)| data).collect()
}

/// All that comes until there are so many of this kind, and a moment more.
async fn until(app: &mut App<DuplexStream>, kind: &str, count: usize) -> Vec<(String, Value)> {
    let (end, mut came) = (Instant::now() + AT_LAST, Vec::new());
    while of(&came, kind).len() < count && Instant::now() < end {
        came.extend(results(&app.stay(Duration::from_millis(10)).await));
    }
    came.extend(results(&app.stay(A_MOMENT).await));
    came
}

/// James's file is open, and a price that is not the agreed one was said: its card, and its sentence.
async fn with_a_sentence(world: &World) -> (App<DuplexStream>, Value, Value) {
    let mut app = world.call(&james()).await;
    say_price(&mut app, 1, 5_600).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!(came.iter().map(|(of, _)| of.as_str()).collect::<Vec<_>>(), ["card", "say"], "{came:?}");
    (app, came[0].1["item"].clone(), came[1].1.clone())
}

async fn command(app: &mut App<DuplexStream>, command: &str, id: &str, data: Value) {
    app.job("command", json!({"command": command, "command_id": id, "call": app.call, "data": data})).await;
}

/// A line of theirs without a number.
fn plain(n: u32, text: &str) -> Value {
    let mut line = price(n, 1, "clear", 2);
    (line["heard"]["text"], line["shown"]["text"], line["facts"]) = (json!(text), json!(text), json!([]));
    line
}

#[tokio::test]
async fn a_card_has_its_sentence_and_then_the_app_has_both() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    let (_app, card, say) = with_a_sentence(&world).await;
    let (sentence, meaning) = KEEP.split_once('\n').expect("two lines");
    let item = &say["item"];
    assert_eq!((&item["text"], &item["meaning"]["text"], &item["lang"]), (&json!(sentence), &json!(meaning), &json!("en")));
    assert_eq!((&item["card_id"], &item["file_id"], &item["purpose"]), (&card["id"], &json!("p_james"), &json!("reply")));
    assert_eq!(say["made_from"], json!([{"line_id": "them-1", "text": "The website is 5600 riyals."}]));
    assert!(item.get("command_id").is_none(), "nobody asked for it");
    let asked = world.model.wrote_for();
    assert_eq!((asked.len(), &asked[0]["about"]), (1, &json!("changed_since_agreed")));
}

/// The number breaks our user's own rule as well, so its one card is the private one. The sentence is about the agreed price on it,
/// and nobody who writes one, or hears it, learns that there is a rule.
#[tokio::test]
async fn a_price_that_breaks_a_rule_has_its_sentence_and_the_rule_is_in_none() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    let mut app = world.call(&james()).await;
    say_price(&mut app, 1, 15_000).await;
    let came = until(&mut app, "say", 1).await;
    let [(_, card), (_, say)] = &came[..] else { panic!("one card and its sentence: {came:?}") };
    assert_eq!((&card["item"]["check"], &card["item"]["private"], &card["item"]["vars"]["agreed"]["value"]), (&json!(6), &json!(true), &json!(5_000)));
    assert_eq!((&say["item"]["card_id"], say["item"]["text"].as_str()), (&card["item"]["id"], KEEP.lines().next()));
    let asked = world.model.wrote_for();
    assert_eq!((asked.len(), &asked[0]["about"]), (1, &json!("changed_since_agreed")));
    let all = world.model.asked.lock().unwrap().join("\n") + &say.to_string();
    for secret in ["MARKRULE", "14567", "14,567", "at_most"] {
        assert!(card.to_string().contains(secret) || secret == "14,567", "the card knows it: {secret}");
        assert!(!all.contains(secret), "{secret}");
    }
}

#[tokio::test]
async fn without_a_model_the_ready_sentence_comes_in_time() {
    let world = World::simple().await;
    // Switched off, down, and too slow.
    for (n, is_on) in [(1, false), (2, true), (3, true)] {
        if is_on {
            world.sentences(move |_| (n == 3).then(|| KEEP.into()));
        }
        let mut app = world.call(&with_file(1, "p_james", ticket("31", "12", &format!("c-{n}")))).await;
        world.model.takes_ms.store(20, Ordering::SeqCst);
        app.say("line.final", json!({"line": price(1, 5_600, "held", 1)})).await;
        assert!(results(&app.stay(A_MOMENT * 2).await).is_empty());
        if n == 3 {
            world.model.takes_ms.store(4_000, Ordering::SeqCst);
        }
        let clear = Instant::now();
        app.say("line.settled", json!({"line": price(1, 5_600, "clear", 2)})).await;
        let came = until(&mut app, "say", 1).await;
        let says = of(&came, "say");
        assert_eq!(says.len(), 1, "{n}: {came:?}");
        let text = says[0]["item"]["text"].as_str().expect("a text");
        assert!(text.contains("5,000") && !text.contains("5,600") && text != KEEP.lines().next().unwrap(), "{n}: {text}");
        assert!(clear.elapsed() < Duration::from_secs(5), "{n}: {:?}", clear.elapsed());
    }
}

/// The sentences of this call are used up: our user hears it once, and a new price has its card still.
#[tokio::test]
async fn who_gets_no_more_suggestions_hears_it_once_and_has_the_cards_still() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    // One sentence, and nobody writes short replies.
    world.switch(|rows| rows["asks"]["sentence"] = json!({"models": [say::MODEL], "timeout_ms": 1_500, "most_asks": 1, "most_cents": 15}));
    let mut app = world.call(&james()).await;
    let (end, mut came) = (Instant::now() + AT_LAST, Vec::new());
    for (n, riyals) in [(1, 5_600), (2, 5_700)] {
        say_price(&mut app, n, riyals).await;
        came.extend(app.stay(A_MOMENT).await);
    }
    while came.iter().all(|message| message["type"] != "checks") && Instant::now() < end {
        came.extend(app.stay(Duration::from_millis(10)).await);
    }
    say_price(&mut app, 3, 5_800).await;
    while cards(&came).iter().filter_map(said).next_back() != Some(5_800) && Instant::now() < end {
        came.extend(app.stay(Duration::from_millis(10)).await);
    }
    came.extend(app.stay(A_MOMENT).await);
    let told: Vec<Value> = came.iter().filter(|message| message["type"] == "checks").map(|told| json!([told["state"], told["code"], told["message"]])).collect();
    assert_eq!(told, [json!(["on", "no_more_answers", NO_MORE_ANSWERS])]);
    assert_eq!(cards(&came).iter().filter_map(said).next_back(), Some(5_800));
    assert_eq!(world.model.wrote_for().len(), 1);
}

#[tokio::test]
async fn our_user_can_have_another_one_or_none() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    let (mut app, card, say) = with_a_sentence(&world).await;
    let first = say["item"]["id"].clone();
    world.model.writes(|about| (about["not_again"] != json!([])).then(|| "We said 5,000 riyals for the website. Is that still okay?\nقلنا 5,000 ريال للموقع. هل ما زال مناسبًا؟".into()));
    command(&mut app, "say.another", "k-1", json!({"id": first})).await;
    let came = until(&mut app, "say", 1).await;
    let [(_, other)] = &came[..] else { panic!("{came:?}") };
    assert_eq!((&other["item"]["command_id"], &other["item"]["card_id"]), (&json!("k-1"), &card["id"]));
    assert_ne!(other["item"]["id"], first);
    assert!(other["item"]["text"].as_str().unwrap().starts_with("We said"), "{other}");
    // The app has closed it: nobody tells it of that sentence again.
    command(&mut app, "say.close", "k-2", json!({"id": other["item"]["id"]})).await;
    app.say("line.gone", json!({"line_id": "them-1"})).await;
    let came = until(&mut app, "card_gone", 1).await;
    assert_eq!(of(&came, "say_gone"), Vec::<&Value>::new());
}

#[tokio::test]
async fn help_me_brings_an_answer_to_their_newest_line() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = world.call(&james()).await;
    app.say("line.settled", json!({"line": plain(1, "How are you today?")})).await;
    assert!(results(&app.stay(A_MOMENT * 2).await).is_empty(), "nobody asked, and the level is `needed`");
    // The app sends a command again when it does not know whether it came.
    for _ in 0..2 {
        command(&mut app, "say.ask", "k-1", json!({"text": ""})).await;
    }
    let came = until(&mut app, "say", 1).await;
    let [(_, say)] = &came[..] else { panic!("{came:?}") };
    assert_eq!((&say["item"]["purpose"], &say["item"]["command_id"], &say["item"]["why"]["line_id"]), (&json!("answer"), &json!("k-1"), &json!("them-1")));
    // A question in words is no wish for a sentence.
    command(&mut app, "say.ask", "k-2", json!({"text": "What did we agree?"})).await;
    // And no name of a command goes on and on.
    command(&mut app, "say.ask", &"k".repeat(101), json!({"text": ""})).await;
    app.stay(A_MOMENT).await;
    assert_eq!(world.model.wrote_for().len(), 1);
}

/// The button "Help me answer" is off for people, and an app that still sends its empty press gets nothing for it, in every state of the
/// call. The card and its sentence, another one, and what our user asks for in words come as before.
#[tokio::test]
async fn as_people_have_it_an_empty_press_is_not_answered_and_nothing_else_changes() {
    let world = World::as_people_have_it(|_| total_of("t-website")).await;
    world.files.has(&checks::pack("p_james", 5_000));
    world.sentences(|_| Some(FINE.into()));
    let mut app = world.call(&james()).await;
    app.say("line.settled", json!({"line": plain(1, "How are you today?")})).await;
    for (id, data) in [("k-1", json!({"text": ""})), ("k-2", json!({"text": "  "})), ("k-3", json!({}))] {
        command(&mut app, "say.ask", id, data).await;
    }
    assert_eq!(results(&app.stay(A_MOMENT * 4).await), []);
    assert_eq!(world.model.wrote_for().len(), 0, "nobody is asked, and nothing is paid");

    // The press takes no place: a wish that is on its way still has its sentence.
    command(&mut app, "say.ask", "k-4", json!({"text": LATER})).await;
    command(&mut app, "say.ask", "k-5", json!({"text": ""})).await;
    assert_eq!(answers(&until(&mut app, "say", 1).await), [("k-4".to_owned(), "I’m well, thank you. And you?".to_owned())]);
    assert_eq!(world.model.wrote_for().len(), 1);

    world.sentences(|_| Some(KEEP.into()));
    say_price(&mut app, 2, 5_600).await;
    let came = until(&mut app, "say", 1).await;
    let [card, say] = [of(&came, "card"), of(&came, "say")].map(|items| items.last().expect("the card and its sentence").to_owned()["item"].clone());
    assert_eq!((&say["card_id"], say["text"].as_str()), (&card["id"], KEEP.lines().next()));
    // Beside a card an empty press brought its ready sentence.
    command(&mut app, "say.ask", "k-6", json!({"text": ""})).await;
    assert_eq!(results(&app.stay(A_MOMENT * 4).await), []);
    command(&mut app, "say.another", "k-7", json!({"id": say["id"]})).await;
    assert_eq!(answers(&until(&mut app, "say", 1).await)[0].0, "k-7");
}

/// With the server's row `sentence` off the ready sentence of the code comes with its card, whatever language they speak, and nobody is
/// asked or paid. All that waits for a sentence goes on: another one, the answer from the file, "not sure" to a wish. For the window to
/// offer that, one kind that answers has to be on: `answer`, which is for the web alone, and the web is switched off.
#[tokio::test]
async fn with_the_row_of_sentences_off_the_ready_one_comes_with_its_card_and_nothing_is_paid() {
    let world = World::as_people_have_it(|_| total_of("t-website")).await;
    world.files.has(&checks::pack("p_james", 5_000));
    world.model.writes(|_| Some(KEEP.into()));
    let of_the_model = KEEP.lines().next().expect("a sentence");
    // Only the first look: the window is told that nobody can write, and takes its buttons away.
    let mut app = world.relay.open(&james()).await.expect("a place");
    assert_eq!(app.next().await["sentences"], "off");
    drop(app);

    world.switch(|rows| rows["asks"]["answer"] = json!({"models": ["claude-opus-5-5"], "timeout_ms": 6_000, "most_asks": 10, "most_cents": 45}));
    for (n, speak) in (2..).zip(["en", "ar", "ur"]) {
        let claims = |call: &str| with_file(n, "p_james", ticket("31", "12", &format!("{call}-{speak}")));
        let mut app = world.relay.open(&claims("c-first")).await.expect("a place");
        assert_eq!(app.next().await["sentences"], Value::Null, "missing means on");
        drop(app);

        let mut app = world.call(&claims("c-then")).await;
        let mut sides = state(Some("p_james"));
        sides["sides"]["them"]["lang"] = json!(speak);
        app.say("call.state", sides).await;
        say_price(&mut app, 1, 5_600).await;
        // Both in the same moment: nobody is waited for.
        let came = until(&mut app, "card", 1).await;
        assert_eq!(came.iter().map(|(of, _)| of.as_str()).collect::<Vec<_>>(), ["card", "say"], "{speak}: {came:?}");
        let mut say = came[1].1["item"].clone();
        assert_eq!((&say["card_id"], &say["lang"]), (&came[0].1["item"]["id"], &json!(speak)));
        let mut seen = vec![say["text"].clone()];
        for again in 0..3 {
            command(&mut app, "say.another", &format!("k-{again}"), json!({"id": say["id"]})).await;
            say = of(&until(&mut app, "say", 1).await, "say")[0]["item"].clone();
            assert!(say["text"].is_string() && !seen.contains(&say["text"]), "{speak}: {seen:?}, {say}");
            seen.push(say["text"].clone());
        }
        assert!(!seen.contains(&json!(of_the_model)));

        command(&mut app, "say.ask", "k-8", json!({"text": "What did we agree for the website?"})).await;
        let told = answers(&until(&mut app, "say", 1).await);
        assert!(told.len() == 1 && told[0].1.contains("5,000"), "{speak}: {told:?}");
        command(&mut app, "say.ask", "k-9", json!({"text": LATER})).await;
        assert_eq!(answers(&until(&mut app, "say", 1).await), [("k-9".to_owned(), NOT_SURE.to_owned())]);
    }
    assert_eq!(world.model.wrote_for().len(), 0);
    let paid: Vec<_> = world.bills.0.lock().unwrap().iter().map(|bill| bill.kind).filter(|kind| *kind != "first_look").collect();
    assert!(paid.is_empty(), "{paid:?}");
}

const NOT_SURE: &str = "هذه النقطة تحتاج إلى تأكيد. قل إنك ستؤكدها كتابيًا.";
const LATER: &str = "How do I tell them that the photos will be late?";

/// What our user reads for each command: the sentence, or the note.
fn answers(came: &[(String, Value)]) -> Vec<(String, String)> {
    let text = |value: &Value| value.as_str().unwrap_or_default().to_owned();
    let of_one = |say: &&Value| (text(&say["item"]["command_id"]), text(say["item"].get("text").unwrap_or(&say["item"]["note"]["text"])));
    of(came, "say").iter().map(of_one).collect()
}

/// "How do I tell them …": the sentence is for the other side, and it says which command it answers.
#[tokio::test]
async fn what_our_user_wants_to_say_becomes_a_sentence() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = world.call(&james()).await;
    app.say("line.settled", json!({"line": plain(1, "How are you today?")})).await;
    for _ in 0..2 {
        command(&mut app, "say.ask", "k-1", json!({"text": format!("  {LATER} ")})).await;
    }
    let came = until(&mut app, "say", 1).await;
    let [(_, say)] = &came[..] else { panic!("one sentence and nothing else: {came:?}") };
    let item = &say["item"];
    assert_eq!((&item["text"], &item["purpose"], &item["command_id"]), (&json!(FINE.lines().next()), &json!("answer"), &json!("k-1")));
    assert_eq!((&item["why"]["line_id"], item.get("note"), item.get("sources")), (&json!("them-1"), None, None));
    let asked = world.model.wrote_for();
    assert_eq!((asked.len(), &asked[0]["about"], &asked[0]["wish"]), (1, &json!("wish"), &json!(LATER)));
    // Its line is gone, and so is the sentence that stands on it.
    app.say("line.gone", json!({"line_id": "them-1"})).await;
    assert_eq!(of(&until(&mut app, "say_gone", 1).await, "say_gone")[0]["id"], item["id"]);
}

/// The rule of the file is "at most 14,567" for the website. Nothing that tells it, and no word of a limit, goes to a model.
#[tokio::test]
async fn a_wish_that_tells_a_rule_never_leaves() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = world.call(&james()).await;
    app.say("line.settled", json!({"line": plain(1, "How are you today?")})).await;
    let wishes = ["How do I tell them 14,567 is all?", "tell them no, our lowest is 3,000", "how do I say we can't go lower", "unko kaise kahun ke is se kam nahi", "كيف أقول لهم هذا آخر سعر"];
    for (n, wish) in wishes.iter().enumerate() {
        let id = format!("k-{n}");
        command(&mut app, "say.ask", &id, json!({"text": wish})).await;
        assert_eq!(answers(&until(&mut app, "say", 1).await), [(id, NOT_SURE.into())], "{wish}");
    }
    assert_eq!(world.model.wrote_for(), Vec::<Value>::new());
    // The first look has read their line, and only that.
    let asked = world.model.asked.lock().unwrap().join("\n");
    assert!(world.model.times() <= 1 && wishes.iter().all(|wish| !asked.contains(wish)), "{asked}");
    // It is the words, not the file: another wish beside the same rule is written.
    command(&mut app, "say.ask", "k-9", json!({"text": LATER})).await;
    assert_eq!(until(&mut app, "say", 1).await[0].1["item"]["text"], json!(FINE.lines().next()));
    assert!(!world.model.wrote_for()[0].to_string().contains("14567"));
}

/// The window waits for an answer. However a wish ends, it has one.
#[tokio::test]
async fn a_wish_without_a_sentence_is_answered_with_not_sure() {
    // Switched off, down, a sentence that may not be said, and too slow.
    for n in 1..=4 {
        let world = World::simple().await;
        if n > 1 {
            world.sentences(move |_| [None, Some(FINE.into()), Some("Yes, we accept 3,000 riyals.\nنعم، نقبل 3,000 ريال.".into())][if n == 3 { 2 } else { usize::from(n == 4) }].clone());
        }
        let mut app = world.call(&james()).await;
        app.say("line.settled", json!({"line": plain(1, "How are you today?")})).await;
        if n == 4 {
            world.model.takes_ms.store(30_000, Ordering::SeqCst);
        }
        let asked = Instant::now();
        command(&mut app, "say.ask", "k-1", json!({"text": LATER})).await;
        assert_eq!(answers(&until(&mut app, "say", 1).await), [("k-1".into(), NOT_SURE.into())], "{n}");
        assert!(asked.elapsed() < Duration::from_secs(9), "{n}: {:?}", asked.elapsed());
        assert_eq!(world.model.wrote_for().len(), usize::from(n > 1), "{n}");
    }
}

/// The right to sentences goes while one is written, and somebody without it asks for one.
#[tokio::test]
async fn a_wish_without_the_right_is_answered_at_once() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = world.call(&james()).await;
    app.say("line.settled", json!({"line": plain(1, "How are you today?")})).await;
    world.model.takes_ms.store(30_000, Ordering::SeqCst);
    command(&mut app, "say.ask", "k-1", json!({"text": LATER})).await;
    assert!(results(&app.stay(A_MOMENT * 2).await).is_empty());
    let mut less = number(2, james());
    less.rights = Some(["ear2", "checks", "agreed"].map(String::from).into());
    app.say("ticket", json!({"token": hearing::signed(&less)})).await;
    assert_eq!(answers(&until(&mut app, "say", 1).await), [("k-1".into(), NOT_SURE.into())]);
    command(&mut app, "say.ask", "k-2", json!({"text": LATER})).await;
    assert_eq!(answers(&until(&mut app, "say", 1).await), [("k-2".into(), NOT_SURE.into())]);
    assert_eq!(world.model.wrote_for().len(), 1);
}

/// The window shows one answer at a time: that of the newest question. And nothing of one person's call is said in the next one's.
#[tokio::test]
async fn a_newer_question_and_another_file_take_the_place_of_a_wish() {
    let world = World::simple().await;
    world.files.has(&checks::pack("p_sara", 5_000));
    world.sentences(|_| Some(FINE.into()));
    let mut app = world.call(&james()).await;
    app.say("line.settled", json!({"line": plain(1, "How are you today?")})).await;
    world.model.takes_ms.store(700, Ordering::SeqCst);
    command(&mut app, "say.ask", "k-1", json!({"text": "tell them hello"})).await;
    command(&mut app, "say.ask", "k-2", json!({"text": LATER})).await;
    command(&mut app, "say.ask", "k-3", json!({"text": "What did they say about the video?"})).await;
    let came = results(&app.stay(Duration::from_millis(1_500)).await);
    assert_eq!(answers(&came), [("k-3".into(), NOT_SURE.into())], "{came:?}");

    command(&mut app, "say.ask", "k-4", json!({"text": LATER})).await;
    app.say("ticket", json!({"token": hearing::signed(&with_file(2, "p_sara", number(2, ticket("31", "12", "c-1"))))})).await;
    app.say("call.state", state(Some("p_sara"))).await;
    let came = results(&app.stay(Duration::from_millis(1_500)).await);
    assert!(of(&came, "say").is_empty(), "{came:?}");
}

#[tokio::test]
async fn a_sentence_that_is_not_right_any_more_is_taken_back() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    for (n, reason) in [(1, "line_gone"), (2, "fact_changed"), (3, "wrong"), (4, "file_changed")] {
        world.files.has(&checks::pack("p_james", 5_000));
        let mut app = world.call(&with_file(1, "p_james", ticket("31", "12", &format!("c-{n}")))).await;
        say_price(&mut app, 1, 5_600).await;
        let came = until(&mut app, "say", 1).await;
        let (card, say) = (of(&came, "card")[0]["item"].clone(), of(&came, "say")[0]["item"].clone());
        match n {
            1 => app.say("line.gone", json!({"line_id": "them-1"})).await,
            2 => app.say("line.settled", json!({"line": price(1, 5_700, "clear", 3)})).await,
            3 => command(&mut app, "card.wrong", "k-1", json!({"card_id": card["id"]})).await,
            _ => app.say("call.state", state(None)).await,
        }
        let came = until(&mut app, "say_gone", 1).await;
        assert_eq!(of(&came, "say_gone"), [&json!({"id": say["id"], "reason": reason})], "{reason}: {came:?}");
        // A new sentence, when there is one, comes after the end of the old one.
        let at = |kind: &str| came.iter().position(|(of, _)| of == kind);
        assert!(at("say").is_none_or(|new| at("say_gone").is_some_and(|gone| gone < new)), "{reason}: {came:?}");
    }
}

/// Nobody has understood their next number yet, so the card goes. It was about something else: the same card stands there again, with
/// the same sentence, and no model is asked for one a second time.
#[tokio::test]
async fn a_card_that_stands_again_has_its_sentence_and_nobody_pays_twice() {
    let world = World::with(|asked| total_of(if asked.to_string().contains("logo is") { "none" } else { "t-website" })).await;
    world.files.has(&checks::pack("p_james", 5_000));
    world.sentences(|_| Some(KEEP.into()));
    let (mut app, card, say) = with_a_sentence(&world).await;
    app.say("check.card", json!({"card": card})).await;
    for n in 2..4 {
        world.model.takes_ms.store(2_000, Ordering::SeqCst);
        app.at_ms = u64::from(n) * 5_000;
        let text = "The logo is 6,900 riyals as you know.";
        let mut line = price(n, 6_900, "clear", 2);
        (line["heard"]["text"], line["shown"]["text"], line["facts"][0]["in_shown"]) = (json!(text), json!(text), json!([12, 24]));
        app.say("line.settled", json!({"line": line})).await;
        let came = until(&mut app, "say", 1).await;
        assert_eq!(came.iter().map(|(of, _)| of.as_str()).collect::<Vec<_>>(), ["say_gone", "card_gone", "card", "say"], "{came:?}");
        assert_eq!(came[2].1["item"], card);
        let again = &came[3].1["item"];
        assert_eq!((&again["text"], &again["card_id"]), (&say["item"]["text"], &say["item"]["card_id"]));
    }
    assert_eq!(world.model.wrote_for().len(), 1);
}

/// Our user has read the card and closes it, or the app shows another one: the sentence they are just saying stays.
#[tokio::test]
async fn a_sentence_may_stay_longer_than_its_card() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    for (n, how) in ["card.close", "card.not_important", "replaced"].into_iter().enumerate() {
        let mut app = world.call(&with_file(1, "p_james", ticket("31", "12", &format!("c-{n}")))).await;
        say_price(&mut app, 1, 5_600).await;
        let came = until(&mut app, "say", 1).await;
        let (card, say) = (of(&came, "card")[0]["item"].clone(), of(&came, "say")[0]["item"].clone());
        if how == "replaced" {
            app.say("check.gone", json!({"card_id": card["id"], "reason": how})).await;
        } else {
            command(&mut app, how, "k-1", json!({"card_id": card["id"]})).await;
        }
        let came = results(&app.stay(A_MOMENT * 2).await);
        assert!(came.iter().all(|(kind, _)| kind != "say_gone" && kind != "card_gone"), "{how}: {came:?}");
        // It still stands on the line. When that goes, nobody said it.
        app.say("line.gone", json!({"line_id": "them-1"})).await;
        let came = until(&mut app, "say_gone", 1).await;
        assert_eq!(of(&came, "say_gone"), [&json!({"id": say["id"], "reason": "line_gone"})], "{how}: {came:?}");
    }
}

#[tokio::test]
async fn a_sentence_that_is_on_its_way_does_not_come_to_another_person() {
    let world = World::simple().await;
    world.files.has(&checks::pack("p_sara", 7_000));
    world.sentences(|_| Some(KEEP.into()));
    let mut app = world.call(&james()).await;
    app.say("line.final", json!({"line": price(1, 5_600, "held", 1)})).await;
    app.stay(A_MOMENT * 2).await;
    world.model.takes_ms.store(600, Ordering::SeqCst);
    app.say("line.settled", json!({"line": price(1, 5_600, "clear", 2)})).await;
    let end = Instant::now() + AT_LAST;
    while world.model.wrote_for().is_empty() && Instant::now() < end {
        app.stay(Duration::from_millis(10)).await;
    }
    app.say("ticket", json!({"token": hearing::signed(&with_file(2, "p_sara", number(2, ticket("31", "12", "c-1"))))})).await;
    app.say("call.state", state(Some("p_sara"))).await;
    let came = results(&app.stay(Duration::from_millis(2_500)).await);
    assert_eq!(of(&came, "say"), Vec::<&Value>::new(), "{came:?}");
}

#[tokio::test]
async fn a_new_connection_is_told_the_sentence_again() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    let (app, card, say) = with_a_sentence(&world).await;
    drop(app);
    // A call opens one connection in a second.
    sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&number(2, james())).await.expect("a place");
    assert_eq!(app.next().await["type"], "ready");
    app.say("call.state", state(Some("p_james"))).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!(came.iter().map(|(of, data)| (of.as_str(), &data["item"]["id"])).collect::<Vec<_>>(), [("card", &card["id"]), ("say", &say["item"]["id"])]);
    assert_eq!(world.model.wrote_for().len(), 1, "it is the same one");
}

#[tokio::test]
async fn at_the_level_every_line_each_line_of_theirs_has_one_short_reply() {
    let world = World::simple().await;
    world.sentences(|about| Some(if about["about"] == "short_reply" { FINE } else { KEEP }.into()));
    let mut app = world.call(&james()).await;
    let mut every_line = state(Some("p_james"));
    every_line["level"] = json!("every_line");
    app.say("call.state", every_line).await;
    for kind in ["line.final", "line.settled"] {
        app.say(kind, json!({"line": plain(1, "How are you today?")})).await;
    }
    let came = until(&mut app, "say", 1).await;
    let [(_, reply)] = &came[..] else { panic!("one line, one reply: {came:?}") };
    assert_eq!((&reply["item"]["purpose"], reply["item"].get("card_id"), &reply["item"]["why"]["line_id"]), (&json!("reply"), None, &json!("them-1")));
    let mut ours = plain(1, "Very well, and the family?");
    (ours["id"], ours["side"]) = (json!("me-1"), json!("me"));
    app.say("line.settled", json!({"line": ours})).await;
    assert!(results(&app.stay(A_MOMENT * 2).await).is_empty(), "our own line needs no reply");
    // A line with a card has the sentence of the card and no other one, and while the card is open there is no small talk.
    say_price(&mut app, 2, 5_600).await;
    let came = until(&mut app, "say", 1).await;
    app.say("line.settled", json!({"line": plain(3, "What do you think?")})).await;
    let more = results(&app.stay(A_MOMENT * 3).await);
    assert_eq!((of(&came, "say").len(), of(&more, "say").len(), of(&came, "say")[0]["item"].get("card_id").is_some()), (1, 0, true), "{came:?}, {more:?}");
    let about: Vec<Value> = world.model.wrote_for().iter().map(|call| call["about"].clone()).collect();
    assert_eq!(about, ["short_reply", "changed_since_agreed"]);
}

/// Their line with a "not" in it, and how sure somebody is of that word.
fn with_a_not(n: u32, state: &str, rev: u32) -> Value {
    let mut line = plain(n, "We do not agree to that.");
    (line["state"], line["rev"]) = (json!(state), json!(rev));
    line["facts"] = json!([{"id": format!("them-{n}/f1"), "kind": "not", "value": "not", "state": state, "in_shown": [6, 9]}]);
    line
}

async fn at_every_line(world: &World) -> App<DuplexStream> {
    let mut app = world.call(&james()).await;
    let mut every_line = state(Some("p_james"));
    every_line["level"] = json!("every_line");
    app.say("call.state", every_line).await;
    app
}

/// The lines that the model was asked to answer.
fn answered(world: &World) -> Vec<Value> {
    world.model.wrote_for().iter().map(|call| call["line"].clone()).collect()
}

/// The app shows nothing that stands on a line before it has settled, and it asks nobody again (contract, rule 5). The model may
/// write meanwhile.
#[tokio::test]
async fn a_reply_waits_until_its_line_counts() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = at_every_line(&world).await;
    let line = |text: &str, rev: u32| {
        let mut line = plain(1, text);
        line["rev"] = json!(rev);
        json!({"line": line})
    };
    app.say("line.final", line("How are you today?", 1)).await;
    let (end, mut early) = (Instant::now() + AT_LAST, Vec::new());
    while answered(&world).is_empty() && Instant::now() < end {
        early.extend(results(&app.stay(Duration::from_millis(10)).await));
    }
    early.extend(results(&app.stay(A_MOMENT * 3).await));
    assert_eq!((early.len(), answered(&world).len()), (0, 1), "it is written, and nobody sees it yet: {early:?}");
    app.say("line.settled", line("How are you today?", 2)).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!((of(&came, "say").len(), answered(&world).len()), (1, 1), "it comes, and it was paid once: {came:?}");

    // The second ear heard other words: what was written for the first ones is never seen.
    app.say("line.final", json!({"line": plain(2, "Can you come on Monday?")})).await;
    assert!(results(&app.stay(A_MOMENT * 3).await).is_empty());
    let mut other = plain(2, "Can you come on Sunday?");
    other["rev"] = json!(9);
    app.say("line.settled", json!({"line": other})).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!(of(&came, "say").len(), 1, "{came:?}");
    assert_eq!(of(&came, "say")[0]["made_from"][0]["text"], "Can you come on Sunday?");
    assert_eq!(answered(&world), ["How are you today?", "Can you come on Monday?", "Can you come on Sunday?"]);
}

#[tokio::test]
async fn a_line_whose_not_is_open_has_no_reply_until_somebody_knows() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = at_every_line(&world).await;
    app.say("line.settled", json!({"line": with_a_not(1, "checking", 2)})).await;
    let early = results(&app.stay(A_MOMENT * 3).await);
    assert!(early.is_empty(), "{early:?}");
    app.say("fact.clear", json!({"line": with_a_not(1, "clear", 3), "fact_id": "them-1/f1", "changed": false, "by": "listen_again"})).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!((of(&came, "say").len(), answered(&world).len()), (1, 1), "{came:?}");

    // Nobody could say it: no reply, until our user has. Then it is a line like any other.
    app.say("line.settled", json!({"line": with_a_not(2, "checking", 2)})).await;
    app.stay(A_MOMENT).await;
    app.say("fact.ask", json!({"line": with_a_not(2, "ask", 3), "fact_id": "them-2/f1"})).await;
    assert!(results(&app.stay(A_MOMENT * 3).await).is_empty());
    app.say("fact.clear", json!({"line": with_a_not(2, "clear", 4), "fact_id": "them-2/f1", "changed": false, "by": "tap"})).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!(of(&came, "say").len(), 1, "{came:?}");
    assert_eq!(of(&came, "say")[0]["item"]["why"]["line_id"], "them-2");
}

/// "Help me", pressed as soon as their line stands there. The press has its answer, and it is never lost.
#[tokio::test]
async fn help_waits_for_their_line_and_then_it_comes() {
    let world = World::simple().await;
    world.sentences(|about| Some(if about["not_again"] == json!([]) { FINE } else { "Thank you. How are you?\nشكرًا لك. كيف حالك؟" }.into()));
    let mut app = world.call(&james()).await;
    let says = |came: &[(String, Value)]| of(came, "say").iter().map(|say| (say["item"]["command_id"].clone(), say["item"]["why"]["line_id"].clone())).collect::<Vec<_>>();
    // The same words, and other ones.
    for (n, words) in [(1, "How are you today?"), (2, "How are you all today?")] {
        app.say("line.final", json!({"line": plain(n, "How are you today?")})).await;
        command(&mut app, "say.ask", &format!("k-{n}"), json!({"text": ""})).await;
        let early = results(&app.stay(A_MOMENT * 3).await);
        assert!(early.is_empty(), "{n}: {early:?}");
        let mut line = plain(n, words);
        line["rev"] = json!(3);
        app.say("line.settled", json!({"line": line})).await;
        let came = until(&mut app, "say", 1).await;
        assert_eq!(says(&came), [(json!(format!("k-{n}")), json!(format!("them-{n}")))], "{came:?}");
        assert_eq!(of(&came, "say")[0]["made_from"][0]["text"], words);
    }
    // Nobody finds out whether they said "not". Then it is about their line before.
    app.say("line.settled", json!({"line": with_a_not(3, "checking", 2)})).await;
    command(&mut app, "say.ask", "k-3", json!({"text": ""})).await;
    let early = results(&app.stay(A_MOMENT * 3).await);
    assert!(early.is_empty(), "{early:?}");
    app.say("fact.ask", json!({"line": with_a_not(3, "ask", 3), "fact_id": "them-3/f1"})).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!(says(&came), [(json!("k-3"), json!("them-2"))], "{came:?}");
    let last = world.model.wrote_for().pop().expect("a question");
    assert!(!last.to_string().contains("not agree"), "nothing of that line is in the question: {last}");
}

/// "We are happy with this" may go on with "but not now". So a reply is about their line before, and the half is not in the question.
#[tokio::test]
async fn half_a_sentence_has_no_reply() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = world.call(&james()).await;
    app.say("line.settled", json!({"line": plain(1, "How are you today?")})).await;
    let mut half = plain(2, "We are happy with this");
    half["cut"] = json!(true);
    for (kind, state) in [("line.final", "held"), ("line.settled", "not_checked")] {
        half["state"] = json!(state);
        app.say(kind, json!({"line": half})).await;
    }
    command(&mut app, "say.ask", "k-1", json!({"text": ""})).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!(of(&came, "say")[0]["item"]["why"]["line_id"], "them-1", "{came:?}");
    let last = world.model.wrote_for().pop().expect("a question");
    assert!(!last.to_string().contains("happy with this"), "nothing of the half is in the question: {last}");
}

/// Our own loudspeaker is never an answer (contract, section 4.1).
#[tokio::test]
async fn an_echo_has_no_reply() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = at_every_line(&world).await;
    let mut echo = plain(1, "How are you today?");
    echo["echo"] = json!(true);
    for kind in ["line.final", "line.settled"] {
        app.say(kind, json!({"line": echo})).await;
    }
    command(&mut app, "say.ask", "k-1", json!({"text": ""})).await;
    assert!(results(&app.stay(A_MOMENT * 3).await).is_empty());
    assert!(answered(&world).is_empty());
}

/// Written before their line had settled, and with that came a card. Then the card has its sentence, and there is no small talk.
#[tokio::test]
async fn a_card_that_comes_with_the_settled_line_wins_over_the_reply() {
    let world = World::simple().await;
    world.sentences(|about| Some(if about["about"] == "short_reply" { FINE } else { KEEP }.into()));
    let mut app = at_every_line(&world).await;
    let mut plain_first = price(1, 5_600, "clear", 1);
    plain_first["facts"] = json!([]);
    app.say("line.final", json!({"line": plain_first})).await;
    assert!(results(&app.stay(A_MOMENT * 3).await).is_empty());
    app.say("line.settled", json!({"line": price(1, 5_600, "clear", 2)})).await;
    let came = until(&mut app, "say", 1).await;
    let says = of(&came, "say");
    assert_eq!((says.len(), says.iter().all(|say| say["item"].get("card_id").is_some())), (1, true), "{came:?}");
}

/// Our user switched the checks off, and the line breaks. Nothing comes back with the new connection, and everything with the checks.
#[tokio::test]
async fn nothing_is_said_again_while_the_checks_are_off() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    let (mut app, ..) = with_a_sentence(&world).await;
    let mut off = state(Some("p_james"));
    off["checks"] = json!("off");
    app.at_ms = 5_000;
    app.say("call.state", off.clone()).await;
    app.stay(A_MOMENT).await;
    drop(app);
    sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&number(2, james())).await.expect("a place");
    app.at_ms = 6_000;
    app.say("call.state", off).await;
    let came = results(&app.stay(A_MOMENT * 2).await);
    assert!(of(&came, "card").is_empty() && of(&came, "say").is_empty(), "{came:?}");
    app.at_ms = 7_000;
    app.say("call.state", state(Some("p_james"))).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!((of(&came, "card").len(), of(&came, "say").len()), (1, 1), "{came:?}");
}

/// The numbers of the taps count within a record: the next one may begin with the same.
#[tokio::test]
async fn a_tap_in_the_next_record_is_heard() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = world.call(&james()).await;
    for call in [app.call.clone(), hearing::record("c-9")] {
        app.call = call;
        app.at_ms = 0;
        app.say("call.state", state(Some("p_james"))).await;
        app.stay(A_MOMENT).await;
        app.at_ms = 3_000;
        app.say("line.settled", json!({"line": plain(1, "How are you today?")})).await;
        command(&mut app, "say.ask", "k-1", json!({"text": ""})).await;
        let came = until(&mut app, "say", 1).await;
        assert_eq!(of(&came, "say").len(), 1, "{came:?}");
    }
}

#[tokio::test]
async fn a_ticket_without_the_right_has_cards_and_no_sentences() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    let mut claims = james();
    claims.rights = Some(vec!["ear2".into(), "checks".into()]);
    let mut app = world.relay.open(&claims).await.expect("a place");
    app.say("call.state", state(Some("p_james"))).await;
    app.stay(A_MOMENT * 2).await;
    say_price(&mut app, 1, 5_600).await;
    let came = until(&mut app, "card", 1).await;
    assert_eq!((of(&came, "card").len(), of(&came, "say").len(), world.model.wrote_for().len()), (1, 0, 0), "{came:?}");
    command(&mut app, "say.ask", "k-1", json!({"text": ""})).await;
    assert!(results(&app.stay(A_MOMENT * 2).await).is_empty());
}

/// The small week of a day off: the day our user takes has a sentence of its own, with the number of the tap.
#[tokio::test]
async fn another_day_on_the_card_has_its_own_sentence() {
    // Check 4 is switched off for people; its sentence stays tested behind the switch.
    let world = World::with_days_off(|_| total_of("none")).await;
    world.files.has(&checks::pack("p_james", 5_000));
    // It says the day that stands in the facts, and nothing else.
    world.sentences(|_| None);
    let mut app = world.call(&james()).await;
    let text = "Can it be live on Friday the 15th of January?";
    let mut line = plain(1, text);
    let from = text.find("Friday").unwrap();
    line["facts"] = json!([{"id": "them-1/f1", "kind": "date", "value": {"day": 15, "month": 1}, "state": "clear", "in_shown": [from, text.len() - 1]}]);
    app.say("line.settled", json!({"line": line})).await;
    let came = until(&mut app, "say", 1).await;
    let ([card], [say]) = (&of(&came, "card")[..], &of(&came, "say")[..]) else { panic!("{came:?}") };
    let text = say["item"]["text"].as_str().unwrap();
    assert!(text.contains("14 January"), "{text}");
    command(&mut app, "card.day", "k-1", json!({"card_id": card["item"]["id"], "date": "2027-01-12"})).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!(came.iter().map(|(of, _)| of.as_str()).collect::<Vec<_>>(), ["say_gone", "card", "say"], "{came:?}");
    let (card, say) = (&came[1].1["item"], &came[2].1["item"]);
    assert_eq!((&card["vars"]["better"], &say["command_id"], &say["card_id"]), (&json!("2027-01-12"), &json!("k-1"), &card["id"]));
    assert!(say["text"].as_str().unwrap().contains("12 January"), "{say}");
}

/// "Inshallah" is a kind yes without a day: our user has the question for one at hand, in the language of the other side. That a day
/// in the same line keeps it quiet is a row of the table (`checks_days.rs`).
#[tokio::test]
async fn a_yes_without_a_day_has_the_question_for_one() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    let ways = [("en", "Inshallah.", "Which day is good for you?"), ("ar", "إن شاء الله.", "أي يوم يناسبك؟"), ("ur", "ان شاء اللہ۔", "آپ کے لیے کون سا دن ٹھیک ہے؟")];
    for (lang, yes, question) in ways {
        let mut app = world.call(&with_file(1, "p_james", ticket("31", "12", &format!("c-{lang}")))).await;
        let mut state = state(Some("p_james"));
        state["sides"] = json!({"me": {"lang": "en", "tz": "Europe/London", "country": "GB"}, "them": {"lang": lang, "tz": "Asia/Riyadh", "country": "SA"}});
        app.say("call.state", state).await;
        let mut line = plain(1, yes);
        line["lang"] = json!(lang);
        app.say("line.settled", json!({"line": line})).await;
        let came = until(&mut app, "say", 1).await;
        let ([card], [say]) = (&of(&came, "card")[..], &of(&came, "say")[..]) else { panic!("{lang}: {came:?}") };
        assert_eq!((&card["item"]["check"], &card["item"]["vars"]["clock"]), (&json!(8), &Value::Null), "{lang}: {card}");
        assert_eq!((&say["item"]["text"], &say["item"]["card_id"]), (&json!(question), &card["item"]["id"]), "{lang}");
    }
    assert!(world.model.wrote_for().is_empty(), "nobody has to write it");
}

/// Everybody has that question, also who knows the word and has no card about it, once for each topic. While another card is open it
/// waits, for 20 s of the call.
#[tokio::test]
async fn everybody_has_the_question_for_a_day_and_an_open_card_goes_first() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    let question = json!("Which day is good for you?");
    for (n, yes) in ["Inshallah.", "We will see.", "God willing next week."].into_iter().enumerate() {
        let mut app = world.call(&with_file(1, "p_james", ticket("31", "12", &format!("c-{n}")))).await;
        let mut line = plain(1, yes);
        if let Some(at) = yes.find("next week") {
            line["facts"] = json!([{"id": "them-1/f1", "kind": "day", "value": "next week", "state": "clear", "in_shown": [at, at + 9]}]);
        }
        app.say("line.settled", json!({"line": line})).await;
        let came = until(&mut app, "say", 1).await;
        let [(_, say)] = &came[..] else { panic!("{yes} {came:?}") };
        assert_eq!((&say["item"]["text"], say["item"].get("card_id"), &say["item"]["why"]["line_id"]), (&question, None, &json!("them-1")), "{yes}");
        // The words are put right, and now they have a day.
        let mut other = plain(1, "We will do it on Tuesday.");
        other["rev"] = json!(9);
        app.say("line.settled", json!({"line": other})).await;
        let came = until(&mut app, "say_gone", 1).await;
        assert_eq!((of(&came, "say_gone").len(), of(&came, "say").len()), (1, 0), "{yes}: {came:?}");
    }
    assert!(world.model.wrote_for().is_empty(), "nobody has to write it");

    for (n, closed_at, count) in [(4, 15_000, 1), (5, 40_000, 0)] {
        let mut app = world.call(&with_file(1, "p_james", ticket("31", "12", &format!("c-{n}")))).await;
        say_price(&mut app, 1, 5_600).await;
        let came = until(&mut app, "say", 1).await;
        app.at_ms = 7_000;
        app.say("line.settled", json!({"line": plain(3, "We will see.")})).await;
        assert!(of(&results(&app.stay(A_MOMENT * 2).await), "say").is_empty(), "the price goes first");
        app.at_ms = closed_at;
        command(&mut app, "card.close", "k-1", json!({"card_id": of(&came, "card")[0]["item"]["id"]})).await;
        let more = results(&app.stay(A_MOMENT * 3).await);
        assert_eq!(of(&more, "say").iter().map(|say| &say["item"]["text"]).collect::<Vec<_>>(), vec![&question; count], "{closed_at}: {more:?}");
    }
}

/// At the level "Every line" the question for a day is the reply.
#[tokio::test]
async fn a_yes_without_a_day_has_no_small_talk_beside_its_question() {
    let world = World::simple().await;
    world.sentences(|_| Some(FINE.into()));
    let mut app = at_every_line(&world).await;
    for kind in ["line.final", "line.settled"] {
        app.say(kind, json!({"line": plain(1, "We will see.")})).await;
    }
    let came = until(&mut app, "say", 1).await;
    assert_eq!(of(&came, "say").iter().map(|say| &say["item"]["text"]).collect::<Vec<_>>(), ["Which day is good for you?"], "{came:?}");
}

#[tokio::test]
async fn a_model_that_says_what_it_may_not_is_not_heard() {
    let world = World::with(|_| total_of("t-website")).await;
    world.files.has(&checks::pack("p_james", 5_000));
    // 4,567 is our user's own limit, 5,600 what they want, and 9,999 nothing at all.
    for (n, words) in ["We cannot go below 4,567 riyals.", "Yes, 5,600 riyals is fine.", "The website is 9,999 riyals."].into_iter().enumerate() {
        world.sentences(move |_| Some(format!("{words}\n{words}")));
        let mut app = world.call(&with_file(1, "p_james", ticket("31", "12", &format!("c-{n}")))).await;
        say_price(&mut app, 1, 5_600).await;
        let came = until(&mut app, "say", 1).await;
        let [say] = &of(&came, "say")[..] else { panic!("{came:?}") };
        let text = say.to_string();
        assert!(!["4,567", "9,999", "is fine"].iter().any(|word| text.contains(word)), "{text}");
        assert_eq!(world.model.wrote_for().len(), n + 1);
    }
}

// ---- "What did I miss?"

/// Two lines of the last minute, and the recording is at 6 s.
async fn say_two_lines(app: &mut App<DuplexStream>) {
    app.at_ms = 6_000;
    app.say("line.settled", json!({"line": plain(1, "The office moved to the second floor.")})).await;
    app.say("line.settled", json!({"line": price(2, 5_000, "clear", 1)})).await;
}

async fn missed(app: &mut App<DuplexStream>, id: &str) {
    command(app, "say.missed", id, json!({})).await;
}

/// Which lines the points of these results open.
fn opens(results: &[(String, Value)]) -> Vec<Vec<&str>> {
    of(results, "say").into_iter().map(|say| say["item"]["points"].as_array().expect("points").iter().map(|point| point["line_id"].as_str().expect("a line")).collect()).collect()
}

#[tokio::test]
async fn what_did_i_miss_brings_points_for_each_press_and_a_new_connection_has_the_last_ones() {
    let world = World::simple().await;
    let mut app = world.call(&james()).await;
    say_two_lines(&mut app).await;
    // Switched off, so the code chooses: the newest lines with a number.
    for _ in 0..2 {
        missed(&mut app, "k-1").await;
    }
    let came = until(&mut app, "say", 1).await;
    assert_eq!(opens(&came), [["them-2"]], "a command counts once: {came:?}");
    let first = of(&came, "say")[0]["item"].clone();
    assert_eq!((&first["purpose"], &first["command_id"], &first["lang"]), (&json!("missed"), &json!("k-1"), &json!("ar")));
    // And with the model, which chooses the first thing that was said.
    world.missed();
    app.at_ms = 7_000;
    missed(&mut app, "k-2").await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!((opens(&came), &of(&came, "say")[0]["item"]["command_id"]), (vec![vec!["them-1"]], &json!("k-2")));
    drop(app);
    // A call opens one connection in a second.
    sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&number(2, james())).await.expect("a place");
    assert_eq!(app.next().await["type"], "ready");
    app.say("call.state", state(Some("p_james"))).await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!(opens(&came), [["them-1"]], "{came:?}");
}

#[tokio::test]
async fn what_was_missed_is_never_of_the_record_before_or_for_another_person() {
    let world = World::simple().await;
    world.files.has(&checks::pack("p_sara", 5_000));
    world.missed();
    let mut app = world.call(&james()).await;
    say_two_lines(&mut app).await;
    // The answer is on its way when our user picks another person.
    world.model.takes_ms.store(500, Ordering::SeqCst);
    missed(&mut app, "k-1").await;
    app.say("ticket", json!({"token": hearing::signed(&with_file(2, "p_sara", number(2, ticket("31", "12", "c-1"))))})).await;
    app.say("call.state", state(Some("p_sara"))).await;
    let came = results(&app.stay(Duration::from_millis(2_000)).await);
    assert!(of(&came, "say").is_empty(), "{came:?}");
    // Another record in the same connection, whose clock begins again. The press before it brings nothing either.
    missed(&mut app, "k-2").await;
    app.call = hearing::record("c-9");
    app.at_ms = 3_000;
    app.say("call.state", state(Some("p_sara"))).await;
    missed(&mut app, "k-3").await;
    let came = results(&app.stay(Duration::from_millis(2_000)).await);
    assert!(of(&came, "say").is_empty(), "nothing was said in this record: {came:?}");
    // Also when the new record has come as far as the old lines stood in theirs.
    app.at_ms = 7_000;
    missed(&mut app, "k-quiet").await;
    let came = results(&app.stay(Duration::from_millis(2_000)).await);
    assert!(of(&came, "say").is_empty(), "these are lines of the record before: {came:?}");
    say_two_lines(&mut app).await;
    missed(&mut app, "k-4").await;
    let came = until(&mut app, "say", 1).await;
    assert_eq!((opens(&came), &of(&came, "say")[0]["item"]["command_id"]), (vec![vec!["them-1"]], &json!("k-4")));
}

#[tokio::test]
async fn what_did_i_miss_needs_the_right_to_sentences_and_no_checks() {
    let world = World::simple().await;
    for (n, right, times) in [(1, "sentences", 1), (2, "checks", 0)] {
        let mut claims = with_file(1, "p_james", ticket("31", "12", &format!("c-{n}")));
        claims.rights = Some(vec!["ear2".into(), right.into()]);
        let mut app = world.relay.open(&claims).await.expect("a place");
        app.say("call.state", state(Some("p_james"))).await;
        say_two_lines(&mut app).await;
        missed(&mut app, "k-1").await;
        let came = if times == 0 { results(&app.stay(A_MOMENT * 3).await) } else { until(&mut app, "say", times).await };
        assert_eq!((of(&came, "say").len(), of(&came, "card").len()), (times, 0), "{right}: {came:?}");
    }
}

/// The points of the last press are no sentence about a card, so nothing that is known of a card takes them from the next connection.
#[tokio::test]
async fn a_new_connection_has_the_last_points_beside_a_sentence_too() {
    let world = World::simple().await;
    world.sentences(|_| Some(KEEP.into()));
    let points_of = |came: &[(String, Value)]| -> Vec<Value> {
        of(came, "say").into_iter().map(|say| &say["item"]).filter(|item| item["purpose"] == "missed").map(|item| json!([item["command_id"], item["points"]])).collect()
    };
    let (mut app, _, _) = with_a_sentence(&world).await;
    app.at_ms = 6_000;
    app.say("line.settled", json!({"line": plain(2, "The office moved to the second floor.")})).await;
    missed(&mut app, "k-1").await;
    let first = points_of(&until(&mut app, "say", 1).await);
    assert_eq!(first.iter().map(|points| &points[0]).collect::<Vec<_>>(), ["k-1"]);
    drop(app);
    // A call opens one connection in a second.
    sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&number(2, james())).await.expect("a place");
    app.say("call.state", state(Some("p_james"))).await;
    let came = until(&mut app, "say", 2).await;
    assert_eq!((of(&came, "say").len(), points_of(&came)), (2, first), "the sentence of the card and the points: {came:?}");
}
