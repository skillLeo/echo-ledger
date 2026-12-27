//! Writes a value the way people say it: "5,000 riyals", "3 أشهر", "یکم دسمبر". Every word comes from `data/sentences.json`.

use crate::date::{Day, WEEKDAYS};
use crate::input::{Lang, Names, Topic, Worth};
use crate::table::{Sentences, sentences};
use crate::view::is_name;

/// A written value, and what the words around it have to know about it.
pub struct Written {
    pub text: String,
    /// More than one: Urdu says ہوئے, not ہوا.
    pub many: bool,
    pub kind: &'static str,
}

fn put(form: &str, slot: &str, value: &str) -> String {
    form.replace(slot, value)
}

/// 5000 is "5,000", 2.5 is "2.5". At most three places after the point; None when that would round.
fn digits(n: f64) -> Option<String> {
    if !(0.0..1e12).contains(&n) || ((n * 1000.0).round() / 1000.0 - n).abs() > 1e-9 {
        return None;
    }
    let text = format!("{n:.3}");
    let (whole, part) = text.split_once('.')?;
    let mut out = String::new();
    for (i, c) in whole.chars().enumerate() {
        if i > 0 && (whole.len() - i).is_multiple_of(3) {
            out.push(',');
        }
        out.push(c);
    }
    let part = part.trim_end_matches('0');
    if !part.is_empty() {
        out.push('.');
        out.push_str(part);
    }
    Some(out)
}

/// One, two, three to ten, more: Arabic has a form for each, the others only for one and more.
fn form(forms: &[String], n: f64, lang: Lang) -> Option<&String> {
    let last = n % 100.0;
    let at = match lang {
        Lang::Ar if n == 1.0 => 0,
        Lang::Ar if n == 2.0 => 1,
        Lang::Ar if n.fract() == 0.0 && (3.0..=10.0).contains(&last) => 2,
        Lang::Ar => 3,
        _ if n == 1.0 => 0,
        _ => 1,
    };
    forms.get(at)
}

/// A large number the way it is said: "1.5 million", "2 لاکھ 50 ہزار".
fn said(t: &Sentences, n: f64, lang: Lang) -> Option<String> {
    let whole = |by: f64| (n / by).fract() == 0.0;
    let short = |by: f64| ((n / by * 100.0).round() / 100.0 - n / by).abs() < 1e-9;
    match lang {
        Lang::Ur if n >= 1e5 && whole(1e3) => {
            let mut parts = Vec::new();
            let mut rest = n;
            for (by, word) in [(1e7, &t.big.crore), (1e5, &t.big.lakh), (1e3, &t.big.thousand)] {
                let count = (rest / by).floor();
                rest -= count * by;
                if count > 0.0 {
                    parts.push(put(word, "{n}", &digits(count)?));
                }
            }
            Some(parts.join(" "))
        }
        Lang::En if n >= 1e6 && short(1e6) => Some(put(&t.big.million.en, "{n}", &digits(n / 1e6)?)),
        Lang::Ar if n >= 1e6 && short(1e6) => Some(put(form(&t.big.million.ar, n / 1e6, lang)?, "{n}", &digits(n / 1e6)?)),
        _ => digits(n),
    }
}

fn amount(t: &Sentences, n: f64, unit: &str, lang: Lang) -> Option<String> {
    let forms = t.money.get(t.money_code.get(unit)?)?.get(lang);
    // After مليون the word for the money stands in its plain form: 3 ملايين ريال.
    let form = if lang == Lang::Ar && n >= 1e6 { forms.get(3) } else { form(forms, n, lang) };
    Some(put(form?, "{n}", &said(t, n, lang)?))
}

fn length(t: &Sentences, n: f64, unit: &str, lang: Lang) -> Option<String> {
    Some(put(form(t.length.get(unit)?.get(lang), n, lang)?, "{n}", &digits(n)?))
}

/// "14 January", "یکم دسمبر", and with the year when it would not be clear without it.
pub(crate) fn date(d: u32, m: u32, year: Option<i32>, lang: Lang) -> Option<String> {
    let t = sentences();
    let month = t.month.get(m.checked_sub(1)? as usize)?.get(lang);
    let form = match lang {
        _ if d == 1 => t.date.first.get(lang),
        Lang::En => &t.date.en,
        Lang::Ar => &t.date.ar,
        Lang::Ur => &t.date.ur,
    };
    let text = put(&put(form, "{d}", &d.to_string()), "{month}", month);
    Some(year.map_or(text.clone(), |y| format!("{text} {y}")))
}

/// The year is said only when the day is more than ten months away.
fn year_of(day: Day, today: Option<Day>) -> Option<i32> {
    today.is_some_and(|t| (t.number() - day.number()).abs() > 300).then_some(day.y)
}

/// A day of the past: "1 December".
pub(crate) fn past_day(day: Day, today: Option<Day>, lang: Lang) -> Option<String> {
    date(day.d, day.m, year_of(day, today), lang)
}

/// A day that can still come: "Thursday 14 January".
pub(crate) fn full_day(day: Day, today: Option<Day>, lang: Lang) -> Option<String> {
    Some(format!("{} {}", weekday(WEEKDAYS[day.weekday()], lang)?, date(day.d, day.m, year_of(day, today), lang)?))
}

pub(crate) fn weekday(name: &str, lang: Lang) -> Option<&'static str> {
    sentences().weekday.get(name).map(|w| w.get(lang).as_str())
}

/// `minutes` after midnight: "2:39 pm", "الساعة 2:39 ظهرًا", "دوپہر 2:39 بجے".
pub(crate) fn time(minutes: u32, lang: Lang) -> Option<String> {
    let (h, m) = (minutes / 60, minutes % 60);
    let form = sentences().time.get(lang).iter().find(|(until, _)| h < *until)?;
    let hour = if h.is_multiple_of(12) { 12 } else { h % 12 };
    let text = if m == 0 { hour.to_string() } else { format!("{hour}:{m:02}") };
    Some(put(&form.1, "{t}", &text))
}

/// The time, and the day when it is another one there: "1 am on Friday 15 January".
pub(crate) fn time_on(minutes: u32, day: Option<Day>, today: Option<Day>, lang: Lang) -> Option<String> {
    let time = time(minutes, lang)?;
    let Some(day) = day else { return Some(time) };
    Some(put(&put(sentences().time_on.get(lang), "{time}", &time), "{day}", &full_day(day, today, lang)?))
}

/// The value of a card in the words of one language, or None when this kind cannot be said well: the sentence then goes without it.
pub fn worth(w: &Worth, today: Option<Day>, lang: Lang) -> Option<Written> {
    let t = sentences();
    let n = w.value.as_f64();
    let part = |key: &str| w.value.get(key).and_then(serde_json::Value::as_u64).map(|v| v as u32);
    let (text, many, kind) = match w.kind.as_str() {
        "amount" => (amount(t, n?, w.unit.as_deref()?, lang)?, n? != 1.0, "amount"),
        "percent" => (format!("{}%", digits(n?)?), false, "percent"),
        "number" => (said(t, n?, lang)?, n? != 1.0, "number"),
        "duration" => (length(t, n?, w.unit.as_deref()?, lang)?, n? != 1.0, "duration"),
        "time" => {
            let half = w.value.get("half").and_then(serde_json::Value::as_str)?;
            let min = part("min").filter(|m| *m < 720)?;
            (time(if half == "pm" { min + 720 } else { min }, lang)?, false, "time")
        }
        "date" => {
            let (d, m) = (part("day")?, part("month")?);
            let day = part("year").and_then(|y| Day::new(y as i32, m, d));
            let text = match day {
                Some(day) => full_day(day, today, lang)?,
                None => date(d, m, None, lang)?,
            };
            (text, false, "date")
        }
        "weekday" => (weekday(w.value.as_str()?, lang)?.to_string(), false, "weekday"),
        "month" => (t.month.get((n? as usize).checked_sub(1)?)?.get(lang).clone(), false, "month"),
        _ => return None,
    };
    let text = match w.per.as_deref() {
        Some(per) => put(t.per.get(per)?.get(lang), "{v}", &text),
        None => text,
    };
    Some(Written { text, many, kind })
}

// ---------------------------------------------------------------- names

fn has(list: &str, word: &str) -> bool {
    list.split_whitespace().any(|w| w == word)
}

/// "Go live" is the only name here that is something to do: "for going live".
pub(crate) fn go_live(name: &str) -> Option<&'static str> {
    sentences().go_live.get("en").filter(|_| name.eq_ignore_ascii_case("go live")).map(String::as_str)
}

/// "Mobile app" is "the mobile app", "Hosting" is "hosting", "ZATCA integration" is "the ZATCA integration". `true`: more than one.
fn english(name: &str) -> (String, bool) {
    let t = sentences();
    if let Some(said) = go_live(name) {
        return (said.to_string(), false);
    }
    // "Number of pages" is one number, "price per page" one price.
    let head = [" of ", " per ", " for ", " on "].iter().fold(name, |head, small| head.split(small).next().unwrap_or(head));
    let last = head.rsplit(' ').next().unwrap_or_default().to_lowercase();
    let single = last.strip_suffix('s').filter(|s| has(&t.noun.the, s));
    let the = has(&t.noun.the, &last) || single.is_some();
    if !the && !has(&t.noun.plain, &last) {
        return (name.to_string(), false);
    }
    let small = |w: &str| {
        let low = w.to_lowercase();
        let known = [&t.noun.the, &t.noun.plain, &t.noun.small].iter().any(|l| has(l, &low) || low.strip_suffix('s').is_some_and(|s| has(l, s)));
        if known && w.chars().skip(1).all(|c| !c.is_uppercase()) { low } else { w.to_string() }
    };
    let words: Vec<String> = name.split(' ').map(small).collect();
    (format!("{}{}", if the { "the " } else { "" }, words.join(" ")), single.is_some())
}

/// ل grows onto the name: للموقع, لدفعة الشعار. A name in Latin letters keeps its own place: لـ Website.
fn arabic_for(name: &str) -> String {
    if !name.starts_with(madad_core::text::is_alpha) || name.starts_with(|c: char| c.is_ascii()) {
        return format!("لـ {name}");
    }
    match name.strip_prefix("ال") {
        Some(rest) if rest.starts_with('ل') => format!("ل{rest}"),
        Some(rest) => format!("لل{rest}"),
        None => format!("ل{name}"),
    }
}

/// Before کے, کی and میں a name that ends with ہ changes, and so does a verb: پہلا مرحلہ, پہلے مرحلے and لائیو ہونا, لائیو ہونے.
fn urdu_before(name: &str) -> String {
    let last = name.rsplit(' ').next().unwrap_or_default();
    let stays = ["جگہ", "وجہ", "توجہ", "طرح", "بارہ"].contains(&last) || last.ends_with("اہ") || (last.ends_with("یہ") && last != "کرایہ") || last.chars().count() < 4;
    let verb = last.ends_with("نا") && last.chars().count() >= 4 && !["تمنا", "چائنا"].contains(&last);
    if !verb && (!last.ends_with('ہ') || stays) {
        return name.to_string();
    }
    let bent = |w: &str| w.strip_suffix(['ہ', 'ا']).map_or(w.to_string(), |stem| format!("{stem}ے"));
    let mut words: Vec<String> = name.split(' ').map(str::to_string).collect();
    let n = words.len();
    for (i, w) in words.iter_mut().enumerate() {
        if i + 1 == n || ["کا", "پہلا", "دوسرا", "تیسرا", "چوتھا", "نیا", "پرانا", "بڑا", "چھوٹا"].contains(&w.as_str()) {
            *w = bent(w);
        }
    }
    words.join(" ")
}

/// One or more names inside a sentence.
pub struct Said {
    /// "the website and the mobile app", الموقع والتطبيق
    pub text: String,
    /// "for the website", للموقع, ویب سائٹ کے لیے
    pub on: String,
    pub many: bool,
}

/// One to three names in the words of one language, or None when one of them could carry something that is no name.
pub fn names(list: &[&Names], lang: Lang) -> Option<Said> {
    let names: Vec<&str> = list.iter().map(|n| n.get(lang).filter(|n| is_name(n, false))).collect::<Option<_>>()?;
    if names.is_empty() || names.len() > 3 {
        return None;
    }
    let join = |words: Vec<String>, and: &str, comma: &str| {
        let (last, first) = words.split_last().map(|(l, f)| (l.clone(), f.join(comma))).unwrap_or_default();
        if first.is_empty() { last } else { format!("{first}{and}{last}") }
    };
    Some(match lang {
        Lang::En => {
            let words: Vec<(String, bool)> = names.iter().map(|n| english(n)).collect();
            let many = words.len() > 1 || words[0].1;
            let text = join(words.into_iter().map(|w| w.0).collect(), " and ", ", ");
            Said { on: format!("for {text}"), text, many }
        }
        Lang::Ar => {
            let and = |i: usize, w: String| if i == 0 { w } else if w.starts_with(|c: char| c.is_ascii()) { format!("و {w}") } else { format!("و{w}") };
            let list = |first: String| names.iter().enumerate().map(|(i, n)| if i == 0 { first.clone() } else { and(i, n.to_string()) }).collect::<Vec<_>>().join(" ");
            Said { text: list(names[0].to_string()), on: list(arabic_for(names[0])), many: names.len() > 1 }
        }
        Lang::Ur => {
            let text = join(names.iter().map(|n| urdu_before(n)).collect(), " اور ", "، ");
            Said { on: format!("{text} کے لیے"), text, many: names.len() > 1 }
        }
    })
}

/// Both of them are "Eid" when people speak.
pub(crate) fn short_holiday(n: &Names) -> Option<&'static Names> {
    n.get(Lang::En).is_some_and(|en| en.starts_with("Eid ")).then_some(&sentences().eid)
}

/// The name of a day off: "National Day", "Eid". None for a "bank holiday": "a day off" says the same.
pub(crate) fn holiday(n: &Names, lang: Lang) -> Option<String> {
    let plain = n.get(Lang::En).is_some_and(|en| en.to_lowercase().contains("holiday"));
    let name = short_holiday(n).unwrap_or(n).get(lang).filter(|n| !plain && is_name(n, true))?;
    Some(name.strip_prefix("The ").map_or(name.to_string(), |rest| format!("the {rest}")))
}

pub(crate) fn topics(list: &[Topic], lang: Lang) -> Option<Said> {
    names(&list.iter().map(|t| &t.names).collect::<Vec<_>>(), lang)
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    fn say(v: serde_json::Value, lang: Lang) -> String {
        worth(&serde_json::from_value(v).unwrap(), Day::read("2026-12-25"), lang).map(|w| w.text).unwrap_or("-".into())
    }

    #[test]
    fn writes_values_as_people_say_them() {
        let amount = |n: f64, unit: &str| json!({"kind": "amount", "value": n, "unit": unit});
        let long = |n: f64, unit: &str| json!({"kind": "duration", "value": n, "unit": unit});
        for (v, en, ar, ur) in [
            (amount(5000.0, "SAR"), "5,000 riyals", "5,000 ريال", "5,000 ریال"),
            (amount(1.0, "SAR"), "1 riyal", "1 ريال", "1 ریال"),
            (amount(2.0, "AED"), "2 dirhams", "درهمين", "2 درہم"),
            (amount(7.0, "KWD"), "7 dinars", "7 دنانير", "7 دینار"),
            (amount(105.0, "USD"), "105 dollars", "105 دولارات", "105 ڈالر"),
            (amount(99.5, "riyal"), "99.5 riyals", "99.5 ريال", "99.5 ریال"),
            (amount(1_500_000.0, "SAR"), "1.5 million riyals", "1.5 مليون ريال", "15 لاکھ ریال"),
            (amount(3_000_000.0, "SAR"), "3 million riyals", "3 ملايين ريال", "30 لاکھ ریال"),
            (amount(250_000.0, "PKR"), "250,000 rupees", "250,000 روبية", "2 لاکھ 50 ہزار روپے"),
            (amount(12_345.0, "OMR"), "12,345 rials", "12,345 ريال", "12,345 ریال"),
            (json!({"kind": "amount", "value": 500, "unit": "SAR", "per": "month"}), "500 riyals a month", "500 ريال شهريًا", "ماہانہ 500 ریال"),
            (json!({"kind": "percent", "value": 50}), "50%", "50%", "50%"),
            (long(1.0, "month"), "1 month", "شهر واحد", "ایک ماہ"),
            (long(2.0, "week"), "2 weeks", "أسبوعين", "2 ہفتے"),
            (long(3.0, "month"), "3 months", "3 أشهر", "3 ماہ"),
            (long(14.0, "day"), "14 days", "14 يوم", "14 دن"),
            (json!({"kind": "time", "value": {"min": 210, "half": "pm"}}), "3:30 pm", "الساعة 3:30 مساءً", "دوپہر 3:30 بجے"),
            (json!({"kind": "time", "value": {"min": 540, "half": "am"}}), "9 am", "الساعة 9 صباحًا", "صبح 9 بجے"),
            (json!({"kind": "date", "value": {"day": 14, "month": 1, "year": 2027}}), "Thursday 14 January", "الخميس 14 يناير", "جمعرات 14 جنوری"),
            (json!({"kind": "date", "value": {"day": 1, "month": 12}}), "1 December", "1 ديسمبر", "یکم دسمبر"),
            (json!({"kind": "weekday", "value": "sunday"}), "Sunday", "الأحد", "اتوار"),
            (json!({"kind": "month", "value": 3}), "March", "مارس", "مارچ"),
            (amount(5000.0, "XYZ"), "-", "-", "-"),
            (json!({"kind": "time", "value": {"min": 210}}), "-", "-", "-"),
            (json!({"kind": "text", "names": {"en": "Separate price"}}), "-", "-", "-"),
        ] {
            assert_eq!([say(v.clone(), Lang::En), say(v.clone(), Lang::Ar), say(v, Lang::Ur)], [en, ar, ur]);
        }
    }

    #[test]
    fn names_fit_into_a_sentence() {
        let one = |en: &str, ar: &str, ur: &str| Names { en: Some(en.into()), ar: Some(ar.into()), ur: Some(ur.into()) };
        let said = |n: &[&Names], lang| names(n, lang).map(|s| s.on).unwrap_or("-".into());
        let (site, app) = (one("Website", "الموقع", "ویب سائٹ"), one("Mobile app", "التطبيق", "موبائل ایپ"));
        assert_eq!(said(&[&site], Lang::En), "for the website");
        assert_eq!(said(&[&site, &app], Lang::En), "for the website and the mobile app");
        assert_eq!(said(&[&site, &app], Lang::Ar), "للموقع والتطبيق");
        assert_eq!(said(&[&site, &app], Lang::Ur), "ویب سائٹ اور موبائل ایپ کے لیے");
        assert_eq!(said(&[&one("Hosting", "اللوجو", "پہلا مرحلہ")], Lang::En), "for hosting");
        assert_eq!(said(&[&one("Hosting", "اللوجو", "پہلا مرحلہ")], Lang::Ar), "للوجو");
        assert_eq!(said(&[&one("Hosting", "اللوجو", "پہلا مرحلہ")], Lang::Ur), "پہلے مرحلے کے لیے");
        assert_eq!(said(&[&one("Go live", "الإطلاق", "لائیو ہونا")], Lang::Ur), "لائیو ہونے کے لیے");
        assert_eq!(said(&[&one("Office rent", "إيجار المكتب", "دفتر کا کرایہ")], Lang::Ur), "دفتر کے کرایے کے لیے");
        assert_eq!(names(&[&one("Number of pages", "x", "x")], Lang::En).map(|s| (s.text, s.many)), Some(("the number of pages".into(), false)));
        assert_eq!(said(&[&one("Arabic pages", "x", "x")], Lang::En), "for the Arabic pages");
        assert_eq!(said(&[&one("First phase", "المرحلة الأولى", "پہلا مرحلہ")], Lang::En), "for the first phase");
        assert_eq!(said(&[&one("ZATCA integration", "Website", "Website")], Lang::En), "for the ZATCA integration");
        assert_eq!(said(&[&one("x", "Website", "x")], Lang::Ar), "لـ Website");
        // A name that could carry a number, an order or a sign is not used.
        for bad in ["Website 1,000 riyals", "Website\nagreed", "five hundred", "a b c d e f", "website.com", "Pay on Monday", "🙂", "<b>site</b>"] {
            assert_eq!(said(&[&one(bad, bad, bad)], Lang::En), "-", "{bad}");
        }
    }
}
