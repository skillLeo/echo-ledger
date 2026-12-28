//! Urdu that an engine took for Hindi and wrote in Hindi letters, in Urdu letters.
//!
//! - [`in_urdu_letters`] writes letter by letter, for the eye. It is the table of the caption window (`desktop/src/lib/devanagari.ts`)
//!   and of the phone (`Devanagari.kt`).
//! - [`for_a_vote`] is for a second ear, whose words decide whether a number is sure. Letter by letter is not good enough there:
//!   सत्तर, 70, becomes ستتر, which is 77, and न, "not", a letter that nobody reads. So the words of `data/hindi_words.json` come first,
//!   and an answer in which a number, a "not", a day or a name of the call is still open says nothing at all. No list has every spelling:
//!   where ear 1 has lost a number word too, "fifty" in a spelling that nobody knows would make both ears agree on a thousand. So a word
//!   that nobody knows may not stand in front of a hundred or a thousand or behind it, whatever it is, and beside another number not when
//!   it sounds nearly like a number (`is_a_number_open`). The number beside it may stand in English letters too: "चार hundred बारा".

use std::collections::{HashMap, HashSet};
use std::sync::OnceLock;

use serde_json::Value as J;
use unicode_normalization::UnicodeNormalization;

use crate::data::{as_heard, number_words, strings};
use crate::names::sounds;
use crate::text::{Token, arabic_letters, fold, tokens};

/// `data/hindi_words.json`: Urdu words, each with the ways an engine writes it in Hindi letters.
pub const HINDI_WORDS: &str = include_str!("../data/hindi_words.json");

/// The dot under a consonant, and the sign for no vowel behind it.
const DOT: char = '\u{093c}';
const NO_VOWEL: char = '\u{094d}';
/// The two signs for a vowel through the nose.
const NASAL: char = '\u{0902}';
const NASAL_TOO: char = '\u{0901}';
/// ऑ inside a word, for English words: नॉट is ناٹ, and letter by letter نوٹ.
const OPEN_O: char = '\u{0949}';
const LONG_A: char = '\u{093e}';
/// So many letters of a word that may be another one are tried in every way.
const LETTERS_TRIED: usize = 6;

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
    let mut doubtful = Vec::new();
    // One sign more than there is, so that the last word ends as well.
    for c in text.chars().map(Some).chain([None]) {
        if let Some(c) = c.filter(|c| is_in_a_word(*c) || (is_a_joiner(*c) && !hindi.is_empty())) {
            hindi.push(c);
            continue;
        }
        if !hindi.is_empty() {
            let word = words.write(&hindi, &names)?;
            let start = urdu.chars().count();
            urdu.push_str(&word.urdu);
            if let Some(doubt) = word.doubt {
                doubtful.push(Doubtful { start, end: urdu.chars().count(), doubt });
            }
            hindi.clear();
        }
        if let Some(c) = c {
            urdu.push_str(&in_urdu_letters(c.encode_utf8(&mut [0; 4])));
        }
    }
    (!has_hindi_letters(&urdu) && !words.is_a_number_open(&urdu, &doubtful)).then_some(urdu)
}

/// Why a word may be a number that nobody reads.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Doubt {
    /// An everyday word of the list that is one letter from a number: पास and पचास, 50.
    Listed,
    /// Not in the list, so it was written letter by letter.
    Unknown,
    /// Not in the list, and it sounds like a number, or nearly, however short it is.
    LikeANumber,
}

/// Such a word by its characters in the Urdu text.
struct Doubtful {
    start: usize,
    end: usize,
    doubt: Doubt,
}

/// One word in Urdu letters.
struct Written {
    urdu: String,
    doubt: Option<Doubt>,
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
    /// Words that are a fact or something else, in the same writing.
    open: HashSet<String>,
    /// [`rough`] of every number, "not", day and month of `urdu`, with and without its ह (उनहत्तर, उनत्तर).
    like_a_fact: HashSet<String>,
    /// The same of the numbers alone.
    like_a_number: HashSet<String>,
    /// The everyday words of `urdu` that are one letter from a longer number. Short ones are not here: के and से stand beside numbers all
    /// the time.
    may_be_a_number: HashSet<String>,
    read: Read,
}

/// What the app reads in Urdu letters (`data/number_words.json`), folded.
struct Read {
    numbers: HashSet<String>,
    /// A hundred, a thousand: the number in front of it is counted by it.
    scales: HashSet<String>,
    /// "And", which may stand inside a number: چار سو اور بارہ is 412.
    and: HashSet<String>,
    /// Money and percent.
    units: HashSet<String>,
    /// Numbers, "not", days of the week and months.
    facts: HashSet<String>,
}

fn words() -> &'static HindiWords {
    static WORDS: OnceLock<HindiWords> = OnceLock::new();
    WORDS.get_or_init(|| {
        let lists: J = serde_json::from_str(HINDI_WORDS).expect("data/hindi_words.json is valid JSON");
        let open = strings(&lists["open"]).iter().map(|hindi| one_way(hindi)).collect();
        let read = Read::new();
        let mut words = HindiWords { urdu: HashMap::new(), open, like_a_fact: HashSet::new(), like_a_number: HashSet::new(), may_be_a_number: HashSet::new(), read };
        for list in ["facts", "ordinary"] {
            for (urdu, written) in lists[list].as_object().into_iter().flatten() {
                for hindi in strings(written) {
                    if list == "facts" && words.read.is_a_fact(urdu) {
                        words.like_a_fact.extend(rough(&hindi));
                    }
                    if list == "facts" && words.read.is_a_number(urdu) {
                        words.like_a_number.extend(rough(&hindi).into_iter().filter(|sounds| !sounds.is_empty()));
                    }
                    words.urdu.insert(one_way(&hindi), urdu.clone());
                }
            }
        }
        let signs = |word: &str| word.chars().collect::<Vec<_>>();
        let numbers: Vec<Vec<char>> = words.urdu.iter().filter(|(_, urdu)| words.read.is_a_number(urdu)).map(|(hindi, _)| signs(hindi)).filter(|signs| signs.len() > 3).collect();
        let ordinary = words.urdu.iter().filter(|(_, urdu)| !words.read.is_a_fact(urdu));
        let near = ordinary.filter(|(hindi, _)| numbers.iter().any(|number| is_one_slip(&signs(hindi), number)));
        words.may_be_a_number = near.map(|(hindi, _)| hindi.clone()).collect();
        words
    })
}

impl Read {
    fn new() -> Self {
        let lists = number_words();
        // In an Urdu line the app reads English number words as well.
        let numbers = ["ur", "en"].map(|lang| &lists["numbers"][lang]);
        let folded = |words: Vec<String>| words.iter().map(|word| fold(word, "ur")).collect::<HashSet<_>>();
        let keys = |list: &str| numbers.iter().flat_map(|words| words[list].as_object().into_iter().flatten()).map(|(word, _)| word.clone()).collect::<Vec<_>>();
        let words = |list: &str| numbers.iter().flat_map(|words| strings(&words[list])).collect::<Vec<_>>();
        let each = |lists: &J| lists.as_object().into_iter().flatten().flat_map(|(_, words)| strings(words)).collect::<Vec<_>>();
        let mut scales = folded([keys("scale"), words("hundred")].concat());
        // 5k, 2 m: as `key_facts` reads them.
        scales.extend(["k", "m", "mn", "bn"].map(str::to_owned));
        let mut all = folded(["value", "prefix_part", "before_scale", "ordinal"].map(keys).concat());
        all.extend(folded(["half", "quarter", "point", "minus"].map(words).concat()));
        all.extend(scales.iter().cloned());
        let mut facts = folded(strings(&lists["meaning"]["negation"]["ur"]));
        facts.extend(folded([each(&lists["when"]["weekday"]), each(&lists["when"]["month"])].concat()));
        facts.extend(all.iter().cloned());
        let units = &lists["units"];
        let small = units["small_money"].as_object().into_iter().flatten().flat_map(|(_, coin)| strings(&coin["words"])).collect();
        // Of "Saudi riyal" the last word stands behind the number and what nobody knows.
        let units = [strings(&units["percent"]), each(&units["currency"]), small].concat();
        let units = units.iter().filter_map(|unit| unit.split_whitespace().next_back()).map(str::to_owned).collect();
        Read { numbers: all, scales, and: folded(words("and")), units: folded(units), facts }
    }

    /// Whether the app reads a number, a "not", a day of the week or a month in this word.
    fn is_a_fact(&self, urdu: &str) -> bool {
        is_in(&self.facts, urdu)
    }

    /// Whether the app reads this word as a number or as a part of one.
    fn is_a_number(&self, urdu: &str) -> bool {
        is_in(&self.numbers, urdu)
    }

    fn has_a_number(&self, token: &Token) -> bool {
        self.numbers.contains(&token.word) || token.word.chars().any(char::is_numeric)
    }

    /// Whether what stands behind it is counted to it: "four hundred", 400.
    fn counts_on(&self, token: &Token) -> bool {
        self.scales.contains(&token.word) || token.word.ends_with("00")
    }
}

/// Whether the word, or what the app takes it for, is one of these.
fn is_in(words: &HashSet<String>, urdu: &str) -> bool {
    let word = fold(urdu, "ur");
    let usual = || as_heard("ur").and_then(|all| all.get(&word)).is_some_and(|usual| words.contains(&usual.folded));
    words.contains(&word) || usual()
}

impl HindiWords {
    /// One Hindi word in Urdu letters. `None`: it may be another number, "not", day or name than its letters say.
    fn write(&self, hindi: &str, names: &Names) -> Option<Written> {
        let written = one_way(hindi);
        if let Some(urdu) = self.urdu.get(&written) {
            return Some(Written { urdu: urdu.clone(), doubt: self.may_be_a_number.contains(&written).then_some(Doubt::Listed) });
        }
        let urdu = in_urdu_letters(&once(hindi));
        let sounds = rough(hindi);
        let like_a_number = sounds.iter().any(|own| self.like_a_number.iter().any(|number| is_nearly(own, number)));
        // A short word sounds like a number too often. It counts only beside a number.
        let is_long = |sounds: &String| sounds.chars().filter(|c| is_a_consonant(*c)).count() > 2;
        let others = other_readings(hindi);
        let is_open = self.open.contains(&written)
            || self.read.is_a_fact(&urdu)
            || sounds.iter().any(|sounds| is_long(sounds) && self.like_a_fact.contains(sounds))
            || others.iter().any(|other| self.read.is_a_fact(other))
            || names.may_stand_for(&urdu, &others);
        let doubt = if like_a_number { Doubt::LikeANumber } else { Doubt::Unknown };
        (!is_open).then_some(Written { urdu, doubt: Some(doubt) })
    }

    /// Whether a word that nobody knows may be a part of a number: in front of a hundred or a thousand or behind it, between a number and
    /// its money or percent, or beside any number when it sounds nearly like one itself (पचास हाजर, 50,000).
    fn is_a_number_open(&self, urdu: &str, doubtful: &[Doubtful]) -> bool {
        if doubtful.is_empty() {
            return false;
        }
        let tokens = tokens(urdu, "ur");
        let doubt = |token: &Token| doubtful.iter().find(|word| word.start < token.end && token.start < word.end).map(|word| word.doubt);
        let doubts: Vec<Option<Doubt>> = tokens.iter().map(doubt).collect();
        // The nearest word that somebody knows. "And" may stand between: चार सौ और बारा.
        let is_known = |at: &usize| matches!(doubts[*at], None | Some(Doubt::Listed)) && !self.read.and.contains(&tokens[*at].word);
        (0..tokens.len()).any(|at| {
            let Some(own) = doubts[at] else { return false };
            let before = (0..at).rev().find(is_known).map(|at| &tokens[at]);
            let behind = (at + 1..tokens.len()).find(is_known).map(|at| &tokens[at]);
            let has_a_number = |token: Option<&Token>| token.is_some_and(|token| self.read.has_a_number(token));
            let next = tokens.get(at + 1).map(|token| &token.word);
            next.is_some_and(|next| self.read.scales.contains(next))
                || before.is_some_and(|before| self.read.counts_on(before))
                || own != Doubt::Listed && next.is_some_and(|next| self.read.units.contains(next)) && has_a_number(before)
                || own == Doubt::LikeANumber && (has_a_number(before) || has_a_number(behind))
        })
    }
}

/// Whether two words are the same, or one sign is more, less or another one.
fn is_one_slip(one: &[char], other: &[char]) -> bool {
    let same = one.iter().zip(other).take_while(|(a, b)| a == b).count();
    let rest = |word: &[char], from: usize| word.get(from..).unwrap_or_default().to_vec();
    one == other
        || one.len() == other.len() && rest(one, same + 1) == rest(other, same + 1)
        || one.len() + 1 == other.len() && rest(one, same) == rest(other, same + 1)
        || one.len() == other.len() + 1 && rest(one, same + 1) == rest(other, same)
}

/// Whether two words sound nearly the same ([`rough`]): one sound more, less or another one (बारा and बारह), or the same consonants, at
/// least two, with other vowels (हाजर and हज़ार).
fn is_nearly(one: &str, other: &str) -> bool {
    let consonants = |sounds: &str| sounds.chars().filter(|c| is_a_consonant(*c)).collect::<Vec<_>>();
    let signs = |sounds: &str| sounds.chars().collect::<Vec<_>>();
    consonants(one).len() > 1 && consonants(one) == consonants(other) || is_one_slip(&signs(one), &signs(other))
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

/// The sounds of a word without what engines often write in another way: long and short vowels, doubled consonants, dots, the nose, breath.
/// The second one is without its ह.
fn rough(hindi: &str) -> [String; 2] {
    let without_breath = |c: char| ('क'..='भ').find(|plain| with_breath(*plain) == Some(c)).unwrap_or(c);
    let sound = |c: char| match c {
        'इ' | 'ई' | 'ए' | 'ऐ' | '\u{093f}' | '\u{0940}' | '\u{0947}' | '\u{0948}' => Some('i'),
        'उ' | 'ऊ' | 'ओ' | 'औ' | '\u{0941}' | '\u{0942}' | '\u{0949}'..='\u{094c}' => Some('u'),
        'अ' | 'आ' | LONG_A => Some('a'),
        c => is_a_consonant(c).then(|| without_breath(c)),
    };
    let sounds: String = once(hindi).chars().filter_map(sound).collect();
    let without_h = sounds.replace('ह', "");
    [sounds, without_h]
}

/// What else the word may be in Urdu letters: engines leave out the dots, and फिफ्टी is ففٹی, काजिम Kajim or Kazim.
fn other_readings(hindi: &str) -> Vec<String> {
    let signs: Vec<char> = once(hindi).chars().collect();
    let may_be_another = |at: &usize| match signs[*at] {
        'क' | 'ख' | 'ग' | 'ज' | 'फ' | 'ड' | 'ढ' => signs.get(at + 1) != Some(&DOT),
        c => c == OPEN_O,
    };
    let open: Vec<usize> = (0..signs.len()).filter(may_be_another).take(LETTERS_TRIED).collect();
    let reading = |ways: usize| {
        let mut other = String::new();
        for (at, sign) in signs.iter().enumerate() {
            let is_other = open.iter().position(|place| *place == at).is_some_and(|bit| (ways >> bit) & 1 == 1);
            match (is_other, *sign) {
                (true, OPEN_O) => other.push(LONG_A),
                (true, sign) => other.extend([sign, DOT]),
                (false, sign) => other.push(sign),
            }
        }
        in_urdu_letters(&other)
    };
    (1..1_usize << open.len()).map(reading).collect()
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

    /// Whether a name may stand here although the letters say another word (`urdu`). `others`: what else they may be.
    fn may_stand_for(&self, urdu: &str, others: &[String]) -> bool {
        if self.alike.is_empty() && self.sounds.is_empty() {
            return false;
        }
        let own = (heard_alike(urdu), sounds(urdu));
        others.iter().any(|other| {
            let (alike, sounds) = (heard_alike(other), sounds(other));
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
