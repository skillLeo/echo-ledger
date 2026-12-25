//! Runs the shared table `data/key_facts.json`, row for row as the Python reference test does.

use madad_core::key_facts::{self as kf, Fact};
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
    assert!(rows.len() >= 1128, "the table lost read rows: {}", rows.len());
    for row in rows {
        let text = row["text"].as_str().unwrap();
        let got = kf::read(text, lang(row, "lang").as_deref());
        let want = row["facts"].as_array().unwrap();
        let fits = got.len() == want.len()
            && got.iter().zip(want).all(|(f, w)| {
                w[0].as_str() == Some(f.kind.as_str()) && value_is(Some(&f.value), &w[1]) && opt_str_is(f.unit.as_deref(), &w[2])
            });
        if !fits {
            bad.push(format!("{} {:?}\n   got  {}\n   want {}", row["id"], text, show_facts(&got), row["facts"]));
        }
    }
    assert!(bad.is_empty(), "{} of {} read rows differ:\n{}", bad.len(), rows.len(), bad.join("\n"));
}

#[test]
fn compare() {
    let t = table();
    let mut bad = Vec::new();
    let rows = t["compare"].as_array().unwrap();
    assert!(rows.len() >= 273, "the table lost compare rows: {}", rows.len());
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
    assert!(rows.len() >= 26, "the table lost alike rows: {}", rows.len());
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
