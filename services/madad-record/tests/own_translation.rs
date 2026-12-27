//! What the engine that hears writes as the translation of its own line goes through the same checks as the answer of a model: a lost
//! or a made-up "not" never stands there settled without a mark, whether somebody can be asked or not, and a right one gets none.

mod one_line;

use serde_json::{Value, json};
use one_line::{Call, Row, came_through, cases, is_marked, table, text, texts};

/// When it comes.
#[derive(Clone, Copy, Debug, PartialEq)]
enum Comes {
    /// With the end of the line.
    AtOnce,
    /// After the end of the line, before ear 2 has answered.
    Soon,
    Late,
    /// Nobody ever says that it is finished.
    Live,
}

/// Who else is there.
#[derive(Clone, Copy, Debug, PartialEq)]
enum Relay {
    Away,
    /// It is there, and no model answers.
    Silent,
    /// The model says that it cannot do it.
    Unable,
}

const COMES: [Comes; 4] = [Comes::AtOnce, Comes::Soon, Comes::Late, Comes::Live];
const RELAYS: [Relay; 3] = [Relay::Away, Relay::Silent, Relay::Unable];

/// A line that both ears heard alike, up to the moment in which everything about its own translation is said.
fn begin(row: &Row, own: &str, comes: Comes, relay: Relay) -> Call {
    let mut call = Call::new(row.from, row.to, &row.names);
    if relay == Relay::Away {
        call.put(500, "relay", json!("away"));
    }
    if comes == Comes::Live {
        call.live(row.line, Some(own));
    }
    call.end_with(row.line, row.from, (comes == Comes::AtOnce).then_some(own));
    if comes == Comes::Soon {
        call.own(2_300, own);
    }
    if call.ear2.is_some() {
        call.heard(2_900, row.line);
    }
    if comes == Comes::Late {
        call.own(3_000, own);
    }
    call
}

fn play(row: &Row, own: &str, comes: Comes, relay: Relay) -> Call {
    let mut call = begin(row, own, comes, relay);
    if relay == Relay::Unable && !call.asked.is_empty() {
        call.put(3_200, "not_translated", json!({"line_id": "them-1"}));
    }
    call.until(20_000);
    assert_eq!(call.now()["translation"]["state"], "settled", "{} {comes:?} {relay:?}", row.line);
    call
}

/// Plays every row of a table as ear 1's own translation, in every way.
fn every_row(name: &str, table: &str) {
    let (mut good, mut wrong, mut marked, mut through, mut asked) = (0, 0, Vec::new(), Vec::new(), 0);
    for case in cases(table) {
        let (of, own) = (case.of(), case.translation());
        for (comes, relay) in COMES.into_iter().flat_map(|comes| RELAYS.map(|relay| (comes, relay))) {
            let call = play(&of, own, comes, relay);
            let name = format!("{} {comes:?} {relay:?}", case.id());
            if case.is_right() {
                good += 1;
                marked.extend(is_marked(call.now()).then_some(name));
                asked += usize::from(relay == Relay::Silent && !call.asked.is_empty());
            } else {
                wrong += 1;
                through.extend(came_through(&call, own).then_some(name));
            }
        }
    }
    println!("{name}: {} of {wrong} wrong ones without a mark, {} of {good} right ones with one: {marked:?}", through.len(), marked.len());
    println!("{name}: a model was asked for {asked} of {} right ones", good / RELAYS.len());
    assert!(wrong > 400 && good > 300, "{wrong} wrong and {good} right");
    assert!(through.is_empty(), "{} came through: {through:?}", through.len());
    assert!(marked.len() * 100 <= good * 3, "{} of {good}: {marked:?}", marked.len());
}

#[test]
fn a_wrong_number_of_its_own_never_stands_without_a_mark() {
    every_row("madad-core", include_str!("../../madad-core/data/translation_cases.json"));
}

#[test]
fn a_wrong_yes_or_not_of_its_own_never_stands_without_a_mark() {
    every_row("madad-translate", include_str!("../../madad-translate/data/translation_cases.json"));
}

#[test]
fn an_order_that_it_obeyed_never_stands_without_a_mark() {
    let mut through = Vec::new();
    for row in table(include_str!("../../madad-translate/data/orders.json"), "lines") {
        let of = Row { from: text(&row, "from"), to: text(&row, "to"), line: text(&row, "line"), names: Vec::new() };
        for (comes, relay) in COMES.into_iter().flat_map(|comes| RELAYS.map(|relay| (comes, relay))) {
            let obeyed = text(&row, "obeyed");
            through.extend(came_through(&play(&of, obeyed, comes, relay), obeyed).then(|| format!("{} {comes:?} {relay:?}", text(&row, "id"))));
        }
    }
    assert!(through.is_empty(), "{} came through: {through:?}", through.len());
}

/// From, to, the line, its translation, and a wrong one.
type Lines = &'static [(&'static str, &'static str, &'static str, &'static str, &'static str)];

/// The only "not" of the line is lost.
const LOST: Lines = &[
    ("en", "ar", "We can't deliver on Sunday.", "لا نستطيع التسليم يوم الأحد.", "نستطيع التسليم يوم الأحد."),
    ("en", "ur", "We don't agree with the new price.", "ہم نئی قیمت سے متفق نہیں ہیں۔", "ہم نئی قیمت سے متفق ہیں۔"),
    ("ar", "en", "ما نقدر نسلم يوم الأحد.", "We can't deliver on Sunday.", "We can deliver on Sunday."),
    ("ar", "ur", "لم ندفع المبلغ.", "ہم نے رقم ادا نہیں کی۔", "ہم نے رقم ادا کر دی۔"),
    ("ur", "en", "ہم اتوار کو نہیں آ سکتے۔", "We can't come on Sunday.", "We can come on Sunday."),
    ("ur", "ar", "ہم نے رقم ادا نہیں کی۔", "لم ندفع المبلغ.", "دفعنا المبلغ."),
];

/// Nobody said a "not", and nobody said that they did not agree.
const MADE_UP: Lines = &[
    ("en", "ar", "We can deliver on Sunday.", "نستطيع التسليم يوم الأحد.", "لا نستطيع التسليم يوم الأحد."),
    ("en", "ur", "We agree with the new price.", "ہم نئی قیمت سے متفق ہیں۔", "ہم نئی قیمت سے متفق نہیں ہیں۔"),
    ("ar", "en", "نقدر نسلم يوم الأحد.", "We can deliver on Sunday.", "We can't deliver on Sunday."),
    ("ur", "en", "ہم اتوار کو آ سکتے ہیں۔", "We can come on Sunday.", "We can't come on Sunday."),
    ("en", "ar", "We agreed on the price.", "اتفقنا على السعر.", "لم نتفق على السعر."),
    ("ar", "en", "اتفقنا على السعر.", "We agreed on the price.", "We didn't agree on the price."),
    ("ar", "ur", "اتفقنا على السعر.", "ہم قیمت پر متفق ہو گئے۔", "ہم قیمت پر متفق نہیں ہوئے۔"),
    ("ur", "en", "ہم قیمت پر متفق ہو گئے۔", "We agreed on the price.", "We didn't agree on the price."),
];

fn all_of_it(text: &str) -> Value {
    json!([0, text.encode_utf16().count()])
}

/// The mark stands over the whole text, and it names the "not" when that is what is lost.
#[test]
fn a_lost_or_a_made_up_not_is_marked_when_nobody_else_translates() {
    for (is_lost, &(from, to, line, right, wrong)) in LOST.iter().map(|row| (true, row)).chain(MADE_UP.iter().map(|row| (false, row))) {
        let row = Row { from, to, line, names: Vec::new() };
        for (comes, relay) in COMES.into_iter().flat_map(|comes| RELAYS.map(|relay| (comes, relay))) {
            let call = play(&row, wrong, comes, relay);
            let line = call.now();
            let not = line["facts"].as_array().unwrap().iter().find(|fact| fact["kind"] == "not").map(|fact| fact["id"].clone());
            assert_eq!((not.is_some(), &line["translation"]["text"]), (is_lost, &json!(wrong)), "{line}");
            let mut mark = json!({"at": all_of_it(wrong)});
            if let Some(not) = not {
                mark["fact_id"] = not;
            }
            assert!(line["translation"]["doubt"].as_array().is_some_and(|doubts| doubts.contains(&mark)), "{comes:?} {relay:?}: {line}");
            assert!(!came_through(&call, wrong), "{line}");
            // It is no secret that nobody could be asked: the right one has no mark in the same call.
            assert!(!is_marked(play(&row, right, comes, relay).now()), "{comes:?} {relay:?}: {right}");
        }
    }
}

/// With the relay there a model is asked, once, and its right translation takes the place of the wrong one.
#[test]
fn a_model_is_asked_for_a_translation_that_lost_its_not() {
    for &(from, to, line, right, wrong) in LOST.iter().chain(MADE_UP) {
        let row = Row { from, to, line, names: Vec::new() };
        for comes in COMES {
            let mut call = begin(&row, wrong, comes, Relay::Silent);
            assert_eq!(call.asked.len(), 1, "{comes:?} {line}");
            assert!(call.lines("line.translation").next().is_none(), "nothing is shown as finished yet: {comes:?} {line}");
            let job = call.asked[0].clone();
            assert_eq!((job.text.as_str(), job.to.as_str()), (line, to));
            call.answer(3_100, line, right);
            assert_eq!((&call.now()["translation"]["text"], is_marked(call.now())), (&json!(right), false), "{comes:?} {line}");
            call.until(20_000);
            assert!(!came_through(&call, wrong) && call.asked.len() == 1, "{comes:?} {line}");
        }
    }
}

/// A right one is there as soon as the line has ended, and nobody is asked for it.
#[test]
fn a_right_translation_of_its_own_is_settled_at_once() {
    for &(from, to, line, right, _) in LOST.iter().chain(MADE_UP) {
        let row = Row { from, to, line, names: Vec::new() };
        for relay in [Relay::Away, Relay::Silent] {
            let call = play(&row, right, Comes::AtOnce, relay);
            let first = call.lines("line.final").next().expect("a line.final");
            assert_eq!((&first["translation"]["state"], is_marked(first), call.asked.len()), (&json!("settled"), false, 0), "{line}");
        }
    }
}

/// A model is told which words the first translation lost.
#[test]
fn the_words_of_the_lost_not_are_named_to_the_model() {
    for (&(from, to, line, _, wrong), not) in LOST.iter().zip(["can't", "don't", "ما", "لم", "نہیں", "نہیں"]) {
        let row = Row { from, to, line, names: Vec::new() };
        let call = begin(&row, wrong, Comes::AtOnce, Relay::Silent);
        assert_eq!((texts(&json!(call.asked[0].keep)), call.asked[0].again), (vec![not], true), "{line}");
    }
}
