//! Runs the shared table `data/key_facts.json`, row for row as the Python reference test does.

use madad_core::key_facts::{self as kf, Fact};
use madad_core::settle::{State, settle};
use madad_core::value::Value;
use serde_json::Value as J;

fn table() -> J {
    serde_json::from_str(include_str!("../data/key_facts.json")).expect("key_facts.json parses")
}

/// Python `==` between a value we read and a value in the table.
fn value_is(v: Option<&Value>, want: &J) -> bool {
    match (v, want) {
        (None, J::Null) => true,
        (Some(Value::Num(a)), J::Number(b)) => b.as_f64() == Some(*a),
        (Some(Value::Str(a)), J::String(b)) => a == b,
        _ => false,
    }
}

fn opt_str_is(v: Option<&str>, want: &J) -> bool {
    match (v, want) {
        (None, J::Null) => true,
        (Some(a), J::String(b)) => a == b,
        _ => false,
    }
}

/// The facts are those of the table, in its order.
fn are(got: &[Fact], want: &[J]) -> bool {
    let is = |(f, w): (&Fact, &J)| w[0].as_str() == Some(f.kind.as_str()) && value_is(Some(&f.value), &w[1]) && opt_str_is(f.unit.as_deref(), &w[2]);
    got.len() == want.len() && got.iter().zip(want).all(is)
}

fn show_facts(facts: &[Fact]) -> String {
    let parts: Vec<String> = facts.iter().map(|f| format!("[{:?}, {}, {:?}]", f.kind, f.value, f.unit)).collect();
    format!("[{}]", parts.join(", "))
}

fn lang(row: &J, key: &str) -> Option<String> {
    row[key].as_str().map(str::to_string)
}

#[test]
fn read() {
    let t = table();
    let mut bad = Vec::new();
    let rows = t["read"].as_array().unwrap();
    assert!(rows.len() >= 1356, "the table lost read rows: {}", rows.len());
    for row in rows {
        let text = row["text"].as_str().unwrap();
        let got = kf::read(text, lang(row, "lang").as_deref());
        let want = row["facts"].as_array().unwrap();
        if !are(&got, want) {
            bad.push(format!("{} {:?}\n   got  {}\n   want {}", row["id"], text, show_facts(&got), row["facts"]));
        }
        // which of them are not clear when both ears wrote only this
        // two pieces of one number that ask as one, 1000 و200 درهم, are both not clear
        let in_pieces = |f: &Fact| got.iter().filter_map(|g| Some((g, g.pieces.as_ref().filter(|p| p.alone)?))).any(|(g, p)| std::ptr::eq(f, g) || f.end > p.at.0 && f.start < g.start);
        let never: Vec<bool> = got.iter().map(|f| f.odd || f.late || in_pieces(f)).collect();
        if !row["never_clear"].is_null() && row["never_clear"] != serde_json::json!(never) {
            bad.push(format!("{} {:?}\n   never clear {never:?}\n   want        {}", row["id"], text, row["never_clear"]));
        }
    }
    assert!(bad.is_empty(), "{} of {} read rows differ:\n{}", bad.len(), rows.len(), bad.join("\n"));
}

#[test]
fn compare() {
    let t = table();
    let mut bad = Vec::new();
    let rows = t["compare"].as_array().unwrap();
    assert!(rows.len() >= 356, "the table lost compare rows: {}", rows.len());
    for row in rows {
        let (first, second) = (row["first"].as_str().unwrap(), row["second"].as_str().unwrap());
        let got = kf::compare(first, second, lang(row, "lang").as_deref(), lang(row, "second_lang").as_deref());
        let want = row["doubts"].as_array().unwrap();
        let fits = got.len() == want.len()
            && got.iter().zip(want).all(|(d, w)| {
                w[0].as_str() == Some(d.kind.as_str())
                    && value_is(d.first.as_ref().map(|f| &f.value), &w[1])
                    && value_is(d.second.as_ref().map(|f| &f.value), &w[2])
            });
        if !fits {
            let shown: Vec<String> = got
                .iter()
                .map(|d| format!("[{:?}, {:?}, {:?}]", d.kind, d.first.as_ref().map(|f| f.value.to_string()), d.second.as_ref().map(|f| f.value.to_string())))
                .collect();
            bad.push(format!("{} {:?} | {:?}\n   got  [{}]\n   want {}", row["id"], first, second, shown.join(", "), row["doubts"]));
        }
    }
    assert!(bad.is_empty(), "{} of {} compare rows differ:\n{}", bad.len(), rows.len(), bad.join("\n"));
}

/// Two readings that sound alike need a lead of two votes. For "fr" there is no list: then everything may.
#[test]
fn alike() {
    let t = table();
    let rows = t["alike"].as_array().unwrap();
    assert!(rows.len() >= 33, "the table lost alike rows: {}", rows.len());
    let mut bad = Vec::new();
    for row in rows {
        let tag = row["lang"].as_str().unwrap();
        let fact = |key: &str| kf::read(row[key].as_str().unwrap(), Some(tag)).into_iter().next().unwrap_or_else(|| panic!("{} reads no fact", row["id"]));
        let (x, y) = (fact("first"), fact("second"));
        let (one, two) = (kf::sound_alike(&x, &y, tag), kf::sound_alike(&y, &x, tag));
        if one != two || Some(one) != row["alike"].as_bool() {
            bad.push(format!("{} {} | {}: {one}, the other way round {two}", row["id"], row["first"], row["second"]));
        }
    }
    assert!(bad.is_empty(), "{}", bad.join("\n"));
}

/// Every two numbers get an answer, and the same one the other way round.
#[test]
fn every_two_numbers() {
    let more = [150.0, 590.0, 950.0, 1050.0, 1090.0, 5090.0, 9050.0, 50_050.0, 90_090.0, 1.5, 2.5, 50.5, 90.5, 1e5, 1.5e5, 2.5e5, 5e6, 9e6, 1e12, -50.0, -90.0];
    let numbers: Vec<f64> = (0..=130).map(f64::from).chain(more).collect();
    for lang in ["en", "ar", "ur", "ur-Latn", "fr", ""] {
        for &x in &numbers {
            for &y in &numbers {
                let (one, two) = (Fact::new("number", x, None), Fact::new("number", y, None));
                assert_eq!(kf::sound_alike(&one, &two, lang), kf::sound_alike(&two, &one, lang), "{x} and {y} in {lang:?}");
            }
        }
    }
}

/// Everyday words that sound a little like a number: in the frames of their language they change nothing.
#[test]
fn ordinary_words() {
    let t = table();
    let (mut bad, mut lines) = (Vec::new(), 0);
    for row in t["ordinary"]["rows"].as_array().unwrap() {
        let tag = row["lang"].as_str();
        for frame in row["frames"].as_array().unwrap() {
            for word in row["words"].as_array().unwrap() {
                let text = frame["text"].as_str().unwrap().replace("{}", word.as_str().unwrap());
                let got = kf::read(&text, tag);
                lines += 1;
                if !are(&got, frame["facts"].as_array().unwrap()) {
                    bad.push(format!("{text:?} got {}", show_facts(&got)));
                }
            }
        }
    }
    assert!(lines >= 250, "the table lost everyday words: {lines}");
    assert!(bad.is_empty(), "{} of {lines} lines differ:\n{}", bad.len(), bad.join("\n"));
}

#[test]
fn answer() {
    let t = table();
    let mut bad = Vec::new();
    for row in t["answer"].as_array().unwrap() {
        let text = row["text"].as_str().unwrap();
        let got = kf::answer(text, lang(row, "lang").as_deref());
        if !opt_str_is(got, &row["answer"]) {
            bad.push(format!("{} {:?} got {:?} want {}", row["id"], text, got, row["answer"]));
        }
    }
    assert!(bad.is_empty(), "{}", bad.join("\n"));
}

#[test]
fn which_day() {
    let t = table();
    let mut bad = Vec::new();
    for row in t["which_day"].as_array().unwrap() {
        let text = row["text"].as_str().unwrap();
        let got = kf::which_day(text, lang(row, "lang").as_deref());
        if !opt_str_is(got, &row["day"]) {
            bad.push(format!("{} {:?} got {:?} want {}", row["id"], text, got, row["day"]));
        }
    }
    assert!(bad.is_empty(), "{}", bad.join("\n"));
}

#[test]
fn wrong_script() {
    let t = table();
    let mut bad = Vec::new();
    for row in t["wrong_script"].as_array().unwrap() {
        let text = row["text"].as_str().unwrap();
        let got = kf::wrong_script(text, row["lang"].as_str().unwrap());
        if Some(got) != row["wrong"].as_bool() {
            bad.push(format!("{} {:?} got {} want {}", row["id"], text, got, row["wrong"]));
        }
    }
    assert!(bad.is_empty(), "{}", bad.join("\n"));
}

/// The red line needs the exact place of the words.
#[test]
fn places() {
    let text = "الميزانية خمستعش ألف ريال تقريبا";
    let f = &kf::read(text, Some("ar"))[0];
    let chars: Vec<char> = text.chars().collect();
    let got: String = chars[f.start as usize..f.end as usize].iter().collect();
    assert_eq!(got, "خمستعش ألف ريال");
    let f = &kf::read("so it is SAR 9,000 now", Some("en"))[0];
    assert_eq!(f.text, "SAR 9,000");
}

/// No text makes the reader stop: lone marks, joiners, broken numbers, mixed letters, an empty line.
#[test]
fn any_text_is_safe() {
    let odd = ["", " ", "ء", "ـ", "\u{200c}", "ـ السعر ٩٬٠٠٠ ريال", "نبدأ الساعة \u{200c} 3:30", "1/2:3/4", "15.5/2/3", "9999999999999999999999", ".5", "5.", ",,,", "₹ 5", "7000-", "\u{0}", "🙂 9,000"];
    for text in odd {
        for lang in [Some("ar"), Some("ur"), Some("ur-Latn"), Some("en"), Some("fr"), None] {
            for f in kf::read(text, lang) {
                kf::sounds_like_another(&f, lang.unwrap_or("en"));
            }
            kf::said_numbers(text, lang);
            kf::answer(text, lang);
            kf::which_day(text, lang);
            kf::compare(text, "SAR 9,000", lang, Some("en"));
        }
        kf::wrong_script(text, "ar");
    }
}

/// All that is clear in a line, with one ear and with two equal ones, or with the ear that heard something else.
fn is_sure(lang: &str, first: &str, second: &str, sure: &[J], bad: &mut Vec<String>) {
    if first == second {
        let got: Vec<Fact> = kf::read(first, Some(lang)).into_iter().filter(|f| !f.odd && !f.late).collect();
        if !are(&got, sure) {
            bad.push(format!("{first:?}: one ear is sure of {}", show_facts(&got)));
        }
    }
    let got: Vec<Fact> = settle(first, Some(second), lang, &[], None, None).facts.into_iter().filter(|f| f.state == State::Clear).filter_map(|f| f.ear1.or(f.ear2)).filter(|f| f.kind != "yesno").collect();
    if !are(&got, sure) {
        bad.push(format!("{first:?} beside {second:?}: two ears are sure of {}", show_facts(&got)));
    }
}

/// "On the 25th" is no sure price a day, and "the one and twenty thousand" no sure 20,000: only what the table calls sure may be clear.
#[test]
fn a_day_and_the_one_and_twenty_only_ask() {
    let t = table();
    let section = &t["only_a_mark"];
    let list = |v: &J| v.as_array().unwrap().clone();
    let word = |v: &J| v.as_str().unwrap().to_string();
    let (mut bad, mut lines) = (Vec::new(), 0);
    for day in list(&section["days"]) {
        for frame in list(&section["day_frames"]) {
            let text = word(&frame["text"]).replace("{}", &word(&day[0]));
            let mut sure = list(&frame["sure"]);
            if !day[2].is_null() {
                let at = if word(&frame["text"]).starts_with("في") { 0 } else { sure.len() };
                sure.insert(at, day[2].clone());
            }
            is_sure("ar", &text, &text, &sure, &mut bad);
            lines += 1;
        }
    }
    let days: std::collections::BTreeSet<i64> = list(&section["days"]).iter().filter_map(|d| d[1].as_i64()).collect();
    assert!(lines >= 550 && days.into_iter().eq(1..=31), "the table lost days: {lines}");
    for part in [section, &section["alone"]] {
        for (one, ten) in list(&part["ones"]).iter().flat_map(|one| list(&section["tens"]).into_iter().map(move |ten| (one.clone(), ten))) {
            for (unit, frame) in list(&part["units"]).iter().flat_map(|unit| list(&section["one_frames"]).into_iter().map(move |frame| (unit.clone(), frame))) {
                let said = format!("{} {} {}", word(&one), word(&ten), word(&unit));
                let text = word(&frame["text"]).replace("{}", said.trim());
                is_sure("ar", &text, &text, &list(&frame["sure"]), &mut bad);
                lines += 1;
            }
        }
    }
    assert!(lines >= 4900, "the table lost lines: {lines}");
    let pairs = list(&section["pairs"]);
    assert!(pairs.len() >= 74, "the table lost pairs");
    for pair in pairs {
        let (first, second) = (word(&pair["first"]), word(&pair["second"]));
        is_sure("ar", &first, &second, &list(&pair["sure"]), &mut bad);
        is_sure("ar", &second, &first, &list(&pair["sure"]), &mut bad);
    }
    assert!(bad.is_empty(), "{} of {lines} lines and their pairs differ:\n{}", bad.len(), bad[..bad.len().min(40)].join("\n"));
}

/// "5000 يوم 25" is on the 25th, "5000 في اليوم" a day, "5000 اليوم" today, and the same in Urdu and English: each is clear in its own meaning, and what
/// can be two of them asks.
#[test]
fn a_price_on_a_date_a_day_or_today() {
    let t = table();
    let section = &t["three_meanings"];
    let list = |v: &J| v.as_array().unwrap().clone();
    let word = |v: &J| v.as_str().unwrap().to_string();
    let (mut bad, rows) = (Vec::new(), list(&section["rows"]));
    for row in &rows {
        let (lang, text) = (word(&row["lang"]), word(&row["text"]));
        is_sure(&lang, &text, &text, &list(&row["clear"]), &mut bad);
        let asks: Vec<Fact> = kf::read(&text, Some(&lang)).into_iter().filter(|f| f.odd || f.late).collect();
        if !are(&asks, &list(&row["asks"])) {
            bad.push(format!("{text:?} asks about {}", show_facts(&asks)));
        }
    }
    let mut lines = 0;
    for frame in list(&section["frames"]) {
        let lang = word(&frame["lang"]);
        for day in list(&section["days"][&lang]) {
            let text = word(&frame["text"]).replace("{}", &word(&day[0]));
            let clear: Vec<J> = list(&frame["clear"]).into_iter().map(|c| if c[1] == "{}" { serde_json::json!(["date", day[1].to_string(), null]) } else { c }).collect();
            is_sure(&lang, &text, &text, &clear, &mut bad);
            lines += 1;
        }
    }
    let pairs = list(&section["pairs"]);
    for pair in &pairs {
        let (lang, first, second) = (word(&pair["lang"]), word(&pair["first"]), word(&pair["second"]));
        is_sure(&lang, &first, &second, &list(&pair["clear"]), &mut bad);
        is_sure(&lang, &second, &first, &list(&pair["clear"]), &mut bad);
    }
    assert!(rows.len() >= 120 && lines >= 651 && pairs.len() >= 12, "the table lost lines: {}, {lines}, {}", rows.len(), pairs.len());
    assert!(bad.is_empty(), "{} differ:\n{}", bad.len(), bad[..bad.len().min(40)].join("\n"));
}
