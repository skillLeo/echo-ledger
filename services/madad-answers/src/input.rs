//! What goes in: the question, the call pack and what was said and agreed in this call. Fields that are not needed here are ignored,
//! an entry with another shape counts as missing. None of these types prints what it holds.

use std::collections::BTreeMap;
use std::fmt;

use madad_say::{Names, Rule, Topic, Worth};
use serde::de::DeserializeOwned;
use serde::{Deserialize, Deserializer};
use serde_json::Value as J;

use crate::about::{Contact, Thing};

/// Who said or asked something: our user, or the other side.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum By {
    Me,
    Them,
}

/// One bad entry never takes the others with it.
fn each<'de, D: Deserializer<'de>, T: DeserializeOwned>(d: D) -> Result<Vec<T>, D::Error> {
    let J::Array(list) = J::deserialize(d)? else { return Ok(Vec::new()) };
    Ok(list.into_iter().filter_map(|v| serde_json::from_value(v).ok()).collect())
}

fn maybe<'de, D: Deserializer<'de>, T: DeserializeOwned>(d: D) -> Result<Option<T>, D::Error> {
    Ok(serde_json::from_value(J::deserialize(d)?).ok())
}

/// A question. `lang` is the language of `text` (`ar-SA`, `ur-Latn`), empty when it is not known.
#[derive(Clone, Copy)]
pub struct Question<'a> {
    /// `Me`: our user typed it and nobody else hears the answer.
    pub by: By,
    pub text: &'a str,
    pub lang: &'a str,
    /// The first look's answer for a spoken line. Without one a spoken line gets no answer.
    pub look: Option<&'a Look>,
}

/// The first look at a line (docs/MADAD_PACK.md, 4). A model wrote it, so it only points: nothing of it is ever shown.
#[derive(Clone, Default, Deserialize)]
pub struct Look {
    #[serde(default)]
    pub act: String,
    #[serde(default, rename = "use")]
    pub time: String,
    #[serde(default, deserialize_with = "each")]
    pub new_topics: Vec<J>,
    #[serde(default)]
    pub asks_me: bool,
    #[serde(default)]
    pub answer_from: String,
}

/// Everything that is known when the question comes. `today` is the day where our user is, `2026-12-25`.
#[derive(Clone, Copy)]
pub struct Known<'a> {
    pub pack: Option<&'a Pack>,
    pub call: &'a Call,
    pub today: &'a str,
}

/// What this call holds so far, oldest first.
#[derive(Clone, Default, Deserialize)]
pub struct Call {
    /// The checks' `Said`, each with its line as a proof entry.
    #[serde(default, deserialize_with = "each")]
    pub said: Vec<Said>,
    /// `items` of the deal of this call (docs/MADAD_CONTRACT.md, 6.3).
    #[serde(default, deserialize_with = "each")]
    pub agreed: Vec<Item>,
    /// The ids of the topics that a line before this question put inside the price: `includes` of the first look at it. Nobody knows
    /// which side gave them away, so nothing is told about them any more: not that they are apart, and no older price.
    #[serde(default, deserialize_with = "each")]
    pub includes: Vec<String>,
}

/// `Said` of the checks as it stands (services/madad-checks/src/said.rs), with `proof` and `tax` beside it: the caller adds them.
#[derive(Clone, Deserialize)]
pub struct Said {
    #[serde(default, deserialize_with = "maybe")]
    pub line_id: Option<String>,
    /// Missing when one microphone heard everybody: then it can be our side.
    #[serde(default, deserialize_with = "maybe")]
    pub side: Option<By>,
    pub topic: Topic,
    pub value: Worth,
    /// What its line did with the value: `act` of the first look at it. Only an `offer` can be told. "Four thousand is too little for
    /// us" has a value too, so without this word nobody knows what was said, and the answer is "I am not sure".
    #[serde(default, deserialize_with = "maybe")]
    pub act: Option<String>,
    /// It was a question. "Is it 4,000?" says nothing, but whatever its side said before is not its last word any more.
    #[serde(default)]
    pub asked: bool,
    /// As in a deal. For a tax word of the line that does not stand in the quote.
    #[serde(default)]
    pub tax: J,
    #[serde(default, deserialize_with = "each")]
    pub proof: Vec<J>,
}

#[derive(Clone, Deserialize)]
pub struct Item {
    pub topic: Topic,
    #[serde(default, deserialize_with = "maybe")]
    pub deal: Option<Deal>,
    #[serde(default, deserialize_with = "maybe")]
    pub offer: Option<Offer>,
}

/// What one side says now. It is never told, but it can end an older deal.
#[derive(Clone, Deserialize)]
pub struct Offer {
    pub value: Worth,
    #[serde(default, deserialize_with = "maybe")]
    pub by: Option<By>,
    /// `proposed`, or how far the read back of our user has come: `read_back`, `yes_me`, `yes_them`.
    #[serde(default)]
    pub state: String,
    #[serde(default, deserialize_with = "each")]
    pub proof: Vec<J>,
}

/// What both sides said yes to. In the deal of this call it can be an old one: only the proof tells (`Deal::of_this_call`).
#[derive(Clone, Deserialize)]
pub struct Deal {
    pub value: Worth,
    /// `plus` or `included` when a tax was named with it. Whatever stands here, the value is not told: the bare number would be
    /// another price. So a word or a shape that is not known counts too.
    #[serde(default)]
    pub tax: J,
    #[serde(default, deserialize_with = "maybe")]
    pub at: Option<String>,
    #[serde(default, deserialize_with = "each")]
    pub proof: Vec<J>,
}

/// The newest word about a value that is not the deal.
#[derive(Clone, Deserialize)]
pub struct Last {
    /// Missing when it was called off without a number, and when nobody has looked at what was read: then the proof is missing too.
    #[serde(default, deserialize_with = "maybe")]
    pub value: Option<Worth>,
    /// As in a deal.
    #[serde(default)]
    pub tax: J,
    /// Missing for a document, and for a call when nobody knows who spoke: only the proof tells which.
    #[serde(default, deserialize_with = "maybe")]
    pub by: Option<By>,
    /// `said`, `offered`, `accepted`, `agreed` (it is not sure enough to be the deal) or `cancelled`. Only `offered` can be told as the
    /// words of one side: what was only `said` can be a price they refused, and what they `accepted` was the price of the other side.
    #[serde(default = "said")]
    pub status: String,
    /// It was said as "about": such a value is not told.
    #[serde(default)]
    pub soft: bool,
    #[serde(default, deserialize_with = "maybe")]
    pub at: Option<String>,
    #[serde(default, deserialize_with = "each")]
    pub proof: Vec<J>,
}

fn said() -> String {
    "said".to_string()
}

/// It is not part of another price.
#[derive(Clone, Deserialize)]
pub struct Apart {
    pub how: String,
    #[serde(default, deserialize_with = "each")]
    pub proof: Vec<J>,
}

#[derive(Clone, Deserialize)]
pub struct PackTopic {
    pub id: String,
    /// `price`, `payment`, `date` and others: only a share of a payment is an answer to "how much".
    #[serde(default, deserialize_with = "maybe")]
    pub kind: Option<String>,
    #[serde(default)]
    pub names: Names,
    #[serde(default)]
    pub words: BTreeMap<String, Vec<String>>,
    /// The ids of the topics inside it: "everything" holds the website and the app.
    #[serde(default, deserialize_with = "each")]
    pub holds: Vec<String>,
    #[serde(default, deserialize_with = "maybe")]
    pub deal: Option<Deal>,
    #[serde(default, deserialize_with = "maybe")]
    pub last: Option<Last>,
    #[serde(default, deserialize_with = "maybe")]
    pub apart: Option<Apart>,
}

#[derive(Clone, Deserialize)]
pub struct Promise {
    pub id: String,
    pub by: By,
    pub what: Names,
    pub due: String,
    #[serde(default, deserialize_with = "each")]
    pub proof: Vec<J>,
}

#[derive(Clone, Default, Deserialize)]
pub struct Private {
    #[serde(default, deserialize_with = "each")]
    pub rules: Vec<Rule>,
}

/// Somebody or something with a name in the file, for the ears.
#[derive(Deserialize)]
pub(crate) struct Named {
    #[serde(flatten)]
    pub names: Names,
    #[serde(default)]
    pub kind: String,
    /// Since pack 1.2: a contact of the file. Missing for everybody else, and in an older pack.
    #[serde(default)]
    pub contact: bool,
}

#[derive(Deserialize)]
struct File {
    pack: String,
    #[serde(default, deserialize_with = "maybe")]
    kind: Option<String>,
    #[serde(default, deserialize_with = "each")]
    topics: Vec<PackTopic>,
    #[serde(default, deserialize_with = "each")]
    promises: Vec<Promise>,
    #[serde(default, deserialize_with = "each")]
    names: Vec<Named>,
    #[serde(default)]
    private: Private,
}

/// The call pack, version 1. Everything a question needs again and again is made ready once, when it is read.
#[derive(Clone)]
pub struct Pack {
    /// The file is about one person, so "they" is the other side of this call. A project or a team can hold calls with a client and
    /// with a supplier: "you said 800" could go to somebody who never said it. A kind that is missing or not known counts as such a file.
    pub(crate) one_person: bool,
    pub(crate) topics: Vec<PackTopic>,
    pub(crate) promises: Vec<Promise>,
    /// The other side of this call by name, when the file tells who that is. Only in a file about one person: in a project "they" can
    /// be somebody else.
    pub(crate) contact: Option<Contact>,
    /// What a question can be about: each topic, then each promise.
    pub(crate) things: Vec<(Topic, Thing)>,
    /// Goes into the check of a sentence and nowhere else.
    pub(crate) private: Private,
}

impl Pack {
    /// None for another main version: the rules of that one are not known here.
    pub fn read(pack: J) -> Option<Pack> {
        let f = serde_json::from_value::<File>(pack).ok().filter(|f| f.pack.split('.').next() == Some("1"))?;
        let topics = f.topics.iter().map(|t| (Topic { id: t.id.clone(), names: t.names.clone() }, Thing::new(&t.names, t.words.values().flatten())));
        let promises = f.promises.iter().map(|p| (Topic { id: p.id.clone(), names: p.what.clone() }, Thing::new(&p.what, std::iter::empty())));
        let things = topics.chain(promises).collect();
        let one_person = matches!(f.kind.as_deref(), Some("client" | "supplier" | "developer" | "interview"));
        let contact = Contact::of(&f.names).filter(|_| one_person);
        Some(Pack { one_person, contact, things, topics: f.topics, promises: f.promises, private: f.private })
    }
}

impl Deal {
    /// Made in this call. The deal of this call also carries what the file has for a point (docs/MADAD_CONTRACT.md, 6.3): that one was
    /// made in another call, with its own day and its own tax. A yes that only our user wrote down (`user`) counts beside a line.
    pub(crate) fn of_this_call(&self) -> bool {
        let kind = |p: &J, k: &str| p.get("kind").and_then(J::as_str) == Some(k);
        self.proof.iter().any(|p| kind(p, "this_call")) && self.proof.iter().all(|p| kind(p, "this_call") || kind(p, "user"))
    }
}

impl Offer {
    /// Only their own word: our user has neither named it nor read it out.
    pub(crate) fn is_theirs(&self) -> bool {
        self.by == Some(By::Them) && self.state == "proposed"
    }
}

/// The same value, whatever it was said for. "The fifteenth of January" is the same day with its year and without it.
pub(crate) fn same(a: &Worth, b: &Worth) -> bool {
    let number = |w: &Worth| w.value.as_f64();
    let part = |w: &Worth, key: &str| w.value.get(key).and_then(J::as_i64);
    let day = |key: &str| part(a, key).is_some() && part(a, key) == part(b, key);
    let value = match a.kind.as_str() {
        "date" => day("day") && day("month") && part(a, "year").zip(part(b, "year")).is_none_or(|(a, b)| a == b),
        _ => number(a).map_or(a.value == b.value, |n| number(b) == Some(n)),
    };
    value && a.kind == b.kind && a.unit == b.unit && a.per == b.per
}

/// Another value for the same question: a price beside a price, a day beside a day. "In three weeks" is no other price, but it can be
/// another day. A kind that is not known here can be anything.
pub(crate) fn another(a: &Worth, b: &Worth) -> bool {
    let sort = |w: &Worth| match w.kind.as_str() {
        "amount" | "percent" | "number" => "price",
        "date" | "weekday" | "month" => "day",
        "duration" => "length",
        "time" => "hour",
        _ => "",
    };
    let (x, y) = (sort(a), sort(b));
    (x == y || x.is_empty() || y.is_empty() || matches!((x, y), ("day", "length") | ("length", "day"))) && !same(a, b)
}

/// Something that opens, plays or can be read, with its words. A rule of the person is no proof for an answer.
pub(crate) fn opens(proof: &[J]) -> bool {
    let text = |p: &J, key: &str| p.get(key).and_then(J::as_str).is_some_and(|t| !t.trim().is_empty());
    let good = |p: &J| match p.get("kind").and_then(J::as_str) {
        Some("this_call" | "call" | "voice_note" | "document") => text(p, "quote"),
        Some("user") => text(p, "text"),
        _ => false,
    };
    !proof.is_empty() && proof.iter().all(good)
}

/// A document. The pack does not say who has seen it: it can be a supplier's offer or a cost sheet of our user.
pub(crate) fn paper(proof: &J) -> bool {
    proof.get("kind").and_then(J::as_str) == Some("document")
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
prints_no_content!(Look, Call, Said, Item, Offer, Deal, Last, Apart, PackTopic, Promise, Private, Pack);

impl fmt::Debug for Question<'_> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("Question")
    }
}

impl fmt::Debug for Known<'_> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("Known")
    }
}
