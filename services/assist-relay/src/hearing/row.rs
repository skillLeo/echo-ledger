//! The row of engines that may hear a line again: who is asked for a language, who comes next and when, and who rests.
//!
//! The first engine is asked at once. The next one is asked when the first has failed, or when it has not answered after
//! [`Seat::patience`]. The first is not stopped then: it is paid for, and its late answer may still show a doubt. At most
//! two hear a line at the same time, and after an answer that counts nobody else is asked.
//!
//! A company that fails twice in a row rests, and one that refuses our key rests until there is another key. Its engines
//! rest together: they share the account. What a company takes in a minute, and how long to stay away after its "too many"
//! (429), each engine knows itself (`madad_engines::quota`): it answers "busy" at once, and the next one is asked.

use std::collections::{HashMap, VecDeque};
use std::pin::Pin;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
use std::time::Duration;

use futures_util::stream::{FuturesUnordered, Stream, StreamExt, unfold};
use madad_engines::language::Language;
use madad_engines::{Ask, Clip, ClipEngine, EngineError, Heard};
use tokio::sync::oneshot;
use tokio::time::Instant;

use super::compare::is_of;
use super::marks::{EAR3, More};
use super::money::Money;
use super::numbers::Job;

/// A line is settled 1.5 s after its end and a clip takes about 0.6 s: a next engine asked later than this is too late.
pub const LONGEST_PATIENCE: Duration = Duration::from_millis(900);
/// Engines that hear one line at the same time.
const AT_ONCE: usize = 2;
/// Faults in a row, without an answer between them, before a company rests.
const FAULTS: u8 = 2;
const REST: Duration = Duration::from_secs(60);
/// A company that takes fewer lines a minute than this has no room for the spare ones: a few calls are enough to fill it.
const ROOM_A_MINUTE: u32 = 100;
/// The row of every language that has none of its own.
const OTHER: &str = "other";
/// Nobody waits longer than this to hear whether one more engine is wanted: a line is over after six seconds.
const MORE_WAIT: Duration = Duration::from_secs(6);

/// One engine in the row.
#[derive(Debug, Clone)]
pub struct Seat {
    pub engine: Arc<dyn ClipEngine>,
    /// How long it may take before the next one is asked too; never more than [`LONGEST_PATIENCE`].
    pub patience: Duration,
}

/// What there is to hear.
#[allow(
    missing_debug_implementations,
    reason = "sound and names are never printed"
)]
pub struct Question {
    pub clip: Clip,
    /// The language the live engine heard on this line.
    pub language: String,
    /// The speaker mixes English words in.
    pub english_inside: bool,
    /// The names of this call, the likeliest first.
    pub names: Vec<String>,
    /// Whose model the live engine is: one of the same family makes the same mistakes.
    pub not_family: Option<String>,
    /// A line of our user in which nothing can hurt. A company that takes only a few lines a minute keeps them for the others.
    pub spare: bool,
    /// What pays for it.
    pub money: Money,
}

/// The engines of this relay by language, the best first.
#[derive(Debug)]
pub struct Row {
    /// Each with the number of the key it has ([`Rests::new_key`]): this row keeps its keys, also when a newer row is there.
    seats: HashMap<&'static str, (Seat, u32)>,
    order: HashMap<String, Vec<String>>,
    rests: Arc<Rests>,
}

impl Row {
    /// `order`: ids of engines for `ar`, `ar+en` (Arabic with English in it), `ur`, ... and `other`. An engine that is
    /// named there and has no seat (switched off, no key) is passed over.
    pub fn new(seats: Vec<Seat>, order: HashMap<String, Vec<String>>, rests: Arc<Rests>) -> Self {
        let seats = seats
            .into_iter()
            .map(|seat| {
                let info = seat.engine.info();
                (info.id, (seat, rests.key(info.vendor)))
            })
            .collect();
        Row {
            seats,
            order,
            rests,
        }
    }

    /// Who may hear `question` now, the best first.
    fn who(&self, question: &Question) -> VecDeque<&(Seat, u32)> {
        let who = self.who_hears(&question.language, question.english_inside);
        let has_room = |seat: &Seat| !question.spare || seat.engine.info().quota.a_minute.is_none_or(|lines| lines >= ROOM_A_MINUTE);
        let wrote_it = |seat: &Seat| question.not_family.as_deref().is_some_and(|live| is_of(live, seat.engine.info().family));
        who.filter(|(seat, _)| !wrote_it(seat) && has_room(seat)).collect()
    }

    /// The engines that may listen to a line in this language again, the best first. One of the live engine's family is among
    /// them: who asks knows whose vote counts already.
    pub fn for_again(&self, language: &str, english_inside: bool) -> Vec<Arc<dyn ClipEngine>> {
        self.who_hears(language, english_inside)
            .map(|(seat, _)| Arc::clone(&seat.engine))
            .collect()
    }

    fn who_hears(
        &self,
        language: &str,
        english_inside: bool,
    ) -> impl Iterator<Item = &(Seat, u32)> {
        let code = Language::new(language, english_inside).code;
        let mixed = english_inside.then(|| format!("{code}+en"));
        let order = mixed
            .iter()
            .map(String::as_str)
            .chain([code.as_str(), OTHER])
            .find_map(|key| self.order.get(key));
        let may = move |(seat, _): &&(Seat, u32)| {
            let info = seat.engine.info();
            info.languages.contains(&code.as_str()) && !self.rests.rests(info.vendor)
        };
        order
            .into_iter()
            .flatten()
            .filter_map(|id| self.seats.get(id.as_str()))
            .filter(may)
    }

    /// No engine has a key.
    pub fn is_empty(&self) -> bool {
        self.seats.is_empty()
    }

    /// Whether anybody may hear `question` now. When not, the app need not wait.
    pub fn anybody(&self, question: &Question) -> bool {
        !self.who(question).is_empty()
    }

    /// Everything that is heard of `question`, as it comes; the end when nobody hears it any more. `counts` says whether
    /// an answer is one (words in the wrong letters are none). Dropping this stops the engines; a copy a company keeps is
    /// still deleted.
    pub fn hear<F>(
        &self,
        question: Question,
        counts: F,
    ) -> impl Stream<Item = Heard> + Send + use<F>
    where
        F: Fn(&Heard) -> bool + Send + 'static,
    {
        self.hear_until(question, counts, Arc::default())
    }

    /// The same, until `no_more`: from then on nobody else is asked, and only who has the clip already may still answer.
    pub fn hear_until<F>(
        &self,
        question: Question,
        counts: F,
        no_more: Arc<AtomicBool>,
    ) -> impl Stream<Item = Heard> + Send + use<F>
    where
        F: Fn(&Heard) -> bool + Send + 'static,
    {
        self.hear_and(question, counts, no_more, None)
    }

    /// The same, and `more` may bring the third ear ([`super::marks`]): it is asked about the first answer that counts, when nobody else
    /// has the clip then, and its yes asks that engine at once, when it is in this row. Never more than two at the same time, and never
    /// after `no_more`. When `more` is given away without a word, nobody else is asked.
    pub fn hear_and<F>(
        &self,
        question: Question,
        counts: F,
        no_more: Arc<AtomicBool>,
        more: Option<oneshot::Receiver<More>>,
    ) -> impl Stream<Item = Heard> + Send + use<F>
    where
        F: Fn(&Heard) -> bool + Send + 'static,
    {
        let round = Round {
            waiting: self.who(&question).into_iter().cloned().collect(),
            question: Arc::new(question),
            counts,
            rests: Arc::clone(&self.rests),
            hearing: FuturesUnordered::new(),
            next_at: None,
            answered: false,
            no_more,
            more,
            asking: None,
        };
        unfold(round, |mut round| async move {
            round.next().await.map(|heard| (heard, round))
        })
    }
}

/// The company, which of its keys it was asked with, and what it said.
type Hearing =
    Pin<Box<dyn Future<Output = (&'static str, u32, Result<Heard, EngineError>)> + Send>>;

/// One line on its way through the row.
struct Round<F> {
    waiting: VecDeque<(Seat, u32)>,
    question: Arc<Question>,
    counts: F,
    rests: Arc<Rests>,
    hearing: FuturesUnordered<Hearing>,
    /// When the next one is asked although nobody has failed.
    next_at: Option<Instant>,
    answered: bool,
    no_more: Arc<AtomicBool>,
    /// Who says whether one more engine is wanted after the first answer.
    more: Option<oneshot::Receiver<More>>,
    /// That question, while it is open.
    asking: Option<Pin<Box<dyn Future<Output = bool> + Send>>>,
}

/// The answer to the open question whether one more engine is wanted. Never, when nobody was asked.
async fn wanted(asking: &mut Option<Pin<Box<dyn Future<Output = bool> + Send>>>) -> bool {
    match asking {
        Some(open) => {
            let wants = open.await;
            *asking = None;
            wants
        }
        None => std::future::pending().await,
    }
}

impl<F: Fn(&Heard) -> bool> Round<F> {
    async fn next(&mut self) -> Option<Heard> {
        loop {
            if self.hearing.is_empty() && self.asking.is_none() && (self.answered || !self.ask_next()) {
                return None;
            }
            let room = !self.answered && !self.no_more.load(Ordering::Relaxed) && self.hearing.len() < AT_ONCE && !self.waiting.is_empty();
            tokio::select! {
                biased;
                Some((vendor, key, result)) = self.hearing.next() => {
                    self.rests.note(vendor, key, result.as_ref().map(|_| ()).map_err(|error| *error));
                    if let Some(heard) = result.ok().filter(|heard| (self.counts)(heard)) {
                        if !self.answered && self.hearing.is_empty() && !self.waiting.is_empty() && let Some(more) = self.more.take() {
                            let first = heard.clone();
                            self.asking = Some(Box::pin(async move {
                                match tokio::time::timeout(MORE_WAIT, more).await {
                                    Ok(Ok(more)) => more(first).await,
                                    _ => false,
                                }
                            }));
                        }
                        self.answered = true;
                        return Some(heard);
                    }
                }
                wants = wanted(&mut self.asking) => {
                    if wants {
                        self.ask_third();
                    }
                }
                () = until(self.next_at.filter(|_| room)) => {
                    self.ask_next();
                }
            }
        }
    }

    /// Asks the third ear, when it waits in this row and does not rest. Nobody else is asked in its place: only its words can vote.
    fn ask_third(&mut self) {
        let is_third = |(seat, _): &(Seat, u32)| seat.engine.info().family == EAR3;
        if let Some(third) = self.waiting.iter().position(is_third).and_then(|at| self.waiting.remove(at)) {
            self.waiting.clear();
            self.waiting.push_back(third);
            self.ask_next();
        }
    }

    /// Asks the next one that does not rest. False when there is none.
    fn ask_next(&mut self) -> bool {
        if self.no_more.load(Ordering::Relaxed) {
            return false;
        }
        while let Some((seat, key)) = self.waiting.pop_front() {
            let vendor = seat.engine.info().vendor;
            if self.rests.rests(vendor) {
                continue;
            }
            self.next_at = Some(Instant::now() + seat.patience.min(LONGEST_PATIENCE));
            let question = Arc::clone(&self.question);
            self.hearing.push(Box::pin(async move {
                let ask = Ask::new(&question.language, &question.names)
                    .with_english(question.english_inside);
                let money = &question.money;
                let told = money
                    .hear(Job::Ear2, &*seat.engine, &question.clip, &ask)
                    .await;
                (vendor, key, told.answer)
            }));
            return true;
        }
        false
    }
}

async fn until(at: Option<Instant>) {
    match at {
        Some(at) => tokio::time::sleep_until(at).await,
        None => std::future::pending().await,
    }
}

/// The companies that are left in peace for a while. One for the relay, for all calls together.
#[derive(Debug, Default)]
pub struct Rests(Mutex<HashMap<&'static str, Rest>>);

#[derive(Debug, Default)]
struct Rest {
    faults: u8,
    until: Option<Instant>,
    /// The company does not take our key.
    no_key: bool,
    /// Counts its keys: a line that was asked with an older one says nothing about the one of now.
    key: u32,
}

impl Rests {
    fn all(&self) -> MutexGuard<'_, HashMap<&'static str, Rest>> {
        self.0.lock().unwrap_or_else(PoisonError::into_inner)
    }

    fn rests(&self, vendor: &str) -> bool {
        self.all().get(vendor).is_some_and(|rest| {
            rest.no_key || rest.until.is_some_and(|until| until > Instant::now())
        })
    }

    /// A company has another key now.
    pub fn new_key(&self, vendor: &str) {
        if let Some(rest) = self.all().get_mut(vendor) {
            rest.no_key = false;
            rest.key = rest.key.wrapping_add(1);
        }
    }

    fn key(&self, vendor: &'static str) -> u32 {
        self.all().entry(vendor).or_default().key
    }

    fn note(&self, vendor: &'static str, key: u32, result: Result<(), EngineError>) {
        let mut all = self.all();
        let rest = all.entry(vendor).or_default();
        match result {
            Ok(()) => {
                rest.faults = 0;
                return;
            }
            // They say nothing about the company: this clip or this language was not for it (a person who speaks another
            // language than their line says must not take an engine from everybody else's calls), our own settings keep it
            // closed, or it is busy, which ends by itself.
            Err(
                EngineError::Off
                | EngineError::NotBuilt
                | EngineError::NotOptedOut
                | EngineError::NotForCustomers
                | EngineError::Unsupported
                | EngineError::BadAsk
                | EngineError::TooShort
                | EngineError::TooLarge
                | EngineError::BadAnswer
                | EngineError::Refused(400 | 413 | 415 | 422)
                | EngineError::RateLimited { .. },
            ) => return,
            Err(EngineError::Auth) if key != rest.key => return,
            Err(EngineError::Auth) => {
                rest.no_key = true;
                tracing::warn!(event = "ear_rests", vendor, why = "key");
                return;
            }
            Err(EngineError::Timeout | EngineError::Refused(_) | EngineError::Network) => {
                // After a rest one more fault is enough: the number goes back to 0 only with an answer.
                rest.faults = rest.faults.saturating_add(1);
                if rest.faults < FAULTS {
                    return;
                }
            }
        }
        rest.until = Some(Instant::now() + REST);
        tracing::warn!(
            event = "ear_rests",
            vendor,
            why = result.err().map(EngineError::name),
            seconds = REST.as_secs()
        );
    }
}

#[cfg(test)]
#[allow(clippy::unwrap_used, reason = "tests")]
mod tests {
    use std::sync::atomic::{AtomicUsize, Ordering};

    use madad_engines::Info;
    use madad_engines::engine::Pending;
    use madad_engines::registry;

    use super::*;

    const ROW: [(&str, &[&str]); 4] = [
        ("ar", &["mai-2.5", "sada", "munsit", "scribe-v3"]),
        ("ar+en", &["mai-2.5", "munsit-en-ar", "scribe-v3", "sada"]),
        (
            "ur",
            &["mai-2.5", "gpt-transcribe", "scribe-v3", "groq-whisper"],
        ),
        ("other", &["mai-2.5", "gpt-transcribe", "scribe-v3"]),
    ];

    /// An engine that answers its own name after a while, or fails, or never comes back.
    #[derive(Debug)]
    struct Pretend {
        info: &'static Info,
        after_ms: Mutex<u64>,
        fails: Mutex<Option<EngineError>>,
        asked: AtomicUsize,
        stopped: Arc<AtomicUsize>,
    }

    const NEVER: u64 = 3_600_000;

    /// Counts a question that was let go before its answer.
    struct Guard(Arc<AtomicUsize>, bool);

    impl Drop for Guard {
        fn drop(&mut self) {
            if !self.1 {
                self.0.fetch_add(1, Ordering::Relaxed);
            }
        }
    }

    impl ClipEngine for Pretend {
        fn info(&self) -> &'static Info {
            self.info
        }

        fn hear<'a>(
            &'a self,
            _: &'a Clip,
            ask: &'a Ask<'a>,
        ) -> Pending<'a, Result<Heard, EngineError>> {
            self.asked.fetch_add(1, Ordering::Relaxed);
            let (after, fails) = (*self.after_ms.lock().unwrap(), *self.fails.lock().unwrap());
            Box::pin(async move {
                let mut guard = Guard(Arc::clone(&self.stopped), false);
                tokio::time::sleep(Duration::from_millis(after)).await;
                guard.1 = true;
                match fails {
                    Some(error) => Err(error),
                    None => Ok(Heard {
                        engine: self.info.id,
                        model: self.info.models[0],
                        text: format!("{} {}", ask.language, ask.terms.join(" ")),
                        words: Vec::new(),
                        confidence: None,
                        ms: after,
                        billed_ms: 0,
                        cost_micro_usd: 0,
                        terms_dropped: 0,
                    }),
                }
            })
        }

        fn set_enabled(&self, _: bool) {}

        fn copies_gone(&self, _: Duration) -> Pending<'_, bool> {
            Box::pin(std::future::ready(true))
        }

        fn copies_left(&self) -> u64 {
            0
        }

        fn give_way(&self, _: Duration) {}
    }

    /// The whole row with pretend engines, each answering after 600 ms.
    struct Stage {
        row: Row,
        engines: HashMap<&'static str, Arc<Pretend>>,
    }

    fn stage() -> Stage {
        let ids = [
            "mai-2.5",
            "sada",
            "munsit",
            "munsit-en-ar",
            "scribe-v3",
            "gpt-transcribe",
            "groq-whisper",
        ];
        let engines: HashMap<_, _> = ids
            .map(|id| {
                let info = registry::info(id).unwrap();
                let engine = Pretend {
                    info,
                    after_ms: Mutex::new(600),
                    fails: Mutex::default(),
                    asked: AtomicUsize::new(0),
                    stopped: Arc::default(),
                };
                (info.id, Arc::new(engine))
            })
            .into_iter()
            .collect();
        let seats = engines
            .values()
            .map(|engine| Seat {
                engine: Arc::clone(engine) as _,
                patience: LONGEST_PATIENCE,
            })
            .collect();
        let order = ROW
            .map(|(key, ids)| {
                (
                    key.to_owned(),
                    ids.iter().map(|id| (*id).to_owned()).collect(),
                )
            })
            .into();
        Stage {
            row: Row::new(seats, order, Arc::default()),
            engines,
        }
    }

    impl Stage {
        fn answers_after(&self, id: &str, ms: u64) -> &Self {
            *self.engines[id].after_ms.lock().unwrap() = ms;
            self
        }

        fn fails(&self, id: &str, error: impl Into<Option<EngineError>>) -> &Self {
            *self.engines[id].fails.lock().unwrap() = error.into();
            self
        }

        fn asked(&self, id: &str) -> usize {
            self.engines[id].asked.load(Ordering::Relaxed)
        }

        fn who(&self, question: &Question) -> Vec<&'static str> {
            self.row
                .who(question)
                .iter()
                .map(|(seat, _)| seat.engine.info().id)
                .collect()
        }

        /// Everything that is heard, each with the time since the question.
        async fn hear(&self, question: Question) -> Vec<(&'static str, u64)> {
            let from = Instant::now();
            let heard = self
                .row
                .hear(question, |_| true)
                .map(|heard| (heard.engine, from.elapsed().as_millis() as u64));
            heard.collect().await
        }
    }

    fn line(language: &str) -> Question {
        Question {
            clip: Clip::new(vec![1_i16; 16_000]),
            language: language.to_owned(),
            english_inside: false,
            names: Vec::new(),
            not_family: Some("soniox".to_owned()),
            spare: false,
            money: Money::of(50),
        }
    }

    #[test]
    fn a_language_has_its_own_row() {
        let stage = stage();
        assert_eq!(
            stage.who(&line("ar-AE")),
            ["mai-2.5", "sada", "munsit", "scribe-v3"]
        );
        assert_eq!(
            stage.who(&Question {
                english_inside: true,
                ..line("ar")
            }),
            ["mai-2.5", "munsit-en-ar", "scribe-v3", "sada"]
        );
        assert_eq!(
            stage.who(&Question {
                english_inside: true,
                ..line("ur")
            }),
            ["mai-2.5", "gpt-transcribe", "scribe-v3", "groq-whisper"]
        );
        assert_eq!(
            stage.who(&line("fr"))[0],
            "mai-2.5",
            "the row of all others"
        );
        assert!(
            stage.who(&line("xx")).is_empty(),
            "nobody hears this language"
        );
        assert!(!stage.row.anybody(&line("xx")) && stage.row.anybody(&line("en")));
        // An engine of the live engine's family is no second opinion.
        assert_eq!(
            stage.who(&Question {
                not_family: Some("microsoft".into()),
                ..line("ar")
            })[0],
            "sada"
        );
        // One without a seat is passed over.
        let order = HashMap::from([(
            "ar".to_owned(),
            vec!["soniox-async-v6".to_owned(), "sada".to_owned()],
        )]);
        let seats = vec![stage.row.seats["sada"].0.clone()];
        assert_eq!(
            Row::new(seats, order, Arc::default())
                .who(&line("ar"))
                .len(),
            1
        );
    }

    #[tokio::test(start_paused = true)]
    async fn one_that_answers_in_time_is_the_only_one_asked() {
        let stage = stage();
        stage.answers_after("mai-2.5", 899);
        assert_eq!(stage.hear(line("ar")).await, [("mai-2.5", 899)]);
        assert_eq!(stage.asked("sada"), 0);
    }

    #[tokio::test(start_paused = true)]
    async fn a_late_one_is_not_stopped_and_the_next_is_asked_beside_it() {
        let stage = stage();
        stage.answers_after("mai-2.5", 2_000);
        assert_eq!(
            stage.hear(line("ar")).await,
            [("sada", 1_500), ("mai-2.5", 2_000)]
        );
        assert_eq!(
            (stage.asked("munsit"), stage.asked("scribe-v3")),
            (0, 0),
            "there is an answer: nobody else is asked"
        );
    }

    #[tokio::test(start_paused = true)]
    async fn at_most_two_hear_a_line_at_the_same_time() {
        let stage = stage();
        for id in ["mai-2.5", "sada", "munsit", "scribe-v3"] {
            stage.answers_after(id, NEVER);
        }
        let nothing = tokio::time::timeout(Duration::from_secs(6), stage.hear(line("ar"))).await;
        assert!(nothing.is_err());
        assert_eq!(
            ["mai-2.5", "sada", "munsit", "scribe-v3"].map(|id| stage.asked(id)),
            [1, 1, 0, 0]
        );
        assert_eq!(
            ["mai-2.5", "sada"].map(|id| stage.engines[id].stopped.load(Ordering::Relaxed)),
            [1, 1],
            "let go with the line"
        );
    }

    #[tokio::test(start_paused = true)]
    async fn after_a_fault_the_next_is_asked_at_once() {
        let stage = stage();
        stage
            .answers_after("mai-2.5", 100)
            .fails("mai-2.5", EngineError::Network);
        stage
            .answers_after("sada", 200)
            .fails("sada", EngineError::Refused(500));
        assert_eq!(stage.hear(line("ar")).await, [("munsit", 900)]);

        for id in ["munsit", "scribe-v3"] {
            stage.fails(id, EngineError::BadAnswer);
        }
        assert_eq!(
            stage.hear(line("ar")).await,
            [],
            "nobody is left: no answer, and no wait"
        );
    }

    #[tokio::test(start_paused = true)]
    async fn an_answer_that_does_not_count_is_none() {
        let stage = stage();
        let heard: Vec<_> = stage
            .row
            .hear(line("ar"), |heard| heard.engine != "mai-2.5")
            .map(|heard| heard.engine)
            .collect()
            .await;
        assert_eq!(heard, ["sada"]);
        assert!(
            stage.who(&line("ar")).contains(&"mai-2.5"),
            "it answered, so it does not rest"
        );
    }

    #[tokio::test(start_paused = true)]
    async fn an_engine_can_have_less_patience_and_never_more_than_the_line_allows() {
        for (patience_ms, second_after) in [(300, 900), (5_000, 1_500)] {
            let stage = stage();
            stage.answers_after("mai-2.5", NEVER);
            let mut seats: Vec<Seat> = stage
                .row
                .seats
                .values()
                .map(|(seat, _)| seat.clone())
                .collect();
            for seat in &mut seats {
                seat.patience = Duration::from_millis(patience_ms);
            }
            let row = Row::new(seats, stage.row.order.clone(), Arc::default());
            let from = Instant::now();
            let mut heard = Box::pin(row.hear(line("ar"), |_| true));
            assert_eq!(heard.next().await.unwrap().engine, "sada");
            assert_eq!(from.elapsed(), Duration::from_millis(second_after));
        }
    }

    #[test]
    fn a_company_with_little_room_is_not_asked_for_a_spare_line() {
        let stage = stage();
        for language in ["ar", "ur", "en"] {
            let who = |spare: bool| stage.who(&Question { spare, ..line(language) });
            let small = |ids: &[&str]| ids.contains(&"groq-whisper");
            let (all, spare) = (who(false), who(true));
            assert_eq!(small(&all), language == "ur", "{all:?}");
            let others: Vec<_> = all.iter().filter(|id| **id != "groq-whisper").copied().collect();
            assert_eq!(spare, others, "{language}: everybody else is, in the same order");
        }
    }

    #[tokio::test(start_paused = true)]
    async fn two_faults_in_a_row_are_a_rest_of_a_minute() {
        let stage = stage();
        stage.answers_after("mai-2.5", 0);
        stage
            .fails("mai-2.5", EngineError::Timeout)
            .hear(line("ar"))
            .await;
        stage.fails("mai-2.5", None).hear(line("ar")).await;
        stage
            .fails("mai-2.5", EngineError::Network)
            .hear(line("ar"))
            .await;
        assert_eq!(
            stage.who(&line("ar"))[0],
            "mai-2.5",
            "an answer between two faults: no rest"
        );

        stage.hear(line("ar")).await;
        assert_eq!(stage.who(&line("ar"))[0], "sada");
        tokio::time::advance(Duration::from_secs(61)).await;
        assert_eq!(stage.who(&line("ar"))[0], "mai-2.5");
        stage.hear(line("ar")).await;
        assert_eq!(
            stage.who(&line("ar"))[0],
            "sada",
            "one fault after a rest is enough"
        );
        tokio::time::advance(Duration::from_secs(61)).await;
        stage.fails("mai-2.5", None).hear(line("ar")).await;
        stage
            .fails("mai-2.5", EngineError::Network)
            .hear(line("ar"))
            .await;
        assert_eq!(
            stage.who(&line("ar"))[0],
            "mai-2.5",
            "an answer after a rest wipes the slate"
        );
    }

    #[tokio::test(start_paused = true)]
    async fn a_busy_one_is_passed_over_at_once_and_asked_again_with_the_next_line() {
        let stage = stage();
        let retry_after = Some(Duration::from_secs(30));
        stage
            .answers_after("mai-2.5", 0)
            .fails("mai-2.5", EngineError::RateLimited { retry_after });
        for lines in 1..=3 {
            assert_eq!(stage.hear(line("ar")).await, [("sada", 600)]);
            assert_eq!(
                stage.asked("mai-2.5"),
                lines,
                "it knows itself when it has room"
            );
        }
    }

    #[tokio::test(start_paused = true)]
    async fn a_refused_key_rests_until_there_is_another() {
        let stage = stage();
        stage
            .fails("mai-2.5", EngineError::Auth)
            .hear(line("ar"))
            .await;
        tokio::time::advance(Duration::from_secs(100_000)).await;
        assert_eq!(stage.who(&line("ar"))[0], "sada");
        stage.row.rests.new_key("Munsit");
        assert_eq!(stage.who(&line("ar"))[0], "sada");
        stage.row.rests.new_key("Microsoft");
        assert_eq!(stage.who(&line("ar"))[0], "mai-2.5");
    }

    #[tokio::test(start_paused = true)]
    async fn a_late_no_to_the_old_key_does_not_shut_out_the_new_one() {
        let stage = stage();
        stage
            .answers_after("mai-2.5", 500)
            .fails("mai-2.5", EngineError::Auth);
        let line_before = stage.hear(line("ur"));
        let new_key = async {
            tokio::time::sleep(Duration::from_millis(100)).await;
            stage.row.rests.new_key("Microsoft");
        };
        tokio::join!(line_before, new_key);
        assert_eq!(stage.who(&line("ur")).first(), Some(&"mai-2.5"));
    }

    #[tokio::test(start_paused = true)]
    async fn a_clip_that_is_not_for_an_engine_says_nothing_about_the_company() {
        let stage = stage();
        for error in [
            EngineError::TooShort,
            EngineError::TooLarge,
            EngineError::Unsupported,
            EngineError::Off,
            EngineError::NotBuilt,
            EngineError::NotForCustomers,
            EngineError::BadAnswer,
            EngineError::Refused(400),
        ] {
            for _ in 0..10 {
                stage.fails("mai-2.5", error).hear(line("ar")).await;
            }
            assert_eq!(stage.who(&line("ar"))[0], "mai-2.5", "{error:?}");
        }
    }

    #[tokio::test(start_paused = true)]
    async fn a_company_that_is_down_or_not_paid_rests() {
        for error in [
            EngineError::Timeout,
            EngineError::Network,
            EngineError::Refused(402),
            EngineError::Refused(503),
        ] {
            let stage = stage();
            for _ in 0..2 {
                stage.fails("mai-2.5", error).hear(line("ar")).await;
            }
            assert_eq!(stage.who(&line("ar"))[0], "sada", "{error:?}");
        }
    }

    #[tokio::test(start_paused = true)]
    async fn a_company_that_began_to_rest_is_not_asked_by_a_line_that_waits() {
        let stage = stage();
        stage.answers_after("mai-2.5", NEVER);
        let mut heard = Box::pin(stage.row.hear(line("ar"), |_| true));
        assert!(
            tokio::time::timeout(Duration::from_millis(500), heard.next())
                .await
                .is_err()
        );
        stage.row.rests.note("EchoNova", 0, Err(EngineError::Auth));
        assert_eq!(heard.next().await.unwrap().engine, "munsit");
        assert_eq!(stage.asked("sada"), 0);
    }

    /// What the row makes of an engine that is late for 4 lines of 100 and fails for 3. How fast the engines really are is
    /// measured with real sound, not here.
    #[tokio::test(start_paused = true)]
    async fn an_engine_that_is_late_or_fails_now_and_then_keeps_no_line_waiting() {
        let stage = stage();
        stage.answers_after("gpt-transcribe", 280);
        for n in 0..1_000 {
            let (after_ms, fails) = match n % 100 {
                0 | 25 | 50 | 75 => (3_000, None),
                10 | 40 | 70 => (200, Some(EngineError::Network)),
                other => (500 + other * 3, None),
            };
            stage
                .answers_after("mai-2.5", after_ms)
                .fails("mai-2.5", fails);
            let from = Instant::now();
            let first = std::pin::pin!(stage.row.hear(line("en"), |_| true))
                .next()
                .await;
            assert!(first.is_some(), "line {n}");
            assert!(
                from.elapsed() <= Duration::from_millis(1_200),
                "line {n}: {:?}",
                from.elapsed()
            );
        }
        let (first, second) = (stage.asked("mai-2.5"), stage.asked("gpt-transcribe"));
        assert_eq!(
            (first, second),
            (1_000, 70),
            "a second clip only for those lines"
        );
    }

    #[tokio::test(start_paused = true)]
    async fn the_language_and_the_names_reach_the_engine() {
        let stage = stage();
        let question = Question {
            names: vec!["Rahim".to_owned(), "Al Noor".to_owned()],
            ..line("ar")
        };
        let heard: Vec<_> = stage
            .row
            .hear(question, |_| true)
            .map(|heard| heard.text)
            .collect()
            .await;
        assert_eq!(heard, ["ar Rahim Al Noor"]);
    }

    // ---- One more ear after the first answer ([`Row::hear_and`]) ----

    /// Somebody who says this about the first answer, and how often he was asked.
    fn more(wants: bool) -> (Option<oneshot::Receiver<More>>, Arc<AtomicUsize>) {
        let (tell, told) = oneshot::channel();
        let asked = Arc::new(AtomicUsize::new(0));
        let count = Arc::clone(&asked);
        let says: More = Box::new(move |_| {
            count.fetch_add(1, Ordering::Relaxed);
            Box::pin(async move { wants })
        });
        assert!(tell.send(says).is_ok());
        (Some(told), asked)
    }

    impl Stage {
        async fn hear_and(&self, question: Question, more: Option<oneshot::Receiver<More>>) -> Vec<(&'static str, u64)> {
            let from = Instant::now();
            let heard = self.row.hear_and(question, |_| true, Arc::default(), more);
            heard.map(|heard| (heard.engine, from.elapsed().as_millis() as u64)).collect().await
        }
    }

    #[tokio::test(start_paused = true)]
    async fn a_yes_about_the_first_answer_brings_the_third_ear_and_nobody_else() {
        let stage = stage();
        let (wants, asked) = more(true);
        assert_eq!(stage.hear_and(line("ur"), wants).await, [("mai-2.5", 600), ("gpt-transcribe", 1_200)]);
        assert_eq!(asked.load(Ordering::Relaxed), 1);
        assert_eq!((stage.asked("scribe-v3"), stage.asked("groq-whisper")), (0, 0));

        // The row of this language has no third ear: nobody is asked in its place.
        let arabic = super::tests::stage();
        assert_eq!(arabic.hear_and(line("ar"), more(true).0).await, [("mai-2.5", 600)]);
        assert_eq!((arabic.asked("sada"), arabic.asked("munsit"), arabic.asked("scribe-v3")), (0, 0, 0));
    }

    #[tokio::test(start_paused = true)]
    async fn a_no_and_no_word_at_all_bring_nobody() {
        let (_, gone) = oneshot::channel::<More>();
        for wants in [more(false).0, Some(gone), None] {
            let stage = stage();
            assert_eq!(stage.hear_and(line("ur"), wants).await, [("mai-2.5", 600)]);
            assert_eq!(stage.asked("gpt-transcribe"), 0);
        }
        // Somebody who never says a word keeps the line for a few seconds and no longer.
        let (tell, told) = oneshot::channel::<More>();
        let (silent, from) = (stage(), Instant::now());
        assert_eq!(silent.hear_and(line("ur"), Some(told)).await, [("mai-2.5", 600)]);
        assert_eq!(from.elapsed(), Duration::from_millis(600) + MORE_WAIT);
        assert_eq!(silent.asked("gpt-transcribe"), 0);
        drop(tell);
    }

    #[tokio::test(start_paused = true)]
    async fn nobody_asks_about_one_more_ear_while_another_one_has_the_clip() {
        // The first one is late, so the next of the row hears beside it, as on every other day. Two have the clip: that is all.
        let stage = stage();
        stage.answers_after("mai-2.5", 2_000);
        let (wants, asked) = more(true);
        assert_eq!(stage.hear_and(line("ur"), wants).await, [("gpt-transcribe", 1_500), ("mai-2.5", 2_000)]);
        assert_eq!(asked.load(Ordering::Relaxed), 0);
        assert_eq!((stage.asked("gpt-transcribe"), stage.asked("scribe-v3"), stage.asked("groq-whisper")), (1, 0, 0));
    }

    #[tokio::test(start_paused = true)]
    async fn the_third_ear_is_not_asked_after_the_end_and_not_without_money() {
        // The line was taken back while somebody thought about one more ear.
        let (stage, no_more) = (stage(), Arc::new(AtomicBool::new(false)));
        let (tell, told) = oneshot::channel();
        let over = Arc::clone(&no_more);
        let says: More = Box::new(move |_| {
            over.store(true, Ordering::Relaxed);
            Box::pin(async { true })
        });
        assert!(tell.send(says).is_ok());
        let heard: Vec<_> = stage.row.hear_and(line("ur"), |_| true, no_more, Some(told)).map(|heard| heard.engine).collect().await;
        assert_eq!((heard, stage.asked("gpt-transcribe")), (vec!["mai-2.5"], 0));

        // The money of the call is gone after the first answer: the third ear waits at the same door as everybody.
        let (poor, question) = (super::tests::stage(), line("ur"));
        let money = question.money.clone();
        let (tell, told) = oneshot::channel();
        let says: More = Box::new(move |_| {
            money.ticket(Some(0), i64::MAX);
            Box::pin(async { true })
        });
        assert!(tell.send(says).is_ok());
        assert_eq!(poor.hear_and(question, Some(told)).await, [("mai-2.5", 600)]);
        assert_eq!(poor.asked("gpt-transcribe"), 0);
    }
}
