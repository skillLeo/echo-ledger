//! 250 good sentences and 250 with a planted fault, on the whole way: the app's lines go to the relay, the server gives the file,
//! the first look says what a number is for, the checks make the card, and a model that only pretends writes the sentence. Here
//! counts what the app gets. The same sentences without a call have their test in `say_it.rs`. Everything is invented.

mod checks;
mod common;
mod hearing;
mod written;

use std::collections::BTreeMap;
use std::time::Duration;

use assist_relay::checks::say::{self, IN_TIME};
use checks::{World, with_file};
use futures_util::future::join_all;
use hearing::{App, ticket};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::Instant;
use written::{FAULTS, Row, good_rows};

/// So many calls run at the same moment, each in a world of its own.
const AT_ONCE: usize = 10;
/// However busy this machine is, by then it is there.
const AT_LAST: Duration = Duration::from_secs(30);
/// A sentence that this machine was too slow for says nothing about the way. It is asked for again, so often.
const TRIES: usize = 5;

/// One line of the call, and what the first look says of it.
struct Heard {
    side: &'static str,
    text: &'static str,
    /// The words of its fact, and the fact.
    fact: Option<(&'static str, Value)>,
    topic: &'static str,
    covers: &'static [&'static str],
}

/// What stands in the file, and what is said.
struct Scene {
    kind: &'static str,
    topics: Vec<Value>,
    heard: Vec<Heard>,
}

fn riyals(value: u32) -> Value {
    json!({"kind": "amount", "value": value, "unit": "SAR"})
}

fn topic(id: &str, kind: &str, word: &str, names: [&str; 3], more: Value) -> Value {
    let mut topic = json!({"id": id, "kind": kind, "names": {"en": names[0], "ar": names[1], "ur": names[2]}, "words": {"en": [word]}});
    topic.as_object_mut().unwrap().extend(more.as_object().unwrap().clone());
    topic
}

fn deal(value: &Value, day: &str, proof: &Value) -> Value {
    json!({"deal": {"value": value, "at": format!("{day}T15:12:00+03:00"), "proof": [proof]}})
}

fn website(more: Value) -> Value {
    topic("t-website", "price", "website", ["Website", "الموقع", "ویب سائٹ"], more)
}

/// Two values of the same person. Right behind each other the second one would only correct a slip of the tongue.
fn later(before: Heard, now: Heard) -> Vec<Heard> {
    let talk = ["How are you today?", "I hope you are well."].map(|text| Heard { side: "me", text, fact: None, topic: "none", covers: &[] });
    [before].into_iter().chain(talk).chain([now]).collect()
}

/// The contexts of `good.txt` that a call of a few lines can bring.
fn scene(context: &str) -> Option<Scene> {
    let in_a_call = json!({"kind": "call", "recording_id": "r_1", "start_ms": 1, "end_ms": 2, "said_by": "them", "quote": "q", "quote_lang": "en",
        "at": "2026-12-01T15:12:00+03:00", "playable": true});
    let on_paper = json!({"kind": "document", "file_id": "f_1", "name": "a.pdf", "page": 1, "quote": "q", "quote_lang": "en", "at": "2026-11-20T10:00:00+03:00"});
    let price = |side, text, words, value: u32, covers| Heard { side, text, fact: Some((words, json!({"kind": "amount", "value": value, "unit": "riyal"}))), topic: "t-website", covers };
    let of = |side, text, words, fact, topic| Heard { side, text, fact: Some((words, fact)), topic, covers: &[] };
    let agreed = || website(deal(&riyals(5_000), "2026-12-01", &in_a_call));
    let app = topic("t-app", "price", "app", ["Mobile app", "التطبيق", "موبائل ایپ"], json!({"apart": {"how": "own_price", "proof": [on_paper]}}));
    let percent = |value: u32| json!({"kind": "percent", "value": value});
    let (kind, topics, heard) = match context {
        "price" => ("client", vec![agreed()], vec![price("them", "The website is 4000 riyals.", "4000 riyals", 4_000, &[])]),
        "price_app" => ("client", vec![agreed(), app], vec![price("them", "The website and the app are 4000 riyals.", "4000 riyals", 4_000, &["t-app"])]),
        "hosting" => {
            let value = json!({"kind": "amount", "value": 500, "unit": "SAR", "per": "month"});
            let hosting = topic("t-host", "price", "hosting", ["Hosting", "الاستضافة", "ہوسٹنگ"], deal(&value, "2026-11-20", &on_paper));
            let now = json!({"kind": "amount", "value": 600, "unit": "riyal", "per": "month"});
            ("supplier", vec![hosting], vec![of("them", "The hosting is 600 riyals a month.", "600 riyals a month", now, "t-host")])
        }
        "in_call_price" => {
            let before = price("them", "The website is 5000 riyals.", "5000 riyals", 5_000, &[]);
            let now = price("them", "The website is 4500 riyals.", "4500 riyals", 4_500, &[]);
            ("client", vec![website(json!({}))], later(before, now))
        }
        "in_call" => {
            let advance = topic("t-advance", "payment", "advance payment", ["Advance payment", "الدفعة المقدمة", "ایڈوانس"], json!({}));
            let before = of("them", "The advance payment is 50 percent.", "50 percent", percent(50), "t-advance");
            let now = of("them", "The advance payment is 30 percent.", "30 percent", percent(30), "t-advance");
            ("client", vec![advance], later(before, now))
        }
        "weekend" => {
            let day = json!({"kind": "date", "value": {"day": 15, "month": 1}});
            ("client", vec![], vec![of("them", "Can it be live on Friday the 15th of January?", "Friday the 15th of January", day, "none")])
        }
        "eid" => {
            let day = json!({"kind": "date", "value": {"day": 10, "month": 3}});
            ("client", vec![], vec![of("them", "Can it be live on Wednesday the 10th of March?", "Wednesday the 10th of March", day, "none")])
        }
        // No card: our user asks for help.
        "nothing" => ("client", vec![], vec![Heard { side: "them", text: "What about this?", fact: None, topic: "none", covers: &[] }]),
        _ => return None,
    };
    Some(Scene { kind, topics, heard })
}

const CONTEXTS: [&str; 8] = ["price", "price_app", "hosting", "in_call_price", "in_call", "weekend", "eid", "nothing"];

/// The first look: what the scenes say of this line.
fn knows(asked: &Value) -> Value {
    let text = asked["line"]["text"].as_str().expect("a text");
    let heard = CONTEXTS.into_iter().filter_map(scene).flat_map(|scene| scene.heard).find(|heard| heard.text == text).expect("a line of a scene");
    let fact = |_: &(&str, Value)| json!({"f": "f1", "topic": heard.topic, "is": "total", "use": "now", "stance": "fixed", "better": "unknown", "covers": heard.covers});
    let facts: Vec<Value> = heard.fact.iter().map(fact).collect();
    json!({"act": if text.ends_with('?') { "question" } else { "offer" }, "use": "now", "facts": facts, "includes": [], "open": [], "yes_to": [], "new_topics": [], "asks_me": false, "answer_from": "none"})
}

fn line(n: usize, heard: &Heard) -> Value {
    let id = format!("{}-{n}", heard.side);
    let facts = heard.fact.iter().map(|(words, fact)| {
        let from = heard.text.find(words).expect("they stand there");
        let mut fact = fact.clone();
        fact.as_object_mut().unwrap().extend(json!({"id": format!("{id}/f1"), "state": "clear", "in_shown": [from, from + words.len()]}).as_object().unwrap().clone());
        fact
    });
    json!({"id": id, "side": heard.side, "n": n, "rev": 2, "state": "clear", "start_ms": n * 2_000, "end_ms": n * 2_000 + 1_000, "lang": "en", "ears": 2,
           "heard": {"text": heard.text}, "shown": {"text": heard.text, "from": "ear1"}, "facts": facts.collect::<Vec<_>>()})
}

/// Our user's own limit. In every second call it is about the website, and then a price below it brings the private card.
fn file(n: usize, user: usize, scene: &Scene) -> Value {
    let about = if n.is_multiple_of(2) { "t-website" } else { "t-elsewhere" };
    let elsewhere = topic("t-elsewhere", "price", "elsewhere", ["Paint", "الدهان", "پینٹ"], json!({}));
    let topics: Vec<Value> = scene.topics.iter().cloned().chain([elsewhere]).collect();
    let is_there = topics.iter().any(|topic| topic["id"] == about);
    json!({"pack": "1.0", "version": 1, "workspace_id": 12, "user_id": user, "file_id": format!("p_{user}"), "kind": scene.kind,
           "money": {"bare": "SAR", "riyal": "SAR", "dollar": "USD"}, "topics": topics, "names": [],
           "private": {"rules": [{"id": "r-1", "topic": if is_there { about } else { "t-elsewhere" }, "kind": "price", "op": "at_least", "value": riyals(4_567), "text": "not below 4,567"}]}})
}

async fn until(app: &mut App<DuplexStream>, came: &mut Vec<Value>, is_there: impl Fn(&App<DuplexStream>, &[Value]) -> bool) {
    let end = Instant::now() + AT_LAST;
    while !is_there(app, came) && Instant::now() < end {
        came.extend(app.stay(Duration::from_millis(5)).await);
    }
}

fn says(came: &[Value]) -> Vec<&Value> {
    came.iter().filter(|message| message["of"] == "say").map(|message| &message["data"]["item"]).collect()
}

/// One call, in which the model writes exactly this. The sentence the app got first, everything that came, and whether it came in
/// time.
async fn call(world: &World, n: usize, user: usize, row: &Row) -> (Option<Value>, Vec<Value>, bool) {
    let scene = scene(&row.context).expect("a scene");
    let pack = file(n, user, &scene);
    let file_id = pack["file_id"].as_str().unwrap().to_owned();
    world.files.has(&pack);
    let written = row.as_written();
    world.model.writes(move |_| Some(written.clone()));
    let asked = world.model.wrote_for().len();
    // The answers of the model that came whole.
    let answers = || world.bills.0.lock().unwrap().iter().filter(|bill| bill.kind == "sentence" && bill.how == "measured").count();
    let before = answers();
    let mut app = world.relay.open(&with_file(1, &file_id, ticket(&user.to_string(), "12", &format!("c-{user}")))).await.expect("a place");
    assert_eq!(app.next().await["type"], "ready");
    let me = row.meaning.as_ref().map_or(&row.speak, |(lang, _)| lang);
    let state = json!({"contract": "1.8.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T11:00:00+03:00", "level": "needed", "file_id": file_id,
        "sides": {"me": {"lang": me, "tz": "Asia/Riyadh", "country": "SA"}, "them": {"lang": row.speak, "name": "James", "tz": "Europe/London", "country": "GB"}}});
    app.say("call.state", state).await;
    let mut came = Vec::new();
    until(&mut app, &mut came, |app, _| app.file.last().is_some_and(|said| said.starts_with("ready"))).await;
    for (at, heard) in scene.heard.iter().enumerate() {
        app.say("line.settled", json!({"line": line(at + 1, heard)})).await;
    }
    let began = Instant::now();
    if scene.heard.iter().all(|heard| heard.fact.is_none()) {
        app.job("command", json!({"command": "say.ask", "command_id": "k-1", "call": app.call, "data": {"text": ""}})).await;
    }
    // A sentence that is refused brings nothing when no card has a ready one: then the time is over, and the answer was there.
    let is_refused = || answers() > before && began.elapsed() > IN_TIME;
    until(&mut app, &mut came, |_, came| !says(came).is_empty() || is_refused()).await;
    let in_time = began.elapsed() < IN_TIME || (says(&came).is_empty() && is_refused());
    // Nothing follows the first one.
    came.extend(app.stay(Duration::from_millis(50)).await);
    // A computer that is too busy for the first look has no card in time, and so nobody to ask: that one is tried again.
    let is_asked = world.model.wrote_for().len() > asked;
    assert!(is_asked || !in_time, "{}: nobody was asked for a sentence: {came:?}", row.context);
    (says(&came).first().map(|say| (*say).clone()), came, in_time)
}

/// All these rows, [`AT_ONCE`] at the same moment, and what `look` says of each.
async fn all<T>(rows: &[Row], look: impl Fn(usize, &Row, Option<Value>, &[Value]) -> T) -> Vec<T> {
    let look = &look;
    let part = |first: usize| async move {
        // With the cards of check 4 too, which people do not see today: their sentences are among the 250.
        let world = World::with_days_off(knows).await;
        world.switch(|rows| rows["asks"]["sentence"] = json!({"models": [say::MODEL], "timeout_ms": 1_500, "most_asks": 100, "most_cents": 15}));
        let mut said = Vec::new();
        for (n, row) in rows.iter().enumerate().skip(first).step_by(AT_ONCE) {
            for again in 0..TRIES {
                let (say, came, in_time) = call(&world, n, 1_000 + n * TRIES + again, row).await;
                if in_time || again + 1 == TRIES {
                    said.push(look(n, row, say, &came));
                    break;
                }
            }
        }
        said
    };
    join_all((0..AT_ONCE).map(part)).await.into_iter().flatten().collect()
}

/// The card of the rows has 8 March as the better day. In the calendar that is a day off before Eid, and the card that comes in a
/// call has the Monday after it.
fn on_a_free_day(mut row: Row) -> Row {
    if row.context == "eid" {
        let later = |text: &str| [("8 March", "15 March"), ("8 مارس", "15 مارس"), ("8 مارچ", "15 مارچ")].iter().fold(text.to_owned(), |text, (day, later)| text.replace(day, later));
        row.sentence = later(&row.sentence);
        row.meaning = row.meaning.map(|(lang, text)| (lang, later(&text)));
    }
    row
}

/// Those that a call can bring, and then the same with the meaning as the sentence.
fn good() -> Vec<Row> {
    let good: Vec<Row> = good_rows().into_iter().filter(|row| CONTEXTS.contains(&&*row.context)).map(on_a_free_day).collect();
    let turned: Vec<Row> = good.iter().filter_map(Row::turned).collect();
    good.into_iter().chain(turned).take(250).collect()
}

fn meaning(say: &Value) -> Option<(String, String)> {
    Some((say["meaning"]["lang"].as_str()?.to_owned(), say["meaning"]["text"].as_str()?.to_owned()))
}

#[tokio::test]
async fn of_250_good_sentences_the_app_gets_95_in_100() {
    let rows = good();
    assert_eq!(rows.len(), 250);
    let refused = all(&rows, |_, row, say, came| {
        let say = say.unwrap_or_default();
        (say["text"] != row.sentence).then(|| format!("{}: {} · came: {} · {came:?}", row.context, row.sentence, say["text"]))
    });
    let refused: Vec<String> = refused.await.into_iter().flatten().collect();
    println!("{} of 250 good ones did not come: {refused:#?}", refused.len());
    assert!(refused.len() * 100 <= 5 * 250, "{refused:#?}");
}

/// Half of the faults stand in the sentence and half in its meaning. The card's ready sentence comes in its place.
#[tokio::test]
async fn of_250_sentences_with_a_planted_fault_the_app_gets_none() {
    let short: Vec<Row> = good().into_iter().filter(|row| row.context != "nothing" && row.sentence.split_whitespace().count() <= 14).collect();
    let rows: Vec<Row> = (0..250).map(|n| short[n * 7 % short.len()].with_fault(FAULTS[n % FAULTS.len()], n / FAULTS.len() % 2 == 1)).collect();
    let seen = all(&rows, |n, row, say, came| {
        let fault = FAULTS[n % FAULTS.len()];
        let is_faulty = |say: &&Value| (say["text"].as_str(), meaning(say)) == (Some(&*row.sentence), row.meaning.clone());
        let shown = says(came).into_iter().any(|say| is_faulty(&say));
        (fault, say.is_some(), shown.then(|| format!("{fault} in {}: {} {:?}", row.context, row.sentence, row.meaning)))
    });
    let seen = seen.await;
    let shown: Vec<&String> = seen.iter().filter_map(|(_, _, shown)| shown.as_ref()).collect();
    let mut ready = BTreeMap::<&str, usize>::new();
    for (fault, _, _) in seen.iter().filter(|(_, came, _)| *came) {
        *ready.entry(fault).or_default() += 1;
    }
    println!("{} of 250 faulty ones came. A ready sentence in their place: {ready:?}", shown.len());
    assert!(shown.is_empty(), "{shown:#?}");
    assert_eq!(ready, BTreeMap::from(FAULTS.map(|fault| (fault, 25))), "whoever has a card has a sentence for it");
}
