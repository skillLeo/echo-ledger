//! data/ready.json: a line that is only "yes" or a greeting never waits for a model.

use std::collections::HashMap;
use std::sync::LazyLock;

use serde_json::Value as J;

use crate::lang::{LANGS, Lang};
use crate::words::WORDS;

struct Ready {
    /// The translations of each row, by language.
    write: Vec<[Option<&'static str>; 4]>,
    /// The whole line, folded → its row.
    said: [HashMap<String, usize>; 4],
}

fn key(line: &str, lang: Lang) -> String {
    let words: Vec<String> = WORDS.read(line, lang).toks.into_iter().map(|t| t.word).collect();
    words.join(" ")
}

static READY: LazyLock<Ready> = LazyLock::new(|| {
    let d: &'static J = Box::leak(Box::new(serde_json::from_str::<J>(include_str!("../data/ready.json")).expect("data/ready.json")));
    let rows = d["lines"].as_array().expect("lines");
    let write = rows.iter().map(|row| LANGS.map(|lang| row["write"][lang.tag()].as_str())).collect();
    let said = LANGS.map(|lang| {
        let mut forms = HashMap::new();
        for (n, row) in rows.iter().enumerate() {
            for form in row["said"][lang.tag()].as_array().into_iter().flatten().filter_map(J::as_str) {
                forms.entry(key(form, lang)).or_insert(n);
            }
        }
        forms
    });
    Ready { write, said }
});

/// The translation of a line that is nothing but "yes", "no", "okay", thanks or a greeting. `None`: ask the model.
/// "Yes?" is none of them, and "yes, but" neither.
pub fn ready(line: &str, from: &str, to: &str) -> Option<&'static str> {
    let (from, to) = (Lang::of(from)?, Lang::of(to)?);
    if line.len() > 120 {
        return None; // longer than any of them
    }
    let row = *READY.said[from as usize].get(&key(line, from))?;
    let write = READY.write[row][to as usize]?;
    let question = |text: &str| text.contains(['?', '؟']);
    (!question(line) || question(write)).then_some(write)
}
