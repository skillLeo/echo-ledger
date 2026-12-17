//! The natural style's promise: one spoken paragraph of plain sentences. The prompt asks for it first; a model that
//! still writes a list, bold words or a heading has them turned into plain sentences here, as the words stream, before
//! anything reaches the card. An answer that followed the instruction goes through as it is.
//!
//! What is changed: list marks at the start of a line ("- ", "* ", "• ", "1. ", "2) "), heading marks ("## "), the
//! "Say next:" label, every `*` and backtick, and line breaks, which join the lines into one paragraph (a line that
//! ends without a full stop gets one). The language-help line ("Urdu: …") stays last, on its own line, as it is.

use crate::context::{RewriteKind, Task};
use crate::domain::HintLevel;

const LANGUAGE_LINES: [&str; 3] = ["Urdu:", "Roman Urdu:", "Arabic:"];
const SAY_NEXT: &str = "say next:";
const BULLETS: [char; 6] = ['-', '*', '•', '+', '–', '—'];
/// A sentence already ends here: no full stop is added when the next line joins.
const ENDS: [char; 8] = ['.', '!', '?', '…', ':', ';', ',', '؟'];

/// Whether a suggestion's words must be one plain paragraph: the natural style, and the Humanize rewrite. Detailed
/// (bullets asked for) and Translate (lines in two languages) keep their own shape.
pub fn applies(task: &Task<'_>, hint: HintLevel) -> bool {
    match task {
        Task::Rewrite { kind: RewriteKind::Humanize, .. } => true,
        Task::Rewrite { kind: RewriteKind::Detailed | RewriteKind::Translate(_), .. } => false,
        _ => hint == HintLevel::Natural,
    }
}

/// What the start of a line turned out to be.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum Start {
    /// Words; the first `skip` bytes (spaces, a list mark, a heading mark or the "Say next:" label) are left out.
    Words { skip: usize, marked: bool },
    /// The language-help line: kept as it is.
    Language,
}

#[derive(Debug)]
pub struct Plain {
    /// The start of the line, held until it is known whether it is a mark, a label or the language line.
    head: String,
    /// The start of the line is known; its words are being sent.
    in_line: bool,
    /// The language line began: the rest goes as it is.
    language: bool,
    /// This line has sent a word.
    worded: bool,
    /// Spaces after the last word, held until the next word (dropped at the end of a line).
    spaces: String,
    /// A line ended after words: the next words join the paragraph.
    broken: bool,
    /// The last character sent that is not a space.
    last: Option<char>,
    /// The next letter starts a sentence this filter made.
    capital: bool,
    /// A line had a list mark, a heading mark or the label taken off.
    marked: bool,
    changed: bool,
}

impl Default for Plain {
    fn default() -> Self {
        Self::new()
    }
}

impl Plain {
    pub fn new() -> Self {
        Plain {
            head: String::new(),
            in_line: false,
            language: false,
            worded: false,
            spaces: String::new(),
            broken: false,
            last: None,
            capital: false,
            marked: false,
            changed: false,
        }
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
        self.changed
    }

    /// The next chunk of the model's words; returns what may be sent now.
    pub fn feed(&mut self, chunk: &str) -> String {
        let mut out = String::new();
        for c in chunk.chars() {
            self.push(c, &mut out);
        }
        out
    }

    /// At the end of the answer: what was still held.
    pub fn finish(&mut self) -> String {
        let mut out = String::new();
        self.close_head(&mut out);
        if !self.spaces.is_empty() {
            self.spaces.clear();
        }
        out
    }

    fn push(&mut self, c: char, out: &mut String) {
        if c == '\r' {
            return;
        }
        if self.language {
            if c == '*' || c == '`' {
                self.changed = true;
            } else {
                out.push(c);
            }
            return;
        }
        if c == '\n' {
            if !self.in_line {
                self.close_head(out);
            }
            if self.language {
                out.push('\n');
                return;
            }
            self.end_line();
            return;
        }
        if self.in_line {
            self.word(c, out);
            return;
        }
        self.head.push(c);
        if let Some(start) = classify(&self.head, false) {
            self.begin(start, out);
        }
    }

    /// A line ended with the start still held (or at the very end): whatever it holds is words.
    fn close_head(&mut self, out: &mut String) {
        if self.in_line || self.head.is_empty() {
            return;
        }
        let start = classify(&self.head, true).unwrap_or(Start::Words { skip: 0, marked: false });
        self.begin(start, out);
    }

    fn begin(&mut self, start: Start, out: &mut String) {
        let head = std::mem::take(&mut self.head);
        match start {
            Start::Language => {
                self.language = true;
                if self.last.is_some() {
                    out.push('\n');
                }
                out.push_str(head.trim_start());
            }
            Start::Words { skip, marked } => {
                self.in_line = true;
                self.worded = false;
                if marked {
                    self.changed = true;
                    self.marked = true;
                }
                for c in head[skip..].chars() {
                    self.word(c, out);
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

    fn word(&mut self, c: char, out: &mut String) {
        if c == '*' || c == '`' {
            self.changed = true;
            return;
        }
        if c.is_whitespace() {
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
                self.capital = self.last.is_some_and(|last| matches!(last, '.' | '!' | '?' | '…' | '؟'));
            } else if self.last.is_none() && self.marked {
                self.capital = true;
            }
        }
        out.push_str(&std::mem::take(&mut self.spaces));
        if self.capital && c.is_alphanumeric() {
            self.capital = false;
            let upper: String = c.to_uppercase().collect();
            if upper != c.to_string() {
                self.changed = true;
            }
            out.push_str(&upper);
        } else {
            out.push(c);
        }
        self.last = Some(c);
    }
}

/// What the start of a line is, or `None` while it could still be a mark, the label or the language line. At the end
/// of the line (`end`), a start that is still open is words (a mark alone is left out).
fn classify(head: &str, end: bool) -> Option<Start> {
    let text = head.trim_start();
    let lead = head.len() - text.len();
    if text.is_empty() {
        return end.then_some(Start::Words { skip: head.len(), marked: false });
    }
    let words = Start::Words { skip: lead, marked: false };
    let marked = |len: usize| Start::Words { skip: lead + len, marked: true };
    if LANGUAGE_LINES.iter().any(|prefix| text.starts_with(prefix)) {
        return Some(Start::Language);
    }
    let lower = text.to_lowercase();
    if lower.starts_with(SAY_NEXT) {
        return Some(marked(SAY_NEXT.len()));
    }
    let could_be_label = LANGUAGE_LINES.iter().any(|prefix| prefix.starts_with(text)) || SAY_NEXT.starts_with(lower.as_str());
    let mut chars = text.char_indices();
    let (_, first) = chars.next()?;
    let open = |rest: Option<(usize, char)>, len: usize| match rest {
        None if end => Some(marked(len)),
        None => None,
        Some((_, c)) if c.is_whitespace() => Some(marked(len + c.len_utf8())),
        Some(_) => Some(words),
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

    /// `text` in every split into two chunks, and word by word, gives the same as all at once.
    fn plain(text: &str) -> String {
        let whole = Plain::text(text);
        for (at, _) in text.char_indices().skip(1) {
            let mut filter = Plain::new();
            let mut out = filter.feed(&text[..at]);
            out.push_str(&filter.feed(&text[at..]));
            out.push_str(&filter.finish());
            assert_eq!(out, whole, "split at {at} of {text:?}");
        }
        let mut filter = Plain::new();
        let mut out: String = text.split_inclusive(char::is_whitespace).map(|chunk| filter.feed(chunk)).collect();
        out.push_str(&filter.finish());
        assert_eq!(out, whole, "word by word: {text:?}");
        whole
    }

    #[test]
    fn a_paragraph_that_followed_the_instruction_goes_through_as_it_is() {
        for text in [
            "Hmm, yeah, so I'd say four years. Most of it on the payments service at Bazaar, about 15,000 orders a day.",
            "Right, I'd say one month. I could start on the first of March.",
            "SKIP",
            "So the short answer is 2024, when we moved to queues - it halved the wait.",
            "Um, 3 things really: speed, cost and the team.",
            "Sure, I can do that.\nUrdu: وہ پوچھ رہی ہیں کہ آپ کب شروع کر سکتے ہیں۔",
            "Roughly 12 weeks, I'd say.\nRoman Urdu: Woh pooch rahi hain ke kitna waqt lagega.",
        ] {
            let mut filter = Plain::new();
            let mut out = filter.feed(text);
            out.push_str(&filter.finish());
            assert_eq!(out, text);
            assert!(!filter.changed(), "{text:?}");
            assert_eq!(plain(text), text);
        }
    }

    #[test]
    fn bullets_and_bold_become_sentences_of_one_paragraph() {
        assert_eq!(
            plain("Yes, I've built payments.\n- **Stripe** and local wallets\n- cut failures by **30%**\nSay next: what does your stack look like?"),
            "Yes, I've built payments. Stripe and local wallets. Cut failures by 30%. What does your stack look like?"
        );
        assert_eq!(
            plain("## My answer\n1. Four years of Laravel\n2) the payments service at Bazaar"),
            "My answer. Four years of Laravel. The payments service at Bazaar"
        );
        assert_eq!(plain("* one month\n* negotiable"), "One month. Negotiable");
        assert_eq!(plain("I'd say:\n\n• speed\n• cost"), "I'd say: speed. Cost");
        assert_eq!(plain("Four years.\n\nMostly `Rust`."), "Four years. Mostly Rust.");
    }

    #[test]
    fn the_language_line_stays_last_on_its_own_line() {
        assert_eq!(
            plain("- **One month** notice\n- can start in March\nUrdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔"),
            "One month notice. Can start in March\nUrdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔"
        );
    }

    #[test]
    fn a_dash_or_a_number_inside_a_sentence_is_not_a_mark() {
        for text in ["-based pricing works for us.", "2025 was the year we shipped it.", "12.5 percent, as I said.", "Says next week is fine."] {
            assert_eq!(plain(text), text);
        }
    }

    #[test]
    fn the_rule_applies_to_the_natural_style_and_the_humanize_rewrite_only() {
        let answer = Task::Answer { turn_id: None, text: "q", partial: false };
        assert!(applies(&answer, HintLevel::Natural));
        for level in [HintLevel::Keywords, HintLevel::Outline, HintLevel::Full] {
            assert!(!applies(&answer, level));
        }
        let rewrite = |kind| Task::Rewrite { kind, question: "q", previous: "p" };
        assert!(applies(&rewrite(RewriteKind::Humanize), HintLevel::Full));
        assert!(applies(&rewrite(RewriteKind::Regenerate), HintLevel::Natural));
        assert!(!applies(&rewrite(RewriteKind::Detailed), HintLevel::Natural), "Detailed asks for bullets");
        assert!(!applies(&rewrite(RewriteKind::Shorter), HintLevel::Full));
    }
}
