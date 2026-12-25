//! A plain calendar day, without a time or a zone.

use std::fmt;

#[derive(Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Hash, Debug)]
pub struct Date {
    /// Days since 1 January 1970.
    days: i32,
}

#[derive(Clone, Copy, PartialEq, Eq, Hash, Debug)]
pub enum Weekday {
    Mon,
    Tue,
    Wed,
    Thu,
    Fri,
    Sat,
    Sun,
}

const WEEK: [Weekday; 7] = [
    Weekday::Mon,
    Weekday::Tue,
    Weekday::Wed,
    Weekday::Thu,
    Weekday::Fri,
    Weekday::Sat,
    Weekday::Sun,
];

impl Weekday {
    pub fn parse(text: &str) -> Option<Self> {
        let at = ["mon", "tue", "wed", "thu", "fri", "sat", "sun"]
            .iter()
            .position(|w| *w == text)?;
        Some(WEEK[at])
    }
}

impl Date {
    /// None for a day that does not exist, such as 30 February, and outside the years 1900 to 2199.
    pub fn new(year: i32, month: u32, day: u32) -> Option<Self> {
        if !(1900..2200).contains(&year)
            || !(1..=12).contains(&month)
            || day == 0
            || day > month_length(year, month)
        {
            return None;
        }
        // Counted from 1 March, so that the leap day is the last day of a year.
        let (y, m) = if month > 2 {
            (year, month - 3)
        } else {
            (year - 1, month + 9)
        };
        let in_year = (153 * m as i32 + 2) / 5 + day as i32 - 1;
        Some(Self {
            days: 365 * y + y / 4 - y / 100 + y / 400 + in_year - 719_468,
        })
    }

    /// Reads `2027-03-09`, and nothing else.
    pub fn parse(text: &str) -> Option<Self> {
        let b = text.as_bytes();
        if b.len() != 10 || b[4] != b'-' || b[7] != b'-' {
            return None;
        }
        let number = |part: &str| {
            part.bytes()
                .all(|c| c.is_ascii_digit())
                .then(|| part.parse::<u32>().ok())
                .flatten()
        };
        Self::new(
            number(text.get(..4)?)? as i32,
            number(text.get(5..7)?)?,
            number(text.get(8..)?)?,
        )
    }

    pub fn ymd(self) -> (i32, u32, u32) {
        let z = self.days + 719_468;
        let era = z.div_euclid(146_097);
        let doe = z.rem_euclid(146_097);
        let yoe = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
        let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
        let mp = (5 * doy + 2) / 153;
        let month = if mp < 10 { mp + 3 } else { mp - 9 };
        (
            yoe + era * 400 + i32::from(month <= 2),
            month as u32,
            (doy - (153 * mp + 2) / 5 + 1) as u32,
        )
    }

    pub fn year(self) -> i32 {
        self.ymd().0
    }

    pub fn weekday(self) -> Weekday {
        // 1 January 1970 was a Thursday.
        WEEK[(self.days + 3).rem_euclid(7) as usize]
    }

    pub fn plus(self, days: i32) -> Self {
        Self {
            days: self.days + days,
        }
    }

    pub fn since(self, other: Self) -> i32 {
        self.days - other.days
    }
}

impl fmt::Display for Date {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        let (y, m, d) = self.ymd();
        write!(f, "{y:04}-{m:02}-{d:02}")
    }
}

fn month_length(year: i32, month: u32) -> u32 {
    match month {
        2 if year % 4 == 0 && (year % 100 != 0 || year % 400 == 0) => 29,
        2 => 28,
        4 | 6 | 9 | 11 => 30,
        _ => 31,
    }
}
