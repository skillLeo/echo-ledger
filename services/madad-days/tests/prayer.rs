//! The worked-out prayer times against printed calendars, and what the table may hold.

use std::collections::{BTreeMap, BTreeSet};

use madad_days::clock::{City, Local, There, cities, city, there};
use madad_days::date::Date;
use madad_days::prayer::{About, Prayer, about};
use serde_json::Value;

const NAMES: [&str; 6] = ["fajr", "sunrise", "dhuhr", "asr", "maghrib", "isha"];

fn d(text: &str) -> Date {
    Date::parse(text).unwrap()
}

fn time(day: &str, at: &str) -> Local {
    let (h, m) = at.split_once(':').unwrap();
    Local {
        day: d(day),
        minute: h.parse::<i32>().unwrap() * 60 + m.parse::<i32>().unwrap(),
    }
}

fn minutes(a: Local, b: Local) -> i32 {
    a.day.since(b.day) * 1440 + a.minute - b.minute
}

fn of(city_id: &str, day: &str, prayer: Prayer) -> Option<About> {
    about(city(city_id).unwrap(), d(day), prayer)
}

fn printed() -> Value {
    serde_json::from_str(include_str!("official.json")).unwrap()
}

/// Qatif is not one of our cities: it stands in for the east of Saudi Arabia.
fn place(id: &str, all: &Value) -> City {
    if id != "qatif" {
        return city(id).unwrap().clone();
    }
    let mut c = city("dammam").unwrap().clone();
    c.lat = all["qatif"]["lat"].as_f64().unwrap();
    c.lon = all["qatif"]["lon"].as_f64().unwrap();
    c
}

/// Every printed time of these rows with ours: city, day, prayer, printed, worked out.
fn compared(rows: &str) -> Vec<(String, String, usize, Local, Option<About>)> {
    let all = printed();
    let mut out = Vec::new();
    for row in all[rows].as_array().unwrap() {
        let (id, day) = (row["city"].as_str().unwrap(), row["day"].as_str().unwrap());
        let c = place(id, &all);
        for (k, name) in NAMES.iter().enumerate() {
            if let Some(at) = row["times"][k].as_str() {
                let ours = about(&c, d(day), Prayer::parse(name).unwrap());
                out.push((id.to_owned(), day.to_owned(), k, time(day, at), ours));
            }
        }
    }
    out
}

#[test]
fn seven_cities_on_twelve_days_differ_by_three_minutes_at_most() {
    let mut days = BTreeMap::<String, BTreeSet<String>>::new();
    let mut not_known = 0;
    for (id, day, k, printed, ours) in compared("year") {
        days.entry(id.clone()).or_default().insert(day.clone());
        let Some(ours) = ours else {
            // Britain in summer: mosques follow no common rule for the first and the last prayer.
            assert!(id == "london" && (k == 0 || k == 5), "{id} {day} {k}");
            assert!((4..=9).contains(&d(&day).ymd().1), "{id} {day} {k}");
            not_known += 1;
            continue;
        };
        let off = [ours.from, ours.to].map(|t| minutes(printed, t).abs());
        assert!(
            off.iter().min() <= Some(&3),
            "{id} {day} {}: {off:?}",
            NAMES[k]
        );
    }
    assert_eq!(days.len(), 7);
    assert!(days.values().all(|d| d.len() == 12), "{days:?}");
    assert_eq!(not_known, 12);
}

/// The rule stands on calendars of the states themselves; London and Qatif come on top.
#[test]
fn five_of_these_calendars_are_the_states_own() {
    let table: Value = serde_json::from_str(include_str!("../data/prayer.json")).unwrap();
    let official: BTreeMap<_, _> = table["sources"]
        .as_array()
        .unwrap()
        .iter()
        .map(|s| (s["id"].as_str().unwrap(), s["official"] == true))
        .collect();
    let all = printed();
    let mut cities = BTreeSet::new();
    for row in all["year"].as_array().unwrap() {
        if official[row["source"].as_str().unwrap()] {
            cities.insert(row["city"].as_str().unwrap());
        }
    }
    let states = ["abu_dhabi", "doha", "muscat", "riyadh", "sharjah"];
    assert_eq!(cities, BTreeSet::from(states));
}

#[test]
fn single_days_of_the_other_countries() {
    let mut seen = BTreeSet::new();
    for (id, day, k, printed, ours) in compared("some") {
        let ours = ours.unwrap();
        let off = minutes(printed, ours.from).abs();
        assert!(off <= 3, "{id} {day} {}: {off}", NAMES[k]);
        seen.insert(id);
    }
    assert_eq!(seen.len(), 6);
}

#[test]
fn after_maghrib_in_both_cities() {
    let (riyadh, lahore) = (city("riyadh").unwrap(), city("lahore").unwrap());
    let here = of("riyadh", "2027-02-08", Prayer::Maghrib)
        .unwrap()
        .one()
        .unwrap();
    assert_eq!(here, time("2027-02-08", "17:45"));
    assert_eq!(
        there(riyadh, here, lahore),
        There::At(time("2027-02-08", "19:45"))
    );
}

#[test]
fn isha_waits_longer_in_a_saudi_ramadan_only() {
    let wait = |c: &str, day: &str| -> Option<i32> {
        let isha = of(c, day, Prayer::Isha)?;
        Some(minutes(isha.from, of(c, day, Prayer::Maghrib)?.from))
    };
    assert_eq!(wait("riyadh", "2027-02-07"), Some(90));
    assert_eq!(wait("riyadh", "2027-02-08"), Some(120));
    assert_eq!(wait("riyadh", "2027-03-08"), Some(120));
    assert_eq!(wait("riyadh", "2027-03-09"), Some(90));
    assert_eq!(wait("doha", "2027-02-20"), Some(90));
    // No page says what Bahrain does, and no table says when Ramadan is after 2028.
    assert_eq!(wait("manama", "2027-02-20"), None);
    assert_eq!(wait("riyadh", "2029-06-01"), None);
    assert!(of("riyadh", "2029-06-01", Prayer::Maghrib).is_some());
}

#[test]
fn one_time_only_where_mosques_agree() {
    let wide = |c: &str, day: &str, p| {
        let a = of(c, day, p).unwrap();
        (minutes(a.to, a.from), a.one().is_some())
    };
    assert_eq!(wide("dubai", "2027-06-21", Prayer::Fajr), (0, true));
    assert_eq!(wide("london", "2027-12-21", Prayer::Maghrib), (5, true));
    let (minutes, one) = wide("london", "2027-12-21", Prayer::Asr);
    assert!(minutes > 20 && !one);
    let (minutes, one) = wide("new_york", "2027-06-21", Prayer::Fajr);
    assert!(minutes > 15 && !one);
    assert_eq!(of("london", "2027-06-21", Prayer::Fajr), None);
}

#[test]
fn every_city_has_its_prayers_in_order_all_year() {
    for c in cities() {
        for n in 0..365 {
            let day = d("2027-01-01").plus(n);
            let times: Vec<_> = NAMES
                .iter()
                .filter_map(|p| about(c, day, Prayer::parse(p).unwrap()))
                .collect();
            assert!(times.len() >= 4, "{} {day}", c.id);
            assert!(
                times
                    .windows(2)
                    .all(|t| t[0].from <= t[0].to && t[0].to < t[1].from),
                "{} {day}",
                c.id
            );
        }
    }
}

#[test]
fn the_table_is_written_right() {
    let t: Value = serde_json::from_str(include_str!("../data/prayer.json")).unwrap();
    let mut ids = BTreeSet::new();
    for s in t["sources"].as_array().unwrap() {
        assert!(ids.insert(s["id"].as_str().unwrap()), "{} twice", s["id"]);
        assert!(s["official"].is_boolean() && d(s["read"].as_str().unwrap()) >= d("2026-12-25"));
        assert!(s["url"].as_str().unwrap().starts_with("https://"));
        assert!(
            ["publisher", "title", "says"]
                .iter()
                .all(|k| !s[k].as_str().unwrap().is_empty())
        );
    }
    let countries = t["countries"].as_object().unwrap();
    let ours: BTreeSet<_> = cities().iter().map(|c| c.country.as_str()).collect();
    assert_eq!(
        countries
            .keys()
            .map(String::as_str)
            .collect::<BTreeSet<_>>(),
        ours
    );
    let known = [
        "angle",
        "shadow",
        "after_sunset",
        "ramadan",
        "plus",
        "months",
    ];
    for (country, rule) in countries {
        let from = rule["sources"].as_array().unwrap();
        assert!(!from.is_empty() && from.iter().all(|s| ids.contains(s.as_str().unwrap())));
        for (k, name) in NAMES.iter().enumerate() {
            let ways = rule[name].as_array().unwrap();
            assert!((1..=2).contains(&ways.len()), "{country} {name}");
            for way in ways {
                let way = way.as_object().unwrap();
                assert!(
                    way.keys().all(|key| known.contains(&key.as_str())),
                    "{country} {name}"
                );
                let has = |key: &str| way.contains_key(key);
                match k {
                    0 => assert!(has("angle"), "{country}"),
                    3 => assert!(has("shadow"), "{country}"),
                    5 => assert!(
                        has("angle") || has("after_sunset") && has("ramadan"),
                        "{country}"
                    ),
                    _ => assert!(
                        !has("angle") && !has("shadow") && !has("after_sunset"),
                        "{country}"
                    ),
                }
            }
        }
    }
}
