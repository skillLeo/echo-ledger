//! No source, no row: the tables themselves.

use std::collections::BTreeSet;

use madad_days::clock::cities;
use madad_days::date::Date;
use madad_days::days::{Side, State, Who, covers, day_off, holidays, name, source};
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

/// A card shows where it stands, so there is no day off without it.
#[test]
fn every_day_off_says_where_it_stands() {
    let parts = |code: &str| {
        let of_country = cities().iter().filter(|c| c.country == code);
        let known: BTreeSet<_> = of_country.filter_map(|c| c.part.as_deref()).collect();
        std::iter::once(None)
            .chain(known.into_iter().map(Some))
            .collect::<Vec<_>>()
    };
    for country in COUNTRIES {
        let (first, last) = covers(country).unwrap();
        for part in parts(country) {
            for who in [Who::Private, Who::Bank] {
                let side = Side { country, part, who };
                for day in (0..=last.since(first)).map(|away| first.plus(away)) {
                    let is_off = day_off(side, day).is_off();
                    assert_eq!(source(side, day).is_some(), is_off, "{side:?} {day}");
                }
            }
        }
    }
    let of = |country, part, day| {
        let who = Who::Private;
        source(Side { country, part, who }, Date::parse(day).unwrap())
    };
    let weekend = Some("Unicode CLDR, days of the weekend".to_owned());
    assert_eq!(of("SA", None, "2027-01-15"), weekend);
    assert_eq!(of("AE", Some("Dubai"), "2027-01-16"), weekend);
    let sharjah = "The Official Platform of the UAE Government, Working hours in the public sector";
    assert_eq!(
        of("AE", Some("Sharjah"), "2027-01-15").as_deref(),
        Some(sharjah)
    );
    let founding = of("SA", None, "2027-02-22").unwrap();
    assert!(
        founding.starts_with("Ministry of Human Resources"),
        "{founding}"
    );
    assert_eq!(of("SA", None, "2027-01-14"), None);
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

/// The words are read in no fixed order, so a phrase under two names would mean one thing here and another on the server.
#[test]
fn no_phrase_of_the_days_stands_under_two_names() {
    let said: Value = serde_json::from_str(include_str!("../data/said_days.json")).unwrap();
    let fold = |text: &str| {
        let marks = |c: &char| !matches!(c, '\u{0640}' | '\u{064B}'..='\u{065F}' | '\u{0670}');
        let letter = |c: char| match said["letters"][c.to_string().as_str()].as_str() {
            Some(other) => other.to_owned(),
            None => c.to_string(),
        };
        let small = text.to_lowercase();
        small.chars().filter(marks).map(letter).collect::<String>()
    };
    for (lang, words) in said["words"].as_object().unwrap() {
        let mut names = std::collections::BTreeMap::new();
        for (name, phrases) in words.as_object().unwrap() {
            for phrase in phrases.as_array().unwrap() {
                let phrase = fold(phrase.as_str().unwrap());
                let before = names.insert(phrase.clone(), name);
                assert!(
                    before.is_none_or(|b| b == name),
                    "{lang} {phrase}: {before:?} and {name}"
                );
            }
        }
        assert!(names.len() >= 60, "{lang}: {} phrases", names.len());
    }
}
