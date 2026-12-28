//! Urdu that an engine took for Hindi and wrote in Hindi letters, in Urdu letters.
//!
//! - [`in_urdu_letters`] writes letter by letter, for the eye. It is the table of the caption window (`desktop/src/lib/devanagari.ts`)
//!   and of the phone (`Devanagari.kt`).
//! - [`for_a_vote`] is for a second ear, whose words decide whether a number is sure. Letter by letter is not good enough there:
//!   सत्तर, 70, becomes ستتر, which is 77, and न, "not", a letter that nobody reads. So the words of `data/hindi_words.json` come first,
//!   and an answer in which a number, a "not", a day or a name of the call is still open says nothing at all.

use std::collections::{HashMap, HashSet};
use std::sync::OnceLock;

use serde_json::Value as J;
use unicode_normalization::UnicodeNormalization;

use crate::data::{number_words, strings};
use crate::names::sounds;
use crate::text::{arabic_letters, fold};

/// `data/hindi_words.json`: Urdu words, each with the ways an engine writes it in Hindi letters.
pub const HINDI_WORDS: &str = include_str!("../data/hindi_words.json");

/// The dot under a consonant, and the sign for no vowel behind it.
const DOT: char = '\u{093c}';
const NO_VOWEL: char = '\u{094d}';
/// The two signs for a vowel through the nose.
const NASAL: char = '\u{0902}';
const NASAL_TOO: char = '\u{0901}';
/// So many letters of a word that may have lost their dot are tried in every way.
const DOTS_TRIED: usize = 5;

/// Whether a letter or a sign of Hindi stands in it.
pub fn has_hindi_letters(text: &str) -> bool {
    text.chars().any(|c| matches!(c, '\u{0900}'..='\u{097f}' | '\u{1cd0}'..='\u{1cff}' | '\u{a8e0}'..='\u{a8ff}'))
}

/// What a second ear heard in an Urdu line, in Urdu letters. `None`: a number, a "not", a day or a name in it could be another one, so this
/// ear says nothing. `names`: the names of the call as the engine got them. A text without Hindi letters stays as it is.
pub fn for_a_vote(text: &str, names: &[String]) -> Option<String> {
    if !has_hindi_letters(text) {
        return Some(text.to_owned());
    }
    let (words, names) = (words(), Names::new(names));
    let mut urdu = String::with_capacity(text.len());
    let mut hindi = String::new();
    // One sign more than there is, so that the last word ends as well.
    for c in text.chars().map(Some).chain([None]) {
        if let Some(c) = c.filter(|c| is_in_a_word(*c) || (is_a_joiner(*c) && !hindi.is_empty())) {
            hindi.push(c);
            continue;
        }
        if !hindi.is_empty() {
            urdu.push_str(&words.write(&hindi, &names)?);
            hindi.clear();
        }
        if let Some(c) = c {
            urdu.push_str(&in_urdu_letters(c.encode_utf8(&mut [0; 4])));
        }
    }
    (!has_hindi_letters(&urdu)).then_some(urdu)
}

/// The letters and signs that make a word: no digit, no full stop.
fn is_in_a_word(c: char) -> bool {
    matches!(c, '\u{0900}'..='\u{0963}' | '\u{0970}'..='\u{097f}')
}

/// Signs without a width that part or join two letters.
fn is_a_joiner(c: char) -> bool {
    matches!(c, '\u{200c}' | '\u{200d}')
}

/// The words that are never written letter by letter.
struct HindiWords {
    /// By [`one_way`] of the Hindi word.
    urdu: HashMap<String, String>,
    /// Words that are a "not" or something else, in the same writing.
    open: HashSet<String>,
    /// [`rough`] of the numbers of three consonants and more: what looks like one and is none of `urdu` is a number that nobody knows.
    like_a_number: HashSet<String>,
    /// What the app reads as a number, a "not", a day of the week or a month, folded.
    facts: HashSet<String>,
}

fn words() -> &'static HindiWords {
    static WORDS: OnceLock<HindiWords> = OnceLock::new();
    WORDS.get_or_init(|| {
        let lists: J = serde_json::from_str(HINDI_WORDS).expect("data/hindi_words.json is valid JSON");
        let facts = words_of_facts();
        let open = strings(&lists["open"]).iter().map(|hindi| one_way(hindi)).collect();
        let mut words = HindiWords { urdu: HashMap::new(), open, like_a_number: HashSet::new(), facts };
        for (list, carries) in [("facts", true), ("ordinary", false)] {
            for (urdu, written) in lists[list].as_object().into_iter().flatten() {
                for hindi in strings(written) {
                    if carries && words.facts.contains(&fold(urdu, "ur")) && consonants(&hindi) > 2 {
                        words.like_a_number.insert(rough(&hindi));
                    }
                    words.urdu.insert(one_way(&hindi), urdu.clone());
                }
            }
        }
        words
    })
}

/// The words in `data/number_words.json` that a word written letter by letter must not turn into.
fn words_of_facts() -> HashSet<String> {
    let lists = number_words();
    let numbers = &lists["numbers"]["ur"];
    let mut all: Vec<String> = Vec::new();
    for list in ["value", "scale", "prefix_part", "before_scale", "ordinal"] {
        all.extend(numbers[list].as_object().into_iter().flatten().map(|(word, _)| word.clone()));
    }
    for list in ["hundred", "half", "quarter"] {
        all.extend(strings(&numbers[list]));
    }
    all.extend(strings(&lists["meaning"]["negation"]["ur"]));
    for list in ["weekday", "month"] {
        all.extend(lists["when"][list].as_object().into_iter().flatten().flat_map(|(_, words)| strings(words)));
    }
    all.iter().map(|word| fold(word, "ur")).collect()
}

impl HindiWords {
    /// One Hindi word in Urdu letters. `None`: it may be another number, "not", day or name than its letters say.
    fn write(&self, hindi: &str, names: &Names) -> Option<String> {
        let written = one_way(hindi);
        if let Some(urdu) = self.urdu.get(&written) {
            return Some(urdu.clone());
        }
        let urdu = in_urdu_letters(&once(hindi));
        let is_open = self.open.contains(&written)
            || self.facts.contains(&fold(&urdu, "ur"))
            || consonants(hindi) > 2 && self.like_a_number.contains(&rough(hindi))
            || names.may_stand_for(hindi, &urdu);
        (!is_open).then_some(urdu)
    }
}

/// One way of writing for all: without the dots under letters, which engines often leave out (हजार, हज़ार), and with one sign for a vowel
/// through the nose (पाँच, पांच; पन्द्रह, पंद्रह).
fn one_way(hindi: &str) -> String {
    let signs: Vec<char> = hindi.nfd().filter(|c| *c != DOT && !is_a_joiner(*c)).map(|c| if c == NASAL_TOO { NASAL } else { c }).collect();
    let mut word = String::with_capacity(hindi.len());
    let mut at = 0;
    while at < signs.len() {
        let through_the_nose = matches!(signs[at], 'न' | 'म' | 'ण' | 'ञ' | 'ङ') && signs.get(at + 1) == Some(&NO_VOWEL) && signs.get(at + 2).is_some_and(|c| ('क'..='भ').contains(c));
        word.push(if through_the_nose { NASAL } else { signs[at] });
        at += if through_the_nose { 2 } else { 1 };
    }
    word
}

/// The word with a doubled consonant written once, as Urdu does: अच्छा is اچھا, not اچچھا.
fn once(hindi: &str) -> String {
    let signs: Vec<char> = hindi.nfd().collect();
    let dotted = |at: usize| usize::from(signs.get(at + 1) == Some(&DOT));
    let mut word = String::with_capacity(hindi.len());
    let mut at = 0;
    while at < signs.len() {
        let sign = at + 1 + dotted(at);
        let next = sign + 1;
        let is_twice = signs.get(sign) == Some(&NO_VOWEL)
            && signs.get(next).is_some_and(|c| is_a_consonant(*c) && (signs[at] == *c && dotted(at) == dotted(next) || with_breath(signs[at]) == Some(*c)));
        if is_twice {
            at = next;
            continue;
        }
        word.push(signs[at]);
        at += 1;
    }
    word
}

fn is_a_consonant(c: char) -> bool {
    ('क'..='ह').contains(&c)
}

/// The same consonant with breath behind it: च and छ.
fn with_breath(c: char) -> Option<char> {
    let pairs = [('क', 'ख'), ('ग', 'घ'), ('च', 'छ'), ('ज', 'झ'), ('ट', 'ठ'), ('ड', 'ढ'), ('त', 'थ'), ('द', 'ध'), ('प', 'फ'), ('ब', 'भ')];
    pairs.iter().find(|(plain, _)| *plain == c).map(|(_, breath)| *breath)
}

fn consonants(hindi: &str) -> usize {
    once(hindi).chars().filter(|c| is_a_consonant(*c)).count()
}

/// The sounds of a word without what engines often write in another way: long and short vowels, doubled consonants, dots, the nose.
fn rough(hindi: &str) -> String {
    let sound = |c: char| match c {
        'इ' | 'ई' | 'ए' | 'ऐ' | '\u{093f}' | '\u{0940}' | '\u{0947}' | '\u{0948}' => Some('i'),
        'उ' | 'ऊ' | 'ओ' | 'औ' | '\u{0941}' | '\u{0942}' | '\u{0949}'..='\u{094c}' => Some('u'),
        'अ' | 'आ' | '\u{093e}' => Some('a'),
        c => is_a_consonant(c).then_some(c),
    };
    once(hindi).chars().filter_map(sound).collect()
}

/// The words of the names of a call, for somebody who only hears them.
struct Names {
    /// In Urdu or Arabic letters, by [`heard_alike`].
    alike: HashSet<String>,
    /// In English letters, by their consonants. One with fewer than three fits too many words.
    sounds: HashSet<Vec<String>>,
}

impl Names {
    fn new(names: &[String]) -> Self {
        let (arabic, english): (Vec<&str>, Vec<&str>) = names.iter().flat_map(|name| name.split_whitespace()).partition(|word| arabic_letters(word));
        Names {
            alike: arabic.into_iter().map(heard_alike).collect(),
            sounds: english.into_iter().map(sounds).filter(|sounds| sounds.len() > 2).collect(),
        }
    }

    /// Whether a name may stand here although these letters say another word: engines leave out the dots, and काजिम is Kajim or Kazim.
    /// `urdu`: the word as its letters say it.
    fn may_stand_for(&self, hindi: &str, urdu: &str) -> bool {
        if self.alike.is_empty() && self.sounds.is_empty() {
            return false;
        }
        let signs: Vec<char> = once(hindi).chars().collect();
        let without_a_dot = |at: &usize| matches!(signs[*at], 'क' | 'ख' | 'ग' | 'ज' | 'फ' | 'ड' | 'ढ') && signs.get(at + 1) != Some(&DOT);
        let open: Vec<usize> = (0..signs.len()).filter(without_a_dot).take(DOTS_TRIED).collect();
        let own = (heard_alike(urdu), sounds(urdu));
        (1..1_usize << open.len()).any(|dots| {
            let mut with_dots = String::new();
            for (at, sign) in signs.iter().enumerate() {
                with_dots.push(*sign);
                if open.iter().position(|place| *place == at).is_some_and(|bit| (dots >> bit) & 1 == 1) {
                    with_dots.push(DOT);
                }
            }
            let other = in_urdu_letters(&with_dots);
            let (alike, sounds) = (heard_alike(&other), sounds(&other));
            alike != own.0 && self.alike.contains(&alike) || sounds != own.1 && self.sounds.contains(&sounds)
        })
    }
}

/// An Urdu word as it is heard: ص, س and ث are one sound.
fn heard_alike(urdu: &str) -> String {
    let mut word = String::new();
    for c in fold(urdu, "ur").chars() {
        let c = match c {
            'ص' | 'ث' => 'س',
            'ض' | 'ذ' | 'ظ' => 'ز',
            'ط' => 'ت',
            'ح' => 'ه',
            'ع' | 'آ' => 'ا',
            c => c,
        };
        if !word.ends_with(c) {
            word.push(c);
        }
    }
    word
}

/// `text` with Urdu that an engine wrote in Hindi letters in Urdu letters, letter by letter, as the caption window and the
/// phone write it. Anything else stays as it is.
pub fn in_urdu_letters(text: &str) -> String {
    if !has_hindi_letters(text) {
        return text.to_string();
    }
    let is_letter = |c: Option<&char>| c.is_some_and(|c| ('\u{0900}'..='\u{0963}').contains(c) || ('\u{0971}'..='\u{097f}').contains(c));
    let chars: Vec<char> = text.chars().collect();
    let mut urdu = String::with_capacity(text.len());
    let mut at = 0;
    while at < chars.len() {
        let c = chars[at];
        let starts = !is_letter(at.checked_sub(1).and_then(|before| chars.get(before)));
        let dotted = chars.get(at + 1) == Some(&DOT);
        let ends = !is_letter(chars.get(at + 1 + usize::from(dotted)));
        at += 1;
        // A consonant with a dot under it is another letter, written as one sign or as two.
        if let Some(letter) = with_dot(c, dotted) {
            urdu.push_str(letter);
            at += usize::from(dotted);
            continue;
        }
        let letter = match c {
            'क' => "ک", 'ख' => "کھ", 'ग' => "گ", 'घ' => "گھ", 'ङ' | 'ञ' | 'ण' | 'न' => "ن",
            'च' => "چ", 'छ' => "چھ", 'ज' => "ج", 'झ' => "جھ", 'ट' => "ٹ", 'ठ' => "ٹھ", 'ड' => "ڈ", 'ढ' => "ڈھ",
            'त' => "ت", 'थ' => "تھ", 'द' => "د", 'ध' => "دھ", 'प' => "پ", 'फ' => "پھ", 'ब' => "ب", 'भ' => "بھ",
            'म' => "م", 'य' => "ی", 'र' | 'ऋ' | 'ॠ' | '\u{0943}' | '\u{0944}' => "ر", 'ल' | 'ऌ' | 'ॡ' | '\u{0962}' | '\u{0963}' => "ل", 'व' => "و", 'श' | 'ष' => "ش", 'स' => "س",
            'ह' | '\u{0903}' => "ہ", 'आ' | 'ऑ' | 'ऒ' => "آ", 'अ' | 'ऄ' | 'ॲ' | '\u{093e}' => "ا", '\u{0940}' => "ی",
            'इ' => if starts { "ا" } else { "ئ" },
            'ई' => if starts { "ای" } else { "ئی" },
            'उ' => if starts { "ا" } else { "ؤ" },
            'ऊ' | 'ओ' | 'औ' => if starts { "او" } else { "ؤ" },
            'ए' | 'ऐ' | 'ऍ' | 'ऎ' => if starts { "اے" } else { "ئے" },
            '\u{0942}' | '\u{0949}'..='\u{094c}' => "و",
            '\u{0945}'..='\u{0948}' => if ends { "ے" } else { "ی" },
            '\u{0902}' => if ends { "ں" } else { "ن" },
            '\u{0901}' => "ں",
            // Short vowels and the sign for no vowel are not written.
            '\u{093f}' | '\u{0941}' | '\u{094d}' | DOT => "",
            '।' | '॥' => "۔",
            _ => {
                urdu.push(match c {
                    '\u{0966}'..='\u{096f}' => char::from(b'0' + (c as u32 - 0x0966) as u8),
                    c => c,
                });
                continue;
            }
        };
        urdu.push_str(letter);
    }
    urdu
}

/// The Urdu letter of a consonant with a dot under it.
fn with_dot(c: char, dotted: bool) -> Option<&'static str> {
    Some(match (c, dotted) {
        ('क', true) | ('\u{0958}', _) => "ق",
        ('ख', true) | ('\u{0959}', _) => "خ",
        ('ग', true) | ('\u{095a}', _) => "غ",
        ('ज', true) | ('\u{095b}', _) => "ز",
        ('ड', true) | ('\u{095c}', _) => "ڑ",
        ('ढ', true) | ('\u{095d}', _) => "ڑھ",
        ('फ', true) | ('\u{095e}', _) => "ف",
        ('य', true) | ('\u{095f}', _) => "ی",
        ('न', true) | ('\u{0929}', _) => "ن",
        ('र', true) | ('\u{0931}', _) => "ر",
        ('ळ', true) | ('\u{0934}' | '\u{0933}', _) => "ل",
        _ => return None,
    })
}
