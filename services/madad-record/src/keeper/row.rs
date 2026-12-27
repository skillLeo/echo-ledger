//! One row of a line that is still being spoken: its words, or ear 1's own live translation. The calm rules are
//! `madad_core::caption_line`; here is what a row on a screen needs besides: a half word waits a moment, and the text
//! never gets shorter.

use madad_core::caption_line::{CaptionLine, Word};

use super::places::units;

/// So long the last word waits for its other half, for another word or for a second message that says the same.
const HALF_MS: u64 = 200;
/// A line has at most so many units (contract, section 6).
pub const MOST_UNITS: usize = 2000;
/// So many of them are for what was said. The rest is for the questions that may come into it: "15% or 50%?" for "15%".
pub const MOST_SAID: usize = 1600;
/// Nobody says so many facts in the 18 seconds of a line. With more of them its message would not fit into the 64 KiB of section 3.
pub const MOST_FACTS: usize = 50;
/// So many facts of one line may wait for an ear at the same time. The others are "not checked" at once.
pub const MOST_OPEN: usize = 20;

#[derive(Default)]
pub struct Row {
    line: CaptionLine,
    half: Option<Half>,
    /// What the readers have: it only grows.
    text: String,
    stable: usize,
}

struct Half {
    at: usize,
    word: String,
    until: u64,
}

/// What a reader sees that he did not see before.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum News {
    Nothing,
    /// The same words, and more of them do not change any more.
    Firm,
    Words,
}

/// A sentence ends or stops with it, so no letter follows. Behind a digit the word can go on ("5," for "5,000"), and behind one
/// letter alone a full stop can stand in the middle ("U.S.").
fn is_closed(word: &str) -> bool {
    let mut before = word.chars().rev();
    let Some(mark) = before.next() else { return false };
    let last = before.next();
    match mark {
        '.' => last.is_some_and(char::is_alphabetic) && before.next().is_some_and(char::is_alphabetic),
        '?' | '!' | ',' | ';' | ':' | '،' | '؛' | '؟' | '۔' | '…' => last.is_some_and(|last| !last.is_numeric()),
        _ => false,
    }
}

impl Row {
    /// A message of ear 1: all words so far.
    pub fn take(&mut self, fixed: &[String], moving: &[String], now: u64) {
        let count = fixed.len() + moving.len();
        // Ear 1 may say it with fewer words now: "200,000" for "two hundred thousand". A mix of both would be a number nobody
        // said, so its old words go, and the readers keep the old text until the new one is as long.
        let settled = self.line.words.iter().take_while(|word| word.is_final).count();
        self.line.words.truncate(count.max(settled));
        let mut whole = moving;
        if let Some((last, others)) = moving.split_last().filter(|_| count > self.line.words.len()) {
            let before = self.half.take().filter(|half| half.at == count - 1);
            let until = before.as_ref().map_or(now + HALF_MS, |half| half.until);
            let twice = before.is_some_and(|half| half.word == *last);
            if !twice && now < until && !is_closed(last) {
                self.half = Some(Half { at: count - 1, word: last.clone(), until });
                whole = others;
            }
        } else {
            self.half = None;
        }
        self.line.update(fixed, whole, false);
    }

    /// The last word has waited long enough. Only this word is added: the message itself counts once.
    pub fn tick(&mut self, now: u64) {
        if let Some(half) = self.half.take_if(|half| half.until <= now)
            && half.at == self.line.words.len()
        {
            self.line.words.push(Word::new(&half.word, false));
        }
    }

    pub fn due(&self) -> Option<u64> {
        self.half.as_ref().map(|half| half.until)
    }

    /// Takes over what may be shown now.
    pub fn step(&mut self) -> News {
        let (mut text, mut stable, mut all_final) = (String::new(), 0, true);
        let mut length = 0;
        for word in &self.line.words {
            let space = usize::from(!text.is_empty());
            let more = space + units(&word.text);
            if length + more > MOST_SAID {
                break;
            }
            if space == 1 {
                text.push(' ');
            }
            text.push_str(&word.text);
            length += more;
            all_final &= word.is_final;
            if all_final {
                stable = length;
            }
        }
        // A shorter text waits until more words come or the line ends, so the row never shrinks while it is read.
        if length < units(&self.text) {
            return News::Nothing;
        }
        let news = match (text == self.text, stable == self.stable) {
            (true, true) => News::Nothing,
            (true, false) => News::Firm,
            (false, _) => News::Words,
        };
        (self.text, self.stable) = (text, stable);
        news
    }

    pub fn text(&self) -> &str {
        &self.text
    }

    /// The length at the start of the text that does not change any more.
    pub fn stable(&self) -> Option<usize> {
        (self.stable > 0).then_some(self.stable)
    }

    /// How many words were shown, and how many of them changed behind the last two.
    pub fn counts(&self) -> (u64, u64) {
        (self.line.words.len() as u64, self.line.changes_behind as u64)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn words(text: &str) -> Vec<String> {
        text.split_whitespace().map(String::from).collect()
    }

    fn say(row: &mut Row, fixed: &str, moving: &str, now: u64) -> String {
        row.take(&words(fixed), &words(moving), now);
        row.step();
        row.text().to_string()
    }

    #[test]
    fn a_half_word_waits_for_its_end() {
        let mut row = Row::default();
        assert_eq!(say(&mut row, "", "it is thou", 0), "it is");
        assert_eq!(say(&mut row, "", "it is thousand", 80), "it is");
        assert_eq!(say(&mut row, "", "it is thousand", 160), "it is thousand", "seen twice");
        assert_eq!(say(&mut row, "it", "is thousand ri", 240), "it is thousand");
        assert_eq!(say(&mut row, "it", "is thousand riyals and", 300), "it is thousand riyals", "another word follows");
        assert_eq!(row.stable(), Some(2));
        row.tick(row.due().unwrap());
        assert_eq!(row.step(), News::Words);
        assert_eq!((row.text(), row.due()), ("it is thousand riyals and", None), "it never waits longer than a moment");
    }

    #[test]
    fn a_sentence_mark_says_that_the_word_is_whole() {
        for line in ["are you ready?", "yes, on Monday.", "هل نبدأ يوم الأحد؟", "نعم، شكراً،", "کیا یہ ٹھیک ہے؟", "جی ہاں۔", "it is 15%,", "wait…"] {
            assert_eq!(say(&mut Row::default(), "", line, 0), line);
        }
        // More can follow: "5,000", "2.5", "U.S.", "a.m.", "10:30".
        for (line, shown) in [("it is 5,", "it is"), ("it is 2.", "it is"), ("the U.", "the"), ("the U.S.", "the"), ("at 10:", "at"), ("السعر ٥،", "السعر"), ("well-", ""), (".", "")] {
            assert_eq!(say(&mut Row::default(), "", line, 0), shown, "{line}");
        }
    }

    #[test]
    fn the_text_never_gets_shorter() {
        let mut row = Row::default();
        say(&mut row, "", "two hundred thousand", 0);
        assert_eq!(say(&mut row, "", "two hundred thousand", 100), "two hundred thousand");
        assert_eq!(say(&mut row, "200,000", "", 200), "two hundred thousand", "a shorter text waits");
        assert_eq!(row.stable(), None);
        assert_eq!(say(&mut row, "200,000", "riyals for", 300), "two hundred thousand");
        assert_eq!(say(&mut row, "200,000 riyals", "for the site", 400), "200,000 riyals for the", "as long as the old one or longer");
        assert_eq!(row.stable(), Some(14));
    }

    #[test]
    fn a_word_further_back_needs_two_messages() {
        let mut row = Row::default();
        say(&mut row, "", "we can start on Monday", 0);
        say(&mut row, "", "we can start on Monday", 100);
        assert_eq!(say(&mut row, "", "we can't start on Monday then", 200), "we can start on Monday");
        assert_eq!(say(&mut row, "", "we can't start on Monday then", 300), "we can't start on Monday then");
        assert_eq!(row.counts(), (6, 1));
    }
}
