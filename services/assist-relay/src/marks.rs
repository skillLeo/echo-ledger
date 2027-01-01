//! Key words marked `⟦like this⟧` (contract 1.9.0-t): the natural style asks the model to mark the 2 to 4 words Me can
//! glance at. An app that tints them asks for the marks (`settings.key_words: marked`); every other app gets the words
//! without them, as they stream. `suggestion_end` carries the key words as a list either way, and the whole answer
//! without marks (what Copy copies).

pub const OPEN: char = '⟦';
pub const CLOSE: char = '⟧';

/// `text` with the marks taken out.
pub fn unmarked(text: &str) -> String {
    text.chars().filter(|c| *c != OPEN && *c != CLOSE).collect()
}

/// The marked words, in order, each once (case aside), trimmed; an unclosed mark at the end is left out.
pub fn key_words(text: &str) -> Vec<String> {
    let mut found: Vec<String> = Vec::new();
    let mut rest = text;
    while let Some(open) = rest.find(OPEN) {
        let after = &rest[open + OPEN.len_utf8()..];
        let Some(close) = after.find(CLOSE) else { break };
        let inner = after[..close].trim();
        // A mark inside a mark: the innermost words.
        let inner = inner.rsplit(OPEN).next().unwrap_or(inner).trim();
        if !inner.is_empty() && !found.iter().any(|f| f.to_lowercase() == inner.to_lowercase()) {
            found.push(inner.to_owned());
        }
        rest = &after[close + CLOSE.len_utf8()..];
    }
    found
}

/// The spoken part of a Go deeper answer and its code: the code is everything after a line that is only "Code:"
/// (its fence marks taken off). `None` when there is no code.
pub fn split_code(text: &str) -> (String, Option<String>) {
    let mut spoken = Vec::new();
    let mut code: Option<Vec<&str>> = None;
    for line in text.lines() {
        match &mut code {
            Some(lines) => {
                if !line.trim_start().starts_with("```") {
                    lines.push(line);
                }
            }
            None if line.trim().eq_ignore_ascii_case("code:") => code = Some(Vec::new()),
            None => spoken.push(line),
        }
    }
    let code = code.map(|lines| lines.join("\n").trim_matches('\n').to_owned()).filter(|c| !c.trim().is_empty());
    (spoken.join("\n").trim_end().to_owned(), code)
}

/// What the words of an answer that was cut at its output limit still get, so that it never looks finished: "…" (after the
/// closing mark of a key word left open) when they break off in the middle of a sentence or of the code. Nothing when the
/// last sentence is whole. A full stop after a digit may be the middle of a price, so it ends nothing here.
pub fn broken_off(text: &str) -> &'static str {
    if text.rfind(OPEN) > text.rfind(CLOSE) {
        return "⟧…";
    }
    let words = text.trim_end_matches(|c: char| c.is_whitespace() || matches!(c, CLOSE | '"' | '\'' | '”' | '’' | '»' | ')' | ']'));
    let whole = words.ends_with(crate::plain::TERMINAL) && !words.strip_suffix('.').is_some_and(|before| before.ends_with(|c: char| c.is_numeric()));
    if whole && split_code(text).1.is_none() { "" } else { "…" }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_words_that_break_off_get_the_mark() {
        for whole in ["One month.", "Is that right?", "He said \"yes.\"", "I use ⟦queues.⟧ ", "نوٹس ایک مہینہ ہے۔", "هل هذا مناسب؟", "And then…"] {
            assert_eq!(broken_off(whole), "", "{whole}");
        }
        for cut in ["One month, and", "It costs 4,", "It costs 4.", "ایک مہینہ اور", "شهر واحد و", "I use the ⟦queue⟧", "First:"] {
            assert_eq!(broken_off(cut), "…", "{cut}");
        }
        assert_eq!(broken_off("I check the ⟦payment g"), "⟧…", "the key word is closed first");
        assert_eq!(broken_off("It runs nightly.\nCode:\nrun();"), "…", "nobody can see whether code is whole");
    }

    #[test]
    fn marks_come_off_and_the_key_words_are_listed_once_in_order() {
        let text = "I use the ⟦scheduler⟧ for timed jobs. Slow calls go to ⟦queued jobs⟧, and ⟦Scheduler⟧ runs them.";
        assert_eq!(unmarked(text), "I use the scheduler for timed jobs. Slow calls go to queued jobs, and Scheduler runs them.");
        assert_eq!(key_words(text), ["scheduler", "queued jobs"]);
        assert_eq!(key_words("an ⟦unclosed mark"), Vec::<String>::new());
        assert_eq!(key_words("⟦ ⟧ and ⟦ Sanctum ⟧"), ["Sanctum"]);
        assert_eq!(key_words("Main ⟦scheduler⟧ use karta hoon."), ["scheduler"]);
    }

    #[test]
    fn go_deeper_s_code_is_split_from_its_spoken_part() {
        let (spoken, code) = split_code("It runs nightly.\nCode:\n```php\n$schedule->job(new Report)->daily();\n```");
        assert_eq!(spoken, "It runs nightly.");
        assert_eq!(code.as_deref(), Some("$schedule->job(new Report)->daily();"));
        assert_eq!(split_code("No code here."), ("No code here.".to_owned(), None));
    }
}
