//! "4,000 riyals and 500 riyals" is one price in two pieces or two prices, and no text says which. What the question about it may do to the
//! rest of its line: nothing. Every other doubt keeps its own question, and what our user says is in the line, whichever they answer first.
//! The same when the other ear comes late.

mod one_line;
mod support;

use std::collections::BTreeSet;

use one_line::{Call, START};
use serde_json::{Value, json};
use support::judge::{Setting, judge};
use support::saved::{Clock, Sent};

/// The other ear in time, and after the line has settled.
const HEARD_AT: [u64; 2] = [2_900, 3_700];

const NAMES: [[&str; 3]; 2] = [["Khalid", "خالد", "خالد"], ["Omar", "عمر", "عمر"]];

fn call(lang: &str, one: &str, two: &str, heard_at: u64) -> Call {
    let mut call = Call::new(lang, if lang == "en" { "ar" } else { "en" }, &NAMES.map(Vec::from));
    call.end(one, lang);
    call.until(heard_at - 100);
    call.heard(heard_at, two);
    call.until(30_000);
    call
}

fn facts(call: &Call) -> Vec<&Value> {
    call.now()["facts"].as_array().expect("facts").iter().collect()
}

fn is_price(fact: &Value) -> bool {
    ["amount", "number"].contains(&fact["kind"].as_str().unwrap_or(""))
}

fn prices(call: &Call) -> Vec<(u64, String)> {
    facts(call).into_iter().filter(|fact| is_price(fact)).map(|fact| (fact["value"].as_u64().unwrap_or(0), fact["state"].as_str().unwrap_or("").to_string())).collect()
}

/// Our user answers the open question about the price, or about the other thing. `false`: nothing is asked there.
fn tap(call: &mut Call, at: u64, price: bool, reading: usize) -> bool {
    let Some(id) = facts(call).into_iter().find(|fact| fact["state"] == "ask" && is_price(fact) == price).map(|fact| fact["id"].clone()) else { return false };
    pick(call, at, &id, reading);
    true
}

fn pick(call: &mut Call, at: u64, id: &Value, reading: usize) {
    let data = json!({"line_id": "them-1", "fact_id": id, "reading": reading});
    call.put(at, "command", json!({"command": "fact.pick", "command_id": format!("k-{at}"), "call": "c_1", "data": data}));
    call.until(at + 900);
}

/// The rules of the contract that this call breaks, without the ones about its end: nobody hangs up here.
fn broken(call: &Call) -> BTreeSet<String> {
    let sent: Vec<Sent> = call.sent.iter().map(|message| Sent::new(START + message["at_ms"].as_u64().unwrap_or(0), message.to_string().into())).collect();
    let found = judge(&sent, Setting::of(Clock::default()));
    let of_the_end = ["left-open", "first-last"];
    let words = |what: &str| what.chars().filter(|c| !c.is_ascii_digit()).collect::<String>();
    found.broken.iter().filter(|one| !of_the_end.contains(&one.rule)).map(|one| format!("{} {} {}", one.rule, one.id, words(&one.what))).collect()
}

/// A line with a gap between the two prices, and what may stand there: two that sound alike for each kind of doubt.
const BETWEEN: [(&str, &str, &str, [[&str; 2]; 6]); 4] = [
    (
        "en",
        "You pay 4,000 riyals",
        "500 riyals on Friday",
        [["on Monday and", "on Sunday and"], ["tomorrow and", "today and"], ["in March and", "in May and"], ["monthly and", "yearly and"], ["to Khalid and", "to Omar and"], ["not", "and"]],
    ),
    (
        "ar",
        "تدفع 4,000 ريال",
        "500 ريال يوم الجمعة",
        [["يوم الاثنين و", "يوم الأحد و"], ["بكرة و", "اليوم و"], ["في مارس و", "في مايو و"], ["شهريا و", "سنويا و"], ["لخالد و", "لعمر و"], ["مو", "و"]],
    ),
    (
        "ur",
        "آپ 4,000 روپے",
        "500 روپے جمعہ کو دیں گے",
        [["پیر کو اور", "اتوار کو اور"], ["کل اور", "آج اور"], ["مارچ میں اور", "مئی میں اور"], ["ماہانہ اور", "سالانہ اور"], ["خالد کو اور", "عمر کو اور"], ["نہیں", "اور"]],
    ),
    (
        "ur-Latn",
        "aap 4,000 rupay",
        "500 rupay jumma ko denge",
        [["peer ko aur", "itwar ko aur"], ["kal aur", "aaj aur"], ["march mein aur", "may mein aur"], ["mahana aur", "salana aur"], ["Khalid ko aur", "Omar ko aur"], ["nahi", "aur"]],
    ),
];

#[test]
fn a_doubt_between_two_prices_is_asked_and_the_line_stays_red() {
    for (lang, front, behind, all) in BETWEEN {
        for [x, y] in all {
            for (this, that) in [(x, y), (y, x)] {
                let [one, two] = [this, that].map(|between| format!("{front} {between} {behind}").replace(" و 500", " و500"));
                for heard_at in HEARD_AT {
                    let case = format!("{one} / {two}, at {heard_at}");
                    let mut call = call(lang, &one, &two, heard_at);
                    let is_open = |call: &Call| prices(call).iter().map(|(value, _)| *value).eq([4_000, 500]) && prices(call).iter().all(|(_, state)| state != "clear");
                    assert!(is_open(&call), "{case}: both prices are there, and neither is clear: {}", call.now());
                    let of_both = |reading: &Value| reading["text"].as_str().is_some_and(|text| text.contains("000") && text.contains("500"));
                    assert!(!facts(&call).iter().flat_map(|fact| fact["readings"].as_array().into_iter().flatten()).any(of_both), "{case}: no question about both: {}", call.now());
                    // Two names that our user knows are red without a question, whatever stands beside them. In Arabic the "and" is a part of
                    // the 500, so a "not" there is asked with it.
                    let is_name = |fact: &&Value| fact["kind"] == "name";
                    if let Some(name) = facts(&call).into_iter().find(is_name) {
                        assert_eq!(name["state"], "not_checked", "{case}: {}", call.now());
                    } else if tap(&mut call, 31_000, false, 0) {
                        assert!(is_open(&call), "{case}: they stay red when the other one is answered: {}", call.now());
                    } else {
                        assert!(facts(&call).iter().any(|fact| fact["readings"][1]["kind"] == "not" && fact["state"] == "ask"), "{case}: the other doubt is asked: {}", call.now());
                    }
                    assert_eq!(broken(&call), BTreeSet::new(), "{case}");
                }
            }
        }
    }
}

/// Ear 1 "4 thousand on Monday and 5 hundred riyals", ear 2 "4,500 riyals on Sunday": the day is asked, and the price too.
#[test]
fn a_day_between_the_two_and_one_whole_number_in_the_other_ear() {
    for heard_at in HEARD_AT {
        let call = call("en", "The price is 4 thousand on Monday and 5 hundred riyals", "The price is 4,500 riyals on Sunday", heard_at);
        let asked: Vec<&str> = facts(&call).into_iter().filter(|fact| fact["state"] == "ask").filter_map(|fact| fact["question"]["text"].as_str()).collect();
        assert_eq!(asked, ["4,000 or 4,500 riyals?", "Monday or Sunday?", "Did you say 500 riyals?"], "at {heard_at}: {}", call.now());
        assert_eq!(broken(&call), BTreeSet::new(), "at {heard_at}");
    }
}

/// The same two prices with another coin or another number in one ear: what stands before them, the two coins, the "and", what stands behind
/// (in Arabic two prices with the same coin are one at the end of a line), and the question about the coin and about the number.
type Differs = (&'static str, &'static str, [&'static str; 2], &'static str, &'static str, [&'static str; 2], [&'static str; 2]);
const DIFFERS: [Differs; 4] = [
    ("en", "The price is", ["riyals", "dollars"], "and ", "", ["Riyals or dollars?", "Dollars or riyals?"], ["500 or 50 riyals?", "50 or 500 riyals?"]),
    ("ar", "السعر", ["ريال", "دولار"], "و", " يوم الجمعة", ["ريال أو دولار؟", "دولار أو ريال؟"], ["500 أو 50 ريال؟", "50 أو 500 ريال؟"]),
    ("ur", "قیمت", ["روپے", "ڈالر"], "اور ", " ہے", ["روپے یا ڈالر؟", "ڈالر یا روپے؟"], ["500 یا 50 روپے؟", "50 یا 500 روپے؟"]),
    ("ur-Latn", "qeemat", ["rupay", "dollar"], "aur ", " hai", ["Rupay ya dollar?", "Dollar ya rupay?"], ["500 ya 50 rupay?", "50 ya 500 rupay?"]),
];

fn asked(call: &Call) -> Vec<&str> {
    facts(call).into_iter().filter(|fact| fact["state"] == "ask").filter_map(|fact| fact["question"]["text"].as_str()).collect()
}

/// When the ears do not agree about the two numbers and their coins, that is the doubt, and nobody asks whether the two are one price.
#[test]
fn another_coin_or_another_number_is_the_question_and_nothing_is_clear() {
    let mut bad = Vec::new();
    for (lang, front, [coin, other_coin], and, end, coins, numbers) in DIFFERS {
        let line = |x: &str, y: &str| format!("{front} 4,000{x} {and}{y}{end}");
        let of = |coin: &str| format!(" {coin}");
        let (plain, same) = (line("", &format!("500{}", of(coin))), line(&of(coin), &format!("500{}", of(coin))));
        let first = line(&of(other_coin), &format!("500{}", of(coin)));
        let second = line(&of(coin), &format!("500{}", of(other_coin)));
        let all = line(&of(other_coin), &format!("500{}", of(other_coin)));
        let (fifty, plain_fifty) = (line(&of(coin), &format!("50{}", of(coin))), line("", &format!("50{}", of(coin))));
        for (one, two, question, how_many) in [(&same, &first, coins, 1), (&same, &second, coins, 1), (&same, &all, coins, 2), (&same, &fifty, numbers, 1), (&plain, &plain_fifty, numbers, 1)] {
            for (turned, one, two) in [(0, one, two), (1, two, one)] {
                for heard_at in HEARD_AT {
                    let call = call(lang, one, two, heard_at);
                    let is_open = prices(&call).iter().all(|(_, state)| state != "clear") && prices(&call).len() == 2;
                    if asked(&call) != vec![question[turned]; how_many] || !is_open || !broken(&call).is_empty() {
                        bad.push(format!("{one} / {two}, at {heard_at}: {:?} {:?} {:?}", asked(&call), prices(&call), broken(&call)));
                    }
                }
            }
        }
    }
    assert!(bad.is_empty(), "{} are wrong:\n{}", bad.len(), bad.join("\n"));
}

/// Our user says which one it is: that number is clear with it, the other one stays, and no button writes a number two times or drops one.
#[test]
fn a_tap_on_another_number_keeps_the_other_one() {
    for (one, two, taps) in [
        ("We pay 4,000 and 500 riyals", "We pay 4,000 and 50 riyals", ["We pay 4,000 and 500 riyals", "We pay 4,000 and 50 riyals"]),
        ("We pay 4,000 and 500 riyals", "We pay 4000 cash and 50", ["We pay 4,000 and 500 riyals", "We pay 4,000 and 50"]),
        ("We pay 4,000 and 500 riyals tomorrow", "We pay 4,000 riyals tomorrow and 50 riyals", ["We pay 4,000 and 500 riyals tomorrow", "We pay 4,000 and 50 riyals tomorrow"]),
    ] {
        for heard_at in HEARD_AT {
            for (reading, shown) in taps.iter().enumerate() {
                let mut call = call("en", one, two, heard_at);
                assert!(tap(&mut call, 31_000, true, reading), "{one} / {two}, at {heard_at}: {}", call.now());
                assert_eq!(call.now()["shown"]["text"], *shown, "{one} / {two}, at {heard_at}, button {reading}");
                assert_eq!(prices(&call)[0], (4_000, "not_checked".to_string()), "{one} / {two}, at {heard_at}, button {reading}");
                assert_eq!(broken(&call), BTreeSet::new(), "{one} / {two}, at {heard_at}, button {reading}");
            }
        }
    }
}

/// "4,500 and 6,000" said in one breath is no 506,000, whatever stands between the first two.
#[test]
fn no_five_hundred_and_six_thousand_behind_a_thousand() {
    for (lang, line) in [
        ("en", "The rent is four thousand monthly five hundred and six thousand riyals"),
        ("en", "It is between SAR 4000 in May and 5 hundred and six thousand"),
        ("ar", "الإيجار أربعة آلاف شهريا وخمسمية وستة آلاف ريال"),
        ("ur", "کرایہ چار ہزار ماہانہ پانچ سو اور چھ ہزار روپے ہے"),
        ("ur-Latn", "kiraya char hazar mahana paanch sau aur chay hazar rupay hai"),
    ] {
        for heard_at in HEARD_AT {
            let call = call(lang, line, line, heard_at);
            assert!(!prices(&call).is_empty() && prices(&call).iter().all(|(_, state)| state != "clear"), "{line}, at {heard_at}: {}", call.now());
        }
    }
}

/// Two prices with a doubt behind them.
const BEHIND: [(&str, &str, [&str; 2]); 4] = [
    ("en", "The price is 4,000 riyals and 500 riyals", ["on Monday", "on Sunday"]),
    ("ar", "السعر 4000 ريال و500 ريال", ["يوم الاثنين", "يوم الأحد"]),
    ("ur", "قیمت 4,000 روپے اور 500 روپے ہے", ["پیر کو", "اتوار کو"]),
    ("ur-Latn", "qeemat 4,000 rupay aur 500 rupay hai", ["peer ko", "itwar ko"]),
];

/// The first button has the words as they were heard: both prices are said then. The second one says the sum.
#[test]
fn what_our_user_says_of_two_prices_is_in_the_line() {
    let clear = |all: &[u64]| all.iter().map(|value| (*value, "clear".to_string())).collect::<Vec<_>>();
    for (lang, front, [x, y]) in BEHIND {
        let [one, two] = [x, y].map(|day| format!("{front} {day}"));
        for heard_at in HEARD_AT {
            // Two facts that become one when the line settles break rules by themselves, "200 and 50 dirhams" too. A tap may add none.
            let before = broken(&call(lang, &one, &two, heard_at));
            for price_first in [true, false] {
                for (reading, said) in [(0, &[4_000, 500][..]), (1, &[4_500][..])] {
                    let case = format!("{one} / {two}, at {heard_at}, the price first: {price_first}, button {reading}");
                    let mut call = call(lang, &one, &two, heard_at);
                    assert!(tap(&mut call, 31_000, price_first, if price_first { reading } else { 1 }), "{case}: {}", call.now());
                    assert!(facts(&call).iter().any(|fact| fact["state"] == "ask"), "{case}: the other question stays: {}", call.now());
                    assert!(tap(&mut call, 32_000, !price_first, if price_first { 1 } else { reading }), "{case}: {}", call.now());
                    assert_eq!(prices(&call), clear(said), "{case}: {}", call.now());
                    assert!(facts(&call).iter().all(|fact| fact["state"] == "clear"), "{case}: {}", call.now());
                    assert!(call.now()["shown"]["text"].as_str().is_some_and(|text| text.contains(y) && !text.contains(x)), "{case}: {}", call.now());
                    // the same tap once more changes nothing
                    let (line, id) = (call.now().clone(), facts(&call).into_iter().rfind(|fact| is_price(fact)).map(|fact| fact["id"].clone()).expect("a price"));
                    pick(&mut call, 33_000, &id, reading);
                    assert_eq!(&line, call.now(), "{case}: tapped two times");
                    assert_eq!(broken(&call).difference(&before).collect::<Vec<_>>(), Vec::<&String>::new(), "{case}");
                }
            }
        }
    }
}

/// The words of a button stand in the question one time, also when the other ear has only one of the two prices and comes late.
#[test]
fn no_question_has_the_same_words_two_times() {
    for (lang, front, first, and, second) in [
        ("en", "The price is", ["SAR 4000", "4,000 riyals", "4 thousand"], "and", ["5 hundred riyals", "500 riyals", "five hundred"]),
        ("ar", "السعر", ["4000", "4,000 ريال", "4 آلاف"], "و", ["5 مئة ريال", "500 ريال", "خمسمية"]),
        ("ur", "قیمت", ["4000", "4,000 روپے", "4 ہزار"], "اور", ["5 سو روپے", "500 روپے", "پانچ سو"]),
        ("ur-Latn", "qeemat", ["4000", "4,000 rupay", "4 hazar"], "aur", ["5 sau rupay", "500 rupay", "paanch sau"]),
    ] {
        let or = json!({"en": " or ", "ar": " أو ", "ur": " یا ", "ur-Latn": " ya "})[lang].as_str().expect("a word").to_string();
        for (x, y) in first.iter().flat_map(|x| second.iter().map(move |y| (x, y))) {
            let both = format!("{front} {x} {and} {y}").replace("و ", "و").replace("السعر و", "السعر ");
            for other in [format!("{front} {y}"), format!("{front} {x}"), both.clone()] {
                for (one, two) in [(&both, &other), (&other, &both)] {
                    for heard_at in HEARD_AT {
                        let call = call(lang, one, two, heard_at);
                        for question in facts(&call).into_iter().filter_map(|fact| fact["question"]["text"].as_str()) {
                            let mut said: Vec<String> = question.trim_end_matches(['?', '؟']).split(&or).map(|part| part.trim().to_lowercase()).collect();
                            let all = said.len();
                            said.sort();
                            said.dedup();
                            assert_eq!(said.len(), all, "{one} / {two}, at {heard_at}: {question}");
                        }
                    }
                }
            }
        }
    }
}
