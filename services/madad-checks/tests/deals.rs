//! Every row of `data/cases.json`: which card comes, and above all when none comes.

mod cases;
mod talk;

use cases::{Rows, text};
use serde_json::Value;

/// One card too many is as wrong as one that is missing.
#[test]
fn every_row_gives_its_cards_and_nothing_else() {
    plays_as_it_stands(&Rows::read());
}

/// The file may say "5000 riyal" where another says "5000 SAR": the same cards come, and each shows both numbers in one money.
#[test]
fn a_deal_that_stands_in_the_word_that_was_said_gives_the_same_cards() {
    let mut rows = Rows::read();
    rows.in_words = true;
    plays_as_it_stands(&rows);
}

fn plays_as_it_stands(rows: &Rows) {
    let mut wrong = Vec::new();
    for row in &rows.rows {
        let wanted: Vec<&str> = row["cards"].as_array().into_iter().flatten().filter_map(Value::as_str).collect();
        match rows.play(row) {
            Ok((out, checks)) if out != wanted => wrong.push(format!("{}: wanted {wanted:?}, got {out:?}, quiet {:?}", text(row, "id"), checks.counts().quiet)),
            Ok((_, checks)) => {
                // A quiet row says which rule keeps it quiet, and it is that one.
                let rule = text(row, "rule");
                if !rule.is_empty() && !checks.counts().quiet.contains_key(rule) {
                    wrong.push(format!("{}: {rule} did not keep it quiet, but {:?}", text(row, "id"), checks.counts().quiet));
                }
            }
            Err(error) => wrong.push(error),
        }
    }
    assert!(wrong.is_empty(), "{} of {} rows:\n{}", wrong.len(), rows.rows.len(), wrong.join("\n"));
}

/// Half of all rows at least are about staying quiet, and no row stands there twice.
#[test]
fn the_table_is_more_about_silence_than_about_cards() {
    let rows = Rows::read().rows;
    let quiet = rows.iter().filter(|row| row["cards"].as_array().is_none_or(Vec::is_empty)).count();
    assert!(rows.len() >= 200 && quiet * 2 >= rows.len(), "{quiet} of {} rows are quiet", rows.len());
    let mut ids: Vec<&str> = rows.iter().map(|row| text(row, "id")).collect();
    ids.sort_unstable();
    ids.dedup();
    assert_eq!(ids.len(), rows.len(), "an id stands there twice");
}
