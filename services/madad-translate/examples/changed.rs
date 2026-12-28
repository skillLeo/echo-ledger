//! What the rule of `changed` says about pairs of translations.
//!     cargo run --release --example changed < pairs.jsonl
//! One pair a row: {"id", "from", "to", "line", "before", "now", "names": [[kind, [forms]]]}. Prints the id and what is different.

use std::io::BufRead;

use madad_core::names::{NameIn, NameList};
use madad_translate::{Said, changed};
use serde_json::Value;

fn main() -> std::io::Result<()> {
    for row in std::io::stdin().lock().lines() {
        let row: Value = serde_json::from_str(&row?)?;
        let text = |name: &str| row[name].as_str().unwrap_or_default();
        let names = row["names"].as_array().into_iter().flatten().enumerate().map(|(k, name)| NameIn {
            id: k.to_string(),
            kind: name[0].as_str().map(str::to_string),
            forms: name[1].as_array().into_iter().flatten().filter_map(|form| form.as_str().map(str::to_string)).collect(),
        });
        let names = NameList::new(&names.collect::<Vec<_>>());
        let line = Said { text: text("line"), lang: text("from") };
        let (before, now) = (text("before"), text("now"));
        let found = changed(line, before, now, text("to"), &names);
        println!("{}\t{}", text("id"), found.unwrap_or(if before == now { "equal" } else { "quiet" }));
    }
    Ok(())
}
