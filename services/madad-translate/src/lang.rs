//! The four languages of the tables.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum Lang {
    En,
    Ar,
    Ur,
    /// Urdu in Latin letters.
    UrLatn,
}

pub(crate) const LANGS: [Lang; 4] = [Lang::En, Lang::Ar, Lang::Ur, Lang::UrLatn];

impl Lang {
    /// "en-US" is "en". `None`: a language without a table.
    pub fn of(tag: &str) -> Option<Self> {
        if tag.eq_ignore_ascii_case("ur-Latn") {
            return Some(Self::UrLatn);
        }
        let first = tag.split(['-', '_']).next().unwrap_or_default();
        LANGS.into_iter().find(|lang| lang.tag().eq_ignore_ascii_case(first))
    }

    pub fn tag(self) -> &'static str {
        match self {
            Self::En => "en",
            Self::Ar => "ar",
            Self::Ur => "ur",
            Self::UrLatn => "ur-Latn",
        }
    }
}
