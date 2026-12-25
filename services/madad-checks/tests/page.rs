//! The examples of docs/MADAD_PACK.md are read as they stand there: the pack, and the answer of the first look.

mod cases;
mod talk;

use madad_checks::{Checks, Look};
use serde_json::Value;
use talk::{asked, call, give_pack, line, state};

const PAGE: &str = include_str!("../../../docs/MADAD_PACK.md");

#[test]
fn the_example_of_the_page_gives_the_card_of_the_page() {
    let mut examples = PAGE.split("```json\n").skip(1).filter_map(|part| part.split("```").next()).map(|example| serde_json::from_str::<Value>(example).expect("the example is valid JSON"));
    let pack = examples.next().expect("a pack");
    let look = examples.find(|example| example.get("act").is_some()).expect("an answer of the first look");
    let mut checks = Checks::new();
    state(&mut checks, &call(pack["file_id"].as_str()), 0);
    give_pack(&mut checks, &pack);
    let (step, _) = checks.line(&line("them-5", 250_000, "So it’s four thousand for everything, the website and the app, right?"));
    let out = talk::json(checks.look(&asked(step), Look::new(look)));
    let cards: Vec<String> = out.iter().filter_map(|out| Some(&out.get("card")?["item"])).filter(|card| cases::is_of_a_deal(card)).map(cases::describe).collect();
    assert_eq!(cards, ["1 website: 5000 SAR > 4000 SAR for website + mobile-app"]);
}
