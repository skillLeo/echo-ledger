//! Files, topics, two calls at once, odd input, the table of states and the time one step takes.

mod common;

use std::time::{Duration, Instant};

use common::{Call, Hearing, WELL, call_state, from, line, text_value, topic};
use madad_agreed::{Deals, Event, FilePoint, News, Now, Out, Said, by_hand, next, said_by};
use madad_record::record::*;
use serde_json::{Value, json};

const PRICE: &str = "The website is 5,000 riyals.";
const YES: &str = "Yes, that works.";

fn said(line_id: &str, topic: Topic, value: Worth) -> News {
    let side = if line_id.starts_with("me") {
        Side::Me
    } else {
        Side::Them
    };
    News::Said(Said {
        line_id: line_id.to_string(),
        fact_id: None,
        side,
        speaker: None,
        topic,
        value,
        asked: false,
    })
}

fn riyals(value: u32) -> Worth {
    from(json!({"kind": "amount", "value": value, "unit": "SAR"}))
}

fn named(id: &str, en: &str) -> Topic {
    from(json!({"id": id, "names": {"en": en, "ar": "", "ur": ""}}))
}

fn agree(call: &mut Call) {
    call.read_out(PRICE);
    call.them(YES);
    assert!(call.state_now() == AgreedState::Agreed && call.deal("t-website") == Some(5_000.0));
}

/// Everything that a reader got from message number `from` on.
fn sent(call: &Call, from: usize) -> String {
    call.seen.deals[from..]
        .iter()
        .map(|deal| json!(deal).to_string())
        .collect()
}

#[test]
fn the_table_in_the_readme_is_the_table_of_the_code() {
    use AgreedState::*;
    let states = [None, Draft, ReadingBack, WaitingThem, WaitingMe, Agreed];
    let events = [
        Event::FirstPoint,
        Event::NoPoint,
        Event::ReadBack,
        Event::SaidIt,
        Event::BothYes,
        Event::BothYesInPart,
        Event::NoYes,
        Event::Stop,
        Event::PointChanged,
        Event::NewOffer,
        Event::ProofLost,
        Event::YesStands,
        Event::OtherFile,
    ];
    let name = |state: AgreedState| json!(state).as_str().expect("a name").to_string();
    let mut in_code = Vec::new();
    for from in states {
        for event in events {
            let to = next(from, event);
            assert!(
                to != Some(WaitingMe) || from == WaitingMe,
                "nobody sends waiting_me yet"
            );
            if let Some(to) = to.filter(|_| from != WaitingMe) {
                in_code.push(format!("{} | {event:?} | {}", name(from), name(to)));
            }
        }
    }
    let mut in_readme = Vec::new();
    for row in include_str!("../README.md")
        .lines()
        .filter(|row| row.starts_with("| `"))
    {
        let cells: Vec<String> = row
            .split('|')
            .map(|cell| cell.trim().replace('`', ""))
            .collect();
        let [_, froms, events, _, to, _] = &cells[..] else {
            continue;
        };
        for from in froms.split(", ") {
            for event in events.split(", ") {
                let to = if to == "the same" { from } else { to };
                in_readme.push(format!("{from} | {event} | {to}"));
            }
        }
    }
    in_code.sort();
    in_readme.sort();
    assert_eq!(in_code, in_readme);
}

#[test]
fn the_words_are_those_of_finished_calls() {
    let path = concat!(
        env!("CARGO_MANIFEST_DIR"),
        "/../../web/resources/madad/facts/words.json"
    );
    let Ok(text) = std::fs::read_to_string(path) else {
        return;
    };
    let of_calls: Value = serde_json::from_str(&text).expect("words.json of the web");
    let ours: Value = serde_json::from_str(include_str!("../data/words.json")).expect("words.json");
    assert!(
        ours == of_calls,
        "copy web/resources/madad/facts/words.json to services/madad-agreed/data/"
    );
}

/// The table of finished calls grows by itself, and there "great" may be a yes. Here nobody may agree to a price with it.
#[test]
fn each_word_that_makes_a_yes_was_looked_at() {
    let table: Value = serde_json::from_str(include_str!("../data/words.json")).expect("words");
    let live: Value = serde_json::from_str(include_str!("../data/live.json")).expect("live.json");
    for (list, langs) in live["looked_at"].as_object().expect("looked_at") {
        for (lang, seen) in langs.as_object().expect("languages") {
            let words = table["lists"][list][lang].as_array();
            let words: Vec<&str> = words
                .into_iter()
                .flatten()
                .filter_map(Value::as_str)
                .collect();
            let letters: usize = words.iter().map(|word| word.chars().count()).sum();
            assert_eq!(
                *seen,
                serde_json::json!([words.len(), letters]),
                "{list}, {lang}: look at its new words, see `about` in data/live.json"
            );
        }
    }
    // A word that is left out must be one of the table, or a slip lets it in.
    for (list, langs) in live["leave_out"].as_object().expect("leave_out") {
        for (lang, words) in langs.as_object().expect("languages") {
            let of_table = table["lists"][list][lang].as_array().expect("the list");
            for word in words.as_array().expect("words") {
                assert!(of_table.contains(word), "{list}, {lang}: {word}");
            }
        }
    }
}

#[test]
fn two_calls_at_once_know_nothing_of_each_other() {
    let (mut a, mut b) = (Call::new("en"), Call::with_file("en", Some("p_sara")));
    a.them(PRICE);
    b.them("The website is 4,000 riyals.");
    a.act(|deals, now| deals.read_back(now));
    b.act(|deals, now| deals.read_back(now));
    a.me(PRICE);
    b.them(YES);
    assert!(a.state_now() == AgreedState::WaitingThem && b.state_now() == AgreedState::ReadingBack);
    b.me("The website is 4,000 riyals.");
    a.them(YES);
    assert!(a.state_now() == AgreedState::Agreed && b.state_now() == AgreedState::WaitingThem);
    assert!(a.deal("t-website") == Some(5_000.0) && b.deal("t-website").is_none());
}

#[test]
fn another_file_takes_everything_away() {
    for then in [Some("p_sara"), None] {
        let mut call = Call::new("en");
        agree(&mut call);
        let old_pick = call.deals.pick();
        let before = call.seen.deals.len();
        call.state.file_id = then.map(str::to_string);
        call.tell_state();
        assert!(call.state_now() == AgreedState::None && call.seen.green.is_none());
        call.act(|deals, now| deals.read_back(now));
        assert!(
            call.seen.nothing + call.seen.whose == 1,
            "something of the old file could be read back"
        );
        // What the checks still give out for the old file is dropped.
        let late = said("them-1", topic("t-website"), riyals(5_000));
        call.act(|deals, now| deals.said(now, old_pick, vec![late]));
        let known = FilePoint {
            topic: topic("t-website"),
            version: 1,
            deal: None,
            offer: None,
        };
        call.act(|deals, now| deals.file(now, old_pick, vec![known]));
        call.them(YES);
        call.them("First payment is 50 percent.");
        assert!(call.offer("t-first-payment") == Some(50.0));
        let text = sent(&call, before);
        for old in ["ag-1\"", "Website", "5000", "p_james"] {
            assert!(!text.contains(old), "{old} came out for another file");
        }
    }
}

#[test]
fn another_file_in_the_middle_of_a_read_back() {
    let mut call = Call::new("en");
    call.read_out(PRICE);
    call.state.file_id = Some("p_sara".to_string());
    call.tell_state();
    call.them(YES);
    assert!(call.state_now() == AgreedState::None && call.seen.cards.is_empty());
}

#[test]
fn without_a_file_it_fills_but_asks_whose_call_it_is() {
    let mut call = Call::with_file("en", None);
    call.them(PRICE);
    assert!(call.offer("t-website") == Some(5_000.0));
    call.act(|deals, now| deals.read_back(now));
    assert!(call.seen.whose == 1 && call.state_now() == AgreedState::Draft);
    call.me(PRICE);
    call.them(YES);
    assert!(call.state_now() == AgreedState::Draft);
}

#[test]
fn the_first_file_of_a_call_keeps_the_points() {
    let mut call = Call::with_file("en", None);
    call.them(PRICE);
    call.state.file_id = Some("p_james".to_string());
    call.tell_state();
    let now = call.seen.now().expect("a deal");
    assert!(now.file_id.as_deref() == Some("p_james") && call.offer("t-website") == Some(5_000.0));
    call.act(|deals, now| deals.read_back(now));
    call.me(PRICE);
    call.them(YES);
    assert!(call.state_now() == AgreedState::Agreed);
}

/// Before the file was picked the topic had an id of the call. The file knows it under its own.
#[test]
fn a_topic_of_the_call_becomes_the_one_of_the_file() {
    let mut call = Call::with_file("en", None);
    let give = |call: &mut Call, id: &str, side, text: &str| {
        let at = [call.ms + 500, call.ms + 2_500];
        let mut line = line(id, side, at, text, "en", WELL);
        // These lines have no value for the simple checks of this test: the news is given by hand.
        line.facts.retain(|fact| fact.kind == "yesno");
        call.give(line);
    };
    give(
        &mut call,
        "them-1",
        Side::Them,
        "Five thousand for the website.",
    );
    let pick = call.deals.pick();
    call.act(|deals, now| {
        deals.said(
            now,
            pick,
            vec![said(
                "them-1",
                named("c-1", "The website"),
                text_value("Included"),
            )],
        )
    });
    call.state.file_id = Some("p_james".to_string());
    call.tell_state();
    give(
        &mut call,
        "them-2",
        Side::Them,
        "The app has its own price.",
    );
    let pick = call.deals.pick();
    let news = said(
        "them-2",
        named("t-website", "the WEBSITE"),
        text_value("Separate price"),
    );
    call.act(|deals, now| deals.said(now, pick, vec![news]));
    let now = call.seen.now().expect("a deal");
    assert!(
        now.items.len() == 1 && now.items[0].id == "ag-1" && now.items[0].topic.id == "t-website"
    );
    // What was said before still counts: without the new line the old value is there again.
    call.gone("them-2");
    let now = call.seen.now().expect("a deal");
    let offer = now.items[0].offer.as_ref().expect("the first value");
    assert!(offer.value == text_value("Included") && now.items[0].topic.id == "t-website");
}

#[test]
fn two_topics_of_the_file_are_never_one() {
    let mut call = Call::new("en");
    let point = |topic: Topic| FilePoint {
        topic,
        version: 0,
        deal: None,
        offer: None,
    };
    call.file(vec![
        point(named("t-1", "Website")),
        point(named("t-2", "Website")),
    ]);
    let ids = |call: &Call| -> Vec<String> {
        call.seen
            .now()
            .into_iter()
            .flat_map(|deal| &deal.items)
            .map(|item| item.topic.id.clone())
            .collect()
    };
    assert_eq!(ids(&call), ["t-1", "t-2"]);
    call.them(PRICE);
    let pick = call.deals.pick();
    let news = vec![
        said("them-1", named("t-3", "Website"), text_value("Included")),
        said("them-1", named("c-1", "Website"), text_value("Included")),
        said("them-1", named("c-2", "Website"), text_value("Included")),
    ];
    call.act(|deals, now| deals.said(now, pick, news));
    // The point of `PRICE` has the topic "t-website".
    assert_eq!(ids(&call), ["t-1", "t-2", "t-website", "t-3", "c-1", "c-2"]);
}

#[test]
fn a_point_without_a_clear_value_stays_out() {
    let mut call = Call::new("en");
    let point = |topic: Topic| FilePoint {
        topic,
        version: 0,
        deal: None,
        offer: None,
    };
    call.file(vec![point(topic("t-go-live"))]);
    call.act(|deals, now| deals.read_back(now));
    assert!(call.seen.nothing == 1 && call.state_now() == AgreedState::Draft);
    call.them(PRICE);
    call.act(|deals, now| deals.read_back(now));
    let (points, left_out) = call.seen.read_backs.last().expect("a read back");
    let value = |worth: &Worth| worth.value.as_ref().and_then(Value::as_f64);
    assert!(points.len() == 1 && points[0].0 == "ag-2" && value(&points[0].1) == Some(5_000.0));
    assert_eq!(left_out, &["ag-1"]);
    call.me(PRICE);
    call.them(YES);
    assert!(
        call.state_now() == AgreedState::Agreed
            && call.seen.now().is_some_and(|deal| deal.items.len() == 2)
    );
}

/// "The app is separate" has no number: its words must be read aloud with the topic.
#[test]
fn words_are_read_back_too() {
    for (reading, taken) in [
        ("The mobile app is separate.", true),
        ("The mobile app is included.", false),
        ("The website is separate.", false),
        ("It is separate.", false),
    ] {
        let mut call = Call::new("en");
        call.them("The mobile app has its own price.");
        let pick = call.deals.pick();
        let news = vec![said("them-1", topic("t-app"), text_value("Separate price"))];
        call.act(|deals, now| deals.said(now, pick, news));
        call.act(|deals, now| deals.read_back(now));
        call.me(reading);
        assert_eq!(
            call.state_now() == AgreedState::WaitingThem,
            taken,
            "{reading}"
        );
        call.them(YES);
        assert_eq!(call.state_now() == AgreedState::Agreed, taken, "{reading}");
    }
}

/// "Included in the care plan" is more than "included", so the short word does not read it aloud.
#[test]
fn a_value_with_more_words_needs_all_of_them() {
    let plan: Worth = from(json!({"kind": "text", "names": {
        "en": "Included in the care plan", "ar": "ضمن الصيانة", "ur": "دیکھ بھال میں شامل"}}));
    for (reading, taken) in [
        ("The mobile app is included.", false),
        ("The mobile app is included in the care plan.", true),
    ] {
        let mut call = Call::new("en");
        call.them("The mobile app comes with the care plan.");
        let pick = call.deals.pick();
        let news = vec![said("them-1", topic("t-app"), plan.clone())];
        call.act(|deals, now| deals.said(now, pick, news));
        call.act(|deals, now| deals.read_back(now));
        assert!(call.state_now() == AgreedState::ReadingBack);
        call.me(reading);
        assert_eq!(
            call.state_now() == AgreedState::WaitingThem,
            taken,
            "{reading}"
        );
    }
}

#[test]
fn a_price_per_month_is_read_with_its_month() {
    let mut value = riyals(500);
    value.per = Some("month".to_string());
    for (reading, taken) in [
        ("The care plan is 500 riyals.", false),
        ("The care plan is 500 riyals per month.", true),
    ] {
        let mut call = Call::new("en");
        call.them("The care plan is 500 riyals per month.");
        let fact = &call.lines["them-1"].facts;
        let fact_id = fact
            .iter()
            .find(|fact| fact.kind == "amount")
            .map(|fact| fact.id.clone());
        let News::Said(mut news) = said("them-1", topic("t-care"), value.clone()) else {
            return;
        };
        news.fact_id = fact_id;
        let pick = call.deals.pick();
        call.act(|deals, now| deals.said(now, pick, vec![News::Said(news)]));
        call.act(|deals, now| deals.read_back(now));
        call.me(reading);
        assert_eq!(
            call.state_now() == AgreedState::WaitingThem,
            taken,
            "{reading}"
        );
    }
}

/// "The plan is" is what people say who are not sure. In "the care plan is" it is the end of a name.
#[test]
fn a_name_with_a_word_of_doubt_in_it_is_no_doubt() {
    let after = |lines: &[&str], reading: &str| {
        let mut call = Call::new("en");
        call.them("The care plan is 500 riyals.");
        call.act(|deals, now| deals.read_back(now));
        assert!(call.state_now() == AgreedState::ReadingBack);
        call.me(reading);
        for line in lines {
            call.them(line);
        }
        call.state_now()
    };
    let read = "So the care plan is 500 riyals.";
    assert!(after(&[], read) == AgreedState::WaitingThem);
    assert!(after(&["Yes, that works."], read) == AgreedState::Agreed);
    for reading in [
        "The plan is 500 riyals for the care plan.",
        "Maybe the care plan is 500 riyals.",
    ] {
        assert!(after(&[], reading) == AgreedState::ReadingBack, "{reading}");
    }
}

/// Nothing in "Sounds good to me" makes a fact, so no two ears can agree on one. Then the words of both decide.
#[test]
fn a_yes_without_a_fact_needs_the_words_of_both_ears() {
    let ears: [(Option<&str>, u32, bool); 6] = [
        (Some("Sounds good to me."), 2, true),
        (Some("That's fine with me."), 2, true),
        (Some("Sounds good to me, but not now."), 2, false),
        (Some("Hmm."), 2, false),
        (None, 2, false),
        (Some("Sounds good to me."), 1, false),
    ];
    for (wrote, count, taken) in ears {
        let mut call = Call::new("en");
        call.them(PRICE);
        call.act(|deals, now| deals.read_back(now));
        call.me(PRICE);
        assert!(call.state_now() == AgreedState::WaitingThem);
        let at = [call.ms + 500, call.ms + 2_500];
        let mut yes = line("them-9", Side::Them, at, "Sounds good to me.", "en", WELL);
        yes.facts.clear();
        yes.ears = count;
        yes.ear2 = Some(from(json!({"ms": 700, "agrees": true, "text": wrote})));
        call.give(yes);
        let is_agreed = call.state_now() == AgreedState::Agreed;
        assert_eq!(is_agreed, taken, "{wrote:?}, {count} ears");
    }
}

/// The screen shows the words of one ear. What the other one wrote behind the yes counts as well.
#[test]
fn both_ears_count_behind_a_yes() {
    for (wrote, stands) in [("Thank you so much.", true), ("That is too much.", false), ("Thank you, but the app is free.", false)] {
        let mut call = Call::new("en");
        agree(&mut call);
        let from = call.ms + 600;
        let mut next = line("them-9", Side::Them, [from, from + 1_000], "Thank you.", "en", WELL);
        next.ear2 = Some(common::from(json!({"ms": 700, "agrees": stands, "text": wrote})));
        call.give(next);
        assert_eq!(call.deal("t-website").is_some(), stands, "{wrote}");
    }
}

/// "Per month" belongs to the price that it stands beside.
#[test]
fn a_month_that_belongs_to_the_price_before_it() {
    let monthly = json!({"kind": "amount", "value": 500, "unit": "SAR", "per": "month"});
    let mut call = Call::new("en");
    let id = call.them("The app is 500 riyals a month, and the website is 5,000 riyals.");
    let pick = call.deals.pick();
    let news = vec![
        said(&id, topic("t-website"), riyals(5_000)),
        said(&id, topic("t-app"), from(monthly)),
    ];
    let news = [vec![News::Unsaid(id.clone())], news].concat();
    call.act(|deals, now| deals.said(now, pick, news));
    call.act(|deals, now| deals.read_back(now));
    assert_eq!(call.seen.read_backs[0].0.len(), 2);
    call.me("The mobile app is 500 riyals a month, and the website is 5,000 riyals.");
    assert!(call.state_now() == AgreedState::WaitingThem);
}

/// "From 14 January per month it is 5,000" is no reading of a day and of 5,000 paid once.
#[test]
fn a_month_between_a_day_and_a_price() {
    for (lang, read, taken) in [
        ("en", "From 14 January the website is 5,000 riyals.", true),
        ("en", "From 14 January per month the website is 5,000 riyals.", false),
        ("ar", "من 14 يناير شهريا الموقع 5000 ريال.", false),
        ("ur", "14 جنوری ہر مہینے ویب سائٹ 5000 ریال ہے۔", false),
        ("ur-Latn", "14 January har mahine website 5000 riyal hai.", false),
    ] {
        let mut call = Call::new(lang);
        let id = call.them("From 14 January the website is 5,000 riyals.");
        let pick = call.deals.pick();
        let day = from(json!({"kind": "date", "value": {"day": 14, "month": 1}}));
        let news = vec![
            News::Unsaid(id.clone()),
            said(&id, topic("t-website"), riyals(5_000)),
            said(&id, named("t-start", "Start"), day),
        ];
        call.act(|deals, now| deals.said(now, pick, news));
        call.act(|deals, now| deals.read_back(now));
        assert_eq!(call.seen.read_backs[0].0.len(), 2);
        call.me(read);
        assert_eq!(call.state_now() == AgreedState::WaitingThem, taken, "{read}");
    }
}

/// A point is read back and agreed, then our user asks something and they say no. Tells whether the deal still stands.
fn no_behind(lang: &str, name: &str, aloud: &str, question: &str, no: &str) -> bool {
    let mut call = Call::new(lang);
    let id = call.them(aloud);
    let pick = call.deals.pick();
    let news = vec![News::Unsaid(id.clone()), said(&id, named("t-one", name), riyals(300))];
    call.act(|deals, now| deals.said(now, pick, news));
    call.act(|deals, now| deals.read_back(now));
    call.me(aloud);
    call.them(YES);
    assert_eq!(call.deal("t-one"), Some(300.0), "{name}: {aloud}");
    call.ms += 5_000;
    call.me(question);
    call.them(no);
    call.deal("t-one").is_some()
}

/// "Do you need the hosting?" is a question about the deal when the deal has a hosting, whatever it is called there.
#[test]
fn a_thing_of_the_deal_is_no_other_thing() {
    let price = "It is 300 riyals.";
    for (lang, name, aloud, question, no, stays) in [
        ("en", "Logo", price, "Do you need the hosting?", "No.", true),
        ("en", "Web hosting", price, "Do you need the hosting?", "No.", false),
        ("en", "Hosting and domain", price, "Do you want a domain?", "No.", false),
        ("en", "Logo", "It is 300 riyals with the hosting.", "Do you need the hosting?", "No.", false),
        ("en", "Web hosting", price, "Do you have any other questions?", "No.", true),
        ("en", "Web hosting", price, "Any questions about the web hosting?", "No.", true),
        ("ar", "Hosting", price, "تحتاج استضافة؟", "لا.", false),
        ("ur", "Hosting", price, "کیا آپ کو ہوسٹنگ چاہیے؟", "نہیں۔", false),
    ] {
        assert_eq!(no_behind(lang, name, aloud, question, no), stays, "{name}: {aloud} {question}");
    }
}

/// Another point of the call is something else, unless it sounds like one of the deal.
#[test]
fn a_no_to_another_point_of_the_call_changes_nothing() {
    for (name, question, stays) in [
        ("Mobile app", "Do you want the mobile app too?", true),
        ("Mobile app", "Do you want the logo too?", false),
        ("Website colours", "Do you want the website colours too?", false),
        ("Mobile app", "Do you want the website too?", false),
    ] {
        let mut call = Call::new("en");
        agree(&mut call);
        call.ms += 5_000;
        let id = call.them("It is 2,000 riyals.");
        let pick = call.deals.pick();
        let news = vec![News::Unsaid(id.clone()), said(&id, named("t-other", name), riyals(2_000))];
        call.act(|deals, now| deals.said(now, pick, news));
        call.me(question);
        call.them("No.");
        assert_eq!(call.deal("t-website").is_some(), stays, "{question}");
    }
}

/// With two agreements a "no" takes back the one that the question names, and the last one when nobody can tell.
#[test]
fn a_no_takes_back_the_agreement_that_the_question_names() {
    for (question, website, app) in [
        ("Do you still want the website?", false, true),
        ("Do you still want the mobile app?", true, false),
        ("Is the website still okay for you?", false, false),
        ("Do you want to move forward?", true, false),
        ("Do you need a receipt?", true, true),
    ] {
        let mut call = Call::new("en");
        for (id, line, price) in [
            ("t-website", "The website is 5,000 riyals.", 5_000),
            ("t-app", "The mobile app is 2,000 riyals.", 2_000),
        ] {
            let line_id = call.them(line);
            let pick = call.deals.pick();
            let news = vec![News::Unsaid(line_id.clone()), said(&line_id, topic(id), riyals(price))];
            call.act(|deals, now| deals.said(now, pick, news));
            call.act(|deals, now| deals.read_back(now));
            call.me(line);
            call.them(YES);
            call.ms += 5_000;
        }
        assert!(call.deal("t-website").is_some() && call.deal("t-app").is_some());
        call.me(question);
        call.them("No.");
        assert_eq!(call.deal("t-website").is_some(), website, "website: {question}");
        assert_eq!(call.deal("t-app").is_some(), app, "app: {question}");
    }
}

/// Nobody can say forty prices in one yes, and nobody may stop the call with them.
#[test]
fn a_long_line_is_read_fast_and_too_many_values_are_no_yes() {
    for (count, taken) in [(3, true), (40, false)] {
        let mut call = Call::new("en");
        call.read_out(PRICE);
        call.them(&format!("Yes, {}.", vec!["5,000 riyals"; count].join(", ")));
        assert_eq!(call.state_now() == AgreedState::Agreed, taken, "{count} prices");
    }
    let lines = [
        ("5,000 riyals ", 60),
        ("5,000 riyals ", 1_000),
        ("the website ", 1_000),
        ("5,000 riyals for the website, ", 500),
        ("yes ", 2_000),
        ("the ", 2_000),
        ("no ", 2_000),
    ];
    for (words, count) in lines {
        let mut call = Call::new("en");
        call.read_out(PRICE);
        let at = [call.ms + 500, call.ms + 2_500];
        let long = line("them-9", Side::Them, at, &format!("Yes, {}", words.repeat(count)), "en", WELL);
        let begin = Instant::now();
        call.act(|deals, now| deals.line(now, &long));
        let took = begin.elapsed();
        assert!(took < Duration::from_secs(1), "{count} times {words:?} took {took:?}");
    }
}

/// One fact of a line can be in doubt while the others are clear.
#[test]
fn a_not_or_a_yes_in_doubt_stops_the_value_beside_it() {
    for (kind, value) in [("not", "not"), ("yesno", "yes")] {
        let doubt = |id: &str, side, at| {
            let mut line = line(id, side, at, PRICE, "en", WELL);
            let mut fact = line.facts[0].clone();
            (fact.id, fact.kind, fact.state) = (format!("{id}/x"), kind.into(), State::Unsure);
            fact.value = Some(json!(value));
            line.facts.push(fact);
            line
        };
        let mut call = Call::new("en");
        call.give(doubt("them-1", Side::Them, [2_000, 4_000]));
        assert!(call.state_now() == AgreedState::None, "{kind}");
        let at = [call.ms + 500, call.ms + 2_500];
        call.give(line("them-2", Side::Them, at, PRICE, "en", WELL));
        call.act(|deals, now| deals.read_back(now));
        call.give(doubt("me-1", Side::Me, [call.ms + 500, call.ms + 2_500]));
        assert!(call.state_now() == AgreedState::ReadingBack, "{kind}");
    }
}

/// The checks speak a moment after the line. Until then nothing stands on words that nobody says any more.
#[test]
fn a_deal_goes_with_its_words_before_the_checks_speak() {
    for (text, state) in [
        ("The website is 9,000 riyals.", State::Clear),
        (PRICE, State::Unsure),
    ] {
        let mut call = Call::new("en");
        agree(&mut call);
        let before = &call.lines["them-1"];
        let at = [before.start_ms, before.end_ms.unwrap_or_default()];
        let mut line = line("them-1", Side::Them, at, text, "en", WELL);
        line.rev = 2;
        for fact in &mut line.facts {
            fact.state = state;
        }
        call.act(|deals, now| deals.line(now, &line));
        assert!(
            call.deal("t-website").is_none() && call.seen.green.is_none(),
            "{text}"
        );
    }
}

#[test]
fn only_an_agreement_has_a_date() {
    let mut call = Call::new("en");
    agree(&mut call);
    let date = |call: &Call| call.seen.now().and_then(|deal| deal.agreed_at.clone());
    assert!(date(&call).is_some());
    call.ms += 10_000;
    call.them("The website should be 4,000 riyals.");
    assert!(call.state_now() == AgreedState::Draft && date(&call).is_none());
}

#[test]
fn a_value_that_is_marked_as_rough_is_not_read() {
    let mut call = Call::new("en");
    call.them(PRICE);
    call.act(|deals, now| deals.read_back(now));
    let mut reading = line(
        "me-1",
        Side::Me,
        [call.ms + 500, call.ms + 2_500],
        PRICE,
        "en",
        WELL,
    );
    for fact in &mut reading.facts {
        fact.soft = true;
    }
    call.give(reading);
    assert!(call.state_now() == AgreedState::ReadingBack);
}

#[test]
fn a_value_in_a_line_that_still_moves_is_none() {
    let mut call = Call::new("en");
    let mut moving = line("them-1", Side::Them, [2_000, 4_000], PRICE, "en", WELL);
    moving.state = State::Moving;
    let fact_id = moving
        .facts
        .iter()
        .find(|fact| fact.kind == "amount")
        .map(|f| f.id.clone());
    call.give(moving);
    let News::Said(mut news) = said("them-1", topic("t-website"), riyals(5_000)) else {
        return;
    };
    news.fact_id = fact_id;
    let pick = call.deals.pick();
    call.act(|deals, now| deals.said(now, pick, vec![News::Said(news)]));
    assert!(call.state_now() == AgreedState::None);
}

#[test]
fn a_value_of_the_other_side_than_its_line_is_none() {
    let mut call = Call::new("en");
    call.them("The mobile app comes with it.");
    let pick = call.deals.pick();
    let News::Said(mut wrong) = said("them-1", topic("t-app"), text_value("Included")) else {
        return;
    };
    wrong.side = Side::Me;
    call.act(|deals, now| deals.said(now, pick, vec![News::Said(wrong)]));
    assert!(call.state_now() == AgreedState::None);
}

#[test]
fn the_version_grows_with_every_agreement() {
    let mut call = Call::new("en");
    agree(&mut call);
    call.ms += 10_000;
    call.read_out("The website is 4,000 riyals.");
    let item = call.item("t-website").expect("the point");
    assert!(item.version == 1 && call.deal("t-website") == Some(5_000.0));
    let id = call.them(YES);
    let item = call.item("t-website").expect("the point");
    assert!(
        item.version == 2 && call.deal("t-website") == Some(4_000.0) && call.seen.cards.len() == 2
    );
    // Without the second yes the first agreement stands again. A reader drops what has a lower version, so it stays.
    call.gone(&id);
    let item = call.item("t-website").expect("the point");
    assert!(
        item.version == 2
            && call.deal("t-website") == Some(5_000.0)
            && call.offer("t-website") == Some(4_000.0)
    );
    assert!(call.state_now() == AgreedState::Draft);
}

#[test]
fn a_yes_by_hand_says_whose_it_is() {
    let theirs = by_hand(Side::Them, "2027-01-05T10:00:00+03:00");
    assert!(said_by(&theirs) == Some(Side::Them) && matches!(theirs, Proof::User { .. }));
    assert!(said_by(&by_hand(Side::Me, "")) == Some(Side::Me));
    assert!(
        said_by(&from(
            json!({"kind": "user", "text": "Something else", "at": ""})
        ))
        .is_none()
    );
}

/// A price without a "per" is paid once.
#[test]
fn the_same_price_every_month_is_another_offer() {
    let mut monthly = riyals(5_000);
    monthly.per = Some("month".to_string());
    let mut call = Call::new("en");
    agree(&mut call);
    let id = call.says(Side::Them, 20_000, "So it is 5,000 riyals every month for the website.");
    let pick = call.deals.pick();
    call.act(|deals, now| deals.said(now, pick, vec![said(&id, topic("t-website"), monthly.clone())]));
    assert!(call.state_now() == AgreedState::Draft && call.seen.green.is_none());

    // The other way round it is only short for it.
    let mut call = Call::new("en");
    let id = call.them("The website is 5,000 riyals every month.");
    call.act(|deals, now| deals.said(now, pick, vec![said(&id, topic("t-website"), monthly)]));
    call.act(|deals, now| deals.read_back(now));
    call.me("The website is 5,000 riyals every month.");
    call.them("Yes, 5,000 a month.");
    assert!(call.state_now() == AgreedState::Agreed);
    call.says(Side::Me, 20_000, "Great, 5,000 riyals for the website.");
    assert!(call.state_now() == AgreedState::Agreed);
}

fn paper(price: u32) -> FilePoint {
    let quote = format!("The website is {price}.");
    from(json!({"topic": topic("t-website"), "offer": {"value": riyals(price), "by": "me", "state": "proposed", "proof": [{
        "kind": "call", "recording_id": "r_1", "start_ms": 1000, "end_ms": 3000, "said_by": "me", "quote": quote,
        "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]}}))
}

/// The file comes again for the same person, and its price is another one now.
#[test]
fn a_file_that_comes_again_with_another_price() {
    for is_agreed in [false, true] {
        let mut call = Call::new("en");
        call.file(vec![paper(5_000)]);
        call.act(|deals, now| deals.read_back(now));
        call.me(PRICE);
        if is_agreed {
            call.them(YES);
            assert!(call.state_now() == AgreedState::Agreed);
        }
        call.file(vec![paper(5_000)]);
        let same = if is_agreed { AgreedState::Agreed } else { AgreedState::WaitingThem };
        assert!(call.state_now() == same);
        call.file(vec![paper(4_000)]);
        assert!(call.state_now() == AgreedState::Draft && call.seen.green.is_none());
        call.them(YES);
        assert!(call.state_now() == AgreedState::Draft && call.deal("t-website").is_none());
    }
}

/// The ears take their time with the yes, and before they are done it is taken back. Nobody may see "agreed" for a moment.
#[test]
fn a_yes_that_was_taken_back_before_the_check_is_never_shown() {
    for (next, wanted) in [("Thank you.", AgreedState::Agreed), ("Sorry, I take that back.", AgreedState::Draft)] {
        let mut call = Call::new("en");
        call.read_out(PRICE);
        let from = call.ms + 600;
        call.give(line("them-9", Side::Them, [from, from + 1_500], YES, "en", Hearing { state: State::Checking, ears: 1 }));
        call.says(Side::Them, 5_000, next);
        let before = call.seen.deals.len();
        let yes = Line { rev: 2, ..line("them-9", Side::Them, [from, from + 1_500], YES, "en", WELL) };
        call.give(yes);
        assert!(call.state_now() == wanted, "{next}");
        let is_shown = call.seen.deals[before..].iter().any(|deal| deal.state == AgreedState::Agreed);
        assert_eq!((is_shown, call.seen.cards.len()), (wanted == AgreedState::Agreed, usize::from(is_shown)), "{next}");
    }
}

/// A yes comes from the sound.
#[test]
fn a_yes_without_a_sound_is_none() {
    for (without, wanted) in [("nothing", AgreedState::Agreed), ("line", AgreedState::WaitingThem), ("fact", AgreedState::WaitingThem)] {
        let mut call = Call::new("en");
        call.read_out(PRICE);
        let from = call.ms + 600;
        let mut yes = line("them-9", Side::Them, [from, from + 1_500], YES, "en", WELL);
        match without {
            "line" => yes.end_ms = Some(from),
            "fact" => yes.facts.iter_mut().for_each(|fact| fact.sound = None),
            _ => {}
        }
        call.give(yes);
        assert!(call.state_now() == wanted, "{without}");
    }
}

/// While they still speak, the words that may still change say nothing yet.
#[test]
fn only_stable_words_count_while_they_speak() {
    for (stable, wanted) in [(Some(9), AgreedState::Agreed), (None, AgreedState::Draft)] {
        let mut call = Call::new("en");
        agree(&mut call);
        let from = call.ms + 300;
        let mut next = line("them-9", Side::Them, [from, from + 900], "Thank you, the app", "en", WELL);
        (next.state, next.end_ms, next.shown.stable) = (State::Moving, None, stable);
        next.facts.clear();
        call.give(next);
        assert!(call.state_now() == wanted);
    }
}

/// Only a tap says that our user read the price, and the checks say late that another value was named before it.
#[test]
fn what_was_said_before_a_tap_counts_when_it_comes_late() {
    let mut call = Call::new("en");
    call.them(PRICE);
    call.act(|deals, now| deals.read_back(now));
    let id = call.them("We leave out the website, it is cancelled.");
    call.act(|deals, now| deals.i_said_it(now));
    call.them(YES);
    assert!(call.state_now() == AgreedState::Agreed);
    let pick = call.deals.pick();
    call.act(|deals, now| deals.said(now, pick, vec![said(&id, topic("t-website"), text_value("Cancelled"))]));
    assert!(call.state_now() == AgreedState::Draft && call.deal("t-website").is_none());
}

#[test]
fn odd_input_never_stops_a_call() {
    let texts = [
        "",
        " ",
        "?",
        "Yes",
        "\u{200f}۔۔۔",
        "5,000,000,000,000,000,000,000 riyals",
        "👍🏽 yes 👍🏽",
        "نَعَم",
    ];
    let mut call = Call::new("en");
    call.them(PRICE);
    call.act(|deals, now| deals.read_back(now));
    for (n, text) in texts.into_iter().cycle().take(64).enumerate() {
        let n = n as u64;
        let at = [[5, 3], [u64::MAX - 1, u64::MAX], [0, 0], [4_000, u64::MAX]][(n % 4) as usize];
        let side = [Side::Me, Side::Them, Side::Both][(n % 3) as usize];
        let mut line = line(&format!("odd-{n}"), side, [1, 2], text, "", WELL);
        (line.start_ms, line.end_ms) = (at[0], (!n.is_multiple_of(5)).then_some(at[1]));
        line.lang = [None, Some("xx".to_string()), Some(String::new())][(n % 3) as usize].clone();
        for (k, fact) in line.facts.iter_mut().enumerate() {
            fact.in_shown = [[9, 2], [0, 9_999], [1, 1]][(k + n as usize) % 3];
            fact.sound = Some([[7, 1], [0, u64::MAX]][k % 2]);
            fact.value = [None, Some(json!({"day": -1, "month": 99})), Some(json!([]))]
                [(k + n as usize) % 3]
                .clone();
        }
        let id = line.id.clone();
        call.act(|deals, now| deals.line(now, &line));
        let value: Worth = from(
            [
                json!({"kind": "date", "value": {"day": 31, "month": 2, "year": -4}}),
                json!({"kind": "text"}),
                json!({"kind": "amount"}),
                json!({"kind": "", "value": "x"}),
            ][(n % 4) as usize]
                .clone(),
        );
        let pick = call.deals.pick();
        call.act(|deals, now| {
            deals.said(
                now,
                pick,
                vec![said(&id, named("", ""), value), News::Unsaid("?".into())],
            )
        });
        call.ms = [0, u64::MAX, 9_000][(n % 3) as usize];
        for command in [
            Deals::read_back,
            Deals::i_said_it,
            Deals::they_said_yes,
            Deals::stop,
        ] {
            call.act(command);
        }
        call.act(|deals, now| deals.remove(now, "ag-99"));
        call.act(|deals, now| deals.line_gone(now, "nobody"));
    }
    assert!(call.seen.cards.is_empty());
}

/// Three hours of a call with ten topics. The computer does other things too, so each step counts with its best of nine.
#[test]
fn one_step_takes_less_than_a_millisecond() {
    let mut lines = Vec::new();
    for n in 0..3_000u64 {
        let (side, name) = if n % 2 == 0 {
            (Side::Them, "them")
        } else {
            (Side::Me, "me")
        };
        let text = match n % 10 {
            3 | 4 => format!("The website is {} riyals.", 4_000 + n),
            6 => YES.to_string(),
            _ => "We will send you the new pictures with the first page this week.".to_string(),
        };
        lines.push(line(
            &format!("{name}-{n}"),
            side,
            [n * 3_600, n * 3_600 + 2_000],
            &text,
            "en",
            WELL,
        ));
    }
    let run = || {
        let mut deals = Deals::new();
        let mut times = Vec::new();
        let mut agreed = 0;
        let mut step = |deals: &mut Deals, act: &mut dyn FnMut(&mut Deals) -> Vec<Out>| {
            let begin = Instant::now();
            let out = act(deals);
            times.push(begin.elapsed());
            agreed += out.iter().filter(|one| matches!(one, Out::Card(_))).count();
        };
        let wall = "2027-01-05T10:00:00+03:00";
        step(&mut deals, &mut |deals| {
            deals.state(Now { ms: 0, wall }, &call_state(Some("p_james")))
        });
        for (n, line) in lines.iter().enumerate() {
            let now = Now {
                ms: line.end_ms.unwrap_or(0),
                wall,
            };
            step(&mut deals, &mut |deals| deals.line(now, line));
            if let Some(fact) = line.facts.iter().find(|fact| fact.kind == "amount") {
                let value = from(json!({"kind": "amount", "value": fact.value, "unit": "SAR"}));
                let mut news = said(&line.id, topic(common::TOPICS[n / 10 % 5].0), value);
                if let News::Said(said) = &mut news {
                    said.fact_id = Some(fact.id.clone());
                }
                let pick = deals.pick();
                step(&mut deals, &mut |deals| {
                    deals.said(now, pick, vec![news.clone()])
                });
            }
            if n % 10 == 5 {
                step(&mut deals, &mut |deals| deals.read_back(now));
                step(&mut deals, &mut |deals| deals.i_said_it(now));
            }
        }
        (times, agreed)
    };
    let runs: Vec<(Vec<Duration>, usize)> = (0..9).map(|_| run()).collect();
    assert!(runs[0].1 > 50, "only {} agreements", runs[0].1);
    let best = |k: usize| runs.iter().map(|run| run.0[k]).min().expect("nine runs");
    let mut steps: Vec<(Duration, usize)> = (0..runs[0].0.len()).map(|k| (best(k), k)).collect();
    steps.sort();
    let slowest = steps[steps.len() - 1];
    assert!(
        slowest.0 < Duration::from_millis(1),
        "step {} took {:?}, half of all less than {:?}",
        slowest.1,
        slowest.0,
        steps[steps.len() / 2].0
    );
}
