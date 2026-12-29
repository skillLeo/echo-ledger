//! Questions that a person laughs at: two spellings of one word, a piece of a number, a date beside its own month. The lines are of invented
//! calls (27 and 28 December 2026), with what the two real engines wrote of them. Whatever is not asked any more is still never sure by one
//! ear alone, and the questions that a person needs are still there.

mod one_line;

use one_line::Call;
use serde_json::Value;

struct Row {
    lang: &'static str,
    one: &'static str,
    two: &'static str,
    /// What the line asks, in its order.
    asks: &'static [&'static str],
    /// Words of facts that must not be clear at the end, because only one ear heard all of them.
    open: &'static [&'static str],
}

const fn row(lang: &'static str, one: &'static str, two: &'static str, asks: &'static [&'static str], open: &'static [&'static str]) -> Row {
    Row { lang, one, two, asks, open }
}

const NAMES: [&[&str]; 4] = [&["Green Bottle", "جرين بوتل"], &["Hassan", "حسن"], &["Bilal", "بلال"], &["Martin", "مارتن"]];

fn at(text: &str, place: &Value) -> String {
    let units: Vec<u16> = text.encode_utf16().collect();
    let edge = |k: usize| usize::try_from(place[k].as_u64().expect("a place")).expect("a small one");
    String::from_utf16(&units[edge(0)..edge(1)]).expect("whole letters")
}

/// What the line asks at the end, and every fact as "state «words»". Nobody hears the line once more, so every doubt that is left is asked.
fn played(row: &Row) -> (Vec<String>, Vec<String>) {
    let names: Vec<Vec<&str>> = NAMES.iter().map(|forms| forms.to_vec()).collect();
    let mut call = Call::new(row.lang, if row.lang == "en" { "ar" } else { "en" }, &names);
    call.end_sure(row.one, row.lang);
    call.heard(2_900, row.two);
    call.until(30_000);
    let line = call.now();
    let text = line["shown"]["text"].as_str().expect("the words");
    let facts = line["facts"].as_array().expect("facts");
    let words = |fact: &Value| at(text, &fact["in_shown"]);
    let asks = facts.iter().filter(|fact| fact["state"] == "ask").map(words).collect();
    (asks, facts.iter().map(|fact| format!("{} «{}»", fact["state"].as_str().unwrap_or(""), words(fact))).collect())
}

fn all_end_so(rows: &[Row]) {
    let mut others = Vec::new();
    for row in rows {
        let (asks, facts) = played(row);
        let is_sure = |words: &&str| facts.iter().any(|fact| fact.starts_with("clear ") && fact.contains(*words));
        if asks != row.asks || row.open.iter().any(is_sure) {
            others.push(format!("{} / {}\n      asks {asks:?}, not {:?}; facts {facts:?}", row.one, row.two, row.asks));
        }
    }
    assert!(others.is_empty(), "{} of {} end in another way:\n{}", others.len(), rows.len(), others.join("\n"));
}

/// "8 و40,000" is what an engine writes for 48,000: a person reads 48,000 there, and the button would have stored 40,000.
#[test]
fn a_question_offers_each_number_as_one_plain_number() {
    all_end_so(&[
        row("ar", "تمام، بدون الدفع يصير السعر 8 و40,000 ريال.", "تمام، بدون الدفع يصير السعر 48 ألف ريال.", &["40,000 أو 48,000 ريال؟"], &[]),
        row("ar", "ما عليه خصم، السعر 7 و80,000 ريال.", "ما عليه خصم السعر سبعة وثمانين ألف ريال.", &["80,000 أو 87,000 ريال؟"], &[]),
        // The other way round, one question and not one more with the "3".
        row("ar", "التوصيل غير داخل في 63,000 درهم.", "التوصيل غير داخل في 3 و 200 ألف درهم.", &["63,000 أو 200,000 درهم؟"], &[]),
        row(
            "ar",
            "هيش السالفة، الإيصال مكتوب فيه 500 دولار، وإنتو كاتبين 66,000 ريال في الدفتر.",
            "هيش السالفة؟ الإيصال مكتوب فيه 500 دولار، وإنتوا كاتبين 6 و 200 ألف ريال في الدفتر.",
            &["66,000 أو 200,000 ريال؟"],
            &[],
        ),
        row(
            "ar",
            "هايش السالفة. الإيصال مكتوب فيه 62,000 دينار، وإنتو كاتبين 24,000 درهم في الدفتر.",
            "هيش السالفة، الإيصال مكتوب فيه 2 و 200 ألف دينار، وإنتوا كاتبين 2 و 40 ألف درهم في الدفتر.",
            &["62,000 أو 200,000 دينار؟", "24,000 أو 40,000 درهم؟"],
            &[],
        ),
    ]);
}

#[test]
fn two_spellings_of_one_word_are_no_question() {
    all_end_so(&[
        row("ur", "جی بالکل، 15,300۔", "جی بلکل پندرہ ہزار تین سو", &[], &[]),
        row("ur", "بینک ڈیڑھ بجے نماز کے لیے بند ہوتا ہے۔", "بینک ڈیرھ بجے نماز کے لیے بند ہوتا ہے", &[], &[]),
        row("ur", "سافٹ ویئر 4 صارفین کے لیے 99 ڈالر ماہانہ ہے۔", "سافٹ ویر چار صارفین کے لیے نینانوے ڈالر مہانہ ہے", &[], &[]),
        row("ur", "14 اگست والا پروگرام منسوخ نہیں ہوا۔", "چودھا اگست والا پروگرام منسوخ نہیں ہوا", &[], &[]),
        // These words of ear 2 are something else in another line, so the word of ear 1 is not sure.
        row("ur", "میں 300 درہم روزانہ پر راضی نہیں ہوا۔", "میں تین سو درہم روز آنا پر راضی نہیں ہوا", &[], &["روزانہ"]),
        row("ar", "أربعين كرتون يوصلون يوم الأربعاء، بس المصعد جاهز.", "أربعين كرتون يوصلون يوم الأربعة، بس المصعد جاهز.", &[], &["الأربعاء"]),
        row("ar", "الحفلة يوم الأربعاء.", "الحفلة يوم الأربعة.", &[], &["الأربعاء"]),
        // The same letters, and only the spaces are other ones.
        row("ar", "حول 84,000 دينار لحساب عبدالرحمن.", "حول 84,000 دينار لحساب عبد الرحمن.", &[], &[]),
    ]);
}

/// "روز" behind a price may be "a day", and "في الشهر" may be "in the month": beside "روزانہ" and "شهريا" of the other ear they are no second ear, in
/// whichever ear they stand. The same word in both ears is one.
#[test]
fn a_word_that_only_may_be_a_rate_is_no_second_ear() {
    all_end_so(&[
        row("ur", "کرایہ 300 درہم روزانہ ہے۔", "کرایہ تین سو درہم روز ہے", &[], &["روزانہ"]),
        row("ur", "کرایہ 300 درہم روز ہے۔", "کرایہ تین سو درہم روزانہ ہے", &[], &["روز"]),
        row("ar", "الإيجار 2,000 ريال شهريا.", "الإيجار ألفين ريال في الشهر.", &[], &["شهريا"]),
        row("ur", "کرایہ 300 درہم روز ہے۔", "کرایہ تین سو درہم روز ہے", &[], &[]),
        row("ur", "کرایہ 300 درہم روزانہ ہے۔", "کرایہ تین سو درہم روزانہ ہے", &[], &[]),
        row("ar", "الإيجار 2,000 ريال في الشهر.", "الإيجار ألفين ريال في الشهر.", &[], &[]),
    ]);
}

/// The other ear heard a part of the same date, so there is nothing to choose. What only one ear heard waits for one more, and is never sure.
#[test]
fn a_date_beside_a_part_of_itself_is_no_question_and_not_sure() {
    all_end_so(&[
        row("ur", "براہ کرم بل 1 مارچ سے پہلے مت بھیجیں۔", "براہِ کرم بل یہ کم مارچ سے پہلے مت بھیجیں", &[], &["مارچ"]),
        // The same day, and only one ear has heard a month: that is asked.
        row("ur", "فلائٹ 17 مئی کو ہے۔", "فلائٹ سترہ مائی کو ہے", &["17 مئی یا 17؟"], &["17"]),
        row("ar", "الـlease يخلص May 16، ونبي renewal لمدة 24 يوم.", "الليس يخلص مايو 16 ونبي رينيول لمدة 24 يوم.", &[], &["May 16"]),
    ]);
}

/// "16 May" and "May 16" are one date, also where a text has them as two facts, or in a word that is a month only beside a day. The month counts right
/// before the day, and nowhere else in the line: beside another day it says nothing about this one.
#[test]
fn a_month_right_before_its_day_is_heard_in_whichever_ear() {
    let (ar, turned) = ("العقد يخلص 16 مايو ونبي تجديد.", "العقد يخلص مايو 16 ونبي تجديد.");
    let (mixed, my) = ("الـlease يخلص May 16، ونبي renewal لمدة 24 يوم.", "الـlease يخلص ماي 16 ونبي renewal لمدة 24 يوم.");
    let (ur, moved) = ("میٹنگ 17 مئی اور 20 مئی کو ہے۔", "میٹنگ سترہ اور مئی کی بیس کو ہے");
    all_end_so(&[
        row("ar", ar, turned, &[], &["16"]),
        row("ar", turned, ar, &[], &["16"]),
        row("ar", "العقد يخلص مايو يوم 16 ونبي تجديد.", ar, &[], &["16"]),
        row("ar", ar, "العقد يخلص مايو يوم 16 ونبي تجديد.", &[], &["16"]),
        row("ar", mixed, my, &[], &["May 16"]),
        row("ar", my, mixed, &[], &["16"]),
        // The month stands before the 20. Nobody else has heard it for the 17.
        row("ur", ur, moved, &["17 مئی یا 17؟"], &["17", "20"]),
        // No month at all, and only the month where the day is not on the screen.
        row("ar", ar, "العقد يخلص 16 ونبي تجديد.", &["16 مايو أو 16؟"], &["16"]),
        row("ur", "میٹنگ مئی کو ہے۔", "میٹنگ 17 مئی کو ہے۔", &["مئی یا 17 مئی؟"], &["مئی"]),
        // Water, and no month: six cartons of it.
        row("ar", "نبي ماي 6 كراتين.", "نبي ماي ستة كراتين.", &[], &[]),
    ]);
}

/// An engine wrote a stray word between the day and its month: it has heard both, so nobody is asked, and the date is not sure. A month behind an "and", or
/// one with a day of its own, says nothing about the first day.
#[test]
fn a_month_behind_a_stray_word_is_heard_too() {
    all_end_so(&[
        row("ur", "سامان 28 نومبر تک چاہیے", "سامان 28 آ نومبر تک چاہیے", &[], &["28"]),
        row("ur", "سامان 28 آ نومبر تک چاہیے", "سامان 28 نومبر تک چاہیے", &[], &["28"]),
        row("ur", "آخری دن سیونتھ آف ستمبر ہے", "آخری دن 7ت آف ستمبر ہے", &[], &["سیونتھ"]),
        row("ar", "العرض يوم 3 يونيو ثابت", "العرض يوم 3لاث يونيو ثابت", &[], &["3"]),
        row("ar", "نبدأ 16 مايو إن شاء الله", "نبدأ 16 وفي مايو إن شاء الله", &["16 مايو أو 16؟"], &["16"]),
        row("ur", "17 مئی کو آنا ہے", "17 اور مئی کو آنا ہے", &["17 مئی یا 17؟"], &["17"]),
        // What is counted is no stray word: 28 people, 16 workers, 16 of them.
        row("ur", "ہمیں 28 نومبر میں چاہیے", "ہمیں 28 لوگ نومبر میں چاہیے", &["28 نومبر یا 28؟"], &["28"]),
        row("ar", "نحتاج 16 مايو", "نحتاج 16 عامل في مايو", &["16 مايو أو 16؟"], &["16"]),
        row("en", "We need 16 May", "We need 16 in May", &["16 May or 16?"], &["16"]),
    ]);
}

/// "يوم الأربعة وعشرين" is the 24th and no Wednesday, and "جمعہ کے روز آنا" is "come on Friday" and nothing that is daily: only beside the right word of
/// ear 1 they are a wrong spelling of it.
#[test]
fn a_wrong_spelling_of_one_word_is_not_read_so_in_another_line() {
    for (lang, line, facts) in [
        ("ar", "نلتقي يوم الأربعة وعشرين مايو.", &["clear «يوم الأربعة وعشرين مايو»"][..]),
        ("ar", "نلتقي يوم الأربعة عشر من الشهر.", &["clear «يوم الأربعة عشر»"]),
        ("ur", "جمعہ کے روز آنا۔", &["clear «جمعہ»"]),
        ("ur", "پیر کے روز آنا، 5,000 روپے ملیں گے۔", &["clear «پیر»", "clear «5,000 روپے»"]),
    ] {
        assert_eq!(played(&row(lang, line, line, &[], &[])), (Vec::new(), facts.iter().map(ToString::to_string).collect()), "{line}");
    }
    all_end_so(&[
        row("ar", "نلتقي 24 مايو.", "نلتقي يوم الأربعة وعشرين مايو.", &[], &[]),
        row("ar", "الاجتماع يوم الأربعاء 24 مايو.", "الاجتماع يوم الأربعة وعشرين مايو.", &["الأربعاء أو الأربعة وعشرين؟"], &[]),
        row("ar", "الاجتماع يوم الأربعاء.", "الاجتماع يوم الأربعة وعشرين.", &["الأربعاء أو يوم الأربعة وعشرين؟"], &[]),
        row("ur", "جمعہ کے روزانہ 300 درہم۔", "جمعہ کے روز آنا 300 درہم۔", &["روزانہ یا روز آنا؟"], &[]),
        // The 4th of the month, and the 24th with a gap behind the "and".
        row("ar", "الاجتماع يوم الأربعاء.", "الاجتماع يوم الأربعة من الشهر.", &["الأربعاء أو يوم الأربعة؟"], &[]),
        row("ar", "الاجتماع يوم الأربعاء.", "الاجتماع يوم الأربعة و 20.", &["الأربعاء أو يوم الأربعة؟"], &[]),
    ]);
}

/// The other ear has one more day or one more rate there, and nobody may lose it.
#[test]
fn another_day_beside_a_wrong_spelling_is_still_asked() {
    all_end_so(&[
        row("ar", "ندفع يوم الأربعاء.", "ندفع يوم الأربعة أو الخميس.", &["الأربعاء أو الخميس؟"], &[]),
        row("ar", "ندفع يوم الأربعاء.", "ندفع يوم الأربعة أو 5 مايو.", &["الأربعاء أو 5 مايو؟"], &[]),
        row("ur", "300 درہم روزانہ۔", "300 درہم روز آنا یا ماہانہ۔", &["روزانہ یا ماہانہ؟"], &[]),
        // An hour behind the day is no other day, and neither is a price somewhere else.
        row("ar", "ندفع لك 500 ريال في المكتب يوم الأربعاء.", "ندفع لك 600 ريال في المكتب يوم الأربعة.", &["500 أو 600 ريال؟"], &["الأربعاء"]),
    ]);
    let (asks, facts) = played(&row("ar", "ندفع يوم الأربعاء.", "ندفع يوم الأربعة الساعة 5.", &[], &[]));
    assert!(asks.len() == 1 && asks[0].contains("الساعة 5") && !asks[0].contains("الأربعاء"), "{facts:?}");
}

/// "جی بالکل نہیں" is "absolutely not", however an ear spells it, and never a yes.
#[test]
fn absolutely_not_is_a_no() {
    for (one, two) in [("جی بالکل نہیں۔", "جی بالکل نہیں۔"), ("جی بلکل نہیں۔", "جی بلکل نہیں۔"), ("جی بالکل نہیں۔", "جی بلکل نہیں۔"), ("جی بالکل بھی نہیں۔", "جی بلکل بھی نہیں۔")] {
        let mut call = Call::new("ur", "en", &[]);
        call.end_sure(one, "ur");
        call.heard(2_900, two);
        call.until(30_000);
        let line = call.now();
        let answers: Vec<&Value> = line["facts"].as_array().expect("facts").iter().filter(|fact| fact["kind"] == "yesno").map(|fact| &fact["value"]).collect();
        assert_eq!(answers, ["no"], "{one} / {two}");
    }
}

/// "Fifteen. One five.": somebody says the number once more, and the other ear wrote a point between the two.
#[test]
fn a_number_that_is_said_again_is_no_number_with_a_point() {
    all_end_so(&[
        row("en", "Fifteen. One five.", "15.15", &[], &["Fifteen", "One five"]),
        row("en", "15. 15. The rest when the website is online.", "15.15. The rest when the website is online.", &[], &["15"]),
        row("en", "It is 15 dollars.", "It is 15.15 dollars.", &["15 or 15.15 dollars?"], &[]),
    ]);
    // With a coin, or with two numbers, it may be a price.
    for (one, two) in [("15. 15 dollars.", "15.15 dollars."), ("15. 50.", "15.50"), ("Fifteen.", "15.15")] {
        assert!(!played(&row("en", one, two, &[], &[])).0.is_empty(), "{one} / {two}");
    }
}

/// What a person needs to be asked is asked as before.
#[test]
fn another_value_is_still_a_question() {
    all_end_so(&[
        row("en", "Call Hassan tomorrow.", "Call Hussain tomorrow.", &["Hassan or Hussain?"], &[]),
        row("ar", "المصعد مو جاهز.", "المصعد جاهز.", &["مو جاهز أو جاهز؟"], &[]),
        row("ar", "المصعد مو جاهز.", "المصعد مجاهز.", &["مو جاهز أو مجاهز؟"], &[]),
        // "In the name of Green Bottle" or "but not Green Bottle": the letters are nearly the same.
        row("ar", "تمام، العقد باسم جرين بوتل.", "تمام، العقد بس مجرين بوتل.", &["العقد أو العقد بس مجرين؟"], &[]),
        // A name that begins with the letters of another one is another person.
        row("en", "The paper is for Martin today.", "The paper is for Martinez today.", &["Martin or Martinez?"], &[]),
        row("ar", "السعر 63,000 درهم.", "السعر 3 درهم.", &["63,000 أو 3 درهم؟"], &[]),
        row("ur", "14 اگست والا پروگرام منسوخ نہیں ہوا۔", "چار اگست والا پروگرام منسوخ نہیں ہوا", &["14 اگست یا چار اگست؟"], &[]),
        row("ur", "فلائٹ 17 مئی کو ہے۔", "فلائٹ 17 اپریل کو ہے", &["17 مئی یا 17 اپریل؟"], &[]),
        row("ur", "فلائٹ 17 مئی کو ہے۔", "فلائٹ ستائیس کو ہے", &["17 مئی یا 27؟"], &[]),
        row("ar", "الاجتماع يوم الأربعاء.", "الاجتماع يوم الخميس.", &["الأربعاء أو الخميس؟"], &[]),
    ]);
}
