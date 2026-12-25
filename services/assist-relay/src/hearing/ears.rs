//! The second engines that hear a finished line again.
//!
//! What they get is an [`Ask`]: the clip, its language, and the words and facts to compare with. Nothing in it says whose
//! call it is, and only the clip and its language are for an engine outside; the words stay in the relay.
//!
//! [`SecondEars`] are the engines of this relay: relay.toml says who hears which language ([`super::row`]), the server gives
//! the keys ([`super::keys`]), and what an engine heard is compared here ([`super::compare`]).

use std::future::ready;
use std::pin::Pin;
use std::sync::Arc;
use std::time::Duration;

use futures_util::{Stream, StreamExt, stream};
use madad_core::key_facts::guess_lang;
use madad_core::names::{NameIn, NameList};
use madad_record::input::{HeardWord, Name};
use madad_record::output::SecondEar;
use madad_record::record;
use madad_sound::{Clip, Side};
use serde_json::json;
use serde_json::value::RawValue;
use tokio::time::{Instant, sleep};

use super::calls::Calls;
use super::compare;
use super::keys::{EarsConfig, Engines, Given, Make};
use super::limits::{Hold, Meter};
use super::lines::{Answer, Word};
use super::row::Question;
use crate::internal::InternalApi;
use crate::session::SessionDeps;

/// A company whose key is taken away in Admin hears nothing after this long.
const FETCH_KEYS_EVERY: Duration = Duration::from_secs(60);
/// Without an answer of the server for this long the relay lets go of the keys: one of them may be taken away by now.
const KEYS_LAST: Duration = Duration::from_secs(600);
const LOOK_AT_SWITCH: Duration = Duration::from_secs(5);
/// Nobody can hear this line: no engine for its language has a key, all of them rest, or none had an answer.
const NO_EAR: &str = "no_ear";

/// Sound around a line that goes with it: an engine hears a word at the edge better with what is beside it.
pub(super) const BEFORE_MS: u64 = 300;
pub(super) const AFTER_MS: u64 = 300;

/// One finished line to hear again. The sound is gone from memory when this is dropped.
#[allow(missing_debug_implementations, reason = "sound is never printed")]
pub struct Ask {
    pub side: Side,
    /// Where the line itself starts and ends: the clip has some of its neighbours on both sides.
    pub start_ms: u64,
    pub end_ms: u64,
    pub lang: Option<String>,
    /// The engine that wrote the words live, when the app says it: one of the same family is no second opinion.
    pub ear1: Option<String>,
    /// The words of the live engine, and each of them with its place.
    pub text: String,
    pub words: Vec<Word>,
    /// The facts in them with their ids, each as the app wrote it (docs/MADAD_CONTRACT.md, "Facts"), at most 32.
    pub facts: Vec<Box<RawValue>>,
    /// The names of the call: an engine listens for them, and a line's words are compared with them.
    pub names: Arc<Names>,
    pub clip: Clip,
    /// Counts the bytes of all this for as long as somebody has it.
    #[allow(dead_code, reason = "it gives the bytes back when it is dropped")]
    pub(super) held: Hold,
}

/// The names of a call as the app gives them: people, companies, places and products. For most calls there are none.
pub struct Names {
    list: NameList,
    /// Every written form, the likeliest name first.
    forms: Vec<String>,
    #[allow(dead_code, reason = "it gives the bytes back when it is dropped")]
    held: Hold,
}

/// How many. Never a name.
impl std::fmt::Debug for Names {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "Names({} forms)", self.forms.len())
    }
}

impl Names {
    pub(super) fn new(names: Vec<Name>, held: Hold) -> Self {
        let names: Vec<NameIn> = names
            .into_iter()
            .map(|Name { id, kind, forms }| NameIn { id, kind, forms })
            .collect();
        Names {
            list: NameList::new(&names),
            forms: names.into_iter().flat_map(|name| name.forms).collect(),
            held,
        }
    }

    pub(super) fn none(meter: &Arc<Meter>) -> Self {
        Names::new(Vec::new(), Hold::none(meter))
    }

    /// What an engine should listen for in a line with these words. Those in the letters of the line come first: a company
    /// takes a certain number of them, and leaves out the rest.
    fn to_listen_for(&self, line: &str) -> Vec<String> {
        let latin = compare::is_latin_text(line);
        let mut forms = self.forms.clone();
        forms.sort_by_key(|form| compare::is_latin_text(form) != latin);
        forms
    }
}

/// What comes back for a line: each answer goes to the app as soon as it is there, a late one of another engine too. It
/// ends without any when nobody has an answer; the app then ends the wait itself.
pub type Listening = Pin<Box<dyn Stream<Item = Answer> + Send>>;

/// Something that hears a line again. It ends by itself, or is dropped: after 6 seconds, or with the call.
pub trait Ears: Send + Sync + std::fmt::Debug {
    fn hear(&self, ask: Ask) -> Listening;

    /// The companies' keys as the server has them now ([`Calls::fetch_engine_keys`]).
    fn take_keys(&self, _: Given) {}
}

/// The engines of this relay.
pub fn engines(deps: &SessionDeps) -> Arc<dyn Ears> {
    Arc::new(SecondEars::new(deps.config.get().ears.clone()))
}

/// The companies that hear a line again. None of them does until the server has given its key.
#[derive(Debug)]
pub struct SecondEars(Engines);

impl SecondEars {
    pub fn new(config: EarsConfig) -> Self {
        SecondEars(Engines::new(config))
    }

    /// With engines that only pretend, for a test.
    pub fn made_by(config: EarsConfig, make: Box<Make>) -> Self {
        SecondEars(Engines::made_by(config, make))
    }
}

impl Ears for SecondEars {
    fn hear(&self, ask: Ask) -> Listening {
        let Ask {
            side,
            start_ms,
            end_ms,
            lang,
            ear1,
            text,
            words,
            facts,
            names,
            clip,
            held,
        } = ask;
        let from_ms = clip.from_ms();
        let question = Question {
            clip: madad_engines::Clip::new(clip.samples()),
            language: lang.clone().unwrap_or_else(|| guess_lang(&text).to_owned()),
            english_inside: compare::has_english_inside(&text),
            names: names.to_listen_for(&text),
            not_family: Some(compare::family(ear1.as_deref())),
        };
        // From here on there is one copy of the sound, the engines' own.
        drop(clip);
        // A fact this relay cannot read is one it cannot answer for: the line then stays with one ear.
        let facts: Result<Vec<record::Fact>, _> = facts
            .iter()
            .map(|fact| serde_json::from_str(fact.get()))
            .collect();
        let row = self.0.row();
        let Some(facts) = facts.ok().filter(|_| row.anybody(&question)) else {
            return Box::pin(stream::once(ready(no_ear())));
        };
        let job = SecondEar {
            // The call puts the line beside the answer.
            line_id: String::new(),
            side: match side {
                Side::Me => record::Side::Me,
                Side::Them => record::Side::Them,
            },
            start_ms,
            end_ms,
            lang,
            heard: text,
            words: words.into_iter().map(heard_word).collect(),
            facts,
        };
        let answers = compare::listen(&row, question, job, from_ms, names.list.clone());
        let mut answered = false;
        Box::pin(
            answers
                .map(Some)
                .chain(stream::once(ready(None)))
                .filter_map(move |data| {
                    // The bytes count for as long as an engine may have the sound.
                    let _ = &held;
                    ready(match data {
                        Some(data) => {
                            answered = true;
                            Some(Answer { of: "ear2", data })
                        }
                        // Nobody had an answer: the app need not wait to the end.
                        None => (!answered).then(no_ear),
                    })
                }),
        )
    }

    fn take_keys(&self, given: Given) {
        self.0.take(given);
    }
}

fn no_ear() -> Answer {
    Answer {
        of: "ear2",
        data: json!({ "no_clip": NO_EAR }),
    }
}

fn heard_word(word: Word) -> HeardWord {
    HeardWord {
        text: word.text,
        start_ms: Some(word.start_ms),
        end_ms: Some(word.end_ms),
        conf: word.conf,
    }
}

impl Calls {
    /// Asks the server for the companies' keys, now and every minute, for as long as calls are switched on. While they are
    /// off, no key is kept.
    pub fn fetch_engine_keys(self: &Arc<Self>, server: Arc<InternalApi>) {
        let calls = Arc::clone(self);
        tokio::spawn(async move {
            let mut known = Instant::now();
            loop {
                if !calls.enabled() {
                    calls.ears.take_keys(Given::default());
                    sleep(LOOK_AT_SWITCH).await;
                    continue;
                }
                match server.engine_keys().await {
                    Ok(given) => {
                        known = Instant::now();
                        calls.ears.take_keys(given);
                    }
                    Err(error) => {
                        tracing::warn!(event = "engine_keys_not_fetched", reason = %error);
                        if known.elapsed() >= KEYS_LAST {
                            calls.ears.take_keys(Given::default());
                        }
                    }
                }
                sleep(FETCH_KEYS_EVERY).await;
            }
        });
    }
}
