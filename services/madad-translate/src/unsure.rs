//! Words of a line that an ear is not sure of, and places where a word was not heard at all. The model is shown where they are, and
//! code reads from its answer where they stand in the translation. So an unsure word stays unsure in the translation, and a hole stays
//! a hole: nobody fills it with a guess.
//!
//! A model never decides that a word is sure. When the marks of its answer are not the ones it got (one is lost, one is new, one is
//! broken), nobody knows which words of the translation stand for the unsure ones, and all of it is unsure.
//!
//! Places are as in the call record: `[from, to)` in UTF-16 units of the exact text, whole words. A hole is the unit before which a
//! word is missing.

use std::fmt;

/// They stand around an unsure word, in the question and in the answer. Nobody says these signs, and one that stood in a line is
/// taken out of it before our own are set.
const OPEN: char = '⟦';
const CLOSE: char = '⟧';
/// Between the two: here a word was not heard. In the translation that a person reads it stands alone.
const HOLE: char = '…';
/// With more marks than this in one line nobody can say any more what was heard. Then none is set, and all of the answer is unsure.
pub const MOST_MARKS: usize = 40;

/// What a model is told about a line that has marks, and only about such a line.
pub const RULE: &str = "⟦ ⟧ in <line> are marks of ours, nobody said them. The listener is not sure of the words between them: translate these \
                        words exactly as they stand and put ⟦ ⟧ around their translation. Never choose a likelier word for them, never make the \
                        sentence smoother because of them, never leave them out. ⟦…⟧ stands where a word was not heard: put ⟦…⟧ at the same place \
                        of the translation and never put a word there. Set no other marks.";

/// Where the marks of a line stand.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Unsure {
    /// The words an ear is not sure of.
    pub words: Vec<[usize; 2]>,
    /// Where a word was not heard.
    pub holes: Vec<usize>,
}

impl Unsure {
    pub fn is_empty(&self) -> bool {
        self.words.is_empty() && self.holes.is_empty()
    }

    /// The line with its marks, for the model. `None`: there is nothing to mark, or a place does not fit this line: it lies outside of
    /// it or inside a character, it is empty or has no letter, two of them overlap, a hole lies inside a word, or there are too many.
    pub fn mark(&self, line: &str) -> Option<String> {
        if self.is_empty() || self.words.len() + self.holes.len() > MOST_MARKS {
            return None;
        }
        // For each UTF-16 unit the byte at which a character begins there.
        let mut bytes: Vec<Option<usize>> = Vec::new();
        for (byte, c) in line.char_indices() {
            bytes.push(Some(byte));
            bytes.extend((1..c.len_utf16()).map(|_| None));
        }
        bytes.push(Some(line.len()));
        let at = |unit: usize| bytes.get(unit).copied().flatten();

        let mut words = self.words.clone();
        words.sort_unstable();
        let mut holes = self.holes.clone();
        holes.sort_unstable();
        holes.dedup();
        // Byte, what comes first at the same byte (an end, a hole, a beginning), and the sign.
        let mut signs: Vec<(usize, u8, String)> = Vec::new();
        let mut last_end = 0;
        for [from, to] in &words {
            let (start, end) = (at(*from)?, at(*to)?);
            let has_a_letter = line.get(start..end).is_some_and(|word| word.chars().any(char::is_alphanumeric));
            if from >= to || *from < last_end || !has_a_letter {
                return None;
            }
            last_end = *to;
            signs.push((start, 2, OPEN.to_string()));
            signs.push((end, 0, CLOSE.to_string()));
        }
        for hole in &holes {
            if words.iter().any(|[from, to]| from < hole && hole < to) {
                return None;
            }
            signs.push((at(*hole)?, 1, format!(" {OPEN}{HOLE}{CLOSE} ")));
        }
        signs.sort();

        let mut marked = String::with_capacity(line.len() + signs.len() * 8);
        let mut signs = signs.into_iter().peekable();
        for (byte, c) in line.char_indices().chain([(line.len(), ' ')]) {
            while let Some((_, _, sign)) = signs.next_if(|(sign_at, ..)| *sign_at == byte) {
                marked.push_str(&sign);
            }
            if byte < line.len() {
                marked.push(if c == OPEN || c == CLOSE { ' ' } else { c });
            }
        }
        Some(marked)
    }
}

/// A model's answer without the signs, and where they stood.
#[derive(Clone, Default, PartialEq, Eq)]
pub struct Marked {
    /// In one row. A hole stands in it as `…`. Never one of the two signs.
    pub text: String,
    /// The translated words that stand for the unsure ones, as places in `text`. Empty when `all` is true.
    pub words: Vec<[usize; 2]>,
    /// Where a `…` stands for a word nobody heard, as the unit at which it begins. Empty when `all` is true.
    pub holes: Vec<usize>,
    /// The marks of the answer are not the ones that were sent. All of the translation is unsure.
    pub all: bool,
}

/// How many marks, never a word.
impl fmt::Debug for Marked {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Marked({} words, {} holes, all: {})", self.words.len(), self.holes.len(), self.all)
    }
}

/// Reads the answer to a line that had the marks `sent`. Also right for an answer without any sign, and for `sent` that set no mark
/// because its places did not fit: then all of it is unsure.
pub fn read(answer: &str, sent: &Unsure) -> Marked {
    let mut out = Marked::default();
    let units = |text: &str| text.encode_utf16().count();
    let is_hole = |inside: &str| inside.chars().all(|c| c == HOLE || c.is_whitespace() || ".?-_".contains(c));
    let mut inside: Option<String> = None;
    let mut is_broken = false;
    for c in answer.chars() {
        match (c, &mut inside) {
            (OPEN, None) => inside = Some(String::new()),
            // A mark inside a mark: what stood in the first one stays as words.
            (OPEN, Some(words)) => {
                is_broken = true;
                push(&mut out.text, &std::mem::take(words));
            }
            (CLOSE, None) => is_broken = true,
            (CLOSE, Some(words)) => {
                let words = std::mem::take(words);
                inside = None;
                // A space that the model put inside the mark stays a space: two words never run together.
                if words.starts_with(char::is_whitespace) {
                    push(&mut out.text, " ");
                }
                let from = units(&out.text);
                if is_hole(&words) {
                    out.holes.push(from);
                    out.text.push(HOLE);
                } else {
                    push(&mut out.text, words.trim());
                    out.words.push([from, units(&out.text)]);
                }
                if words.ends_with(char::is_whitespace) {
                    push(&mut out.text, " ");
                }
            }
            (c, Some(words)) => words.push(c),
            (c, None) => push(&mut out.text, c.encode_utf8(&mut [0; 4])),
        }
    }
    // A mark that never ends: its words are words of the translation all the same.
    if let Some(words) = inside {
        is_broken = true;
        push(&mut out.text, &words);
    }
    out.text.truncate(out.text.trim_end().len());
    out.all = is_broken || sent.mark_count() != Some((out.words.len(), out.holes.len())) || !in_place(&out);
    if out.all {
        out.words.clear();
        out.holes.clear();
    }
    out
}

/// In one row: every white space is one space, and there is none at the beginning or twice.
fn push(text: &mut String, more: &str) {
    for c in more.chars() {
        let c = if c.is_whitespace() { ' ' } else { c };
        if c != ' ' || !(text.is_empty() || text.ends_with(' ')) {
            text.push(c);
        }
    }
}

impl Unsure {
    /// How many words and holes get a mark: as many as there are different ones. `None` when there are too many.
    fn mark_count(&self) -> Option<(usize, usize)> {
        let mut holes = self.holes.clone();
        holes.sort_unstable();
        holes.dedup();
        (self.words.len() + self.holes.len() <= MOST_MARKS).then_some((self.words.len(), holes.len()))
    }
}

/// Whether every place lies in the text and says what it should: a word with a letter in it, or the sign of a hole.
fn in_place(read: &Marked) -> bool {
    let units: Vec<u16> = read.text.encode_utf16().collect();
    let word = |[from, to]: &[usize; 2]| {
        units.get(*from..*to).and_then(|word| String::from_utf16(word).ok()).is_some_and(|word| word.chars().any(char::is_alphanumeric))
    };
    let hole = |at: &usize| units.get(*at) == Some(&(HOLE as u16));
    read.words.iter().all(word) && read.holes.iter().all(hole)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_sign_that_stood_in_the_line_is_no_mark() {
        let marks = Unsure { words: vec![[9, 14]], holes: vec![] };
        assert_eq!(marks.mark("⟦sure⟧ : price fine").as_deref(), Some(" sure  : ⟦price⟧ fine"));
    }

    #[test]
    fn a_space_that_the_model_put_inside_a_mark_is_not_lost() {
        let sent = Unsure { words: vec![[3, 8]], holes: vec![9] };
        let read = read("We⟦ can't ⟧send⟦ … ⟧it", &sent);
        assert_eq!((read.text.as_str(), read.all), ("We can't send … it", false));
        assert_eq!((read.words, read.holes), (vec![[3, 8]], vec![14]));
        // And one that it did not put anywhere is not invented.
        let read = super::read("We⟦can't⟧send", &Unsure { words: vec![[3, 8]], holes: vec![] });
        assert_eq!((read.text.as_str(), read.words), ("Wecan'tsend", vec![[2, 7]]));
    }

    #[test]
    fn an_end_a_hole_and_a_beginning_at_the_same_place_stand_in_that_order() {
        let marks = Unsure { words: vec![[0, 2], [3, 5]], holes: vec![3, 3] };
        assert_eq!(marks.mark("we go now").as_deref(), Some("⟦we⟧  ⟦…⟧ ⟦go⟧ now"));
        let marks = Unsure { words: vec![[0, 2]], holes: vec![2] };
        assert_eq!(marks.mark("we go").as_deref(), Some("⟦we⟧ ⟦…⟧  go"));
    }
}
