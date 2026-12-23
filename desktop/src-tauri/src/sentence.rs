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

/// The lines written in a file's code (its tests left out) that a window may show: each string literal that starts with
/// a capital letter or a placeholder and has a space in it, but no format template (`{…}`: the files' own tests hold
/// the lines those make, input by input). So a line given through a constant, a helper or a refusal is held too, not
/// only one written at item(), item_said(), Sentence::new(), problem() or ok().
#[cfg(test)]
pub fn written_lines(source: &str) -> Vec<String> {
    let code = source.split("#[cfg(test)]").next().unwrap_or(source);
    let mut lines = Vec::new();
    let mut chars = code.chars().peekable();
    while let Some(c) = chars.next() {
        if c == '/' && chars.peek() == Some(&'/') {
            chars.by_ref().find(|&c| c == '\n');
        } else if c == '"' {
            let mut text = String::new();
            while let Some(c) = chars.next() {
                match c {
                    '"' => break,
                    '\\' => match chars.next() {
                        Some('n') => text.push('\n'),
                        // A line continued on the next: its leading spaces are not part of it.
                        Some('\n') => {
                            while chars.next_if(|c| c.is_whitespace()).is_some() {}
                        }
                        Some(other) => text.push(other),
                        None => {}
                    },
                    c => text.push(c),
                }
            }
            if text.starts_with(|c: char| c.is_ascii_uppercase() || c == ':') && text.contains(' ') && !text.contains('{') {
                lines.push(text);
            }
        }
    }
    lines
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn finds_the_lines_written_in_the_code_and_not_in_comments_templates_or_tests() {
        let source = "// \"Not this: a comment.\"\nfn a() { item(\"Shown to you.\", \"key_name\", \"Ok\"); tr(\"Two \\\"quoted\\\" words\"); }\n\
            fn b() { format!(\"Off. {what}\"); s(\":version: works\"); t(\"A line \\\n    continued.\"); }\n#[cfg(test)]\nmod tests { \"Not in the code.\" }";
        assert_eq!(written_lines(source), ["Shown to you.", "Two \"quoted\" words", ":version: works", "A line continued."]);
    }

    /// The Ready check's, the Mac check's and the Windows check's code, scanned (D-295): every line written there has its
    /// Urdu, besides the inputs their own tests try one by one, so a line no input reaches is held too.
    #[test]
    fn every_line_written_in_the_check_code_has_its_urdu() {
        // The parts a line is built from with format!: each whole line is held by mac_check.rs's own test.
        let pieces = [
            "Without it a recording has the other side of the call, not your voice.",
            "Without it a recording has your voice, not the other side of the call.",
            "Only screen moments need it; recordings keep their sound without it.",
            "The recording controls",
            "The captions",
            "Not tested. ",
        ];
        let mac_check = written_lines(include_str!("mac_check.rs"));
        let readiness = written_lines(include_str!("readiness.rs"));
        let win_check = written_lines(include_str!("win_check.rs"));
        for piece in pieces {
            assert!(mac_check.iter().any(|line| line == piece), "{piece:?} is no longer in mac_check.rs: take it off the list");
        }
        let lines: Vec<&str> = mac_check.iter().chain(&readiness).chain(&win_check).map(String::as_str).filter(|line| !pieces.contains(line)).collect();
        assert!(lines.len() > 80, "{}", lines.len());
        assert_eq!(missing_urdu(lines), Vec::<String>::new());
    }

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
