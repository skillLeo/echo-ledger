//! A value of a call as a person reads it, in the three languages: "5,000 SAR", «5,000 ريال», "5,000 ریال". The texts,
//! their forms and the rules stand in `values.json`, a copy of `tokens/words/values.json`: one table for the computer,
//! the phone, the web and the relay. Its `cases` are the test here too.
//!
//! What cannot be read gives `None`: never a guess, never half a text.

use std::sync::OnceLock;

use madad_record::record::{Names, Worth};
use serde_json::Value;

/// The table, read once. The tests prove that it can be read; without it no value has words.
fn table() -> &'static Value {
    static TABLE: OnceLock<Value> = OnceLock::new();
    TABLE.get_or_init(|| serde_json::from_str(include_str!("values.json")).unwrap_or_default())
}

/// All three languages or nothing. An agreement holds no bare "every month", "not", "yes" or single word, so the kinds
/// `per`, `not`, `yesno` and `word` give nothing, although the table has texts for them.
pub(crate) fn words(value: &Worth) -> Option<Names> {
    if value.kind == "text" {
        let is_full = |names: &&Names| {
            [&names.en, &names.ar, &names.ur]
                .iter()
                .all(|text| !text.trim().is_empty())
        };
        return value.names.as_ref().filter(is_full).cloned();
    }
    Some(Names {
        en: written(value, "en")?,
        ar: written(value, "ar")?,
        ur: written(value, "ur")?,
    })
}

fn written(given: &Worth, lang: &str) -> Option<String> {
    let table = table();
    let kind = given.kind.as_str();
    let value = given.value.as_ref()?;
    let unit = given.unit.as_deref();
    match kind {
        "amount" => {
            let amount = with_unit(table.get("money")?, &money(value)?, unit, lang)?;
            let Some(per) = given.per.as_deref() else {
                return Some(amount);
            };
            // Without its "per month" it would be another price.
            let each = plain(table.get("each")?, per, lang)?;
            let text = table.get("amount_each")?.get(lang)?.as_str()?;
            fill(text, &[("value", &amount), ("each", each)])
        }
        "number" => Some(as_it_came(&number(value)?, unit)),
        "percent" => counted(table.get("percent")?, &number(value)?, lang),
        "duration" => with_unit(table.get("duration")?, &number(value)?, unit, lang),
        "time" => time(table, value, lang),
        "date" => date(table, value, lang),
        "month" => plain(table.get("month")?, &month(value)?, lang).map(str::to_owned),
        "weekday" | "day" => plain(table.get(kind)?, value.as_str()?, lang).map(str::to_owned),
        "prayer" | "event" => {
            let moment = table.get(kind)?.get(value.as_str()?)?;
            // "Before" and "after" it are other times, so one that is not known gives nothing.
            plain(moment, unit.unwrap_or("plain"), lang).map(str::to_owned)
        }
        "code" | "name" => value
            .as_str()
            .filter(|text| !text.trim().is_empty())
            .map(str::to_owned),
        _ => None,
    }
}

/// The one text of an entry. The table's own notes (`$description`) are no entries: they have no languages.
fn plain<'a>(entries: &'a Value, key: &str, lang: &str) -> Option<&'a str> {
    entries.get(key)?.get(lang)?.as_str()
}

/// A text, or its form for a number or a day. A form that is missing is `other`.
fn formed<'a>(text: &'a Value, form: &str) -> Option<&'a str> {
    text.as_str()
        .or_else(|| text.get(form).or_else(|| text.get("other"))?.as_str())
}

/// Puts the words into the places of a text, `{n}`. A place without a word gives nothing.
fn fill(text: &str, places: &[(&str, &str)]) -> Option<String> {
    let mut full = String::new();
    let mut rest = text;
    while let Some((before, after)) = rest.split_once('{') {
        let (name, after) = after.split_once('}')?;
        let (_, word) = places.iter().find(|(place, _)| *place == name)?;
        full.extend([before, word]);
        rest = after;
    }
    full.push_str(rest);
    Some(full)
}

/// Digits 0-9, a comma for the thousands, the decimals as they came.
fn number(value: &Value) -> Option<String> {
    let given = value.as_number()?;
    // A whole number that came as 5000.0 is 5,000.
    let digits = if given.is_f64() {
        given.as_f64()?.to_string()
    } else {
        given.to_string()
    };
    let end = digits.find('.').unwrap_or(digits.len());
    let start = usize::from(digits.starts_with('-'));
    let mut text = String::new();
    for (at, digit) in digits.char_indices() {
        if at > start && at < end && (end - at).is_multiple_of(3) {
            text.push(',');
        }
        text.push(digit);
    }
    Some(text)
}

/// Money with one decimal gets a second one: 4,500.50.
fn money(value: &Value) -> Option<String> {
    let mut text = number(value)?;
    if text
        .split_once('.')
        .is_some_and(|(_, decimals)| decimals.len() == 1)
    {
        text.push('0');
    }
    Some(text)
}

/// The form a number takes (`forms` in the table's rules), read from its written digits.
fn form(number: &str, lang: &str) -> &'static str {
    let end = || {
        let digits = number.bytes().filter(u8::is_ascii_digit);
        digits.fold(0, |end, digit| (end * 10 + u32::from(digit - b'0')) % 100)
    };
    match (lang, number) {
        (_, "1") => "one",
        ("ar", "2") => "two",
        ("ar", _) if !number.contains('.') => match end() {
            3..=10 => "few",
            11..=99 => "many",
            _ => "other",
        },
        _ => "other",
    }
}

fn counted(entry: &Value, number: &str, lang: &str) -> Option<String> {
    fill(
        formed(entry.get(lang)?, form(number, lang))?,
        &[("n", number)],
    )
}

/// A unit that is not in the table is written as it came.
fn with_unit(units: &Value, number: &str, unit: Option<&str>, lang: &str) -> Option<String> {
    match unit
        .and_then(|unit| units.get(unit))
        .filter(|entry| entry.is_object())
    {
        Some(entry) => counted(entry, number, lang),
        None => Some(as_it_came(number, unit)),
    }
}

fn as_it_came(number: &str, unit: Option<&str>) -> String {
    match unit.filter(|unit| !unit.trim().is_empty()) {
        Some(unit) => format!("{number} {unit}"),
        None => number.to_owned(),
    }
}

/// A whole number from `least` to `most`.
fn whole(value: &Value, least: u64, most: u64) -> Option<u64> {
    value
        .as_u64()
        .filter(|number| (least..=most).contains(number))
}

/// A part of a value that may be missing. `null` is missing too.
fn part<'a>(value: &'a Value, name: &str) -> Option<&'a Value> {
    value.get(name).filter(|part| !part.is_null())
}

/// Minutes after 12 o'clock, with am or pm only when it was said.
fn time(table: &Value, value: &Value, lang: &str) -> Option<String> {
    let min = whole(value.get("min")?, 0, 719)?;
    let half = match part(value, "half") {
        None => "plain",
        Some(half) => half.as_str().filter(|half| matches!(*half, "am" | "pm"))?,
    };
    let hour = if min < 60 { 12 } else { min / 60 };
    let clock = format!("{hour}:{:02}", min % 60);
    fill(plain(table.get("clock")?, half, lang)?, &[("time", &clock)])
}

/// The table's key of a month: 1 to 12, or Ramadan.
fn month(value: &Value) -> Option<String> {
    match value.as_str() {
        Some(name) => (name == "ramadan").then(|| name.to_owned()),
        None => whole(value, 1, 12).map(|month| month.to_string()),
    }
}

fn date(table: &Value, value: &Value, lang: &str) -> Option<String> {
    let texts = table.get("date")?;
    let number = whole(value.get("day")?, 1, 31)?;
    let day = number.to_string();
    let Some(said) = part(value, "month") else {
        let text = formed(texts.get("the_day")?.get(lang)?, ordinal(number))?;
        return fill(text, &[("day", &day)]);
    };
    let month = plain(table.get("month")?, &month(said)?, lang)?;
    let Some(year) = part(value, "year") else {
        return fill(
            plain(texts, "day_month", lang)?,
            &[("day", &day), ("month", month)],
        );
    };
    let year = whole(year, 1, 9999)?.to_string();
    let places = [("day", day.as_str()), ("month", month), ("year", &year)];
    fill(plain(texts, "day_month_year", lang)?, &places)
}

/// 1st, 2nd, 3rd, 4th.
fn ordinal(day: u64) -> &'static str {
    match day {
        1 | 21 | 31 => "st",
        2 | 22 => "nd",
        3 | 23 => "rd",
        _ => "th",
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    /// English, Arabic, Urdu.
    fn all(value: Value) -> Option<[String; 3]> {
        let worth: Worth = serde_json::from_value(value).expect("a value of the contract");
        words(&worth).map(|names| [names.en, names.ar, names.ur])
    }

    fn rows(name: &str) -> &'static Vec<Value> {
        table()[name].as_array().expect("rows of the table")
    }

    fn same(text: &str) -> Option<[String; 3]> {
        Some([text, text, text].map(str::to_owned))
    }

    #[test]
    fn every_case_of_the_table() {
        let (mut written, mut left_out) = (0, Vec::new());
        for row in rows("cases") {
            let kind = row["value"]["kind"].as_str().expect("a kind");
            let got = all(row["value"].clone());
            // The table has texts for these for the screen; an agreement does not hold them.
            if matches!(kind, "per" | "not" | "yesno" | "word") {
                assert_eq!(got, None, "{row}");
                left_out.push(kind);
                continue;
            }
            let wanted =
                ["en", "ar", "ur"].map(|lang| row[lang].as_str().expect("a text").to_owned());
            assert_eq!(got, Some(wanted), "{row}");
            written += 1;
        }
        assert_eq!(left_out, ["per", "not", "yesno", "yesno"]);
        assert_eq!(written + left_out.len(), rows("cases").len());
        assert!(written > 70, "only {written} rows");
    }

    #[test]
    fn every_empty_case_of_the_table() {
        assert!(!rows("empty_cases").is_empty());
        for value in rows("empty_cases") {
            assert_eq!(all(value.clone()), None, "{value}");
        }
    }

    #[test]
    fn what_cannot_be_read_gives_nothing() {
        for value in [
            json!({"kind": "amount", "value": "5000", "unit": "SAR"}),
            json!({"kind": "amount", "value": true}),
            json!({"kind": "percent", "value": {"n": 5}}),
            json!({"kind": "duration", "value": [2], "unit": "week"}),
            json!({"kind": "weekday", "value": 5}),
            json!({"kind": "name", "value": 5}),
            json!({"kind": "code", "value": " "}),
            json!({"kind": "month", "value": "3"}),
            json!({"kind": "month", "value": 1.5}),
            json!({"kind": "date", "value": 15}),
            json!({"kind": "date", "value": {"month": 3}}),
            json!({"kind": "date", "value": {"day": 32, "month": 1}}),
            json!({"kind": "date", "value": {"day": 5, "month": 13, "year": 2027}}),
            json!({"kind": "date", "value": {"day": 5, "month": 1, "year": "soon"}}),
            json!({"kind": "time", "value": {"min": 90.5}}),
            json!({"kind": "time", "value": {"min": 90, "half": "noon"}}),
            json!({"kind": "each", "value": "$description"}),
            json!({"kind": "prayer", "value": "$description"}),
            json!({"kind": "text", "names": {"en": "Included", "ar": "", "ur": "شامل"}}),
            json!({"kind": "text", "value": "Included"}),
            json!({"kind": "word", "value": "hello"}),
            json!({"kind": "amount", "value": 500, "unit": "SAR", "per": "blue moon"}),
            json!({"kind": "prayer", "value": "asr", "unit": "around"}),
        ] {
            assert_eq!(all(value.clone()), None, "{value}");
        }
    }

    #[test]
    fn an_unknown_unit_is_written_as_it_came() {
        let amount = |unit: &str| all(json!({"kind": "amount", "value": 1200.5, "unit": unit}));
        assert_eq!(amount("CHF"), same("1,200.50 CHF"));
        assert_eq!(amount("{each}"), same("1,200.50 {each}"));
        assert_eq!(amount(" "), same("1,200.50"));
        let each = json!({"kind": "amount", "value": 5, "unit": "{each}", "per": "day"});
        assert_eq!(
            all(each).map(|[en, ..]| en).as_deref(),
            Some("5 {each} per day")
        );
    }

    #[test]
    fn numbers_keep_their_digits() {
        let number = |value: Value| all(json!({"kind": "number", "value": value}));
        for (value, text) in [
            (json!(0), "0"),
            (json!(100), "100"),
            (json!(1000), "1,000"),
            (json!(-100), "-100"),
            (json!(-250000), "-250,000"),
            (json!(5000.0), "5,000"),
            (json!(1234567.125), "1,234,567.125"),
            (json!(9007199254740993_u64), "9,007,199,254,740,993"),
        ] {
            assert_eq!(number(value), same(text));
        }
    }

    #[test]
    fn arabic_takes_its_form_from_the_end_of_the_number() {
        for (number, wanted) in [
            ("0", "other"),
            ("1", "one"),
            ("2", "two"),
            ("3", "few"),
            ("10", "few"),
            ("11", "many"),
            ("99", "many"),
            ("100", "other"),
            ("102", "other"),
            ("1,005", "few"),
            ("1,011", "many"),
            ("5.50", "other"),
        ] {
            assert_eq!(form(number, "ar"), wanted, "{number}");
        }
        assert_eq!(form("2", "ur"), "other");
    }
}
