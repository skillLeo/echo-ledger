//! Urdu that a second ear wrote in Hindi letters: it may only vote when no number, no "not", no day and no name of the call can be another
//! one than the letters say. All sentences and names are invented.

use madad_core::hindi::{HINDI_WORDS, for_a_vote, has_hindi_letters, in_urdu_letters};
use madad_core::key_facts::{read, said_numbers, wrong_script};
use madad_core::settle::{State, settle};
use madad_core::value::Value;
use serde_json::Value as J;
use unicode_normalization::UnicodeNormalization;

fn list() -> J {
    serde_json::from_str(HINDI_WORDS).expect("hindi_words.json parses")
}

/// (the Urdu word, one way to write it in Hindi letters)
fn words(kind: &str) -> Vec<(String, String)> {
    let list = list();
    let pairs = list[kind].as_object().expect(kind).iter();
    pairs.flat_map(|(urdu, hindi)| hindi.as_array().expect(urdu).iter().map(|hindi| (urdu.clone(), hindi.as_str().expect(urdu).to_owned()))).collect()
}

fn vote(hindi: &str) -> Option<String> {
    for_a_vote(hindi, &[])
}

fn facts(text: &str) -> Vec<(String, Value, Option<String>)> {
    read(text, Some("ur")).into_iter().map(|fact| (fact.kind, fact.value, fact.unit)).collect()
}

#[test]
fn every_word_of_the_list_comes_out_as_its_urdu_word() {
    for (urdu, hindi) in words("facts").into_iter().chain(words("ordinary")) {
        assert_eq!(vote(&hindi).as_deref(), Some(urdu.as_str()), "{hindi}");
        assert_eq!(vote(&format!("वह {hindi}।")).as_deref(), Some(format!("وہ {urdu}۔").as_str()), "{hindi}");
        assert!(!wrong_script(&urdu, "ur") && hindi.chars().all(|c| ('\u{0900}'..='\u{097f}').contains(&c)), "{urdu}: {hindi}");
    }
}

#[test]
fn every_number_to_a_hundred_is_that_number() {
    // With money behind it: بہتر is 72 or "better", and اسی 80 or "this very".
    let price = |number: &str| said_numbers(&format!("{number} روپے"), Some("ur"));
    let words = words("facts");
    for number in (0..=100).map(f64::from) {
        let written: Vec<_> = words.iter().filter(|(urdu, _)| price(urdu) == [number]).collect();
        assert!(!written.is_empty(), "{number} has no word");
        for (_, hindi) in written {
            let line = vote(&format!("{hindi} रुपये")).expect(hindi);
            assert_eq!(said_numbers(&line, Some("ur")), [number], "{hindi}: {line}");
        }
    }
}

#[test]
fn seventy_is_never_seventy_seven() {
    assert_eq!(said_numbers(&in_urdu_letters("सत्तर हज़ार"), Some("ur")), [77_000.0], "letter by letter it is wrong: this is why there is a list");
    for (hindi, number) in [("सत्तर हज़ार", 70_000.0), ("सत्तर हजार", 70_000.0), ("सतहत्तर हज़ार", 77_000.0), ("७० हज़ार", 70_000.0), ("70 हज़ार", 70_000.0)] {
        assert_eq!(said_numbers(&vote(hindi).expect(hindi), Some("ur")), [number], "{hindi}");
    }
}

#[test]
fn a_number_in_a_spelling_that_nobody_knows_never_becomes_another_number() {
    let swaps = [('\u{093f}', '\u{0940}'), ('\u{0941}', '\u{0942}'), ('\u{0947}', '\u{0948}'), ('\u{094b}', '\u{094c}')];
    let mut tried = 0;
    for (urdu, hindi) in words("facts") {
        let right = said_numbers(&urdu, Some("ur"));
        if right.is_empty() {
            continue;
        }
        let signs: Vec<char> = hindi.chars().collect();
        for at in 0..signs.len() {
            for (long, short) in swaps {
                let other = if signs[at] == long { short } else if signs[at] == short { long } else { continue };
                let mut changed = signs.clone();
                changed[at] = other;
                let changed: String = changed.into_iter().collect();
                tried += 1;
                if let Some(line) = vote(&changed) {
                    let heard = said_numbers(&line, Some("ur"));
                    assert!(heard.is_empty() || heard == right, "{hindi} written {changed}: {line} is {heard:?}, not {right:?}");
                }
            }
        }
    }
    assert!(tried > 150, "{tried}");
}

/// How the price of the line stands when ear 1 heard this and the second ear wrote that.
fn price_with(ear1: &str, ear2: &str) -> Option<State> {
    let line = settle(ear1, Some(ear2), "ur", &[], None, None);
    let is_price = |fact: &madad_core::key_facts::Fact| matches!(fact.kind.as_str(), "amount" | "number" | "percent");
    line.facts.iter().find(|fact| fact.ear1.as_ref().is_some_and(is_price)).map(|fact| fact.state)
}

/// 50,000 was said, ear 1 lost the "fifty", and the second ear wrote it in letters that nobody knows: both would have heard a thousand.
#[test]
fn a_number_that_both_ears_lost_is_never_clear() {
    let spellings = "फिफ्टी फ़िफ़्टी फिफ्टीन फोर्टी फॉर्टी फोर्टीन फाइव फोर फॉर सिक्स सिक्सटी सेवन सेवंटी एट एटी नाइन नाइंटी टेन टू थ्री थर्टी ट्वेंटी ट्वेल्व इलेवन वन हंड्रेड \
                     उनत्तर इकत्तर पचत्तर सतत्तर अठत्तर चौपन बहात्तर इग्यारह दश पाच आट छे तिन चर बिस तिस";
    for word in spellings.split_whitespace() {
        if let Some(line) = vote(&format!("कीमत {word} हज़ार रुपये है")) {
            assert_ne!(price_with("قیمت ہزار روپے ہے", &line), Some(State::Clear), "{word}: {line}");
        }
    }
    assert_eq!(price_with("قیمت ہزار روپے ہے", "قیمت ہزار روپے ہے"), Some(State::Clear), "it would be clear without the word");
    assert_eq!(vote("कीमत एक सौ बिस"), None, "a hundred and something");
}

/// 412 was said, ear 1 lost the "twelve", and the second ear wrote it in letters that nobody knows: both would have heard 400.
#[test]
fn a_number_lost_behind_or_beside_another_one_is_no_vote() {
    let lost = [
        "कीमत चार सौ बारा है", "कीमत चार सौ तेरा है", "कीमत चार सौ अठरा है", "कीमत चार सौ सेवेन है", "कीमत चार सौ फिफ्थी है", "एक लाख बारा", "दो सौ बारा किलो",
        "कीमत चार सौ और बारा है", "कीमत 400 बारा है", "قیمت چار سو बारा ہے", "पचास हाजर में", "50 हाजर में", "साडे़ पाँच बजे", "ट्वंटि फाइव",
    ];
    for line in lost {
        assert_eq!(vote(line), None, "{line}");
    }
    assert_eq!(price_with("قیمت چار سو ہے", "قیمت چار سو بارا ہے"), Some(State::Clear), "with a vote 400 would be clear");
    for (line, number) in [("कीमत चार सौ बारह है", 412.0), ("कीमत चार सौ और बारह है", 412.0), ("पाँच दशमलव तीन", 5.3)] {
        assert_eq!(said_numbers(&vote(line).expect(line), Some("ur")), [number], "{line}");
    }
}

/// An engine writes English words of an Urdu line in English letters too, and the app reads the numbers among them.
#[test]
fn a_number_lost_beside_an_english_one_is_no_vote() {
    let lost = ["कीमत फिफ्थी thousand रुपये है", "कीमत चार hundred बारा है", "कीमत 4 lakh बारा है", "2 million बारा", "5k बारा", "twenty फाइब"];
    for line in lost {
        assert_eq!(vote(line), None, "{line}");
    }
    assert_eq!(price_with("قیمت چار سو ہے", "قیمت چار hundred بارا ہے"), Some(State::Clear), "with a vote 400 would be clear");
    for (line, number) in [("कीमत पचास thousand रुपये है", 50_000.0), ("कीमत चार hundred बारह है", 412.0)] {
        assert_eq!(said_numbers(&vote(line).expect(line), Some("ur")), [number], "{line}");
    }
}

/// Wherever the lost number stands: ear 1 lost it too, and what is left of the line must not be sure.
#[test]
fn one_word_that_nobody_knows_in_a_line_with_a_fact_is_no_vote() {
    let lines = [
        "कीमत {} दर्जन रुपये है", "कीमत चार रुपये {} पैसे है", "दो घंटे {} मिनट", "पाँच बज के {} मिनट", "जुमा {} बजे", "10 {} फीसद", "{} मई को", "कीमत {} thousand है", "नहीं {}", "कीमत है {} मंजूर है पाँच",
    ];
    for line in lines {
        for lost in ["बारा", "तेरा", "पाच", "आट", "सेवेन", "अठरा", "फिफ्थी", "xyz", "پھپھٹی"] {
            let line = line.replace("{}", lost);
            assert_eq!(vote(&line), None, "{line}");
        }
    }
    for line in ["कीमत बारह दर्जन रुपये है", "दो घंटे बारह मिनट", "पाँच बज के बारह मिनट", "जुमा बारह बजे", "बारह मई को", "कीमत बारह thousand है"] {
        assert!(vote(line).is_some(), "every word of it is known: {line}");
    }
    for line in ["वो मेरे पास है", "काजिम ने कहा", "launch के बाद"] {
        assert!(vote(line).is_some(), "nothing in it can be a wrong fact: {line}");
    }
}

/// बस is "only", and बीस, 20, without its vowel: such a word is not in the list, so beside a fact it is no vote. The smallest words stand in
/// every line and are in the list all the same. That is a known limit.
#[test]
fn no_everyday_word_of_the_list_is_one_letter_from_a_number() {
    let smallest = ["ये", "यह", "वो", "वह", "आप", "ने", "को", "के", "से", "है", "थे", "तो", "हो"];
    let signs = |word: &str| word.nfd().filter(|c| *c != '\u{093c}').map(|c| if c == 'ँ' { 'ं' } else { c }).collect::<Vec<char>>();
    let numbers: Vec<Vec<char>> = words("facts").iter().filter(|(urdu, _)| !said_numbers(urdu, Some("ur")).is_empty()).map(|(_, hindi)| signs(hindi)).collect();
    let is_one_slip = |one: &[char], other: &[char]| {
        let same = one.iter().zip(other).take_while(|(a, b)| a == b).count();
        let ends_alike = |a: usize, b: usize| one.get(a..).unwrap_or_default() == other.get(b..).unwrap_or_default();
        match one.len().abs_diff(other.len()) {
            0 => ends_alike(same + 1, same + 1),
            1 if one.len() < other.len() => ends_alike(same, same + 1),
            1 => ends_alike(same + 1, same),
            _ => false,
        }
    };
    for (urdu, hindi) in words("ordinary") {
        let near = numbers.iter().any(|number| is_one_slip(&signs(&hindi), number));
        assert!(!near || smallest.contains(&hindi.as_str()), "{hindi}, {urdu}: this may be a number");
    }
    for line in ["बस हज़ार रुपये", "कीमत पास हज़ार रुपये है", "मेरे पास पाँच लोग हैं", "पाँच बजे तक", "सात हज़ार रियाल के साथ", "इसी तरह करते हैं", "पाँच बजे फाइल दो"] {
        assert_eq!(vote(line), None, "{line}");
    }
}

/// Every number word of the list with one letter or sign more, less or changed, behind a hundred: a word of the list, or no vote.
#[test]
fn a_number_word_with_one_slip_is_never_lost_behind_a_hundred() {
    let plain = |word: &str| word.chars().filter(|c| *c != '\u{093c}').map(|c| if c == 'ँ' { 'ं' } else { c }).collect::<String>();
    let known: std::collections::HashSet<String> = words("facts").iter().chain(&words("ordinary")).map(|(_, hindi)| plain(hindi)).collect();
    let numbers: Vec<String> = words("facts").into_iter().filter(|(urdu, _)| !said_numbers(urdu, Some("ur")).is_empty()).map(|(_, hindi)| hindi).collect();
    assert!(numbers.len() > 200, "{}", numbers.len());
    let mut tried = 0;
    for number in &numbers {
        let signs: Vec<char> = number.chars().collect();
        for at in 1..signs.len() {
            let (begin, end) = (signs[..at].iter().collect::<String>(), signs[at + 1..].iter().collect::<String>());
            for slip in [String::new(), "ा".to_owned(), "र".to_owned(), format!("{}ा", signs[at]), format!("{}स", signs[at])] {
                let word = format!("{begin}{slip}{end}");
                if known.contains(&plain(&word)) {
                    continue;
                }
                tried += 1;
                // Another Urdu word of the lists is no loss: only a word that nobody knows would be.
                for line in [format!("कीमत चार सौ {word} है"), format!("कीमत {word} दर्जन रुपये है"), format!("दो घंटे {word} मिनट")] {
                    assert_eq!(vote(&line), None, "{line}");
                }
            }
        }
    }
    assert!(tried > 3_000, "{tried}");
}

/// Words that nobody ever said: whatever stands where a number is counted, the list has it or there is no vote.
#[test]
fn a_word_that_nobody_knows_never_stands_where_a_number_is_counted() {
    let plain = |word: &str| word.chars().filter(|c| *c != '\u{093c}').map(|c| if c == 'ँ' { 'ं' } else { c }).collect::<String>();
    let known: std::collections::HashSet<String> = words("facts").iter().chain(&words("ordinary")).map(|(_, hindi)| plain(hindi)).collect();
    let syllables: Vec<String> = "कखगचजटडतदनपफबमयरलवशसह".chars().flat_map(|c| ["", "ा", "ि", "ी", "ो", "ॉ"].map(|vowel| format!("{c}{vowel}"))).collect();
    let seconds = ["", "र", "टी", "ना", "स"];
    let mut votes = 0;
    for word in syllables.iter().flat_map(|first| seconds.map(|second| format!("{first}{second}"))) {
        for line in [format!("कीमत {word} हज़ार रुपये है"), format!("कीमत {word} सौ रुपये है"), format!("कीमत चार सौ {word} रुपये है"), format!("قیمت {word} ہزار روپے ہے")] {
            if let Some(urdu) = vote(&line) {
                votes += 1;
                assert!(known.contains(&word), "{line}: {urdu}");
            }
        }
    }
    assert!(votes > 20, "words of the list still vote: {votes}");
}

#[test]
fn english_numbers_days_and_nots_are_heard_too() {
    for (hindi, number) in [("फिफ्टी", 50.0), ("फ़िफ़्टी", 50.0), ("फिफ्टीन", 15.0), ("फोर्टी", 40.0), ("फॉर्टीन", 14.0), ("फाइव", 5.0), ("ट्वेंटी", 20.0), ("सेवंटी", 70.0), ("एटी", 80.0)] {
        let line = vote(&format!("कीमत {hindi} हज़ार रुपये है")).expect(hindi);
        assert_eq!(said_numbers(&line, Some("ur")), [number * 1_000.0], "{hindi}: {line}");
    }
    for (hindi, kind) in [("यह नॉट मंजूर है", "not"), ("यह कैनॉट है", "not"), ("यह डजंट है", "not"), ("फ्राइडे को है", "weekday"), ("ट्यूज़डे को है", "weekday")] {
        let line = vote(hindi).expect(hindi);
        assert!(facts(&line).iter().any(|fact| fact.0 == kind), "{hindi}: {line}");
    }
}

#[test]
fn everyday_words_beside_a_number_still_vote() {
    for hindi in ["मैंने हज़ार रुपये दिए", "मुझे सौ रुपये दो", "कई हज़ार लोग हैं", "सात हज़ार आदमी हैं", "दो सौ किलो चावल", "सात हज़ार सऊदी रियाल", "पंद्रह दिन में", "वो तीन बजे आएगा", "पाँच बजे से पहले", "दो सौ लोग", "कमरे नंबर पाँच में"] {
        assert!(vote(hindi).is_some(), "{hindi}");
    }
}

#[test]
fn a_not_stays_a_not() {
    for (hindi, urdu) in [("मैं नहीं आऊँगा", "نہیں"), ("न जाना", "نہ"), ("मत भेजना", "مت"), ("बग़ैर रसीद", "بغیر"), ("बिना रसीद", "بغیر")] {
        let line = vote(hindi).expect(hindi);
        assert!(line.split_whitespace().any(|word| word == urdu), "{hindi}: {line}");
        assert!(facts(&line).iter().any(|(kind, ..)| kind == "not"), "{hindi}: {line}");
    }
}

#[test]
fn a_word_that_may_be_a_number_a_day_or_a_not_gives_no_vote() {
    for (hindi, why) in [
        ("है ना", "نہ, or only 'right?'"),
        ("मना किया", "forbidden, or persuaded"),
        ("नो प्रॉब्लम", "نو is 9"),
        ("वो सो हज़ार", "سو is 100"),
        ("पैर में दर्द", "پیر is Monday"),
        ("फॉर", "four, or for"),
        ("फोर", "four without its dot"),
        ("सतर हज़ार", "70 with a letter too few"),
        ("ॐ", "a sign that has no Urdu letter"),
    ] {
        assert_eq!(vote(hindi), None, "{hindi}: {why}");
        assert_eq!(vote(&format!("ठीक है {hindi} जी")), None, "{hindi} inside a line");
    }
}

#[test]
fn a_name_of_the_call_that_may_have_lost_its_dot_gives_no_vote() {
    let vote = |hindi: &str, names: &[&str]| for_a_vote(hindi, &names.iter().map(|name| (*name).to_owned()).collect::<Vec<_>>());
    for names in [["کاظم"], ["Kazim"], ["کاظم رضا"]] {
        assert_eq!(vote("काजिम ने कहा", &names), None, "Kajim, or the Kazim of this call: {names:?}");
        assert!(vote("काज़िम ने कहा", &names).is_some(), "with its dot it is clear: {names:?}");
    }
    assert!(vote("काजिम ने कहा", &[]).is_some());
    assert!(vote("खाना खाया", &["کاظم", "Sara"]).is_some(), "no name of this call");
    assert!(vote("काजिम ने कहा", &["کاجم"]).is_some(), "the name as its letters say it");
}

#[test]
fn half_hindi_and_half_urdu_is_one_urdu_line() {
    assert_eq!(vote("قیمت सत्तर हज़ार روپے ہے۔").as_deref(), Some("قیمت ستر ہزار روپے ہے۔"));
    assert_eq!(vote("SAR 70 हज़ार।").as_deref(), Some("SAR 70 ہزار۔"));
    assert_eq!(vote("launch के बाद 70 हज़ार।"), None, "a number, and a word in English letters that no list has");
    for text in ["قیمت سات ہزار روپے ہے۔", "seven thousand", "", " ۔ "] {
        assert_eq!(vote(text).as_deref(), Some(text), "nothing of Hindi in it");
    }
}

#[test]
fn whatever_comes_no_hindi_letter_goes_on() {
    let signs = ('\u{0900}'..='\u{097f}').chain('\u{1cd0}'..='\u{1cff}').chain('\u{a8e0}'..='\u{a8ff}');
    for c in signs {
        for text in [format!("{c}"), format!("क{c}"), format!("{c}क"), format!("क{c}क"), format!("سات {c} hello"), format!("क\u{200c}{c}\u{200d}")] {
            if let Some(line) = vote(&text) {
                assert!(!has_hindi_letters(&line) && !wrong_script(&line, "ur"), "{text}: {line}");
            }
        }
    }
}

#[test]
fn the_vote_is_the_same_as_that_of_an_answer_in_urdu_letters() {
    let with = |ear1: &str, ear2: &str| -> Vec<State> {
        let line = settle(ear1, Some(ear2), "ur", &[], None, None);
        line.facts.iter().filter(|fact| fact.ear1.as_ref().is_some_and(|fact| fact.kind == "amount")).map(|fact| fact.state).collect()
    };
    let states = |ear1: &str, hindi: &str| with(ear1, &vote(hindi).expect(hindi));
    // Letter by letter नब्बे would be نبے, which no one reads, and 1,000 would be left.
    assert_eq!(states("قیمت نوے ہزار روپے ہے", "कीमत नब्बे हज़ार रुपये है"), [State::Clear]);
    assert_eq!(states("قیمت ساٹھ ہزار روپے ہے", "कीमत नब्बे हज़ार रुपये है"), [State::Checking], "ear 1 heard another number");
    // 70 and 77 sound alike, so 70 waits for one more listen, whoever wrote it.
    let seventy = "قیمت ستر ہزار روپے ہے";
    assert_eq!(states(seventy, "कीमत सत्तर हज़ार रुपये है"), with(seventy, seventy));
    assert_eq!(states("قیمت ستتر ہزار روپے ہے", "कीमत सत्तर हज़ार रुपये है"), [State::Checking]);
}

#[test]
fn no_word_stands_in_two_places() {
    let list = list();
    let open = list["open"].as_array().expect("open").iter().map(|word| (String::from("open"), word.as_str().expect("a word").to_owned()));
    let mut seen = std::collections::HashMap::new();
    for (urdu, hindi) in words("facts").into_iter().chain(words("ordinary")).chain(open) {
        if let Some(first) = seen.insert(hindi.clone(), urdu.clone()) {
            panic!("{hindi} is {first} and {urdu}");
        }
    }
}
