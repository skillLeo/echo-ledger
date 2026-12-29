//! The shape of every engine: a [`Clip`] and an [`Ask`] go in, [`Heard`] comes out.
//!
//! The caller uses [`ClipEngine`]. A vendor's file implements [`Driver`], which is much smaller: it gets a checked
//! [`Call`] and gives back what the vendor heard. Between the two stands [`FrontDoor`], once for all engines: the off
//! switch, the language, the clip's length, the names list, the time limit, the price and the delete after use.

use std::any::Any;
use std::fmt;
use std::future::Future;
use std::pin::Pin;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant};

use serde::Serialize;

use crate::clip::Clip;
use crate::copies::{CleanUp, Copies, Eraser, Pace};
use crate::error::EngineError;
use crate::http::Http;
use crate::info::{Info, Settings};
use crate::language::Language;
use crate::quota::{Gate, Pass};
use crate::terms;
use crate::{answer, copies};

/// An answer that is still on its way.
pub type Pending<'a, T> = Pin<Box<dyn Future<Output = T> + Send + 'a>>;

/// The usual [`Driver::linger`].
const LINGER: Duration = Duration::from_secs(60);

/// Something of the caller's own that a call to the vendor holds until it is over ([`Ask::held_by`]).
pub type Held = Arc<dyn Any + Send + Sync>;

/// What the caller knows of a clip.
#[derive(Clone, Copy)]
pub struct Ask<'a> {
    /// `ar`, `ur`, `en`, ... (also `ar-AE`, `ur-Latn`, `ar-mixed`).
    pub language: &'a str,
    /// The speaker mixes English words in. Engines that take several languages then get English too.
    pub english_inside: bool,
    /// The names of this call, the likeliest first. Terms with a number in them are never sent ([`crate::terms`]).
    pub terms: &'a [String],
    /// Dropped by the engine when the call to the vendor is over.
    pub held: Option<&'a Held>,
    /// What the call is about, one line in the speakers' own words; empty for none. A line that says how much, how long or
    /// when is never sent ([`crate::terms::line`]).
    pub topic: &'a str,
    /// The open project, one line; empty for none. Checked as the topic is.
    pub project: &'a str,
}

impl<'a> Ask<'a> {
    pub fn new(language: &'a str, terms: &'a [String]) -> Self {
        Ask { language, english_inside: false, terms, held: None, topic: "", project: "" }
    }

    /// More help than names, for the engines that have a field for it: Soniox, AssemblyAI's Sync API and gpt-transcribe.
    /// The others never see it. Nobody says it yet. Measured on English meetings (29 December 2026, 134 lines of the
    /// learning half): gpt-transcribe wrote fewer wrong words with the topic beside the names (4.4 in 100 against 4.6),
    /// Soniox with the topic (4.3 against 4.5), and AssemblyAI was no better in any way, so it should get none. What a
    /// wrong topic does was not measured.
    pub fn about(self, topic: &'a str, project: &'a str) -> Self {
        Ask { topic, project, ..self }
    }

    pub fn with_english(self, english_inside: bool) -> Self {
        Ask { english_inside, ..self }
    }

    /// The call holds this until it is over. For a vendor that keeps a copy that can be long after the answer or the time
    /// limit: a caller that counts the open calls itself ([`Settings::counted`]) counts this one until then.
    pub fn held_by(self, held: &'a Held) -> Self {
        Ask { held: Some(held), ..self }
    }
}

impl fmt::Debug for Ask<'_> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        // That a line is there, never its words.
        let line = |name: &'static str, line: &str| if line.trim().is_empty() { "" } else { name };
        let (topic, project) = (line(", a topic", self.topic), line(", a project", self.project));
        write!(f, "Ask({}, english inside: {}, {} terms{topic}{project})", self.language, self.english_inside, self.terms.len())
    }
}

/// One word with its place in the clip.
#[derive(Clone, PartialEq, Serialize)]
pub struct Word {
    pub text: String,
    pub start_ms: u64,
    pub end_ms: u64,
    /// 0 to 1, only when the vendor gives one for the word.
    pub confidence: Option<f64>,
}

impl fmt::Debug for Word {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Word({}-{} ms, {:?})", self.start_ms, self.end_ms, self.confidence)
    }
}

/// What an engine heard. An empty `text` is an answer too: it heard no words.
#[derive(Clone, PartialEq, Serialize)]
pub struct Heard {
    pub engine: &'static str,
    pub model: &'static str,
    pub text: String,
    /// Empty for an engine without word times.
    pub words: Vec<Word>,
    /// 0 to 1 for the whole clip, only when the vendor gives one.
    pub confidence: Option<f64>,
    /// From the call to its answer, measured here.
    pub ms: u64,
    /// How long the vendor bills the clip (its shortest billed length counts).
    pub billed_ms: u64,
    pub cost_micro_usd: u64,
    /// Names left out by the checks or over the engine's limit.
    pub terms_dropped: usize,
}

impl fmt::Debug for Heard {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Heard")
            .field("engine", &self.engine)
            .field("model", &self.model)
            .field("words", &self.words.len())
            .field("confidence", &self.confidence)
            .field("ms", &self.ms)
            .field("billed_ms", &self.billed_ms)
            .field("cost_micro_usd", &self.cost_micro_usd)
            .field("terms_dropped", &self.terms_dropped)
            .finish_non_exhaustive()
    }
}

/// An answer, and whether the clip went out for it.
#[derive(Debug, Clone, PartialEq)]
pub struct Told {
    /// The clip was handed to the engine's driver. False when our own checks answered: the switch, the key, the language, the
    /// length, or the limit on our calls.
    pub sent: bool,
    pub answer: Result<Heard, EngineError>,
}

/// An engine, ready to be asked.
pub trait ClipEngine: Send + Sync + fmt::Debug {
    fn info(&self) -> &'static Info;

    /// Hears one clip. Dropping the answer before it is there stops the call; a copy the vendor keeps is still deleted.
    fn hear<'a>(&'a self, clip: &'a Clip, ask: &'a Ask<'a>) -> Pending<'a, Result<Heard, EngineError>>;

    /// [`ClipEngine::hear`], and whether the clip went out: an engine that is busy or without a key can answer the same
    /// before and after that, and only what went out can cost money. An implementation of its own that does not know counts
    /// a clip as sent.
    fn hear_and_tell<'a>(&'a self, clip: &'a Clip, ask: &'a Ask<'a>) -> Pending<'a, Told> {
        Box::pin(async move {
            let answer = self.hear(clip, ask).await;
            let sent = !matches!(
                answer,
                Err(EngineError::Off
                    | EngineError::NotBuilt
                    | EngineError::NotOptedOut
                    | EngineError::NotForCustomers
                    | EngineError::Unsupported
                    | EngineError::TooShort)
            );
            Told { sent, answer }
        })
    }

    /// The off switch, also in the middle of a call. An engine that is off answers [`EngineError::Off`] and sends
    /// nothing.
    fn set_enabled(&self, enabled: bool);

    /// Waits until no call and no delete is under way any more, at most `limit`. True only when every copy is known to be
    /// gone: false when something is still under way, or when one may be left ([`ClipEngine::copies_left`]). For a program
    /// that is about to end.
    fn copies_gone(&self, limit: Duration) -> Pending<'_, bool>;

    /// How many copies may be left at the vendor since the engine was made: their delete failed, or their id never came.
    fn copies_left(&self) -> u64;

    /// Sends nothing for this long, at most five minutes: a transcript of a customer has met the company's limit. Every
    /// clip is answered with `RateLimited` meanwhile. A 429 to a clip does the same by itself.
    fn give_way(&self, wait: Duration);
}

/// What a driver gets: everything in it is checked already.
#[derive(Debug)]
pub struct Call {
    pub clip: Clip,
    pub language: Language,
    pub terms: Terms,
    pub about: About,
    /// Where a delete goes as soon as the vendor's id is known.
    pub copies: Copies,
}

/// What the call is about and the open project, as they may be sent: plain lines that say no number, price, date, day or
/// percent ([`crate::terms::line`]). A driver without a field for them leaves them alone.
#[derive(Clone, Default, PartialEq, Eq)]
pub struct About {
    pub topic: Option<String>,
    pub project: Option<String>,
}

impl About {
    fn of(ask: &Ask<'_>) -> Self {
        About { topic: terms::line(ask.topic), project: terms::line(ask.project) }
    }

    /// The topic, then the project: those that are there.
    pub fn lines(&self) -> impl Iterator<Item = &str> {
        [&self.topic, &self.project].into_iter().flatten().map(String::as_str)
    }

    /// The lines as sentences, for a vendor with one free text: "The website. Harbor Foods shop." `None` without a line.
    pub fn sentences(&self) -> Option<String> {
        let sentences: Vec<String> = self.lines().map(|line| format!("{line}.")).collect();
        (!sentences.is_empty()).then(|| sentences.join(" "))
    }

    /// The same behind the one sentence that names what is spoken, as AssemblyAI's page asks: "Conversation in Urdu and
    /// English. The website." A language without a name in our list is not named.
    pub fn described(&self, language: &Language) -> Option<String> {
        let sentences = self.sentences()?;
        Some(match in_words(language) {
            Some(spoken) => format!("{spoken} {sentences}"),
            None => sentences,
        })
    }

    /// What all lines count as, in names ([`terms::line_as_terms`]).
    fn as_terms(&self) -> usize {
        self.lines().map(terms::line_as_terms).sum()
    }
}

impl fmt::Debug for About {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "About(topic: {}, project: {})", self.topic.is_some(), self.project.is_some())
    }
}

/// "Conversation in Arabic and English."
fn in_words(language: &Language) -> Option<String> {
    let name = language.name()?;
    Some(if language.english_inside { format!("Conversation in {name} and English.") } else { format!("Conversation in {name}.") })
}

/// The names that may be sent.
#[derive(Clone, Default, PartialEq, Eq)]
pub struct Terms(pub Vec<String>);

impl fmt::Debug for Terms {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Terms({})", self.0.len())
    }
}

/// What a driver gives back.
#[derive(Clone, Default, PartialEq)]
pub struct Answer {
    pub text: String,
    pub words: Vec<Word>,
    pub confidence: Option<f64>,
}

impl fmt::Debug for Answer {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Answer({} words, {:?})", self.words.len(), self.confidence)
    }
}

/// One vendor's request and answer.
pub trait Driver: Send + Sync {
    /// False for a language of [`Info::languages`] that the chosen model does not hear.
    fn hears(&self, _language: &Language) -> bool {
        true
    }

    /// For a vendor that keeps a copy: how long a call goes on in the background when nobody waits for its answer any
    /// more, to learn the id of the copy. As long as the vendor may work on a clip.
    fn linger(&self) -> Duration {
        LINGER
    }

    /// For a vendor that keeps a copy: whether a delete can also end well without a success. 410 is then "gone", and so is
    /// a 404 after a try of ours whose answer was lost; any other 404 never is. False where only a success counts: the
    /// address is a guess, or the vendor says 404 for other reasons too.
    fn missing_is_gone(&self) -> bool {
        true
    }

    /// For a vendor that can list what it keeps: the paths that delete the copies with our mark
    /// ([`crate::copies::OURS`]), all that are there now, in the order they must go. Never one without the mark: our
    /// customers' recordings may lie in the same account. `None` when the vendor has no such call.
    fn kept_copies(&self) -> Option<Pending<'_, Result<Vec<String>, EngineError>>> {
        None
    }

    fn send(&self, call: Call) -> Pending<'_, Result<Answer, EngineError>>;
}

/// A confidence as the shape has it: 0 to 1, or none at all when the vendor's number is no confidence.
pub fn confidence(value: Option<f64>) -> Option<f64> {
    value.filter(|v| (0.0..=1.0).contains(v))
}

/// The lowest of a clip's pieces that have a confidence: words, phrases or tokens. It is the clip's confidence; a mean would
/// hide one weak piece among many good ones.
pub fn lowest(pieces: impl IntoIterator<Item = Option<f64>>) -> Option<f64> {
    pieces.into_iter().filter_map(confidence).reduce(f64::min)
}

/// A time in milliseconds from a vendor's number; a negative one is the start of the clip.
pub fn millis(value: f64) -> u64 {
    // `as` keeps to the smallest and the largest number and makes NaN 0.
    value.round() as u64
}

/// The checks around every driver.
pub(crate) struct FrontDoor {
    pub(crate) info: &'static Info,
    pub(crate) model: &'static str,
    /// Or why there is none.
    pub(crate) driver: Result<Arc<dyn Driver>, EngineError>,
    pub(crate) has_key: bool,
    enabled: AtomicBool,
    pub(crate) time_limit: Duration,
    gate: Gate,
    /// Wait for a place at the gate instead of answering that the engine is busy.
    pub(crate) waits: bool,
    eraser: Eraser,
    clean_up: CleanUp,
}

impl fmt::Debug for FrontDoor {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ClipEngine")
            .field("id", &self.info.id)
            .field("model", &self.model)
            .field("built", &self.driver.is_ok())
            .field("enabled", &self.enabled.load(Ordering::Relaxed))
            .field("time_limit", &self.time_limit)
            .finish()
    }
}

impl FrontDoor {
    pub(crate) fn new(
        info: &'static Info,
        model: &'static str,
        driver: Result<Arc<dyn Driver>, EngineError>,
        http: Http,
        settings: &Settings,
    ) -> Self {
        let has_key = http.has_key();
        let eraser = Eraser::new(info.id, http, driver.as_ref().is_ok_and(|driver| driver.missing_is_gone()));
        FrontDoor {
            info,
            model,
            driver,
            has_key,
            enabled: AtomicBool::new(settings.enabled),
            time_limit: settings.time_limit(info.kind),
            gate: Gate::new(&settings.quota(info), settings.relays, 1),
            waits: false,
            eraser,
            clean_up: CleanUp::default(),
        }
    }

    /// Finds and deletes the copies that an earlier run forgot, now and again and again. Also while the engine is off: the
    /// switch stops the clips, not the deletes.
    pub(crate) fn keep_clean(&mut self, pace: Pace) {
        self.clean_up = CleanUp::at(pace);
        self.start_clean_up();
    }

    #[cfg(test)]
    pub(crate) fn lists_copies(&self) -> bool {
        self.driver.as_ref().is_ok_and(|driver| driver.kept_copies().is_some())
    }

    fn start_clean_up(&self) {
        if let (Ok(driver), true) = (&self.driver, self.has_key) {
            self.clean_up.start(driver, &self.eraser);
        }
    }

    /// The languages the chosen model hears; none without a driver.
    pub(crate) fn languages(&self) -> Vec<&'static str> {
        let hears = |code: &&str| self.driver.as_ref().is_ok_and(|driver| driver.hears(&Language::new(code, false)));
        self.info.languages.iter().copied().filter(hears).collect()
    }

    /// How long a call may still be under way after its answer, or the time limit.
    pub(crate) fn linger(&self) -> Duration {
        self.driver.as_ref().map_or(Duration::ZERO, |driver| driver.linger())
    }

    /// `sent` is set when the clip goes to the driver.
    async fn checked(&self, clip: &Clip, ask: &Ask<'_>, sent: &mut bool) -> Result<Heard, EngineError> {
        let driver = self.driver.as_ref().map_err(|closed| *closed)?;
        if !self.enabled.load(Ordering::Relaxed) {
            return Err(EngineError::Off);
        }
        let language = Language::new(ask.language, ask.english_inside);
        if !self.info.languages.contains(&language.code.as_str()) || !driver.hears(&language) {
            return Err(EngineError::Unsupported);
        }
        if !self.has_key {
            return Err(EngineError::Auth);
        }
        let clip_ms = clip.ms();
        if clip_ms < self.info.min_ms.max(1) {
            return Err(EngineError::TooShort);
        }
        if clip_ms > self.info.max_ms {
            return Err(EngineError::TooLarge);
        }
        let checked = terms::check(ask.terms, &self.info.terms);
        let about = About::of(ask);
        let terms_sent = checked.terms.len() + about.as_terms();
        let pass = if self.waits { self.gate.wait().await } else { self.gate.enter()? };

        *sent = true;
        let started = Instant::now();
        // What the engine is told, to know an answer that only says it back: the names, our lines, and the sentence a driver
        // may put before them.
        let mut names = checked.terms.clone();
        if about != About::default() {
            names.extend(about.lines().map(str::to_owned).chain(in_words(&language)));
        }
        let code = language.code.clone();
        let call = Call { clip: clip.clone(), language, terms: Terms(checked.terms), about, copies: self.eraser.copies() };
        let answer = answer::checked(self.in_time(Arc::clone(driver), call, (pass, ask.held.cloned())).await?, clip_ms, &code, &names)?;
        Ok(Heard {
            engine: self.info.id,
            model: self.model,
            text: answer.text,
            words: answer.words,
            confidence: answer.confidence,
            ms: elapsed_ms(started),
            billed_ms: self.info.price.billed_ms(clip_ms),
            cost_micro_usd: self.info.price.sound_cost(clip_ms, terms_sent),
            terms_dropped: checked.dropped,
        })
    }

    async fn in_time(
        &self,
        driver: Arc<dyn Driver>,
        call: Call,
        places: (Pass, Option<Held>),
    ) -> Result<Answer, EngineError> {
        let (busy, counter, gate) = (self.eraser.busy(), call.copies.counter(), self.gate.clone());
        let linger = driver.linger();
        let call = async move {
            let _busy = busy;
            // The call has its place until it is over, also when nobody waits for it any more.
            let _places = places;
            let answer = driver.send(call).await;
            gate.watch(&answer);
            answer
        };
        if !self.info.keeps_copy {
            // Nothing to clean up: at the time limit the call stops, and so does its cost.
            return tokio::time::timeout(self.time_limit, call).await.unwrap_or(Err(EngineError::Timeout));
        }
        let call = async move { tokio::time::timeout(linger, call).await.unwrap_or(Err(EngineError::Timeout)) };
        let call = tokio::spawn(copies::counting(counter, call));
        match tokio::time::timeout(self.time_limit, call).await {
            Ok(Ok(answer)) => answer,
            // The driver stopped badly: no answer from it.
            Ok(Err(_)) => Err(EngineError::BadAnswer),
            Err(_) => Err(EngineError::Timeout),
        }
    }
}

pub(crate) fn elapsed_ms(since: Instant) -> u64 {
    u64::try_from(since.elapsed().as_millis()).unwrap_or(u64::MAX)
}

impl ClipEngine for FrontDoor {
    fn info(&self) -> &'static Info {
        self.info
    }

    fn hear<'a>(&'a self, clip: &'a Clip, ask: &'a Ask<'a>) -> Pending<'a, Result<Heard, EngineError>> {
        Box::pin(async move { self.hear_and_tell(clip, ask).await.answer })
    }

    fn hear_and_tell<'a>(&'a self, clip: &'a Clip, ask: &'a Ask<'a>) -> Pending<'a, Told> {
        Box::pin(async move {
            let started = Instant::now();
            self.start_clean_up();
            let mut sent = false;
            let answer = self.checked(clip, ask, &mut sent).await;
            let status = answer.as_ref().map_or_else(|error| error.name(), |_| "ok");
            tracing::debug!(event = "engine_heard", engine = self.info.id, status, ms = elapsed_ms(started));
            Told { sent, answer }
        })
    }

    fn set_enabled(&self, enabled: bool) {
        self.enabled.store(enabled, Ordering::Relaxed);
    }

    fn copies_gone(&self, limit: Duration) -> Pending<'_, bool> {
        Box::pin(self.eraser.gone(limit))
    }

    fn copies_left(&self) -> u64 {
        self.eraser.left()
    }

    fn give_way(&self, wait: Duration) {
        self.gate.give_way(wait);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_number_that_is_no_confidence_is_none() {
        assert_eq!(confidence(Some(0.93)), Some(0.93));
        assert_eq!(confidence(Some(0.0)), Some(0.0));
        for no in [None, Some(1.2), Some(-0.1), Some(f64::NAN), Some(f64::INFINITY)] {
            assert_eq!(confidence(no), None);
        }
        assert_eq!((millis(240.4), millis(-3.0), millis(f64::NAN)), (240, 0, 0));
    }

    #[test]
    fn nothing_shows_the_words_or_the_names() {
        let word = Word { text: "secretword".into(), start_ms: 0, end_ms: 9, confidence: Some(0.5) };
        let heard = Heard {
            engine: "e",
            model: "m",
            text: "secretword".into(),
            words: vec![word.clone()],
            confidence: None,
            ms: 1,
            billed_ms: 1,
            cost_micro_usd: 1,
            terms_dropped: 0,
        };
        let answer = Answer { text: "secretword".into(), words: vec![word.clone()], confidence: None };
        let names = ["secretword".to_owned()];
        let shown = format!("{word:?} {heard:?} {answer:?} {:?} {:?}", Ask::new("ar", &names), Terms(names.to_vec()));
        assert!(!shown.contains("secretword"), "{shown}");
    }
}
