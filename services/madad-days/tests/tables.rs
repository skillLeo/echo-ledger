//! No source, no row: the tables themselves.

use std::collections::BTreeSet;

use madad_days::clock::cities;
use madad_days::date::Date;
use madad_days::days::{State, covers, holidays, name};
use serde_json::Value;

const COUNTRIES: [&str; 9] = ["AE", "BH", "GB", "KW", "OM", "PK", "QA", "SA", "US"];

fn sources() -> Value {
    serde_json::from_str(include_str!("../data/sources.json")).unwrap()
}

#[test]
fn every_row_has_a_source_and_every_source_is_complete() {
    let all = sources();
    let mut ids = BTreeSet::new();
    for s in all["sources"].as_array().unwrap() {
        let id = s["id"].as_str().unwrap();
        assert!(ids.insert(id.to_owned()), "{id} stands there twice");
        for key in ["publisher", "title", "says"] {
            assert!(
                s[key].as_str().is_some_and(|t| !t.is_empty()),
                "{id} has no {key}"
            );
        }
        assert!(s["official"].is_boolean(), "{id}");
        assert!(s["url"].as_str().unwrap().starts_with("https://"), "{id}");
        assert!(Date::parse(s["read"].as_str().unwrap()).is_some(), "{id}");
    }
    let mut used = BTreeSet::new();
    for code in COUNTRIES {
        let rows = holidays(code);
        assert!(rows.len() >= 10, "{code}");
        for r in rows {
            assert!(!r.sources.is_empty(), "{code} {}: no source", r.from);
            assert!(
                r.sources.iter().all(|s| ids.contains(s)),
                "{code} {}: unknown source",
                r.from
            );
            let once: BTreeSet<_> = r.sources.iter().collect();
            assert_eq!(
                once.len(),
                r.sources.len(),
                "{code} {}: a source twice",
                r.from
            );
            used.extend(r.sources.iter().cloned());
        }
    }
    assert!(used.len() >= 20);
}

#[test]
fn every_row_is_written_right() {
    for code in COUNTRIES {
        let (first, last) = covers(code).unwrap();
        for r in holidays(code) {
            assert!(
                first <= r.from && r.from <= r.to && r.to <= last,
                "{code} {}",
                r.from
            );
            assert!(r.to.since(r.from) <= 8, "{code} {} is very long", r.from);
            assert!(!r.why.is_empty() && !r.who.is_empty(), "{code} {}", r.from);
            for who in &r.who {
                assert!(
                    ["everyone", "private", "government", "banks"].contains(&who.as_str()),
                    "{code} {who}"
                );
            }
            for language in ["en", "ar", "ur"] {
                assert!(
                    name(code, &r.day, language).is_some_and(|n| !n.is_empty()),
                    "{code} {} {language}",
                    r.day
                );
            }
        }
    }
}

#[test]
fn a_moon_day_is_never_called_fixed() {
    for code in COUNTRIES {
        for r in holidays(code) {
            if [
                "eid_al_fitr",
                "eid_al_adha",
                "arafah",
                "ashura",
                "hijri_year",
                "prophet",
                "isra",
            ]
            .contains(&r.day.as_str())
            {
                assert_ne!(r.state, State::Fixed, "{code} {} {}", r.from, r.day);
            }
        }
    }
}

#[test]
fn where_private_firms_choose_no_row_says_everyone() {
    for code in ["GB", "US", "PK"] {
        assert!(
            holidays(code)
                .iter()
                .all(|r| !r.who.iter().any(|w| w == "everyone" || w == "private")),
            "{code}"
        );
    }
}

#[test]
fn every_city_lies_in_a_country_of_the_tables() {
    assert_eq!(cities().len(), 32);
    for c in cities() {
        assert!(covers(&c.country).is_some(), "{}", c.id);
        assert!(
            !c.en.is_empty() && !c.ar.is_empty() && !c.ur.is_empty(),
            "{}",
            c.id
        );
        assert!(
            (-90.0..=90.0).contains(&c.lat) && (-180.0..=180.0).contains(&c.lon),
            "{}",
            c.id
        );
    }
}
