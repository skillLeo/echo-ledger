use madad_days::clock::{Local, There, city, there};
use madad_days::date::Date;

fn at(day: &str, hour: i32, minute: i32) -> Local {
    Local {
        day: Date::parse(day).unwrap(),
        minute: hour * 60 + minute,
    }
}

fn show(from: &str, when: Local, to: &str) -> String {
    let text = |l: Local| format!("{} {:02}:{:02}", l.day, l.minute / 60, l.minute % 60);
    match there(city(from).unwrap(), when, city(to).unwrap()) {
        There::At(l) => text(l),
        There::Twice(a, b) => format!("{} or {}", text(a), text(b)),
        There::Never => "never".into(),
    }
}

#[test]
fn two_cities() {
    assert_eq!(
        show("riyadh", at("2027-03-02", 17, 45), "lahore"),
        "2027-03-02 19:45"
    );
    assert_eq!(
        show("lahore", at("2027-03-03", 1, 0), "riyadh"),
        "2027-03-02 23:00"
    );
    assert_eq!(
        show("riyadh", at("2027-01-05", 10, 0), "london"),
        "2027-01-05 07:00"
    );
    assert_eq!(
        show("riyadh", at("2027-07-05", 10, 0), "london"),
        "2027-07-05 08:00"
    );
    assert_eq!(
        show("new_york", at("2027-12-31", 20, 0), "dubai"),
        "2028-01-01 05:00"
    );
    assert_eq!(
        show("phoenix", at("2027-07-05", 9, 0), "denver"),
        "2027-07-05 10:00"
    );
    assert_eq!(
        show("phoenix", at("2027-01-05", 9, 0), "denver"),
        "2027-01-05 09:00"
    );
}

#[test]
fn the_nights_when_the_clock_changes() {
    // London: 28 March and 31 October 2027 at 01:00 UTC.
    assert_eq!(
        show("london", at("2027-03-28", 0, 59), "riyadh"),
        "2027-03-28 03:59"
    );
    assert_eq!(show("london", at("2027-03-28", 1, 30), "riyadh"), "never");
    assert_eq!(
        show("london", at("2027-03-28", 2, 0), "riyadh"),
        "2027-03-28 04:00"
    );
    assert_eq!(
        show("london", at("2027-10-31", 1, 30), "riyadh"),
        "2027-10-31 03:30 or 2027-10-31 04:30"
    );
    assert_eq!(
        show("london", at("2027-10-31", 2, 0), "riyadh"),
        "2027-10-31 05:00"
    );
    // New York: 14 March and 7 November 2027 at 02:00 on the wall.
    assert_eq!(
        show("new_york", at("2027-03-14", 1, 59), "riyadh"),
        "2027-03-14 09:59"
    );
    assert_eq!(show("new_york", at("2027-03-14", 2, 30), "riyadh"), "never");
    assert_eq!(
        show("new_york", at("2027-03-14", 3, 0), "riyadh"),
        "2027-03-14 10:00"
    );
    assert_eq!(
        show("new_york", at("2027-11-07", 1, 30), "riyadh"),
        "2027-11-07 08:30 or 2027-11-07 09:30"
    );
    // Two weeks in March the USA has summer time and the UK has not.
    assert_eq!(
        show("new_york", at("2027-03-20", 9, 0), "london"),
        "2027-03-20 13:00"
    );
    assert_eq!(
        show("new_york", at("2027-04-20", 9, 0), "london"),
        "2027-04-20 14:00"
    );
}
