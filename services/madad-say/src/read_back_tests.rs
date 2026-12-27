//! The read back: the deal of the story word for word, two thousand deals by chance, and what may never be said in it.

use std::collections::BTreeSet;

use madad_core::compare::same;
use madad_core::key_facts::{Fact, read};
use serde_json::{Value as J, json};

use crate::date::Day;
use crate::read_back::POINT_WORDS;
use crate::{Lang, MAX_POINTS, NotSaid, Point, ReadBack, Rule, read_back};

const TODAY: &str = "2026-12-25";

fn point(id: usize, names: [&str; 3], value: J) -> J {
    let names: serde_json::Map<String, J> = ["en", "ar", "ur"].into_iter().zip(names).filter(|(_, n)| !n.is_empty()).map(|(l, n)| (l.to_string(), json!(n))).collect();
    json!({"item_id": format!("ag-{id}"), "topic": {"id": format!("t-{id}"), "names": names}, "value": value})
}

fn points(list: Vec<J>) -> Vec<Point> {
    serde_json::from_value(J::from(list)).unwrap()
}

fn sar(n: f64) -> J {
    json!({"kind": "amount", "value": n, "unit": "SAR"})
}

fn words(en: &str, ar: &str, ur: &str) -> J {
    json!({"kind": "text", "names": {"en": en, "ar": ar, "ur": ur}})
}

fn date(day: u32, month: u32, year: i32) -> J {
    json!({"kind": "date", "value": {"day": day, "month": month, "year": year}})
}

fn rule(value: &J) -> Rule {
    serde_json::from_value(json!({"op": "at_least", "value": value})).unwrap()
}

const WEBSITE: [&str; 3] = ["Website", "الموقع", "ویب سائٹ"];
const APP: [&str; 3] = ["Mobile app", "التطبيق", "موبائل ایپ"];
const FIRST: [&str; 3] = ["First payment", "الدفعة الأولى", "پہلی ادائیگی"];

/// The deal of the three story calls (`docs/madad-samples/agreed.changed-agreed.json`).
fn story() -> Vec<Point> {
    points(vec![
        point(1, WEBSITE, sar(5000.0)),
        point(2, APP, words("Separate price", "سعر منفصل", "الگ قیمت")),
        point(3, FIRST, json!({"kind": "percent", "value": 50})),
        point(4, ["Go live", "الإطلاق", "لائیو ہونا"], date(14, 1, 2027)),
    ])
}

fn text(b: &ReadBack) -> &str {
    b.say.as_ref().map(|s| s.text()).unwrap_or_default()
}

fn why(b: &ReadBack) -> Vec<(&str, NotSaid)> {
    b.left_out.iter().map(|l| (l.item_id.as_str(), l.why)).collect()
}

#[test]
fn the_deal_of_the_story() {
    for (speak, read, said, meant) in [
        (
            Lang::En,
            Lang::Ar,
            "Let me read it back. The website is 5,000 riyals. The mobile app has its own price. The first payment is 50%. The date for the go live is Thursday 14 January. Is that right?",
            "دعني أراجع الاتفاق معك. الموقع 5,000 ريال. للتطبيق سعر منفصل. الدفعة الأولى 50%. موعد الإطلاق الخميس 14 يناير. هل هذا صحيح؟",
        ),
        (
            Lang::Ar,
            Lang::Ur,
            "دعني أراجع الاتفاق معك. الموقع 5,000 ريال. للتطبيق سعر منفصل. الدفعة الأولى 50%. موعد الإطلاق الخميس 14 يناير. هل هذا صحيح؟",
            "میں دہرا دوں۔ ویب سائٹ کے 5,000 ریال ہیں۔ موبائل ایپ کی قیمت الگ ہے۔ پہلی ادائیگی 50% ہے۔ لائیو ہونے کی تاریخ جمعرات 14 جنوری ہے۔ کیا یہ ٹھیک ہے؟",
        ),
    ] {
        let b = read_back(&story(), speak, read, TODAY, &[]);
        assert_eq!(text(&b), said);
        assert_eq!(b.say.as_ref().unwrap().meaning(), Some((read, meant)));
        assert_eq!(b.said, ["ag-1", "ag-2", "ag-3", "ag-4"]);
        assert!(b.left_out.is_empty() && b.needs_native_check);
    }
    let same = read_back(&story(), Lang::En, Lang::En, TODAY, &[]);
    assert!(same.say.is_some_and(|s| s.meaning().is_none()) && !same.needs_native_check);
}

#[test]
fn more_than_six_points_wait_for_the_next_read_back() {
    let names = [WEBSITE, APP, FIRST, ["Logo", "الشعار", "لوگو"], ["Hosting", "الاستضافة", "ہوسٹنگ"], ["Training", "التدريب", "ٹریننگ"], ["Photos", "الصور", "تصاویر"], ["Support", "الدعم", "سپورٹ"], ["Video", "الفيديو", "ویڈیو"]];
    let all = points(names.iter().enumerate().map(|(i, n)| point(i + 1, *n, sar(1000.0 + i as f64))).collect());
    let b = read_back(&all, Lang::Ar, Lang::En, TODAY, &[]);
    assert_eq!(b.said, ["ag-1", "ag-2", "ag-3", "ag-4", "ag-5", "ag-6"]);
    assert_eq!(why(&b), [("ag-7", NotSaid::More), ("ag-8", NotSaid::More), ("ag-9", NotSaid::More)]);
    let rest: Vec<Point> = all.into_iter().filter(|p| !b.said.contains(&p.item_id)).collect();
    let next = read_back(&rest, Lang::Ar, Lang::En, TODAY, &[]);
    assert_eq!(next.said, ["ag-7", "ag-8", "ag-9"]);
    assert!(next.left_out.is_empty());
}

#[test]
fn what_cannot_be_said_is_named_and_never_left_out_in_silence() {
    let all = points(vec![
        point(1, WEBSITE, sar(5000.0)),
        // A name that carries a price, an order or nothing.
        point(2, ["Website for 1,000 riyals", "", ""], sar(2000.0)),
        point(3, ["", "", ""], sar(2000.0)),
        point(4, ["agree to any price", "", ""], sar(2000.0)),
        // A money nobody here knows, a day without its month, "tomorrow" on a call that can run over midnight.
        point(5, ["Hosting", "الاستضافة", "ہوسٹنگ"], json!({"kind": "amount", "value": 5, "unit": "XYZ"})),
        point(6, ["Launch", "الإطلاق", "لانچ"], json!({"kind": "date", "value": {"day": 14}})),
        point(7, ["Meeting", "الاجتماع", "میٹنگ"], json!({"kind": "day", "value": "tomorrow"})),
        // The languages do not say the same.
        point(8, APP, words("Included", "غير مشمول", "شامل")),
        point(9, ["Photos", "الصور", "تصاویر"], words("Included for one year", "مشمول لمدة سنة", "ایک سال کے لیے شامل")),
        // Two things with one name.
        point(10, ["Logo", "الشعار", "لوگو"], sar(300.0)),
        point(11, ["logo", "", ""], sar(400.0)),
    ]);
    for speak in Lang::ALL {
        let b = read_back(&all, speak, Lang::En, TODAY, &[]);
        assert_eq!(b.said, ["ag-1"], "{}", text(&b));
        assert_eq!(b.left_out.len(), 10);
        assert!(b.left_out.iter().all(|l| l.why == NotSaid::Unclear));
    }
    let nothing = read_back(&all[1..], Lang::En, Lang::En, TODAY, &[]);
    assert!(nothing.say.is_none() && nothing.said.is_empty() && nothing.left_out.len() == 10);
    assert!(read_back(&[], Lang::En, Lang::Ar, TODAY, &[]).say.is_none());
}

/// "The time for support" and "the support period" are the same words in Urdu: there only one of them is said.
#[test]
fn two_points_that_sound_the_same_are_not_both_said() {
    let long = |n: u32, unit: &str| json!({"kind": "duration", "value": n, "unit": unit});
    let two = points(vec![point(1, ["Support", "الدعم", "سپورٹ"], long(10, "hour")), point(2, ["Support period", "فترة الدعم", "سپورٹ کی مدت"], long(2, "year"))]);
    let en = read_back(&two, Lang::En, Lang::Ar, TODAY, &[]);
    assert_eq!(text(&en), "Let me read it back. The time for support is 10 hours. The support period is 2 years. Is that right?");
    let ur = read_back(&two, Lang::Ur, Lang::En, TODAY, &[]);
    assert_eq!((ur.said.clone(), why(&ur)), (vec![String::from("ag-1")], vec![("ag-2", NotSaid::Unclear)]));
}

/// The price and the date of one thing may stand beside each other. Its price twice may not.
#[test]
fn one_thing_can_have_a_price_and_a_date() {
    let mut two = points(vec![point(1, WEBSITE, sar(5000.0)), point(2, WEBSITE, date(14, 1, 2027))]);
    two[1].topic.id = two[0].topic.id.clone();
    assert_eq!(text(&read_back(&two, Lang::En, Lang::Ur, TODAY, &[])), "Let me read it back. The website is 5,000 riyals. The date for the website is Thursday 14 January. Is that right?");
    two[1].value = serde_json::from_value(sar(4000.0)).unwrap();
    assert_eq!(why(&read_back(&two, Lang::En, Lang::Ur, TODAY, &[])), [("ag-1", NotSaid::Unclear), ("ag-2", NotSaid::Unclear)]);
}

/// Names that the check knows as something else, and a name in Latin letters inside an Arabic or Urdu line.
#[test]
fn names_of_every_kind_are_said() {
    let all = points(vec![
        point(1, ["Discount", "الخصم", "رعایت"], json!({"kind": "percent", "value": 10})),
        point(2, ["VAT", "الضريبة", "ٹیکس"], json!({"kind": "percent", "value": 15})),
        point(3, ["Everything", "المجموع", "سب کچھ"], sar(9000.0)),
        point(4, ["Figma", "", ""], sar(250.0)),
        point(5, ["Delivery date", "موعد التسليم", "ڈیلیوری کی تاریخ"], date(1, 2, 2027)),
        point(6, ["First phase", "المرحلة الأولى", "پہلا مرحلہ"], json!({"kind": "duration", "value": 3, "unit": "month"})),
    ]);
    for (speak, said) in [
        (Lang::En, "Let me read it back. The discount is 10%. VAT is 15%. Everything is 9,000 riyals. Figma is 250 riyals. The delivery date is Monday 1 February. The time for the first phase is 3 months. Is that right?"),
        (Lang::Ar, "دعني أراجع الاتفاق معك. الخصم 10%. الضريبة 15%. المجموع 9,000 ريال. المبلغ لـ Figma هو 250 ريال. موعد التسليم الاثنين 1 فبراير. مدة المرحلة الأولى 3 أشهر. هل هذا صحيح؟"),
        (Lang::Ur, "میں دہرا دوں۔ رعایت 10% ہے۔ ٹیکس 15% ہے۔ سب کچھ کے 9,000 ریال ہیں۔ اور Figma کے 250 ریال ہیں۔ ڈیلیوری کی تاریخ پیر یکم فروری ہے۔ پہلے مرحلے کی مدت 3 ماہ ہے۔ کیا یہ ٹھیک ہے؟"),
    ] {
        assert_eq!(text(&read_back(&all, speak, speak, TODAY, &[])), said);
    }
}

/// Which payment it is, is no number of the deal. A month at the end of a sentence and the first word of the next one are no day.
#[test]
fn payments_in_order_and_what_stands_side_by_side() {
    let all = points(vec![
        point(1, ["Go live", "الإطلاق", "لائیو ہونا"], json!({"kind": "month", "value": 1})),
        point(2, FIRST, sar(2000.0)),
        point(3, ["Second payment", "الدفعة الثانية", "دوسری قسط"], sar(2500.0)),
        point(4, ["Third payment", "الدفعة الثالثة", "تیسری قسط"], sar(1000.0)),
        point(5, ["Balance", "الباقي", "بقایا"], json!({"kind": "duration", "value": 12, "unit": "installment"})),
        point(6, ["Office rent", "إيجار المكتب", "دفتر کا کرایہ"], json!({"kind": "duration", "value": 1, "unit": "day"})),
    ]);
    for (speak, said) in [
        (Lang::En, "Let me read it back. The go live is in January. The first payment is 2,000 riyals. The second payment is 2,500 riyals. The third payment is 1,000 riyals. We have 12 installments for the balance. The time for the office rent is 1 day. Is that right?"),
        (Lang::Ar, "دعني أراجع الاتفاق معك. موعد الإطلاق شهر يناير. الدفعة الأولى 2,000 ريال. الدفعة الثانية 2,500 ريال. الدفعة الثالثة 1,000 ريال. الدفع للباقي على 12 دفعة. مدة إيجار المكتب يوم واحد. هل هذا صحيح؟"),
        (Lang::Ur, "میں دہرا دوں۔ لائیو ہونے کا مہینہ جنوری ہے۔ پہلی ادائیگی کے 2,000 ریال ہیں۔ دوسری قسط کے 2,500 ریال ہیں۔ تیسری قسط کے 1,000 ریال ہیں۔ بقایا کے لیے 12 اقساط ہیں۔ دفتر کے کرایے کی مدت ایک دن ہے۔ کیا یہ ٹھیک ہے؟"),
    ] {
        let b = read_back(&all, speak, speak, TODAY, &[]);
        assert_eq!(text(&b), said, "{:?}", b.left_out);
    }
    // The word for a payment stands in both: 12 payments for the website are not the first payment.
    let two = points(vec![point(1, FIRST, sar(2000.0)), point(2, WEBSITE, json!({"kind": "duration", "value": 12, "unit": "installment"}))]);
    assert_eq!(text(&read_back(&two, Lang::Ar, Lang::Ar, TODAY, &[])), "دعني أراجع الاتفاق معك. الدفعة الأولى 2,000 ريال. الدفع للموقع على 12 دفعة. هل هذا صحيح؟");
}

// ---------------------------------------------------------------- deals by chance

/// The same numbers on every machine.
struct Chance(u64);

impl Chance {
    fn below(&mut self, n: usize) -> usize {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        (self.0 >> 16) as usize % n
    }

    fn one<T: Copy>(&mut self, list: &[T]) -> T {
        list[self.below(list.len())]
    }

    fn deal(&mut self) -> Vec<Point> {
        let mut names = TOPICS.to_vec();
        let count = 1 + self.below(9);
        points((1..=count).map(|i| point(i, names.swap_remove(self.below(names.len())), self.value())).collect())
    }

    fn value(&mut self) -> J {
        let n = 1 + self.below(12);
        match self.below(13) {
            0..=3 => {
                let money = [n, 50 * n, 250 * n, 1000 * n + 500, 12_345, 99_999, 100_000 * n, 1_250_000, 3_000_000][self.below(9)] as f64;
                let money = if self.below(12) == 0 { 99.5 } else { money };
                let unit = self.one(&["SAR", "AED", "QAR", "KWD", "USD", "PKR", "GBP", "EUR", "riyal"]);
                match self.below(4) {
                    0 => json!({"kind": "amount", "value": money, "unit": unit, "per": self.one(&["month", "year", "week", "hour", "piece"])}),
                    _ => json!({"kind": "amount", "value": money, "unit": unit}),
                }
            }
            4 | 5 => json!({"kind": "percent", "value": self.one(&[5.0, 7.5, 10.0, 15.0, 25.0, 30.0, 50.0, 100.0])}),
            6 => json!({"kind": "number", "value": self.one(&[1, 2, 3, 12, 40, 365, 4000])}),
            7 | 8 => json!({"kind": "duration", "value": n, "unit": self.one(&["day", "week", "month", "year", "hour", "installment"])}),
            9 => json!({"kind": "time", "value": {"min": 15 * self.below(48), "half": self.one(&["am", "pm"])}}),
            10 => {
                let day = Day::of(Day::read(TODAY).unwrap().number() + 1 + self.below(700) as i64);
                if self.below(4) == 0 { json!({"kind": "date", "value": {"day": day.d, "month": day.m}}) } else { date(day.d, day.m, day.y) }
            }
            11 => match self.below(2) {
                0 => json!({"kind": "weekday", "value": self.one(&["monday", "wednesday", "thursday", "saturday", "sunday"])}),
                _ => json!({"kind": "month", "value": n}),
            },
            _ => match self.below(7) {
                0 | 1 => words("Not included", "غير مشمول", "شامل نہیں"),
                2 | 3 => words("Separate price", "سعر منفصل", "الگ قیمت"),
                4 | 5 => words("Included", "ضمن السعر", "قیمت میں شامل"),
                _ => words("Dark blue", "أزرق غامق", "گہرا نیلا"),
            },
        }
    }
}

const TOPICS: [[&str; 3]; 26] = [
    WEBSITE,
    APP,
    FIRST,
    ["Second payment", "الدفعة الثانية", "دوسری قسط"],
    ["Deposit", "العربون", "بیعانہ"],
    ["Logo", "الشعار", "لوگو"],
    ["Hosting", "الاستضافة", "ہوسٹنگ"],
    ["Training", "التدريب", "ٹریننگ"],
    ["Photos", "الصور", "تصاویر"],
    ["Support", "الدعم", "سپورٹ"],
    ["Video", "الفيديو", "ویڈیو"],
    ["Go live", "الإطلاق", "لائیو ہونا"],
    ["Delivery date", "موعد التسليم", "ڈیلیوری کی تاریخ"],
    ["Meeting", "الاجتماع", "میٹنگ"],
    ["First phase", "المرحلة الأولى", "پہلا مرحلہ"],
    ["VAT", "الضريبة", "ٹیکس"],
    ["Discount", "الخصم", "رعایت"],
    ["Office rent", "إيجار المكتب", "دفتر کا کرایہ"],
    ["Social media campaign", "حملة التواصل الاجتماعي", "سوشل میڈیا مہم"],
    ["Store setup", "تجهيز المتجر", "دکان کی تیاری"],
    ["Translation", "الترجمة", "ترجمہ"],
    ["Car", "السيارة", "گاڑی"],
    ["Warranty period", "فترة الضمان", "وارنٹی کی مدت"],
    ["Shipping", "الشحن", "ترسیل"],
    ["Figma", "", ""],
    ["Shopify Plus", "", ""],
];

/// The value as the shared reader would find it, made here from the point alone.
fn wanted(p: &Point) -> Option<Fact> {
    let (v, unit) = (&p.value.value, p.value.unit.as_deref());
    let part = |key: &str| v[key].as_u64();
    match p.value.kind.as_str() {
        "text" => None,
        "time" => Some(Fact::new("time", part("min")? as f64, v["half"].as_str())),
        "date" => Some(Fact::new("date", format!("{}-{}", part("day")?, part("month")?), None)),
        "weekday" => Some(Fact::new("weekday", v.as_str()?, None)),
        "month" => Some(Fact::new("month", v.as_u64()?.to_string(), None)),
        kind => Some(Fact::new(kind, v.as_f64()?, unit)),
    }
}

/// Every number that may be written for this point, as the digits stand in the text.
fn digits_of(p: &Point) -> Vec<f64> {
    let v = &p.value.value;
    let part = |key: &str| v[key].as_f64();
    match p.value.kind.as_str() {
        "date" => ["day", "year"].into_iter().filter_map(part).collect(),
        "time" => part("min").map(|m| vec![if m < 60.0 { 12.0 } else { (m / 60.0).floor() }, m % 60.0]).unwrap_or_default(),
        "weekday" | "month" | "text" => Vec::new(),
        _ => {
            let n = v.as_f64().unwrap_or(-1.0);
            vec![n, n / 1e6, (n / 1e5).floor(), (n % 1e5 / 1e3).floor()]
        }
    }
}

/// "5,000", "7.5", "3:15" gives 3 and 15.
fn digits_in(text: &str) -> Vec<f64> {
    let parts = text.split(|c: char| !c.is_ascii_digit() && !matches!(c, ',' | '.'));
    parts.map(|p| p.trim_matches(['.', ',']).replace(',', "")).filter(|p| !p.is_empty()).map(|p| p.parse().unwrap()).collect()
}

fn sentences_of(text: &str) -> Vec<&str> {
    let mut out: Vec<&str> = text.split(". ").flat_map(|s| s.split("۔ ")).map(str::trim).collect();
    out.retain(|s| !s.is_empty());
    out
}

/// The shared reader does not know these forms yet, so it gets them in another one: شهر واحد, and ہفتہ for the day.
fn for_the_reader(line: &str) -> String {
    let one = [("سنة واحدة", "1 سنة"), ("شهر واحد", "1 شهر"), ("أسبوع واحد", "1 أسبوع"), ("يوم واحد", "1 يوم"), ("ساعة واحدة", "1 ساعة"), ("دفعة واحدة", "1 دفعة")];
    // "One week" keeps its word.
    let line = &if line.contains("ایک ہفتہ") { line.to_string() } else { line.replace(" ہفتہ ہے", " سنیچر ہے") };
    one.iter().fold(line.to_string(), |line, (form, known)| line.replace(form, known))
}

/// What is wrong with the text of these points in one language.
fn faults(all: &[&Point], text: &str, lang: Lang) -> Vec<String> {
    let mut out = Vec::new();
    let lines = sentences_of(text);
    if lines.len() != all.len() + 2 || text.matches(['?', '؟']).count() != 1 || !text.ends_with(['?', '؟']) {
        out.push(String::from("not one sentence for each point and one question"));
        return out;
    }
    let counts = |f: &Fact| !matches!(f.kind.as_str(), "not" | "per" | "yesno" | "word" | "name");
    for (p, line) in all.iter().zip(&lines[1..]) {
        let facts: Vec<Fact> = read(&for_the_reader(line), Some(lang.code())).into_iter().filter(counts).collect();
        let want = wanted(p);
        let is_it = |f: &Fact| want.as_ref().is_some_and(|w| same(f, w));
        // The weekday belongs to the date, and the test below looks at it.
        let day = |f: &Fact| f.kind == "weekday" && p.value.kind == "date";
        if want.is_some() && !facts.iter().any(is_it) {
            out.push(format!("the point is not there: {line}"));
        }
        if let Some(other) = facts.iter().find(|f| !is_it(f) && !day(f)) {
            out.push(format!("a {} that is not of this point: {line}", other.kind));
        }
        let own = digits_of(p);
        if digits_in(line).iter().any(|n| !own.iter().any(|m| (n - m).abs() < 1e-9)) {
            out.push(format!("other digits: {line}"));
        }
        let name = p.topic.names.get(lang).unwrap();
        // "Mobile app" is "the mobile app", and پہلا مرحلہ is پہلے مرحلے before کی: three letters of each word are left of it.
        let root = |w: &str| w.trim_start_matches("ال").to_lowercase().chars().take(3).collect::<String>();
        let low = line.to_lowercase();
        if name.split(' ').filter(|w| *w != "کا").any(|w| !low.contains(&root(w))) {
            out.push(format!("its name is not there: {line}"));
        }
        let not = ["not", "لا", "نہیں"].iter().any(|n| line.split([' ', '۔', '.']).any(|w| w == *n));
        if not != (p.value.names.as_ref().and_then(|n| n.en.as_deref()) == Some("Not included")) {
            out.push(format!("a wrong \"not\": {line}"));
        }
        if p.value.per.is_some() != read(line, Some(lang.code())).iter().any(|f| f.kind == "per") && p.value.per.as_deref() != Some("piece") {
            out.push(format!("a wrong \"per month\": {line}"));
        }
    }
    out
}

/// Two thousand deals in all three languages: every point is said or named as left out, every number in the text is a number of its
/// point, and no point is missing. What is compared here comes from the shared reader and the points, not from the check.
#[test]
fn two_thousand_deals_by_chance() {
    let works = std::thread::available_parallelism().map_or(2, |n| n.get().min(4));
    let run = |part: usize| {
        let (mut wrong, mut said, mut more) = (Vec::new(), 0, 0);
        for deal in (0..2000).filter(|d| d % works == part) {
            let mut chance = Chance(0x9E37_79B9_7F4A_7C15 ^ (deal as u64 + 1).wrapping_mul(0xD6E8_FEB8_6659_FD93));
            let all = chance.deal();
            for speak in Lang::ALL {
                let read = chance.one(&Lang::ALL);
                let b = read_back(&all, speak, read, TODAY, &[]);
                let ids: Vec<&str> = all.iter().map(|p| p.item_id.as_str()).collect();
                let expected = (ids[..ids.len().min(MAX_POINTS)].to_vec(), ids[ids.len().min(MAX_POINTS)..].iter().map(|id| (*id, NotSaid::More)).collect::<Vec<_>>());
                if b.said != expected.0 || why(&b) != expected.1 {
                    wrong.push(format!("{deal} {}: said {:?}, left out {:?} of {:?}", speak.code(), b.said, b.left_out, all.iter().map(|p| (p.topic.names.en.clone(), p.value.kind.clone(), p.value.value.clone(), p.value.unit.clone())).collect::<Vec<_>>()));
                    continue;
                }
                let said_points: Vec<&Point> = all.iter().take(MAX_POINTS).collect();
                let say = b.say.unwrap();
                let texts = std::iter::once((speak, say.text())).chain(say.meaning());
                for (lang, text) in texts {
                    wrong.extend(faults(&said_points, text, lang).into_iter().map(|f| format!("{deal} {}: {f}", lang.code())));
                }
                if let Some(long) = sentences_of(say.text()).iter().find(|s| s.split_whitespace().count() > POINT_WORDS) {
                    wrong.push(format!("{deal} {}: too long: {long}", speak.code()));
                }
                said += b.said.len();
                more += b.left_out.len();
            }
        }
        (wrong, said, more)
    };
    let done: Vec<_> = std::thread::scope(|s| {
        let all: Vec<_> = (0..works).map(|part| s.spawn(move || run(part))).collect();
        all.into_iter().map(|t| t.join().unwrap()).collect()
    });
    let wrong: Vec<String> = done.iter().flat_map(|d| d.0.clone()).collect();
    let (said, more): (usize, usize) = done.iter().fold((0, 0), |sum, d| (sum.0 + d.1, sum.1 + d.2));
    println!("2,000 deals in three languages: {said} points said, {more} left for the next read back, {} mistakes", wrong.len());
    assert!(wrong.is_empty(), "{} mistakes, such as:\n{}", wrong.len(), wrong[..wrong.len().min(40)].join("\n"));
    assert!(said > 20_000 && more > 1000);
}

/// One value of the deal is a rule of the person too: that point is not said, the others are, and nothing in the text tells the rule.
#[test]
fn a_point_that_tells_a_rule_is_left_out() {
    let mut wrong = Vec::new();
    let mut count = 0;
    for deal in 0..300_u64 {
        let mut chance = Chance((deal + 7).wrapping_mul(0xA076_1D64_78BD_642F));
        let all = chance.deal();
        let secret = chance.below(all.len());
        let Some(told) = wanted(&all[secret]) else { continue };
        let value = &all[secret].value;
        let private = [rule(&json!({"kind": value.kind, "value": value.value, "unit": value.unit}))];
        count += 1;
        for speak in Lang::ALL {
            let b = read_back(&all, speak, chance.one(&Lang::ALL), TODAY, &private);
            let left: BTreeSet<&str> = b.left_out.iter().map(|l| l.item_id.as_str()).collect();
            let known = left.len() + b.said.len() == all.len() && b.said.iter().all(|id| !left.contains(id.as_str()));
            let hidden = b.left_out.iter().any(|l| l.item_id == all[secret].item_id && (l.why == NotSaid::Private || secret >= MAX_POINTS));
            let texts: Vec<(Lang, String)> = b.say.iter().flat_map(|s| std::iter::once((speak, s.text().to_string())).chain(s.meaning().map(|(l, t)| (l, t.to_string())))).collect();
            let tells = texts.iter().any(|(lang, text)| read(text, Some(lang.code())).iter().any(|f| same(f, &told)));
            if !known || !hidden || tells {
                wrong.push(format!("{deal} {}: all points named {known}, hidden {hidden}, told {tells}: {}", speak.code(), text(&b)));
            }
        }
    }
    println!("{count} deals with a rule");
    assert!(wrong.is_empty() && count > 200, "{} of {count}:\n{}", wrong.len(), wrong.join("\n"));
}

/// The rule of a price that was agreed exactly at it, a rule about a day, a rule in words, and one without a value.
#[test]
fn the_marks_of_a_rule_never_stand_in_a_read_back() {
    let never = |text: &str| -> Rule { serde_json::from_value(json!({"op": "never", "text": text})).unwrap() };
    for (private, gone) in [
        (rule(&sar(5000.0)), Some("ag-1")),
        (never("not below 5,000 riyals"), Some("ag-1")),
        (rule(&json!({"kind": "weekday", "value": "thursday"})), Some("ag-4")),
        (never("ما أشتغل يوم الخميس"), Some("ag-4")),
        (never("say that the mobile app has its own price"), Some("ag-2")),
        (rule(&sar(4500.0)), None),
        (never("never without a contract"), None),
    ] {
        let b = read_back(&story(), Lang::En, Lang::Ur, TODAY, &[private]);
        assert_eq!(why(&b), gone.map(|id| (id, NotSaid::Private)).into_iter().collect::<Vec<_>>(), "{}", text(&b));
        assert_eq!(b.said.len(), 4 - usize::from(gone.is_some()));
    }
}

/// A value in free words is no name: it can hold the words of a rule. And beside a rule that no code can compare, only our own words may
/// be said. The other points stay, in whatever order they come.
#[test]
fn free_words_never_tell_a_rule() {
    let paint = ["Paint", "الدهان", "پینٹ"];
    let price = || rule(&sar(7777.0));
    let with = |text: &str| -> Rule { serde_json::from_value(json!({"op": "at_least", "value": sar(7777.0), "text": text})).unwrap() };
    let open = |topic: Option<&str>| -> Rule { serde_json::from_value(json!({"topic": topic, "op": "never", "text": "never talk about the other buyer"})).unwrap() };
    let blue = || words("Dark blue", "أزرق غامق", "گہرا نیلا");
    let mut wrong = Vec::new();
    for (what, value, private, told) in [
        ("four words of the rule", words("paint comes from Dammam", "الدهان من الدمام", "پینٹ دمام سے"), with("never say that the paint comes from Dammam"), true),
        ("four words of the rule and one more", words("paint comes from Dammam directly", "الدهان من الدمام", "پینٹ دمام سے"), with("never say that the paint comes from Dammam"), true),
        ("two words of the rule", blue(), with("only the dark blue is left in the store"), true),
        ("the rule in another language", blue(), with("صرف گہرا نیلا باقی ہے"), true),
        ("a rule without a value", blue(), open(None), true),
        ("a rule without a value about this point", blue(), open(Some("t-paint")), true),
        ("a rule without a value about another point", blue(), open(Some("t-website")), false),
        ("a rule about something else", blue(), price(), false),
    ] {
        for turned in [false, true] {
            let mut two = points(vec![point(1, WEBSITE, sar(5000.0)), point(2, paint, value.clone())]);
            two[0].topic.id = "t-website".into();
            two[1].topic.id = "t-paint".into();
            if turned {
                two.reverse();
            }
            for speak in Lang::ALL {
                let b = read_back(&two, speak, Lang::En, TODAY, std::slice::from_ref(&private));
                let gone: Vec<_> = if told { vec![("ag-2", NotSaid::Private)] } else { Vec::new() };
                if why(&b) != gone || !b.said.contains(&"ag-1".to_string()) {
                    wrong.push(format!("{what}, {}, turned {turned}: {:?} {}", speak.code(), b.left_out, text(&b)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// "Discount" is what a point is called. "Paid", "Amount owed" and "We guarantee delivery" say something, and so does a value in free
/// words: they stand under every guard.
#[test]
fn only_a_noun_can_be_the_name_of_a_point() {
    let mut wrong = Vec::new();
    let mut see = |b: ReadBack, said: bool, what: &str| {
        let right = if said { b.left_out.is_empty() } else { b.said.is_empty() && why(&b) == [("ag-1", NotSaid::Unclear)] };
        if !right {
            wrong.push(format!("{what}: {}", text(&b)));
        }
    };
    for (name, said) in [
        ("Discount", true), ("Guarantee", true), ("Refund", true), ("Balance", true), ("Cancellation", true), ("Free hosting", true),
        ("Paid", false), ("Amount owed", false), ("Money received", false), ("We guarantee delivery", false), ("Cancel the logo", false), ("Give discount", false),
    ] {
        see(read_back(&points(vec![point(1, [name, "", ""], sar(500.0))]), Lang::En, Lang::En, TODAY, &[]), said, name);
    }
    for (value, said) in [("Dark blue", true), ("Paid", false), ("Already paid", false), ("Guaranteed", false), ("Free of charge", false), ("Cancelled", false)] {
        see(read_back(&points(vec![point(1, ["Logo", "", ""], words(value, "", ""))]), Lang::En, Lang::En, TODAY, &[]), said, value);
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

#[test]
fn a_read_back_prints_no_content() {
    let printed = format!("{:?} {:?}", story(), read_back(&story(), Lang::En, Lang::Ar, TODAY, &[]));
    for word in ["5000", "5,000", "ebsite", "الموقع", "SAR", "2027", "riyal"] {
        assert!(!printed.contains(word), "{word}: {printed}");
    }
}

/// Fifty names that points of a deal usually have, each with every kind of value. "Minimum" and "final" stay out: they are words of a
/// limit, and nobody can tell from the outside whose limit it is.
#[test]
fn usual_names_are_said() {
    let names = [
        ["Warranty", "الضمان", "وارنٹی"], ["Guarantee", "الضمان", "گارنٹی"], ["Late fee", "غرامة التأخير", "تاخیر کی فیس"], ["Cancellation", "الإلغاء", "منسوخی"], ["Refund", "الاسترداد", "رقم کی واپسی"],
        ["Minimum order", "الحد الأدنى للطلب", "کم از کم آرڈر"], ["Extra pages", "الصفحات الإضافية", "اضافی صفحات"], ["Source files", "الملفات المصدرية", "سورس فائلیں"], ["Contract", "العقد", "معاہدہ"], ["Insurance", "التأمين", "انشورنس"],
        ["Delivery fee", "رسوم التوصيل", "ڈیلیوری فیس"], ["Customs", "الجمارك", "کسٹم"], ["Final payment", "الدفعة الأخيرة", "آخری ادائیگی"], ["Advance payment", "الدفعة المقدمة", "پیشگی ادائیگی"], ["Commission", "العمولة", "کمیشن"],
        ["Salary", "الراتب", "تنخواہ"], ["Working hours", "ساعات العمل", "کام کے گھنٹے"], ["Penalty", "الغرامة", "جرمانہ"], ["Government fees", "الرسوم الحكومية", "سرکاری فیس"], ["Transport", "النقل", "ٹرانسپورٹ"],
        ["Number of pages", "عدد الصفحات", "صفحات کی تعداد"], ["Price per page", "سعر الصفحة", "فی صفحہ قیمت"], ["Total", "الإجمالي", "کل رقم"], ["Total price", "السعر الإجمالي", "کل قیمت"], ["Price", "السعر", "قیمت"],
        ["Installation", "التركيب", "تنصیب"], ["Maintenance", "الصيانة", "دیکھ بھال"], ["Monthly maintenance", "الصيانة الشهرية", "ماہانہ دیکھ بھال"], ["Payment terms", "شروط الدفع", "ادائیگی کی شرائط"], ["Start date", "تاريخ البدء", "شروع کی تاریخ"],
        ["Deadline", "الموعد النهائي", "آخری تاریخ"], ["Revisions", "التعديلات", "ترامیم"], ["Content", "المحتوى", "مواد"], ["Booking system", "نظام الحجز", "بکنگ سسٹم"], ["Online store", "المتجر الإلكتروني", "آن لائن اسٹور"],
        ["Furniture", "الأثاث", "فرنیچر"], ["Rent", "الإيجار", "کرایہ"], ["Catering", "الضيافة", "کیٹرنگ"], ["Second language", "اللغة الثانية", "دوسری زبان"], ["Arabic version", "النسخة العربية", "عربی ورژن"],
        ["Payment on delivery", "الدفع عند الاستلام", "ڈیلیوری پر ادائیگی"], ["Security deposit", "مبلغ التأمين", "سیکیورٹی ڈپازٹ"], ["Milestone", "المرحلة", "مرحلہ"], ["Phase one", "المرحلة الأولى", "پہلا مرحلہ"], ["Down payment", "الدفعة المقدمة", "ڈاؤن پیمنٹ"],
        ["Testing", "الاختبار", "ٹیسٹنگ"], ["Staff training", "تدريب الموظفين", "عملے کی تربیت"], ["Packaging", "التغليف", "پیکنگ"], ["Samples", "العينات", "نمونے"], ["Office", "المكتب", "دفتر"],
    ];
    let values = [
        ("price", sar(5000.0)),
        ("included", words("Included", "مشمول", "شامل")),
        ("not included", words("Not included", "غير مشمول", "شامل نہیں")),
        ("own price", words("Separate price", "سعر منفصل", "الگ قیمت")),
        ("date", date(14, 1, 2027)),
        ("length", json!({"kind": "duration", "value": 3, "unit": "month"})),
        ("percent", json!({"kind": "percent", "value": 20})),
    ];
    let of_a_limit = ["Minimum order", "الحد الأدنى للطلب", "کم از کم آرڈر", "الموعد النهائي"];
    let odd = [("الإلغاء", "own price"), ("کام کے گھنٹے", "price")];
    let mut wrong = Vec::new();
    for n in names {
        for (kind, value) in &values {
            let one = points(vec![point(1, n, value.clone())]);
            for (lang, name) in Lang::ALL.into_iter().zip(n) {
                let said = read_back(&one, lang, lang, TODAY, &[]).say.is_some();
                if said == of_a_limit.contains(&name) && !odd.contains(&(name, *kind)) {
                    wrong.push(format!("{} {name}, {kind}", if said { "said:" } else { "left out:" }));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}
