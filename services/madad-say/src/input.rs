//! What goes in: a card of the call record with its values and topics, and the person's own rules of the call pack. Fields that are
//! not needed here are ignored; a field with another shape counts as missing. None of these types prints what it holds.

use std::fmt;
use std::sync::OnceLock;

use serde::de::DeserializeOwned;
use serde::{Deserialize, Deserializer};
use serde_json::{Map, Value as J};

use crate::check::{reads_a_day, said_in};
use crate::date::Day;
use crate::rule::names_day;
use crate::typed_day;
use crate::value::{Kind, What};
use crate::view::{Word, words_of};

/// The languages that have ready sentences and word lists.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Lang {
    En,
    Ar,
    Ur,
}

impl Lang {
    pub const ALL: [Lang; 3] = [Lang::En, Lang::Ar, Lang::Ur];

    /// `ar`, `ar-SA`, `en_GB`. None for every other language, and for Arabic or Urdu in Latin letters (`ur-Latn`).
    pub fn of(code: &str) -> Option<Lang> {
        let code = code.to_ascii_lowercase();
        let mut parts = code.split(['-', '_']);
        let lang = match parts.next() {
            Some("en") => Lang::En,
            Some("ar") => Lang::Ar,
            Some("ur") => Lang::Ur,
            _ => return None,
        };
        (lang == Lang::En || !parts.any(|p| p == "latn")).then_some(lang)
    }

    pub fn code(self) -> &'static str {
        match self {
            Lang::En => "en",
            Lang::Ar => "ar",
            Lang::Ur => "ur",
        }
    }
}

fn lenient<'de, D: Deserializer<'de>, T: DeserializeOwned>(d: D) -> Result<Option<T>, D::Error> {
    Ok(serde_json::from_value(J::deserialize(d)?).ok())
}

/// One name in the three languages.
#[derive(Clone, Default, Deserialize)]
pub struct Names {
    #[serde(default, deserialize_with = "lenient")]
    pub en: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub ar: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub ur: Option<String>,
}

impl Names {
    /// The name in this language, otherwise the English one, otherwise the only one there is.
    pub fn get(&self, lang: Lang) -> Option<&str> {
        let own = match lang {
            Lang::En => &self.en,
            Lang::Ar => &self.ar,
            Lang::Ur => &self.ur,
        };
        [own, &self.en, &self.ar, &self.ur].into_iter().flatten().map(|n| n.trim()).find(|n| !n.is_empty())
    }

    pub(crate) fn all(&self) -> impl Iterator<Item = &str> {
        [&self.en, &self.ar, &self.ur].into_iter().flatten().map(|n| n.trim()).filter(|n| !n.is_empty())
    }
}

/// What a price, a date or a promise is about.
#[derive(Clone, Deserialize)]
pub struct Topic {
    pub id: String,
    #[serde(default)]
    pub names: Names,
}

/// A value: `{"kind": "amount", "value": 5000, "unit": "SAR", "per": "month"}`.
#[derive(Clone, Deserialize)]
pub struct Worth {
    pub kind: String,
    #[serde(default)]
    pub value: J,
    #[serde(default, deserialize_with = "lenient")]
    pub unit: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub per: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub names: Option<Names>,
}

/// One entry of the proof of a card.
#[derive(Clone, Deserialize)]
pub struct Proof {
    pub kind: String,
    #[serde(default, deserialize_with = "lenient")]
    pub said_by: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub at: Option<String>,
}

/// The line a card stands on.
#[derive(Clone, Deserialize)]
pub struct Why {
    #[serde(default)]
    pub line_id: String,
}

/// A card as the call record carries it.
#[derive(Clone, Deserialize)]
pub struct Card {
    pub check: u8,
    #[serde(default, deserialize_with = "lenient")]
    pub topic: Option<Topic>,
    #[serde(default)]
    pub vars: Map<String, J>,
    #[serde(default)]
    pub proof: Vec<Proof>,
    #[serde(default, deserialize_with = "lenient")]
    pub why: Option<Why>,
    #[serde(default)]
    pub private: bool,
}

/// One entry of `private.rules` of the call pack. It goes into [`crate::check`] and nowhere else.
///
/// Its `topic` is compared by its id only. A rule about a topic that holds others ("everything" holds the website) must come in once
/// for each of them, or without a topic.
#[derive(Clone, Deserialize)]
pub struct Rule {
    #[serde(default, deserialize_with = "lenient")]
    pub topic: Option<String>,
    /// What the person says it is about: price, payment, date, quantity, …
    #[serde(default, deserialize_with = "lenient")]
    pub kind: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub op: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub value: Option<Worth>,
    #[serde(default, deserialize_with = "lenient")]
    pub text: Option<String>,
    /// Its texts, cut into words once for each language, and the values in them: every sentence of a call is compared with them.
    #[serde(skip)]
    words: [OnceLock<Vec<Vec<Word>>>; 3],
    #[serde(skip)]
    said: OnceLock<Vec<What>>,
    /// Its words speak of a day.
    #[serde(skip)]
    has_day: OnceLock<bool>,
}

macro_rules! prints_no_content {
    ($($t:ident),*) => {$(
        impl fmt::Debug for $t {
            fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
                f.write_str(stringify!($t))
            }
        }
    )*};
}
prints_no_content!(Names, Topic, Worth, Proof, Why, Card, Rule);

impl Rule {
    /// Every text of the rule: the person's own words, and those of a value that is a text or has a name.
    fn texts(&self) -> impl Iterator<Item = &str> {
        let value = self.value.as_ref();
        let names = value.and_then(|v| v.names.as_ref()).into_iter().flat_map(Names::all);
        self.text.as_deref().into_iter().chain(value.and_then(|v| v.value.as_str())).chain(names)
    }

    /// Their words, cut by the same function as those of a sentence.
    pub(crate) fn words(&self, lang: Lang) -> &[Vec<Word>] {
        self.words[lang as usize].get_or_init(|| self.texts().map(|text| words_of(text, lang)).collect())
    }

    /// Whether it is about a day: by its value, by a day or a length of time in its words, or by its words as people type them.
    pub(crate) fn is_about_a_day(&self, today: Option<Day>) -> bool {
        let value = self.value.as_ref().and_then(|value| What::of(value, today));
        let has_day = || self.said().iter().any(names_day) || self.texts().any(|text| typed_day::is_about_a_day(text) || reads_a_day(text));
        // "Never on the 18" and "at least 3 wks" come in as a bare number. Only a quantity is surely no day. An hour has the kind of a date.
        let is_bare = matches!(value, Some(What::Count { kind: Kind::Number, .. })) && self.kind.as_deref() != Some("quantity");
        let is_date = self.kind.as_deref() == Some("date") && !matches!(value, Some(What::Clock { .. }));
        is_bare || is_date || value.is_some_and(|value| names_day(&value)) || *self.has_day.get_or_init(has_day)
    }

    /// The numbers, days and times in them. Many rules have no other value: "never on a Friday".
    pub(crate) fn said(&self) -> &[What] {
        self.said.get_or_init(|| self.texts().flat_map(said_in).collect())
    }
}

/// When the deal was made, as far as its proof tells it.
pub(crate) enum When {
    ThisCall,
    On(Day),
}

impl Card {
    /// A card about the person's own rule is only for our user's eyes, and no sentence may come from it.
    pub fn is_private(&self) -> bool {
        self.private || self.check == 6 || self.proof.iter().any(|p| p.kind == "rule")
    }

    fn var<T: DeserializeOwned>(&self, key: &str) -> Option<T> {
        self.vars.get(key).and_then(|v| serde_json::from_value(v.clone()).ok())
    }

    pub(crate) fn worth(&self, key: &str) -> Option<Worth> {
        self.var(key)
    }

    pub(crate) fn names(&self, key: &str) -> Option<Names> {
        self.var::<Names>(key).filter(|n| n.all().next().is_some())
    }

    pub(crate) fn text(&self, key: &str) -> Option<&str> {
        self.vars.get(key).and_then(J::as_str)
    }

    pub(crate) fn day(&self, key: &str) -> Option<Day> {
        self.text(key).and_then(Day::read)
    }

    fn topics(&self, key: &str) -> Vec<Topic> {
        self.vars.get(key).and_then(J::as_array).into_iter().flatten().filter_map(|t| serde_json::from_value(t.clone()).ok()).collect()
    }

    /// The topics the deal was made for.
    pub(crate) fn agreed_topics(&self) -> Vec<Topic> {
        let named = self.topics("agreed_for");
        if named.is_empty() { self.topic.clone().into_iter().collect() } else { named }
    }

    /// The topics they speak of now.
    pub(crate) fn now_topics(&self) -> Vec<Topic> {
        let named = self.topics("now_for");
        if named.is_empty() { self.topic.clone().into_iter().collect() } else { named }
    }

    /// What they put into the price now and the deal does not hold.
    pub(crate) fn extra_topics(&self) -> Vec<Topic> {
        let agreed = self.agreed_topics();
        self.now_topics().into_iter().filter(|t| agreed.iter().all(|a| a.id != t.id)).collect()
    }

    /// Our own user can say a wrong number too. Then nobody may hear "you said 4,000".
    pub(crate) fn said_by_us(&self) -> bool {
        self.why.as_ref().is_some_and(|w| w.line_id.starts_with("me-"))
    }

    /// Only a call or a voice note tells when something was agreed. A paper says what was offered.
    pub(crate) fn deal_when(&self) -> Option<When> {
        let first = self.proof.first()?;
        match first.kind.as_str() {
            "this_call" => Some(When::ThisCall),
            "call" | "voice_note" => first.at.as_deref().and_then(Day::read).map(When::On),
            _ => None,
        }
    }

    /// The part that has its own price or is not included.
    pub(crate) fn part(&self) -> Option<Topic> {
        self.var("part")
    }

    /// Eid and every other holiday that follows the moon or is not announced yet.
    pub(crate) fn expected(&self) -> bool {
        self.vars.get("expected").and_then(J::as_bool) == Some(true)
    }

    /// The week of the day, Monday to Sunday. `true`: at least one of the two sides does not work.
    pub(crate) fn week(&self) -> Vec<(Day, bool)> {
        let day = |d: &J| Some((Day::read(d.get("date")?.as_str()?)?, d.get("off")?.as_bool()?));
        self.vars.get("days").and_then(J::as_array).into_iter().flatten().filter_map(day).collect()
    }

    /// `17:20` of our user (`me`) or of the other side (`them`), as minutes after midnight, and the day there.
    pub(crate) fn clock(&self, side: &str) -> Option<(u32, Option<Day>, Option<&str>)> {
        let c = self.vars.get("clock")?.get(side)?;
        let (h, m) = c.get("time")?.as_str()?.split_once(':')?;
        let (h, m): (u32, u32) = (h.parse().ok()?, m.get(..2)?.parse().ok()?);
        (h < 24 && m < 60).then(|| (h * 60 + m, c.get("date").and_then(J::as_str).and_then(Day::read), c.get("city").and_then(J::as_str)))
    }
}
