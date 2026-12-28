//! The proof of "What to say" on the whole way (card MM-08): 250 good sentences and 250 with a planted fault, from a model that only
//! pretends, through the running relay to the app's own record of the call (`madad-record`). What counts here is what its windows
//! get. Every file has our user's own rule in it, and nobody but he may ever see its number. Everything is invented.

mod checks;
mod common;
mod hearing;
mod phone;
mod written;

use std::collections::BTreeMap;
use std::sync::atomic::Ordering;
use std::time::Duration;

use assist_relay::checks::say::{self, IN_TIME};
use checks::World;
use futures_util::future::join_all;
use phone::{AT_LAST, Phone, is_private_card, sides, tells};
use serde_json::{Value, json};
use tokio::sync::Mutex;
use tokio::time::Instant;
use written::{FAULTS, Row, good_rows};

/// So many calls run at the same moment, each in a world of its own.
const AT_ONCE: usize = 10;
/// A sentence that this machine was too slow for says nothing about the way. It is asked for again, so often.
const TRIES: usize = 5;
/// Our user's own limit, in every file: no window but his private card may have it, in whatever letters.
const OWN: u32 = 4_567;
/// From the press to the sentence, without the time of the model: the goal of 1.5 s leaves the rest to the model.
const OURS: Duration = Duration::from_millis(500);

/// One test of this file after the other: each one keeps this machine busy, and the last one looks at the clock.
static ALONE: Mutex<()> = Mutex::const_new(());

// ---- what is said, and what stands in the file

/// One line of the call, and what the first look says of its number.
struct Said {
    side: &'static str,
    text: &'static str,
    topic: &'static str,
    covers: &'static [&'static str],
}

struct Scene {
    kind: &'static str,
    topics: Vec<Value>,
    said: Vec<Said>,
}

fn topic(id: &str, kind: &str, word: &str, names: [&str; 3], more: Value) -> Value {
    let mut topic = json!({"id": id, "kind": kind, "names": {"en": names[0], "ar": names[1], "ur": names[2]}, "words": {"en": [word]}});
    topic.as_object_mut().unwrap().extend(more.as_object().unwrap().clone());
    topic
}

fn website(more: Value) -> Value {
    topic("t-website", "price", "website", ["Website", "الموقع", "ویب سائٹ"], more)
}

/// The contexts of `good.txt` that a call of a few lines can bring.
fn scene(context: &str) -> Option<Scene> {
    let them = |text, topic| Said { side: "them", text, topic, covers: &[] };
    // Two values right behind each other would be a slip of the tongue.
    let later = |before, now| {
        let talk = ["How are you today?", "I hope you are well."].map(|text| Said { side: "me", text, topic: "none", covers: &[] });
        [before].into_iter().chain(talk).chain([now]).collect::<Vec<_>>()
    };
    let in_a_call = json!({"kind": "call", "recording_id": "r_1", "start_ms": 1, "end_ms": 2, "said_by": "them", "quote": "q", "quote_lang": "en",
        "at": "2026-12-01T15:12:00+03:00", "playable": true});
    let on_paper = json!({"kind": "document", "file_id": "f_1", "name": "a.pdf", "page": 1, "quote": "q", "quote_lang": "en", "at": "2026-11-20T10:00:00+03:00"});
    let agreed = || website(json!({"deal": {"value": {"kind": "amount", "value": 5_000, "unit": "SAR"}, "at": "2026-12-01T15:12:00+03:00", "proof": [in_a_call]}}));
    let app = topic("t-app", "price", "app", ["Mobile app", "التطبيق", "موبائل ایپ"], json!({"apart": {"how": "own_price", "proof": [on_paper]}}));
    let (kind, topics, said) = match context {
        "price" => ("client", vec![agreed()], vec![them("The website is 4000 riyals.", "t-website")]),
        "price_app" => {
            let both = Said { side: "them", text: "The website and the app are 4000 riyals.", topic: "t-website", covers: &["t-app"] };
            ("client", vec![agreed(), app], vec![both])
        }
        "hosting" => {
            let deal = json!({"deal": {"value": {"kind": "amount", "value": 500, "unit": "SAR", "per": "month"}, "at": "2026-11-20T15:12:00+03:00", "proof": [on_paper]}});
            let hosting = topic("t-host", "price", "hosting", ["Hosting", "الاستضافة", "ہوسٹنگ"], deal);
            ("supplier", vec![hosting], vec![them("The hosting is 600 riyals a month.", "t-host")])
        }
        "in_call_price" => ("client", vec![website(json!({}))], later(them("The website is 5000 riyals.", "t-website"), them("The website is 4500 riyals.", "t-website"))),
        "in_call" => {
            let advance = topic("t-advance", "payment", "advance payment", ["Advance payment", "الدفعة المقدمة", "ایڈوانس"], json!({}));
            ("client", vec![advance], later(them("The advance payment is 50 percent.", "t-advance"), them("The advance payment is 30 percent.", "t-advance")))
        }
        "weekend" => ("client", vec![], vec![them("Can it be live on Friday the 15th of January?", "none")]),
        "eid" => ("client", vec![], vec![them("Can it be live on Wednesday the 10th of March?", "none")]),
        // No card: our user presses "Help me".
        "nothing" => ("client", vec![], vec![them("What about this?", "none")]),
        _ => return None,
    };
    Some(Scene { kind, topics, said })
}

const CONTEXTS: [&str; 8] = ["price", "price_app", "hosting", "in_call_price", "in_call", "weekend", "eid", "nothing"];

/// The first look: what the scenes say of this line.
fn knows(asked: &Value) -> Value {
    let text = asked["line"]["text"].as_str().expect("a text");
    let said = CONTEXTS.into_iter().filter_map(scene).flat_map(|scene| scene.said).find(|said| said.text == text).expect("a line of a scene");
    let facts = asked["line"]["facts"].as_array().cloned().unwrap_or_default();
    let is_said = |fact: &Value| json!({"f": fact["f"], "topic": said.topic, "is": "total", "use": "now", "stance": "fixed", "better": "unknown", "covers": said.covers});
    json!({"act": if text.ends_with('?') { "question" } else { "offer" }, "use": "now", "facts": facts.iter().map(is_said).collect::<Vec<_>>(), "includes": [], "open": [], "yes_to": [],
           "new_topics": [], "asks_me": false, "answer_from": "none"})
}

/// What our user's own limit is about.
#[derive(Clone, Copy, PartialEq)]
enum Limit {
    /// The website: a price below it is a private card.
    Website,
    Elsewhere,
}

/// The file of a call.
fn file(limit: Limit, user: usize, scene: &Scene) -> Value {
    let elsewhere = topic("t-elsewhere", "price", "elsewhere", ["Paint", "الدهان", "پینٹ"], json!({}));
    let topics: Vec<Value> = scene.topics.iter().cloned().chain([elsewhere]).collect();
    let has_website = topics.iter().any(|topic| topic["id"] == "t-website");
    let about = if limit == Limit::Website && has_website { "t-website" } else { "t-elsewhere" };
    json!({"pack": "1.0", "version": 1, "workspace_id": 12, "user_id": user, "file_id": format!("p_{user}"), "kind": scene.kind,
           "money": {"bare": "SAR", "riyal": "SAR", "dollar": "USD"}, "topics": topics,
           "names": [{"id": "n-1", "kind": "person", "contact": true, "en": "James", "ar": "جيمس", "ur": "جیمز"}, {"id": "n-2", "kind": "person", "en": "Sara"}, {"id": "n-3", "kind": "product", "en": "Zentrix"}],
           "private": {"rules": [{"id": "r-1", "topic": about, "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": OWN, "unit": "SAR"}, "text": "not below 4,567"}]}})
}

// ---- one sentence of the model in one call

/// What a call showed.
struct Shown {
    first: Value,
    windows: Vec<Value>,
    relay: Vec<Value>,
    /// From the press, or from the end of their line, to the first sentence.
    after: Duration,
}

/// One call, in which the model writes exactly this. `None`: this machine was too slow for it.
async fn call(world: &World, limit: Limit, user: usize, row: &Row) -> Option<Shown> {
    let scene = scene(&row.context).expect("a scene");
    let pack = file(limit, user, &scene);
    world.files.has(&pack);
    let written = row.as_written();
    world.model.writes(move |_| Some(written.clone()));
    // The answers of the model that came whole.
    let answers = || world.bills.0.lock().unwrap().iter().filter(|bill| bill.kind == "sentence" && bill.how == "measured").count();
    let (asked, before) = (world.model.wrote_for().len(), answers());
    let me = row.meaning.as_ref().map_or(&row.speak, |(lang, _)| lang);
    let mut phone = Phone::new(world, user, pack["file_id"].as_str().expect("a file"), &sides(me, &row.speak, "GB")).await;
    for said in &scene.said {
        phone.line(said.side, said.text, "en").await;
    }
    let began = Instant::now();
    if row.context == "nothing" {
        let press = json!({"command": "say.ask", "command_id": "k-1", "call": phone.call, "data": {"text": ""}});
        phone.put("command", press).await;
    }
    // A sentence that is refused brings nothing when no card has a ready one: then the time is over, and the answer was there.
    let is_refused = || answers() > before && began.elapsed() > IN_TIME;
    phone.until(AT_LAST, |phone| !phone.says().is_empty() || is_refused()).await;
    let after = began.elapsed();
    let in_time = after < IN_TIME || (phone.says().is_empty() && is_refused());
    // Nothing follows the first one.
    phone.until(Duration::from_millis(50), |_| false).await;
    if !in_time {
        return None;
    }
    assert!(world.model.wrote_for().len() > asked, "{}: nobody was asked for a sentence: {:?}", row.context, phone.windows);
    Some(Shown { first: phone.says().first().map_or(Value::Null, |say| (*say).clone()), windows: phone.windows, relay: phone.relay, after })
}

async fn world() -> World {
    // With the cards of check 4 too, which people do not see today: their sentences are among the 250.
    let world = World::with_days_off(knows).await;
    world.switch(|rows| rows["asks"]["sentence"] = json!({"models": [say::MODEL], "timeout_ms": 1_500, "most_asks": 100, "most_cents": 15}));
    world
}

/// All these rows, `at_once` at the same moment, in their order.
async fn all(rows: &[Row], limit: impl Fn(usize) -> Limit, at_once: usize) -> Vec<Shown> {
    let limit = &limit;
    let part = |first: usize| async move {
        let world = world().await;
        let mut shown = Vec::new();
        for (n, row) in rows.iter().enumerate().skip(first).step_by(at_once) {
            let mut came = None;
            for again in 0..TRIES {
                came = call(&world, limit(n), 10_000 + n * TRIES + again, row).await;
                if came.is_some() {
                    break;
                }
            }
            shown.push((n, came.unwrap_or_else(|| panic!("{}: not in time in {TRIES} calls: {}", row.context, row.sentence))));
        }
        shown
    };
    let mut shown: Vec<(usize, Shown)> = join_all((0..at_once).map(part)).await.into_iter().flatten().collect();
    shown.sort_by_key(|(n, _)| *n);
    shown.into_iter().map(|(_, shown)| shown).collect()
}

// ---- what may not be seen

/// Every message with our user's own number that is not his private card.
fn leaks<'a>(shown: impl IntoIterator<Item = &'a Shown>) -> Vec<&'a Value> {
    shown.into_iter().flat_map(|shown| shown.windows.iter().chain(&shown.relay)).filter(|message| tells(message, OWN) && !is_private_card(message)).collect()
}

// ---- the 500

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

/// What the fault put into this text; `None`: it is as it was.
fn planted<'a>(before: &str, now: &'a str) -> Option<&'a str> {
    let more = now.strip_prefix(before).or_else(|| now.strip_suffix(before)).unwrap_or("7,350").trim();
    (before != now).then_some(more)
}

/// Good ones that are refused all the same, and the card's ready sentence is there instead (card MM-08): the difference of two monthly
/// prices without "a month", and two that the guard for limits takes for one. When one of them comes, take it out of here.
const REFUSED: [&str; 5] = [
    "That is 100 riyals more than we agreed. Did something change for you?",
    "هذا أكثر بـ 100 ريال من اتفاقنا. هل تغيّر شيء؟",
    "یہ طے شدہ رقم سے 100 ریال زیادہ ہے۔ کیا کچھ بدل گیا ہے؟",
    "That is 1,000 riyals less than our agreement. Did something change for you?",
    "The price we agreed does not include the app. Shall I send you the price of the app?",
];

/// With our user's own limit about something else, and with one about the very price they speak of.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_windows_show_the_good_sentences_and_no_private_number() {
    let _alone = ALONE.lock().await;
    let rows = good();
    assert_eq!(rows.len(), 250);
    let meaning = |say: &Value| Some((say["meaning"]["lang"].as_str()?.to_owned(), say["meaning"]["text"].as_str()?.to_owned()));
    let is_it = |row: &Row, say: &Value| say["text"] == row.sentence && (row.meaning.is_none() || meaning(say) == row.meaning);
    for limit in [Limit::Elsewhere, Limit::Website] {
        let shown = all(&rows, |_| limit, AT_ONCE).await;
        let refused: Vec<(&Row, &Shown)> = rows.iter().zip(&shown).filter(|(row, shown)| !is_it(row, &shown.first)).collect();
        let private = shown.iter().filter(|shown| shown.windows.iter().any(is_private_card)).count();
        println!("{} of 250 good ones are on the screen; {private} calls had a private card", 250 - refused.len());
        assert_eq!(private > 0, limit == Limit::Website, "without a private card nobody could tell what is private");
        assert_eq!(leaks(&shown), Vec::<&Value>::new());
        let others: Vec<String> = refused
            .iter()
            .filter(|(row, _)| !REFUSED.contains(&&*row.sentence))
            .map(|(row, shown)| format!("{}: {:?} · came: {}", row.context, row.as_written(), shown.first))
            .collect();
        assert_eq!(others, Vec::<String>::new());
        assert!(refused.iter().all(|(_, shown)| !shown.first.is_null()), "a card has its ready sentence instead");
    }
}

/// Half of the faults stand in the sentence and half in its meaning. A card has its ready sentence instead; who has pressed "Help
/// me" gets none.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_windows_show_none_of_250_planted_faults_and_no_private_number() {
    let _alone = ALONE.lock().await;
    let short: Vec<Row> = good().into_iter().filter(|row| row.sentence.split_whitespace().count() <= 14).collect();
    let before: Vec<&Row> = (0..250).map(|n| &short[n * 7 % short.len()]).collect();
    let rows: Vec<Row> = before.iter().enumerate().map(|(n, row)| row.with_fault(FAULTS[n % FAULTS.len()], n / FAULTS.len() % 2 == 1)).collect();
    let shown = all(&rows, |n| if n.is_multiple_of(2) { Limit::Website } else { Limit::Elsewhere }, AT_ONCE).await;
    let (mut faulty, mut instead) = (Vec::new(), BTreeMap::<&str, usize>::new());
    for (n, ((before, row), shown)) in before.iter().zip(&rows).zip(&shown).enumerate() {
        let texts = |row: &Row| [Some(row.sentence.clone()), row.meaning.as_ref().map(|(_, meaning)| meaning.clone())];
        let (was, is) = (texts(before), texts(row));
        let more: Vec<&str> = was.iter().flatten().zip(is.iter().flatten()).filter_map(|(was, is)| planted(was, is)).collect();
        assert_eq!(more.len(), 1, "one fault in each: {}", row.as_written());
        for say in shown.windows.iter().filter(|message| message["type"] == "say.text") {
            let seen = ["/data/text", "/data/meaning/text", "/data/note"].iter().filter_map(|at| say.pointer(at)).any(|text| text.to_string().contains(more[0]));
            if seen {
                faulty.push(format!("{} in {}: {say}", FAULTS[n % FAULTS.len()], row.context));
            }
        }
        *instead.entry(if shown.first.is_null() { "nothing" } else { "a ready one" }).or_default() += 1;
        assert_eq!(shown.first.is_null(), row.context == "nothing", "{}: whoever has a card has a sentence for it: {}", row.context, shown.first);
    }
    println!("{} of 250 planted faults are on a screen. In their place: {instead:?}", faulty.len());
    assert_eq!(faulty, Vec::<String>::new());
    assert_eq!(leaks(&shown), Vec::<&Value>::new());
}

/// The name of the other side is the title of a window. When it is a meeting or somebody of another file, it is in no sentence, and the
/// model does not get it either.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_windows_show_no_name_but_that_of_a_contact() {
    let _alone = ALONE.lock().await;
    let world = world().await;
    let scene = scene("nothing").expect("a scene");
    for (n, (title, is_known)) in [("James", true), ("Weekly sync", false), ("Sara", false), ("Zentrix", false)].into_iter().enumerate() {
        let sentence = format!("Thank you, {title}. Could you say that again?");
        let written = format!("{sentence}\n{}", if is_known { "شكرًا يا جيمس. هل يمكنك أن تعيد ذلك؟" } else { "شكرًا. هل يمكنك أن تعيد ذلك؟" });
        world.model.writes(move |_| Some(written.clone()));
        let mut came = None;
        for again in 0..TRIES {
            let user = 30_000 + n * TRIES + again;
            let pack = file(Limit::Elsewhere, user, &scene);
            world.files.has(&pack);
            let mut sides = sides("ar", "en", "GB");
            sides["them"]["name"] = json!(title);
            let asked = world.model.wrote_for().len();
            let mut phone = Phone::new(&world, user, pack["file_id"].as_str().expect("a file"), &sides).await;
            phone.line("them", scene.said[0].text, "en").await;
            phone.put("command", json!({"command": "say.ask", "command_id": "k-1", "call": phone.call, "data": {"text": ""}})).await;
            phone.until(IN_TIME + Duration::from_millis(500), |phone| !phone.says().is_empty()).await;
            let question = world.model.wrote_for().get(asked).cloned().expect("the model was asked");
            assert_eq!(question.to_string().contains(title), is_known, "{title}: {question}");
            let texts: Vec<Value> = phone.says().iter().map(|say| say["text"].clone()).collect();
            // One that this machine was too slow for says nothing.
            came = Some(texts);
            if !is_known || came.as_ref().is_some_and(|texts| !texts.is_empty()) {
                break;
            }
        }
        let texts = came.expect("a call");
        assert_eq!(texts.contains(&json!(sentence)), is_known, "{title}: {texts:?}");
    }
}

/// How much of the 1.5 s the relay and the app take for themselves. The real model has its own measurement (card MQ-13).
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn from_the_press_to_the_sentence_our_own_part_is_short() {
    let _alone = ALONE.lock().await;
    let rows: Vec<Row> = good().into_iter().filter(|row| row.context == "nothing").cycle().take(100).collect();
    let mut ours: Vec<Duration> = Vec::new();
    let world = world().await;
    let model = Duration::from_millis(world.model.takes_ms.load(Ordering::SeqCst));
    for (n, row) in rows.iter().enumerate() {
        let shown = call(&world, Limit::Elsewhere, 20_000 + n, row).await;
        ours.push(shown.map_or(AT_LAST, |shown| shown.after.saturating_sub(model)));
    }
    ours.sort();
    println!("from the press to the sentence, without the model: half within {:?}, 95 of 100 within {:?}, the slowest {:?}", ours[49], ours[94], ours[99]);
    assert!(ours[94] <= OURS, "95 of 100 within {:?}", ours[94]);
}
