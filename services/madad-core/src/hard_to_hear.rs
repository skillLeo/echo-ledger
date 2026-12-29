//! Whether a line is hard to hear, and why. Such a line goes to all three ears, also without a price or a name in it.
//!
//! Pure: no clock, no sound, no network. It only looks at what ear 1 says of its words anyway: when each was said, and how sure
//! the engine was of it. It changes no word and says nothing about which reading is right.
//!
//! It is closed until somebody opens it ([`HardToHear::open`]): closed, no line is hard, and nothing is kept.

use std::collections::VecDeque;

use crate::key_facts::guess_lang;
use crate::settle::NOT_SURE;

/// So many letters a second people say when they talk freely and are not in a hurry, without their pauses, by the words of ear 1.
/// Measured on meetings and talks, not on people who read aloud: they say more letters a second in Urdu. Arabic and Urdu are
/// written without their short vowels, so they have fewer than English.
const USUAL: f64 = 14.4;
const USUAL_URDU: f64 = 10.5;
const USUAL_ARABIC: f64 = 10.5;
/// Faster than usual by this much is fast.
const FAST: f64 = 1.15;
/// Nobody says so many letters a second: then the times are wrong.
const TOO_FAST: f64 = 40.0;
/// Fewer letters or words than this say nothing about a speed.
const LEAST_LETTERS: usize = 12;
const LEAST_WORDS: usize = 3;
/// A digit is said with about so many letters.
const DIGIT: usize = 4;
/// A longer quiet than this between two words is a pause (as in `madad_ear::cut`), and the rest of it is no speaking. Not less:
/// Soniox ends a word with the beginning of its last sound, so somebody who draws the words out would seem to pause after each.
const PAUSE_MS: u64 = 450;
/// How fast a person usually speaks is known after so many lines, and it is the middle of so many at most.
const FROM_LINES: usize = 5;
const LAST_LINES: usize = 20;

/// One word of a line, as ear 1 sent it.
#[derive(Clone, Copy)]
pub struct Said<'a> {
    pub text: &'a str,
    pub start_ms: Option<u64>,
    pub end_ms: Option<u64>,
    /// How sure the engine was, 0 to 1. None: it doesn't say.
    pub conf: Option<f64>,
}

/// Why a line is hard to hear. Nothing of it: it is not, as far as anybody knows.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Hard {
    /// The engine was not sure of a word.
    pub not_sure: bool,
    /// The engine says of no word how sure it was, so nobody knows.
    pub not_known: bool,
    /// Said faster than this person usually speaks, or than people usually do.
    pub fast: bool,
}

impl Hard {
    pub fn is_hard(self) -> bool {
        self.not_sure || self.not_known || self.fast
    }
}

/// One side of one call: it knows how fast this person usually speaks.
#[derive(Clone, Debug, Default)]
pub struct HardToHear {
    is_open: bool,
    /// Letters a second in their last lines, the newest one last.
    speeds: VecDeque<f64>,
}

impl HardToHear {
    pub fn open() -> Self {
        HardToHear { is_open: true, speeds: VecDeque::new() }
    }

    /// The next finished line of this person.
    pub fn line(&mut self, words: &[Said]) -> Hard {
        let mut said = words.iter().filter(|word| word.text.chars().any(char::is_alphanumeric)).peekable();
        if !self.is_open || said.peek().is_none() {
            return Hard::default();
        }
        let sure: Vec<f64> = said.filter_map(|word| word.conf.filter(|conf| (0.0..=1.0).contains(conf))).collect();
        let speed = speed(words);
        let fast = speed.is_some_and(|speed| speed > self.usual(words) * FAST);
        if let Some(speed) = speed {
            if self.speeds.len() == LAST_LINES {
                self.speeds.pop_front();
            }
            self.speeds.push_back(speed);
        }
        Hard { not_sure: sure.iter().any(|conf| *conf < NOT_SURE), not_known: sure.is_empty(), fast }
    }

    /// Somebody who always hurries is as hard to follow as somebody who hurries now: what people usually do counts for both.
    fn usual(&self, words: &[Said]) -> f64 {
        let text = words.iter().map(|word| word.text).collect::<Vec<_>>().join(" ");
        let people = match guess_lang(&text) {
            "ar" => USUAL_ARABIC,
            "ur" => USUAL_URDU,
            _ => USUAL,
        };
        if self.speeds.len() < FROM_LINES {
            return people;
        }
        let mut speeds: Vec<f64> = self.speeds.iter().copied().collect();
        speeds.sort_by(f64::total_cmp);
        speeds[speeds.len() / 2].min(people)
    }
}

/// Letters a second, without the pauses. None: too little was said, or the times are missing or wrong.
fn speed(words: &[Said]) -> Option<f64> {
    let letters: usize = words.iter().map(|word| letters(word.text)).sum();
    if words.len() < LEAST_WORDS || letters < LEAST_LETTERS {
        return None;
    }
    let times: Vec<(u64, u64)> = words.iter().map(|word| word.start_ms.zip(word.end_ms)).collect::<Option<_>>()?;
    if times.iter().any(|(start, end)| end < start) || times.windows(2).any(|two| two[1].0 < two[0].0) {
        return None;
    }
    let steps = times.windows(2).map(|two| two[1].0 - two[0].0 - two[1].0.saturating_sub(two[0].1).saturating_sub(PAUSE_MS));
    let last = times.last().map_or(0, |(start, end)| end - start);
    let ms = steps.sum::<u64>() + last;
    Some(letters as f64 * 1_000.0 / ms as f64).filter(|speed| *speed <= TOO_FAST)
}

/// The letters somebody says. The signs over and under Arabic letters are none.
fn letters(word: &str) -> usize {
    let is_sign = |c: char| ('\u{64b}'..='\u{65f}').contains(&c) || c == '\u{670}';
    word.chars().filter(|c| c.is_alphanumeric() && !is_sign(*c)).map(|c| if c.is_numeric() { DIGIT } else { 1 }).sum()
}
