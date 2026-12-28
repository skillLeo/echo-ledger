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

/// The lines of a section that is made of parts, with their facts and which of them ask. `{}` in a frame is one of `said`.
fn lines_of<'a>(frames: &'a J, said: &'a str, whole: &'a J, word: &'a str) -> impl Iterator<Item = (String, Vec<J>, &'a J)> {
    frames.as_array().unwrap().iter().map(move |frame| {
        let put = |f: &J| if f == word || f[1] == word { whole.clone() } else { f.clone() };
        (frame["text"].as_str().unwrap().replace("{}", said), frame["facts"].as_array().unwrap().iter().map(put).collect(), &frame["asks"])
    })
}

/// One ear and two: the facts, and which of them are never clear.
fn is_read(text: &str, want: &[J], asks: &J, bad: &mut Vec<String>) {
    let got = kf::read(text, Some("ar"));
    if !are(&got, want) || J::from(got.iter().map(|f| f.odd).collect::<Vec<_>>()) != *asks {
        bad.push(format!("{text:?} got {} asks {:?}", show_facts(&got), got.iter().map(|f| f.odd).collect::<Vec<_>>()));
        return;
    }
    let open: Vec<bool> = settle(text, Some(text), "ar", &[], None, None).facts.iter().map(|f| f.state != State::Clear).collect();
    if serde_json::json!(open) != *asks {
        bad.push(format!("{text:?} with two ears asks {open:?}"));
    }
}

/// في اليوم الخامس والعشرين is a day, and never "per day".
#[test]
fn a_day_of_the_month_is_no_price_a_day() {
    let t = table();
    let (section, mut bad, mut lines) = (&t["on_the_day"], Vec::new(), 0);
    for day in section["days"].as_array().unwrap() {
        let whole = serde_json::json!(["date", day[1].to_string(), null]);
        for (text, want, asks) in lines_of(&section["frames"], day[0].as_str().unwrap(), &whole, "DAY") {
            is_read(&text, &want, asks, &mut bad);
            lines += 1;
        }
    }
    let pairs = section["two_ears"].as_array().unwrap();
    for (one, two) in pairs.iter().flat_map(|p| [(&p[0], &p[1]), (&p[1], &p[0])]) {
        let facts = settle(one.as_str().unwrap(), Some(two.as_str().unwrap()), "ar", &[], None, None).facts;
        let sure = |f: &madad_core::settle::Stood| f.state == State::Clear;
        if facts.iter().all(sure) || facts.iter().any(|f| sure(f) && f.ear1.iter().chain(&f.ear2).any(|f| f.kind == "per")) {
            bad.push(format!("{one} beside {two}"));
        }
    }
    let days: std::collections::BTreeSet<i64> = section["days"].as_array().unwrap().iter().filter_map(|d| d[1].as_i64()).collect();
    assert!(lines >= 690 && pairs.len() >= 7 && days.into_iter().eq(1..=31), "the table lost days: {lines}");
    assert!(bad.is_empty(), "{} of {lines} lines differ:\n{}", bad.len(), bad.join("\n"));
}

/// الواحد والعشرين ألف is 21,000, never a sure 20,000, and it always asks. Also when the other ear wrote the digits.
#[test]
fn the_one_and_twenty_always_asks() {
    let t = table();
    let (section, mut bad, mut lines) = (&t["the_one_and"], Vec::new(), 0);
    let words = |key: &str| section[key].as_array().unwrap().iter().map(|w| w.as_str().unwrap()).collect::<Vec<_>>();
    let (ones, with_a_unit) = (words("ones"), words("ones_with_a_unit"));
    for one in ones.iter().chain(&with_a_unit) {
        for ten in section["tens"].as_array().unwrap() {
            for unit in section["units"].as_array().unwrap() {
                let (behind, tail) = (unit[0].as_str().unwrap(), ten[0].as_str().unwrap());
                if behind.is_empty() && with_a_unit.contains(one) {
                    continue; // الحادي والعشرين alone is an ordinal
                }
                let value = (ten[1].as_i64().unwrap() + 1) * unit[2].as_i64().unwrap();
                let whole = serde_json::json!([unit[1], value, unit[3]]);
                let said = format!("{one} {tail} {behind}");
                for (text, want, asks) in lines_of(&section["frames"], said.trim(), &whole, "NUMBER") {
                    is_read(&text, &want, asks, &mut bad);
                    let digits = text.replace(said.trim(), format!("{} {behind}", ten[1].as_i64().unwrap() + 1).trim());
                    for (first, second) in [(&text, &digits), (&digits, &text)] {
                        let settled = settle(first, Some(second), "ar", &[], None, None);
                        if settled.facts.iter().all(|f| f.state == State::Clear) {
                            bad.push(format!("{first:?} beside {second:?} is clear"));
                        }
                    }
                    lines += 1;
                }
            }
        }
    }
    assert!(lines >= 3000, "the table lost lines: {lines}");
    assert!(bad.is_empty(), "{} of {lines} lines differ:\n{}", bad.len(), bad[..bad.len().min(60)].join("\n"));
}
