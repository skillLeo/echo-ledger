//! Days of the calendar, without a clock.

use std::fmt;

/// A day of the calendar. It does not print itself: a date can be a part of somebody's deal.
#[derive(Clone, Copy, PartialEq, Eq)]
pub struct Day {
    pub(crate) y: i32,
    pub(crate) m: u32,
    pub(crate) d: u32,
}

impl fmt::Debug for Day {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("Day")
    }
}

pub(crate) const WEEKDAYS: [&str; 7] = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"];

impl Day {
    pub(crate) fn new(y: i32, m: u32, d: u32) -> Option<Day> {
        let day = Day { y, m, d };
        ((1..=12).contains(&m) && (1..=31).contains(&d) && Day::of(day.number()) == day).then_some(day)
    }

    /// `2027-01-15`, or the day of a time such as `2026-12-01T15:12:00+03:00`: the day as it was for the one who wrote it.
    pub fn read(text: &str) -> Option<Day> {
        let day = text.get(..10)?;
        if text.len() > 10 && !text[10..].starts_with(['T', ' ']) {
            return None;
        }
        let mut parts = day.split('-');
        let mut next = |len: usize| parts.next().filter(|p| p.len() == len && p.bytes().all(|b| b.is_ascii_digit()));
        let (y, m, d) = (next(4)?, next(2)?, next(2)?);
        Day::new(y.parse().ok()?, m.parse().ok()?, d.parse().ok()?)
    }

    /// Days since 1 January 1970.
    pub(crate) fn number(self) -> i64 {
        let y = i64::from(self.y) - i64::from(self.m <= 2);
        let era = y.div_euclid(400);
        let in_era = y.rem_euclid(400);
        let in_year = (153 * ((i64::from(self.m) + 9) % 12) + 2) / 5 + i64::from(self.d) - 1;
        era * 146_097 + in_era * 365 + in_era / 4 - in_era / 100 + in_year - 719_468
    }

    pub(crate) fn of(number: i64) -> Day {
        let z = number + 719_468;
        let in_era = z.rem_euclid(146_097);
        let y = (in_era - in_era / 1_460 + in_era / 36_524 - in_era / 146_096) / 365;
        let in_year = in_era - (365 * y + y / 4 - y / 100);
        let m = (5 * in_year + 2) / 153;
        let month = if m < 10 { m + 3 } else { m - 9 };
        Day { y: (y + z.div_euclid(146_097) * 400 + i64::from(month <= 2)) as i32, m: month as u32, d: (in_year - (153 * m + 2) / 5 + 1) as u32 }
    }

    /// 0 is Monday.
    pub(crate) fn weekday(self) -> usize {
        (self.number() + 3).rem_euclid(7) as usize
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn counts_days_and_knows_weekdays() {
        assert_eq!(Day::read("1970-01-01").map(Day::number), Some(0));
        for (text, weekday) in [("2027-01-15", "friday"), ("2026-12-01", "tuesday"), ("2024-02-29", "thursday"), ("2000-03-01", "wednesday")] {
            assert_eq!(WEEKDAYS[Day::read(text).unwrap().weekday()], weekday, "{text}");
        }
        for n in (-200_000..200_000).step_by(37) {
            assert_eq!(Day::of(n).number(), n);
        }
    }

    #[test]
    fn reads_only_real_days() {
        assert_eq!(Day::read("2026-12-01T15:12:00+03:00"), Day::new(2026, 12, 1));
        for bad in ["2027-02-29", "2027-13-01", "2027-00-10", "2027-1-15", "15-01-2027", "2027-01-155", "", "2027-01", "tomorrow, ok"] {
            assert_eq!(Day::read(bad), None, "{bad}");
        }
    }
}
