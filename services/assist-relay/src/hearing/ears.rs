//! The second engines that hear a finished line again.
//!
//! What they get is an [`Ask`]: the clip, its language, and the words and facts to compare with. Nothing in it says whose
//! call it is, and only the clip and its language are for an engine outside; the words stay in the relay.
//!
//! [`SecondEars`] are the engines of this relay: relay.toml says who hears which language ([`super::row`]), the server gives
//! the keys ([`super::keys`]), and what an engine heard is compared here ([`super::compare`]).
//!
//! An engine may start before the line is finished, at a short pause ([`super::early`]). Then it hears an [`Early`] clip, and
//! the line finds its answers in what was [`Started`].

use std::collections::HashSet;
use std::future::ready;
use std::pin::Pin;
use std::sync::{Arc, Mutex, PoisonError};
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use futures_util::{Stream, StreamExt, stream};
use madad_core::key_facts::{guess_lang, language};
use madad_core::names::{NameIn, NameList, letters_of, sounds};
use madad_core::settle::NOT_SURE;
use madad_engines::Heard;
use madad_record::input::HeardWord;
use madad_record::output::SecondEar;
use madad_record::record;
use madad_sound::{Clip, Heard as Sounds, Side};
use serde_json::json;
use serde_json::value::RawValue;
use tokio::sync::{mpsc, oneshot};
use tokio::task::JoinSet;
use tokio::time::{Instant, sleep};

use super::again::{AgainConfig, Listeners};
use super::calls::Calls;
use super::compare::{self, LineBefore};
use super::early::Part;
use super::every_line::OPENAI;
use super::keys::{EarsConfig, Engines, Given, Make, MakeJudge};
use super::limits::{Hold, Meter};
use super::lines::{Answer, Word};
use super::marks::{self, More, Rule, Voter, WordMarks};
use super::money::Money;
use super::numbers::{live, row_of};
use super::room::Rows;
use super::row::Question;
use crate::checks::used::COMPANY;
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

/// One finished line to hear again: its clip, or what was [`Started`] with it before. The sound is gone from memory when
/// this is dropped.
#[allow(missing_debug_implementations, reason = "sound is never printed")]
pub struct Ask<C = Clip> {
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
    /// The same person's line before this one: its last words can be in the clip too. `None`: there is none that is known here.
    pub before: Option<LineBefore>,
    /// The names of the call: an engine listens for them, and a line's words are compared with them.
    pub names: Arc<Names>,
    /// What pays for hearing it.
    pub money: Money,
    pub clip: C,
    /// What was heard of its beginning while they were still speaking.
    pub(super) part: Option<Part>,
    /// Counts the bytes of all this for as long as somebody has it.
    #[allow(dead_code, reason = "it gives the bytes back when it is dropped")]
    pub(super) held: Hold,
}

impl<C> Ask<C> {
    fn is_spare(&self) -> bool {
        is_spare(self.side, &self.facts, &self.words)
    }
}

/// Our user said it, and there is no fact, no name and no unsure word in it.
pub(super) fn is_spare(side: Side, facts: &[Box<RawValue>], words: &[Word]) -> bool {
    let is_unsure = |word: &Word| word.conf.is_some_and(|conf| conf < NOT_SURE);
    side == Side::Me && facts.is_empty() && !words.iter().any(is_unsure)
}

/// How a person speaks, as far as the engines are chosen by it.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Speech {
    pub language: String,
    /// English words stand in it.
    english_inside: bool,
    /// It is written in the letters of English.
    latin: bool,
    /// Whose model writes the words live.
    family: String,
}

impl Speech {
    pub(super) fn of(lang: Option<&str>, text: &str, ear1: Option<&str>) -> Self {
        let language = lang.unwrap_or_else(|| guess_lang(text)).to_owned();
        // "5000" has no letters: then the language says which ones it would have.
        let has_letters = text.chars().any(char::is_alphabetic);
        let latin = if has_letters { compare::is_latin_text(text) } else { !matches!(madad_core::key_facts::language(&language), "ar" | "ur") };
        Speech {
            english_inside: compare::has_english_inside(text),
            latin,
            family: compare::family(ear1),
            language,
        }
    }

    /// Whether a clip that was heard for this one is as good for a line like `line`: English that nobody expected may be
    /// written in the wrong letters.
    pub(super) fn is_good_for(&self, line: &Speech) -> bool {
        // Nobody of those that wrote the line has heard it.
        let is_another = line.family.split('+').all(|one| compare::is_of(&self.family, one));
        self.language == line.language
            && is_another
            && (self.english_inside || !line.english_inside)
    }

    fn question(self, names: &Names, clip: &Clip, money: &Money, spare: bool) -> Question {
        Question {
            clip: madad_engines::Clip::new(clip.samples()),
            english_inside: self.english_inside,
            names: names.to_listen_for(&self),
            not_family: Some(self.family),
            spare,
            money: money.clone(),
            language: self.language,
        }
    }
}

/// What somebody said until a short pause. Perhaps it is a whole line, perhaps they go on.
#[allow(missing_debug_implementations, reason = "sound is never printed")]
pub struct Early {
    /// First and last voice.
    pub start_ms: u64,
    pub end_ms: u64,
    /// As in this side's last line.
    pub speech: Speech,
    pub names: Arc<Names>,
    pub money: Money,
    pub clip: Clip,
    pub(super) held: Hold,
}

/// An [`Early`] clip that is being heard. The engines go on although nobody waits for them yet; dropping this stops them.
#[allow(
    missing_debug_implementations,
    reason = "words and sound are never printed"
)]
pub struct Started {
    clip_from_ms: u64,
    sounds: Sounds,
    heard: mpsc::UnboundedReceiver<(Instant, Heard)>,
    no_more: Arc<AtomicBool>,
    /// Who waits to hear whether the third ear should hear the line too ([`marks`]): only the finished line can say that.
    more: Option<oneshot::Sender<More>>,
    #[allow(dead_code, reason = "the engines stop when it is dropped")]
    engines: JoinSet<()>,
}

impl Started {
    fn new(
        heard: impl Stream<Item = (Instant, Heard)> + Send + 'static,
        (clip_from_ms, sounds): (u64, Sounds),
        no_more: Arc<AtomicBool>,
        more: Option<oneshot::Sender<More>>,
        held: Hold,
    ) -> Self {
        let (tell, told) = mpsc::unbounded_channel();
        let mut engines = JoinSet::new();
        engines.spawn(async move {
            // The bytes count for as long as an engine may have the sound.
            let _held = held;
            let mut heard = std::pin::pin!(heard);
            while let Some(answer) = heard.next().await {
                if tell.send(answer).is_err() {
                    return;
                }
            }
        });
        Started {
            clip_from_ms,
            sounds,
            heard: told,
            no_more,
            more,
            engines,
        }
    }

    /// The person goes on: who has the clip already may still answer, and nobody else is asked for a line that is not whole.
    pub(super) fn asks_nobody_more(&self) {
        self.no_more.store(true, Ordering::Relaxed);
    }

    /// The answers that are there, and those still to come.
    fn answers(self) -> impl Stream<Item = (Instant, Heard)> + Send {
        stream::unfold(self, |mut started| async move {
            let answer = started.heard.recv().await?;
            Some((answer, started))
        })
    }
}

/// The forms of a name that sound the same, by their numbers: "Khalid" and خالد are one name in two spellings, "Robert" and "Bob" are two.
fn spellings(forms: &[String]) -> Vec<Vec<usize>> {
    let heard: Vec<Vec<String>> = forms.iter().map(|form| sounds(form)).collect();
    let is_same = |one: &[String], two: &[String]| one.len() == two.len() && one.iter().zip(two).all(|(one, two)| one.chars().any(|sound| two.contains(sound)));
    let mut called: Vec<Vec<usize>> = Vec::new();
    for (n, form) in heard.iter().enumerate() {
        match called.iter_mut().find(|one| is_same(&heard[one[0]], form)) {
            Some(one) => one.push(n),
            None => called.push(vec![n]),
        }
    }
    called
}

/// The names of a call as the app gives them: people, companies, places and products. For most calls there are none.
pub struct Names {
    list: NameList,
    /// The likeliest name first.
    rows: Vec<NameIn>,
    /// Which forms of each name sound the same: they are one name in several spellings. Compared once, not for every line.
    called: Vec<Vec<Vec<usize>>>,
    #[allow(dead_code, reason = "it gives the bytes back when it is dropped")]
    held: Hold,
}

/// How many. Never a name.
impl std::fmt::Debug for Names {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "Names({})", self.rows.len())
    }
}

impl Names {
    /// The likeliest name first.
    pub(super) fn new(rows: Vec<NameIn>, held: Hold) -> Self {
        Names {
            list: NameList::new(&rows),
            called: rows.iter().map(|name| spellings(&name.forms)).collect(),
            rows,
            held,
        }
    }

    pub(super) fn none(meter: &Arc<Meter>) -> Self {
        Names::new(Vec::new(), Hold::none(meter))
    }

    pub(super) fn rows(&self) -> &[NameIn] {
        &self.rows
    }

    pub(super) fn list(&self) -> &NameList {
        &self.list
    }

    /// What an engine should listen for in such a line: every name once, as the line's language writes it, the likeliest
    /// first. A company takes a certain number of them and leaves out the rest: with each spelling there was room for half
    /// of the people. Behind them come the names that nobody wrote in these letters, the second name somebody has ("Bob"),
    /// and, where English words stand in the line, the English spellings.
    pub(super) fn to_listen_for(&self, speech: &Speech) -> Vec<String> {
        let lang = language(&speech.language);
        let own = |form: &str| compare::is_latin_text(form) == speech.latin;
        let [mut first, mut foreign, mut second, mut english]: [Vec<String>; 4] = Default::default();
        for (name, spellings) in self.rows.iter().zip(&self.called) {
            let forms = |one: &Vec<usize>| one.iter().map(|n| &name.forms[*n]).collect::<Vec<&String>>();
            let mut called: Vec<Vec<&String>> = spellings.iter().map(forms).collect();
            called.sort_by_key(|one| !one.iter().any(|form| own(form)));
            for (n, one) in called.into_iter().enumerate() {
                let mine = || one.iter().filter(|form| own(form));
                let best = mine().find(|form| letters_of(form, lang)).or_else(|| mine().next());
                let to = match best {
                    Some(_) if n == 0 => &mut first,
                    None if n == 0 => &mut foreign,
                    _ => &mut second,
                };
                to.push(best.copied().unwrap_or(one[0]).clone());
                if best.is_some() && speech.english_inside {
                    english.extend(one.iter().find(|form| !own(form)).map(|form| (*form).clone()));
                }
            }
        }
        [first, foreign, second, english].concat()
    }

    /// The names that are said in one of these texts, also when they are written a little differently there. Whoever else is
    /// on the list is nobody's business who only gets these lines.
    pub(super) fn said_in(&self, texts: &[&str]) -> Vec<NameIn> {
        let found = texts
            .iter()
            .flat_map(|text| self.list.find(text, guess_lang(text)));
        let ids: HashSet<String> = found.flat_map(|name| name.ids).collect();
        let is_said = |name: &&NameIn| ids.contains(&name.id);
        self.rows.iter().filter(is_said).cloned().collect()
    }
}

/// What comes back for a line: each answer goes to the app as soon as it is there, a late one of another engine too. It
/// ends without any when nobody has an answer; the app then ends the wait itself.
pub type Listening = Pin<Box<dyn Stream<Item = Answer> + Send>>;

/// Something that hears a line again. It ends by itself, or is dropped: after 6 seconds, or with the call.
pub trait Ears: Send + Sync + std::fmt::Debug {
    fn hear(&self, ask: Ask) -> Listening;

    /// Whether anybody can start before a line is finished. When not, nobody looks for pauses.
    fn starts_early(&self) -> bool {
        false
    }

    /// Hears what was said until a pause. `None`: nobody can now.
    fn start(&self, _: Early) -> Option<Started> {
        None
    }

    /// Nobody can hear the line, for this reason: what is there of its beginning.
    fn only_a_part(&self, _: Ask<()>, why: &'static str) -> Listening {
        Box::pin(stream::once(ready(no_clip(why))))
    }

    /// The line of a clip that was started is finished: [`Ears::hear`] with the answers of that.
    fn go_on(&self, _: Ask<Started>) -> Listening {
        Box::pin(stream::once(ready(no_ear())))
    }

    /// Who may listen again to a place in a line of this language ([`super::again`]). `None`: nobody now.
    fn listeners(&self, _language: &str, _english_inside: bool) -> Option<Listeners> {
        None
    }

    /// The companies' keys as the server has them now ([`Calls::fetch_engine_keys`]).
    fn take_keys(&self, _: Given) {}

    /// The engines the server opens, and their room ([`Calls::fetch_engine_rows`]).
    fn take_rows(&self, _: Rows) {}

    /// Whether there is any engine now, for whatever language.
    fn anybody(&self) -> bool {
        true
    }
}

/// The engines of this relay.
pub fn engines(deps: &SessionDeps) -> Arc<dyn Ears> {
    let config = deps.config.get();
    Arc::new(SecondEars::new(config.ears.clone(), config.again.clone()))
}

/// The companies that hear a line again. None of them does until the server has given its key.
#[derive(Debug)]
pub struct SecondEars {
    engines: Engines,
    early: bool,
    word_marks: WordMarks,
    rule: Mutex<Rule>,
}

impl SecondEars {
    pub fn new(config: EarsConfig, again: AgainConfig) -> Self {
        SecondEars {
            early: config.early,
            word_marks: config.word_marks,
            rule: Mutex::default(),
            engines: Engines::new(config, again),
        }
    }

    /// Another rule for the marks of the ears, for a test.
    pub fn vote_by(&self, rule: Rule) {
        *self.rule.lock().unwrap_or_else(PoisonError::into_inner) = rule;
    }

    fn rule(&self) -> Rule {
        *self.rule.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// The rule for the marks of the ears. `None`: they are off.
    fn vote(&self) -> Option<Rule> {
        (self.word_marks != WordMarks::Off).then(|| self.rule())
    }

    /// Whether the third ear may be asked for more lines than today: only for what the other side says.
    fn asks_more(&self, is_theirs: bool) -> bool {
        self.word_marks == WordMarks::EveryLine && is_theirs
    }

    /// With engines and judges that only pretend, for a test.
    pub fn made_by(
        config: EarsConfig,
        again: AgainConfig,
        make: Box<Make>,
        make_judge: Box<MakeJudge>,
    ) -> Self {
        SecondEars {
            early: config.early,
            word_marks: config.word_marks,
            rule: Mutex::default(),
            engines: Engines::made_by(config, again, make, make_judge),
        }
    }
}

/// Who decides for a finished line whether the third ear hears it too ([`marks::asks_ear3`]). `None`: nobody is asked.
fn more_for(rule: Rule, ask: &Ask<impl Sized>, clip_from_ms: u64) -> Option<More> {
    let words: Vec<HeardWord> = ask.words.iter().cloned().map(heard_word).collect();
    let (at_ms, text, lang) = ((ask.start_ms, ask.end_ms), ask.text.clone(), ask.lang.clone().unwrap_or_default());
    let of_line = move |heard: &Heard| compare::words_of_the_line(heard, clip_from_ms, at_ms, (&text, &lang));
    marks::asks_ear3(rule, ask.lang.as_deref(), &ask.text, &words, of_line)
}

impl Ears for SecondEars {
    fn hear(&self, ask: Ask) -> Listening {
        let speech = Speech::of(ask.lang.as_deref(), &ask.text, ask.ear1.as_deref());
        let question = speech.question(&ask.names, &ask.clip, &ask.money, ask.is_spare());
        let row = self.engines.row();
        if !row.anybody(&question) {
            return Box::pin(stream::once(ready(no_ear())));
        }
        // From here on there is one copy of the sound, the engines' own.
        let (ask, clip) = ask.without_clip();
        let (from_ms, sounds) = (clip.from_ms(), clip.heard());
        drop(clip);
        let more = self.asks_more(ask.side == Side::Them).then(|| more_for(self.rule(), &ask, from_ms)).flatten().map(|more| {
            let (tell, told) = oneshot::channel();
            // The line is finished, so the answer is there before anybody asks.
            let _ = tell.send(more);
            told
        });
        let heard = compare::heard_and(
            &row,
            question,
            from_ms,
            (ask.start_ms, ask.end_ms),
            &ask.text,
            Arc::default(),
            more,
        );
        answers(ask, heard, from_ms, sounds, NO_EAR, self.vote())
    }

    fn starts_early(&self) -> bool {
        self.early && !self.engines.row().is_empty()
    }

    fn start(&self, early: Early) -> Option<Started> {
        let Early {
            start_ms,
            end_ms,
            speech,
            names,
            money,
            clip,
            held,
        } = early;
        // Only the other side is heard this early.
        let question = speech.question(&names, &clip, &money, false);
        let row = self.engines.row();
        if !row.anybody(&question) {
            return None;
        }
        let (from_ms, sounds) = (clip.from_ms(), clip.heard());
        let no_more = Arc::default();
        // Only the other side is heard this early, and only its finished line says whether the third ear is wanted.
        let (tell, more) = match self.asks_more(true) {
            true => Some(oneshot::channel()).unzip(),
            false => (None, None),
        };
        let heard = compare::heard_and(&row, question, from_ms, (start_ms, end_ms), "", Arc::clone(&no_more), more);
        Some(Started::new(heard, (from_ms, sounds), no_more, tell, held))
    }

    fn go_on(&self, ask: Ask<Started>) -> Listening {
        let (ask, mut started) = ask.without_clip();
        let (from_ms, sounds) = (started.clip_from_ms, started.sounds);
        if let Some(tell) = started.more.take()
            && let Some(more) = (ask.side == Side::Them).then(|| more_for(self.rule(), &ask, from_ms)).flatten()
        {
            // Nobody waits for it any more: the engines are through.
            let _ = tell.send(more);
        }
        answers(ask, started.answers(), from_ms, sounds, NO_EAR, self.vote())
    }

    fn only_a_part(&self, ask: Ask<()>, why: &'static str) -> Listening {
        answers(ask, stream::empty(), 0, Sounds::Normal, why, None)
    }

    fn listeners(&self, language: &str, english_inside: bool) -> Option<Listeners> {
        self.engines.listeners(language, english_inside)
    }

    fn take_keys(&self, given: Given) {
        self.engines.take(given);
    }

    fn take_rows(&self, rows: Rows) {
        self.engines.take_rows(rows);
    }

    fn anybody(&self) -> bool {
        !self.engines.row().is_empty()
    }
}

impl<C> Ask<C> {
    fn without_clip(self) -> (Ask<()>, C) {
        let Ask {
            side,
            start_ms,
            end_ms,
            lang,
            ear1,
            text,
            words,
            facts,
            before,
            names,
            money,
            clip,
            part,
            held,
        } = self;
        let ask = Ask {
            side,
            start_ms,
            end_ms,
            lang,
            ear1,
            text,
            words,
            facts,
            before,
            names,
            money,
            clip: (),
            part,
            held,
        };
        (ask, clip)
    }
}

/// What the engines heard, compared with the line of `ask`.
fn answers(
    ask: Ask<()>,
    heard: impl Stream<Item = (Instant, Heard)> + Send + 'static,
    clip_from_ms: u64,
    sounds: Sounds,
    why: &'static str,
    vote: Option<Rule>,
) -> Listening {
    let Ask {
        side,
        start_ms,
        end_ms,
        lang,
        ear1,
        text,
        words,
        facts,
        before,
        names,
        money,
        part,
        held,
        ..
    } = ask;
    // A fact this relay cannot read is one it cannot answer for: the line then stays with one ear.
    let facts: Result<Vec<record::Fact>, _> = facts
        .iter()
        .map(|fact| serde_json::from_str(fact.get()))
        .collect();
    let Ok(facts) = facts else {
        return Box::pin(stream::once(ready(no_clip(why))));
    };
    let mut words: Vec<HeardWord> = words.into_iter().map(heard_word).collect();
    // The ears vote on the words as the live engine wrote them, and what an engine says goes to the app before any vote.
    let (voter, marks) = vote.and_then(|rule| Voter::new(rule, lang.as_deref(), &text, &words)).unzip();
    if sounds != Sounds::Normal {
        nothing_sure_of(&facts, &mut words);
    }
    let speech = Speech::of(lang.as_deref(), &text, ear1.as_deref());
    let row = row_of(&speech.language, speech.english_inside);
    let asked = facts.len() as u64;
    let mut ear1 = live(ear1.as_deref());
    let heard = heard.inspect(move |(_, heard)| {
        // The live engine heard the line once, however many heard it again.
        money.heard(row, ear1.take(), heard.engine, asked);
    });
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
        words,
        facts,
        // Who may hear the line was decided by it already ([`Speech::of`]).
        ear1: None,
    };
    let mut of_the_part = part.map(|part| (part, job.clone(), names.clone()));
    let data = compare::compared_for_a_vote(heard, job, clip_from_ms, names.list.clone(), before, voter.is_some());
    let mut answered = false;
    let mut voter = voter;
    let of_the_engines = data.map(Some)
            .chain(stream::once(ready(None)))
            .flat_map(move |data| {
                // The bytes count for as long as an engine may have the sound.
                let _ = &held;
                stream::iter(match data {
                    Some((data, wrote, for_the_vote)) => {
                        answered = true;
                        if let (Some(voter), Some(heard)) = (&voter, for_the_vote) {
                            voter.heard(heard);
                        }
                        vec![Answer {
                            of: "ear2",
                            data,
                            wrote: Some(wrote),
                        }]
                    }
                    None => {
                        // No engine says anything more. The vote ends with what it has.
                        voter = None;
                        if answered {
                            Vec::new()
                        } else {
                            // Nobody had an answer: the app need not wait to the end, also not for what stands beside a question about the beginning.
                            let of_the_part = of_the_part.take().and_then(|(part, job, names)| part.answer(&job, &names));
                            of_the_part.into_iter().chain([no_clip(why)]).collect()
                        }
                    }
                })
            });
    match marks {
        // A mark comes only after the answer it was found in, so the first thing a line gets is what it gets today.
        Some(marks) => {
            let marks = stream::unfold(marks, |mut marks| async move { marks.recv().await.map(|mark| (mark, marks)) });
            Box::pin(stream::select(of_the_engines, marks))
        }
        None => Box::pin(of_the_engines),
    }
}

fn no_ear() -> Answer {
    no_clip(NO_EAR)
}

fn no_clip(why: &'static str) -> Answer {
    Answer {
        of: "ear2",
        data: json!({ "no_clip": why }),
        wrote: None,
    }
}

impl Part {
    /// The numbers of the line that were heard in another way there. Its answer has come by now, or it does not count.
    fn answer(self, job: &SecondEar, names: &Names) -> Option<Answer> {
        let Part { until_ms, mut started } = self;
        let (_, heard) = started.heard.try_recv().ok()?;
        let data = compare::of_the_part(job, &heard, started.clip_from_ms, until_ms, &names.list)?;
        Some(Answer { of: "ear2", data, wrote: None })
    }
}

/// A line was too quiet, or its loudest parts were cut off: two ears can then write the same wrong number. No word of a fact
/// counts as sure, so one more engine hears it, and nobody sees that while all of them agree. Its other words stay as they are.
fn nothing_sure_of(facts: &[record::Fact], words: &mut [HeardWord]) {
    let said_in = |word: &HeardWord, [from, to]: [u64; 2]| {
        word.start_ms.is_none_or(|start| start < to) && word.end_ms.is_none_or(|end| from < end)
    };
    for word in words {
        // Of a fact without a place nobody knows which words are its own.
        if facts
            .iter()
            .any(|fact| fact.sound.is_none_or(|sound| said_in(word, sound)))
        {
            word.conf = Some(0.0);
        }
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
    fn take_engine_keys(&self, given: Given) {
        self.checks.take_key(given.of(COMPANY));
        self.translator.take_key(given.of(COMPANY));
        self.translator.take_key_of_openai(given.of(OPENAI));
        self.ears.take_keys(given);
    }

    /// Asks the server for the companies' keys, now and every minute, for as long as calls are switched on. While they are
    /// off, no key is kept.
    pub fn fetch_engine_keys(self: &Arc<Self>, server: Arc<InternalApi>) {
        let calls = Arc::clone(self);
        tokio::spawn(async move {
            let mut known = Instant::now();
            loop {
                if !calls.enabled() {
                    calls.take_engine_keys(Given::default());
                    sleep(LOOK_AT_SWITCH).await;
                    continue;
                }
                match server.engine_keys().await {
                    Ok(given) => {
                        known = Instant::now();
                        calls.take_engine_keys(given);
                    }
                    Err(error) => {
                        tracing::warn!(event = "engine_keys_not_fetched", reason = %error);
                        if known.elapsed() >= KEYS_LAST {
                            calls.take_engine_keys(Given::default());
                        }
                    }
                }
                sleep(FETCH_KEYS_EVERY).await;
            }
        });
    }
}
