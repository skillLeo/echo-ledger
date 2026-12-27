//! Nothing of one file ever reaches a card of another one, whatever comes late.

mod talk;

use std::collections::HashSet;

use madad_checks::{Checks, Look, LookId};
use serde_json::{Value, json};
use talk::{answer, asked, call, give_pack, line, pack, state};

/// The user goes from file to file while five questions about the last lines are still on their way. Each file has its own deal.
#[test]
fn two_hundred_changes_of_the_file() {
    let mut checks = Checks::new().with_extra_work();
    let mut waiting: Vec<(LookId, Value)> = Vec::new();
    let mut cards = HashSet::new();
    for turn in 0..200_u32 {
        let file_id = format!("p_{}", turn % 3);
        let deal = 5_000 + 1_000 * (turn % 3);
        state(&mut checks, &call(Some(&file_id)), u64::from(turn) * 60_000);
        let mut pack = pack();
        (pack["file_id"], pack["version"], pack["topics"][0]["deal"]["value"]["value"]) = (json!(file_id), json!(turn + 1), json!(deal));
        // On some turns the answers of the old file come before the pack of the new one, on others behind it.
        let is_early = turn % 2 == 0;
        if !is_early {
            give_pack(&mut checks, &pack);
        }
        for (id, look) in waiting.drain(..) {
            assert!(checks.question(&id).is_none(), "turn {turn}: nobody is asked about another file");
            assert!(checks.look(&id, Look::new(look)).is_empty(), "turn {turn}: an answer for the file before");
        }
        if is_early {
            give_pack(&mut checks, &pack);
        }
        for i in 0..5_u32 {
            let n = turn * 5 + i + 1;
            let said = line(&format!("them-{n}"), u64::from(turn) * 60_000 + u64::from(i) * 4_000, "The website is 4,000 riyals.");
            let (step, out) = checks.line(&said);
            assert!(out.is_empty());
            waiting.push((asked(step), answer("offer", &[("f1", "t-website")])));
        }
        // On every fourth turn the user stays: then the answers count.
        if turn % 4 == 3 {
            for (id, look) in waiting.drain(..) {
                for out in talk::json(checks.look(&id, Look::new(look))) {
                    let Some(card) = out.get("card") else { continue };
                    let card = &card["item"];
                    if card["check"] != 1 {
                        continue;
                    }
                    assert_eq!((card["file_id"].as_str(), &card["vars"]["agreed"]["value"]), (Some(file_id.as_str()), &json!(deal)), "turn {turn}");
                    cards.insert(card["id"].as_str().expect("an id").to_string());
                }
            }
        }
    }
    assert_eq!(cards.len(), 50, "one card for each file that stayed open, and the same value brings no second one");
}
