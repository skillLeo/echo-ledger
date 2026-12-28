//! What the server knows about one person or project (docs/MADAD_PACK.md). Readers forgive: an unknown field is ignored, and an
//! entry with an unknown kind, or without what it needs, is not used at all.

use std::collections::{BTreeMap, HashMap};

use madad_record::record::{self, Names, Proof, Topic as Label, Worth};
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::card::Proofs;
use crate::promises::Promise;
use crate::rules::Rule;
use crate::value;
use crate::words::Phrases;

const LARGEST: usize = 256 * 1024;

/// The call pack of the open file.
pub struct Pack {
    pub(crate) version: u64,
    pub(crate) file_id: String,
    pub(crate) kind: FileKind,
    /// Which money a word means in this file: the plain name to its code. `bare` is the money of a number without a word.
    pub(crate) money: HashMap<String, String>,
    pub(crate) topics: Vec<Topic>,
    pub(crate) named: TopicWords,
    /// Only the open ones.
    pub(crate) promises: Vec<Promise>,
    /// Nobody but `rules.rs` can read them.
    pub(crate) rules: Vec<Rule>,
    left_out: usize,
}

/// Why a text is no pack for this call.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum NoPack {
    TooLarge,
    NotJson,
    /// Another main version.
    OtherVersion,
    NoFile,
}

/// Whose good a change is: what a client pays is better higher, what we pay is better lower. Of the others nobody knows.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum FileKind {
    Client,
    WePay,
    Unknown,
}

#[derive(Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub(crate) enum TopicKind {
    Price,
    Payment,
    Date,
    Scope,
    Quantity,
    Person,
    Place,
    Promise,
    Condition,
    Other,
}

pub(crate) fn topic_kind(kind: &Value) -> Option<TopicKind> {
    read(kind)
}

/// A topic of the file, or one that came up in this call.
pub(crate) struct Topic {
    pub id: String,
    pub kind: TopicKind,
    /// For a card, which needs all three languages.
    pub names: Names,
    /// Only what is really known, for the question to the model.
    pub names_as_written: BTreeMap<String, String>,
    /// The topics inside it: "everything" holds the website and the app.
    pub holds: Vec<String>,
    /// What both sides said yes to.
    pub deal: Option<Deal>,
    /// The newest value somebody only said. Nothing is ever compared with it.
    pub last: Option<Worth>,
    /// It is not part of another price.
    pub apart: Option<Apart>,
    /// The start of the line that it came up in. 0 for a topic of the file.
    pub since_ms: u64,
}

#[derive(Clone)]
pub(crate) struct Deal {
    pub value: Worth,
    pub proof: Proofs,
}

pub(crate) struct Apart {
    /// It has a price of its own. Otherwise it is only "not included".
    pub has_own_price: bool,
    pub proof: Proofs,
}

impl Topic {
    /// As it was before the call: the deal, or what somebody said last.
    pub fn value_before(&self) -> Option<&Worth> {
        self.deal.as_ref().map(|deal| &deal.value).or(self.last.as_ref())
    }

    pub fn label(&self) -> Label {
        Label { id: self.id.clone(), names: self.names.clone() }
    }

    /// A topic of this call has one name, in the language it was spoken. On a card it stands for all three.
    pub fn new(id: String, kind: TopicKind, name: &str, lang: &str, since_ms: u64) -> Self {
        let names = Names { en: name.into(), ar: name.into(), ur: name.into() };
        Topic { id, kind, names, names_as_written: BTreeMap::from([(lang.into(), name.into())]), holds: Vec::new(), deal: None, last: None, apart: None, since_ms }
    }
}

/// The words of topics, to be found in a line. Urdu keeps its آ when words are compared, so they are folded in both ways.
#[derive(Default)]
pub(crate) struct TopicWords {
    urdu: Phrases<usize>,
    other: Phrases<usize>,
}

impl TopicWords {
    pub fn put(&mut self, word: &str, topic: usize) {
        self.urdu.put(word, "ur", true, topic);
        self.other.put(word, "ar", true, topic);
    }

    pub fn of(&self, lang: &str) -> &Phrases<usize> {
        if lang == "ur" { &self.urdu } else { &self.other }
    }
}

fn read<T: DeserializeOwned>(value: &Value) -> Option<T> {
    T::deserialize(value).ok()
}

pub(crate) fn text(entry: &Value, field: &str) -> Option<String> {
    entry[field].as_str().filter(|text| !text.trim().is_empty()).map(str::to_string)
}

pub(crate) fn list(value: &Value) -> impl Iterator<Item = &Value> {
    value.as_array().into_iter().flatten()
}

pub(crate) fn proofs(value: &Value) -> Option<Proofs> {
    Proofs::new(list(value).filter_map(read::<Proof>))
}

/// A value that can be compared, or words in three languages.
pub(crate) fn worth(value: &Value) -> Option<Worth> {
    read::<Worth>(value).filter(|worth| value::of(worth).is_some() || (worth.kind == "text" && worth.names.is_some()))
}

/// All three names: a missing one takes the English one, or the only one there is.
pub(crate) fn names(value: &Value) -> Option<(Names, BTreeMap<String, String>)> {
    let written: BTreeMap<String, String> = ["en", "ar", "ur"].iter().filter_map(|lang| Some((lang.to_string(), text(value, lang)?))).collect();
    let instead = written.get("en").or_else(|| written.values().next())?;
    let name = |lang: &str| written.get(lang).unwrap_or(instead).clone();
    Some((Names { en: name("en"), ar: name("ar"), ur: name("ur") }, written))
}

fn topic(entry: &Value) -> Option<Topic> {
    let (names, names_as_written) = names(&entry["names"])?;
    let has_own_price = match entry["apart"]["how"].as_str() {
        Some("own_price") => Some(true),
        Some("not_included") => Some(false),
        _ => None,
    };
    Some(Topic {
        id: text(entry, "id")?,
        kind: topic_kind(&entry["kind"])?,
        names,
        names_as_written,
        holds: list(&entry["holds"]).filter_map(|id| Some(id.as_str()?.into())).collect(),
        // A deal without a proof that opens is no deal.
        deal: worth(&entry["deal"]["value"]).zip(proofs(&entry["deal"]["proof"])).map(|(value, proof)| Deal { value, proof }),
        last: worth(&entry["last"]["value"]),
        apart: has_own_price.zip(proofs(&entry["apart"]["proof"])).map(|(has_own_price, proof)| Apart { has_own_price, proof }),
        since_ms: 0,
    })
}

/// The entries that can be used; the others are counted.
fn usable<T>(entries: &Value, read: impl Fn(&Value) -> Option<T>, left_out: &mut usize) -> Vec<T> {
    let good: Vec<T> = list(entries).filter_map(read).collect();
    *left_out += list(entries).count() - good.len();
    good
}

impl Pack {
    pub fn read(text_of_pack: &str) -> Result<Self, NoPack> {
        if text_of_pack.len() > LARGEST {
            return Err(NoPack::TooLarge);
        }
        let pack: Value = serde_json::from_str(text_of_pack).map_err(|_| NoPack::NotJson)?;
        if pack["pack"].as_str().and_then(|version| version.split('.').next()) != Some("1") {
            return Err(NoPack::OtherVersion);
        }
        let mut left_out = 0;
        let mut topics: Vec<Topic> = Vec::new();
        let mut named = TopicWords::default();
        for entry in list(&pack["topics"]) {
            let Some(topic) = topic(entry).filter(|topic| topics.iter().all(|known| known.id != topic.id)) else {
                left_out += 1;
                continue;
            };
            for word in entry["words"].as_object().into_iter().flat_map(|by_lang| by_lang.values()).flat_map(list).filter_map(Value::as_str) {
                named.put(word, topics.len());
            }
            topics.push(topic);
        }
        let promises = usable(&pack["promises"], Promise::read, &mut left_out);
        let rules = usable(&pack["private"]["rules"], |entry| Rule::read(entry, &topics), &mut left_out);
        Ok(Pack {
            version: pack["version"].as_u64().unwrap_or_default(),
            file_id: text(&pack, "file_id").ok_or(NoPack::NoFile)?,
            kind: match pack["kind"].as_str() {
                Some("client") => FileKind::Client,
                Some("supplier" | "developer") => FileKind::WePay,
                _ => FileKind::Unknown,
            },
            money: read(&pack["money"]).unwrap_or_default(),
            topics,
            named,
            promises,
            rules,
            left_out,
        })
    }

    pub fn version(&self) -> u64 {
        self.version
    }

    pub fn file_id(&self) -> &str {
        &self.file_id
    }

    /// The topics of the file, each with its deal when there is one, for the agreement of the call.
    pub fn points(&self) -> impl Iterator<Item = (Label, Option<record::Deal>)> {
        self.topics.iter().map(|topic| {
            let deal = topic.deal.as_ref().map(|deal| record::Deal { value: deal.value.clone(), proof: deal.proof.all().to_vec() });
            (topic.label(), deal)
        })
    }

    /// How many topics, promises and rules cannot be used: not 0 is a mistake of the one who made the file, and the app says so.
    /// One number for all three, because a number of its own would tell that there are rules.
    pub fn left_out(&self) -> usize {
        self.left_out
    }
}
