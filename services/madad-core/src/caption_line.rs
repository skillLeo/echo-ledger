//! Rules that keep one caption line calm. The engine changes its mind many times a second;
//! the reader must not see that.
//!
//! 1. Only whole words are shown. Half words from the engine wait for their end ([`whole_words`]).
//! 2. New words appear at once at the end of the line.
//! 3. The last two words may still change at once: the person is still saying them.
//! 4. A word further back changes only when the engine has said the new word in two messages in a row, or made it final.
//! 5. While the person speaks, the line never gets shorter. Extra old words leave only when the line is final.
//! 6. A final word changes at most twice: once when the line settles ([`CaptionLine::settle`]), because ear 2 hears
//!    better, and once after "listen again" ([`CaptionLine::correct`]). After that it never moves.
//! 7. A key fact (price, date, name, yes or no) stays grey until ear 2 has answered (`held`).
//! 8. The screen is painted at most 12 times a second, however many messages arrive (the app does this part).
//!
//! Each change comes back as an [`Op`], Python's tuple: `("add", i, text)`, `("change", i, old, new)`,
//! `("remove", i, text)`, `("settle", tag, old words, new words)`, `("correct", i, old, new)`.
//!
//! Where Python would crash: [`CaptionLine::correct`] with an index outside the line (Python: `IndexError`) changes
//! nothing and returns no op. A negative index counts from the end, as in Python, and the op keeps it as given.

use crate::difflib::SequenceMatcher;
use crate::text;

/// One word of the line (Python's `Word`).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Word {
    pub text: String,
    /// Python's `final` (a reserved word in Rust).
    pub is_final: bool,
    /// A key fact that waits for ear 2: grey.
    pub held: bool,
    pub red: bool,
    pub corrected: bool,
    /// What the engine says now, seen once.
    pub wish: Option<String>,
}

impl Word {
    /// Python's `Word(text, final)`.
    pub fn new(text: &str, is_final: bool) -> Self {
        Word { text: text.to_string(), is_final, ..Word::default() }
    }
}

/// One change of the line (Python's op tuples).
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Op {
    /// `("add", i, text)`: a new word at the end.
    Add { i: usize, text: String },
    /// `("change", i, old, new)`.
    Change { i: usize, from: String, to: String },
    /// `("remove", i, text)`: an extra old word leaves when the line is final.
    Remove { i: usize, text: String },
    /// `("settle", tag, old[a:b], words[c:d])`: tag is "replace", "delete" or "insert".
    Settle { tag: &'static str, from: Vec<String>, to: Vec<String> },
    /// `("correct", i, old, new)`: `i` as the caller gave it (it may count from the end).
    Correct { i: i64, from: String, to: String },
}

impl Op {
    /// The first item of Python's tuple: add, change, remove, settle or correct.
    pub fn what(&self) -> &'static str {
        match self {
            Op::Add { .. } => "add",
            Op::Change { .. } => "change",
            Op::Remove { .. } => "remove",
            Op::Settle { .. } => "settle",
            Op::Correct { .. } => "correct",
        }
    }
}

/// One caption line (Python's `CaptionLine`).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct CaptionLine {
    pub words: Vec<Word>,
    pub closed: bool,
    pub settled: bool,
    /// Words that changed while they were one of the last two.
    pub changes_at_end: usize,
    /// Words that changed further back: this is what makes people tired.
    pub changes_behind: usize,
}

impl CaptionLine {
    pub fn new() -> Self {
        CaptionLine::default()
    }

    /// The words, joined by one space.
    pub fn text(&self) -> String {
        self.words.iter().map(|w| w.text.as_str()).collect::<Vec<_>>().join(" ")
    }

    /// One engine message: `final_words` = all final words of this line so far, `moving` = the engine's present guess
    /// for the rest, `done` = the line is finished.
    pub fn update<S: AsRef<str>>(&mut self, final_words: &[S], moving: &[S], done: bool) -> Vec<Op> {
        let mut ops = Vec::new();
        let new: Vec<&str> = final_words.iter().chain(moving).map(AsRef::as_ref).collect();
        if self.closed {
            return ops;
        }
        for (i, &text) in new.iter().enumerate() {
            let is_final = i < final_words.len() || done;
            if i >= self.words.len() {
                self.words.push(Word::new(text, is_final));
                ops.push(Op::Add { i, text: text.to_string() });
                continue;
            }
            let near_end = i + 2 >= self.words.len();
            let w = &mut self.words[i];
            if w.is_final {
                continue; // rule 6: ear 1 may not change it any more
            }
            if w.text == text {
                w.wish = None;
                w.is_final = is_final;
                continue;
            }
            if is_final || near_end || w.wish.as_deref() == Some(text) {
                // rules 3 and 4
                ops.push(Op::Change { i, from: w.text.clone(), to: text.to_string() });
                if near_end {
                    self.changes_at_end += 1;
                } else {
                    self.changes_behind += 1;
                }
                w.text = text.to_string();
                w.wish = None;
                w.is_final = is_final;
            } else {
                w.wish = Some(text.to_string());
            }
        }
        if done {
            while self.words.len() > new.len() {
                if let Some(w) = self.words.pop() {
                    ops.push(Op::Remove { i: self.words.len(), text: w.text });
                }
            }
            self.closed = true;
        }
        ops
    }

    /// The line is finished and ear 2 has answered: grey becomes white. Only words that differ change, once, in one
    /// soft step. Words are matched (`difflib`), not counted, so one extra word does not move the whole line.
    pub fn settle<S: AsRef<str>>(&mut self, words: &[S]) -> Vec<Op> {
        if self.settled {
            return Vec::new();
        }
        self.settled = true;
        let old: Vec<String> = self.words.iter().map(|w| w.text.clone()).collect();
        let new: Vec<String> = words.iter().map(|w| w.as_ref().to_string()).collect();
        let ops = SequenceMatcher::new(&old, &new)
            .get_opcodes()
            .into_iter()
            .filter(|&(tag, ..)| tag != "equal")
            .map(|(tag, a, b, c, d)| Op::Settle { tag, from: old[a..b].to_vec(), to: new[c..d].to_vec() })
            .collect();
        self.words = new.iter().map(|w| Word::new(w, true)).collect();
        self.closed = true;
        ops
    }

    /// After "listen again". Works once for each word. `i` counts from the end when negative, as in Python.
    pub fn correct(&mut self, i: i64, text: &str) -> Vec<Op> {
        let len = i64::try_from(self.words.len()).unwrap_or(i64::MAX);
        let at = if i < 0 { i + len } else { i };
        let Some(w) = usize::try_from(at).ok().and_then(|at| self.words.get_mut(at)) else {
            return Vec::new(); // Python: IndexError
        };
        if w.corrected || w.text == text {
            return Vec::new();
        }
        let old = std::mem::replace(&mut w.text, text.to_string());
        w.corrected = true;
        vec![Op::Correct { i, from: old, to: text.to_string() }]
    }
}

/// Soniox sends small pieces: (" thou", true), ("sand", true), (" ri", false). A piece that starts with a space starts a
/// new word. A word is final only when every piece of it is final and the next word has started. Returns the final
/// words and the moving ones.
pub fn whole_words<S: AsRef<str>>(pieces: &[(S, bool)]) -> (Vec<String>, Vec<String>) {
    let mut words: Vec<(String, bool)> = Vec::new();
    for (piece, is_final) in pieces {
        let piece = piece.as_ref();
        if words.is_empty() || piece.chars().next().is_some_and(text::is_space) {
            words.push((String::new(), true));
        }
        if let Some(last) = words.last_mut() {
            last.0.push_str(text::strip(piece));
            last.1 = last.1 && *is_final;
        }
    }
    words.retain(|w| !w.0.is_empty());
    let mut n = 0;
    while n + 1 < words.len() && words[n].1 {
        n += 1;
    }
    let moving = words.split_off(n);
    (words.into_iter().map(|w| w.0).collect(), moving.into_iter().map(|w| w.0).collect())
}

/// One engine message for a line (`[final words, moving words, line finished]` in `data/caption_lines.json`).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Message {
    pub final_words: Vec<String>,
    pub moving: Vec<String>,
    pub done: bool,
}

/// How many words behind the last two would change if the window simply showed every message.
pub fn without_rules(messages: &[Message]) -> usize {
    let mut shown: Vec<&str> = Vec::new();
    let mut behind = 0;
    for m in messages {
        let new: Vec<&str> = m.final_words.iter().chain(&m.moving).map(String::as_str).collect();
        let back = shown.len().saturating_sub(2);
        behind += shown[..back].iter().enumerate().filter(|&(i, w)| i >= new.len() || new[i] != *w).count();
        shown = new;
    }
    behind
}
