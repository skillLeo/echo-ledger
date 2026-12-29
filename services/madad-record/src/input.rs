//! What goes in. Everything is plain data: a test call is a file with one input in each row, and what the relay sends is
//! this JSON: `{"in": "settled", "data": {...}}`. No result carries `seq`, `at_ms`, `rev` or a new fact's `id`: those are
//! the keeper's.
//!
//! A result says which exact text it was made from. If that text has changed since, the keeper drops the result, so a
//! late answer can never put an old number back on the screen.

use serde::{Deserialize, Deserializer, Serialize};

use serde_json::{Map, Value};

use crate::json;
use crate::record::{Agreed, Card, Ear2, Fact, Looks, PackState, Say, Sentences, SentencesWhy, Shown, Side, Sound};

#[derive(Clone, Serialize, Deserialize)]
#[serde(tag = "in", content = "data", rename_all = "snake_case")]
#[allow(clippy::large_enum_variant, reason = "each one is used once and is gone, nobody keeps many of them")]
pub enum Input {
    // ---- the app
    /// Something about the call changed (section 6.4): only the fields that changed, `null` takes one away. `wall` comes with every
    /// start, pause and resume. Another `file_id` first takes away the card, the sentence and the deal of the old file.
    /// `paused`, `after` and `ended` end every line that is still being spoken.
    Call(Map<String, Value>),
    /// The names of this call, as the user writes them. Before the first words, and again when the file changes.
    Names(Vec<Name>),
    /// How the two people are spoken to, as our user has said it. When a call begins, and again when the file changes.
    SpokenTo(SpokenTo),
    /// The relay is there, is away, or came back without this call. `checks` in `call.state` follows by itself: `paused` while it
    /// is away, unless the user switched the checks off.
    Relay(Relay),

    // ---- ear 1, in the app
    /// More of the line that is being spoken: all its words so far, not only the new ones. The first one starts the line.
    Words(Words),
    /// The line is finished: ear 1 said so, or the ears cut it (section 6, "A line is cut").
    End(End),
    /// The line is taken back, also after its end.
    Gone(Gone),
    /// Ear 1 lost its connection on this side. When no words follow, the keeper ends the line itself after 2 s.
    Break(Break),
    /// Ear 1's own translation of a line that has ended already. It is dropped when ear 2 changed the words.
    OwnTranslation(OwnTranslation),

    // ---- the ears of the relay
    /// Ear 2 has answered for a finished line. The answer to `Job::SecondEar`.
    Settled(Settled),
    /// News about one fact: a try starts, it is clear, both readings stay.
    Fact(FactNews),
    /// A model's translation of a finished line. The answer to `Job::Translate`.
    Translation(Translated),
    /// Nobody could hear a line, or one fact of it, again. The answer to `Job::SecondEar` or `Job::ListenAgain` when there is
    /// no better one: nothing waits for it any longer.
    NotHeardAgain(NotHeardAgain),
    /// Nobody translates it: ear 1's own translation has to do. The other answer to `Job::Translate`.
    NotTranslated(NotTranslated),

    // ---- the checks of the relay
    /// A card that is right, new or changed (the same `id`). When it is shown is decided here: in the order 7, 1, 2, 3, 4,
    /// 6, 5, 9, 8, one at a time, at most one new one in 20 s except 7 and 1, and one that waited for 20 s is dropped. One that
    /// our user has answered never comes again: the same thing said anew needs a new `id`.
    Card(FromChecks<Card>),
    /// The checks take a card back, also while it still waits: `answered`, `expired`.
    CardGone(Away),
    /// A sentence to say, whole and checked.
    Say(FromChecks<Say>),
    SayGone(Away),
    /// Somebody can write a sentence now, or nobody can: `sentences` in `call.state`. Once they are used up they stay so until
    /// the call ends, whatever comes after that.
    Sentences(CanWrite),
    /// A model looks at the lines now, or none does: `looks` in `call.state`.
    Looks(CanLook),
    /// The first translator has no money any more in this call: `translator_used_up_ms` in `call.state`. It stays so until the relay says that
    /// it is there again.
    Translator(TranslatorIs),
    /// What the checks have of the person's file: `pack` in `call.state` never says more than this. While the relay has said nothing
    /// of it, the app's own word counts.
    Pack(HasPack),
    /// The names the relay works with in this call: the app's own and those of the person's file. The newest list counts.
    FileNames(FileNames),
    /// Which lines of our user ear 2 hears from now on (`ears.mode`). While nobody says it, what the record began with counts.
    Ears(HearsMe),
    /// Whether a model translates every finished line from now on. While nobody says it, only a line gets one whose translation is
    /// missing or does not fit.
    Translates(Translates),
    /// The deal of this call, with all its items.
    Agreed(FromDeal),

    // ---- the user, from any window
    /// Section 7. A `command_id` that was already seen counts once.
    Command(Command),
}

impl Input {
    /// Whether every word in it is one the contract knows. `Unknown` is there for those who read messages.
    pub(crate) fn is_known(&self) -> bool {
        match self {
            // The words of ear 1 come ten times a second, and the side is the only such word in them.
            Input::Words(words) => words.side != Side::Unknown,
            input => json::is_known(input),
        }
    }
}

/// One name of the call: a person, a company, a place, a product (as `madad_core::names::NameIn`).
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Name {
    pub id: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub kind: Option<String>,
    /// The way the user writes it first, then its other forms (Arabic, Urdu, English).
    pub forms: Vec<String>,
}

/// As to a woman or as to a man: Arabic and Urdu need it ("I will do it" is another word). Only our user says it, and nobody guesses it.
#[derive(Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum SpokenAs {
    Her,
    Him,
}

/// A form in a message. Left out, `null` and a word that is not known here: not said.
pub(crate) fn form<'de, D: Deserializer<'de>>(from: D) -> Result<Option<SpokenAs>, D::Error> {
    Ok(serde_json::from_value(Value::deserialize(from)?).ok())
}

/// What our user has said of themselves and of the people of one file. It stands in no message to a window: it goes along with a line that
/// is translated ([`crate::output::Translate`]), and with no line of another file.
#[derive(Clone, Default, Serialize, Deserialize)]
pub struct SpokenTo {
    #[serde(default)]
    pub file_id: Option<String>,
    #[serde(default, deserialize_with = "form")]
    pub me: Option<SpokenAs>,
    /// One, or each person of a company.
    #[serde(default)]
    pub people: Vec<Person>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Person {
    pub name: String,
    #[serde(default, deserialize_with = "form")]
    pub spoken_to_as: Option<SpokenAs>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Relay {
    On,
    /// Captions go on. Lines settle without ear 2, translations stay ear 1's own.
    Away,
    /// It is there again but does not know this call: every open doubt ends at once.
    New,
    /// Like `Away`, and our user is told why: the checks of this call are used up. It ends with `On` or `New`, not with `Away`.
    #[serde(rename = "used_up")]
    UsedUp,
    /// Like `Away`, and our user is told why: the server does not open the language of this call yet. It ends with `On` or `New` too.
    Language,
    /// Like `Language`, while nobody knows the language: it can still turn out to be an open one.
    #[serde(rename = "language_unknown")]
    LanguageUnknown,
}

impl Relay {
    /// Nobody checks a line now.
    pub fn is_away(self) -> bool {
        matches!(self, Relay::Away | Relay::UsedUp | Relay::Language | Relay::LanguageUnknown)
    }
}

#[derive(Clone, Copy, Serialize, Deserialize)]
pub struct CanWrite {
    pub state: Sentences,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub why: Option<SentencesWhy>,
}

#[derive(Clone, Copy, Serialize, Deserialize)]
pub struct TranslatorIs {
    pub state: TranslatorState,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum TranslatorState {
    /// The one that stands in for the first translator goes on alone.
    UsedUp,
    /// The first one is there again: there is more money for the languages that the two sides speak now.
    On,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, Copy, Serialize, Deserialize)]
pub struct CanLook {
    pub state: Looks,
}

#[derive(Clone, Copy, Serialize, Deserialize)]
pub struct HearsMe {
    pub mode: EarsMode,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum EarsMode {
    All,
    /// Only those with a fact, a name or an unsure word.
    Facts,
}

#[derive(Clone, Copy, Serialize, Deserialize)]
pub struct Translates {
    pub every_line: bool,
    /// How long a line waits for that model, from its end. Missing: 2 s.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub within_ms: Option<u64>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct HasPack {
    pub state: PackState,
    /// Whose file it is. Of another one than that of the call it says nothing: our user has picked another person since.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub file_id: Option<String>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct FileNames {
    /// Whose file it is. The names of another one than that of the call are dropped: our user has picked another person since.
    /// `None`: they are only the app's own.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub file_id: Option<String>,
    pub names: Vec<Name>,
}

/// `ear_line` is ear 1's own number of the line: the same in everything it says about this line, and a higher one for each new
/// line of the side. It is the only name of a line, and ear 1 alone decides where a line ends. One line of a side is open at a time.
/// Ear 1 does lose an `end` when its connection breaks, so a new line ends the open one first, with the words it has. What comes later
/// for a line that ear 1 ended is dropped. When the keeper had to end a line itself, ear 1 may still go on with it or end it: the words
/// that are really new stand in a new line, and when the first ones are others now, the whole line is written again.
#[derive(Clone, Serialize, Deserialize)]
pub struct Words {
    pub side: Side,
    pub ear_line: u64,
    /// Where the line's first word begins in the recording. The first message of the line fixes it.
    pub start_ms: u64,
    /// Where its last word so far ends in the recording. Missing: ear 1 does not know. After a break it hears kept sound, so its
    /// words can be two minutes older than the recording is.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub until_ms: Option<u64>,
    /// The words ear 1 will not change any more (`madad_core::caption_line::whole_words`).
    pub fixed: Vec<String>,
    /// Its present guess for the rest.
    #[serde(default)]
    pub moving: Vec<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub lang: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub dialect: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub speaker: Option<String>,
    /// Ear 1's own live translation of the line so far, when its engine gives one.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub translation: Option<Live>,
    /// Whose engine wrote these words: `soniox`, `assemblyai`, `elevenlabs`. Two of them with a `+` between them, when the captions went
    /// from one to the other in the middle of the line. That company is no second ear for it. Missing: the app does not know.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub ear1: Option<String>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Live {
    pub fixed: Vec<String>,
    #[serde(default)]
    pub moving: Vec<String>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct End {
    pub side: Side,
    pub ear_line: u64,
    /// Used only when no `Words` came before.
    pub start_ms: u64,
    pub end_ms: u64,
    /// All words of the line exactly as ear 1 finished them. It becomes `heard.text` and never changes.
    pub text: String,
    /// The same words in the same order, one for each word of `text`, with what ear 1 knows about them.
    #[serde(default)]
    pub words: Vec<HeardWord>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub conf: Option<f64>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub lang: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub dialect: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub speaker: Option<String>,
    /// Fewer than 3 words while the other side was loud at the same moment (section 4.1).
    #[serde(default)]
    pub echo: bool,
    /// Its stream was over in the middle of it, and no other one heard the rest: these are only the words up to there.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub cut: bool,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub sound: Option<Sound>,
    /// Ear 1's own translation of the whole line when it is there already; it may also come later as `own_translation`.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub translation: Option<String>,
    /// Whose engine wrote it, as in [`Words::ear1`]. Missing: what its `Words` said last counts.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub ear1: Option<String>,
}

/// What an engine does not say stays out, nobody makes it up. Without its times a word gets its share of the time around it.
/// Without `conf` it is neither sure nor unsure: nothing gets a red line because of it, and no price is clear by one ear.
#[derive(Clone, Serialize, Deserialize)]
pub struct HeardWord {
    pub text: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub start_ms: Option<u64>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub end_ms: Option<u64>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub conf: Option<f64>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Gone {
    pub side: Side,
    pub ear_line: u64,
    pub reason: GoneReason,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct OwnTranslation {
    pub side: Side,
    pub ear_line: u64,
    /// The words of the line that it translates, as `End` said them. When the line has others here, nobody gets it.
    pub made_from: String,
    /// The translation of the whole line.
    pub text: String,
    /// Not all of it has come in time: this is a part, and nobody knows which words of the line are missing in it.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub part: bool,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum GoneReason {
    Echo,
    Empty,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Break {
    pub side: Side,
}

/// In time (1.5 s after the end of the line) its words and facts are taken as they are. Later the words stay, and only its
/// facts count, by their `id`: until 6 s after the end a different value still opens a doubt.
#[derive(Clone, Serialize, Deserialize)]
pub struct Settled {
    pub line_id: String,
    /// The exact `heard.text` it was made from.
    pub made_from: String,
    /// The words to show from now on (`madad_core::settle`).
    pub shown: Shown,
    /// How many different engines heard the whole line.
    pub ears: u32,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub ear2: Option<Ear2>,
    /// Every fact of the line in the order of `shown.text`, `clear`, `held` or `checking`: those of `line.final` with their
    /// `id`, new ones without.
    pub facts: Vec<Fact>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct FactNews {
    pub line_id: String,
    /// The exact `shown.text` it was made from. The rest of the line may have changed since, the words of this fact not.
    pub made_from: String,
    /// The fact as it is now, its places in `made_from`; a new one without `id`.
    pub fact: Fact,
    /// The words that stand there from now on, when they change; empty: nobody said it, and a word of the line that stands in the
    /// same place stays. Not for `ask`: the keeper writes "A or B?" itself.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub words: Option<String>,
    /// 1 for the relay's own listening, one more each time our user asked for it again (`Job::ListenAgain`). News of an
    /// older round is dropped.
    pub round: u32,
    pub by: By,
    /// The ears do not agree on a word there, and their vote put a mark on it. Only a person settles such a mark, and with it the
    /// translation of the line is unsure as a whole. Missing, as in all other news and from an older relay: no such mark.
    #[serde(default, skip_serializing_if = "is_no")]
    pub vote: bool,
}

#[allow(clippy::trivially_copy_pass_by_ref, reason = "serde asks with a reference")]
fn is_no(yes: &bool) -> bool {
    !*yes
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum By {
    Ears,
    Ear2,
    ListenAgain,
    Answer,
    User,
    Tap,
}

/// Only the text: the keeper compares it with the line, with every fact and with ear 1's own translation, finds the places, asks
/// once more when something is missing, and marks what still does not fit.
#[derive(Clone, Serialize, Deserialize)]
pub struct Translated {
    pub line_id: String,
    /// The exact text it was made from: the one of the job.
    pub made_from: String,
    pub text: String,
    /// The `again` of the job: whether it is the answer of the second try. After a break the first job goes out twice, and its two
    /// answers are one opinion. Missing (an older relay): the same text as the first answer is no second one.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub again: Option<bool>,
    /// Which model wrote it. Both tries may be set to the same one, and then its two answers are one opinion. Missing (an older
    /// relay): two tries are two models.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub by: Option<String>,
    /// The `every_line` of the job.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub every_line: bool,
    /// Two models may be asked for every line at the same moment. This is the answer of the one that stands in for the other.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub stands_in: bool,
    /// The other one is still at work. Without it nothing more comes for this job.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub more: bool,
}

/// What one ear is enough for is clear, as when ear 2 is late, and the rest is `not_checked`: grey, never red, and never clear
/// by itself.
#[derive(Clone, Serialize, Deserialize)]
pub struct NotHeardAgain {
    pub line_id: String,
    /// One fact that our user wanted heard again, with the `round` of that job: it is again what it was. Without it: the line.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub fact_id: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub round: Option<u32>,
    pub why: WhyNot,
}

/// Why nobody could hear it again, in the relay's words. For the log only: a reader sees the same for each of them.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum WhyNot {
    TooOld,
    Gap,
    NotYet,
    Empty,
    TooLong,
    Busy,
    /// No engine for this language.
    NoEar,
    /// The relay has no part that does it.
    NotHere,
    #[serde(other)]
    Other,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct NotTranslated {
    pub line_id: String,
    /// The `every_line` of the job, and then also its text: the line may have other words by now, and another question.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub every_line: bool,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub made_from: Option<String>,
}

/// A card, a sentence or the deal, as in sections 6.1 to 6.3.
#[derive(Clone, Serialize, Deserialize)]
pub struct FromChecks<T> {
    /// Every line of this call it stands on (`why` and the `this_call` proofs) with the exact `shown.text` it was made from.
    pub made_from: Vec<MadeFrom>,
    pub item: T,
}

/// The deal, as in section 6.3.
#[derive(Clone, Serialize, Deserialize)]
pub struct FromDeal {
    pub made_from: Vec<MadeFrom>,
    pub item: Agreed,
    /// The ids of points that stay as they are here. The relay was not there when both sides agreed on them, or our user confirmed
    /// the yes by hand while it was away: it knows which points there are, and not what was agreed. When one of them stands in
    /// `item` too, that is what was said about it since.
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub keeps: Vec<String>,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct MadeFrom {
    pub line_id: String,
    pub text: String,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Away {
    pub id: String,
    pub reason: Reason,
}

/// Why a card or a sentence leaves (section 6).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Reason {
    Replaced,
    Closed,
    NotImportant,
    Wrong,
    Answered,
    Expired,
    FactChanged,
    LineGone,
    FileChanged,
    CallEnded,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Command {
    pub command: String,
    pub command_id: String,
    pub call: String,
    #[serde(default)]
    pub data: Map<String, Value>,
}
