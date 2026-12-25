use madad_days::date::{Date, Weekday};
use madad_days::days::{Answer, Side, State, Who, day_off, next_working_day};

fn d(text: &str) -> Date {
    Date::parse(text).unwrap()
}

fn side(country: &str, who: Who) -> Side<'_> {
    Side {
        country,
        part: None,
        who,
    }
}

fn part<'a>(country: &'a str, part: &'a str, who: Who) -> Side<'a> {
    Side {
        country,
        part: Some(part),
        who,
    }
}

/// The holiday's key, or what else the answer is.
fn told(s: Side<'_>, day: &str) -> String {
    match day_off(s, d(day)) {
        Answer::Holiday(r) => format!(
            "{}{}",
            r.day,
            if r.state == State::Expected {
                " expected"
            } else {
                ""
            }
        ),
        Answer::MaybeOff(r, doubt) => format!("{} {doubt:?}", r.day),
        other => format!("{other:?}"),
    }
}

#[test]
fn a_date_is_counted_right() {
    assert_eq!(d("1970-01-01").weekday(), Weekday::Thu);
    assert_eq!(d("2026-12-25").weekday(), Weekday::Fri);
    assert_eq!(d("2028-02-28").plus(1).to_string(), "2028-02-29");
    assert_eq!(d("2027-02-28").plus(1).to_string(), "2027-03-01");
    assert_eq!(d("2027-12-31").plus(1).to_string(), "2028-01-01");
    for wrong in [
        "2027-02-29",
        "2027-13-01",
        "2027-00-10",
        "2027-1-1",
        "27-01-01",
        "",
        "2027-01-01T",
        "２027-01-01",
        "+027-01-01",
    ] {
        assert!(Date::parse(wrong).is_none(), "{wrong}");
    }
    let mut day = d("1900-01-01");
    for _ in 0..109_570 {
        let (y, m, dd) = day.ymd();
        assert_eq!(Date::new(y, m, dd), Some(day));
        day = day.plus(1);
    }
}

#[test]
fn weekends_differ() {
    // 5 March 2027 is a Friday.
    assert_eq!(told(side("SA", Who::Private), "2027-03-05"), "Weekend");
    assert_eq!(told(side("AE", Who::Private), "2027-03-05"), "HalfDay");
    assert_eq!(
        told(part("AE", "Sharjah", Who::Government), "2027-03-05"),
        "Weekend"
    );
    assert_eq!(told(side("PK", Who::Private), "2027-03-05"), "Open");
    assert_eq!(told(side("AE", Who::Private), "2027-03-07"), "Weekend");
    assert_eq!(told(side("SA", Who::Private), "2027-04-04"), "Open");
}

#[test]
fn eid_is_expected_and_its_edges_are_in_doubt() {
    let uae = side("AE", Who::Private);
    assert_eq!(told(uae, "2027-03-08"), "eid_al_fitr MoonMayMove");
    assert_eq!(told(uae, "2027-03-09"), "eid_al_fitr expected");
    assert_eq!(told(uae, "2027-03-11"), "eid_al_fitr expected");
    assert_eq!(told(uae, "2027-03-12"), "eid_al_fitr MoonMayMove");
    // Oman has named its days for 2027, so nothing moves there.
    assert_eq!(told(side("OM", Who::Private), "2027-03-08"), "eid_al_fitr");
    assert_eq!(told(side("OM", Who::Private), "2027-03-07"), "Open");
}

#[test]
fn it_matters_who_is_asked() {
    // Kuwait's public offices took 7 January 2027 for Isra and Miraj; the labour law means the 5th.
    assert_eq!(told(side("KW", Who::Government), "2027-01-07"), "isra");
    assert_eq!(
        told(side("KW", Who::Private), "2027-01-07"),
        "isra OthersAreOff"
    );
    // A federal holiday on a Saturday: offices close on Friday, banks do not.
    assert_eq!(
        told(side("US", Who::Government), "2027-06-18"),
        "juneteenth"
    );
    assert_eq!(
        told(side("US", Who::Bank), "2027-06-18"),
        "juneteenth OthersAreOff"
    );
    // A private firm in the UK or the USA may choose, so it is never told "off".
    assert_eq!(
        told(side("US", Who::Private), "2027-11-25"),
        "thanksgiving OthersAreOff"
    );
    assert_eq!(
        told(side("GB", Who::Private), "2027-05-03"),
        "early_may OthersAreOff"
    );
    assert_eq!(told(side("GB", Who::Bank), "2027-05-03"), "early_may");
}

#[test]
fn parts_of_the_united_kingdom() {
    let easter_monday = "2027-03-29";
    assert_eq!(
        told(part("GB", "England and Wales", Who::Bank), easter_monday),
        "easter_monday"
    );
    assert_eq!(
        told(part("GB", "Scotland", Who::Bank), easter_monday),
        "Open"
    );
    assert_eq!(
        told(side("GB", Who::Bank), easter_monday),
        "easter_monday PartOfCountry"
    );
    assert_eq!(
        told(part("GB", "Northern Ireland", Who::Bank), "2027-07-12"),
        "boyne"
    );
}

#[test]
fn a_day_given_back_is_in_doubt() {
    // Bahrain's National Day 2027 is Thursday and Friday, so the Sunday may be off too.
    assert_eq!(
        told(side("BH", Who::Government), "2027-12-19"),
        "national_day GivenBack"
    );
    assert_eq!(told(side("BH", Who::Government), "2027-12-20"), "Open");
    // The UAE does not give days back, and the UK lists them.
    assert_eq!(told(side("AE", Who::Government), "2028-12-04"), "Open");
    assert_eq!(
        told(part("GB", "Scotland", Who::Bank), "2027-12-29"),
        "Open"
    );
}

#[test]
fn what_the_table_does_not_reach_is_not_known() {
    let saudi = side("SA", Who::Private);
    assert_eq!(told(saudi, "2028-12-31"), "Open");
    assert_eq!(told(saudi, "2029-01-01"), "NotKnown");
    assert_eq!(told(saudi, "2025-12-31"), "NotKnown");
    assert_eq!(told(side("PK", Who::Private), "2026-12-31"), "NotKnown");
    for unknown in ["", "XX", "sa", "Saudi Arabia"] {
        assert_eq!(
            told(side(unknown, Who::Private), "2027-06-01"),
            "NotKnown",
            "{unknown}"
        );
    }
}

#[test]
fn the_next_working_day_for_both() {
    let next = |a, b, after: &str| {
        next_working_day(&[a, b], d(after)).map(|(day, sure)| (day.to_string(), sure))
    };
    let (riyadh, lahore) = (side("SA", Who::Private), side("PK", Who::Private));
    // After Thursday: Saudi Arabia is off on Friday and Saturday, Pakistan on Saturday and Sunday.
    assert_eq!(
        next(riyadh, lahore, "2027-04-08"),
        Some(("2027-04-12".into(), true))
    );
    // Past Eid al-Fitr 2027: Saudi Arabia until Friday 12 March, then its Saturday and Pakistan's Sunday.
    let (day, sure) = next(riyadh, lahore, "2027-03-08").unwrap();
    assert_eq!(day, "2027-03-15");
    assert!(sure);
    // The Sunday before may be a day given back in Saudi Arabia: said, not hidden.
    assert_eq!(
        next(riyadh, riyadh, "2027-03-08"),
        Some(("2027-03-14".into(), false))
    );
    // The table ends on a weekend: no guess.
    assert_eq!(next(lahore, riyadh, "2028-12-29"), None);
    assert_eq!(next(riyadh, side("XX", Who::Private), "2027-04-08"), None);
    assert_eq!(next_working_day(&[], d("2027-04-08")), None);
}
