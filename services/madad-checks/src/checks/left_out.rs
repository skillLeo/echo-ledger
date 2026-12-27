//! Every rule that keeps a check quiet is there for a row of `data/cases.json`: take the rule out, and that row goes wrong. A rule
//! without such a row is one that nobody would miss.

#[path = "../../tests/cases/mod.rs"]
mod cases;
#[path = "../../tests/talk/mod.rs"]
mod talk;

use std::collections::BTreeMap;

use serde_json::Value;

use crate::quiet::{LEFT_OUT, MET};
use cases::{Rows, text};

#[test]
fn without_a_rule_a_row_goes_wrong() {
    let rows = Rows::read();
    // The rows in which each rule had something to say.
    let mut held: BTreeMap<&'static str, Vec<&Value>> = BTreeMap::new();
    for row in &rows.rows {
        MET.take();
        let _ = rows.play(row);
        for (rule, holds) in MET.take() {
            held.entry(rule).or_default().extend(holds.then_some(row));
        }
    }
    let is_right = |row: &Value| {
        let wanted: Vec<&str> = row["cards"].as_array().into_iter().flatten().filter_map(Value::as_str).collect();
        rows.play(row).is_ok_and(|(out, _)| out == wanted)
    };
    let mut nobody_needs = Vec::new();
    for (rule, held) in &held {
        LEFT_OUT.set(Some(rule));
        if held.iter().all(|row| is_right(row)) {
            nobody_needs.push(format!("{rule}, held in {:?}", held.iter().map(|row| text(row, "id")).collect::<Vec<_>>()));
        }
        LEFT_OUT.set(None);
    }
    assert!(nobody_needs.is_empty(), "{} of {} rules:\n{}", nobody_needs.len(), held.len(), nobody_needs.join("\n"));
}
