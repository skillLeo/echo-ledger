//! A number word in a spelling that no list has: چوتر for چوہتر, پاچ for پانچ. Engines write new ones every day, so such a word is
//! compared by its letters with all the number words of the lists. That is no reading of it: it only says which numbers the word
//! may be, and whoever asks needs another reason, the number that the other ear heard there.

/// A number word of the lists.
pub(crate) struct Spelling {
    pub letters: Vec<char>,
    /// The first word of the list with this number.
    pub usual: String,
    pub value: f64,
    pub role: Role,
}

/// What a number word is in a number.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum Role {
    /// Five, fifty, two hundred.
    Number,
    /// Hundred, thousand.
    Scale,
    /// ساڑھے, پونے: a part before the number.
    Part,
    /// Fifth.
    Ordinal,
}

/// A number that a word may be.
#[derive(Clone, Copy)]
pub(crate) struct Near {
    /// How many letters are wrong; one that is hardly heard, or that sounds nearly like the right one, counts less.
    pub wrong: f64,
    pub spelling: &'static Spelling,
}

/// The next number is so much farther from the word: then it is this one.
pub(crate) const CLEARLY: f64 = 0.5;

/// The numbers that `word` may be, the nearest first, each once. `word` is folded.
pub(crate) fn near_numbers(word: &str, all: &'static [Spelling]) -> Vec<Near> {
    let letters: Vec<char> = word.chars().collect();
    let mut near: Vec<Near> = Vec::new();
    for spelling in all {
        let longer = letters.len().max(spelling.letters.len());
        let most = (longer as f64 / 4.0).clamp(0.5, 1.5);
        let Some(wrong) = apart(&letters, &spelling.letters, most) else { continue };
        match near.iter_mut().find(|n| n.spelling.role == spelling.role && n.spelling.value == spelling.value) {
            Some(n) => n.wrong = n.wrong.min(wrong),
            None => near.push(Near { wrong, spelling }),
        }
    }
    near.sort_by(|x, y| x.wrong.total_cmp(&y.wrong));
    near
}

/// How many letters two spellings differ in, or None when it is more than `most`.
fn apart(x: &[char], y: &[char], most: f64) -> Option<f64> {
    if x.len().abs_diff(y.len()) as f64 * 0.5 > most {
        return None;
    }
    let mut row: Vec<f64> = vec![0.0; y.len() + 1];
    for (j, q) in y.iter().enumerate() {
        row[j + 1] = row[j] + lost(*q);
    }
    for p in x {
        let mut corner = row[0];
        row[0] += lost(*p);
        let mut least = row[0];
        for (j, q) in y.iter().enumerate() {
            let here = (corner + changed(*p, *q)).min(row[j + 1] + lost(*p)).min(row[j] + lost(*q));
            corner = row[j + 1];
            row[j + 1] = here;
            least = least.min(here);
        }
        if least > most {
            return None;
        }
    }
    let wrong = row[y.len()];
    (wrong <= most).then_some(wrong)
}

/// A vowel, a breath, an "n" and a ڑ are hardly heard: پاچ is پانچ, ساہے ساڑھے.
fn lost(c: char) -> f64 {
    if is_soft(c) || matches!(c, 'ن' | 'n' | 'ڑ') { 0.5 } else { 1.0 }
}

fn changed(x: char, y: char) -> f64 {
    if x == y {
        return 0.0;
    }
    if is_soft(x) && is_soft(y) {
        return 0.5;
    }
    if matches!((x, y), ('ر', 'ڑ') | ('ڑ', 'ر')) {
        return 0.25;
    }
    match (sound(x), sound(y)) {
        (Some((a, m)), Some((b, n))) if a == b => if m == n { 0.25 } else { 0.5 },
        _ => 1.0,
    }
}

fn is_soft(c: char) -> bool {
    matches!(c, 'ا' | 'آ' | 'و' | 'ي' | 'ه' | 'ع' | 'a' | 'e' | 'i' | 'o' | 'u' | 'y' | 'h')
}

/// Letters of one place in the mouth, and which of them are one sound.
fn sound(c: char) -> Option<(u8, u8)> {
    Some(match c {
        'ت' | 'ط' | 'ٹ' | 't' => (1, 0),
        'د' | 'ڈ' | 'd' => (1, 1),
        'ڑ' => (1, 2),
        'س' | 'ص' | 'ث' | 's' => (2, 0),
        'ز' | 'ذ' | 'ض' | 'ظ' | 'z' => (2, 1),
        'ش' => (2, 2),
        'ق' | 'ك' | 'k' | 'q' | 'c' => (3, 0),
        'گ' | 'g' => (3, 1),
        'ب' | 'b' => (4, 0),
        'پ' | 'p' => (4, 1),
        'ج' | 'j' => (5, 0),
        'چ' => (5, 1),
        'ف' | 'f' => (6, 0),
        'v' => (6, 1),
        'ر' | 'r' => (7, 0),
        _ => return None,
    })
}

#[cfg(test)]
mod tests {
    use crate::compare::{TRIES, two_ears};
    use crate::key_facts::{read, spellings};
    use crate::spelled::Role;
    use crate::text::fold;

    /// The numbers a word may be, the nearest first.
    fn near(word: &str, lang: &str) -> Vec<f64> {
        super::near_numbers(&fold(word, lang), spellings(lang, word.is_ascii())).iter().map(|n| n.spelling.value).collect()
    }

    #[test]
    fn words_that_engines_wrote() {
        for (word, value) in [
            ("چوتر", 74.0),
            ("باتر", 72.0),
            ("تیہتر", 73.0),
            ("انہاسی", 79.0),
            ("تیرانوے", 93.0),
            ("چوبن", 54.0),
            ("گیار", 11.0),
            ("گیارے", 11.0),
            ("پاچ", 5.0),
            ("دھائی", 2.5),
            ("ڈیٹھ", 1.5),
            ("ہزاد", 1000.0),
            ("سڑھسٹھ", 67.0),
            ("چھہاسٹھ", 66.0),
            ("چھانوے", 96.0),
            ("سنتی", 37.0),
        ] {
            assert_eq!(near(word, "ur").first(), Some(&value), "{word}: {:?}", near(word, "ur"));
        }
        assert!(near("سون", "ur").contains(&100.0));
        assert_eq!(near("ستسين", "ar").first(), Some(&60.0));
        assert_eq!(near("eigthy", "en").first(), Some(&80.0));
    }

    #[test]
    fn words_that_may_be_two_numbers() {
        let both = |word: &str, x: f64, y: f64| near(word, "ur").contains(&x) && near(word, "ur").contains(&y);
        assert!(both("اتیس", 29.0, 31.0) && both("چھالیس", 40.0, 46.0) && both("ساتھ", 7.0, 60.0) && both("سٹھسٹھ", 67.0, 68.0));
    }

    /// بارہ ہزار and چار ہزار are both plain words: no two of them are ever one number because their letters are near to each other.
    #[test]
    fn two_plain_numbers_that_differ_are_always_a_question() {
        let mut wrong = Vec::new();
        for (lang, thousand) in [("ur", "ہزار"), ("ar", "ألف"), ("en", "thousand")] {
            let mut words: Vec<(f64, &str)> = Vec::new();
            for one in spellings(lang, lang == "en").iter().filter(|s| s.role == Role::Number && (1.0..100.0).contains(&s.value) && s.value.fract() == 0.0) {
                if words.iter().all(|(value, _)| *value != one.value) {
                    words.push((one.value, &one.usual));
                }
            }
            assert!(words.len() > 25, "{lang}: {}", words.len());
            for (x, one) in &words {
                for (_, two) in words.iter().filter(|(y, _)| y != x) {
                    let lines = [format!("{one} {thousand}"), format!("{two} {thousand}")];
                    // nobody says "one thousand" in Arabic with a word for the one: it is no number there
                    let is_said = lang != "ar" || lines.iter().all(|line| !read(line, Some(lang)).is_empty());
                    if is_said && two_ears(&lines[0], &lines[1], lang).doubts.is_empty() {
                        wrong.push(lines.join(" / "));
                    }
                }
            }
        }
        assert!(wrong.is_empty(), "{}: {}", wrong.len(), wrong.join(", "));
    }

    /// An engine that hangs writes the same words again and again. A line of more than a thousand words is no line and nothing of it is read
    /// anew, and in a shorter one the work has an end.
    #[test]
    fn a_line_full_of_misspelled_numbers_costs_no_more_than_another() {
        let read_anew = |times: usize| {
            let (one, two) = ("قیمت 74,000 روپے ".repeat(times), "قیمت چوتر ہزار روپے ".repeat(times));
            two_ears(&one, &two, "ur").second.iter().filter(|f| f.guessed && f.value.num() == Some(74_000.0)).count()
        };
        assert_eq!(read_anew(2), 2);
        let long = read_anew(240);
        assert!((1..=TRIES).contains(&long), "{long}");
        assert_eq!(read_anew(260), 0);
    }

    #[test]
    fn words_that_are_like_no_number() {
        for word in ["کفتان", "رقم", "کرایہ", "قیمت", "میٹنگ", "ڈرائیور", "صرف"] {
            assert!(near(word, "ur").is_empty(), "{word}: {:?}", near(word, "ur"));
        }
    }
}
