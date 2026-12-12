//! A line with values that the window says in its language (D-295): the Ready check's and the Mac check's sentences
//! with a version, a level, an error or a list in them. The core keeps the line filled in, in English, for what is
//! copied or sent (`english`); the window puts the English line through its catalogue and fills in the values there,
//! each list item through the catalogue too, joined as its language joins a list ("none" when empty). A line with no
//! values is sent as it is, and the window says it through its catalogue.

use std::collections::BTreeMap;

use serde::Serialize;

/// A value in a line: text as it is (a version, an error), or a list whose items the window says one by one.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(untagged)]
pub enum Value {
    Text(String),
    List(Vec<String>),
}

/// The English line with `:name` where each value goes, and the values.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Sentence {
    pub line: &'static str,
    pub values: BTreeMap<&'static str, Value>,
}

impl Sentence {
    pub fn new(line: &'static str) -> Self {
        Self { line, values: BTreeMap::new() }
    }

    pub fn text(mut self, name: &'static str, value: impl Into<String>) -> Self {
        self.values.insert(name, Value::Text(value.into()));
        self
    }

    pub fn list<S: Into<String>>(mut self, name: &'static str, items: impl IntoIterator<Item = S>) -> Self {
        self.values.insert(name, Value::List(items.into_iter().map(Into::into).collect()));
        self
    }

    /// Each text value changed by `f` (the Mac check's scrub, so an error never names the person).
    pub fn map_text(mut self, f: impl Fn(&str) -> String) -> Self {
        for value in self.values.values_mut() {
            if let Value::Text(text) = value {
                *text = f(text);
            }
        }
        self
    }

    /// The line in English with its values in place (pure): a list joined with ", ", "none" when empty. The longest
    /// names go first, so `:apps` never eats `:apps_off`.
    pub fn english(&self) -> String {
        let mut values: Vec<(&&'static str, &Value)> = self.values.iter().collect();
        values.sort_by_key(|(name, _)| std::cmp::Reverse(name.len()));
        let mut line = self.line.to_string();
        for (name, value) in values {
            let said = match value {
                Value::Text(text) => text.clone(),
                Value::List(items) if items.is_empty() => "none".to_string(),
                Value::List(items) => items.join(", "),
            };
            line = line.replace(&format!(":{name}"), &said);
        }
        line
    }
}

/// The window's Urdu catalogue, for the tests that hold every line the core sends it to having its Urdu.
#[cfg(test)]
pub fn missing_urdu<'a>(lines: impl IntoIterator<Item = &'a str>) -> Vec<String> {
    let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).expect("ur.json reads");
    let mut missing: Vec<String> = lines.into_iter().filter(|line| !catalogue.contains_key(*line)).map(str::to_string).collect();
    missing.sort();
    missing.dedup();
    missing
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn fills_in_the_english_line_and_says_an_empty_list_as_none() {
        let sentence = Sentence::new("Installed: :installed. Not installed: :missing.").list("installed", ["Zoom", "Arc"]).list("missing", Vec::<String>::new());
        assert_eq!(sentence.english(), "Installed: Zoom, Arc. Not installed: none.");
    }

    #[test]
    fn sends_the_line_and_its_values_to_the_window() {
        let sentence = Sentence::new(":version: call audio works on this version.").text("version", "macOS 15.2");
        let json = serde_json::to_value(&sentence).unwrap();
        assert_eq!(json, serde_json::json!({ "line": ":version: call audio works on this version.", "values": { "version": "macOS 15.2" } }));
        let listed = serde_json::to_value(Sentence::new("Not recorded by themselves: :apps.").list("apps", ["Zoom"])).unwrap();
        assert_eq!(listed["values"]["apps"], serde_json::json!(["Zoom"]));
    }

    #[test]
    fn changes_only_the_text_values() {
        let sentence = Sentence::new(":error :apps").text("error", "a b").list("apps", ["a b"]).map_text(|t| t.replace(' ', "_"));
        assert_eq!(sentence.english(), "a_b a b");
    }
}
