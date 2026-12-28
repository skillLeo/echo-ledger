//! The first look: a small model points at things, it never writes a number (docs/MADAD_PACK.md, section 4). Here stands what it
//! is asked, and how its answer is checked before anybody uses it.

use std::collections::{BTreeMap, HashSet};
use std::fmt;
use std::hash::{DefaultHasher, Hash, Hasher};

use madad_core::key_facts::said_numbers;
use madad_core::text::{is_mark, tokens};
use madad_record::record::{Side, Worth};
use serde::Serialize;
use serde_json::{Map, Value};

use crate::known::Known;
use crate::line::Seen;
use crate::pack::{Topic, TopicKind, topic_kind};
use crate::words::{self, List, Phrases};

/// Which question an answer belongs to: these words of this line, asked while this file was open.
#[derive(Clone, PartialEq, Eq, Hash)]
pub struct LookId {
    pub line_id: String,
    /// The hash of the text and the values of the facts that stand in the question.
    pub words: u64,
    /// The number of the file choice, `Checks::pick`.
    pub pick: u32,
    /// Asked once more, because the pack of the file came after the line: the first time the model knew no topic of the file.
    pub again: bool,
    /// The hash of the wishes in it, and of what had been said behind them by then. Our line can be asked about once more, see `Checks::ask_again`.
    pub wishes: u64,
}

/// The hash comes from what somebody said, so it is not printed.
impl fmt::Debug for LookId {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("LookId").field("line_id", &self.line_id).field("pick", &self.pick).finish_non_exhaustive()
    }
}

/// The answer of the model as it came: any JSON. Nothing of it is used before it was compared with the question.
pub struct Look(Value);

impl Look {
    pub fn new(answer: Value) -> Self {
        Look(answer)
    }
}

/// How far the first look at a line is.
pub(crate) enum Looked {
    NotAsked,
    Waiting,
    /// The line has waited long enough and goes the way without the model. Its answer may still come.
    Slow,
    /// It does not come, or too late: the way without the model.
    Late,
    /// It does not fit the question: this line stays quiet.
    Lies,
    /// It fits. Its new topics get their ids when the words of the line are settled.
    ///
    /// Most lines are never asked about, so what is known of the others stands outside of the line.
    Fits(Box<Fitting>),
    Answer(Box<Answer>),
}

impl Looked {
    /// The same line with other facts beside those that the answer points at, so these have moved: `to` says where each of them stands now.
    pub fn move_facts(&mut self, to: impl Fn(usize) -> Option<usize>) {
        let answer = match self {
            Looked::Fits(fitting) => &mut fitting.answer,
            Looked::Answer(answer) => answer,
            _ => return,
        };
        answer.facts.retain_mut(|pointed| to(pointed.fact).map(|now| pointed.fact = now).is_some());
        answer.facts.sort_by_key(|pointed| pointed.fact);
        // The ids come from outside. Each fact is pointed at once.
        answer.facts.dedup_by_key(|pointed| pointed.fact);
    }
}

// ---- the question

/// The data part of the question. Never anything private, never the name of the file.
///
/// It is written in two parts. The first one is long and stays word for word the same as long as the file is open, so a model
/// can keep it (its prompt cache). What the call has changed stands in the second one.
pub struct LookQuestion {
    file: FilePart,
    call: CallPart,
    /// The lines right before those of the call: only for a question in pieces.
    older: Vec<AskedLine>,
}

/// The first part alone, before anybody has asked anything.
pub(crate) fn file_part(known: &Known) -> String {
    written(&FilePart { topics: topics_of_file(known) })
}

fn topics_of_file(known: &Known) -> Vec<AskedTopic> {
    let of_file = |topic: &Topic| AskedTopic { id: topic.id.clone(), kind: topic.kind, names: topic.names_as_written.clone(), value: topic.value_before().cloned() };
    known.topics_of_file().iter().map(of_file).collect()
}

impl LookQuestion {
    /// Everything that may be kept: the topics of the file, each with its value from before the call. As JSON.
    pub fn file(&self) -> String {
        written(&self.file)
    }

    /// What comes behind it: what is new in this call, the lines before, and the line that is asked about. As JSON.
    pub fn call(&self) -> String {
        written(&self.call)
    }

    /// The same as [`Self::call`] with the lines in front, so that a model can keep them too: pieces that are one JSON text together.
    /// The first one has no line in it, then comes one for each line, and the last one is all that is new. What stands before the last
    /// one stands letter for letter in front of the next question as well, as long as no line in it changes. For that the oldest
    /// lines go in one step, [`LINES_BEFORE`] of them, and until then there are more than in [`Self::call`].
    pub fn call_in_pieces(&self) -> Vec<String> {
        let CallPart { in_this_call, lines, line, wishes } = &self.call;
        let lines = self.older.iter().chain(lines).enumerate().map(|(at, line)| if at == 0 { written(line) } else { format!(",{}", written(line)) });
        let new = written(&WithoutLines { in_this_call, line, wishes });
        let new = format!("],{}", new.strip_prefix('{').unwrap_or_default());
        std::iter::once(r#"{"lines":["#.to_owned()).chain(lines).chain([new]).collect()
    }
}

fn written(part: &impl Serialize) -> String {
    serde_json::to_string(part).unwrap_or_default()
}

#[derive(Serialize)]
struct FilePart {
    topics: Vec<AskedTopic>,
}

#[derive(Serialize)]
struct CallPart {
    in_this_call: Vec<NewInCall>,
    /// The lines before it, the oldest first.
    lines: Vec<AskedLine>,
    line: NewLine,
    /// What they asked for a moment ago, when the line is ours.
    #[serde(skip_serializing_if = "Vec::is_empty")]
    wishes: Vec<AskedWish>,
}

#[derive(Serialize)]
struct WithoutLines<'a> {
    in_this_call: &'a [NewInCall],
    line: &'a NewLine,
    #[serde(skip_serializing_if = "<[AskedWish]>::is_empty")]
    wishes: &'a [AskedWish],
}

#[derive(Serialize)]
struct AskedTopic {
    id: String,
    kind: TopicKind,
    names: BTreeMap<String, String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    value: Option<Worth>,
}

/// Another value for a topic of the file, or a topic that came up in this call: then with its kind and its name.
#[derive(Serialize)]
struct NewInCall {
    id: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    kind: Option<TopicKind>,
    #[serde(skip_serializing_if = "Option::is_none")]
    names: Option<BTreeMap<String, String>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    value: Option<Worth>,
}

#[derive(Serialize)]
struct AskedLine {
    side: Side,
    text: String,
}

#[derive(Serialize)]
struct NewLine {
    side: Side,
    lang: String,
    text: String,
    facts: Vec<AskedFact>,
}

#[derive(Serialize)]
struct AskedFact {
    f: String,
    kind: String,
    text: String,
}

#[derive(Serialize)]
struct AskedWish {
    w: String,
    text: String,
}

/// A value that they asked for a moment ago, as it stood when our line behind it was asked about. The first look says whether our line
/// agrees to this very one: that it is a yes to something was not enough, because people ask for two things at once.
#[derive(Clone)]
pub(crate) struct Wish {
    pub fact_id: String,
    /// The [`hash_of`] its value. Their line may be heard again and say something else: then nobody has agreed to that.
    pub value: u64,
    pub text: String,
    /// What had been said from its line until ours by then, as a hash: all that the answer has seen.
    pub since: u64,
    /// The first look has read our line as a yes to it.
    pub is_agreed: bool,
}

impl Wish {
    /// The same number, and nothing else stands behind it.
    pub fn is_same(&self, other: &Wish) -> bool {
        (&self.fact_id, self.value, self.since) == (&other.fact_id, other.value, other.since)
    }
}

/// So many wishes are kept for one line of ours: twice as many as one question holds.
const MOST_KEPT: usize = 2 * MOST_WISHES;

/// What our line may be a yes to. The line can be asked about once more because of it, when more is known of what stands before it. Then only this
/// changes: everything else in the answer belongs to the words of the line, and they are the same.
#[derive(Default)]
pub(crate) struct OurYes {
    /// Every wish that the first look was given with this line, each once, as it stood the last time.
    pub wishes: Vec<Wish>,
    /// So many at the end of them are in the newest question.
    in_question: usize,
    /// They are asked about, and the line itself has been read before.
    pub is_asked_again: bool,
}

impl OurYes {
    pub fn in_question(&self) -> &[Wish] {
        &self.wishes[self.wishes.len() - self.in_question..]
    }

    /// `now`: all that the line may be a yes to by now. The question holds those of them that nobody has answered for as they stand. `is_open`: the
    /// last question has no answer yet, and this one stands in its place.
    pub fn ask(&mut self, now: Vec<Wish>, is_open: bool) {
        if is_open {
            self.wishes.truncate(self.wishes.len() - self.in_question);
        }
        // Those of now last: none of them is forgotten, or it would be asked about again and again.
        self.wishes.sort_by_key(|old| now.iter().any(|wish| wish.is_same(old)));
        let question: Vec<Wish> = now.into_iter().filter(|wish| !self.wishes.iter().any(|old| old.is_same(wish))).collect();
        self.wishes.retain(|old| !question.iter().any(|wish| wish.fact_id == old.fact_id));
        self.wishes.drain(..(self.wishes.len() + question.len()).saturating_sub(MOST_KEPT).min(self.wishes.len()));
        self.in_question = question.len();
        self.wishes.extend(question);
        self.wishes.shrink_to_fit();
    }

    /// Nobody asks about this line again, so only what was agreed to still counts.
    pub fn forget_the_others(&mut self) {
        self.wishes.retain(|wish| wish.is_agreed);
        self.wishes.shrink_to_fit();
        self.in_question = 0;
    }

    /// About the memory the wishes take.
    pub fn bytes(&self) -> usize {
        self.wishes.iter().map(|wish| size_of::<Wish>() + wish.fact_id.len() + wish.text.len()).sum()
    }

    /// `yes_to`: their places in the question.
    pub fn answered(&mut self, yes_to: &[usize]) {
        let first = self.wishes.len() - self.in_question;
        self.wishes[first..].iter_mut().enumerate().for_each(|(at, wish)| wish.is_agreed = yes_to.contains(&at));
    }

    /// It tells one question about the line from the next.
    pub fn hash(&self) -> u64 {
        let mut hasher = DefaultHasher::new();
        self.in_question().iter().for_each(|wish| (&wish.fact_id, wish.value, wish.since).hash(&mut hasher));
        hasher.finish()
    }
}

/// A value may be any JSON. To know it again its hash is enough, and that is small.
pub(crate) fn hash_of(value: Option<&Value>) -> u64 {
    let mut hasher = DefaultHasher::new();
    value.map(ToString::to_string).hash(&mut hasher);
    hasher.finish()
}

/// The id of a wish in the question and in its answer.
fn wish_id(at: usize) -> String {
    format!("w{}", at + 1)
}

const LINES_BEFORE: usize = 40;

/// More wishes than this no question holds. Nobody asks for so much at once.
pub(crate) const MOST_WISHES: usize = 6;

pub(crate) fn question(known: &Known, at: usize) -> Option<LookQuestion> {
    let seen = known.lines.get(at)?;
    let changed = known.topics_of_file().iter().filter_map(|topic| {
        let value = known.value_now(topic, at).filter(|now| Some(*now) != topic.value_before())?;
        Some(NewInCall { id: topic.id.clone(), kind: None, names: None, value: Some(value.clone()) })
    });
    let new = known.topics_of_call().iter().map(|topic| NewInCall {
        id: topic.id.clone(),
        kind: Some(topic.kind),
        names: Some(topic.names_as_written.clone()),
        value: known.value_now(topic, at).cloned(),
    });
    let facts = seen.pointable().map(|(i, fact)| AskedFact { f: Seen::short_id(fact).into(), kind: fact.kind.clone(), text: seen.written(&seen.places[i]) });
    let before = || known.lines[..at].iter().filter(|line| line.may_be_asked());
    let kept = before().skip(first_kept(before().count()));
    let mut older: Vec<AskedLine> = kept.map(|line| AskedLine { side: line.line.side, text: line.line.shown.text.clone() }).collect();
    let lines = older.split_off(older.len().saturating_sub(LINES_BEFORE));
    Some(LookQuestion {
        file: FilePart { topics: topics_of_file(known) },
        call: CallPart {
            in_this_call: changed.chain(new).collect(),
            lines,
            line: NewLine { side: seen.line.side, lang: seen.lang.into(), text: seen.line.shown.text.clone(), facts: facts.collect() },
            wishes: seen.yes.in_question().iter().enumerate().map(|(at, wish)| AskedWish { w: wish_id(at), text: wish.text.clone() }).collect(),
        },
        older,
    })
}

/// With which of so many lines before it a question in pieces begins ([`LookQuestion::call_in_pieces`]): the same one for
/// [`LINES_BEFORE`] questions, and never so late that fewer lines than that are left.
fn first_kept(before: usize) -> usize {
    (before / LINES_BEFORE).saturating_sub(1) * LINES_BEFORE
}

// ---- the answer

/// The words an answer may use for each field: another one, and the whole answer is thrown away.
macro_rules! one_of {
    ($(#[$about:meta])* $name:ident { $($word:literal => $variant:ident),+ $(,)? }) => {
        $(#[$about])*
        #[derive(Clone, Copy, PartialEq, Eq)]
        pub(crate) enum $name { $($variant),+ }

        impl $name {
            fn read(value: &Value) -> Option<Self> {
                match value.as_str()? {
                    $($word => Some($name::$variant),)+
                    _ => None,
                }
            }

            /// Only what a line does is given out.
            #[allow(dead_code)]
            pub fn word(self) -> &'static str {
                match self { $($name::$variant => $word),+ }
            }
        }
    };
}

one_of!(Act {
    "offer" => Offer,
    "accept" => Accept,
    "refuse" => Refuse,
    "question" => Question,
    "promise" => Promise,
    "condition" => Condition,
    "statement" => Statement,
    "small_talk" => SmallTalk,
});
one_of!(
    /// `NotThis` stands only at a fact: the number they take back or deny.
    Use { "now" => Now, "past" => Past, "example" => Example, "other_person" => OtherPerson, "not_this" => NotThis }
);
one_of!(
    /// What a number is for its topic. Only a `Total` is ever compared, and a `Limit`: how low or how high our user can go at most.
    Is { "total" => Total, "part" => Part, "change" => Change, "tax" => Tax, "unit" => Unit, "limit" => Limit, "other" => Other }
);

one_of!(
    /// What the speaker does with a number. `Wish`: they ask for it, with a question mark or without one, and our user can still say no.
    /// `Gives`: the speaker offers it, agrees to it or lets the other one have it. `Fixed`: it is said as what holds. `Against`: it is refused.
    Stance { "wish" => Wish, "gives" => Gives, "fixed" => Fixed, "against" => Against, "other" => Other }
);

pub(crate) struct Answer {
    pub act: Act,
    /// For the whole line.
    pub when: Use,
    pub facts: Vec<Pointed>,
    /// Topics that the line puts inside the price or gives for free.
    pub includes: Vec<String>,
    /// Topics whose thing was promised and is still to come, by what the line says.
    pub open: Vec<String>,
    /// They wait for an answer from our user.
    pub asks_me: bool,
}

pub(crate) struct Pointed {
    /// Its place in `line.facts`.
    pub fact: usize,
    pub topic: Option<String>,
    pub is: Is,
    pub when: Use,
    /// `None`: it was not said.
    pub stance: Option<Stance>,
    /// It is better for our user than the value before. It only ever keeps a card away.
    pub is_better: bool,
    /// The topics this one number pays for.
    pub covers: Vec<String>,
}

/// A topic that came up in this call for the first time.
pub(crate) struct NewTopic {
    key: String,
    pub kind: TopicKind,
    /// As it was spoken. Empty: the name cannot be trusted, and the topic counts as none.
    pub name: Option<String>,
}

/// An answer that fits its question. The ids of its new topics are still the keys the model gave them.
pub(crate) struct Fitting {
    pub answer: Answer,
    pub new_topics: Vec<NewTopic>,
    /// The wishes in its question that our user agrees to with the line: their places there. With a refusal it is none.
    pub yes_to: Vec<usize>,
}

/// `None`: it names a fact, a topic or a word it was not given, says one fact twice, or a field has another type.
pub(crate) fn read(look: &Look, known: &Known, seen: &Seen) -> Option<Fitting> {
    let answer = look.0.as_object()?;
    let new_topics = list(answer, "new_topics")?.iter().map(|topic| new_topic(topic, seen)).collect::<Option<Vec<_>>>()?;
    let keys: HashSet<&str> = new_topics.iter().map(|topic| topic.key.as_str()).collect();
    if new_topics.len() > 2 || keys.len() < new_topics.len() || keys.iter().any(|key| *key == "none" || known.topic(key).is_some()) {
        return None;
    }
    let topic = |value: &Value| value.as_str().filter(|id| keys.contains(id) || known.topic(id).is_some()).map(str::to_string);
    let topics = |part: &Map<String, Value>, field: &str| list(part, field)?.iter().map(topic).collect::<Option<Vec<_>>>();
    let mut asked: Vec<(&str, usize)> = seen.pointable().map(|(i, fact)| (Seen::short_id(fact), i)).collect();
    let mut facts = Vec::new();
    for fact in list(answer, "facts")? {
        let fact = fact.as_object()?;
        let id = fact.get("f")?.as_str()?;
        facts.push(Pointed {
            // Each one is given once, so a second entry finds nothing.
            fact: asked.swap_remove(asked.iter().position(|(given, _)| *given == id)?).1,
            topic: if fact.get("topic")?.as_str()? == "none" { None } else { Some(topic(fact.get("topic")?)?) },
            is: Is::read(fact.get("is")?)?,
            when: Use::read(fact.get("use")?)?,
            stance: match fact.get("stance") {
                Some(stance) => Some(Stance::read(stance)?),
                None => None,
            },
            is_better: match fact.get("better").map(Value::as_str) {
                None | Some(Some("no" | "unknown")) => false,
                Some(Some("yes")) => true,
                Some(_) => return None,
            },
            covers: topics(fact, "covers")?,
        });
    }
    facts.sort_by_key(|pointed| pointed.fact);
    let is_flag = answer.get("asks_me").is_none_or(Value::is_boolean);
    let is_source = answer.get("answer_from").is_none_or(|from| matches!(from.as_str(), Some("file" | "web" | "user" | "none")));
    let answer = Answer {
        act: Act::read(answer.get("act")?)?,
        when: Use::read(answer.get("use")?).filter(|when| *when != Use::NotThis)?,
        facts,
        includes: topics(answer, "includes")?,
        open: topics(answer, "open")?,
        asks_me: answer.get("asks_me") == Some(&Value::Bool(true)),
    };
    let yes_to = wishes(look.0.as_object()?, seen)?;
    let yes_to = if answer.act == Act::Refuse { Vec::new() } else { yes_to };
    (is_flag && is_source).then_some(Fitting { answer, new_topics, yes_to })
}

/// A list that is missing is empty; anything else in its place is a lie.
fn list<'a>(part: &'a Map<String, Value>, field: &str) -> Option<&'a [Value]> {
    part.get(field).map_or(Some(&[]), |value| value.as_array().map(Vec::as_slice))
}

/// `None`: one that it was not given.
fn wishes(answer: &Map<String, Value>, seen: &Seen) -> Option<Vec<usize>> {
    let place = |id: &Value| (0..seen.yes.in_question().len()).find(|at| id.as_str() == Some(wish_id(*at).as_str()));
    list(answer, "yes_to")?.iter().map(place).collect()
}

fn new_topic(topic: &Value, seen: &Seen) -> Option<NewTopic> {
    let topic = topic.as_object()?;
    let names = topic.get("names")?.as_object()?;
    let name = names.values().map(Value::as_str).collect::<Option<Vec<_>>>()?.into_iter().find(|name| is_a_name(name, seen));
    Some(NewTopic { key: topic.get("key")?.as_str()?.into(), kind: topic_kind(topic.get("kind")?)?, name: name.map(|name| name.trim().into()) })
}

/// What a card may show as the name of a topic, although only a model said it: at most three words that stand in the line, in
/// words nobody doubts, without a digit, a number word, a link, a line break or an order to a machine.
fn is_a_name(name: &str, seen: &Seen) -> bool {
    let name = name.trim();
    let words = tokens(name, seen.lang);
    let is_plain = name.chars().all(|c| c.is_alphabetic() || is_mark(c) || matches!(c, ' ' | '-' | '\'' | '’' | '&'));
    // A small number alone is an ordinary word for the reader ("one thing"). Said twice it is a number.
    let has_number = |text: &str| !said_numbers(text, Some(seen.lang)).is_empty();
    let has_numbers = has_number(name) || words.iter().any(|word| has_number(&format!("{0} {0}", word.text)));
    if !(1..=3).contains(&words.len()) || name.chars().count() > 40 || !is_plain || has_numbers {
        return false;
    }
    let mut named = Phrases::default();
    named.put(name, seen.lang, true, ());
    named.find(&seen.words).iter().any(|(at, ())| seen.is_sure(at)) && words::find(List::Orders, &words, seen.lang).is_empty()
}

impl Answer {
    /// Some topics go by another id now.
    pub fn rename(&mut self, ids: &BTreeMap<String, String>) {
        let in_facts = self.facts.iter_mut().flat_map(|pointed| pointed.topic.iter_mut().chain(&mut pointed.covers));
        for id in in_facts.chain(&mut self.includes).chain(&mut self.open) {
            if let Some(new) = ids.get(id) {
                id.clone_from(new);
            }
        }
    }
}

impl Fitting {
    /// What it adds to the memory of its call: each name takes room of its own.
    pub fn bytes(&self) -> usize {
        let names = |names: &[String]| names.iter().map(|name| size_of::<String>() + name.len()).sum::<usize>();
        let facts = self.answer.facts.iter().map(|fact| size_of::<Pointed>() + fact.topic.as_ref().map_or(0, String::len) + names(&fact.covers));
        size_of::<Self>() + facts.sum::<usize>() + names(&self.answer.includes) + names(&self.answer.open) + self.yes_to.len() * size_of::<usize>()
    }

    /// The answer with the ids of this call in place of the keys. A topic without a name counts as none.
    pub fn with_ids(mut self, id_of: impl FnMut(&NewTopic) -> Option<String>) -> Answer {
        let keys: Vec<String> = self.new_topics.iter().map(|topic| topic.key.clone()).collect();
        let ids: Vec<Option<String>> = self.new_topics.iter().map(id_of).collect();
        let real = |id: String| match keys.iter().position(|key| *key == id) {
            Some(new) => ids[new].clone(),
            None => Some(id),
        };
        let each_once = |topics: Vec<String>| {
            let mut seen = HashSet::new();
            topics.into_iter().filter_map(real).filter(|id| seen.insert(id.clone())).collect::<Vec<_>>()
        };
        for pointed in &mut self.answer.facts {
            pointed.topic = pointed.topic.take().and_then(real);
            pointed.covers = each_once(std::mem::take(&mut pointed.covers));
        }
        self.answer.includes = each_once(self.answer.includes);
        self.answer.open = each_once(self.answer.open);
        self.answer
    }
}
