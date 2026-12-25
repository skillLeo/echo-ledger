//! Which day a line means. The rows of `data/said_cases.json` are shared with the server's `SaidDayTest.php`; each expected
//! day was worked out on a calendar. A new mistake becomes a new row first.

use madad_core::key_facts;
use madad_days::date::Date;
use madad_days::said::{Answer, Found, Said, Span, When, fact, last_moment, when};
use serde_json::{Value, json};

fn day(text: &str) -> Date {
    Date::parse(text).unwrap_or_else(|| panic!("{text} is no day"))
}

/// The line as the reader of key facts reads it.
fn read(text: &str, lang: &str, on: &str, country: Option<&str>) -> Answer {
    let facts: Vec<Found> = key_facts::read(text, Some(lang))
        .into_iter()
        .map(|f| Found {
            doubtful: !f.also.is_empty()
                || (!f.two_meanings.is_empty() && f.value.as_str() != Some("kal")),
            value: f
                .value
                .as_str()
                .map(Value::from)
                .or(f.value.num().map(Value::from))
                .unwrap_or_default(),
            kind: f.kind,
            unit: f.unit,
            text: f.text,
            start: f.start.try_into().expect("a place in the line"),
            end: f.end.try_into().expect("a place in the line"),
            soft: f.soft,
        })
        .collect();
    let said = Said {
        text,
        lang,
        facts: &facts,
        which_day: key_facts::which_day(text, Some(lang)),
    };
    when(&said, day(on), country)
}

/// An answer in the form of a row.
fn row(answer: &Answer) -> Value {
    let span = |s: Span| json!([s.from.to_string(), s.to.to_string()]);
    let (is, days) = match answer.when {
        When::Day(d) => ("day", vec![span(Span { from: d, to: d })]),
        When::Days(from, to) => ("days", vec![span(Span { from, to })]),
        When::Either(one, other) => ("either", vec![span(one), span(other)]),
        When::Unclear => ("unclear", vec![]),
    };
    let last = last_moment(answer).map(|d| d.to_string());
    json!([is, days, answer.expected, answer.open, answer.past, last])
}

fn table(text: &str) -> Value {
    serde_json::from_str(text).expect("a table")
}

#[test]
fn every_line_of_the_shared_list_gives_its_day() {
    let cases = table(include_str!("../data/said_cases.json"));
    let mut wrong = Vec::new();
    let mut lines = std::collections::HashMap::new();
    for r in cases["rows"].as_array().expect("rows") {
        let want = json!([
            r["is"],
            r["days"],
            r["expected"],
            r["open"],
            r["past"],
            r["last"]
        ]);
        for (lang, texts) in r["say"].as_object().expect("say") {
            for text in texts.as_array().expect("lines") {
                let text = text.as_str().expect("a line");
                *lines.entry(lang.clone()).or_insert(0) += 1;
                let on = r["on"].as_str().expect("on");
                let got = row(&read(text, lang, on, r["country"].as_str()));
                if got != want {
                    wrong.push(format!(
                        "{} {lang} {text}: wanted {want}, got {got}",
                        r["id"]
                    ));
                }
            }
        }
    }
    assert!(
        wrong.is_empty(),
        "{} lines:\n{}",
        wrong.len(),
        wrong.join("\n")
    );
    for lang in ["en", "ar", "ur", "ur-Latn"] {
        assert!(lines[lang] >= 60, "{lang}: {} lines", lines[lang]);
    }
}

#[test]
fn a_kept_fact_gives_its_last_day() {
    let rows = [
        ("date", json!({"day": 15}), None, "2026-12-01", "2026-12-15"),
        (
            "date",
            json!({"day": 15, "month": 1}),
            None,
            "2026-12-01",
            "2027-01-15",
        ),
        (
            "date",
            json!({"day": 15, "month": 1, "year": 2028}),
            None,
            "2026-12-01",
            "2028-01-15",
        ),
        (
            "date",
            json!({"day": 15, "month": "ramadan"}),
            None,
            "2027-01-10",
            "2027-02-23",
        ),
        (
            "date",
            json!({"day": 30, "month": "ramadan"}),
            None,
            "2027-01-10",
            "",
        ),
        (
            "date",
            json!({"day": 30, "month": 2}),
            None,
            "2026-12-01",
            "",
        ),
        (
            "date",
            json!("29-2"),
            Some("2028"),
            "2026-12-01",
            "2028-02-29",
        ),
        ("weekday", json!("friday"), None, "2026-12-01", "2026-12-04"),
        ("weekday", json!("friday"), None, "2026-12-04", ""),
        ("day", json!("tomorrow"), None, "2026-12-31", "2027-01-01"),
        ("day", json!("kal"), None, "2026-12-31", ""),
        ("day", json!("next week"), None, "2026-12-01", "2026-12-12"),
        ("day", json!("next month"), None, "2028-01-31", "2028-02-29"),
        ("month", json!(12), None, "2026-12-01", "2026-12-31"),
        (
            "event",
            json!("eid"),
            Some("before"),
            "2027-02-10",
            "2027-03-09",
        ),
        ("event", json!("eid"), Some("after"), "2027-02-10", ""),
        ("duration", json!(2), Some("week"), "2026-12-01", ""),
        ("amount", json!(5000), Some("SAR"), "2026-12-01", ""),
    ];
    for (kind, value, unit, on, last) in rows {
        let got = last_moment(&fact(kind, &value, unit, day(on), Some("sa")));
        assert_eq!(
            got.map(|d| d.to_string()).unwrap_or_default(),
            last,
            "{kind} {value} {unit:?} on {on}"
        );
    }
}

/// The Eid rows, the weekends and Ramadan stand in the nine tables and in `prayer.json`; this table repeats them for the
/// server, which has no copy of those.
#[test]
fn the_feasts_and_weekends_are_those_of_the_nine_tables() {
    let said = table(include_str!("../data/said_days.json"));
    let countries = [
        table(include_str!("../data/days/AE.json")),
        table(include_str!("../data/days/BH.json")),
        table(include_str!("../data/days/GB.json")),
        table(include_str!("../data/days/KW.json")),
        table(include_str!("../data/days/OM.json")),
        table(include_str!("../data/days/PK.json")),
        table(include_str!("../data/days/QA.json")),
        table(include_str!("../data/days/SA.json")),
        table(include_str!("../data/days/US.json")),
    ];
    // First and last day off of a feast, over everybody who has it off.
    let around = |tables: &[&Value], event: &str, year: &str| {
        let rows: Vec<&Value> = tables
            .iter()
            .flat_map(|t| t["rows"].as_array().expect("rows"))
            .filter(|r| r["day"] == event && r["from"].as_str().expect("from").starts_with(year))
            .collect();
        let days = |key: &str| {
            rows.iter()
                .map(|r| day(r[key].as_str().expect("a day")))
                .collect::<Vec<_>>()
        };
        Some((
            days("from").into_iter().min()?,
            days("to").into_iter().max()?,
        ))
    };
    let mut seen = 0;
    for (code, rows) in said["events"].as_object().expect("events") {
        if code == "says" || code == "ramadan" {
            continue;
        }
        let of: Vec<&Value> = countries
            .iter()
            .filter(|t| code == "other" || t["country"] == **code)
            .collect();
        for r in rows.as_array().expect("rows") {
            let (event, from) = (
                r["event"].as_str().expect("event"),
                r["from"].as_str().expect("from"),
            );
            let to = r["to"].as_str().expect("to");
            assert_eq!(
                around(&of, event, &from[..4]),
                Some((day(from), day(to))),
                "{code} {event} {from}"
            );
            assert!(
                day(from) <= day(r["day"].as_str().expect("day"))
                    && day(r["day"].as_str().expect("day")) <= day(to)
            );
            seen += 1;
        }
    }
    assert!(seen >= 38, "{seen} rows");

    let prayer = table(include_str!("../data/prayer.json"));
    let months: Vec<Value> = said["events"]["ramadan"]
        .as_array()
        .expect("ramadan")
        .iter()
        .map(|r| json!([r["from"], r["to"]]))
        .collect();
    let all = prayer["ramadan"]["months"].as_array().expect("months");
    assert_eq!(&months[..], &all[all.len() - months.len()..]);
    for r in said["events"]["other"].as_array().expect("other") {
        if r["event"] == "eid_al_fitr" {
            // The feast is the day after Ramadan.
            assert!(
                months
                    .iter()
                    .any(|m| day(m[1].as_str().expect("to")).plus(1)
                        == day(r["day"].as_str().expect("day")))
            );
        }
    }

    for t in &countries {
        let code = t["country"].as_str().expect("country");
        let usual = t["weekend"]
            .as_array()
            .expect("weekend")
            .iter()
            .find(|w| w.get("where").is_none());
        let days = usual.expect("a weekend")["days"].as_array().expect("days");
        assert_eq!(
            json!([days[0], days.len(), 0]),
            said["weekends"][code],
            "{code}"
        );
    }
}
