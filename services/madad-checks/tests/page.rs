//! The examples of docs/MADAD_PACK.md are read as they stand there: the pack, and the answer of the first look.

mod cases;
mod talk;

use madad_checks::{Checks, Look, without_the_rule};
use madad_record::record::Card;
use serde_json::{Value, json};
use talk::{asked, call, give_pack, line, state};

const PAGE: &str = include_str!("../../../docs/MADAD_PACK.md");

#[test]
fn the_example_of_the_page_gives_the_card_of_the_page() {
    let mut examples = PAGE.split("```json\n").skip(1).filter_map(|part| part.split("```").next()).map(|example| serde_json::from_str::<Value>(example).expect("the example is valid JSON"));
    let pack = examples.next().expect("a pack");
    let look = examples.find(|example| example.get("act").is_some()).expect("an answer of the first look");
    let mut checks = Checks::new().with_extra_work();
    state(&mut checks, &call(pack["file_id"].as_str()), 0);
    give_pack(&mut checks, &pack);
    let (step, _) = checks.line(&line("them-5", 250_000, "So it’s four thousand for everything, the website and the app, right?"));
    let out = talk::json(checks.look(&asked(step), Look::new(look)));
    let cards: Vec<&Value> = out.iter().filter_map(|out| Some(&out.get("card")?["item"])).collect();
    // The page's file has a rule for the website too, and one number has one card: that of the rule, with the agreed price in it.
    assert_eq!(cards.iter().map(|card| (&card["check"], &card["vars"]["limit"]["value"])).collect::<Vec<_>>(), [(&json!(6), &json!(4_321))]);
    let price = without_the_rule(&serde_json::from_value::<Card>(cards[0].clone()).expect("a card")).expect("it names the agreed price");
    assert_eq!(cases::describe(&serde_json::to_value(price).expect("it can be sent")), "1 website: 5000 SAR > 4000 SAR for website + mobile-app");
}
