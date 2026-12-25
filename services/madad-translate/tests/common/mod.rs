#![allow(dead_code)]

use madad_core::names::{NameIn, NameList};
use serde_json::Value as J;

pub const DIRECTIONS: [(&str, &str); 8] =
    [("ar", "en"), ("ar", "ur"), ("ur", "en"), ("ur", "ar"), ("ur-Latn", "en"), ("ur-Latn", "ar"), ("en", "ar"), ("en", "ur")];

pub fn table(name: &str) -> J {
    let path = format!("{}/data/{name}", env!("CARGO_MANIFEST_DIR"));
    serde_json::from_str(&std::fs::read_to_string(path).expect("the table")).expect("JSON")
}

/// madad-core's lines for the comparing of numbers. A row that is a known limit there is wrong without a doubt in it.
pub fn shared_cases() -> Vec<J> {
    let J::Array(rows) = table("../../madad-core/data/translation_cases.json")["cases"].take() else { panic!("no cases") };
    rows.into_iter().filter(|row| !row["note"].as_str().unwrap_or_default().contains("KNOWN LIMIT")).collect()
}

pub fn text<'a>(row: &'a J, key: &str) -> &'a str {
    row[key].as_str().unwrap_or_else(|| panic!("{} has no {key}", row["id"]))
}

pub fn texts(v: &J) -> Vec<&str> {
    v.as_array().into_iter().flatten().filter_map(J::as_str).collect()
}

/// The list of a row: each name with its written forms.
pub fn names(row: &J) -> NameList {
    let list: Vec<NameIn> = row["names"]
        .as_array()
        .into_iter()
        .flatten()
        .enumerate()
        .map(|(n, forms)| NameIn {
            id: format!("n{n}"),
            kind: Some("person".to_string()),
            forms: texts(forms).into_iter().map(str::to_string).collect(),
        })
        .collect();
    NameList::new(&list)
}

/// Random numbers that are the same in every run.
pub struct Dice(pub u64);

impl Dice {
    pub fn below(&mut self, n: usize) -> usize {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        (self.0 % n as u64) as usize
    }

    pub fn of<'a, T>(&mut self, list: &'a [T]) -> &'a T {
        &list[self.below(list.len())]
    }
}
