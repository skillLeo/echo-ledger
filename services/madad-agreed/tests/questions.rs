//! `data/questions.json`: the deal stands, our user asks this, and they say no. A question about something else keeps the
//! deal. Everything that may be about the deal takes it back: our user then asks once more.
mod common;

use common::Call;
use madad_record::record::AgreedState;
use serde::Deserialize;

const QUESTIONS: &str = include_str!("../data/questions.json");

#[derive(Deserialize)]
struct Row {
    lang: String,
    question: String,
    stays: bool,
}

/// The price in the words of the call, their yes and their no.
fn words(lang: &str) -> [&'static str; 3] {
    match lang {
        "ar" => ["الموقع بخمسة آلاف ريال.", "نعم، موافق.", "لا."],
        "ur" => ["ویب سائٹ پانچ ہزار ریال ہے۔", "جی ہاں، منظور ہے۔", "نہیں۔"],
        "ur-Latn" => ["Website paanch hazar riyal hai.", "Ji haan, manzoor hai.", "Nahi."],
        _ => ["The website is 5,000 riyals.", "Yes, agreed.", "No."],
    }
}

fn still_stands(row: &Row) -> bool {
    let [price, yes, no] = words(&row.lang);
    let mut call = Call::new(&row.lang);
    call.them(price);
    call.act(|deals, now| deals.read_back(now));
    call.me(price);
    call.them(yes);
    assert!(call.state_now() == AgreedState::Agreed, "{}", row.lang);
    call.ms += 5_000;
    call.me(&row.question);
    call.them(no);
    call.deal("t-website").is_some()
}

#[test]
fn a_no_to_a_question_about_the_deal_ends_it() {
    let rows: Vec<Row> = serde_json::from_str(QUESTIONS).expect("the questions");
    let wrong: Vec<String> = rows
        .iter()
        .filter(|row| still_stands(row) != row.stays)
        .map(|row| format!("{} stays: {} {}", row.lang, !row.stays, row.question))
        .collect();
    assert!(wrong.is_empty(), "{} of {} wrong:\n{}", wrong.len(), rows.len(), wrong.join("\n"));
}
