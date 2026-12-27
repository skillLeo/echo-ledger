//! A word beside a day that is no month of the lists but sounds like one: "the 9th of Ogust", تسعة أقصطس. An engine that has heard the
//! month writes such words. Alone it says nothing for certain, so the reader leaves it out. It counts where one ear has the day alone and
//! another one the same day with such a word: then the month is a second reading.

use std::collections::HashMap;
use std::sync::OnceLock;

use crate::data::{number_words, strings};
use crate::key_facts::{Fact, read};
use crate::names::{apart, sound_masks};
use crate::text::{Token, fold, slice, tokens};

/// Shorter words sound like too many others: "may" and "my", "June" and Jan.
const SOUNDS: usize = 3;
/// From so many sounds on one of them may be another one: سبتمبل for سبتمبر.
const SOUNDS_FOR_ANOTHER: usize = 5;
/// So many words may stand between the day and its month: "9th of the month Ogust".
const NEAR: usize = 3;
/// Words that stand beside many numbers and sound like November and August.
const OTHER_WORDS: [&str; 7] = ["number", "نمبر", "extra", "ایکسٹرا", "ایکسترا", "إكسترا", "اكسترا"];

struct Months {
    /// Each word of the lists as the reader compares it, its sounds and its month.
    words: HashMap<String, (Vec<u64>, u8)>,
    /// The usual name of each month in Latin letters and in Arabic ones.
    names: HashMap<u8, [String; 2]>,
}

fn months() -> &'static Months {
    static MONTHS: OnceLock<Months> = OnceLock::new();
    MONTHS.get_or_init(|| {
        let mut out = Months { words: HashMap::new(), names: HashMap::new() };
        for (month, words) in number_words()["when"]["month"].as_object().into_iter().flatten() {
            let Ok(month) = month.parse::<u8>() else { continue };
            let words = strings(words);
            let first = |latin: bool| words.iter().find(|word| word.is_ascii() == latin).cloned();
            if let (Some(latin), Some(arabic)) = (first(true), first(false)) {
                let latin = latin[..1].to_uppercase() + &latin[1..];
                out.names.insert(month, [latin, arabic]);
            }
            out.words.extend(words.iter().map(|word| (fold(word, "ar"), (sound_masks(word), month))));
        }
        out
    })
}

/// A strange word that sounds like a month.
#[derive(Debug, Clone)]
pub struct Strange {
    /// Its characters in the text, `[from, to)`.
    pub at: (usize, usize),
    pub month: u8,
    /// The day beside it with this month. Its place in the text holds the word too.
    pub date: Fact,
}

/// The day of a fact that may be one and has no month: "the 9th", 9.
pub fn day_alone(fact: &Fact) -> Option<u8> {
    if !matches!(fact.kind.as_str(), "number" | "date") {
        return None;
    }
    // A date is a text for the reader, a number is a number.
    fact.value.py_str().parse::<f64>().ok().filter(|day| day.fract() == 0.0 && (1.0..=31.0).contains(day)).map(|day| day as u8)
}

/// The day and the month of a date that has both.
pub fn day_and_month(fact: &Fact) -> Option<(u8, u8)> {
    let words = fact.value.py_str();
    let (day, month) = words.split_once('-').filter(|_| fact.kind == "date")?;
    Some((day.parse().ok()?, month.parse().ok()?))
}

/// One of the two says the same day as the other one, and only one of them says its month. That is a doubt about the month: "the 14th" and
/// "14 August" can be one day, but nobody has heard so.
pub fn is_in_one(one: &Fact, two: &Fact) -> bool {
    let is = |whole: &Fact, bare: &Fact| day_and_month(whole).is_some_and(|(day, _)| day_alone(bare) == Some(day));
    is(one, two) || is(two, one)
}

/// Whether this word sounds like this month, in whatever letters it is written, or is one of its names.
pub fn sounds_like(word: &str, month: u8) -> bool {
    let own = sound_masks(word);
    let far = usize::from(own.len() >= SOUNDS_FOR_ANOTHER);
    let is_it = |(sounds, m): &(Vec<u64>, u8)| *m == month && sounds.len() == own.len() && apart(&own, sounds) <= far;
    !own.is_empty() && months().words.values().any(is_it)
}

/// Whether word `n` stands beside the words `[from, to)`.
pub fn is_near(n: usize, (from, to): (usize, usize)) -> bool {
    n + NEAR >= from && n < to + NEAR
}

fn words_of(words: &[Token], fact: &Fact) -> (usize, usize) {
    let from = words.partition_point(|word| word.end as i64 <= fact.start);
    (from, words.partition_point(|word| (word.start as i64) < fact.end).max(from))
}

/// Whether a word beside this day of the text sounds like the month: then this ear heard the month too and wrote it in its own way.
pub fn is_said_beside(text: &str, lang: &str, day: &Fact, month: u8) -> bool {
    let (words, chars) = (tokens(text, lang), text.chars().collect::<Vec<char>>());
    let at = words_of(&words, day);
    words.iter().enumerate().any(|(n, word)| is_near(n, at) && sounds_like(&slice(&chars, word.start, word.end), month))
}

/// Whether the text has this day somewhere without the month, in whatever way that is written.
pub fn has_day_without(text: &str, lang: &str, day: u8, month: u8) -> bool {
    read(text, Some(lang)).iter().any(|fact| day_alone(fact) == Some(day) && !is_said_beside(text, lang, fact, month))
}

/// Every strange word of the text that sounds like one month and stands beside a day, so that the reader makes a date of the two when the
/// month has its right name: "9th of Ogust" and "Ogust 9", and never "9 people, Ogust".
pub fn strange(text: &str, lang: &str) -> Vec<Strange> {
    let facts = read(text, Some(lang));
    let days: Vec<&Fact> = facts.iter().filter(|fact| day_alone(fact).is_some()).collect();
    if days.is_empty() {
        return Vec::new();
    }
    let words = tokens(text, lang);
    let is_at = |fact: &Fact, (from, to): (usize, usize)| fact.start < to as i64 && (from as i64) < fact.end;
    let chars: Vec<char> = text.chars().collect();
    let mut found: Vec<Strange> = Vec::new();
    for (n, word) in words.iter().enumerate() {
        let at = (word.start, word.end);
        if !days.iter().any(|day| is_near(n, words_of(&words, day))) || facts.iter().any(|fact| is_at(fact, at)) {
            continue;
        }
        let Some(month) = strange_month(&slice(&chars, at.0, at.1)) else { continue };
        let Some(names) = months().names.get(&month) else { continue };
        let name = &names[usize::from(!chars[at.0].is_ascii())];
        let changed = format!("{}{name}{}", slice(&chars, 0, at.0), slice(&chars, at.1, chars.len()));
        let (from, end) = (at.0 as i64, (at.0 + name.chars().count()) as i64);
        // From a place in the changed text to the same one in this text.
        let back = |place: i64, inside: usize| match place {
            place if place <= from => place,
            place if place < end => inside as i64,
            place => place - end + at.1 as i64,
        };
        for mut date in read(&changed, Some(lang)) {
            if !(date.start < end && from < date.end) {
                continue;
            }
            (date.start, date.end) = (back(date.start, at.0), back(date.end, at.1));
            let is_its_day = |day: &&Fact| day_and_month(&date) == day_alone(day).map(|day| (day, month)) && is_at(day, (date.start as usize, date.end as usize));
            let is_new = !found.iter().any(|other| other.date.start < date.end && date.start < other.date.end);
            if is_new && days.iter().copied().any(|day| is_its_day(&day)) {
                date.text = slice(&chars, date.start as usize, date.end as usize);
                found.push(Strange { at, month, date });
            }
        }
    }
    found
}

/// The one month that a word sounds like which is no month itself.
fn strange_month(word: &str) -> Option<u8> {
    let own = sound_masks(word);
    let simple = fold(word, "ar");
    if own.len() < SOUNDS || months().words.contains_key(&simple) || OTHER_WORDS.iter().any(|other| fold(other, "ar") == simple) {
        return None;
    }
    let of = |far: usize| {
        let mut out: Vec<u8> = months().words.values().filter(|(sounds, _)| sounds.len() == own.len() && apart(&own, sounds) == far).map(|(_, m)| *m).collect();
        out.sort_unstable();
        out.dedup();
        out
    };
    let same = of(0);
    let out = if same.is_empty() && own.len() >= SOUNDS_FOR_ANOTHER { of(1) } else { same };
    if let [month] = out[..] { Some(month) } else { None }
}

/// A text with the right name of the month in the place of every such word.
pub struct Usual {
    pub text: String,
    /// Each word that changed: its place in the old text, and how long the name is.
    changes: Vec<((usize, usize), usize)>,
}

impl Usual {
    pub fn of(text: &str, lang: &str) -> Self {
        let chars: Vec<char> = text.chars().collect();
        let (mut out, mut at, mut changes) = (String::new(), 0, Vec::new());
        for one in strange(text, lang) {
            let Some(names) = months().names.get(&one.month) else { continue };
            let name = &names[usize::from(!chars[one.at.0].is_ascii())];
            out.push_str(&slice(&chars, at, one.at.0));
            out.push_str(name);
            changes.push((one.at, name.chars().count()));
            at = one.at.1;
        }
        out.push_str(&slice(&chars, at, chars.len()));
        Usual { text: out, changes }
    }

    /// A place of the old text in this one.
    pub fn place(&self, (from, to): (usize, usize)) -> (usize, usize) {
        let moved = |place: usize, is_end: bool| {
            let mut now = place as i64;
            for ((start, end), long) in &self.changes {
                if *end <= place {
                    now += *long as i64 - (end - start) as i64;
                } else if *start < place {
                    now = now - (place - start) as i64 + if is_end { *long as i64 } else { 0 };
                }
            }
            usize::try_from(now).unwrap_or(0)
        };
        (moved(from, false), moved(to, true))
    }

    /// A word of the old text as it stands in this one, when an engine has given it by itself: "Ogust," is "August,".
    pub fn word(&self, old: &str, word: &str) -> String {
        let chars: Vec<char> = old.chars().collect();
        let mut out = word.to_owned();
        for ((from, to), long) in &self.changes {
            let start = self.place((*from, *to)).0;
            let name: String = self.text.chars().skip(start).take(*long).collect();
            out = out.replace(&slice(&chars, *from, *to), &name);
        }
        out
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn dates(text: &str, lang: &str) -> Vec<(String, String)> {
        strange(text, lang).into_iter().map(|one| (one.date.value.py_str(), one.date.text)).collect()
    }

    #[test]
    fn a_strange_word_is_a_month_only_beside_a_day() {
        for (lang, text, date, words) in [
            ("en", "We pay on the 9th of Ogust.", "9-8", "9th of Ogust"),
            ("en", "Back on Oktober 7, not before.", "7-10", "Oktober 7"),
            ("ar", "التسليم يوم تسعة أقصطس.", "9-8", "يوم تسعة أقصطس"),
            ("ar", "العقد يخلص 12 سبتمبل، تمام؟", "12-9", "12 سبتمبل"),
            ("ur", "شادی 25 Desember کو ہے۔", "25-12", "25 Desember"),
        ] {
            assert_eq!(dates(text, lang), [(date.to_owned(), words.to_owned())], "{text}");
        }
        for (lang, text) in [
            ("en", "We pay on the 9th of August."),
            ("en", "Ogust is hot."),
            ("en", "The 9 people of Ogust Trading come."),
            ("en", "Flat number 11, extra 8."),
            ("en", "Agent 8, server 2, driver 3."),
            ("ar", "نحتاج 8 أكثر."),
            ("ar", "يوم خمسة بعد الظهر."),
            ("ur", "ہمیں 8 ایکسٹرا چاہیے، فلیٹ نمبر 11 میں۔"),
        ] {
            assert_eq!(dates(text, lang), [], "{text}");
        }
    }

    #[test]
    fn the_usual_name_keeps_every_other_place() {
        let old = "Oktober 7th and the 9th of Ogust, then 500 riyals.";
        let new = Usual::of(old, "en");
        assert_eq!(new.text, "October 7th and the 9th of August, then 500 riyals.");
        let (chars, now): (Vec<char>, Vec<char>) = (old.chars().collect(), new.text.chars().collect());
        for (words, same) in [("7th", "7th"), ("9th of Ogust", "9th of August"), ("500 riyals", "500 riyals"), ("Oktober 7th", "October 7th")] {
            let from = old.find(words).unwrap();
            let (from, to) = new.place((from, from + words.len()));
            assert_eq!(slice(&now, from, to), same, "{words}");
        }
        assert_eq!(slice(&chars, 0, 7), "Oktober");
        assert_eq!((new.word(old, "Ogust,"), new.word(old, "riyals.")), ("August,".to_owned(), "riyals.".to_owned()));
    }

    #[test]
    fn only_one_of_the_two_says_the_month() {
        let date = |value: &str| Fact::new("date", value, None);
        let number = Fact::new("number", 14.0, None);
        assert!(is_in_one(&date("14"), &date("14-8")) && is_in_one(&date("14-8"), &number));
        assert!(!is_in_one(&date("14-8"), &date("14-8")) && !is_in_one(&date("14"), &number) && !is_in_one(&date("15"), &date("14-8")));
    }
}
