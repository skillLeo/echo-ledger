//! The natural style's promise: one spoken paragraph of plain sentences. The prompt asks for it first; a model that
//! still writes a list, bold words or a heading has them turned into plain sentences here, as the words stream, before
//! anything reaches the card. An answer that followed the instruction goes through as it is.
//!
//! What is changed: list marks at the start of a line ("- ", "* ", "• ", "1. ", "2) "), heading marks ("## "), the
//! "Say next:" label, `*` that mark words as bold or italic (not one between two digits, as in 2*3, nor one with spaces
//! on both sides), backticks, and line breaks, which join the lines into one paragraph (a line that ends without a full
//! stop gets one, and a new sentence starts with a capital when its first word is all lower case). The language-help
//! line ("Urdu: …", also written "- **Urdu:** …") stays last, on its own line, without its marks.
//!
//! `tests/fixtures/plain_cases.json` holds cases the server's copy (web `PlainText`) must pass too.

use crate::context::{RewriteKind, Task};
use crate::domain::HintLevel;

const LANGUAGE_LINES: [&str; 3] = ["Urdu:", "Roman Urdu:", "Arabic:"];
const SAY_NEXT: &str = "say next:";
const BULLETS: [char; 6] = ['-', '*', '•', '+', '–', '—'];
/// A sentence or clause already ends here: no full stop is added when the next line joins.
const ENDS: [char; 11] = ['.', '!', '?', '…', ':', ';', ',', '؟', '۔', '،', '؛'];
/// A sentence ends here: the next one starts with a capital.
pub(crate) const TERMINAL: [char; 6] = ['.', '!', '?', '…', '؟', '۔'];

/// Whether a suggestion's words must be one plain paragraph: the natural style and its rewrites, and Simple English and
/// Humanize at every level. Go deeper (a code block may follow its spoken part) and Explain in Urdu (lines in two
/// languages) keep their own lines; the classic styles keep their bullets.
pub fn applies(task: &Task<'_>, hint: HintLevel) -> bool {
    match task {
        Task::Rewrite { kind: RewriteKind::Humanize | RewriteKind::Simpler, .. } => true,
        Task::Rewrite { kind: RewriteKind::Deeper | RewriteKind::Translate(_), .. } => false,
        _ => hint == HintLevel::Natural,
    }
}

/// What the start of a line turned out to be.
#[derive(Debug, Clone, PartialEq, Eq)]
enum Start {
    /// Words; the first `skip` bytes (spaces, a list mark, a heading mark or the "Say next:" label) are left out.
    Words { skip: usize, marked: bool },
    /// The language-help line, its label without marks.
    Language(&'static str),
}

#[derive(Debug, Default)]
pub struct Plain {
    /// The start of the line, held until it is known whether it is a mark, a label or the language line.
    head: String,
    /// The start of the line is known; its words are being sent.
    in_line: bool,
    /// The language line began: the rest goes as it is, but for its marks.
    language: bool,
    /// This line has sent a word.
    worded: bool,
    /// Spaces after the last word, held until the next word (dropped at the end of a line).
    spaces: String,
    /// A line ended after words: the next words join the paragraph.
    broken: bool,
    /// The last character sent that is not a space.
    last: Option<char>,
    /// The character before the next one, spaces included (`None` at the start of a line).
    before: Option<char>,
    /// `*` held until the next character shows whether they mark words or stand between digits.
    stars: String,
    /// The character before the held `*`.
    star_before: Option<char>,
    /// The next word starts a sentence this filter made: a capital, when the word is all lower case.
    capital: bool,
    /// The first word of such a sentence, held until it is whole.
    word: String,
    /// A line had a list mark, a heading mark or the label taken off.
    marked: bool,
    changed: bool,
    /// What can't be said, made speakable, after the marks (src/spoken.rs).
    spoken: crate::spoken::Spoken,
}

impl Plain {
    pub fn new() -> Self {
        Self::default()
    }

    /// For an answer in `language`: its symbols become words of that language's script (src/spoken.rs).
    pub fn for_language(language: crate::domain::AnswerLanguage) -> Self {
        Plain { spoken: crate::spoken::Spoken::new(crate::spoken::Script::of(language)), ..Self::default() }
    }

    /// The whole of `text` made plain.
    pub fn text(text: &str) -> String {
        let mut plain = Plain::new();
        let mut out = plain.feed(text);
        out.push_str(&plain.finish());
        out
    }

    /// Whether the model ignored the instruction and something was changed.
    pub fn changed(&self) -> bool {
        self.changed || self.spoken.changed()
    }

    /// The next chunk of the model's words; returns what may be sent now.
    pub fn feed(&mut self, chunk: &str) -> String {
        let mut out = String::new();
        for c in chunk.chars() {
            self.push(c, &mut out);
        }
        self.spoken.feed(&out)
    }

    /// At the end of the answer: what was still held.
    pub fn finish(&mut self) -> String {
        let mut out = String::new();
        self.close_head(&mut out);
        self.settle_stars(None, &mut out);
        self.flush_word(&mut out);
        self.spaces.clear();
        let mut out = self.spoken.feed(&out);
        out.push_str(&self.spoken.finish());
        out
    }

    fn push(&mut self, c: char, out: &mut String) {
        if c == '\r' {
            return;
        }
        if c == '\n' {
            if !self.in_line && !self.language {
                self.close_head(out);
            }
            self.settle_stars(None, out);
            self.flush_word(out);
            self.before = None;
            if self.language {
                out.push('\n');
                return;
            }
            self.end_line();
            return;
        }
        if self.in_line || self.language {
            self.mark_or_char(c, out);
            return;
        }
        self.head.push(c);
        if let Some(start) = classify(&self.head, false) {
            self.begin(start, out);
        }
    }

    /// A line ended with the start still held (or at the very end): whatever it holds is words.
    fn close_head(&mut self, out: &mut String) {
        if self.in_line || self.language || self.head.is_empty() {
            return;
        }
        let start = classify(&self.head, true).unwrap_or(Start::Words { skip: 0, marked: false });
        self.begin(start, out);
    }

    fn begin(&mut self, start: Start, out: &mut String) {
        let head = std::mem::take(&mut self.head);
        match start {
            Start::Language(label) => {
                self.language = true;
                if head.trim_start() != label {
                    self.changed = true;
                }
                if self.last.is_some() {
                    out.push('\n');
                }
                out.push_str(label);
                self.last = label.chars().last();
                self.before = self.last;
            }
            Start::Words { skip, marked } => {
                self.in_line = true;
                self.worded = false;
                if marked {
                    self.changed = true;
                    self.marked = true;
                    // Marks right after it (`**Say next:**`) close the label: they follow its last character.
                    self.before = head[..skip].chars().last();
                }
                for c in head[skip..].chars() {
                    self.mark_or_char(c, out);
                }
            }
        }
    }

    fn end_line(&mut self) {
        if self.worded {
            self.broken = true;
        }
        self.in_line = false;
        self.worded = false;
        self.spaces.clear();
    }

    /// Backticks go; `*` wait for the next character; the rest is the line's.
    fn mark_or_char(&mut self, c: char, out: &mut String) {
        if c == '`' {
            self.changed = true;
            return;
        }
        if c == '*' {
            if self.stars.is_empty() {
                self.star_before = self.before;
            }
            self.stars.push(c);
            return;
        }
        self.settle_stars(Some(c), out);
        self.before = Some(c);
        self.put(c, out);
    }

    /// Held `*` stay between two digits (2*3) or with spaces on both sides (5 * 3); next to a word they are bold or
    /// italic marks and go.
    fn settle_stars(&mut self, next: Option<char>, out: &mut String) {
        if self.stars.is_empty() {
            return;
        }
        let stars = std::mem::take(&mut self.stars);
        if keeps_star(self.star_before, next) {
            for star in stars.chars() {
                self.put(star, out);
            }
            self.before = Some('*');
        } else {
            self.changed = true;
        }
    }

    fn put(&mut self, c: char, out: &mut String) {
        if self.language {
            out.push(c);
            if !c.is_whitespace() {
                self.last = Some(c);
            }
            return;
        }
        if c.is_whitespace() {
            self.flush_word(out);
            if self.worded {
                self.spaces.push(c);
            }
            return;
        }
        if !self.worded {
            self.worded = true;
            if self.broken {
                // A second line: it joins the paragraph as the next sentence.
                self.broken = false;
                self.changed = true;
                if self.last.is_some_and(|last| !ENDS.contains(&last)) {
                    out.push('.');
                    self.last = Some('.');
                }
                out.push(' ');
                self.capital = self.last.is_some_and(|last| TERMINAL.contains(&last));
            } else if self.last.is_none() && self.marked {
                self.capital = true;
            }
        }
        out.push_str(&std::mem::take(&mut self.spaces));
        self.last = Some(c);
        if self.capital && c.is_alphanumeric() {
            self.word.push(c);
            return;
        }
        self.flush_word(out);
        out.push(c);
    }

    /// The held first word of a sentence: with a capital when it is all lower case (iOS stays iOS).
    fn flush_word(&mut self, out: &mut String) {
        if self.word.is_empty() {
            return;
        }
        self.capital = false;
        let word = std::mem::take(&mut self.word);
        let mut chars = word.chars();
        let first = chars.next().unwrap_or_default();
        if first.is_lowercase() && !word.chars().any(char::is_uppercase) {
            self.changed = true;
            out.extend(first.to_uppercase());
            out.push_str(chars.as_str());
        } else {
            out.push_str(&word);
        }
    }
}

/// Whether `*` between `before` and `next` is kept: between two digits, or with spaces (or the line's ends) on both
/// sides. Anywhere else it marks words.
pub fn keeps_star(before: Option<char>, next: Option<char>) -> bool {
    let digit = |c: Option<char>| c.is_some_and(|c| c.is_ascii_digit());
    let space = |c: Option<char>| c.is_none_or(char::is_whitespace);
    (digit(before) && digit(next)) || (space(before) && space(next))
}

/// The start of a line with its marks taken off: the spaces, a list mark, and every `*`, `_` and backtick. `None`
/// while only marks were seen.
fn bare(text: &str) -> String {
    after_mark(text).chars().filter(|c| !matches!(c, '*' | '_' | '`')).collect()
}

/// The start of a line after a list mark ("- ", "1. ") and the spaces after it; all of it when there is none.
fn after_mark(text: &str) -> &str {
    let mut rest = text;
    if let Some(first) = rest.chars().next()
        && BULLETS.contains(&first)
    {
        let after = &rest[first.len_utf8()..];
        if after.starts_with(char::is_whitespace) {
            rest = after.trim_start();
        }
    } else {
        let digits = rest.chars().take_while(char::is_ascii_digit).count();
        if (1..=2).contains(&digits) && matches!(rest[digits..].chars().next(), Some('.' | ')')) && rest[digits + 1..].starts_with(char::is_whitespace) {
            rest = rest[digits + 1..].trim_start();
        }
    }
    rest
}

/// Where the "Say next:" label at the start of `text` ends, with its list mark and the `*`, `_` and backticks in and
/// right after it (`- **Say next:** …`).
fn label_end(text: &str) -> usize {
    let rest = after_mark(text);
    let start = text.len() - rest.len();
    let (mut seen, mut end) = (0, start);
    for (i, c) in rest.char_indices() {
        let mark = matches!(c, '*' | '_' | '`');
        if seen == SAY_NEXT.len() && !mark {
            break;
        }
        if !mark {
            seen += c.len_utf8();
        }
        end = start + i + c.len_utf8();
    }
    end
}

/// What the start of a line is, or `None` while it could still be a mark, the label or the language line. At the end
/// of the line (`end`), a start that is still open is words (a mark alone is left out).
fn classify(head: &str, end: bool) -> Option<Start> {
    let text = head.trim_start();
    let lead = head.len() - text.len();
    if text.is_empty() {
        return end.then_some(Start::Words { skip: head.len(), marked: false });
    }
    // The language line, also behind a list mark or in bold.
    let plain = bare(text);
    if let Some(label) = LANGUAGE_LINES.iter().find(|label| plain.starts_with(*label)) {
        return Some(Start::Language(label));
    }
    let maybe_language = plain.trim_start().is_empty() || LANGUAGE_LINES.iter().any(|label| label.starts_with(plain.trim_start()));
    if maybe_language && !end && !text.chars().all(char::is_alphanumeric) {
        return None;
    }
    let words = Start::Words { skip: lead, marked: false };
    let marked = |len: usize| Start::Words { skip: lead + len, marked: true };
    // The "Say next:" label, also behind a list mark or in bold or italic.
    let lower = plain.to_lowercase();
    if lower.starts_with(SAY_NEXT) {
        // Held until the first character after the label's closing marks.
        let label = label_end(text);
        return (end || label < text.len()).then(|| marked(label));
    }
    if !end && !lower.is_empty() && SAY_NEXT.starts_with(lower.as_str()) {
        return None;
    }
    let could_be_label = LANGUAGE_LINES.iter().any(|prefix| prefix.starts_with(text));
    let mut chars = text.char_indices();
    let (_, first) = chars.next()?;
    let open = |rest: Option<(usize, char)>, len: usize| match rest {
        None if end => Some(marked(len)),
        None => None,
        Some((_, c)) if c.is_whitespace() => Some(marked(len + c.len_utf8())),
        Some(_) => Some(words.clone()),
    };
    if BULLETS.contains(&first) {
        return open(chars.next(), first.len_utf8());
    }
    if first == '#' {
        let hashes = text.chars().take_while(|&c| c == '#').count();
        return open(text[hashes..].char_indices().next(), hashes);
    }
    if first.is_ascii_digit() {
        let digits = text.chars().take_while(char::is_ascii_digit).count();
        if digits > 2 {
            return Some(words);
        }
        return match text[digits..].chars().next() {
            None if end => Some(words),
            None => None,
            Some('.' | ')') => match text[digits + 1..].chars().next() {
                None if end => Some(words),
                None => None,
                Some(c) if c.is_whitespace() => Some(marked(digits + 1 + c.len_utf8())),
                Some(_) => Some(words),
            },
            Some(_) => Some(words),
        };
    }
    if could_be_label && !end {
        return None;
    }
    Some(words)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[derive(serde::Deserialize)]
    struct Cases {
        unchanged: Vec<String>,
        changed: Vec<(String, String)>,
        changed_by_language: std::collections::BTreeMap<String, Vec<(String, String)>>,
    }

    fn cases() -> Cases {
        serde_json::from_str(include_str!("../tests/fixtures/plain_cases.json")).expect("the shared cases")
    }

    /// `text` in every split into two chunks, and word by word, gives the same as all at once.
    fn plain(text: &str) -> String {
        plain_in(text, crate::domain::AnswerLanguage::English)
    }

    fn plain_in(text: &str, language: crate::domain::AnswerLanguage) -> String {
        let new = || Plain::for_language(language);
        let whole = {
            let mut filter = new();
            let mut out = filter.feed(text);
            out.push_str(&filter.finish());
            out
        };
        for (at, _) in text.char_indices().skip(1) {
            let mut filter = new();
            let mut out = filter.feed(&text[..at]);
            out.push_str(&filter.feed(&text[at..]));
            out.push_str(&filter.finish());
            assert_eq!(out, whole, "split at {at} of {text:?}");
        }
        let mut filter = new();
        let mut out: String = text.split_inclusive(char::is_whitespace).map(|chunk| filter.feed(chunk)).collect();
        out.push_str(&filter.finish());
        assert_eq!(out, whole, "word by word: {text:?}");
        whole
    }

    #[test]
    fn a_paragraph_that_followed_the_instruction_goes_through_as_it_is() {
        for text in cases().unchanged {
            let mut filter = Plain::new();
            let mut out = filter.feed(&text);
            out.push_str(&filter.finish());
            assert_eq!(out, text);
            assert!(!filter.changed(), "{text:?}");
            assert_eq!(plain(&text), text);
        }
    }

    #[test]
    fn bullets_bold_headings_and_marked_language_labels_become_one_paragraph_and_its_language_line() {
        for (text, expected) in cases().changed {
            assert_eq!(plain(&text), expected, "{text:?}");
            let mut filter = Plain::new();
            filter.feed(&text);
            filter.finish();
            assert!(filter.changed(), "{text:?}");
        }
    }

    #[test]
    fn an_urdu_or_arabic_answer_gets_its_symbols_in_its_own_words() {
        for (language, cases) in cases().changed_by_language {
            let language = match language.as_str() {
                "urdu" => crate::domain::AnswerLanguage::Urdu,
                "arabic" => crate::domain::AnswerLanguage::Arabic,
                other => panic!("no such language {other}"),
            };
            for (text, expected) in cases {
                assert_eq!(plain_in(&text, language), expected, "{text:?}");
            }
        }
    }

    #[test]
    fn a_language_label_behind_a_list_mark_or_in_bold_stays_its_own_last_line() {
        for (text, label) in [
            ("One month.\n- Urdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔", "Urdu:"),
            ("One month.\n**Urdu:** وہ نوٹس پیریڈ پوچھ رہی ہیں۔", "Urdu:"),
            ("One month.\n- **Roman Urdu:** Woh notice period pooch rahi hain.", "Roman Urdu:"),
        ] {
            let out = plain(text);
            let lines: Vec<&str> = out.lines().collect();
            assert_eq!(lines.len(), 2, "{out:?}");
            assert_eq!(lines[0], "One month.");
            assert!(lines[1].starts_with(&format!("{label} ")) && !lines[1].contains(['*', '-']), "{out:?}");
        }
    }

    #[test]
    fn a_new_sentence_that_starts_with_a_marked_key_word_gets_its_capital() {
        assert_eq!(plain("- one month\n- ⟦two⟧ weeks if needed"), "One month. ⟦Two⟧ weeks if needed");
        assert_eq!(plain("- ⟦queued jobs⟧ for slow calls"), "⟦Queued jobs⟧ for slow calls");
    }

    #[test]
    fn the_rule_applies_to_the_natural_style_and_its_rewrites() {
        let answer = Task::Answer { turn_id: None, text: "q", partial: false };
        assert!(applies(&answer, HintLevel::Natural));
        for level in [HintLevel::Keywords, HintLevel::Outline, HintLevel::Full] {
            assert!(!applies(&answer, level));
        }
        let rewrite = |kind| Task::Rewrite { kind, question: "q", previous: "p" };
        assert!(applies(&rewrite(RewriteKind::Humanize), HintLevel::Full));
        assert!(applies(&rewrite(RewriteKind::Regenerate), HintLevel::Natural));
        assert!(applies(&rewrite(RewriteKind::Detailed), HintLevel::Natural), "More detail is spoken sentences too");
        assert!(!applies(&rewrite(RewriteKind::Detailed), HintLevel::Outline), "a classic style keeps its bullets");
        assert!(!applies(&rewrite(RewriteKind::Deeper), HintLevel::Natural), "Go deeper may end with code");
        assert!(applies(&rewrite(RewriteKind::Simpler), HintLevel::Full));
        assert!(!applies(&rewrite(RewriteKind::Shorter), HintLevel::Full));
    }
}
