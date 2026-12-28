//! data/ready.json: a line that is only "yes" or a greeting never waits for a model.

use std::collections::HashMap;
use std::sync::LazyLock;

use serde_json::Value as J;

use crate::lang::{LANGS, Lang};
use crate::words::WORDS;

type Row = [Option<&'static str>; 4];

struct Ready {
    /// The translations of each row, by language.
    write: Vec<Row>,
    /// The same when a woman says the line, and when a woman hears it: only where the words are others.
    of_her: Vec<[Row; 2]>,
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
    let read = |row: &'static J, name: &str| LANGS.map(|lang| row[name][lang.tag()].as_str());
    let write = rows.iter().map(|row| read(row, "write")).collect();
    let of_her = rows.iter().map(|row| ["write_by_her", "write_to_her"].map(|name| read(row, name))).collect();
    let said = LANGS.map(|lang| {
        let mut forms = HashMap::new();
        for (n, row) in rows.iter().enumerate() {
            for form in row["said"][lang.tag()].as_array().into_iter().flatten().filter_map(J::as_str) {
                forms.entry(key(form, lang)).or_insert(n);
            }
        }
        forms
    });
    Ready { write, of_her, said }
});

/// The translation of a line that is nothing but "yes", "no", "okay", thanks or a greeting. `None`: ask the model.
/// "Yes?" is none of them, and "yes, but" neither.
pub fn ready(line: &str, from: &str, to: &str) -> Option<&'static str> {
    ready_for(line, from, to, [false, false])
}

/// The same with what our user has said of the two: whether a woman says the line, and whether a woman hears it. "How are you?" is another
/// sentence then in Urdu. Not said, and a man: the words of [`ready`].
pub fn ready_for(line: &str, from: &str, to: &str, is_her: [bool; 2]) -> Option<&'static str> {
    let (from, to) = (Lang::of(from)?, Lang::of(to)?);
    if line.len() > 120 {
        return None; // longer than any of them
    }
    let row = *READY.said[from as usize].get(&key(line, from))?;
    let of_her = is_her.into_iter().zip(&READY.of_her[row]).find_map(|(is_her, write)| write[to as usize].filter(|_| is_her));
    let write = of_her.or(READY.write[row][to as usize])?;
    let question = |text: &str| text.contains(['?', '؟']);
    (!question(line) || question(write)).then_some(write)
}
