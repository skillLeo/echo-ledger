//! A number that is far away from the last one for the same thing: "the website is 5,000 riyals", and later "500 for the website". Both ears
//! may have heard it wrong in the same way, so it gets a mark and a question with both, and nobody changes it.
//!
//! When two numbers are for the same thing:
//!
//! | | Example | Far from |
//! |---|---|---|
//! | The same digits with other zeros, one of them with a money | "5,000 riyals" … "500 then", "16,000 ريال" … "ستة عشر" | 10 times |
//! | One word in common, in the same part of both lines | "الموقع بخمسة آلاف" … "نص ألف للموقع" | 8 to 125 times |
//!
//! And when they are not, or the distance is meant: another money or another "a month", a count or a percent said close by that explains it
//! ("10 boxes", "10% now"), a bare number that was just said as a percent, a number that was just said so before, and a last number for the same
//! thing that is near. The borders were chosen
//! by counting on whole talks. Nothing here knows a word of a talk.

use madad_core::value::num_str;
use madad_translate::about;

use super::text::{Text, has_lists};
use super::words::lists;
use crate::record::{Fact, Reading};

/// Two numbers with a word in common are far from each other from here on. Beyond the second one they are for two things: 45 boxes and
/// 94,000 riyals.
const FAR: (f64, f64) = (8.0, 125.0);
/// So many lines back the same digits are the same number: with a money, and without one, when only the next answer can mean it.
const LINES_WITH_MONEY: usize = 12;
const LINES_BARE: usize = 2;
/// The same digits say something only when one of the two numbers is a price or as large as one: 5 and 50 are two counts.
const LARGE: f64 = 100.0;
/// A count that explains the distance stands in one of these lines before the number, or right before the older one.
const LINES_OF_A_COUNT: usize = 3;
/// How far back a word in common is looked for: some twenty minutes. So a call of three hours costs no more than a short one.
pub const LINES_BACK: usize = 200;

/// A line of the call as the record has it now.
#[derive(Clone, Copy)]
pub struct SaidLine<'a> {
    pub text: &'a str,
    pub lang: &'a str,
    pub facts: &'a [Fact],
}

/// The number of a reading, when it is one that can be ten times too large.
fn size(kind: &str, reading: &Reading) -> Option<f64> {
    let kind = reading.kind.as_deref().unwrap_or(kind);
    let value = reading.value.as_ref()?.as_f64()?;
    (matches!(kind, "amount" | "number" | "percent" | "duration") && value > 0.0).then_some(value)
}

fn sizes(fact: &Fact) -> impl Iterator<Item = (f64, &Reading)> {
    fact.readings.iter().filter_map(|reading| Some((size(&fact.kind, reading)?, reading)))
}

fn times(a: f64, b: f64) -> f64 {
    if a > b { a / b } else { b / a }
}

/// 5,000 and 500 and 0.5 have the same.
fn digits(value: f64) -> String {
    num_str(value).replace('.', "").trim_matches('0').to_string()
}

fn is_near(a: f64, b: f64) -> bool {
    (a - b).abs() < 1e-6 * a.abs().max(1.0)
}

/// Whether two numbers may be for one thing at all, by their kind, their money and their "a month".
fn can_be_compared(new: &Fact, value: f64, old: &Fact, before: f64) -> bool {
    let counts = |fact: &Fact| matches!(fact.kind.as_str(), "percent" | "duration");
    if (counts(new) || counts(old)) && new.kind != old.kind {
        return false;
    }
    if new.per.as_ref().zip(old.per.as_ref()).is_some_and(|(a, b)| a != b) {
        return false;
    }
    match (&new.unit, &old.unit) {
        (Some(a), Some(b)) => a == b,
        (None, None) => true,
        // One is bare: when it is small it counts something, "two jackets", and is no price.
        (unit, _) => (if unit.is_none() { value } else { before }) >= LARGE || digits(value) == digits(before),
    }
}

/// The words of the part of the line in which the fact stands, without those of any fact.
fn words_beside(line: &SaidLine, fact: &Fact) -> Vec<String> {
    let text = Text::new(line.text, line.lang);
    let Some(at) = text.span(fact.in_shown) else { return Vec::new() };
    let places: Vec<_> = line.facts.iter().filter_map(|fact| text.span(fact.in_shown)).collect();
    let is_in_a_fact = |k: usize| places.iter().any(|(from, to)| (*from..*to).contains(&k));
    let ends = |k: usize| matches!(text.chars[k], '.' | ',' | ';' | ':' | '!' | '?' | '،' | '؛' | '؟' | '۔' | '\n') && !is_in_a_fact(k);
    let from = (0..at.0).rev().find(|k| ends(*k)).map_or(0, |k| k + 1);
    let to = (at.1..text.chars.len()).find(|k| ends(*k)).unwrap_or(text.chars.len());
    let is_ours = |start: usize, end: usize| start >= from && end <= to && !is_in_a_fact(start);
    text.words.iter().filter(|word| is_ours(word.start, word.end) && !word.word.contains(|c: char| c.is_ascii_digit())).filter_map(|word| thing(&word.text)).collect()
}

/// What a word names. `None` for a small word, a coin, "yes" or "about": they stand beside every number.
fn thing(word: &str) -> Option<String> {
    if lists().is_small(word) { None } else { about(word) }
}

fn is_one_word(a: &str, b: &str) -> bool {
    let is_long = a.chars().count().min(b.chars().count()) >= 4;
    a == b || (is_long && (a.starts_with(b) || b.starts_with(a)))
}

/// Whether a count or a percent of these lines makes the one number out of the other: 50 riyals, 10 boxes, 500 riyals.
fn is_explained<'a>(times: f64, lines: impl Iterator<Item = &'a SaidLine<'a>>, own: [&Fact; 2]) -> bool {
    lines.flat_map(|line| line.facts).filter(|fact| !own.iter().any(|one| std::ptr::eq(*one, *fact))).any(|fact| {
        sizes(fact).any(|(value, _)| if fact.kind == "percent" { is_near(times * value, 100.0) } else { value > 1.0 && is_near(times, value) })
    })
}

/// The last number for the same thing, when number `k` of the line is far away from it. `before`: the lines before it, the newest first.
pub fn last_of_the_same(line: SaidLine, k: usize, before: &[SaidLine]) -> Option<Reading> {
    let fact = line.facts.get(k)?;
    let value = fact.readings.first().and_then(|reading| size(&fact.kind, reading))?;
    // Only one reading, and in words that we can read.
    if fact.readings.len() != 1 || !has_lists(line.lang) {
        return None;
    }
    let before = &before[..before.len().min(LINES_BACK)];
    // "I pay fifty percent first." "Fifteen or fifty?"
    let is_percent = |old: &Fact| old.kind == "percent" && sizes(old).any(|(size, _)| is_near(size, value));
    if fact.kind == "number" && fact.unit.is_none() && before.iter().take(LINES_OF_A_COUNT).flat_map(|line| line.facts).any(is_percent) {
        return None;
    }
    let has_money = |old: &Fact| fact.unit.is_some() || old.unit.is_some();
    let mine = words_beside(&line, fact);
    let mut digits_of: Option<(f64, usize, &Fact)> = None;
    let mut word_of: Option<(usize, f64, usize, &Fact)> = None;
    for (n, old_line) in before.iter().enumerate() {
        // The last number of a line is the last one that was said.
        for old in old_line.facts.iter().rev() {
            // An open question has all of its readings, and the nearest one counts: whoever says one of them again is not far away.
            let Some(size) = sizes(old).map(|(size, _)| size).min_by(|a, b| times(*a, value).total_cmp(&times(*b, value))) else { continue };
            if !can_be_compared(fact, value, old, size) {
                continue;
            }
            let far = times(value, size);
            let is_price = matches!((fact.kind.as_str(), old.kind.as_str()), ("amount" | "number", "amount" | "number"));
            let lines = if has_money(old) { LINES_WITH_MONEY } else { LINES_BARE };
            if is_price && n < LINES_WITH_MONEY && is_near(far, 1.0) {
                return None;
            }
            if digits_of.is_none() && is_price && n < lines && value.max(size) >= LARGE && digits(value) == digits(size) {
                digits_of = Some((far, n, old));
            }
            if !mine.is_empty() {
                let theirs = words_beside(old_line, old);
                let same = mine.iter().filter(|word| theirs.iter().any(|other| is_one_word(word, other))).count();
                if same > word_of.map_or(0, |(most, ..)| most) {
                    word_of = Some((same, far, n, old));
                }
            }
        }
    }
    let word_of = word_of.map(|(_, far, n, old)| (far, n, old));
    // The last number for the same thing is near: so this one is right, whatever another number looks like.
    if word_of.is_some_and(|(far, ..)| far < FAR.0) {
        return None;
    }
    let by_digits = digits_of.filter(|(far, ..)| *far >= FAR.0);
    let by_word = word_of.filter(|(far, ..)| *far <= FAR.1);
    let is_meant = |(far, n, old): &(f64, usize, &Fact)| {
        let close = std::iter::once(&line).chain(&before[..before.len().min(LINES_OF_A_COUNT)]).chain(before.iter().skip(*n).take(2));
        is_explained(*far, close, [fact, old])
    };
    let (_, _, old) = by_digits.filter(|one| !is_meant(one)).or(by_word.filter(|one| !is_meant(one)))?;
    let first = old.readings.first()?;
    let kind = first.kind.clone().or_else(|| Some(old.kind.clone())).filter(|kind| *kind != fact.kind);
    Some(Reading { kind, ears: 1, ..first.clone() })
}

#[cfg(test)]
mod tests {
    use madad_core::names::NameList;

    use super::*;
    use crate::facts::{HeardLine, finished};

    /// What the last line of a talk is asked with, for each of its numbers that is far away.
    fn asked(lang: &str, talk: &[&str]) -> Vec<String> {
        let names = NameList::new(&[]);
        let lines: Vec<(String, Vec<Fact>)> = talk
            .iter()
            .map(|text| finished(&HeardLine { text, lang, start_ms: 0, end_ms: 1_000, words: &[] }, &names))
            .map(|(shown, facts)| (shown.text, facts))
            .collect();
        let mut said: Vec<SaidLine> = lines.iter().map(|(text, facts)| SaidLine { text, lang, facts }).collect();
        let last = said.pop().unwrap();
        said.reverse();
        (0..last.facts.len()).filter_map(|k| last_of_the_same(last, k, &said)).map(|reading| reading.text).collect()
    }

    fn check(rows: &[(&str, &[&str], &[&str])]) {
        let wrong: Vec<String> = rows.iter().map(|(lang, talk, wanted)| (lang, talk, wanted, asked(lang, talk))).filter(|(_, _, wanted, got)| got != *wanted).map(|(lang, talk, wanted, got)| format!("{lang} {talk:#?}\n  wanted {wanted:?}, got {got:?}")).collect();
        assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), rows.len(), wrong.join("\n"));
    }

    #[test]
    fn ten_times_the_last_number_for_the_same_thing_is_asked() {
        check(&[
            ("en", &["The website is 5,000 riyals.", "Okay.", "So 500 riyals for the website."], &["5,000 riyals"]),
            ("en", &["The website is 500 riyals.", "So the website is 5,000 riyals."], &["500 riyals"]),
            ("en", &["The website is five thousand riyals.", "Fine, five hundred then."], &["5,000 riyals"]),
            ("en", &["We need 300 chairs in the hall.", "You said 30 chairs, right?"], &["300"]),
            ("en", &["The discount is 5 percent.", "With the discount of 50 percent."], &["5%"]),
            ("ar", &["الموقع بخمسة آلاف ريال.", "طيب.", "يعني الموقع بخمسمية ريال."], &["5,000 ريال"]),
            ("ar", &["السعر ستين ألف ريال.", "تمام، ستة آلاف ريال."], &["60,000 ريال"]),
            ("ar", &["نحتاج ثلاثمية كرسي للقاعة.", "ثلاثين كرسي للقاعة، صح؟"], &["300"]),
            ("ur", &["ویب سائٹ کے پانچ ہزار ریال ہوں گے۔", "ٹھیک ہے۔", "ویب سائٹ کے پانچ سو ریال۔"], &["5,000 ریال"]),
            ("ur", &["پلاٹ کے بیس لاکھ روپے مانگ رہے ہیں۔", "دو لاکھ روپے ٹھیک ہیں۔"], &["2,000,000 روپے"]),
            ("ur-Latn", &["website ke 5000 riyal honge.", "theek hai, website ke 500 riyal."], &["5,000 riyal"]),
            ("ar", &["الـ website بخمسة آلاف ريال.", "أوكي، الـ website بخمسمية ريال."], &["5,000 ريال"]),
            ("ur", &["website کا budget 5,000 ریال ہے۔", "تو website کے 500 ریال۔"], &["5,000 ریال"]),
        ]);
    }

    /// Many say only "sixteen" for 16,000. Nobody knows whether they do, so it is asked.
    #[test]
    fn a_thousand_that_is_left_out_is_asked() {
        check(&[
            ("en", &["The website is 16,000 riyals.", "Okay, sixteen."], &["16,000 riyals"]),
            ("ar", &["التطبيق بستة عشر ألف ريال.", "أوكي، ستة عشر."], &["16,000 ريال"]),
            ("ur", &["ایپ کے سولہ ہزار ریال ہیں۔", "ٹھیک ہے، سولہ۔"], &["16,000 ریال"]),
        ]);
    }

    /// Far away on purpose, or for another thing.
    #[test]
    fn a_number_that_is_meant_so_is_not_asked() {
        check(&[
            ("en", &["The rent is 5,000 riyals a month.", "So the rent is 60,000 riyals a year."], &[]),
            ("en", &["The website is 5,000 riyals.", "With 10 percent now, that is 500 riyals for the website."], &[]),
            ("en", &["One box is 50 riyals.", "We take 10 boxes.", "So 500 riyals for the boxes."], &[]),
            ("en", &["The website is 5,000 riyals.", "The website is 500 dollars."], &[]),
            ("en", &["The website is 5,000 riyals.", "Send it to 2 people."], &[]),
            ("en", &["The website is 5,000 riyals.", "The hosting is 350 riyals."], &[]),
            ("en", &["The website is 5,000 riyals.", "The website is 4,000 riyals."], &[]),
            ("en", &["The deposit is 450 riyals.", "The website is 5,000 riyals.", "The deposit is 500 riyals."], &[]),
            ("en", &["The hosting is 500 riyals.", "The website is 5,000 riyals and it is ready.", "Yes, 500 riyals for the hosting."], &[]),
            // The bare fifty is the percent that was just said, and with a money it is none.
            ("en", &["Yes, five thousand. I can pay fifty percent first.", "Just to be sure: fifteen, one-five, or fifty, five-zero?"], &[]),
            ("en", &["The website is 5,000 riyals.", "I pay 50 percent first.", "So the website is 50 riyals."], &["5,000 riyals"]),
            ("ar", &["نعم، خمسة آلاف. أستطيع دفع خمسين بالمية أولًا.", "للتأكد فقط: خمسة عشر أم خمسون؟"], &[]),
            ("ur", &["جی ہاں، پانچ ہزار۔ میں پہلے پچاس فیصد دے سکتا ہوں۔", "صرف تصدیق کے لیے: پندرہ یا پچاس؟"], &[]),
            ("ar", &["الإيجار خمسة آلاف ريال بالشهر.", "يعني الإيجار ستين ألف ريال بالسنة."], &[]),
            ("ar", &["الكرتون بخمسين ريال.", "نبي عشرة كراتين.", "يعني خمسمية ريال للكراتين."], &[]),
            ("ur", &["کرایہ پانچ ہزار ریال مہینہ ہے۔", "یعنی کرایہ ساٹھ ہزار ریال سالانہ۔"], &[]),
            ("ur", &["ایک ڈبہ پچاس ریال کا ہے۔", "ہمیں دس ڈبے چاہئیں۔", "تو ڈبوں کے پانچ سو ریال۔"], &[]),
        ]);
    }

    /// Two hundred lines and more cost nothing, and words that nobody can read say nothing.
    #[test]
    fn a_long_call_and_strange_words_change_nothing() {
        let mut talk = vec!["The website is 5,000 riyals."];
        talk.extend(["Good, and how is the family?"; LINES_BACK]);
        talk.push("The website is 700 riyals and 70 riyals.");
        assert_eq!(asked("en", &talk), Vec::<String>::new());
        for text in ["", "٥٠٠", "🙂 500 🙂 5,000", "ß漢 500 riyals", "500 riyals 5,000 riyals 50,000 riyals"] {
            for lang in ["en", "ar", "ur", "ur-Latn", "hi", ""] {
                asked(lang, &[text, text, "The website is 5,000 riyals.", text]);
            }
        }
    }
}
