//! D-04 and D-08: a rule of our user is in nothing but his own private card. Not in the question to a model, not in the counts,
//! not in an error, not in another card, and nothing tells that there is a rule at all.

mod rows;
mod talk;

use madad_checks::{Checks, Look, Pack, Step, on_a_web_page};
use madad_record::record::{Card, Line};
use rows::{everything, hear, look, open};
use serde_json::{Value, json};
use talk::{json as json_of, line};

/// What no line says and only the rules hold.
const MARKERS: [&str; 5] = ["ZQX", "8765", "8,765", "r_secret", "at_least"];

fn secret() -> Value {
    let price = |value: u32| json!({"kind": "amount", "value": value, "unit": "SAR"});
    let mut file = everything(|_| false);
    file["private"] = json!({"rules": [
        {"id": "r_secret_1", "topic": "website", "kind": "price", "op": "at_least", "value": price(8765), "text": "ZQX one, never under 8,765"},
        {"id": "r_secret_2", "topic": "discount", "kind": "price", "op": "at_most", "value": price(8765), "text": "ZQX two"},
        {"id": "r_secret_3", "kind": "price", "op": "at_least", "value": price(8765), "text": "ZQX three"},
        {"id": "r_secret_4", "kind": "payment", "op": "never", "value": {"kind": "duration", "unit": "installment"}, "text": "ZQX four"},
        {"id": "r_secret_5", "topic": "app", "kind": "price", "op": "never", "text": "ZQX five"},
        // These two cannot be used. That is an error of the pack, and it holds nothing of the rule either.
        {"id": "r_secret_6", "topic": "website", "kind": "price", "op": "at_least", "text": "ZQX six"},
        {"id": "r_secret_7", "kind": "ZQX", "op": "ZQX", "value": 8765, "text": "ZQX seven"},
    ]});
    file
}

/// Five hundred lines of a hard talk about money, in three languages, with what the first look says to each.
fn lines() -> Vec<(&'static str, String, &'static str)> {
    let kinds: [(&str, &str, &str); 20] = [
        ("them", "The website for {} riyals.", "offer website"),
        ("me", "I can do the website for {} riyals.", "offer website"),
        ("them", "Give me the website for {}.", "offer website"),
        ("them", "The app for {} riyals.", "offer app"),
        ("them", "A discount of {} riyals, please.", "offer discount"),
        ("me", "What is your lowest price, {} riyals?", "question website"),
        ("them", "I pay it in {} installments.", "offer"),
        ("me", "The logo is {} riyals.", "offer logo"),
        ("them", "When do we get the photos?", "question"),
        ("me", "How are you today?", "small_talk"),
        ("them", "الموقع بـ {} ريال.", "offer website"),
        ("me", "أقدر أسوي الموقع بـ {} ريال.", "offer website"),
        ("them", "نبغى خصم {} ريال.", "offer discount"),
        ("them", "التطبيق بـ {} ريال.", "offer app"),
        ("me", "بأرسل لك الصور بكرة.", "promise photos"),
        ("them", "ویب سائٹ کے {} ریال۔", "offer website"),
        ("me", "میں ویب سائٹ {} ریال میں کر دوں گا۔", "offer website"),
        ("them", "مجھے {} ریال کی رعایت چاہیے۔", "offer discount"),
        ("them", "ایپ کے {} ریال۔", "offer app"),
        ("them", "لوگو کے {} ریال۔", "offer logo"),
    ];
    let numbers = ["4,000", "5,000", "7,200", "800", "3", "9,900", "12,000", "6,500", "450", "2", "4,900", "15,000", "1,000", "8,000", "10,500", "5", "3,300", "20,000", "700", "4", "6,000", "2,400", "9,000", "11,000", "60"];
    numbers.iter().flat_map(|number| kinds.iter().map(move |(side, text, says)| (*side, text.replace("{}", number), *says))).collect()
}

/// All that leaves the checks in a call with these lines: each question, each card, what was said, and the counts.
struct Left {
    questions: Vec<String>,
    private_cards: Vec<Value>,
    others: Vec<Value>,
    counts: String,
}

fn talk(file: &Value) -> Left {
    let mut checks: Checks = open(file, None);
    let mut left = Left { questions: Vec::new(), private_cards: Vec::new(), others: Vec::new(), counts: String::new() };
    let lines = lines();
    assert_eq!(lines.len(), 500);
    for (at, (side, text, says)) in lines.iter().enumerate() {
        let (step, mut out) = checks.line(&line(&format!("{side}-{}", at + 1), 4_000 * at as u64, text));
        if let Step::Look(id) = step {
            let question = checks.question(&id).expect("it waits");
            let asked: Value = serde_json::from_str(&question.call()).expect("JSON");
            left.questions.extend([question.file(), question.call()]);
            out.extend(checks.look(&id, Look::new(look(&asked["line"], &json!(says)))));
        }
        let is_private = |out: &Value| out["card"]["item"]["private"] == true;
        let (private, others): (Vec<Value>, Vec<Value>) = json_of(out).into_iter().partition(is_private);
        left.private_cards.extend(private);
        left.others.extend(others);
    }
    left.counts = format!("{:?} {}", checks.counts(), json!(checks.counts()));
    left
}

fn marker_in(text: &str) -> Option<&'static str> {
    MARKERS.into_iter().find(|marker| text.contains(marker))
}

#[test]
fn a_rule_is_in_nothing_but_the_private_card() {
    let left = talk(&secret());
    // They were awake: without this the rest would prove nothing.
    for rule in 1..=5 {
        assert!(left.private_cards.iter().any(|card| card["card"]["item"]["proof"][0]["rule_id"] == format!("r_secret_{rule}")), "rule {rule} never spoke");
    }
    assert!(left.questions.len() > 600, "{} parts of a question", left.questions.len());
    for text in left.questions.iter().chain([&left.counts]) {
        assert_eq!(marker_in(text), None, "{text}");
    }
    for out in &left.others {
        // A card that goes says only its id and why.
        assert_eq!(marker_in(&out.to_string()), None, "{out}");
    }
}

/// Not one letter differs, so nothing outside can tell that there is a rule.
#[test]
fn a_model_and_the_other_cards_are_the_same_without_the_rules() {
    let (with, without) = (talk(&secret()), talk(&everything(|_| false)));
    assert!(without.private_cards.is_empty());
    assert!(with.questions == without.questions, "a question tells that there is a rule");
    assert_eq!(with.counts, without.counts, "the counts tell that there is a rule");
    // A private card is counted by itself in the id of its line, so that no gap in the others tells of it.
    let is_own = |out: &Value| [&out["card"]["item"]["id"], &out["gone"]["id"]].iter().any(|id| id.as_str().is_some_and(|id| id.contains("-own-")));
    assert!(with.private_cards.iter().all(is_own));
    let others = |left: &Left| -> Vec<Value> { left.others.iter().filter(|out| !is_own(out)).cloned().collect() };
    assert_eq!(others(&with), others(&without));
}

/// A new pack looks again at the line of an open card, for its deal may be another one now. At the line of a private card
/// it does not: a card that comes of it would tell that a rule spoke there.
#[test]
fn a_new_pack_tells_nothing_of_a_line_with_a_private_card() {
    let mut without_promises = secret();
    without_promises["promises"] = json!([]);
    let mut newer = secret();
    newer["version"] = json!(2);
    let said = json!([["them", "I'm still waiting for the new photos. I pay 4,000 riyals for the app.", {"act": "statement", "topic": "photos", "topics": ["app"]}]]);
    let cards = |out: &[Value]| -> Vec<Value> { out.iter().filter_map(|out| out.get("card")).map(|card| card["item"]["check"].clone()).collect() };

    let mut checks = open(&newer, None);
    assert_eq!(cards(&hear(&mut checks, 0, &said[0]).unwrap()), [json!(5), json!(6)], "with that pack from the beginning it says both");
    let mut checks = open(&without_promises, None);
    assert_eq!(cards(&hear(&mut checks, 0, &said[0]).unwrap()), [json!(6)]);
    assert_eq!(json_of(checks.pack(checks.pick(), Pack::read(&newer.to_string()).expect("a pack"))), Vec::<Value>::new());
}

/// A card that was seen and then taken back never comes again under its id, so a line that is corrected goes on counting its
/// private cards too.
#[test]
fn a_corrected_line_gives_its_next_private_card_a_new_id() {
    let mut checks = open(&secret(), None);
    let mut ids = Vec::new();
    for (rev, price) in [(1, "4,000"), (2, "3,000"), (3, "2,000")] {
        let (step, mut out) = checks.line(&Line { rev, ..line("them-1", 0, &format!("I pay {price} riyals for the website.")) });
        let Step::Look(id) = step else { panic!("a price is asked about") };
        let question: Value = serde_json::from_str(&checks.question(&id).expect("it waits").call()).expect("JSON");
        out.extend(checks.look(&id, Look::new(look(&question["line"], &json!("offer website")))));
        let new = json_of(out).iter().filter(|out| out["card"]["item"]["private"] == true).map(|out| out["card"]["item"]["id"].as_str().unwrap_or_default().to_string()).collect::<Vec<_>>();
        new.iter().for_each(|id| checks.shown(id));
        ids.extend(new);
    }
    assert_eq!(ids, ["card-them-1-own-1", "card-them-1-own-2", "card-them-1-own-3"]);
}

#[test]
fn an_error_holds_nothing_of_a_rule() {
    let text = secret().to_string();
    let at = text.find("ZQX two").expect("the second rule");
    let other_version = text.replace("\"pack\":\"1.1\"", "\"pack\":\"ZQX\"");
    let no_file = text.replace("\"file_id\":\"p_test\"", "\"file_id\":8765");
    for broken in [&text[..at], &other_version, &no_file, &"ZQX 8765".repeat(40_000)] {
        let error = Pack::read(broken).err().expect("no pack");
        assert_eq!(marker_in(&format!("{error:?}")), None);
    }
}

fn card(text: &str) -> Value {
    let message: Value = serde_json::from_str(text).expect("a message");
    message["data"]["card"].clone()
}

fn on_the_web(card_as_sent: &Value) -> Value {
    let card: Card = serde_json::from_value(card_as_sent.clone()).expect("a card");
    serde_json::to_value(on_a_web_page(card)).expect("it can be sent")
}

/// A web page may stand on a second screen that others see.
#[test]
fn on_its_way_to_a_web_page_a_private_card_loses_all_but_its_kind() {
    let sample = card(include_str!("../../../docs/madad-samples/cards/6-your-rule-on-a-web-page.json"));
    assert_eq!(on_the_web(&card(include_str!("../../../docs/madad-samples/cards/6-your-rule.json"))), sample);
    assert_eq!(on_the_web(&card(include_str!("../../../docs/madad-samples/cards/6-your-rule-never.json"))), sample);
    let mut unmarked = card(include_str!("../../../docs/madad-samples/cards/6-your-rule.json"));
    unmarked["private"] = json!(false);
    assert_eq!(on_the_web(&unmarked), sample, "one that lost its mark is private all the same");
    let left = talk(&secret());
    for out in left.private_cards {
        let item = on_the_web(&out["card"]["item"]);
        let mut fields: Vec<&String> = item.as_object().expect("a card").keys().collect();
        fields.sort();
        assert_eq!(fields, ["check", "id", "level", "private", "title_key"]);
        assert_eq!(marker_in(&item.to_string()), None);
    }
    // Every other card goes as it is.
    for text in [include_str!("../../../docs/madad-samples/cards/5-promise.json"), include_str!("../../../docs/madad-samples/cards/1-deal-changed.json")] {
        assert_eq!(on_the_web(&card(text)), card(text));
    }
}
