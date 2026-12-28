//! One English word in two alphabets: ear 1 writes "printer" and ear 2 برينتر. The letters are other ones and the word is the same, so
//! there is nothing to ask. No list of words: each Latin letter has the few ways in which Arabic and Urdu write its sound, and a word is the
//! same one only when they give all of its letters, in their order, and none is left.
//!
//! Only for a word that is no fact. A number, a day, a "not" and a name have their own rules, and they never come here.

use madad_core::text::fold;

/// With fewer consonants another word is often written alike: "cable" and قبل (before), "later" and ليتر (a litre), "guard" and كارد (a card). So each
/// word needs as many, and a shorter one stays a doubt.
const CONSONANTS: usize = 4;
/// No word that anybody says is longer.
const LONGEST: usize = 40;

/// Whether these are the same words, one side in Latin letters and the other in Arabic ones. `lang`: of the line.
pub(super) fn same_word(one: &str, two: &str, lang: &str) -> bool {
    let (latin, arabic) = if one.chars().any(|c| c.is_ascii_alphabetic()) { (one, two) } else { (two, one) };
    // An English line may have an Urdu ear too, and its letters show it.
    let is_urdu = lang.starts_with("ur") || arabic.contains(['ٹ', 'ڈ', 'ڑ', 'پ', 'چ', 'گ', 'ں', 'ے', 'ہ', 'ھ', 'ک', 'ی']);
    let how = How { is_urdu, is_name: may_be_a_name(latin) };
    let (Some(latin), Some(arabic)) = (words_of(latin, true).and_then(before_latin), words_of(arabic, false)) else { return false };
    // بالانس is "balance", and it begins like "with the".
    before_arabic(&arabic).iter().any(|(before, arabic)| before.joined == latin.0.joined && is_same(&latin, (before, arabic), how))
}

#[derive(Clone, Copy)]
struct How {
    /// Urdu has a letter of its own for p, ch and g, and Arabic has none.
    is_urdu: bool,
    /// Salman and Suleman are two people, and Arabic writes no short vowel. So here none may be left out.
    is_name: bool,
}

/// A name that no list knows comes here as a word. It is written with a capital, and nobody says "the" before it. "Al" and "El" may be a part of it.
fn may_be_a_name(latin: &str) -> bool {
    let mut words = latin.split(|c: char| !c.is_alphanumeric() && c != '\u{0640}').filter(|word| !word.is_empty()).peekable();
    let is_the = words.peek().is_some_and(|word| word.eq_ignore_ascii_case("the") || !word.starts_with(|c: char| c.is_ascii()));
    !is_the && words.any(|word| word.starts_with(|c: char| c.is_ascii_uppercase()) && !matches!(word, "El" | "Al"))
}

fn is_same((before, latin): &(Before, Vec<Word>), (there, arabic): (&Before, &[Word]), how: How) -> bool {
    if latin.is_empty() && arabic.is_empty() {
        return before.the && there.the;
    }
    let sounds: Vec<Sounds> = latin.iter().map(|word| Sounds::of(word, how)).collect();
    if sounds.iter().any(|word| word.consonants < CONSONANTS) {
        return false;
    }
    if latin.len() == arabic.len() {
        return sounds.iter().zip(arabic).all(|(word, arabic)| word.has_vowel(arabic) && word.ends(vec![0], arabic).is_some_and(|ends| ends.contains(&arabic.len())));
    }
    // "Make-up" is two words in one alphabet and one in the other.
    let arabic = arabic.concat();
    let ends = sounds.iter().try_fold(vec![0], |from, word| word.ends(from, &arabic));
    sounds.iter().any(|word| word.has_vowel(&arabic)) && ends.is_some_and(|ends| ends.contains(&arabic.len()))
}

type Word = Vec<char>;

/// What Arabic writes in one piece with a word, before it: also when the word itself is in Latin letters, "والـ client".
#[derive(Default)]
struct Before {
    /// "And", "for" or "with": و, ل, ب.
    joined: Option<char>,
    the: bool,
}

const FORMS: [(&[char], Option<char>, bool); 7] = [
    (&['و', 'ا', 'ل'], Some('و'), true),
    (&['ب', 'ا', 'ل'], Some('ب'), true),
    (&['ل', 'ل'], Some('ل'), true),
    (&['ا', 'ل'], None, true),
    (&['و'], Some('و'), false),
    (&['ب'], Some('ب'), false),
    (&['ل'], Some('ل'), false),
];

/// The words of a text. `None`: other letters, a digit or an apostrophe stand between them, and "I'll" is no الـ. Before Latin letters Arabic
/// ones may stand.
fn words_of(text: &str, latin: bool) -> Option<Vec<Word>> {
    // No English word ends with the ں of کریں and پرسوں.
    if text.contains(['\'', '’', 'ں']) {
        return None;
    }
    let text = fold(text, "ar").replace('\u{0640}', "");
    let words: Vec<Word> = text.split(|c: char| !c.is_alphanumeric()).filter(|word| !word.is_empty()).map(|word| word.chars().collect()).collect();
    let is_arabic = |c: &char| !c.is_ascii() && c.is_alphabetic();
    let own = |n: usize, word: &Word| if latin && n == 0 { word.iter().take_while(|c| is_arabic(c)).count() } else { 0 };
    let is_right = |c: &char| if latin { c.is_ascii_lowercase() } else { is_arabic(c) };
    let is_short = words.iter().map(Vec::len).sum::<usize>() <= LONGEST;
    (is_short && words.iter().enumerate().all(|(n, word)| word[own(n, word)..].iter().all(is_right))).then_some(words)
}

/// All that is Arabic beside Latin letters stands before the word. An engine also writes ال as "the" or "El" among English words. `None`:
/// something else stands there, or nothing is in Latin letters.
fn before_latin(mut words: Vec<Word>) -> Option<(Before, Vec<Word>)> {
    if !words.iter().flatten().any(char::is_ascii_lowercase) {
        return None;
    }
    let mut before = Before::default();
    if let Some(first) = words.first_mut() {
        let own = first.iter().take_while(|c| !c.is_ascii()).count();
        if let Some((_, joined, the)) = FORMS.iter().find(|(letters, ..)| first[..own] == **letters) {
            first.drain(..own);
            before = Before { joined: *joined, the: *the };
        } else if matches!(first.iter().collect::<String>().as_str(), "the" | "el" | "al") {
            first.clear();
            before.the = true;
        }
    }
    words.retain(|word| !word.is_empty());
    words.iter().flatten().all(char::is_ascii_lowercase).then_some((before, words))
}

/// In a word of Arabic letters nobody knows whether they begin the word or stand before it, so it is looked at both ways. A single letter is
/// only ever a part of the word: وبرينتر is "and printer", and not "printer". And ال alone is always the "the".
fn before_arabic(words: &[Word]) -> Vec<(Before, Vec<Word>)> {
    let Some(first) = words.first() else { return Vec::new() };
    let mut all = Vec::new();
    if !first.starts_with(&['ا', 'ل']) {
        all.push((Before::default(), words.to_vec()));
    }
    for (letters, joined, the) in FORMS.iter().filter(|(letters, _, the)| *the && first.starts_with(letters)) {
        let mut rest = words.to_vec();
        rest[0].drain(..letters.len());
        rest.retain(|word| !word.is_empty());
        all.push((Before { joined: *joined, the: *the }, rest));
    }
    all
}

/// What an English word sounds like: for each sound, how the Arabic alphabet may write it.
struct Sounds {
    ways: Vec<&'static [&'static str]>,
    consonants: usize,
    /// So many of them may be a و or a ي: the w of "warranty".
    glides: usize,
    how: How,
}

fn is_vowel(c: char) -> bool {
    matches!(c, 'a' | 'e' | 'i' | 'o' | 'u')
}

impl Sounds {
    fn of(word: &[char], how: How) -> Self {
        let mut all = Sounds { ways: Vec::new(), consonants: 0, glides: 0, how };
        let mut at = 0;
        while at < word.len() {
            let taken = all.vowels(word, at).or_else(|| all.consonant(word, at)).unwrap_or(1);
            at += taken.max(1);
        }
        all
    }

    /// The places in the Arabic word where this one may end when it begins at one of `from`. `None`: nowhere.
    fn ends(&self, mut from: Vec<usize>, arabic: &[char]) -> Option<Vec<usize>> {
        for ways in &self.ways {
            let mut next: Vec<usize> = Vec::new();
            for start in from {
                for way in *ways {
                    let mut rest = arabic[start..].iter();
                    if way.chars().all(|c| rest.next() == Some(&c)) {
                        next.push(start + way.chars().count());
                    }
                }
            }
            next.sort_unstable();
            next.dedup();
            if next.is_empty() {
                return None;
            }
            from = next;
        }
        Some(from)
    }

    /// Arabic writes a vowel in nearly every word that it takes from English, and none in many of its own: ولكم is "and to you" and no "welcome",
    /// مركز a centre and no "marks".
    fn has_vowel(&self, arabic: &[char]) -> bool {
        self.how.is_urdu || arabic.iter().filter(|c| matches!(c, 'ا' | 'و' | 'ي')).count() > self.glides
    }

    /// The vowels at this place and how many letters they are. A short one may be left out, as Arabic does.
    fn vowels(&mut self, word: &[char], at: usize) -> Option<usize> {
        let is_in = |k: usize| word.get(k).is_some_and(|c| is_vowel(*c) || (k > at && matches!(c, 'y' | 'w') && !word.get(k + 1).is_some_and(|c| is_vowel(*c))));
        if !(is_in(at) || (word[at] == 'y' && at > 0 && !word.get(at + 1).is_some_and(|c| is_vowel(*c)))) {
            return None;
        }
        let end = (at + 1..=word.len()).find(|k| !is_in(*k)).unwrap_or(word.len());
        let (is_first, is_last) = (at == 0, end == word.len());
        let letters: String = word[at..end].iter().collect();
        // "Rate", and the "ation" of "installation": the a is a long e there.
        let is_long = matches!((word.get(end), word.get(end + 1), word.get(end + 2)), (Some(c), Some('e'), None | Some('s' | 'd' | 'r')) if !is_vowel(*c))
            || word[end..].starts_with(&['t', 'i', 'o', 'n'])
            || word[end..] == ['n', 'g', 'e'];
        // Where two English words are near each other, the one vowel tells them apart: "sample" is سیمپل and "simple" سمپل, "print" is پرنٹ and never
        // "parent".
        let is_first_one = !word[..at].iter().any(|c| is_vowel(*c));
        let (next, then) = (word.get(end).copied(), word.get(end + 1).copied());
        let is_urdu = self.how.is_urdu;
        let ways: &'static [&'static str] = match letters.as_str() {
            _ if is_first => match letters.as_str() {
                "a" => &["ا", "اي"],
                "e" | "i" => &["ا", "اي"],
                "o" | "ou" | "ow" | "au" | "aw" | "oa" | "oo" => &["ا", "او"],
                "u" => &["ا", "او", "يو"],
                "eu" => &["يو"],
                _ => &["ا", "اي", "او"],
            },
            // The e of "rate" is not said.
            "e" if is_last => &[""],
            "y" | "ey" | "ie" | "i" | "ee" if is_last => &["ي"],
            "a" if is_last => &["ا", "ه"],
            "o" | "ow" if is_last => &["و"],
            "a" if next == Some('r') && then.is_some_and(|c| c != 'r' && !is_vowel(c)) => &["ا"],
            "a" if next == Some('r') && is_first_one && then.is_some_and(is_vowel) => &["ا", "ي", "اي"],
            "a" if word[end..].starts_with(&['l', 'l']) => &["ا", "و"],
            // "Storage"
            "a" if is_long && !is_first_one && word[end..] == ['g', 'e'] => &["", "ا", "ي", "اي"],
            "a" if is_long => &["ا", "ي", "اي"],
            // "Warranty", "install"
            "a" if word[at - 1] == 'w' || word[end..].starts_with(&['l']) => &["", "ا", "و"],
            "a" if is_urdu && is_first_one => &["ا", "ي"],
            "a" => &["", "ا"],
            // "Welcome" is ویلکم in Urdu, and "weekend" ویکنڈ.
            "e" if is_urdu && is_first_one && word[at - 1] == 'w' => &["ي"],
            "e" => &["", "ي"],
            "i" if next == Some('r') && then == Some('e') => &["اي"],
            "i" if is_urdu && is_first_one => &["", "اي"],
            "i" | "y" => &["", "ي", "اي"],
            "o" if is_first_one && next.is_some_and(|c| !is_vowel(c)) && then == Some('e') => &["و"],
            "o" => &["", "و", "ا"],
            "u" => &["", "و", "ا", "يو"],
            "ee" | "ea" | "ei" | "ey" => &["ي"],
            "ie" => &["ي", "اي"],
            "ai" | "ay" => &["ي", "اي", "يي"],
            "oo" | "ou" | "ow" | "au" | "aw" | "oa" => &["و", "او", "ا"],
            "oi" | "oy" => &["وي", "واي"],
            _ => &["ي", "و", "ا", "يا", "يو", "وا"],
        };
        // The way without any letter is the first one, and the only one for a letter that is not said.
        self.ways.push(if self.how.is_name && ways.len() > 1 { ways.strip_prefix(&[""]).unwrap_or(ways) } else { ways });
        Some(end - at)
    }

    /// The consonant at this place and how many letters it is. One that is written twice is said once.
    fn consonant(&mut self, word: &[char], at: usize) -> Option<usize> {
        let rest = &word[at..];
        let begins = |with: &str| with.chars().enumerate().all(|(k, c)| rest.get(k) == Some(&c));
        let (before, next) = (at.checked_sub(1).map(|k| word[k]), rest.get(1).copied());
        let is_soft = matches!(next, Some('e' | 'i' | 'y'));
        let is_last = |count: usize| at + count == word.len();
        let is_urdu = self.how.is_urdu;
        self.glides += usize::from(matches!(rest[0], 'w' | 'y') || begins("qu"));
        let mut say = |ways: &'static [&'static str], count: usize| {
            self.ways.push(ways);
            self.consonants += 1;
            Some(count)
        };
        // Never ق, ص, ط or ح: they stand in words of Arabic and Urdu themselves, قسط and شرط, and only seldom in an English one. ق is a "g" in the Gulf.
        const S: &[&str] = &["س"];
        const K: &[&str] = &["ك"];
        const SH: &[&str] = &["ش"];
        const N: &[&str] = &["ن"];
        const R: &[&str] = &["ر"];
        let ch: &'static [&'static str] = if is_urdu { &["چ"] } else { &["تش", "چ", "ش"] };
        let g: &'static [&'static str] = if is_urdu { &["گ", "ج"] } else { &["ج", "غ", "ق", "گ"] };
        let th: &'static [&'static str] = if is_urdu { &["ته"] } else { &["ث", "ذ"] };
        for (letters, ways) in [("tch", ch), ("ch", ch), ("sh", SH), ("ph", &["ف"][..]), ("th", th), ("ck", K), ("wh", &["و"]), ("dg", &["ج", "دج"])] {
            if begins(letters) {
                return say(ways, letters.len());
            }
        }
        if ["tion", "ssion", "sion", "cian"].iter().any(|end| begins(end)) {
            let count = if begins("ssion") { 5 } else { 4 };
            say(if begins("sion") { &["ج", "ژ"] } else { &["ش", "شي"] }, count);
            return say(N, count);
        }
        // Never a bare ن: بالدين is "in debt", and no "building".
        if begins("ng") && is_last(2) {
            return say(&["نج", "نغ", "نق", "نك", "نگ"], 2);
        }
        // "Sign", "designer", and "signal"
        if at > 0 && begins("gn") {
            return say(&["ن", "جن", "غن", "قن", "گن"], 2);
        }
        if begins("ture") && is_last(4) {
            return say(&["تشر", "تشير", "چر"], 4);
        }
        if at == 0 && (begins("kn") || begins("wr")) {
            return say(if begins("kn") { N } else { R }, 2);
        }
        if begins("gh") && before.is_some_and(is_vowel) {
            return Some(2);
        }
        if begins("cc") && matches!(rest.get(2), Some('e' | 'i' | 'y')) {
            say(K, 2);
            return say(S, 2);
        }
        if begins("qu") {
            say(K, 2);
            self.ways.push(&["و"]);
            return Some(2);
        }
        if rest[0] == 'x' {
            say(K, 1);
            return say(S, 1);
        }
        let count = if next == Some(rest[0]) { 2 } else { 1 };
        let ways: &'static [&'static str] = match rest[0] {
            'b' => &["ب"],
            'p' if is_urdu => &["پ"],
            'p' => &["ب", "پ"],
            't' => &["ت", "ٹ"],
            'd' => &["د", "ڈ"],
            'c' if is_soft => S,
            'c' | 'k' | 'q' => K,
            'g' => g,
            'j' => &["ج"],
            'f' => &["ف"],
            'v' if is_urdu => &["و"],
            'v' => &["ف", "ڤ"],
            // "Covers" ends like a z, and "course" does not.
            's' if count == 1 && is_last(1) && before.is_some_and(|c| "eaoybdglmnrvw".contains(c)) => &["ز"],
            's' if count == 1 && !matches!(next, Some('t' | 'p' | 'k' | 'c' | 'q')) => &["س", "ز"],
            's' => S,
            'z' => &["ز"],
            'l' => &["ل"],
            'm' => &["م"],
            'n' => N,
            'r' => R,
            'w' => &["و"],
            'y' => &["ي"],
            'h' => &["ه"],
            _ => return None,
        };
        say(ways, count)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn is_wrong(rows: &[(&'static str, &'static str)], lang: &str, want: bool) -> Vec<(&'static str, &'static str)> {
        rows.iter().copied().filter(|(one, two)| same_word(one, two, lang) != want || same_word(two, one, lang) != want).collect()
    }

    #[test]
    fn a_word_is_the_same_in_both_alphabets() {
        let arabic = [
            ("printer", "برينتر"), ("catering", "كيترينج"), ("catering", "كيترينغ"), ("presentation", "بريزنتيشن"), ("discount", "ديسكاونت"), ("delivery", "ديليفري"),
            ("contract", "كونتراكت"), ("location", "لوكيشن"), ("sample", "سامبل"), ("agreement", "أقريمنت"), ("furnished", "فرنيشد"), ("chairman", "شيرمان"), ("chairman", "تشيرمان"),
            // An "and" or a "for" of Arabic is one piece with the word, and both ears have it.
            ("balance", "بالانس"), ("الـ balance", "البالانس"), ("الـ printer", "البرينتر"), ("والـ client", "والكلاينت"), ("للprinter", "للبرينتر"), ("بالـ discount", "بالديسكاونت"),
            // The Arabic "the" as an engine writes it among English words.
            ("El printer", "البرينتر"), ("The printer", "البرينتر"), ("الـ", "The"), ("security contract", "سكيورتي كونتراكت"),
            // With a capital, and every vowel written or a "the" before it
            ("Printer", "برينتير"), ("الـ Printer", "البرينتر"), ("The Contract", "الكونتراكت"),
        ];
        assert_eq!(is_wrong(&arabic, "ar", true), []);
        let urdu = [("printer", "پرنٹر"), ("discount", "ڈسکاؤنٹ"), ("delivery", "ڈلیوری"), ("service", "سروس"), ("exchange", "ایکسچینج"), ("concrete", "کانکریٹ"), ("sample", "سیمپل"), ("simple", "سمپل"), ("print", "پرنٹ"), ("orders", "آرڈرز")];
        assert_eq!(is_wrong(&urdu, "ur", true), []);
    }

    #[test]
    fn another_word_is_never_the_same() {
        let others = [
            ("printer", "بارتنر"), ("printer", "برنامج"), ("contract", "كونتراكتور"), ("contract", "كونتاكت"), ("grab", "قريب"), ("bait", "بيت"), ("discount", "ڈاکومنٹ"),
            ("meeting", "مارکیٹنگ"), ("printer", "ما برينتر"), ("printer", "بدون برينتر"), ("manager", "مدير"), ("sample", "سهل"), ("order", "أكثر"), ("cancel", "كل سنة"),
            ("late", "لا"), ("fifteen", "فيفتي"), ("thirty", "ثيرتين"), ("minimum", "ماكسيمم"), ("export", "إمبورت"), ("5 printers", "برينترز"), ("printer", "partner"), ("", ""),
            ("printer", ""), ("ال", "ال"),
            // One ear has an "and", a "for" or a "with" more.
            ("printer", "وبرينتر"), ("والـ printer", "البرينتر"), ("للprinter", "بالبرينتر"), ("والـ printer", "للبرينتر"), ("and", "الـ"), ("a", "الـ"), ("signal", "ساينر"), ("هالprinter", "برينتر"), ("هالـ printer", "البرينتر"),
            // The "the" of Arabic became an English word or a part of one: that is wrong on the screen.
            ("I'll printer", "البرينتر"), ("Elprinter", "البرينتر"), ("Elvira", "الفيرا"),
            ("برينتر", "برينتر"),
            // Words of Arabic and Urdu that have the same letters: before, instalment, only, condition, paper, parcel, income, nearness
            ("cable", "قبل"), ("cost", "قسط"), ("fact", "فقط"), ("short", "شرط"), ("shirt", "شرط"), ("work", "ورق"), ("trade", "طرد"), ("risk", "رزق"), ("grab", "قرب"),
            // Other English words: card, class, coast, current, metre, pound, litre, shares, bills, jeans
            ("guard", "كارد"), ("glass", "كلاس"), ("guest", "كوست"), ("grant", "كرنت"), ("matter", "متر"), ("bound", "باوند"), ("later", "ليتر"), ("chairs", "شيرز"), ("chairs", "شیئرز"),
            ("pills", "بلز"), ("guard", "کارڈ"), ("glass", "کلاس"), ("gains", "جينز"),
            // Delete, remote, plate, slot, a market, an expert: "ed" is no t
            ("delayed", "ڈیلیٹ"), ("removed", "ریموٹ"), ("played", "پلیٹ"), ("solved", "سلوٹ"), ("marked", "ماركت"), ("expired", "اكسبيرت"), ("designed", "ڈزنٹ"),
            // In debt, do, a crane, a drone, let him drink, a dozen, bright, right, entrusted, the day after tomorrow, neighbours, an estimate, denial, I finished
            ("building", "بالدين"), ("carrying", "کریں"), ("carrying", "كرين"), ("drawing", "درون"), ("playing", "پلائیں"), ("duration", "درجن"), ("revision", "روشن"), ("dearest", "درست"),
            ("spread", "سپرد"), ("person", "پرسوں"), ("privacy", "پڑوسی"), ("together", "تقدير"), ("threaded", "تردید"), ("ingest", "أنجزت"),
            // And to you, I finished, a centre, a compound
            ("welcome", "ولكم"), ("forgot", "فرغت"), ("marks", "مركز"), ("markup", "مركب"),
            // Simple, sample, print, a course, commerce, corrupt, classes, start, a service, express
            ("sample", "سمپل"), ("simple", "سیمپل"), ("parent", "پرنٹ"), ("covers", "کورس"), ("cameras", "کامرس"), ("carpet", "کرپٹ"), ("closes", "کلاسز"), ("stored", "سٹارٹ"), ("serves", "سيرفيس"), ("expires", "إكسبرس"),
            // One of the two words is too short to be sure of.
            ("cable contract", "كيبل كونتراكت"), ("security guard", "سكيورتي جارد"),
            // Two people
            ("Majed", "مجيد"), ("Suleman", "سلمان"), ("Salman", "سليمان"), ("Al Suleman", "السلمان"), ("Hamdan", "حمدون"),
        ];
        for lang in ["ar", "ur"] {
            assert_eq!(is_wrong(&others, lang, false), [], "{lang}");
        }
        // Urdu has a letter for p, ch and g, so another one is another word.
        assert_eq!(is_wrong(&[("printer", "برنٹر"), ("chairman", "شیئرمین"), ("agreement", "ایکریمنٹ")], "ur", false), []);
    }

    /// Whatever stands there, nothing breaks and nothing takes long.
    #[test]
    fn any_letters_can_be_compared() {
        for text in ["a".repeat(5_000), "yw".repeat(3_000), "\u{0640}ال".into(), "ßé漢 🙂".into(), "x-".repeat(20), "ghghgh".into()] {
            for other in ["ا".repeat(5_000), "ككسكس".into(), "ي".into(), String::new(), text.clone()] {
                same_word(&text, &other, "ar");
            }
        }
    }
}
