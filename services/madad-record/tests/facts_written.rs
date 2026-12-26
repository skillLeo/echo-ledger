//! What the screen shows where an engine wrote a word in its own way: a "not" inside the word beside it (موكراتشي is مو كراتشي, "not
//! Karachi"), and a coin as it sounds to it ("750 reals"). The words of the screen are those of the shared rules, whichever ear they
//! come from, and a fact stands in the ear's own words with whole words.

mod facts_help;
mod one_line;

use std::collections::BTreeSet;

use facts_help::{at, ear2, heard, job, names, row, settled_row, state, words};
use madad_core::settle::{settle as rules, show_from_default};
use madad_record::facts::{HeardLine, alone, finished, question, with_ear2, with_late_ear2};
use madad_record::input::Settled;
use one_line::Call;
use serde_json::{Value, json};

/// Language, what ear 1 heard, the words of the screen, and the facts: a row as in facts_lines.rs, and behind "of" what was heard.
type One = &'static [(&'static str, &'static str, &'static str, &'static str)];

const ONE_EAR: One = &[
    ("ar", "الاجتماع موكراتشي.", "الاجتماع مو كراتشي.", "not not «مو» of «موكراتشي»"),
    ("ar", "👍 الاجتماع موكراتشي.", "👍 الاجتماع مو كراتشي.", "not not «مو» of «موكراتشي»"),
    (
        "ar",
        "موخالد المنصوري بيدفع.",
        "مو خالد المنصوري بيدفع.",
        "not not «مو» of «موخالد» · name خالد_المنصوري =khalid «خالد المنصوري» of «موخالد المنصوري»",
    ),
    // Lahore is on no list of this call, and still written as everybody writes it.
    ("ar", "نروح لهورمودبي.", "نروح لاهور مو دبي.", "not not «مو» of «لهورمودبي»"),
    // Nobody can tell whether this is ديفيد or مو ديفيد: it stays as it was heard, and waits for one more ear.
    ("ar", "مديفيد بيوقع.", "مديفيد بيوقع.", "not not «مديفيد» of «مديفيد»"),
    ("ar", "السعر 4600 ديرهمس.", "السعر 4600 درهم.", "amount 4600 dirham «4600 درهم» of «4600 ديرهمس»"),
    ("ur", "قیمت 5000 ڈالرز ہے۔", "قیمت 5000 ڈالر ہے۔", "amount 5000 dollar «5000 ڈالر» of «5000 ڈالرز»"),
    ("ur", "یہ 76,000 ڈیرہمز ہے۔", "یہ 76,000 درہم ہے۔", "amount 76000 dirham «76,000 درہم» of «76,000 ڈیرہمز»"),
    ("en", "That is 750 reals.", "That is 750 riyals.", "amount 750 riyal «750 riyals» of «750 reals»"),
    (
        "en",
        "Khalid Al Mansuri pays 750 reals today.",
        "Khalid Al Mansoori pays 750 riyals today.",
        "name Khalid_Al_Mansoori =khalid «Khalid Al Mansoori» of «Khalid Al Mansuri» · amount 750 riyal «750 riyals» of «750 reals» · \
         day today «today» of «today»",
    ),
    // Reels are also something else, and one ear alone may be wrong: nothing is written over them.
    ("en", "We order 1,200 reels.", "We order 1,200 reels.", "amount 1200 riyal «1,200 reels» of «1,200 reels»"),
];

#[test]
fn one_ear() {
    let names = names();
    let mut wrong = Vec::new();
    for (lang, text, screen, wanted) in ONE_EAR {
        let words = words(text, &[]);
        let line = HeardLine { words: &words, ..heard(text, lang) };
        let (shown, facts) = finished(&line, &names);
        assert_eq!(shown.text, rules(text, None, lang, &[], None, Some(&names)).shown, "the shared rules write it");
        assert_eq!(shown.names, shown.text != *text, "{text}: it says when it is written in another way");
        let of = |place| at(text, place);
        let got: Vec<String> = facts.iter().map(|f| format!("{} of «{}»", row(f, &shown.text), of(f.in_heard.unwrap()))).collect();
        if (shown.text.as_str(), got.join(" · ").as_str()) != (*screen, *wanted) {
            wrong.push(format!("{lang} {text}\n  wanted {screen} {wanted}\n  got    {} {}", shown.text, got.join(" · ")));
        }
        for fact in alone(&line, facts) {
            assert!(!matches!(fact.kind.as_str(), "not" | "name") || state(&fact) == "held", "one ear is not enough: {text}");
            let (button, screen) = (fact.readings[0].text.replace(',', ""), at(&shown.text, fact.in_shown).replace(',', ""));
            assert!(fact.kind == "name" || button == screen, "{text}: the button {button} says what is shown, {screen}");
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), ONE_EAR.len(), wrong.join("\n"));
}

/// Language, ear 1, ear 2, the words of the screen, whose they are ("agrees": both say the same, and the shared rules choose), and the
/// facts as in facts_ears.rs.
type Two = &'static [(&'static str, &'static str, &'static str, &'static str, &'static str, &'static [&'static str])];

const TWO_EARS: Two = &[
    (
        "ar",
        "الاجتماع موكراتشي.",
        "الاجتماع موكراتشي.",
        "الاجتماع مو كراتشي.",
        "agrees",
        &["clear not not «مو» [not=مو(2)]"],
    ),
    ("ar", "الاجتماع موكراتشي.", "الاجتماع مو كراتشي.", "الاجتماع مو كراتشي.", "agrees", &["clear not not «مو» [not=مو(2)]"]),
    ("ar", "الاجتماع مو كراتشي.", "الاجتماع موكراتشي.", "الاجتماع مو كراتشي.", "agrees", &["clear not not «مو» [not=مو(2)]"]),
    (
        "ar",
        "الاجتماع موكراتشي.",
        "الاجتماع كراتشي.",
        "الاجتماع مو كراتشي.",
        "Ear1",
        &["checking not not «مو كراتشي» [not=مو كراتشي(1) | null=كراتشي(1)]"],
    ),
    (
        "ar",
        "الاجتماع كراتشي.",
        "الاجتماع موكراتشي.",
        "الاجتماع كراتشي.",
        "Ear1",
        &["checking not not «كراتشي» -heard-shown [null=كراتشي(1) | not=مو كراتشي(1)]"],
    ),
    ("en", "That is 750 reals.", "That is 750 riyals.", "That is 750 riyals.", "agrees", &["clear amount 750 riyal «750 riyals» [750 riyal=750 riyals(2)]"]),
    ("en", "That is 750 riyals.", "That is 750 reals.", "That is 750 riyals.", "agrees", &["clear amount 750 riyal «750 riyals» [750 riyal=750 riyals(2)]"]),
    ("en", "That is 750 reals.", "That is 750 reals.", "That is 750 riyals.", "agrees", &["clear amount 750 riyal «750 riyals» [750 riyal=750 riyals(2)]"]),
    (
        "en",
        "That is 750 reals.",
        "That is 715 reals.",
        "That is 750 riyals.",
        "Ear1",
        &["checking amount 750 riyal «750 riyals» [750 riyal=750 riyals(1) | 715 riyal=715 riyals(1)]"],
    ),
    // The other ear heard the coin, so these reels are riyals.
    ("en", "We pay 1,200 reels.", "We pay 1,200 riyals.", "We pay 1,200 riyals.", "agrees", &["clear amount 1200 riyal «1,200 riyals» [1200 riyal=1,200 riyals(2)]"]),
    ("ur", "یہ 76,000 ڈیرہمز ہے۔", "یہ 76,000 درہم ہے۔", "یہ 76,000 درہم ہے۔", "agrees", &["clear amount 76000 dirham «76,000 درہم» [76000 dirham=76,000 درہم(2)]"]),
];

fn of_two(lang: &str, one: &str, two: &str, how: fn(&madad_record::output::SecondEar, &madad_record::facts::Ear2Words, &madad_core::names::NameList) -> Settled) -> Settled {
    how(&job(one, lang, words(one, &[]), &names()), &ear2(two), &names())
}

#[test]
fn two_ears() {
    let mut wrong = Vec::new();
    for (lang, one, two, screen, who, facts) in TWO_EARS {
        let settled = of_two(lang, one, two, with_ear2);
        assert_eq!(settled.shown.names, settled.shown.text != *if settled.shown.from == madad_record::record::Ear::Ear2 { two } else { one }, "{one} / {two}");
        let agrees = settled.ear2.as_ref().is_some_and(|e| e.agrees);
        let got: Vec<String> = settled.facts.iter().map(|f| settled_row(f, &settled.shown.text)).collect();
        let who_got = if agrees { "agrees".to_string() } else { format!("{:?}", settled.shown.from) };
        assert!(!agrees || format!("{:?}", settled.shown.from).to_lowercase() == show_from_default(lang), "{one} / {two}: whose words they are");
        if (settled.shown.text.as_str(), who_got.as_str()) != (*screen, *who) || got != *facts {
            wrong.push(format!("{lang} {one} / {two}\n  wanted {screen} {who} {facts:#?}\n  got    {} {who_got} {got:#?}", settled.shown.text));
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), TWO_EARS.len(), wrong.join("\n"));
}

/// The words of a line that has settled stay as they are, whatever a late ear writes, and so do its facts.
#[test]
fn a_late_ear() {
    for (lang, one, two, ..) in TWO_EARS {
        let first = finished(&heard(one, lang), &names()).0;
        assert_eq!(of_two(lang, one, two, with_late_ear2).shown.text, first.text, "{one} / {two}");
    }
    // So do its facts: 250 is another reading of the 200, and not one price in the place of both.
    let settled = of_two("en", "It is 200 and 50 dirhams today.", "It is 250 dirhams today.", with_late_ear2);
    let facts: Vec<String> = settled.facts.iter().map(|fact| settled_row(fact, &settled.shown.text)).collect();
    let own = ["checking number 200 «200» [200=200(1) | amount:250 dirham=250 dirhams(1)]", "held amount 50 dirham «50 dirhams» [50 dirham=50 dirhams(1)]"];
    assert_eq!(facts[..2], own);
}

/// Through the whole call: the line of the record, what it says about itself, and what is given to the engine that translates.
/// Somebody listens to a fact again in the sound of its own words, also behind a word that is written apart.
#[test]
fn where_it_was_said() {
    let text = "موخالد المنصوري يروح لهورمودبي يوم 15 يناير بمبلغ 750 ريال.";
    let words = words(text, &[]);
    let line = HeardLine { words: &words, ..heard(text, "ar") };
    let (_, facts) = finished(&line, &names());
    let said = |fact: &madad_record::record::Fact| {
        let [from, to] = fact.sound.expect("a sound");
        let inside = words.iter().filter(|word| word.start_ms.unwrap() >= from && word.end_ms.unwrap() <= to);
        format!("{} {}", fact.kind, inside.map(|word| word.text.as_str()).collect::<Vec<_>>().join(" "))
    };
    let all: Vec<String> = facts.iter().map(said).collect();
    assert_eq!(all, ["not موخالد", "name موخالد المنصوري", "not لهورمودبي", "date يوم 15 يناير", "amount 750 ريال."]);
}

#[test]
fn the_line_of_a_call() {
    for (from, heard, second, screen, fact, own) in [
        ("ar", "الاجتماع موكراتشي.", "الاجتماع موكراتشي.", "الاجتماع مو كراتشي.", "مو", "موكراتشي"),
        ("en", "That is 750 reals.", "That is 750 reals.", "That is 750 riyals.", "750 riyals", "750 reals"),
    ] {
        let mut call = Call::new(from, if from == "en" { "ar" } else { "en" }, &[]);
        call.end(heard, from);
        let check = |line: &Value, state: &str| {
            assert_eq!((&line["shown"]["text"], &line["shown"]["names"], &line["heard"]["text"]), (&json!(screen), &json!(true), &json!(heard)), "{line}");
            let one = &line["facts"][0];
            let place = |of: &Value, text: &str| at(text, serde_json::from_value(of.clone()).expect("a place"));
            assert_eq!((one["state"].as_str(), place(&one["in_shown"], screen), place(&one["in_heard"], heard)), (Some(state), fact.into(), own.into()), "{line}");
        };
        check(call.lines("line.final").next().expect("a finished line"), "held");
        assert_eq!(call.asked[0].text, screen, "the engine that translates reads the words of the screen");
        call.heard(2_900, second);
        check(call.lines("line.settled").next().expect("a settled line"), "clear");
        assert_eq!(call.asked.len(), 1, "the words are the same, so nothing is translated again");
    }
}

/// The words of an ear that listened again are written in the same way.
#[test]
fn what_is_heard_again() {
    // Its place is the one of the question: all the words that were asked for.
    for (from, one, two, fact, words, screen) in [
        ("en", "That is 750 reals.", "That is 715 reals.", "715 riyals", "715 reals", "That is 715 riyals."),
        ("en", "We pay 7,500 riyals.", "We pay 7,150 riyals.", "7,150 riyals", "7,150 reels", "We pay 7,150 riyals."),
        // Behind less than a thousand reels are no coin, and a number alone is no price: the words of the ear that had it stand there.
        ("en", "That is 750 riyals.", "That is 715 riyals.", "715 riyals", "715 reels", "That is 715 riyals."),
        ("en", "That is 750 riyals.", "That is 715 riyals.", "715 riyals", "715", "That is 715 riyals."),
        ("ar", "الاجتماع كراتشي.", "الاجتماع موكراتشي.", "مو كراتشي", "موكراتشي", "الاجتماع مو كراتشي."),
    ] {
        let mut call = Call::new(from, if from == "en" { "ar" } else { "en" }, &[]);
        call.end(one, from);
        call.heard(2_900, two);
        let mut now = call.now()["facts"][0].clone();
        assert_eq!(now["state"], "checking", "{}", call.now());
        assert!(now["readings"].to_string().contains(fact), "the question asks for the words of the screen: {now}");
        now["readings"][1]["ears"] = json!(2);
        (now["value"], now["ears"], now["state"]) = (now["readings"][1]["value"].clone(), json!(2), json!("clear"));
        let made_from = call.now()["shown"]["text"].clone();
        call.put(4_000, "fact", json!({"line_id": "them-1", "made_from": made_from, "round": 1, "by": "listen_again", "words": words, "fact": now}));
        let line = call.now();
        assert_eq!((&line["shown"]["text"], &line["shown"]["corrected"], &line["facts"][0]["state"]), (&json!(screen), &json!(true), &json!("clear")), "{line}");
        assert_eq!(at(screen, serde_json::from_value(line["facts"][0]["in_shown"].clone()).expect("a place")), fact);
    }
}

/// A "not" that one ear heard is asked for with the word beside it. Both readings say all the words of their place, because the question
/// stands there: "not or included?" would have lost the breakfast its "included", and so would whoever taps "not".
#[test]
fn a_question_says_every_word_of_its_place() {
    for (from, one, two, both, screen) in [
        ("en", "Breakfast is not included today.", "Breakfast is included today.", ["not included", "included"], "Breakfast is not included or included? today."),
        ("ar", "ما نقدر نسلم اليوم.", "نقدر نسلم اليوم.", ["ما نقدر", "نقدر"], "ما نقدر أو نقدر؟ نسلم اليوم."),
        ("ur", "ہم کل نہیں بھیج سکتے۔", "ہم کل بھیج سکتے۔", ["نہیں بھیج", "بھیج"], "ہم کل نہیں بھیج یا بھیج؟ سکتے۔"),
    ] {
        let mut call = Call::new(from, if from == "en" { "ar" } else { "en" }, &[]);
        call.end(one, from);
        call.heard(2_900, two);
        call.until(30_000);
        let line = call.now();
        let asked = line["facts"].as_array().expect("facts").iter().find(|fact| fact["state"] == "ask").unwrap_or_else(|| panic!("no question: {line}"));
        let said: Vec<&str> = asked["readings"].as_array().expect("readings").iter().filter_map(|r| r["text"].as_str()).collect();
        assert_eq!((said.as_slice(), line["shown"]["text"].as_str()), (both.as_slice(), Some(screen)), "{line}");
    }
}

/// The button of the other ear has the coin that this ear heard with its number: "1,200 reels" stay reels, also when both ears heard
/// "5,000 riyals" in the same line. A coin in another spelling is written as everybody writes it.
#[test]
fn a_button_has_no_coin_that_nobody_heard() {
    for (from, one, two, both, screen) in [
        ("en", "We need 12 reels and paid 5,000 riyals.", "We need 1,200 reels and paid 5,000 riyals.", ["12", "1,200 reels"], "We need 12 or 1,200 reels? reels and paid 5,000 riyals."),
        ("en", "We need 82 real and paid 5,000 riyals.", "We need 8,200 real and paid 5,000 riyals.", ["82", "8,200 real"], "We need 82 or 8,200 real? real and paid 5,000 riyals."),
        ("ar", "نحتاج 24 درام ودفعنا 5,000 درهم.", "نحتاج 2,400 درام ودفعنا 5,000 درهم.", ["24", "2,400 درام"], "نحتاج 24 أو 2,400 درام؟ درام ودفعنا 5,000 درهم."),
        ("en", "We paid 7,000 riyals.", "We paid 9,000 reals.", ["7,000 riyals", "9,000 riyals"], "We paid 7,000 or 9,000 riyals?."),
    ] {
        for how in [with_ear2, with_late_ear2] {
            let settled = of_two(from, one, two, how);
            let asked = settled.facts.iter().find(|fact| state(fact) == "checking").unwrap_or_else(|| panic!("no doubt: {one} / {two}"));
            let said: Vec<&str> = asked.readings.iter().map(|r| r.text.as_str()).collect();
            assert_eq!(said, both, "{one} / {two}");
        }
        let mut call = Call::new(from, if from == "en" { "ar" } else { "en" }, &[]);
        call.end(one, from);
        call.heard(2_900, two);
        call.until(30_000);
        let line = call.now();
        assert!(line["facts"].as_array().expect("facts").iter().any(|fact| fact["state"] == "ask"), "it is asked: {line}");
        assert_eq!(line["shown"]["text"].as_str(), Some(screen), "{one} / {two}");
    }
}

/// The same on the screen, and in the question for a reader of another language: "1,200 reels" are riyals only when the other ear heard
/// 1,200 riyals there.
#[test]
fn the_screen_and_the_question_have_no_coin_that_nobody_heard() {
    let play = |one: &str, two: &str, me: &str| {
        let mut call = Call::new("en", me, &[]);
        call.end(one, "en");
        call.heard(2_900, two);
        call.until(30_000);
        call.now().clone()
    };
    let (many, few) = ("We need 1,200 reels and paid 5,000 riyals.", "We need 12 reels and paid 5,000 riyals.");
    let both = play(many, many, "ar");
    assert_eq!((both["shown"]["text"].as_str(), both["facts"][0]["state"].as_str()), (Some(many), Some("not_checked")), "{both}");
    let heard = play(many, "We need 1,200 riyals and paid 5,000 riyals.", "ar");
    assert_eq!((heard["shown"]["text"].as_str(), heard["facts"][0]["state"].as_str()), (Some("We need 1,200 riyals and paid 5,000 riyals."), Some("clear")), "{heard}");
    for (one, two, me, asked, meaning) in [
        (few, many, "ar", "12 or 1,200 reels?", "12 أو 1,200 reels؟"),
        (few, many, "ur", "12 or 1,200 reels?", "12 یا 1,200 reels؟"),
        (many, few, "ar", "1,200 reels or 12?", "1,200 reels أو 12؟"),
    ] {
        let line = play(one, two, me);
        let fact = &line["facts"][0];
        assert_eq!((fact["state"].as_str(), fact["question"]["text"].as_str(), fact["question"]["meaning"]["text"].as_str()), (Some("ask"), Some(asked), Some(meaning)), "{line}");
    }
    let late = of_two("en", many, "We need 1,200 riyals and paid 5,000 riyals.", with_late_ear2);
    assert_eq!(late.shown.text, many, "the line has settled with these words");
}

/// "Two hundred and fifty dirhams" as an engine writes it, "200 and 50 dirhams", is one price as soon as ear 2 wrote 250: on the screen, and
/// as one fact with the words of both pieces. When both ears wrote the pieces somebody has to say it, see `both_ears_wrote_pieces`.
#[test]
fn a_number_in_two_pieces_is_one() {
    for (from, one, two, screen, wanted) in [
        ("en", "It is 200 and 50 dirhams today.", "It is 250 dirhams today.", "It is 250 dirhams today.", "clear 250 «250 dirhams» of «200 and 50 dirhams»"),
        ("en", "That is 7,000, 200 rupees.", "That is 7,200 rupees.", "That is 7,200 rupees.", "clear 7200 «7,200 rupees» of «7,000, 200 rupees»"),
        ("ar", "خليها لك 2000، و400 درهم للحبة.", "خليها لك 2,400 درهم للحبة.", "خليها لك 2400 درهم للحبة.", "clear 2400 «2400 درهم» of «2000، و400 درهم»"),
        ("en", "The rent is 9 to 7,000 rupees.", "The rent is 97,000 rupees.", "The rent is 97,000 rupees.", "clear 97000 «97,000 rupees» of «9 to 7,000 rupees»"),
        ("ar", "السعر 8 40,000 ريال.", "السعر 48 ألف ريال.", "السعر 48,000 ريال.", "clear 48000 «48,000 ريال» of «8 40,000 ريال»"),
        ("en", "We made 1,200 reels in total.", "We made 1,200 reels in total.", "We made 1,200 reels in total.", "not_checked 1200 «1,200 reels» of «1,200 reels»"),
    ] {
        let mut call = Call::new(from, if from == "en" { "ar" } else { "en" }, &[]);
        call.end(one, from);
        call.heard(2_900, two);
        call.until(30_000);
        let line = call.now();
        let place = |of: &Value, text: &str| at(text, serde_json::from_value(of.clone()).expect("a place"));
        let prices: Vec<&Value> = line["facts"].as_array().expect("facts").iter().filter(|fact| ["amount", "number"].contains(&fact["kind"].as_str().unwrap_or(""))).collect();
        let [price] = prices.as_slice() else { panic!("one price: {line}") };
        let got = format!("{} {} «{}» of «{}»", price["state"].as_str().unwrap_or(""), price["value"], place(&price["in_shown"], screen), place(&price["in_heard"], one));
        assert_eq!((line["shown"]["text"].as_str(), got.as_str()), (Some(screen), wanted), "{line}");
        assert_eq!(price["readings"].as_array().map(Vec::len), Some(1), "the pieces are no readings of it: {line}");
    }
}

/// The same when ear 2 answers after the line has settled: the words stay as they are, and they are one price. Until then nobody uses one
/// of the pieces, however surely ear 1 heard it.
#[test]
fn a_number_in_two_pieces_is_one_when_ear_2_is_late() {
    for (from, one, two, wanted) in [
        ("ar", "هذا الـ price 5000 و600 درهم بدون installation.", "هذا الـ Price 5600 درهم بدون Installation", "clear 5600 «5000 و600 درهم»"),
        ("ar", "خليها لك 2000، و400 درهم للحبة.", "خليها لك 2,400 درهم للحبة.", "clear 2400 «2000، و400 درهم»"),
        ("en", "It is 200 and 50 dirhams today.", "It is 250 dirhams today.", "clear 250 «200 and 50 dirhams»"),
        ("en", "That is 7,000, 200 rupees.", "That is 7,200 rupees.", "clear 7200 «7,000, 200 rupees»"),
        ("en", "The rent is 9 to 7,000 rupees.", "The rent is 97,000 rupees.", "clear 97000 «9 to 7,000 rupees»"),
        ("ar", "السعر 8، و20,000 ريال.", "السعر 28 ألف ريال.", "clear 28000 «8، و20,000 ريال»"),
    ] {
        let mut call = Call::new(from, if from == "en" { "ar" } else { "en" }, &[]);
        call.end_sure(one, from);
        call.until(3_600);
        let prices = |line: &Value| -> Vec<Value> { line["facts"].as_array().expect("facts").iter().filter(|fact| ["amount", "number"].contains(&fact["kind"].as_str().unwrap_or(""))).cloned().collect() };
        let line = call.now();
        assert!(prices(line).iter().all(|fact| fact["state"] == "held"), "one ear is not enough for a piece: {line}");
        call.heard(3_700, two);
        let settled = call.now().clone();
        call.until(30_000);
        let line = call.now();
        let place = |of: &Value, text: &str| at(text, serde_json::from_value(of.clone()).expect("a place"));
        let said = |line: &Value| prices(line).iter().map(|fact| format!("{} {} «{}»", fact["state"].as_str().unwrap_or(""), fact["value"], place(&fact["in_shown"], one))).collect::<Vec<_>>().join(", ");
        assert_eq!((line["shown"]["text"].as_str(), said(line).as_str()), (Some(one), wanted), "{line}");
        assert!(!wanted.starts_with("clear") || said(&settled) == wanted, "at once: {settled}");
        assert!(prices(line).iter().all(|fact| fact["readings"].as_array().map(Vec::len) == Some(1)), "the pieces are no readings of it: {line}");
    }
}

/// "9 to 7,000 rupees" in both ears is 97,000, or nobody knows what: a question with the words that were heard, never a clear 7,000. In time
/// the number that people say stands on the screen. The words of a settled line never change, so there what stands is the first reading.
#[test]
fn both_ears_wrote_pieces() {
    for (from, one, two, in_time, late) in [
        ("en", "The rent is 9 to 7,000 rupees.", "The rent is 9-7 thousand rupees.", "97,000 rupees or 9-7 thousand rupees?", "9 to 7,000 rupees or 97,000 rupees?"),
        ("en", "The rent is 9-7 thousand rupees.", "The rent is 9 to 7,000 rupees.", "97,000 rupees or 9 to 7,000 rupees?", "9-7 thousand rupees or 97,000 rupees?"),
        ("en", "It is 6 to 7,000 dollars.", "It is 6-7 thousand dollars.", "6 to 7,000 dollars or 67,000 dollars?", "6 to 7,000 dollars or 67,000 dollars?"),
        ("en", "It is 6 to 7,000 dollars.", "It is 67,000 dollars.", "6 to 7,000 dollars or 67,000 dollars?", "6 to 7,000 dollars or 67,000 dollars?"),
        ("en", "It is 67,000 dollars.", "It is 6 to 7,000 dollars.", "67,000 dollars or 6 to 7,000 dollars?", "67,000 dollars or 6 to 7,000 dollars?"),
        ("en", "Fitting is 100 and 50 dirhams.", "Fitting is 100 and 50 dirhams.", "100 and 50 dirhams or 150 dirhams?", "100 and 50 dirhams or 150 dirhams?"),
        ("ar", "السعر 8، و60,000 درهم.", "السعر ثمانية، وستين ألف درهم.", "68,000 درهم أو ثمانية، وستين ألف درهم؟", "8، و60,000 درهم أو 68,000 درهم؟"),
        ("ar", "السعر ميتين و50,000 درهم.", "السعر ميتين و50 ألف درهم.", "ميتين و50,000 درهم أو 250,000 درهم؟", "ميتين و50,000 درهم أو 250,000 درهم؟"),
        ("en", "It is 60 7,000 dollars.", "It is 6 to 7,000 dollars.", "60 7,000 dollars or 67,000 dollars?", "60 7,000 dollars or 67,000 dollars?"),
        ("en", "It is 6 to 7,000 dollars.", "It is 60 7,000 dollars.", "6 to 7,000 dollars or 67,000 dollars?", "6 to 7,000 dollars or 67,000 dollars?"),
        ("ar", "الإيجار 750.000 دينار.", "الإيجار 750.000 دينار.", "750,000 أو 750 دينار؟", "750,000 أو 750 دينار؟"),
    ] {
        for (heard_at, is_sure, sound, asked) in [
            (2_900, true, None, in_time),
            (2_900, false, None, in_time),
            (2_900, true, Some("quiet"), in_time),
            (3_700, true, None, late),
            (3_700, false, None, late),
            (3_700, true, Some("quiet"), late),
        ] {
            let mut call = Call::new(from, if from == "en" { "ar" } else { "en" }, &[]);
            let words: Vec<Value> = one.split(' ').map(|word| json!({"text": word, "conf": if is_sure { 0.99 } else { 0.6 }})).collect();
            let mut end = json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": one, "words": words, "lang": from});
            if let Some(sound) = sound {
                end["sound"] = json!(sound);
            }
            call.put(2_100, "end", end);
            call.until(heard_at - 100);
            let job = call.ear2.clone();
            call.heard(heard_at, two);
            // The same answer once more changes nothing.
            call.ear2 = job;
            call.heard(heard_at + 200, two);
            let case = format!("{one} / {two}, at {heard_at}, sure: {is_sure}, sound: {sound:?}");
            let is_price = |fact: &&Value| ["number", "amount"].contains(&fact["kind"].as_str().unwrap_or(""));
            let red = call.now().clone();
            assert!(red["facts"].as_array().expect("facts").iter().filter(is_price).all(|fact| ["checking", "ask"].contains(&fact["state"].as_str().unwrap_or(""))), "{case}: red at once: {red}");
            call.until(30_000);
            let line = call.now();
            let prices: Vec<&Value> = line["facts"].as_array().expect("facts").iter().filter(is_price).collect();
            let [price] = prices.as_slice() else { panic!("{case}: one price: {line}") };
            assert_eq!((price["state"].as_str(), price["question"]["text"].as_str()), (Some("ask"), Some(asked)), "{case}: {line}");
            assert!(line["shown"]["text"].as_str().is_some_and(|text| text.contains(asked)), "{case}: both stand in the line: {line}");
        }
    }
}

/// "We pay on 7 and 20 thousand", "plot 8 and 60 thousand": the first number may be a day or a plot, so nobody ever gets a clear sum of
/// the two. When the other ear has one whole number, no price of the line is clear without our user or one more ear.
#[test]
fn ones_in_front_of_the_thousands_are_never_added() {
    for (front, ones, tens, sum) in [("ندفع في", 7, 20, 27), ("قطعة", 8, 60, 68), ("الاجتماع", 4, 20, 24), ("سعر الوحدة", 8, 60, 68), ("التسليم بـ", 7, 20, 27)] {
        let [pieces, whole] = [format!("{front} {ones} و{tens} ألف درهم."), format!("{front} {sum} ألف درهم.")];
        for (one, two) in [(&pieces, &pieces), (&pieces, &whole), (&whole, &pieces)] {
            for heard_at in [2_900, 3_700] {
                let mut call = Call::new("ar", "en", &[]);
                call.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": one, "words": [], "lang": "ar"}));
                call.until(heard_at - 100);
                call.heard(heard_at, two);
                call.until(30_000);
                let line = call.now();
                let clear: Vec<u64> = line["facts"].as_array().expect("facts").iter().filter(|fact| fact["state"] == "clear" && fact["kind"] == "amount").filter_map(|fact| fact["value"].as_u64()).collect();
                let wanted: &[u64] = if one == two { &[tens * 1_000] } else { &[] };
                assert_eq!(clear, wanted, "{one} / {two}, at {heard_at}: {line}");
            }
        }
    }
}

/// "4000 and 5 hundred riyals" is one price or two, and no text says which. The line stays red with one question that has the words as
/// they were heard, also when the other ear comes late. With one whole number in the other ear it is that number.
#[test]
fn hundreds_behind_a_thousand_are_asked_as_they_were_heard() {
    for (lang, one, two, buttons) in [
        ("en", "The price is 4000 and 5 hundred riyals.", "The price is 4000 and 5 hundred riyals.", ["4000 and 5 hundred riyals", "4,500 riyals"]),
        ("en", "The price is 4000 riyals and 5 hundred.", "The price is 4000 riyals and 5 hundred.", ["4000 riyals and 5 hundred", "4,500 riyals"]),
        ("en", "The price is 4000 and 5 hundred reels.", "The price is 4000 and 5 hundred reels.", ["4000 and 5 hundred", "4500 reels"]),
        ("ar", "السعر 4000 و5 مئة ريال.", "السعر 4000 و5 مئة ريال.", ["4000 و5 مئة ريال", "4,500 ريال"]),
        ("en", "The rent is four thousand, and five hundred the deposit.", "The rent is four thousand, and five hundred the deposit.", ["four thousand, and five hundred", "4,500"]),
        ("en", "We need 4 thousand and 5 hundred days.", "We need 4 thousand and 5 hundred days.", ["4 thousand and 5 hundred days", "4,500 days"]),
        ("en", "The price is SAR 4000 and 5 hundred riyals.", "The price is SAR 4000 and 5 hundred riyals.", ["SAR 4000 and 5 hundred riyals", "SAR 4500 riyals"]),
        ("en", "The rent is four thousand riyals and five hundred riyals.", "The rent is 4,500 riyals.", ["four thousand riyals and five hundred riyals", "4,500 riyals"]),
        ("ur", "قیمت 4 ہزار اور 5 سو روپے ہے۔", "قیمت 4 ہزار اور 5 سو روپے ہے۔", ["4 ہزار اور 5 سو روپے", "4,500 روپے"]),
        ("ur-Latn", "qeemat 4 hazar aur 5 sau rupay hai", "qeemat 4 hazar aur 5 sau rupay hai", ["4 hazar aur 5 sau rupay", "4,500 rupay"]),
    ] {
        for how in [with_ear2, with_late_ear2] {
            let settled = of_two(lang, one, two, how);
            assert_eq!(settled.shown.text, one, "the words stay");
            assert_eq!(settled.facts.iter().map(state).collect::<Vec<_>>(), ["checking"], "{one} / {two}");
            let said: Vec<&str> = settled.facts[0].readings.iter().map(|r| r.text.as_str()).collect();
            assert_eq!(said, buttons, "{one} / {two}");
            let asked = question("amount", &settled.facts[0].readings, lang, lang).expect("a question").text;
            assert!(asked.to_lowercase().contains(&buttons[0].to_lowercase()), "the question has the words as they were heard: {asked}");
        }
        for heard_at in [2_900, 3_700] {
            let mut call = Call::new(lang, if lang == "en" { "ar" } else { "en" }, &[]);
            call.end(one, lang);
            call.until(heard_at - 100);
            call.heard(heard_at, two);
            call.until(30_000);
            let line = call.now();
            let states: Vec<&str> = line["facts"].as_array().expect("facts").iter().filter_map(|fact| fact["state"].as_str()).collect();
            assert_eq!(states, ["ask"], "{one} / {two}, at {heard_at}: {line}");
        }
    }
    // the screen writes "riyals" for "reels", and so do both buttons
    let reels = "The price is 4000 reels and 5 hundred reels.";
    for how in [with_ear2, with_late_ear2] {
        let settled = of_two("en", reels, reels, how);
        let said: Vec<&str> = settled.facts[0].readings.iter().map(|r| r.text.as_str()).collect();
        assert_eq!((state(&settled.facts[0]), said), ("checking", vec!["4000 riyals and 5 hundred", "4,500 riyals"]));
    }
    // The other ear has only the thousand: the hundreds are asked, and the thousand is not clear.
    for how in [with_ear2, with_late_ear2] {
        let settled = of_two("en", "The price is SAR 4000 and 5 hundred.", "The price is SAR 4,000.", how);
        let all: Vec<(&str, &str)> = settled.facts.iter().map(|fact| (state(fact), fact.readings[0].text.as_str())).collect();
        assert_eq!(all, [("held", "SAR 4,000"), ("checking", "500")]);
    }
    // A "monthly" between the two: nothing asks about both, and neither is clear.
    let monthly = "The rent is 4 thousand monthly and 5 hundred riyals.";
    for how in [with_ear2, with_late_ear2] {
        let settled = of_two("en", monthly, monthly, how);
        let all: Vec<(&str, &str)> = settled.facts.iter().map(|fact| (state(fact), fact.readings[0].text.as_str())).collect();
        assert_eq!(all, [("held", "4,000"), ("clear", "monthly"), ("held", "500 riyals")]);
    }
    let settled = of_two("en", "The price is 4000 and 5 hundred riyals.", "The price is 4,500 riyals.", with_ear2);
    assert_eq!(settled.facts.iter().map(|fact| (state(fact), fact.readings[0].text.clone())).collect::<Vec<_>>(), [("clear", "4,500 riyals".to_string())]);
}

/// What the live engine really sends for such a price: it is often not sure of a number, of the coin behind it, or of all of it. The
/// price waits as one then, and two ears are enough at the end. What somebody still says about an old piece changes nothing.
#[test]
fn a_number_in_two_pieces_waits_as_one_when_ear_1_was_not_sure() {
    let row = |words: &str| -> Vec<(String, f64)> { words.split(' ').map(|word| word.rsplit_once('|').expect("a word and its score")).map(|(word, conf)| (word.to_string(), conf.parse().expect("a score"))).collect() };
    for (from, one, two, wanted) in [
        ("ar", "البالانس|0.772 باقي|1.0 فيه|1.0 2000،|0.771 و800|0.997 درهم.|0.461", "البالانس باقي فيه 2800 درهم", "clear 2800 «2000، و800 درهم»"),
        ("ar", "السعر|0.99 5000|0.77 و600|0.77 درهم.|0.99", "السعر 5600 درهم.", "clear 5600 «5000 و600 درهم»"),
        ("ar", "السعر|0.99 5000|0.99 و600|0.99 درهم.|0.46", "السعر 5600 درهم.", "clear 5600 «5000 و600 درهم»"),
        ("ar", "السعر|0.6 5000|0.6 و600|0.6 درهم.|0.6", "السعر 5600 درهم.", "clear 5600 «5000 و600 درهم»"),
        ("en", "The|0.99 rent|0.99 is|0.99 3,000|0.77 and|0.99 500|0.77 riyals.|0.99", "The rent is 3,500 riyals.", "clear 3500 «3,000 and 500 riyals»"),
        ("en", "The|0.99 rent|0.99 is|0.99 3,000|0.99 and|0.99 500|0.99 riyals.|0.46", "The rent is 3,500 riyals.", "clear 3500 «3,000 and 500 riyals»"),
        ("en", "The|0.6 rent|0.6 is|0.6 3,000|0.6 and|0.6 500|0.6 riyals.|0.6", "The rent is 3,500 riyals.", "clear 3500 «3,000 and 500 riyals»"),
        ("ur", "کل|0.99 12000|0.77 اور|0.99 750|0.77 روپے۔|0.99", "کل 12750 روپے۔", "clear 12750 «12000 اور 750 روپے»"),
        ("ur", "کل|0.99 12000|0.99 اور|0.99 750|0.99 روپے۔|0.46", "کل 12750 روپے۔", "clear 12750 «12000 اور 750 روپے»"),
        ("ur", "کل|0.6 12000|0.6 اور|0.6 750|0.6 روپے۔|0.6", "کل 12750 روپے۔", "clear 12750 «12000 اور 750 روپے»"),
    ] {
        let words = row(one);
        let one = words.iter().map(|(word, _)| word.as_str()).collect::<Vec<_>>().join(" ");
        for old_piece_is_heard in [false, true] {
            let mut call = Call::new(from, if from == "en" { "ar" } else { "en" }, &[]);
            let given: Vec<Value> = words.iter().map(|(word, conf)| json!({"text": word, "conf": conf})).collect();
            call.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": one, "words": given, "lang": from}));
            call.until(4_000);
            let is_price = |fact: &&Value| ["number", "amount"].contains(&fact["kind"].as_str().unwrap_or(""));
            let piece = call.now()["facts"].as_array().expect("facts").iter().find(is_price).cloned();
            call.heard(4_500, two);
            if old_piece_is_heard {
                let mut now = piece.expect("the first piece");
                (now["state"], now["ears"], now["readings"][0]["ears"]) = (json!("clear"), json!(3), json!(3));
                call.put(5_000, "fact", json!({"line_id": "them-1", "made_from": one, "round": 1, "by": "listen_again", "fact": now}));
            }
            call.until(20_000);
            let line = call.now();
            let place = |of: &Value| at(&one, serde_json::from_value(of.clone()).expect("a place"));
            let prices = line["facts"].as_array().expect("facts").iter().filter(is_price);
            let said: Vec<String> = prices.map(|fact| format!("{} {} «{}»", fact["state"].as_str().unwrap_or(""), fact["value"], place(&fact["in_shown"]))).collect();
            assert_eq!((said.join(", ").as_str(), line["shown"]["text"].as_str()), (wanted, Some(one.as_str())), "{line}");
        }
    }
}

/// A line that was hard to hear is not settled by two ears alone, also when the late one makes one price of two pieces.
#[test]
fn a_number_in_two_pieces_of_a_bad_line_waits_for_its_quiet_check() {
    let one = "It is 200 and 50 dirhams today.";
    for sound in ["quiet", "clipped", "gaps"] {
        let mut call = Call::new("en", "ar", &[]);
        call.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": one, "lang": "en", "sound": sound}));
        call.until(3_600);
        call.heard(3_700, "It is 250 dirhams today.");
        let settled = call.now();
        assert!(settled["facts"].as_array().expect("facts").iter().all(|fact| fact["state"] != "clear"), "{settled}");
        call.until(30_000);
        let prices = call.now()["facts"].as_array().expect("facts").iter().filter(|fact| ["number", "amount"].contains(&fact["kind"].as_str().unwrap_or("")));
        let ends: Vec<(&Value, &Value)> = prices.map(|fact| (&fact["value"], &fact["state"])).collect();
        assert_eq!(ends, [(&json!(250), &json!("not_checked"))], "{sound}: one price, and nobody checked it, so nobody uses it");
    }
}

/// Every way in which the shared lists know a word to be written: "(a|b|)" is one of these letters, or none.
fn spellings(pattern: &str) -> Vec<String> {
    let Some((before, rest)) = pattern.split_once('(') else { return vec![pattern.to_string()] };
    let (letters, after) = rest.split_once(')').expect("a closed bracket");
    let ends = spellings(after);
    letters.split('|').flat_map(|letter| ends.iter().map(move |end| format!("{before}{letter}{end}"))).collect()
}

/// Outside of a fact everything stays as it was heard, but for these three words of numbers (contract 4.2, `shown.names`).
#[test]
fn what_changes_outside_of_a_fact() {
    let data: Value = serde_json::from_str(include_str!("../../madad-core/data/number_words.json")).expect("the shared lists");
    let names = names();
    let mut alone = BTreeSet::new();
    for (lang, lines) in [("ur", ["وہ X کہتا ہے", "وہ 5 X کہتا ہے"]), ("ar", ["قال X وراح", "قال 5 X وراح"])] {
        for (usual, patterns) in data["as_heard"][lang].as_object().expect("words") {
            let patterns = patterns.as_array().into_iter().flatten().filter_map(Value::as_str);
            for heard_as in patterns.flat_map(|pattern| spellings(pattern).into_iter().take(3)) {
                for line in lines.map(|line| line.replace('X', &heard_as)) {
                    let (shown, facts) = finished(&heard(&line, lang), &names);
                    let is_in_a_fact = || facts.iter().any(|fact| at(&shown.text, fact.in_shown).contains(usual.as_str()));
                    if shown.text != line && !is_in_a_fact() {
                        alone.insert(usual.clone());
                    }
                }
            }
        }
    }
    assert_eq!(alone, ["پرسنٹ", "منتھس", "ایئرز"].map(String::from).into());
}
