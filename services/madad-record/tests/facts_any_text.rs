//! Any text at all: a line that is still spoken, random ones (20,000 in a release build), and how long one line takes.

mod facts_help;

use facts_help::{at, ear2, heard, job, names, settled_text, words};
use madad_core::names::{NameIn, NameList};
use madad_record::facts::{HeardLine, alone, answers, as_shown, either, finished, moving, question, swapped, translated, with_ear2, with_late_ear2};
use madad_record::record::{Fact, Place, State};

// ---- a line that is still spoken

const SPOKEN: &[(&str, &str)] = &[
    ("en", "Yes, Khalid Al Mansoori will pay fifteen thousand riyals a month on 5 January"),
    ("ar", "نعم، خالد المنصوري بيدفع خمسة عشر ألف ريال شهريا يوم الخميس"),
    ("ur", "ہاں، ہم پندرہ ہزار روپے ماہانہ نہیں دے سکتے، کل بات کریں گے"),
    ("ur-Latn", "haan ji, hum pandrah hazar rupay kal nahi de sakte"),
];

#[test]
fn a_moving_line_has_the_places_of_the_finished_one() {
    let names = names();
    for (lang, text) in SPOKEN {
        let now = moving(text, lang, &names);
        let then = finished(&heard(text, lang), &names).1;
        assert_eq!(now, then.iter().map(|f| (f.kind.clone(), f.in_heard.unwrap())).collect::<Vec<_>>(), "{text}");
    }
}

#[test]
fn a_number_is_painted_from_its_first_word() {
    let names = names();
    let painted =
        |text: &str| moving(text, "en", &names).iter().map(|(kind, p)| format!("{kind} {}", at(text, *p))).collect::<Vec<_>>().join(" · ");
    assert_eq!(painted("We pay four"), "number four");
    assert_eq!(painted("We pay four thousand"), "number four thousand");
    assert_eq!(painted("We pay four thousand riyals"), "amount four thousand riyals");
    assert_eq!(painted("We"), "");
    assert_eq!(painted(""), "");
}

#[test]
fn a_mark_stays_with_the_word_before_it() {
    let text = "کل\u{fe0f}fifteen";
    let places: Vec<String> = moving(text, "ur", &names()).into_iter().map(|(_, p)| at(text, p)).collect();
    assert_eq!(places, ["کل\u{fe0f}", "fifteen"]);
    // Also where the shared rules begin the next fact with that mark: no two facts have it.
    for (text, places) in [
        ("9,000\u{64b}بعد المغرب", ["9,000\u{64b}", "بعد المغرب"]),
        ("can't\u{64b}thousand", ["can't\u{64b}", "thousand"]),
        ("750\u{200c}can't", ["750\u{200c}", "can't"]),
    ] {
        assert_eq!(moving(text, "ar", &names()).into_iter().map(|(_, p)| at(text, p)).collect::<Vec<_>>(), places);
    }
}

#[test]
fn every_beginning_of_a_line_can_be_read() {
    let names = names();
    for (lang, text) in SPOKEN {
        for (end, _) in text.char_indices() {
            check_places(&text[..end], moving(&text[..end], lang, &names).into_iter().map(|(_, p)| p));
        }
    }
}

// ---- 20,000 random texts

/// Always the same numbers, so a text that fails can be found again by its number.
struct Dice(u64);

impl Dice {
    fn roll(&mut self, sides: usize) -> usize {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        (self.0 % sides as u64) as usize
    }

    fn one<'a>(&mut self, list: &[&'a str]) -> &'a str {
        list[self.roll(list.len())]
    }
}

const LANGS: &[&str] = &["ar", "ur", "ur-Latn", "en", "ar-AE", "en-US", "tr", "hi", "", "x"];

/// Words that mean something here, so that random texts reach every rule and not only the first one.
const KNOWN: &[&str] = &[
    "15",
    "50",
    "٥٠٠٠",
    "۷۰۰۰",
    "9,000",
    "3:15",
    "24:00",
    "15/1/2027",
    "1.5",
    "0551234567",
    "99999999999999999999999",
    "fifteen",
    "thousand",
    "five-zero",
    "percent",
    "%",
    "riyals",
    "SAR",
    "$",
    "a month",
    "to",
    "or",
    "between",
    "January",
    "the fifteenth",
    "Friday",
    "tomorrow",
    "yes",
    "no",
    "not",
    "can't",
    "inshallah",
    "but",
    "if",
    "about",
    "خمسة",
    "آلاف",
    "وخمسين",
    "بالمية",
    "ريال",
    "شهريا",
    "إلى",
    "أو",
    "الساعة",
    "الثانية عشرة",
    "الخامس عشر",
    "من يناير",
    "أسبوعان",
    "ما",
    "لست",
    "نعم",
    "لا",
    "بعد المغرب",
    "سات",
    "ہزار",
    "روپے",
    "اسی",
    "ہفتے",
    "یکم",
    "دسمبر",
    "کل",
    "نہیں",
    "ہاں",
    "سے",
    "یا",
    "saat",
    "aath",
    "hazar",
    "rupay",
    "nahi",
    "Khalid Al Mansoori",
    "خالد المنصوري",
    "ولید",
    "Walid's",
    "Five Star Trading",
];

/// Words that engines write in their own way, and those that such a word is made of: the screen has other letters than they gave.
const WRITTEN: &[&str] =
    &["reals", "reels", "ریالز", "ديرهمس", "ڈالرز", "پرسنٹ", "موكراتشي", "لهورمودبي", "مديفيد", "موخالد", "مو", "كراتشي", "750", "1,200"];

const LETTERS: &[&str] = &[
    "a",
    "Z",
    "é",
    "ß",
    "İ",
    "ı",
    "ﬁ",
    "я",
    "ق",
    "ک",
    "ی",
    "ي",
    "ے",
    "ة",
    "ہ",
    "ـ",
    "لا",
    "ﷺ",
    "﷼",
    "अ",
    "क्ष",
    "中",
    "あ",
    "한",
    "א",
    "ก",
    "𝟗",
    "𐍈",
    "𝒳",
    "½",
    "Ⅷ",
    "٣",
    "۴",
    "९",
    "0",
    "7",
];

/// Marks that join, signs, spaces and control characters, emoji of several parts, and the characters beside the surrogates.
const SIGNS: &[&str] = &[
    "\u{301}",
    "\u{64b}",
    "\u{651}",
    "\u{670}",
    "\u{200c}",
    "\u{200d}",
    "\u{200e}",
    "\u{200f}",
    "\u{202e}",
    "\u{2066}",
    "\u{feff}",
    "\u{fe0f}",
    "\u{0}",
    "\u{7}",
    "\u{1b}",
    "\u{7f}",
    "\u{85}",
    "\u{a0}",
    "\u{2028}",
    "\n",
    "\r\n",
    "\t",
    "\u{d7ff}",
    "\u{e000}",
    "\u{ffff}",
    "\u{10000}",
    "\u{10ffff}",
    "👍",
    "👍🏽",
    "👨‍👩‍👧",
    "🇸🇦",
    "'",
    "’",
    "-",
    "–",
    ".",
    ",",
    "،",
    "٫",
    "٬",
    ":",
    "/",
    "?",
    "؟",
    "۔",
    "!",
    "\"",
    "\\",
    "{",
    "}",
    "%",
    "٪",
    "#",
];

fn random_text(dice: &mut Dice, known: &[&str]) -> String {
    let mut out = String::new();
    let count = [0, 1, 2, 5, 12, 30][dice.roll(6)];
    for _ in 0..count {
        match dice.roll(12) {
            0..=5 => out += dice.one(known),
            6 | 7 => (0..=dice.roll(8)).for_each(|_| out += dice.one(LETTERS)),
            8 | 9 => out += dice.one(SIGNS),
            10 => out.extend(char::from_u32(dice.roll(0x11_0000) as u32)),
            _ if dice.roll(40) == 0 => out += &dice.one(LETTERS).repeat(3_000),
            _ => {}
        }
        if dice.roll(5) > 0 {
            out.push(' ');
        }
    }
    out
}

/// Whether a place may not begin or end here: it would cut a word, a number or a character in two. Two facts may share a
/// word where digits meet letters: "50January".
fn cuts(text: &[char], p: usize) -> bool {
    let at = |k: usize| text.get(k).copied().unwrap_or(' ');
    let before = if p == 0 { ' ' } else { at(p - 1) };
    let letter = |c: char| c.is_ascii_alphabetic() || ('\u{620}'..='\u{64a}').contains(&c) || ('\u{671}'..='\u{6d3}').contains(&c);
    let digit = |c: char| c.is_ascii_digit();
    (letter(before) && letter(at(p)))
        || (digit(before) && digit(at(p)))
        || (before.is_alphabetic() && matches!(at(p), '\u{301}' | '\u{64b}' | '\u{651}' | '\u{fe0f}'))
}

/// Every place is inside the text, not empty, begins and ends between characters, and holds whole words.
fn check_places(text: &str, places: impl Iterator<Item = Place>) {
    let chars: Vec<char> = text.chars().collect();
    let mut units = vec![0];
    for c in &chars {
        units.push(units[units.len() - 1] + c.len_utf16());
    }
    for [from, to] in places {
        let find = |p: usize| units.binary_search(&p).unwrap_or_else(|_| panic!("{p} is outside or inside a character: {text:?}"));
        let (from, to) = (find(from), find(to));
        assert!(from < to, "empty: {text:?}");
        assert!(!cuts(&chars, from) && !cuts(&chars, to), "a part of a word: {:?} in {text:?}", chars[from..to].iter().collect::<String>());
    }
}

fn in_order(text: &str, places: &[Place]) {
    assert!(places.windows(2).all(|w| w[0][1] <= w[1][0]), "two facts at one place: {places:?} in {text:?}");
}

fn try_one(dice: &mut Dice, known: &[&str], names: &NameList) {
    let (one, two) = (random_text(dice, known), random_text(dice, known));
    // the second ear hears nearly the same more often than something else
    let (away, new) = (dice.one(known), dice.one(known));
    let two = if dice.roll(3) == 0 { two } else { one.replacen(away, new, 1) };
    let (lang, to) = (dice.one(LANGS), dice.one(LANGS));

    let now: Vec<Place> = moving(&one, lang, names).into_iter().map(|(_, p)| p).collect();
    in_order(&one, &now);
    check_places(&one, now.into_iter());

    let spoken = if dice.roll(2) == 0 { words(&one, &[]) } else { Vec::new() };
    let line = HeardLine { words: &spoken, ..heard(&one, lang) };
    let (shown, facts) = finished(&line, names);
    let places: Vec<Place> = facts.iter().map(|f| f.in_shown).collect();
    in_order(&shown.text, &places);
    check_places(&shown.text, places.into_iter());
    check_places(&one, facts.iter().filter_map(|f| f.in_heard));
    alone(&line, facts.clone());

    let job = job(&one, lang, spoken.clone(), names);
    for settled in [with_ear2(&job, &ear2(&two), names), with_late_ear2(&job, &ear2(&two), names)] {
        let places: Vec<Place> = settled.facts.iter().map(|f| f.in_shown).collect();
        in_order(&settled.shown.text, &places);
        check_places(&settled.shown.text, places.into_iter());
        check_places(&one, settled.facts.iter().filter_map(|f| f.in_heard));
        for fact in &settled.facts {
            questions(fact, &settled.facts, &two, lang, to, names);
            fact.readings.iter().for_each(|reading| drop(as_shown(&two, &reading.text, lang, names)));
        }
    }

    let found = translated(&shown.text, &facts, lang, &two, to, names);
    assert_eq!(found.places.len(), facts.len());
    check_places(&two, found.places.iter().copied().flatten());
    check_places(&two, found.doubt.iter().map(|(_, p)| *p));
    for (fact, place) in facts.iter().zip(&found.places) {
        let place = place.unwrap_or([dice.roll(9), dice.roll(40)]);
        for new in &facts {
            swapped(&two, place, fact, new, to);
        }
    }
}

fn questions(fact: &Fact, facts: &[Fact], line: &str, lang: &str, to: &str, names: &NameList) {
    either(&fact.kind, &fact.readings, to);
    question(&fact.kind, &fact.readings, lang, to);
    let open = Fact { state: State::Ask, ..fact.clone() };
    if let Some(k) = answers(&open, line, lang, facts, names) {
        assert!(k < open.readings.len());
    }
}

/// Only ear 2 heard a "not", at the words of a length that no rule doubts: one fact with both readings, never two facts at the same words.
#[test]
fn a_not_at_the_words_of_a_week_is_one_more_reading() {
    let names = names();
    let rows = [
        ("en", "A week.", "Not.", "checking duration 1 week «A week» [1 week=1 week(1) | not:not=Not(1)]"),
        ("en", "A month.", "Never.", "checking duration 1 month «A month» [1 month=1 month(1) | not:not=Never(1)]"),
        // "Yes, never" is an answer that nobody can know, so the yes asks, and only one ear heard the month.
        ("en", "Yes, a month.", "Yes, never.", "checking yesno yes «Yes» [yes=Yes(1) | no=Yes, never(1)] · held duration 1 month «a month» [1 month=1 month(1)]"),
        ("en", "a year", "it is not", "checking duration 1 year «a year» [1 year=1 year(1) | not:not=it is not(1)]"),
    ];
    for (lang, one, two, expected) in rows {
        for settle in [with_ear2, with_late_ear2] {
            assert_eq!(settled_text(&settle(&job(one, lang, words(one, &[]), &names), &ear2(two), &names)), expected, "{one} / {two}");
        }
    }
}

/// In these texts two facts wanted the same words or the same mark: a debug build must see them too.
const WANTED_TWICE: [u64; 5] = [635, 3952, 9748, 16975, 19372];

#[test]
fn no_text_makes_it_panic() {
    let names = names();
    let count: u64 = if cfg!(debug_assertions) { 300 } else { 20_000 };
    let written = [WRITTEN, WRITTEN, WRITTEN, KNOWN].concat();
    let many = std::thread::available_parallelism().map_or(1, |n| n.get() as u64);
    for (known, name) in [(KNOWN, "known"), (&written, "written")] {
        let numbers: Vec<u64> = (0..count).chain(WANTED_TWICE.into_iter().filter(|n| *n >= count)).collect();
        let fails = |number: &u64| {
            let mut dice = Dice(number.wrapping_mul(0x9E37_79B9_7F4A_7C15) | 1);
            std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| try_one(&mut dice, known, &names))).is_err()
        };
        // Each thread takes every so-manieth text, so that no text is left out and none is played twice.
        let mut failed: Vec<u64> = std::thread::scope(|scope| {
            let (numbers, fails) = (&numbers, &fails);
            let part = |n: u64| scope.spawn(move || numbers.iter().skip(n as usize).step_by(many as usize).copied().filter(fails).collect::<Vec<_>>());
            let parts: Vec<_> = (0..many).map(part).collect();
            parts.into_iter().flat_map(|part| part.join().expect("a thread that catches every panic")).collect()
        });
        failed.sort_unstable();
        assert!(failed.is_empty(), "{} of {} texts of the {name} words fail, by their numbers: {failed:?}", failed.len(), numbers.len());
    }
}

// ---- how long one line takes

/// `cargo test --release --test facts_any_text speed -- --ignored --nocapture`
#[test]
#[ignore = "a time only counts in a release build"]
fn speed() {
    let one = |id: &str, form: &str, other: &str| NameIn { id: id.into(), kind: None, forms: vec![form.into(), other.into()] };
    let names = NameList::new(&[
        one("a", "Khalid Al Mansoori", "خالد المنصوري"),
        one("b", "Walid", "وليد"),
        one("c", "Five Star Trading", "فايف ستار للتجارة"),
        one("d", "Sara", "سارة"),
        one("e", "Olaya", "العليا"),
    ]);
    let lines = [
        (
            "en",
            "Yes, Khalid Al Mansoori will pay 15,000 riyals a month from 5 to 10 January, but we can't deliver the website before Friday at 3:15 in the afternoon",
            "ar",
            "نعم، خالد المنصوري سيدفع 15,000 ريال شهريا من 5 إلى 10 يناير، لكن لا نستطيع تسليم الموقع قبل الجمعة الساعة 3:15 عصرا",
        ),
        (
            "ar",
            "نعم، خالد المنصوري بيدفع خمسة عشر ألف ريال شهريا من خمسة إلى عشرة يناير، بس ما نقدر نسلم الموقع قبل يوم الجمعة الساعة ثلاث وربع العصر إن شاء الله",
            "en",
            "Yes, Khalid Al Mansoori will pay 15,000 riyals a month from 5 to 10 January, but we can't deliver the website before Friday at 3:15 pm",
        ),
        (
            "ur",
            "ہاں، خالد ہمیں پندرہ ہزار روپے ماہانہ دیں گے لیکن ہم ویب سائٹ جمعہ سے پہلے نہیں دے سکتے، کل تین بجے دوبارہ بات کریں گے اور سب طے کریں گے",
            "en",
            "Yes, Khalid will give us 15,000 rupees a month but we can't deliver the website before Friday, we will talk again tomorrow at three and settle everything",
        ),
    ];
    let slow = std::cell::RefCell::new(Vec::new());
    let time = |what: &str, limit: f64, f: &dyn Fn()| {
        f();
        let mut all: Vec<f64> = (0..400)
            .map(|_| {
                let start = std::time::Instant::now();
                f();
                start.elapsed().as_secs_f64() * 1000.0
            })
            .collect();
        all.sort_by(f64::total_cmp);
        println!("{what}: {:.3} ms, the fastest tenth {:.3} ms, 95 of 100 under {:.3} ms", all[200], all[40], all[380]);
        // other work on this machine only makes it slower
        if all[40] >= limit {
            slow.borrow_mut().push(format!("{what} takes {:.3} ms", all[40]));
        }
    };
    for (lang, text, to, translation) in lines {
        println!("{lang}, {} words", text.split_whitespace().count());
        let spoken = words(text, &[]);
        let line = HeardLine { words: &spoken, ..heard(text, lang) };
        let (shown, facts) = finished(&line, &names);
        let job = job(text, lang, spoken.clone(), &names);
        time("  the shared reader alone", f64::MAX, &|| drop(madad_core::key_facts::read(text, Some(lang))));
        time("  the names alone", f64::MAX, &|| drop(names.find(text, lang)));
        time("  moving", 0.2, &|| drop(moving(text, lang, &names)));
        time("  finished", 1.0, &|| drop(finished(&line, &names)));
        time("  alone", 1.0, &|| drop(alone(&line, facts.clone())));
        time("  with_ear2", 1.0, &|| drop(with_ear2(&job, &ear2(text), &names)));
        time("  translated", 1.0, &|| drop(translated(&shown.text, &facts, lang, translation, to, &names)));
    }
    assert!(slow.borrow().is_empty(), "{slow:?}");
}
