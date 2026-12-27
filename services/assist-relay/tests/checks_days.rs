//! Checks 4 and 8 in the running call: a day on which one side does not work, and a word the other side may not know (a prayer
//! time, a lakh). The app sends its lines to the relay, the relay asks a small model, and the cards come back. The rows are those
//! of the crate, `services/madad-checks/data/day_cases.json`; every date in them was worked out by hand. The server and the model
//! only pretend, on 127.0.0.1. All words here are invented.

mod checks;
mod common;
mod hearing;
#[path = "../../madad-checks/tests/talk/mod.rs"]
mod talk;

use std::collections::BTreeSet;
use std::time::Duration;

use checks::{A_MOMENT, World, cards, story, with_file};
use futures_util::future::join_all;
use hearing::{App, ticket};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::Instant;

const CASES: &str = include_str!("../../madad-checks/data/day_cases.json");
/// A row for each country that has a calendar and no row of its own there. Worked out by hand too.
const MORE_DAYS: &str = r#"[
  {"id": "j01", "me": {"country": "QA", "city": "doha"}, "them": {"country": "GB", "city": "london"}, "wall": "2027-01-12T10:00:00+03:00", "side": "them",
   "say": {"en": ["Let's go live on Friday the 22nd of January."], "ar": ["نطلقه يوم الجمعة 22 يناير؟"]}, "asks": true,
   "card": {"date": "2027-01-22", "country": "QA", "reason": "weekend", "better": "2027-01-21", "off": ["2027-01-22", "2027-01-23", "2027-01-24"]}},
  {"id": "j02", "me": {"country": "BH", "city": "manama"}, "them": {"country": "GB", "city": "london"}, "wall": "2027-12-06T10:00:00+03:00", "side": "them",
   "say": {"en": ["Shall we sign on the 16th of December?"], "ar": ["نوقع يوم 16 ديسمبر؟"]}, "asks": true,
   "card": {"date": "2027-12-16", "country": "BH", "reason": "holiday", "holiday": "national_day", "better": "2027-12-15",
            "off": ["2027-12-16", "2027-12-17", "2027-12-18", "2027-12-19"]}},
  {"id": "j03", "me": {"country": "OM", "city": "muscat"}, "them": {"country": "GB", "city": "london"}, "wall": "2027-01-05T10:00:00+04:00", "side": "them",
   "say": {"en": ["Shall we sign on the 14th of January?"], "ar": ["نوقع يوم 14 يناير؟"]}, "asks": true, "why": "the day before it is a holiday too",
   "card": {"date": "2027-01-14", "country": "OM", "reason": "holiday", "holiday": "accession", "better": "2027-01-12",
            "off": ["2027-01-13", "2027-01-14", "2027-01-15", "2027-01-16", "2027-01-17"]}},
  {"id": "j04", "me": {"country": "SA", "city": "riyadh"}, "them": {"country": "US", "city": "new_york"}, "wall": "2027-01-05T11:00:00+03:00", "side": "me",
   "say": {"en": ["We can do the training on Sunday the 17th of January."], "ar": ["نقدر نسوي التدريب يوم الأحد 17 يناير."]}, "asks": true,
   "why": "on the Monday after it many in the US are off, so it is not named as the better day",
   "card": {"date": "2027-01-17", "country": "US", "reason": "weekend", "better": "2027-01-19", "off": ["2027-01-15", "2027-01-16", "2027-01-17"]}},
  {"id": "j05", "me": {"country": "GB", "city": "london"}, "them": {"country": "US", "city": "new_york"}, "wall": "2027-11-15T10:00:00+00:00", "side": "them",
   "say": {"en": ["Let's sign on the 25th of November."]}, "asks": true, "why": "Thanksgiving is off for banks, and other firms choose: nobody knows", "card": null}
]"#;
/// However busy this machine is, by then it is there.
const AT_LAST: Duration = Duration::from_secs(20);

// ---- the story

/// The day off and the prayer time as the design shows them, in all three languages, and each card at its line.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_story_has_its_day_off_and_its_prayer_time() {
    // The story does not say in which city they are, and without it there is no clock.
    let cities = |state: &mut Value| (state["sides"]["me"]["city"], state["sides"]["them"]["city"]) = (json!("riyadh"), json!("london"));
    let calls = story::LANGS.map(|lang| (lang, tokio::spawn(story::play(lang, cities)), tokio::spawn(story::play(lang, |_| {}))));
    for (lang, played, without_cities) in calls {
        let (played, without_cities) = (played.await.expect("the story"), without_cities.await.expect("the story"));
        let [day_off, end] = &played.came(4..=4)[..] else { panic!("{lang}: {:?}", played.came(0..=9)) };
        let week: Vec<Value> = (11..=17).map(|day| json!({"date": format!("2027-01-{day}"), "off": day >= 15})).collect();
        assert_eq!(day_off["vars"], json!({"date": "2027-01-15", "country": "SA", "reason": "weekend", "better": "2027-01-14", "days": week}), "{lang}");
        assert_eq!((&day_off["title_key"], &day_off["topic"]["names"]["en"], &day_off["why"]["line_id"]), (&json!("check.day_off"), &json!("Go live"), &json!("them-7")), "{lang}");
        assert_eq!(end, "answered", "{lang}: our user says a day that is good for both");
        assert_eq!(played.came(4..=4), played.planned(4..=4), "{lang}");

        let [other_words] = &played.came(8..=8)[..] else { panic!("{lang}: {:?}", played.came(8..=8)) };
        assert_eq!(other_words["vars"]["clock"], json!({"me": {"city": "Riyadh", "time": "17:10"}, "them": {"city": "London", "time": "14:10"}}), "{lang}");
        // The line has times for its facts only, so its quote may play a little more than the story's, never less.
        let mut planned = played.planned(8..=8)[0].clone();
        let begins = other_words["proof"][0]["start_ms"].clone();
        assert!(begins.as_u64() <= planned["proof"][0]["start_ms"].as_u64(), "{lang}: {begins}");
        planned["proof"][0]["start_ms"] = begins;
        // The app takes this one away itself, after its time.
        assert_eq!(*other_words, planned, "{lang}");

        assert_eq!(without_cities.came(4..=4), played.came(4..=4), "{lang}: a day needs no city");
        assert_eq!(without_cities.came(8..=8), Vec::<Value>::new(), "{lang}: a time is never guessed");
    }
}

/// Check 4 is switched off for people: the same story has every other card, and none of a day off.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_story_as_people_have_it_shows_no_day_off() {
    let calls = story::LANGS.map(|lang| (lang, tokio::spawn(story::play(lang, |_| {})), tokio::spawn(story::play_in(lang, |_| {}, false))));
    for (lang, shown, as_it_is) in calls {
        let (shown, as_it_is) = (shown.await.expect("the story"), as_it_is.await.expect("the story"));
        assert_eq!(as_it_is.came(4..=4), Vec::<Value>::new(), "{lang}");
        for check in [1, 2, 3, 5, 6, 7, 8, 9] {
            assert_eq!(as_it_is.came(check..=check), shown.came(check..=check), "{lang}: check {check}");
        }
    }
}

// ---- the table

#[derive(Clone)]
struct Case {
    name: String,
    text: String,
    row: Value,
}

/// Every line of these rows, in each language it has.
fn cases(list: &str) -> Vec<Case> {
    let table: Value = serde_json::from_str(CASES).expect("JSON");
    let mut rows = table[list].as_array().expect("a list of rows").clone();
    if list == "days" {
        rows.extend(serde_json::from_str::<Vec<Value>>(MORE_DAYS).expect("JSON"));
    }
    let mut cases = Vec::new();
    for row in &rows {
        for (lang, lines) in row["say"].as_object().expect("lines by language") {
            cases.extend(lines.as_array().into_iter().flatten().map(|text| {
                let text = text.as_str().expect("a text");
                Case { name: format!("{} {lang}: {text}", row["id"]), text: text.into(), row: row.clone() }
            }));
        }
    }
    cases
}

/// What the row says of the call: the time of day, the countries and the cities.
fn state(row: &Value) -> Value {
    let mut state = talk::call(Some("p_test"));
    state["wall"] = row["wall"].clone();
    state["checks"] = row["look"].get("checks").cloned().unwrap_or(json!("on"));
    for side in ["me", "them"] {
        state["sides"][side] = json!({"lang": "en"});
        for field in ["country", "city"] {
            if let Some(value) = row[side].get(field) {
                state["sides"][side][field] = value.clone();
            }
        }
    }
    state
}

/// The model says what the row says, for every value it is asked about.
fn model(look: Value) -> impl Fn(&Value) -> Value + Send + Sync + 'static {
    move |asked| {
        if look == "none" {
            return json!("no answer in the form it was asked for");
        }
        let topic = look["topic"].as_str().map_or("none", |topic| if topic == "payment" { "t-first-payment" } else { topic });
        let facts: Vec<(&str, &str)> = asked["line"]["facts"].as_array().into_iter().flatten().filter_map(|fact| Some((fact["f"].as_str()?, topic))).collect();
        let mut said = talk::answer(look["act"].as_str().unwrap_or("offer"), &facts);
        said["use"] = look.get("use").cloned().unwrap_or(json!("now"));
        for fact in said["facts"].as_array_mut().into_iter().flatten() {
            fact["use"] = look.get("fact_use").cloned().unwrap_or(json!("now"));
        }
        said
    }
}

/// A call as this row wants it, with the file open.
async fn open(row: &Value) -> (World, App<DuplexStream>) {
    let world = World::with_days_off(model(row["look"].clone())).await;
    let mut pack = talk::pack();
    (pack["workspace_id"], pack["user_id"], pack["names"], pack["private"]) = (json!(12), json!(31), json!([]), json!({"rules": []}));
    world.files.has(&pack);
    let mut app = world.relay.open(&with_file(1, "p_test", ticket("31", "12", "c-1"))).await.expect("a place");
    assert_eq!(app.next().await["type"], "ready");
    app.say("call.state", state(row)).await;
    until(&mut app, |_| world.files.times() > 0).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());
    (world, app)
}

/// What comes until this is so.
async fn until(app: &mut App<DuplexStream>, is_so: impl Fn(&[Value]) -> bool) -> Vec<Value> {
    let (end, mut came) = (Instant::now() + AT_LAST, Vec::new());
    while !is_so(&came) && Instant::now() < end {
        came.extend(app.stay(Duration::from_millis(10)).await);
    }
    came
}

/// The line of a row in a call of its own: the cards that come, and how often the model was asked.
async fn hear(case: &Case) -> (App<DuplexStream>, Vec<Value>, usize) {
    let (world, mut app) = open(&case.row).await;
    let line = talk::line(&format!("{}-1", case.row["side"].as_str().expect("a side")), 0, &case.text);
    app.at_ms = 1_000;
    app.say("line.settled", json!({"line": line})).await;
    let mut came = app.has_read().await;
    let needs_card = !case.row["card"].is_null();
    came.extend(until(&mut app, |more| if needs_card { !cards(more).is_empty() } else { case.row["asks"] != true || world.model.times() > 0 }).await);
    came.extend(app.stay(A_MOMENT * 2).await);
    (app, cards(&came), world.model.times())
}

/// Every case in its own call, some at a time.
async fn wrong_in<F: Future<Output = Vec<String>>>(cases: Vec<Case>, check: impl Fn(Case) -> F) {
    let (count, mut wrong) = (cases.len(), Vec::new());
    for some in cases.chunks(24) {
        wrong.extend(join_all(some.iter().cloned().map(&check)).await.into_iter().flatten());
    }
    assert!(wrong.is_empty(), "{} faults in {count} lines\n{}", wrong.len(), wrong.join("\n"));
    println!("{count} lines, each in its own call: all as the table says");
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_day_off_has_its_card_and_its_small_week_and_nothing_else_has() {
    let cases = cases("days");
    assert!(cases.len() >= 128, "{}", cases.len());
    let countries: BTreeSet<&str> = cases.iter().filter_map(|case| case.row["card"]["country"].as_str()).collect();
    assert_eq!(Vec::from_iter(countries), ["AE", "BH", "GB", "KW", "OM", "PK", "QA", "SA", "US"], "each country with a calendar has a card here");
    wrong_in(cases, |case| async move {
        let (mut app, came, asked) = hear(&case).await;
        let (name, row, must) = (&case.name, &case.row, &case.row["card"]);
        let mut wrong = Vec::new();
        // A line that needs no question for its day can need one for a number in it.
        if asked == 0 && row["asks"] == true {
            wrong.push(format!("{name}: nobody asked the model"));
        }
        let [card] = &came[..] else {
            if !(came.is_empty() && must.is_null()) {
                wrong.push(format!("{name}: {} cards, {}", came.len(), json!(came)));
            }
            return wrong;
        };
        let (vars, proof) = (&card["vars"], &card["proof"][0]);
        let week: Vec<&Value> = vars["days"].as_array().into_iter().flatten().collect();
        let off: Vec<&Value> = week.iter().filter(|day| day["off"] == true).map(|day| &day["date"]).collect();
        let is = json!([card["check"], card["level"], card["title_key"], vars["date"], vars["country"], vars["reason"], vars["expected"], vars["better"], off, week.len()]);
        let should = json!([4, "amber", "check.day_off", must["date"], must["country"], must["reason"], must["expected"], must["better"], must["off"], 7]);
        if must.is_null() || is != should {
            wrong.push(format!("{name}:\n    is   {is}\n    must {should}"));
        }
        if vars["holiday"].is_null() != must["holiday"].is_null() || proof["kind"] != "calendar" || proof["date"] != must["date"] || proof["source"].as_str().is_none_or(str::is_empty) {
            wrong.push(format!("{name}: {vars}, {proof}"));
        }
        // The small week on the card: another day of it, as our user takes it.
        for (n, (date, is_good)) in row["tap"].as_object().into_iter().flatten().enumerate() {
            app.say("check.card", json!({"card": card})).await;
            app.job("command", json!({"command": "card.day", "command_id": format!("k-{n}"), "call": app.call, "data": {"card_id": card["id"], "date": date}})).await;
            let mut again = app.has_read().await;
            again.extend(app.stay(Duration::from_millis(50)).await);
            let again: Vec<Value> = cards(&again).iter().map(|card| json!([card["id"], card["vars"]["better"]])).collect();
            let should = if is_good == true { vec![json!([card["id"], date])] } else { Vec::new() };
            if again != should {
                wrong.push(format!("{name}: {date} in the small week gives {}", json!(again)));
            }
        }
        wrong
    })
    .await;
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_word_the_other_side_may_not_know_has_its_card_and_nothing_else_has() {
    let cases = cases("other_words");
    assert!(cases.len() >= 30, "{}", cases.len());
    wrong_in(cases, |case| async move {
        let (_, came, _) = hear(&case).await;
        let is: Vec<Value> = came.iter().map(|card| json!([card["check"], card["level"], card["title_key"], card["vars"]["clock"], card["vars"]["number"]])).collect();
        let should = case.row["card"].as_object().map(|card| json!([8, "teal", "check.other_words", card.get("clock"), card.get("number")]));
        let mut wrong = Vec::new();
        if is != Vec::from_iter(should.clone()) {
            wrong.push(format!("{}:\n    is   {}\n    must {}", case.name, json!(is), json!(should)));
        }
        for card in came {
            let said = card["vars"]["said"].as_str().unwrap_or_default();
            if said.is_empty() || !case.text.contains(said) || card["proof"][0]["kind"] != "this_call" {
                wrong.push(format!("{}: it says {said:?} with {}", case.name, card["proof"]));
            }
        }
        wrong
    })
    .await;
}

// ---- the time of day in a call that runs

/// "Tomorrow" is another day after midnight, and after a pause. Only `call.state` says what time it is.
#[tokio::test]
async fn tomorrow_is_counted_from_the_time_of_the_line() {
    let riyadh = json!({"country": "SA", "city": "riyadh"});
    // A Wednesday, ten minutes before midnight. Friday is off for both.
    let row = json!({"me": riyadh, "them": riyadh, "wall": "2027-01-13T23:50:00+03:00", "look": {}});
    let (world, mut app) = open(&row).await;
    let mut days = Vec::new();
    for (n, minute) in [(1, 5), (2, 20), (3, 30)] {
        app.at_ms = minute * 60_000;
        if n == 3 {
            // They paused, and it is Tuesday now.
            app.say("call.state", state(&json!({"me": riyadh, "them": riyadh, "wall": "2027-01-19T10:00:00+03:00", "look": {}}))).await;
        }
        let line = talk::line(&format!("me-{n}"), app.at_ms, "I will send you the files tomorrow.");
        app.say("line.settled", json!({"line": line})).await;
        let mut came = app.has_read().await;
        came.extend(until(&mut app, |more| n != 2 || !cards(more).is_empty()).await);
        came.extend(app.stay(A_MOMENT * 2).await);
        days.push(cards(&came).iter().filter(|card| card.is_object()).map(|card| card["vars"]["date"].clone()).collect::<Vec<_>>());
    }
    assert_eq!(days, [vec![], vec![json!("2027-01-15")], vec![]], "Thursday is a good day, Friday is not, Wednesday is");
    assert_eq!(world.model.times(), 1, "a day that is good for both costs nothing");
}
