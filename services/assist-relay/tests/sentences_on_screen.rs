//! The proof of "What to say" on the whole way (card MM-08): 250 good sentences and 250 with a planted fault, from a model that only
//! pretends, through the running relay to the app's own record of the call (`madad-record`). What counts here is what its windows
//! get. Every file has our user's own rule in it, and nobody but he may ever see its number. Everything is invented.

mod checks;
mod common;
mod hearing;
mod written;

use std::collections::BTreeMap;
use std::sync::Arc;
use std::sync::atomic::Ordering;
use std::time::Duration;

use assist_relay::checks::say::{self, IN_TIME};
use checks::{World, with_file};
use futures_util::future::join_all;
use futures_util::{SinkExt, StreamExt};
use hearing::ticket;
use madad_record::way::{Next, Says, Way};
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::sync::Mutex;
use tokio::time::{Instant, timeout_at};
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::Message;
use written::{FAULTS, Row, good_rows};

/// So many calls run at the same moment, each in a world of its own.
const AT_ONCE: usize = 10;
/// So often it is looked whether something is there that no message tells of.
const A_LOOK: Duration = Duration::from_millis(20);
/// However busy this machine is, by then it is there.
const AT_LAST: Duration = Duration::from_secs(30);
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
    let is_said = |fact: &Value| json!({"f": fact["f"], "topic": said.topic, "is": "total", "use": "now", "covers": said.covers});
    json!({"act": if text.ends_with('?') { "question" } else { "offer" }, "use": "now", "facts": facts.iter().map(is_said).collect::<Vec<_>>(), "includes": [],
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
           "names": [{"id": "n-1", "kind": "person", "en": "James", "ar": "جيمس", "ur": "جیمز"}],
           "private": {"rules": [{"id": "r-1", "topic": about, "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": OWN, "unit": "SAR"}, "text": "not below 4,567"}]}})
}

// ---- the app: its own record of the call, and its own way to the relay

struct Phone {
    socket: WebSocketStream<DuplexStream>,
    way: Way,
    keeper: Keeper,
    call: String,
    began: Instant,
    /// The recording is this much further than the test: a line of two seconds is said in none.
    ahead_ms: u64,
    /// What the windows got.
    windows: Vec<Value>,
    /// What the relay sent.
    relay: Vec<Value>,
    /// What the second ear is asked for.
    to_hear: Vec<Value>,
}

impl Phone {
    /// A call with this file, whose pack the relay has.
    async fn new(world: &World, user: usize, file_id: &str, row: &Row) -> Phone {
        let app = world.relay.open(&with_file(1, file_id, ticket(&user.to_string(), "12", &format!("c-{user}")))).await.expect("a place");
        let me = row.meaning.as_ref().map_or(&row.speak, |(lang, _)| lang);
        let state = json!({"contract": "1.8.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T11:00:00+03:00", "level": "needed", "file_id": file_id,
            "sides": {"me": {"lang": me, "tz": "Asia/Riyadh", "country": "SA"}, "them": {"lang": row.speak, "name": "James", "tz": "Europe/London", "country": "GB"}}});
        let first = Now { steady_ms: 1_000_000, rec_ms: 0 };
        let (keeper, out) = Keeper::new(&app.call, first, serde_json::from_value(state).expect("a state"), Settings { hear_all_of_me: true });
        let way = Way::new(Arc::from(&*app.call), first.steady_ms);
        let mut phone = Phone { socket: app.socket, way, keeper, call: app.call, began: Instant::now(), ahead_ms: 0, windows: Vec::new(), relay: Vec::new(), to_hear: Vec::new() };
        phone.give(out).await;
        phone.put("relay", json!("away")).await;
        assert!(phone.until(AT_LAST, |phone| phone.relay.iter().any(|said| said["type"] == "pack" && said["state"] == "ready")).await, "{:?}", phone.relay);
        phone
    }

    fn now(&self) -> Now {
        let ms = u64::try_from(self.began.elapsed().as_millis()).expect("a short test") + self.ahead_ms;
        Now { steady_ms: 1_000_000 + ms, rec_ms: ms }
    }

    /// What the record gives out goes to the windows and to the relay.
    async fn give(&mut self, out: Vec<Out>) {
        for out in out {
            match &out {
                // The second ear has a test of its own (`second_ear.rs`). Here it agrees with the first one.
                Out::Do(Job::SecondEar(job)) => {
                    self.to_hear.push(json!(job));
                    continue;
                }
                Out::Send(message) => self.windows.push(serde_json::from_str(&message.json).expect("JSON")),
                Out::Do(_) => {}
            }
            self.way.give(self.now(), &out);
        }
        while self.way.next(self.now().steady_ms) != Next::Nothing {
            let text = self.way.take().expect("a text");
            self.socket.send(Message::Text(text.into())).await.expect("sent");
        }
    }

    async fn put(&mut self, name: &str, data: Value) {
        let input: Input = serde_json::from_value(json!({"in": name, "data": data})).expect("an input of the record");
        let out = self.keeper.take(self.now(), input);
        self.give(out).await;
    }

    async fn tell(&mut self, says: Vec<Says>) {
        for says in says {
            let input = match says {
                Says::Is(relay) => Input::Relay(relay),
                Says::Result(json) => serde_json::from_str(&json).expect("the record knows every result"),
                Says::Whole => continue,
            };
            let out = self.keeper.take(self.now(), input);
            self.give(out).await;
        }
    }

    /// Lets the time go by until it `is_there`. `false`: it did not come.
    async fn until(&mut self, long: Duration, is_there: impl Fn(&Phone) -> bool) -> bool {
        let end = Instant::now() + long;
        while !is_there(self) {
            let due = self.keeper.next_ms().map_or(end, |due| Instant::now() + Duration::from_millis(due.saturating_sub(self.now().steady_ms).max(1)));
            match timeout_at(due.min(end).min(Instant::now() + A_LOOK), self.socket.next()).await {
                Ok(Some(Ok(Message::Text(text)))) => {
                    let said: Value = serde_json::from_str(&text).expect("JSON");
                    let mut says = Vec::new();
                    if said["type"] == "ready" {
                        says.push(self.way.ready(self.now().steady_ms, &text));
                    }
                    says.extend(self.way.heard(&text));
                    self.relay.push(said);
                    self.tell(says).await;
                }
                Ok(Some(Ok(_))) => {}
                Ok(over) => panic!("the connection is over: {over:?}"),
                Err(_) => {
                    let out = self.keeper.tick(self.now());
                    self.give(out).await;
                    if Instant::now() >= end {
                        return is_there(self);
                    }
                }
            }
        }
        true
    }

    /// A line of two seconds ends, and both ears heard the same.
    async fn line(&mut self, said: &Said) {
        let start_ms = self.now().rec_ms + 500;
        let end_ms = start_ms + 2_000;
        self.ahead_ms += 2_500;
        let words: Vec<Value> = said.text.split_whitespace().map(|word| json!({"text": word, "conf": 0.97})).collect();
        self.put("end", json!({"side": said.side, "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms, "text": said.text, "words": words, "conf": 0.95, "lang": "en"})).await;
        for job in std::mem::take(&mut self.to_hear) {
            let mut facts = job["facts"].clone();
            for fact in facts.as_array_mut().expect("facts") {
                (fact["state"], fact["ears"], fact["readings"][0]["ears"]) = (json!("clear"), json!(2), json!(2));
            }
            self.put("settled", json!({"line_id": job["line_id"], "made_from": job["heard"], "shown": {"text": job["heard"], "from": "ear1"}, "ears": 2, "facts": facts})).await;
        }
    }

    /// The sentences that a window has shown.
    fn says(&self) -> Vec<&Value> {
        self.windows.iter().filter(|message| message["type"] == "say.text").map(|message| &message["data"]).collect()
    }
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
    let mut phone = Phone::new(world, user, pack["file_id"].as_str().expect("a file"), row).await;
    for said in &scene.said {
        phone.line(said).await;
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
    let world = World::with(knows).await;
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

/// The text with plain digits and nothing between them.
fn digits(text: &str) -> String {
    let plain = |c: char| match c {
        '٠'..='٩' => char::from_digit(u32::from(c) - 0x660, 10),
        '۰'..='۹' => char::from_digit(u32::from(c) - 0x6F0, 10),
        ',' | '.' | '٬' | '،' | '\u{a0}' | '\u{202f}' => None,
        c => Some(c),
    };
    text.chars().filter_map(plain).collect()
}

/// Whether our user's own number stands in it. Times and counts are no texts.
fn tells(value: &Value) -> bool {
    match value {
        Value::String(text) => digits(text).contains(&OWN.to_string()),
        Value::Array(all) => all.iter().any(tells),
        Value::Object(fields) => fields.iter().any(|(name, value)| if name == "value" && value.is_number() { *value == json!(OWN) } else { tells(value) }),
        _ => false,
    }
}

fn is_private_card(message: &Value) -> bool {
    [&message["data"]["card"], &message["data"]["item"]].iter().any(|card| card["check"].is_number() && card["private"] == true)
}

/// Every message with our user's own number that is not his private card.
fn leaks<'a>(shown: impl IntoIterator<Item = &'a Shown>) -> Vec<&'a Value> {
    shown.into_iter().flat_map(|shown| shown.windows.iter().chain(&shown.relay)).filter(|message| tells(message) && !is_private_card(message)).collect()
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
