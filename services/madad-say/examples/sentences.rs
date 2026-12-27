//! Prints every ready sentence for the made-up cards in `tests/cards.json` and the read back of the deals in `tests/deals.json`, for the
//! native check. A line ends with "-" when the check would not let it through.
//!
//! `cargo run --example sentences` prints all three languages; `cargo run --example sentences ar` only the Arabic ones.

use std::collections::BTreeMap;

use madad_say::{Allowed, Card, Lang, Point, check, read_back, ready};

fn main() {
    let only = std::env::args().nth(1).and_then(|a| Lang::of(&a));
    let file: serde_json::Value = serde_json::from_str(include_str!("../tests/cards.json")).expect("tests/cards.json is valid");
    let today = file["today"].as_str().unwrap_or_default();
    let cards: BTreeMap<String, Card> = serde_json::from_value(file["cards"].clone()).expect("the cards have the shape of the contract");
    for (name, card) in &cards {
        println!("\n{name} (check {})", card.check);
        for lang in Lang::ALL.into_iter().filter(|l| only.is_none_or(|o| o == *l)) {
            for r in ready(card, lang, lang, today) {
                let passed = match check(&r.say, &Allowed::new(today).card(card), &[]) {
                    Ok(_) => String::new(),
                    Err(reason) => format!("   - {}", reason.as_str()),
                };
                println!("  {} {:<18} {}{passed}", lang.code(), r.key, r.say.text());
            }
        }
    }
    let file: serde_json::Value = serde_json::from_str(include_str!("../tests/deals.json")).expect("tests/deals.json is valid");
    let deals: BTreeMap<String, Vec<Point>> = serde_json::from_value(file["deals"].clone()).expect("the points have the shape of the contract");
    for (name, points) in &deals {
        println!("\nread back: {name}");
        for lang in Lang::ALL.into_iter().filter(|l| only.is_none_or(|o| o == *l)) {
            let back = read_back(points, lang, lang, today, &[]);
            println!("  {} {}", lang.code(), back.say.as_ref().map_or("   - nothing can be said", |s| s.text()));
            back.left_out.iter().for_each(|l| println!("     - left out: {} {:?}", l.item_id, l.why));
        }
    }
}
