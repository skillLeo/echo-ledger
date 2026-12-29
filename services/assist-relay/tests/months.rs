//! A month that only one ear heard, the whole way: the app's record, the relay and its loop. "The 14th" and "the 14th of August" can be one day,
//! and still nobody else has heard the month: it is asked with both, or a second engine writes the same month. And a word that only sounds like a
//! month never makes a date: "8 agents" are eight, however the engines write them. All lines are invented.

#![allow(clippy::unwrap_used, clippy::expect_used, clippy::panic, reason = "a test may end here")]

mod stage;

use madad_engines::EngineError;
use serde_json::Value;
use stage::{AGAIN, App, Does, Says, fails, relay, says};

/// The line at its end: every fact with its state, its value and what was heard for it.
struct End {
    text: String,
    facts: Vec<(String, String, Value, Vec<Value>)>,
    questions: Vec<String>,
}

impl End {
    fn told(&self) -> String {
        let one = |(kind, state, value, heard): &(String, String, Value, Vec<Value>)| {
            let heard: Vec<String> = heard.iter().map(Value::to_string).collect();
            format!("{kind} {state} {value} [{}]", heard.join(" / "))
        };
        format!("{} => {}", self.text, self.facts.iter().map(one).collect::<Vec<_>>().join("; "))
    }

    /// The days that are clear with this month, or with any.
    fn clear_months(&self) -> Vec<&Value> {
        self.facts.iter().filter(|(_, state, value, _)| state == "clear" && value["month"] != Value::Null).map(|(_, _, value, _)| value).collect()
    }
}

/// `third`: what everybody writes who listens again. `None`: nobody answers any more.
async fn play(lang: &str, one: &str, two: &'static str, third: Option<&'static str>, ear2_ms: u64) -> End {
    play_with(lang, one, [two, third.unwrap_or("")], third, ear2_ms).await
}

/// `ear2`: what the second ear writes, and what it writes when it listens again.
async fn play_with(lang: &str, one: &str, ear2: [&'static str; 2], third: Option<&'static str>, ear2_ms: u64) -> End {
    play_judged(lang, one, ear2, third, ear2_ms, None).await
}

/// Who listens again beside the second ear.
const OTHERS: [&str; 3] = ["gpt-transcribe", "scribe-v3", "sada"];

/// As the second answer of the second ear: it does not come.
const FAILS: &str = "-";

/// The same, because it rests or is switched off. That is no try: the next engine is asked in its place.
const OFF: &str = "off";

/// `judge`: a word of the reading that the judge chooses. `None`: there is no judge.
async fn play_judged(lang: &str, one: &str, ear2: [&'static str; 2], third: Option<&'static str>, ear2_ms: u64, judge: Option<&'static str>) -> End {
    play_all(lang, one, ear2, third, &OTHERS, ear2_ms, judge).await
}

/// `who`: only these of [`OTHERS`] write `third`, nothing comes from the rest. An engine that is not among them writes it too when it is named.
async fn play_all(lang: &str, one: &str, ear2: [&'static str; 2], third: Option<&'static str>, who: &[&'static str], ear2_ms: u64, judge: Option<&'static str>) -> End {
    let relay = relay();
    if let Some(judge) = judge {
        relay.stage.judge_says(500, Says::Reading(judge));
    }
    let again = |ms: u64| -> Does { third.map_or_else(|| fails(ms, EngineError::Network), |third| says(ms, third)) };
    let once_more = match ear2[1] {
        "" => again(700),
        FAILS => fails(700, EngineError::Network),
        OFF => fails(0, EngineError::Off),
        text => says(700, text),
    };
    relay.stage.does_first("mai-2.5", &[says(ear2_ms, ear2[0]), once_more]);
    for engine in OTHERS {
        relay.stage.does(engine, if who.contains(&engine) { again(900) } else { fails(900, EngineError::Network) });
    }
    for engine in who.iter().copied().filter(|engine| !OTHERS.contains(engine)) {
        relay.stage.does(engine, again(900));
    }
    let mut app = App::new(&relay, AGAIN).await;
    app.line(one, lang, "").await;
    app.pass(14_000).await;
    let line = app.now_shown();
    let fact = |fact: &Value| {
        let word = |of: &str| fact[of].as_str().unwrap().to_owned();
        let heard = fact["readings"].as_array().unwrap().iter().map(|reading| reading["value"].clone()).collect();
        (word("kind"), word("state"), fact["value"].clone(), heard)
    };
    let facts = line["facts"].as_array().unwrap();
    let questions = facts.iter().filter_map(|fact| Some(fact["question"]["text"].as_str()?.to_owned())).collect();
    End { text: line["shown"]["text"].as_str().unwrap().to_owned(), facts: facts.iter().map(fact).collect(), questions }
}

/// In time, and after the line has settled without it.
const EAR2_MS: [u64; 2] = [600, 2_200];

/// Language, the day alone, with its month, with a word that no list has, with another month, and the day and the month.
const ONE_MONTH: [(&str, [&str; 4], u64, u64); 7] = [
    ("en", ["The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", "The tenant leaves on the 14th of Ogust.", "The tenant leaves on the 14th of April."], 14, 8),
    ("en", ["You owe me by the 5th.", "You owe me by the 5th of May.", "You owe me by the 5th of me.", "You owe me by the 5th of March."], 5, 5),
    ("en", ["On the 9th accounts close.", "On the 9th of August accounts close.", "On the 9th of accounts close.", "On the 9th of April accounts close."], 9, 8),
    ("ar", ["السعر يوم 9 ثابت.", "السعر يوم 9 سبتمبر ثابت.", "السعر يوم 9 سبتمبل ثابت.", "السعر يوم 9 ديسمبر ثابت."], 9, 9),
    ("ar", ["الـ launch يوم 3.", "الـ launch يوم 3 نوفمبر.", "الـ launch يوم 3 نوفمبل.", "الـ launch يوم 3 يناير."], 3, 11),
    ("ur", ["شادی 25 تاریخ کو ہے۔", "شادی 25 دسمبر کو ہے۔", "شادی 25 تاریخ ڈیسمبل کو ہے۔", "شادی 25 ستمبر کو ہے۔"], 25, 12),
    ("ur", ["میری rent 5 تاریخ کو ہے۔", "میری rent 5 مئی کو ہے۔", "میری rent 5 تاریخ مے کو ہے۔", "میری rent 5 جون کو ہے۔"], 5, 5),
];

#[tokio::test(start_paused = true)]
async fn a_month_of_one_ear_is_asked_until_a_second_engine_writes_it() {
    let mut wrong = Vec::new();
    for (lang, [alone, month, strange, other], day, wanted) in ONE_MONTH {
        for (one, two) in [(alone, month), (month, alone)] {
            for ear2_ms in EAR2_MS {
                let end = play(lang, one, two, Some(month), ear2_ms).await;
                if end.clear_months().iter().filter(|date| date["day"] == day && date["month"] == wanted).count() != 1 {
                    wrong.push(format!("@{ear2_ms} {one} | {two} | {month}: {}", end.told()));
                }
                for third in [Some(alone), Some(strange), Some(other), None] {
                    // Two engines that write the same other month are two. Here only one does.
                    let once_more = if third == Some(other) { two } else { third.unwrap_or("") };
                    let end = play_with(lang, one, [two, once_more], third, ear2_ms).await;
                    let has = |heard: &[Value], month: Option<u64>| heard.iter().any(|date| date["day"] == day && date["month"].as_u64() == month);
                    let is_asked = end.facts.iter().any(|(_, state, _, heard)| state != "clear" && state != "held" && has(heard, Some(wanted)) && has(heard, None));
                    if !is_asked {
                        wrong.push(format!("@{ear2_ms} {one} | {two} | {}: {}", third.unwrap_or("-"), end.told()));
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// No line here has a month. Each engine writes the plain word beside the number in its own way, and some of these words have the sounds of one.
const NO_MONTH: [(&str, [&str; 3]); 30] = [
    ("en", ["We have 9 accounts.", "We have 9 account.", "We have 9 accounts."]),
    ("en", ["We need 8 agents.", "We need 8 agent.", "We need 8 agents."]),
    ("en", ["We need 8 agents there.", "We need 8 agencies there.", "We need 8 agents there."]),
    ("en", ["We send 5 agents tomorrow.", "We send 5 Asians tomorrow.", "We send 5 agents tomorrow."]),
    ("en", ["We got 12 requests today.", "We got 12 request today.", "We got 12 requests today."]),
    ("en", ["There are 4 opposites.", "There are 4 offices.", "There are 4 opposites."]),
    ("en", ["Open 3 accounts for me.", "Open 3 account for me.", "Open 3 accounts for me."]),
    ("en", ["It is unit 9 east.", "It is unit 9 is.", "It is unit 9 east."]),
    ("en", ["Come to gate 9 east side.", "Come to gate 9 each side.", "Come to gate 9 east side."]),
    ("en", ["We have 2 juniors and 3 junior staff.", "We have 2 juniors and 3 general staff.", "We have 2 juniors and 3 junior staff."]),
    ("en", ["Take the 9th spot.", "Take the 9th sport.", "Take the 9th spot."]),
    ("en", ["We need 7 spot checks.", "We need 7 sport checks.", "We need 7 spot checks."]),
    ("en", ["There are 9 assets.", "There are 9 asset.", "There are 9 asset."]),
    ("en", ["I want 9 exact copies.", "I want 9 extra copies.", "I want 9 exact copies."]),
    ("en", ["On the 9th accounts close.", "On the 9th the count closes.", "On the 9th accounts close."]),
    ("en", ["On the 9th agents come.", "On the 9th engines come.", "On the 9th agents come."]),
    ("ar", ["يوم 9 أستطيع الحضور.", "يوم 9 نستطيع الحضور.", "يوم 9 أستطيع الحضور."]),
    ("ar", ["يوم 9 أستطيع الحضور.", "يوم 9 أقدر الحضور.", "يوم 9 أستطيع الحضور."]),
    ("ar", ["يوم 9 استطعت الحضور.", "يوم 9 استطاعت الحضور.", "يوم 9 استطعت الحضور."]),
    ("ar", ["عندنا 9 أقساط.", "عندنا 9 قسط.", "عندنا 9 أقساط."]),
    ("ar", ["ندفع على 9 أقساط.", "ندفع على 9 أقسام.", "ندفع على 9 أقساط."]),
    ("ar", ["ندفع يوم 9 أقساط.", "ندفع يوم 9 أقسام.", "ندفع يوم 9 أقساط."]),
    ("ar", ["السعر 9 ثابت.", "السعر 9 ثابتة.", "السعر 9 ثابت."]),
    ("ar", ["السعر 9 ثابت.", "السعر 9 تابع.", "السعر 9 ثابت."]),
    ("ar", ["عندنا 5 أوقات.", "عندنا 5 وقت.", "عندنا 5 أوقات."]),
    ("ar", ["الموعد يوم 9 ثابت.", "الموعد يوم 9 تابت.", "الموعد يوم 9 ثابت."]),
    ("ar", ["رقم 5 اكتبها.", "رقم 5 كتبها.", "رقم 5 اكتبها."]),
    ("ur", ["ہمارے 9 اکاؤنٹس ہیں۔", "ہمارے 9 اکاؤنٹ ہیں۔", "ہمارے 9 اکاؤنٹس ہیں۔"]),
    ("ur", ["9 تاریخ ثابت ہے۔", "9 تاریخ ثبوت ہے۔", "9 تاریخ ثابت ہے۔"]),
    ("ur", ["9 اپروول باقی ہیں۔", "9 اپرول باقی ہیں۔", "9 اپروول باقی ہیں۔"]),
];

#[tokio::test(start_paused = true)]
async fn no_plain_word_beside_a_number_becomes_a_month() {
    let mut wrong = Vec::new();
    for (lang, [one, two, third]) in NO_MONTH {
        for ear2_ms in EAR2_MS {
            let end = play(lang, one, two, Some(third), ear2_ms).await;
            let has_month = end.facts.iter().any(|(kind, _, value, heard)| kind == "month" || value["month"] != Value::Null || heard.iter().any(|value| value["month"] != Value::Null));
            // A day is asked for no other reason here either.
            let is_asked = end.facts.iter().any(|(kind, state, ..)| kind == "date" && state == "ask");
            if has_month || is_asked {
                wrong.push(format!("@{ear2_ms} {one} | {two} | {third}: {}", end.told()));
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// "Until 9" is a number for the reader, and one ear has heard "until 9 August". Who writes the 9 alone has not heard that there was no month, so
/// nobody outvotes the ear that heard one. "At 9" can be nine o'clock too, and that does not make the two readings one.
#[tokio::test(start_paused = true)]
async fn a_number_does_not_outvote_the_month_beside_it() {
    let mut wrong = Vec::new();
    for (lang, alone, month) in [
        ("en", "The offer stands until 9.", "The offer stands until 9 August."),
        ("en", "Pay it before 9.", "Pay it before 9 August."),
        ("en", "He comes at 9.", "He comes at 9 August."),
        ("ar", "العرض لين 9 ثابت.", "العرض لين 9 أغسطس ثابت."),
        ("ar", "قبل 9 لازم ندفع.", "قبل 9 أغسطس لازم ندفع."),
        ("ur", "9 تک دے دیں۔", "9 اگست تک دے دیں۔"),
    ] {
        for (one, two) in [(alone, month), (month, alone)] {
            for ear2_ms in EAR2_MS {
                for third in [Some(alone), None] {
                    let end = play(lang, one, two, third, ear2_ms).await;
                    let is_asked = end.facts.iter().any(|(_, state, _, heard)| state == "ask" && heard.iter().any(|value| value["month"] == 8) && heard.iter().any(|value| *value == 9));
                    if !is_asked {
                        wrong.push(format!("@{ear2_ms} {one} | {two} | {}: {}", third.unwrap_or("-"), end.told()));
                    }
                }
                // A second engine has the month too: it is clear with it, or still asked.
                let end = play(lang, one, two, Some(month), ear2_ms).await;
                let is_there = end.facts.iter().any(|(_, state, value, heard)| (state == "clear" && value["month"] == 8) || (state == "ask" && heard.iter().any(|value| value["month"] == 8)));
                if !is_there {
                    wrong.push(format!("@{ear2_ms} {one} | {two} | {month}: {}", end.told()));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// The judge only chooses between what the ears wrote. When one ear has a bare number, or the day alone, its choice is no second engine with the month.
#[tokio::test(start_paused = true)]
async fn a_judge_is_no_second_engine_for_a_month() {
    let mut wrong = Vec::new();
    for (lang, name, alone, month) in [
        ("en", "August", "The offer stands until 1.", "The offer stands until 1 August."),
        ("en", "August", "The offer stands until 22.", "The offer stands until 22 August."),
        ("en", "August", "The offer stands until the 1st.", "The offer stands until the 1st of August."),
        ("ar", "أغسطس", "العرض لين 3 ثابت.", "العرض لين 3 أغسطس ثابت."),
        ("ur", "اگست", "28 تک دے دیں۔", "28 اگست تک دے دیں۔"),
    ] {
        for (one, two) in [(alone, month), (month, alone)] {
            for ear2_ms in EAR2_MS {
                for third in [Some(alone), None] {
                    let end = play_judged(lang, one, [two, third.unwrap_or("")], third, ear2_ms, Some(name)).await;
                    let is_asked = end.facts.iter().any(|(_, state, _, heard)| state == "ask" && heard.iter().any(|value| value["month"] == 8) && heard.len() == 2);
                    if !is_asked || !end.clear_months().is_empty() {
                        wrong.push(format!("@{ear2_ms} {one} | {two} | {}: {}", third.unwrap_or("-"), end.told()));
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// One ear has the month, and one single engine that listens later writes another one. It can stand in for a second ear that is late. The judge takes
/// the month of the ear: still one engine for each month.
#[tokio::test(start_paused = true)]
async fn a_judge_does_not_choose_between_the_month_of_one_ear_and_that_of_a_stand_in() {
    let mut wrong = Vec::new();
    for (lang, name, alone, month, other) in [
        ("en", "August", "The offer stands until 1.", "The offer stands until 1 August.", "The offer stands until 1 April."),
        ("en", "August", "The offer stands until the 1st.", "The offer stands until the 1st of August.", "The offer stands until the 1st of April."),
        ("ar", "أغسطس", "العرض لين 3 ثابت.", "العرض لين 3 أغسطس ثابت.", "العرض لين 3 أبريل ثابت."),
        ("ur", "اگست", "28 تک دے دیں۔", "28 اگست تک دے دیں۔", "28 اپریل تک دے دیں۔"),
    ] {
        for (one, two) in [(alone, month), (month, alone)] {
            for ear2_ms in EAR2_MS {
                for (once_more, who) in [two, FAILS].into_iter().flat_map(|once_more| OTHERS.map(|who| (once_more, who))) {
                    let end = play_all(lang, one, [two, once_more], Some(other), &[who], ear2_ms, Some(name)).await;
                    if !end.clear_months().is_empty() || !end.facts.iter().any(|(_, state, _, heard)| state == "ask" && heard.iter().any(|value| value["month"] == 8)) {
                        wrong.push(format!("@{ear2_ms} {one} | {two}, then {once_more} | {who} {other}: {}", end.told()));
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// The same with another day: one ear has a whole date, the other one a day without a month, and one single engine writes that day with the month.
/// Each whole date has one engine, and the judge is none. Once somebody has written both of them, the question names both.
#[tokio::test(start_paused = true)]
async fn a_date_that_one_engine_wrote_is_asked_with_each_whole_date() {
    let (mut wrong, mut with_both) = (Vec::new(), 0);
    // The question names both days in words, the one that was heard first in front.
    let (en, ar, ur) = (["Twenty-one or twenty-two?", "Twenty-two or twenty-one?"], ["واحد وعشرون أو اثنان وعشرون؟", "اثنان وعشرون أو واحد وعشرون؟"], ["اکیس یا بائیس؟", "بائیس یا اکیس؟"]);
    for (lang, judge, [own, bare, other], days, both) in [
        ("en", "21", ["The offer stands until 21 August.", "The offer stands until 22.", "The offer stands until 22 August."], [21, 22], en),
        ("en", "14th", ["We leave on the 14th of August.", "We leave on the 15th.", "We leave on the 15th of August."], [14, 15], ["Fourteen or fifteen?", "Fifteen or fourteen?"]),
        ("ar", "21", ["العرض لين 21 أغسطس ثابت.", "العرض لين 22 ثابت.", "العرض لين 22 أغسطس ثابت."], [21, 22], ar),
        ("ur", "21", ["21 اگست تک دے دیں۔", "22 تک دے دیں۔", "22 اگست تک دے دیں۔"], [21, 22], ur),
    ] {
        for (one, two) in [(own, bare), (bare, own)] {
            for ear2_ms in EAR2_MS {
                for (once_more, who) in [two, FAILS].into_iter().flat_map(|once_more| OTHERS.map(|who| (once_more, who))) {
                    let end = play_all(lang, one, [two, once_more], Some(other), &[who], ear2_ms, Some(judge)).await;
                    let is_asked = |day: u64| {
                        let is_it = |value: &Value| value["month"] == 8 && value["day"] == day;
                        end.facts.iter().any(|(_, state, _, heard)| state == "ask" && heard.iter().any(is_it))
                    };
                    let [first, second] = days;
                    let names_both = end.questions.iter().any(|text| both.contains(&text.as_str()));
                    with_both += usize::from(is_asked(second));
                    if !end.clear_months().is_empty() || !is_asked(first) || (is_asked(second) && !names_both) {
                        wrong.push(format!("@{ear2_ms} {one} | {two}, then {once_more} | {who} {other}: {} {:?}", end.told(), end.questions));
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
    assert!(with_both > 0, "nobody was asked for the second date");
}

/// Ear 1 has another date, the second ear has the day alone and rests, and the two that are asked for it write that day with its month. The line gets
/// the whole date. The day alone is never clear there: a card would work out a month that nobody said. And with one of the two, no date is clear.
#[tokio::test(start_paused = true)]
async fn a_month_that_two_engines_wrote_is_not_lost_behind_the_day_alone() {
    let mut wrong = Vec::new();
    // The first day of each language is one that sounds like another number, so one vote more is not enough.
    for (lang, who, others, bare, whole) in [
        ("en", ["gpt-transcribe", "scribe-v3"], ["We leave on the 15th of August.", "We leave on the 22nd of September."], "We leave on the 14th.", "We leave on the 14th of August."),
        ("ar", ["gpt-transcribe", "sada"], ["نطلع يوم 15 أغسطس.", "نطلع يوم 22 سبتمبر."], "نطلع يوم 14.", "نطلع يوم 14 أغسطس."),
        ("ur", ["gpt-transcribe", "scribe-v3"], ["ہم 17 اگست کو نکلیں گے۔", "ہم 22 ستمبر کو نکلیں گے۔"], "ہم 14 تاریخ کو نکلیں گے۔", "ہم 14 اگست کو نکلیں گے۔"),
    ] {
        for one in others {
            for ear2_ms in EAR2_MS {
                for who in [&who[..], &who[..1]] {
                    let end = play_all(lang, one, [bare, OFF], Some(whole), who, ear2_ms, None).await;
                    let clear: Vec<&Value> = end.facts.iter().filter(|(kind, state, ..)| kind == "date" && (state == "clear" || state == "held")).map(|(_, _, value, _)| value).collect();
                    let is_whole = |date: &&Value| date["day"] == 14 && date["month"] == 8;
                    let is_right = match (who.len(), ear2_ms == EAR2_MS[0]) {
                        (1, _) => clear.is_empty(),
                        (_, true) => clear.len() == 1 && clear.iter().all(is_whole) && end.text == whole,
                        // The second ear was late, and one of the two has stood in for it.
                        (_, false) => clear.iter().all(is_whole),
                    };
                    if !is_right {
                        wrong.push(format!("@{ear2_ms} {one} | {bare} | {who:?} {whole}: {}", end.told()));
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// Two days in one line, and the month stands beside another one of them in each text.
#[tokio::test(start_paused = true)]
async fn a_month_that_moved_from_one_day_to_the_other_leaves_no_day_clear() {
    let mut wrong = Vec::new();
    for (lang, a, b) in [
        ("en", "Pay on the 9th of August, 12th.", "Pay on the 9th, 12th of August."),
        ("en", "Pay on the 9th of August or the 12th.", "Pay on the 9th or the 12th of August."),
        ("ar", "نبدأ يوم 9 أغسطس ونخلص يوم 12.", "نبدأ يوم 9 ونخلص يوم 12 أغسطس."),
        ("ur", "9 اگست کو شروع، 12 تاریخ کو ختم۔", "9 تاریخ کو شروع، 12 اگست کو ختم۔"),
    ] {
        for (one, two) in [(a, b), (b, a)] {
            for ear2_ms in EAR2_MS {
                let end = play(lang, one, two, None, ear2_ms).await;
                let days: Vec<&String> = end.facts.iter().filter(|(kind, ..)| kind == "date").map(|(_, state, ..)| state).collect();
                if days.len() != 2 || days.iter().any(|state| *state == "clear" || *state == "held") {
                    wrong.push(format!("@{ear2_ms} {one} | {two}: {}", end.told()));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// Who leaves the year out says nothing about it, and a judge that chooses one of the two years has not heard a third time.
#[tokio::test(start_paused = true)]
async fn an_answer_without_a_year_does_not_choose_between_two_years() {
    let mut wrong = Vec::new();
    for (lang, [first, second, none]) in [
        ("en", ["Pay on the 14th of August 2026.", "Pay on the 14th of August 2027.", "Pay on the 14th of August."]),
        ("ar", ["ندفع يوم 14 أغسطس 2026.", "ندفع يوم 14 أغسطس 2027.", "ندفع يوم 14 أغسطس."]),
        ("ur", ["14 اگست 2026 کو دیں۔", "14 اگست 2027 کو دیں۔", "14 اگست کو دیں۔"]),
        ("en", ["Pay on the 21st of August 2026.", "Pay on the 21st of August 2027.", "Pay on the 21st of August."]),
        ("ar", ["ندفع يوم 21 أغسطس 2026.", "ندفع يوم 21 أغسطس 2027.", "ندفع يوم 21 أغسطس."]),
        ("ur", ["21 اگست 2026 کو دیں۔", "21 اگست 2027 کو دیں۔", "21 اگست کو دیں۔"]),
    ] {
        for (one, two) in [(first, second), (second, first)] {
            for ear2_ms in EAR2_MS {
                for (once_more, judge) in [("", None), ("", Some("2026")), (two, Some("2026")), (FAILS, Some("2026"))] {
                    let end = play_judged(lang, one, [two, once_more], Some(none), ear2_ms, judge).await;
                    if !end.clear_months().is_empty() {
                        wrong.push(format!("@{ear2_ms} {one} | {two}, then {once_more} | {none}, judge {judge:?}: {}", end.told()));
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// The other side: a second engine with the same year makes the date clear with it, and where nobody wrote a year, no question comes from that.
#[tokio::test(start_paused = true)]
async fn two_years_are_no_question_when_two_engines_wrote_one_and_no_year_is_none() {
    let mut wrong = Vec::new();
    for (lang, [first, second, none, next_day]) in [
        ("en", ["Pay on the 21st of August 2026.", "Pay on the 21st of August 2027.", "Pay on the 21st of August.", "Pay on the 22nd of August."]),
        ("ar", ["ندفع يوم 21 أغسطس 2026.", "ندفع يوم 21 أغسطس 2027.", "ندفع يوم 21 أغسطس.", "ندفع يوم 22 أغسطس."]),
        ("ur", ["21 اگست 2026 کو دیں۔", "21 اگست 2027 کو دیں۔", "21 اگست کو دیں۔", "22 اگست کو دیں۔"]),
    ] {
        for (one, two, third, year) in [(first, second, first, Some(2026)), (second, first, first, Some(2026)), (none, next_day, none, None), (next_day, none, none, None)] {
            for ear2_ms in EAR2_MS {
                let end = play_judged(lang, one, [two, two], Some(third), ear2_ms, None).await;
                if end.clear_months().iter().filter(|date| date["day"] == 21 && date["month"] == 8 && date["year"].as_u64() == year).count() != 1 {
                    wrong.push(format!("@{ear2_ms} {one} | {two} | {third}: {}", end.told()));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// The ear without the year has the month before its day, which the reader takes for two facts. The line is heard again all the same: who writes the year
/// too makes it clear, and who writes no year leaves the question.
#[tokio::test(start_paused = true)]
async fn a_year_beside_a_month_before_its_day_is_heard_again() {
    let mut wrong = Vec::new();
    for (lang, year, turned, questions) in [
        ("ar", "العرض لين 21 أغسطس 2026 ثابت.", "العرض لين أغسطس 21 ثابت.", ["21 أغسطس 2026 أو 21؟", "21 أو 21 أغسطس 2026؟"]),
        ("ar", "نبدأ 22 مايو 2026 ونبي تجديد.", "نبدأ ماي 22 ونبي تجديد.", ["22 مايو 2026 أو 22؟", "22 أو 22 مايو 2026؟"]),
        ("ur", "15 جنوری 2026 تک دے دیں۔", "جنوری کی 15 تک دے دیں۔", ["15 جنوری 2026 یا 15؟", "15 یا 15 جنوری 2026؟"]),
    ] {
        for ear2_ms in EAR2_MS {
            for (one, two, wanted) in [(year, turned, questions[0]), (turned, year, questions[1])] {
                let end = play_all(lang, one, [two, two], Some(year), &OTHERS, ear2_ms, None).await;
                if end.clear_months().iter().filter(|date| date["year"] == 2026).count() != 1 || !end.questions.is_empty() {
                    wrong.push(format!("@{ear2_ms} {one} | {two} | {year}: {} {:?}", end.told(), end.questions));
                }
                let end = play_all(lang, one, [two, two], Some(turned), &OTHERS, ear2_ms, None).await;
                if !end.clear_months().is_empty() || end.questions != [wanted] {
                    wrong.push(format!("@{ear2_ms} {one} | {two} | {turned}: {} {:?}", end.told(), end.questions));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// One engine alone wrote a year, and all others have the same date without it: never clear, and the question says the date with that year. When
/// one more engine writes the year, it is clear.
#[tokio::test(start_paused = true)]
async fn a_year_that_one_engine_wrote_is_asked_until_a_second_one_writes_it() {
    let mut wrong = Vec::new();
    for (lang, year, none, wanted) in [
        ("en", "Pay on 21 August 2026.", "Pay on 21 August.", "Did you say 21 August 2026?"),
        ("ar", "العرض لين 21 أغسطس 2026 ثابت.", "العرض لين 21 أغسطس ثابت.", "هل قلت 21 أغسطس 2026؟"),
        ("ur", "21 اگست 2026 تک دے دیں۔", "21 اگست تک دے دیں۔", "کیا آپ نے 21 اگست 2026 کہا؟"),
    ] {
        for ear2_ms in EAR2_MS {
            for (one, two) in [(year, none), (none, year)] {
                for once_more in [two, FAILS] {
                    let end = play_all(lang, one, [two, once_more], Some(none), &OTHERS, ear2_ms, None).await;
                    if !end.clear_months().is_empty() || end.questions != [wanted] {
                        wrong.push(format!("@{ear2_ms} {one} | {two}, then {once_more} | {none}: {} {:?}", end.told(), end.questions));
                    }
                }
            }
            let end = play_all(lang, year, [none, none], Some(year), &OTHERS, ear2_ms, None).await;
            if end.clear_months().iter().filter(|date| date["day"] == 21 && date["month"] == 8 && date["year"] == 2026).count() != 1 {
                wrong.push(format!("@{ear2_ms} {year} | {none} | {year}: {} {:?}", end.told(), end.questions));
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}
