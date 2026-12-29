//! The listen-again loop with pretend engines and a pretend clock: six seconds pass in no time, and an answer comes
//! exactly when a test says so. The sentences are invented.
#![allow(clippy::unwrap_used, clippy::expect_used, clippy::panic)]

use std::collections::{HashMap, HashSet, VecDeque};
use std::fmt;
use std::pin::{Pin, pin};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, LazyLock, Mutex};
use std::task::{Context, Poll, Wake, Waker};
use std::time::Duration;

use madad_core::compare::{Doubt, two_ears};
use madad_core::key_facts::{Fact, read};
use madad_core::listen_again::{self, LIMIT_MS, Options};
use madad_core::settle::word_doubt;
use madad_core::value::Value;
use madad_engines::again::{
    Again, Checking, Clips, Clock, Done, Ear, Highest, InCall, Limit, Place, Side, State, Why, sound_alike,
};
use madad_engines::engine::{Pending, Word};
use madad_engines::info::Info;
use madad_engines::judge::{Bill, MAX_OUTPUT_TOKENS, NoVerdict};
use madad_engines::price::{Price, Rate};
use madad_engines::testing::{PretendVendor, Reply};
use madad_engines::{Ask, Choice, Clip, ClipEngine, EngineError, Heard, Judge, JudgeAsk, Verdict, registry};
use serde_json::Value as J;

// ---------------------------------------------------------------- the pretend clock

/// Stands still while anything can still happen, then goes to the next moment somebody waits for.
#[derive(Debug, Default)]
struct PretendClock {
    now: Mutex<i64>,
    waiting: Mutex<Vec<i64>>,
    /// How much later it wakes up the next time: a machine that was asleep.
    oversleeps: Mutex<i64>,
}

impl Clock for PretendClock {
    fn now_ms(&self) -> i64 {
        *self.now.lock().unwrap()
    }

    fn sleep_until(&self, at_ms: i64) -> Pending<'_, ()> {
        Box::pin(std::future::poll_fn(move |_| {
            if self.now_ms() >= at_ms {
                return Poll::Ready(());
            }
            self.waiting.lock().unwrap().push(at_ms);
            Poll::Pending
        }))
    }
}

#[derive(Default)]
struct Woken(AtomicBool);

impl Wake for Woken {
    fn wake(self: Arc<Self>) {
        self.0.store(true, Ordering::Relaxed);
    }
}

impl PretendClock {
    /// Runs a future to its end. Everything that waits is asked again after each step.
    fn run<T>(&self, future: impl Future<Output = T>) -> T {
        let mut future = pin!(future);
        let woken = Arc::new(Woken::default());
        let waker = Waker::from(Arc::clone(&woken));
        loop {
            self.waiting.lock().unwrap().clear();
            if let Poll::Ready(value) = future.as_mut().poll(&mut Context::from_waker(&waker)) {
                return value;
            }
            if woken.0.swap(false, Ordering::Relaxed) {
                continue; // one part has woken another one: that happens now, not later
            }
            let next = self.waiting.lock().unwrap().iter().copied().min().expect("somebody waits for a moment");
            *self.now.lock().unwrap() = next.saturating_add(std::mem::take(&mut *self.oversleeps.lock().unwrap()));
        }
    }
}

/// Several futures at the same time.
async fn all<'a, T>(mut futures: Vec<Pin<Box<dyn Future<Output = T> + 'a>>>) -> Vec<T> {
    let mut values: Vec<Option<T>> = futures.iter().map(|_| None).collect();
    std::future::poll_fn(|cx| {
        for (future, value) in futures.iter_mut().zip(&mut values) {
            if value.is_none()
                && let Poll::Ready(ready) = future.as_mut().poll(cx)
            {
                *value = Some(ready);
            }
        }
        if values.iter().all(Option::is_some) { Poll::Ready(()) } else { Poll::Pending }
    })
    .await;
    values.into_iter().flatten().collect()
}

// ---------------------------------------------------------------- the pretend engines

/// The rows of the registry, each as if its driver were written.
static INFOS: LazyLock<HashMap<&str, &'static Info>> = LazyLock::new(|| {
    let build = registry::info("assemblyai-sync").unwrap().build;
    let built = |info: &Info| -> &'static Info { if info.is_built() { Box::leak(Box::new(*info)) } else { Box::leak(Box::new(Info { build, ..*info })) } };
    registry::ALL.iter().map(|info| (info.id, built(info))).collect()
});

fn info(id: &str) -> &'static Info {
    INFOS[id]
}

#[derive(Clone)]
enum Says {
    Words(String),
    Fails(EngineError),
    Never,
}

fn words(text: &str) -> Says {
    Says::Words(text.to_owned())
}

/// "|300 The price |900 is": the words of an answer with their times in the clip. A mark says when the next word begins, and each word lasts 200
/// ms. Without a mark at its beginning the engine gives no times.
fn with_times(marked: &str) -> (String, Vec<Word>) {
    let mut at = None;
    let (mut said, mut words) = (Vec::new(), Vec::new());
    for word in marked.split_whitespace() {
        if let Some(ms) = word.strip_prefix('|') {
            at = Some(ms.parse::<u64>().unwrap());
            continue;
        }
        said.push(word);
        if let Some(start_ms) = at {
            at = Some(start_ms + 200);
            words.push(Word { text: word.to_owned(), start_ms, end_ms: start_ms + 200, confidence: None });
        }
    }
    if words.is_empty() { (marked.to_owned(), words) } else { (said.join(" "), words) }
}

/// What an engine or a judge was asked.
#[derive(Clone, Debug)]
struct Asked {
    at: i64,
    clip_ms: u64,
    /// For a judge: the sentence and both readings.
    texts: Vec<String>,
    names: usize,
}

struct Pretend {
    info: &'static Info,
    clock: Arc<PretendClock>,
    says: Mutex<VecDeque<(i64, Says)>>,
    asked: Mutex<Vec<Asked>>,
    /// How many answers it has given.
    answered: Mutex<usize>,
}

impl fmt::Debug for Pretend {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(self.info.id)
    }
}

impl Pretend {
    fn with(clock: &Arc<PretendClock>, info: &'static Info, says: impl IntoIterator<Item = (i64, Says)>) -> Arc<Pretend> {
        let says = Mutex::new(says.into_iter().collect());
        Arc::new(Pretend { info, clock: Arc::clone(clock), says, asked: Mutex::default(), answered: Mutex::default() })
    }

    /// The next answer, after its time. An engine that has none left never answers.
    async fn next(&self, asked: Asked) -> Says {
        let (after, says) = self.says.lock().unwrap().pop_front().unwrap_or((0, Says::Never));
        let at = asked.at + after;
        self.asked.lock().unwrap().push(asked);
        self.clock.sleep_until(if matches!(says, Says::Never) { i64::MAX } else { at }).await;
        *self.answered.lock().unwrap() += 1;
        says
    }

    fn asked(&self) -> Vec<Asked> {
        self.asked.lock().unwrap().clone()
    }
}

impl ClipEngine for Pretend {
    fn info(&self) -> &'static Info {
        self.info
    }

    fn hear<'a>(&'a self, clip: &'a Clip, ask: &'a Ask<'a>) -> Pending<'a, Result<Heard, EngineError>> {
        Box::pin(async move {
            let asked = Asked { at: self.clock.now_ms(), clip_ms: clip.ms(), texts: Vec::new(), names: ask.terms.len() };
            match self.next(asked).await {
                Says::Words(text) => {
                    let (text, words) = with_times(&text);
                    Ok(Heard {
                        engine: self.info.id,
                        model: "pretend",
                        text,
                        words,
                        confidence: None,
                        ms: 0,
                        billed_ms: clip.ms(),
                        cost_micro_usd: self.info.price.sound_cost(clip.ms(), 0),
                        terms_dropped: 0,
                    })
                }
                Says::Fails(error) => Err(error),
                Says::Never => unreachable!("nobody waits so long"),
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

/// What a judge that hears `text` says to two readings. `!not`: it hears no "not".
fn choice(text: &str, a: &str, b: &str) -> Choice {
    let fits = |reading: &str| match text.strip_prefix('!') {
        Some(lost) => !reading.contains(lost),
        None => reading.contains(text),
    };
    match (text.is_empty(), fits(a), fits(b)) {
        (true, ..) => Choice::CannotTell,
        (_, true, false) => Choice::A,
        (_, false, true) => Choice::B,
        _ => Choice::Other(text.to_owned()),
    }
}

/// It chooses the reading whose words it hears.
impl Judge for Pretend {
    fn info(&self) -> &'static Info {
        self.info
    }

    fn decide<'a>(&'a self, clip: &'a Clip, ask: &'a JudgeAsk<'a>) -> Pending<'a, Result<Verdict, EngineError>> {
        Box::pin(async move {
            // Every field by its name: a new one, for example for the file's price, would not compile here.
            let JudgeAsk { language: _, sentence, a, b } = *ask;
            assert!(sentence.chars().count() <= 400 && a.chars().count() <= 80 && b.chars().count() <= 80, "a judge refuses more");
            let texts = [sentence, a, b].map(str::to_owned).to_vec();
            let asked = Asked { at: self.clock.now_ms(), clip_ms: clip.ms(), texts, names: 0 };
            let choice = match self.next(asked).await {
                Says::Words(text) => choice(&text, a, b),
                Says::Fails(error) => return Err(error),
                Says::Never => unreachable!("nobody waits so long"),
            };
            Ok(Verdict { judge: self.info.id, model: "pretend", choice, ms: 0, cost_micro_usd: 900 })
        })
    }

    /// Off is the one failure here that comes before anything is sent.
    fn decide_with_bill<'a>(&'a self, clip: &'a Clip, ask: &'a JudgeAsk<'a>) -> Pending<'a, Result<Verdict, NoVerdict>> {
        let bill = |error| if error == EngineError::Off { Bill::Nothing } else { Bill::AtLeast(0) };
        Box::pin(async move { self.decide(clip, ask).await.map_err(|error| NoVerdict { error, bill: bill(error) }) })
    }

    fn set_enabled(&self, _: bool) {}

    fn give_way(&self, _: Duration) {}
}

/// The call's sound: silence of the asked length, or gone.
#[derive(Default)]
struct Sound {
    gone: bool,
    /// The call has no older sound than this.
    oldest_ms: i64,
    asked: Mutex<Vec<(Side, i64, i64)>>,
    /// What ear 1 writes in the next line of this person, and when it is there. `None`: nobody will ever know it.
    next: Option<(i64, String)>,
    clock: Arc<PretendClock>,
}

impl Clips for Sound {
    fn clip(&self, side: Side, from_ms: i64, to_ms: i64) -> Pending<'_, Option<Clip>> {
        /// Clips of 0 to 9 seconds, made once.
        static SILENCE: LazyLock<Vec<Clip>> = LazyLock::new(|| (0..90).map(|n| Clip::new(vec![0; n * 1_600])).collect());
        self.asked.lock().unwrap().push((side, from_ms, to_ms));
        let tenths = usize::try_from((to_ms - from_ms) / 100).unwrap();
        let clip = Some(SILENCE.get(tenths).cloned().unwrap_or_else(|| Clip::new(vec![0; tenths * 1_600])));
        Box::pin(std::future::ready(clip.filter(|_| !self.gone)))
    }

    fn begins_ms(&self, _: Side, from_ms: i64) -> i64 {
        from_ms.max(self.oldest_ms)
    }

    fn next_line(&self, side: Side) -> Pending<'_, String> {
        assert_eq!(side, Side::Them, "the line of the other person is no next line");
        Box::pin(async move {
            let Some((at, text)) = &self.next else { return String::new() };
            self.clock.sleep_until(*at).await;
            text.clone()
        })
    }
}

/// One call with its engines.
struct Bench {
    clock: Arc<PretendClock>,
    engines: Vec<Arc<Pretend>>,
    judges: Vec<Arc<Pretend>>,
    sound: Sound,
    names: Vec<String>,
    limit: Limit,
    show_words: bool,
}

/// More than any test needs.
const PLENTY: Highest = Highest { loops: 1_000, micro_usd: 1_000_000_000 };

impl Bench {
    fn new() -> Self {
        let clock = Arc::<PretendClock>::default();
        Bench {
            sound: Sound { clock: Arc::clone(&clock), ..Sound::default() },
            clock,
            engines: Vec::new(),
            judges: Vec::new(),
            names: Vec::new(),
            limit: Limit::new(PLENTY),
            show_words: false,
        }
    }

    fn engine(mut self, id: &str, says: impl IntoIterator<Item = (i64, Says)>) -> Self {
        self.engines.push(Pretend::with(&self.clock, info(id), says));
        self
    }

    fn judge(mut self, id: &str, says: impl IntoIterator<Item = (i64, Says)>) -> Self {
        self.judges.push(Pretend::with(&self.clock, info(id), says));
        self
    }

    fn again(&self) -> Again {
        let engines = self.engines.iter().map(|engine| Arc::clone(engine) as Arc<dyn ClipEngine>).collect();
        let judges = self.judges.iter().map(|judge| Arc::clone(judge) as Arc<dyn Judge>).collect();
        Again::new(engines, judges).with_clock(Arc::clone(&self.clock) as Arc<dyn Clock>).show_words(self.show_words)
    }

    fn call(&self) -> InCall<'_> {
        InCall { clips: &self.sound, names: &self.names, limit: &self.limit }
    }

    /// The end of the loop, and when the user was told that it still runs.
    fn listen(&self, place: &Place) -> (Done, Vec<(i64, Checking)>) {
        let mut told = Vec::new();
        let born = self.clock.now_ms();
        let done = self.clock.run(self.again().listen(place, &self.call(), &mut |checking| told.push((self.clock.now_ms() - born, checking))));
        (done, told)
    }

    fn asked(&self, id: &str) -> Vec<Asked> {
        self.engines.iter().chain(&self.judges).filter(|engine| engine.info.id == id).flat_map(|engine| engine.asked()).collect()
    }
}

// ---------------------------------------------------------------- the places

/// A line that two ears wrote, at the first place where they differ, or at its first fact.
fn place(lang: &str, one: &str, two: &str) -> Place {
    let ear = |family: &str, text: &str| Ear { family: family.to_owned(), text: text.to_owned(), fact: None };
    let lined = two_ears(one, two, lang);
    let every_word: HashSet<String> = madad_core::text::tokens(one, lang).into_iter().map(|token| token.word).collect();
    let doubt = lined.doubts.first().cloned().or_else(|| {
        let first = lined.first.first()?;
        let partner = lined.pairs.iter().find(|(uid, _)| *uid == first.uid).and_then(|(_, uid)| lined.second.iter().find(|f| f.uid == *uid));
        Some(Doubt::new(&first.kind, Some(first.clone()), partner.cloned()))
    });
    let doubt = doubt.or_else(|| word_doubt(one, two, lang, &every_word, &[])).unwrap_or_else(|| panic!("no place in {one} / {two}"));
    let line = Place {
        line_id: "them-1".into(),
        side: Side::Them,
        start_ms: 20_000,
        end_ms: 22_000,
        said_ms: None,
        language: lang.into(),
        english_inside: false,
        ear1: ear("soniox", one),
        ear2: Some(ear("microsoft", two)),
        sounds_alike: false,
        quiet: false,
        round: 1,
    };
    // Each test says itself whether the two sound alike.
    Place { sounds_alike: false, ..line.at(&doubt) }
}

/// `words` of a line as a fact of this kind: names and ordinary words are no fact for the readers.
fn fact_in(text: &str, words: &str, kind: &str) -> Fact {
    let at = text.find(words).map(|at| text[..at].chars().count()).unwrap();
    let mut fact = Fact::new(kind, words, None);
    (fact.text, fact.start, fact.end) = (words.to_owned(), at as i64, (at + words.chars().count()) as i64);
    fact
}

/// A name at the place: the readers of numbers do not see it.
fn name_place(lang: &str, one: &str, two: &str, names: [&str; 2]) -> Place {
    let line = place(lang, "We need 5 boxes", "We need 6 boxes");
    let doubt = Doubt::new("name", Some(fact_in(one, names[0], "name")), Some(fact_in(two, names[1], "name")));
    let ear = |family: &str, text: &str| Ear { family: family.to_owned(), text: text.to_owned(), fact: None };
    Place { ear1: ear("soniox", one), ear2: Some(ear("microsoft", two)), ..line }.at(&doubt)
}

const SEVEN: &str = "The price is 7,000 riyals for the whole order";
const NINE: &str = "The price is 9,000 riyals for the whole order";

fn number(done: &Done) -> Option<f64> {
    done.news.fact.as_ref().and_then(|fact| fact.value.num())
}

fn answers(done: &Done) -> Vec<(&'static str, &'static str)> {
    done.counts.listens.iter().map(|listen| (listen.engine, listen.answer)).collect()
}

// ---------------------------------------------------------------- the shared cases

/// The value of a shared case inside a sentence, as an ear or an engine writes it.
fn sentence(lang: &str, value: &J) -> String {
    let word = value.as_str().filter(|word| *word != "not");
    match (lang, value, word) {
        ("ar", _, Some(word)) => format!("عجبنا {word} المكتب الجديد"),
        ("ur", _, Some(word)) => format!("یہ {word} بہت اچھا ہے"),
        (_, _, Some(word)) => format!("We really like the {word} of your office"),
        ("ar", J::Number(n), _) => format!("السعر هو {n} لكل الطلب"),
        ("ur", J::Number(n), _) => format!("قیمت {n} ہے پورے آرڈر کی"),
        (_, J::Number(n), _) => format!("The price is {n} for the whole order"),
        ("ar", J::String(_), _) => "إحنا ما نقدر نسلم البضاعة".into(),
        ("ar", ..) => "إحنا نقدر نسلم البضاعة".into(),
        (_, J::String(_), _) => "We can not deliver the goods".into(),
        _ => "We can deliver the goods".into(),
    }
}

/// The engines of the shared cases by their ids here.
fn id_of(engine: &str) -> &'static str {
    match engine {
        "mai" => "mai-2.5",
        "sada" => "sada",
        "gpt_transcribe" => "gpt-transcribe",
        other => panic!("no engine {other}"),
    }
}

/// One case: its place, and a bench whose engines answer after `after(engine, its own time)`.
fn case_of(case: &J, mut after: impl FnMut(&str, i64) -> i64) -> (Bench, Place) {
    let lang = case["lang"].as_str().unwrap();
    let ear = |name: &str| sentence(lang, &case[name][1]);
    let mut place = place(lang, &ear("ear1"), &ear("ear2"));
    place.sounds_alike = case["sounds_alike"].as_bool().unwrap();
    place.quiet = case["not_sure"].as_bool().unwrap();
    let mut bench = Bench { show_words: case["show_words"].as_bool().unwrap(), ..Bench::new() };
    // The judge last, and so whoever takes its place: the bench asks its engines in the order they are put in, and an object
    // of the table has no order of its own.
    let answers = case["answers"].as_object().unwrap();
    let mut in_order: Vec<(&String, &J)> = answers.iter().collect();
    in_order.sort_by_key(|(engine, _)| *engine == "judge");
    for (engine, list) in in_order {
        let mut says = Vec::new();
        for answer in list.as_array().unwrap() {
            let worked = answer[2].as_bool().unwrap();
            let heard = match (engine.as_str(), worked) {
                ("judge", true) => words(&judged(&answer[1])),
                ("judge", false) => words(""),
                (_, true) => words(&sentence(lang, &answer[1])),
                (_, false) => Says::Fails(EngineError::Network),
            };
            says.push((after(engine, answer[0].as_i64().unwrap()), heard));
        }
        if engine == "judge" && place.quiet {
            // DECIDED after the cases were written: a judge cannot choose between one reading, so another engine takes
            // its place in a quiet check. It says what the case lets the judge say.
            let list = answers_of(&case["answers"][engine]);
            let says = list.iter().map(|(ms, value)| match value {
                Some(value) => (after(engine, *ms), words(&sentence(lang, value))),
                None => (after(engine, *ms), Says::Fails(EngineError::Network)),
            });
            let says: Vec<_> = says.collect();
            bench = bench.engine("scribe-v3", says);
        }
        bench = if engine == "judge" { bench.judge("gemini-3.8-flash", says) } else { bench.engine(id_of(engine), says) };
    }
    if bench.judges.is_empty() {
        bench = bench.judge("gemini-3.8-flash", []); // as in the rules: it is asked and never answers
    }
    (bench, place)
}

/// When each answer comes, and what it is when the engine worked.
fn answers_of(list: &J) -> Vec<(i64, Option<J>)> {
    list.as_array().unwrap().iter().map(|answer| (answer[0].as_i64().unwrap(), answer[2].as_bool().unwrap().then(|| answer[1].clone()))).collect()
}

/// The words at the place: what the judge says it hears.
fn judged(value: &J) -> String {
    match value {
        J::Number(n) => n.to_string(),
        J::String(word) if word != "not" => word.clone(),
        _ => panic!("no shared case asks the judge about a lost not"),
    }
}

/// What the rules themselves do with a case, one millisecond at a time.
fn by_the_rules(case: &J, mut after: impl FnMut(&str, i64) -> i64) -> (listen_again::Doubt, i64) {
    let vote = |value: &J| match value {
        J::Null => None,
        J::Number(n) => Some(Value::Num(n.as_f64().unwrap())),
        other => Some(Value::from(other.as_str().unwrap())),
    };
    let flag = |name: &str| case[name].as_bool().unwrap();
    let ear = |name: &str| (case[name][0].as_str().unwrap(), vote(&case[name][1]));
    let options = Options {
        sounds_alike: flag("sounds_alike"),
        not_sure: flag("not_sure"),
        ordinary: flag("ordinary"),
        show_words: flag("show_words"),
        off: Vec::new(),
    };
    let mut doubt = listen_again::Doubt::new("line-1", case["lang"].as_str().unwrap(), ear("ear1"), ear("ear2"), 0, options);
    let mut answers: HashMap<String, Vec<listen_again::Answer>> = HashMap::new();
    for (engine, list) in case["answers"].as_object().unwrap() {
        let list = list.as_array().unwrap().iter();
        let list = list.map(|x| (after(engine, x[0].as_i64().unwrap()), vote(&x[1]), x[2].as_bool().unwrap())).collect();
        answers.insert(engine.clone(), list);
    }
    let seen = listen_again::play(&mut doubt, &answers, 1);
    let end = seen.iter().find(|(_, action)| matches!(action.what(), "clear" | "ask" | "release")).unwrap().0;
    (doubt, end)
}

fn shared_cases() -> Vec<J> {
    let table: J = serde_json::from_str(include_str!("../../madad-core/data/listen_again.json")).unwrap();
    let cases = table["cases"].as_array().unwrap().clone();
    assert_eq!(cases.len(), 20);
    cases
}

fn state_name(state: State) -> String {
    serde_json::to_value(state).unwrap().as_str().unwrap().to_owned()
}

/// What stands on the screen at the end, as the shared cases write it.
fn shown(done: &Done) -> J {
    match &done.news.fact {
        None => J::Null,
        Some(fact) => match &fact.value {
            Value::Num(n) => J::from(*n as i64),
            Value::Str(word) => J::from(word.as_str()),
        },
    }
}

#[test]
fn the_shared_cases_come_out_right_through_the_whole_machinery() {
    for case in shared_cases() {
        let id = format!("{} {}", case["id"], case["name"]);
        let (bench, place) = case_of(&case, |_, ms| ms);
        let (done, told) = bench.listen(&place);
        // DECIDED after the cases were written: when no other engine can confirm what ear 1 was not sure of, it is not clear.
        let end = if case["id"] == "L15" { "not_checked" } else { case["end"].as_str().unwrap() };
        assert_eq!(state_name(done.news.state), end, "{id}: {done:?}");
        if end == "clear" {
            assert_eq!(shown(&done), case["shown"], "{id}");
        } else {
            assert!(done.news.fact.is_none() && done.news.words.is_none(), "{id}: nothing doubtful may be used");
            assert!(done.news.readings.len() >= 2 || end == "not_checked", "{id}");
        }
        assert_eq!(u64::from(done.news.words.is_some()), case["word_changes"], "{id}");
        assert_eq!(done.news.question.is_some(), case["end"] == "ask", "{id}");
        assert_eq!(u64::from(done.news.tries), case["tries"], "{id}");
        assert!(done.counts.ms <= case["max_ms"].as_i64().unwrap(), "{id}: {} ms", done.counts.ms);
        let red = !told.is_empty() || matches!(done.news.state, State::Ask | State::Unsure);
        assert_eq!(red, case["red_line"], "{id}: the red line");
    }
}

#[test]
fn the_shared_cases_in_any_order_and_time_end_as_the_rules_say() {
    let mut dice = Dice(7);
    for case in shared_cases() {
        for _ in 0..25 {
            let mut times: HashMap<String, i64> = HashMap::new();
            for (n, engine) in ["mai", "sada", "gpt_transcribe", "judge"].into_iter().enumerate() {
                // Never two at the same moment: the rules and the loop may hear those in another order.
                times.insert(engine.to_owned(), dice.below(1_800) as i64 * 4 + n as i64 + 1);
            }
            let (bench, place) = case_of(&case, |engine, _| times[engine]);
            let (done, _) = bench.listen(&place);
            let (rules, end) = by_the_rules(&case, |engine, _| times[engine]);
            let id = format!("{} {times:?}", case["id"]);
            // The rules call a quiet check clear when nobody answered; here it is not checked (decided later).
            let votes = rules.votes.iter().filter(|(_, vote)| *vote == rules.shown).count();
            let end_state = if rules.state == "clear" && votes < rules.need_votes { "not_checked" } else { rules.state };
            assert_eq!(state_name(done.news.state), end_state, "{id}: {done:?}");
            assert_eq!(done.news.tries, rules.tries, "{id}");
            if end_state == "clear" {
                let same = match &rules.shown {
                    None => J::Null,
                    Some(Value::Num(n)) => J::from(*n as i64),
                    Some(Value::Str(word)) => J::from(word.as_str()),
                };
                assert_eq!(shown(&done), same, "{id}");
            }
            assert_eq!(done.counts.ms, end, "{id}");
        }
    }
}

// ---------------------------------------------------------------- ten thousand random runs

/// A small random generator: the same numbers in every run.
struct Dice(u64);

impl Dice {
    fn next(&mut self) -> u64 {
        self.0 = self.0.wrapping_add(0x9E37_79B9_7F4A_7C15);
        let mut z = self.0;
        z = (z ^ (z >> 30)).wrapping_mul(0xBF58_476D_1CE4_E5B9);
        z = (z ^ (z >> 27)).wrapping_mul(0x94D0_49BB_1331_11EB);
        z ^ (z >> 31)
    }

    fn below(&mut self, n: usize) -> usize {
        usize::try_from(self.next() % n as u64).unwrap()
    }

    fn percent(&mut self, n: usize) -> bool {
        self.below(100) < n
    }

    fn pick<'a, T>(&mut self, list: &'a [T]) -> &'a T {
        &list[self.below(list.len())]
    }
}

/// A sentence with a place, and three readings of it. An empty one is "not there".
struct Kind {
    lang: &'static str,
    line: &'static str,
    readings: [&'static str; 3],
}

const KINDS: &[Kind] = &[
    Kind { lang: "en", line: "The price is {} riyals for the whole order", readings: ["7,000", "9,000", "5,000"] },
    Kind { lang: "en", line: "We can give you {} percent on the second order", readings: ["15", "50", "30"] },
    Kind { lang: "en", line: "The team can come on {} with the new samples", readings: ["Sunday", "Monday", "Tuesday"] },
    Kind { lang: "en", line: "We can {} deliver the goods without the papers", readings: ["not", "", ""] },
    Kind { lang: "en", line: "We really like the {} of your new office", readings: ["desire", "design", "decor"] },
    Kind { lang: "ar", line: "السعر هو {} ريال لكل الطلب", readings: ["سبعة آلاف", "تسعة آلاف", "خمسة آلاف"] },
    Kind { lang: "ar", line: "إحنا {} نقدر نسلم البضاعة هناك", readings: ["ما", "", ""] },
    Kind { lang: "ur", line: "قیمت {} روپے ہے پورے آرڈر کی", readings: ["سات ہزار", "نو ہزار", "پانچ ہزار"] },
];

impl Kind {
    fn write(&self, reading: usize) -> String {
        self.line.replace("{}", self.readings[reading]).replace("  ", " ")
    }

    /// The readings that are the same words.
    fn same(&self, one: usize, two: usize) -> bool {
        self.readings[one] == self.readings[two]
    }
}

/// An answer that says nothing about the place.
fn noise(dice: &mut Dice, kind: &Kind) -> Says {
    let line = kind.write(0);
    let first_words: String = line.split(' ').take(2).collect::<Vec<_>>().join(" ");
    match dice.below(5) {
        0 => words(""),
        1 => words("मूल्य सात हज़ार है"),
        2 => words("and then he went home early that day"),
        3 => words(&first_words), // the engine stopped in the middle
        _ => words("…"),
    }
}

fn failure(dice: &mut Dice) -> Says {
    use EngineError::{Auth, BadAnswer, Network, Off, RateLimited, Refused, Timeout, TooLarge};
    let limited = RateLimited { retry_after: Some(Duration::from_secs(2)) };
    match dice.below(9) {
        8 => Says::Never,
        n => Says::Fails([Off, Auth, limited, Timeout, Refused(503), BadAnswer, Network, TooLarge][n]),
    }
}

#[test]
fn a_thousand_random_runs_never_give_one_confident_number_from_one_engine() {
    random_runs(2026, 1_000);
}

#[test]
#[ignore = "long: for the night, with cargo test -- --ignored ten_thousand"]
fn ten_thousand_random_runs_never_give_one_confident_number_from_one_engine() {
    // The night's number, so that each night is another one and can be repeated: MADAD_SEED=<number> cargo test …
    let night: u64 = std::env::var("MADAD_SEED").map_or(0, |seed| seed.trim().parse().expect("MADAD_SEED is a whole number"));
    println!("MADAD_SEED={night}");
    std::thread::scope(|threads| {
        for seed in (1..=5).map(|part| night.wrapping_mul(5).wrapping_add(part)) {
            threads.spawn(move || random_runs(seed, 2_000));
        }
    });
}

fn random_runs(seed: u64, runs: usize) {
    const ENGINES: &[&str] = &["mai-2.5", "sada", "gpt-transcribe", "scribe-v3", "munsit", "munsit-en-ar", "groq-whisper", "assemblyai-sync"];
    let mut dice = Dice(seed);
    let mut ends: HashMap<String, usize> = HashMap::new();
    let mut run = 0;
    while run < runs {
        let kind = dice.pick(KINDS);
        let (ear1, ear2) = (dice.below(2), dice.below(2));
        let agree = kind.same(ear1, ear2);
        if agree && kind.readings[ear1].is_empty() {
            continue; // nothing there for both: no place
        }
        let mut place = match (kind.readings[0], agree) {
            // Both ears wrote the same ordinary word: the user asks for it.
            ("desire", true) => {
                let mut place = place("en", "We need 5 boxes", "We need 5 boxes");
                let fact = fact_in(&kind.write(ear1), kind.readings[ear1], "word");
                place.ear1 = Ear { text: kind.write(ear1), fact: Some(fact), ..place.ear1 };
                place.ear2 = Some(Ear { family: "microsoft".into(), ..place.ear1.clone() });
                place
            }
            _ => place(kind.lang, &kind.write(ear1), &kind.write(ear2)),
        };
        place.sounds_alike = dice.percent(60);
        place.quiet = dice.percent(if agree { 80 } else { 10 });
        place.round = if dice.percent(15) { 2 } else { 1 };
        let second = dice.below(10);
        match second {
            0 => place.ear2 = None,
            1 => place.ear2.as_mut().unwrap().family = place.ear1.family.clone(),
            _ => {}
        }
        if place.ear1.fact.is_none() && place.ear2.as_ref().is_none_or(|ear| ear.fact.is_none()) {
            continue;
        }
        run += 1;

        // The engines, some of them twice in the row, and what each will say: a reading, or nothing about the place.
        let mut bench = Bench::new();
        let mut script: Vec<(i64, Option<usize>)> = Vec::new();
        let mut used_times = HashSet::new();
        let mut time = |dice: &mut Dice| loop {
            let most = if dice.percent(80) { 2_500 } else { 9_000 };
            let ms = dice.below(most) as i64 + 1;
            if used_times.insert(ms) {
                return ms;
            }
        };
        for _ in 0..dice.below(5) {
            let id = *dice.pick(ENGINES);
            let ms = time(&mut dice);
            let (says, reading) = match dice.below(100) {
                0..70 => {
                    let reading = dice.below(3);
                    let around = if dice.percent(30) { ("Hello again. ", ". Good, thank you") } else { ("", "") };
                    let text = kind.write(reading);
                    let text = if kind.lang == "en" { format!("{}{text}{}", around.0, around.1) } else { text };
                    (words(&text), Some(reading))
                }
                70..85 => (noise(&mut dice, kind), None),
                _ => (failure(&mut dice), None),
            };
            script.push((ms, reading));
            // The same engine again would say the opposite: it must never be asked a second time.
            bench = bench.engine(id, [(ms, says), (1, words(&kind.write(1 - ear1)))]);
        }
        let judge_time = time(&mut dice);
        let mut judged = String::new();
        if dice.percent(80) {
            let says = match dice.below(10) {
                0..7 => {
                    let reading = kind.readings[dice.below(2)];
                    judged = if reading.is_empty() { format!("!{}", kind.readings[0]) } else { reading.to_owned() };
                    words(&judged)
                }
                7 => words("something else"),
                8 => words(""),
                _ => failure(&mut dice),
            };
            let id = *dice.pick(&["gemini-3.8-flash", "gpt-6.3-astra"]);
            bench = bench.judge(id, [(judge_time, says), (1, words("again"))]);
        }
        bench.sound.gone = dice.percent(4);
        let short_of_money = dice.percent(10);
        if short_of_money {
            let most = if dice.percent(50) { 400 } else { 60_000 };
            bench.limit = Limit::new(Highest { loops: 1, micro_usd: dice.below(most) as u64 });
        }
        let stop_at = dice.percent(5).then(|| dice.below(6_000) as i64);

        let mut told = Vec::new();
        let again = bench.again();
        let done = bench.clock.run(async {
            let call = bench.call();
            let mut tell = |checking: Checking| told.push((bench.clock.now_ms(), checking.tries));
            let listen = again.listen(&place, &call, &mut tell);
            let stop = async {
                if let Some(at) = stop_at {
                    bench.clock.sleep_until(at).await;
                    bench.limit.stop();
                }
                std::future::pending::<()>().await;
            };
            let (mut listen, mut stop) = (pin!(listen), pin!(stop));
            std::future::poll_fn(|cx| {
                let _ = stop.as_mut().poll(cx);
                listen.as_mut().poll(cx)
            })
            .await
        });
        let id = format!("seed {seed}, run {run}: {place:?} {script:?} judge {judge_time} {judged:?} stop {stop_at:?}\n{done:?}");
        *ends.entry(format!("{}{}", state_name(done.news.state), done.news.why.map_or(String::new(), |why| format!(" ({why:?})")))).or_default() += 1;

        // Never longer than 6 seconds, and nothing is told after the end.
        assert!(done.counts.ms <= LIMIT_MS && bench.clock.now_ms() <= LIMIT_MS, "{id}");
        assert!(told.iter().all(|(at, tries)| *at <= done.counts.ms && *tries <= 3), "{id}");
        // At most three listens, every engine at most once, and never two of one family.
        let asked: Vec<&Arc<Pretend>> = bench.engines.iter().chain(&bench.judges).filter(|engine| !engine.asked().is_empty()).collect();
        // One that is off has not listened.
        let off = done.counts.listens.iter().filter(|listen| listen.answer == "off").count();
        assert!(asked.len() <= 3 + off && done.counts.listens.len() <= 3 + off && done.counts.tries <= 3, "{id}");
        assert_eq!(done.counts.tries as usize, done.counts.listens.len() - off, "{id}");
        assert!(asked.iter().all(|engine| engine.asked().len() == 1), "{id}: asked twice");
        let families: HashSet<&str> = bench.engines.iter().filter(|engine| !engine.asked().is_empty()).map(|engine| engine.info.family).collect();
        assert_eq!(families.len(), bench.engines.iter().filter(|engine| !engine.asked().is_empty()).count(), "{id}: one family twice");
        // The money is right and never over the limit.
        assert_eq!(bench.limit.micro_usd(), done.counts.micro_usd, "{id}");
        for listen in &done.counts.listens {
            let free = matches!(listen.answer, "off" | "no_money" | "gone");
            assert!(free == (listen.micro_usd == 0) || listen.answer == "late", "{id}: {listen:?}");
        }
        assert_eq!(bench.limit.loops(), 0, "{id}");

        // Who really heard what until the end, from the script alone. The newest answer of a family counts.
        let mut heard: HashMap<&str, usize> = HashMap::from([(place.ear1.family.as_str(), ear1)]);
        if let Some(ear) = &place.ear2 {
            heard.insert(&ear.family, ear2);
        }
        for (engine, (_, reading)) in bench.engines.iter().zip(&script) {
            if let Some(reading) = reading
                && *engine.answered.lock().unwrap() > 0
            {
                heard.insert(engine.info.family, *reading);
            }
        }
        assert!(bench.judges.iter().all(|judge| judge.asked().is_empty() || !heard.contains_key(judge.info.family)), "{id}: a judge of a family that has voted");
        // The judge's vote counts only for one of the two readings it was given.
        let judge = bench.judges.iter().find(|judge| *judge.answered.lock().unwrap() > 0 && !judged.is_empty()).and_then(|judge| {
            let texts = judge.asked().remove(0).texts;
            let chosen = match choice(&judged, &texts[1], &texts[2]) {
                Choice::A => &texts[1],
                Choice::B => &texts[2],
                _ => return None,
            };
            (0..3).find(|n| if kind.readings[*n].is_empty() { !chosen.contains(kind.readings[0]) } else { chosen.contains(kind.readings[*n]) })
        });
        let engines = |reading: usize| heard.values().filter(|other| kind.same(**other, reading)).count();
        let votes = |reading: usize| engines(reading) + usize::from(judge.is_some_and(|other| kind.same(other, reading)));
        let rival = |reading: usize| (0..3).filter(|n| !kind.same(*n, reading)).map(votes).max().unwrap();
        let lead = if place.sounds_alike { 2 } else { 1 };
        // Both ears agree, but ear 1 was not sure or the user asks again: a third one has to say the same.
        let quiet = agree && place.ear2.is_some() && (place.quiet || place.round > 1);
        let need = if quiet { 3 } else { 2 };
        // The judge comes last, when both others are done.
        if let [.., last] = done.counts.listens.as_slice()
            && bench.judges.iter().any(|judge| judge.info.id == last.engine)
        {
            assert!(done.counts.listens.iter().rev().skip(1).all(|listen| listen.at_ms + listen.ms <= last.at_ms), "{id}");
        }
        match done.news.state {
            State::Clear => {
                let winner = (0..3)
                    .find(|n| match &done.news.fact {
                        None => kind.readings[*n].is_empty(),
                        Some(fact) => !kind.readings[*n].is_empty() && fact.text.contains(kind.readings[*n]),
                    })
                    .unwrap_or_else(|| panic!("{id}: a value nobody heard"));
                assert!(votes(winner) >= need && engines(winner) >= 1, "{id}: only {} heard it", votes(winner));
                assert!(rival(winner) == 0 || votes(winner) >= rival(winner) + lead, "{id}: {} against {}", votes(winner), rival(winner));
                assert_eq!(done.news.words.is_some(), !kind.same(winner, ear1), "{id}: the word changes only when ear 1 was wrong");
                assert_eq!(done.news.ears, votes(winner), "{id}");
            }
            State::Ask => {
                let question = done.news.question.as_ref().unwrap_or_else(|| panic!("{id}: no question"));
                assert!(done.news.readings.len() >= 2 && !question.text.trim_end_matches(['?', '؟']).trim().is_empty(), "{id}");
            }
            State::Unsure => assert!(done.news.question.is_none() && done.news.readings.len() >= 2, "{id}"),
            State::NotChecked => assert!(done.news.why.is_some(), "{id}"),
        }
        if done.news.state != State::Clear {
            assert!(done.news.fact.is_none() && done.news.words.is_none() && done.news.ears == 0, "{id}");
        }
        // And the other way round: what the votes had decided is not asked again.
        if matches!(done.news.state, State::Ask | State::Unsure) {
            let decided = |n: &usize| votes(*n) >= need && votes(*n) >= rival(*n) + lead;
            assert!(!(0..3).any(|n| decided(&n)), "{id}: it was decided");
        }
        assert!(stop_at.is_none_or(|at| at >= done.counts.ms), "{id}: it went on after the stop");
    }
    // Every end is among them, so nothing above was empty talk.
    let mut ends: Vec<(String, usize)> = ends.into_iter().collect();
    ends.sort();
    println!("{ends:?}");
    for end in ["clear", "ask", "unsure", "not_checked (NoOtherEar)", "not_checked (Money)", "not_checked (Stopped)"] {
        assert!(ends.iter().any(|(name, seen)| name == end && *seen >= runs / 500), "{end} is missing in {ends:?}");
    }
}

// ---------------------------------------------------------------- one thing at a time

#[test]
fn the_clips_and_the_judge_get_what_they_need_and_nothing_else() {
    let mut bench = Bench::new()
        .engine("mai-2.5", [(500, words(NINE))])
        .engine("munsit", [(700, words("x"))])
        .engine("gpt-transcribe", [(700, words(SEVEN))])
        .judge("gemini-3.8-flash", [(900, words("9,000"))]);
    // The names of the call, and one that a price has found its way into.
    bench.names = (0..130).map(|n| format!("Falcon Trading 8,250 {n}")).collect();
    let (done, _) = bench.listen(&Place { sounds_alike: true, ..place("en", SEVEN, NINE) });
    assert_eq!(answers(&done), [("mai-2.5", "vote"), ("gpt-transcribe", "vote"), ("gemini-3.8-flash", "vote")], "munsit hears no English");
    // 1.5 s more on both sides for the engine of ear 2 and for the judge.
    assert_eq!(*bench.sound.asked.lock().unwrap(), [(Side::Them, 18_200, 23_800), (Side::Them, 19_700, 22_300), (Side::Them, 18_200, 23_800)]);
    assert_eq!(bench.asked("mai-2.5")[0].names, 100, "never more than a hundred names");
    assert_eq!(bench.asked("gemini-3.8-flash")[0].clip_ms, 5_600);
    assert_eq!(bench.asked("gemini-3.8-flash")[0].texts, ["The price is ___ for the whole order", "7,000 riyals", "9,000 riyals"]);
    // 2 against 2, so both readings stay.
    assert_eq!((done.news.state, done.news.question.unwrap().text.as_str()), (State::Ask, "7,000 riyals or 9,000 riyals?"));
    assert_eq!(done.news.readings.iter().map(|reading| reading.ears).collect::<Vec<_>>(), [2, 2]);
}

#[test]
fn a_judge_reads_only_the_words_around_the_place() {
    let around = "we spoke about the new office and the garden ".repeat(9);
    let line = |price: &str| format!("{around}the price is {price} riyals {around}");
    let bench = Bench::new().judge("gemini-3.8-flash", [(900, words("9,000"))]);
    let (done, _) = bench.listen(&place("en", &line("7,000"), &line("9,000")));
    assert_eq!(answers(&done), [("gemini-3.8-flash", "vote")]);
    let sentence = &bench.asked("gemini-3.8-flash")[0].texts[0];
    let (before, after) = sentence.split_once("the price is ___ ").unwrap();
    assert!(sentence.chars().count() > 300 && around.ends_with(before) && around.starts_with(after), "the words around it: {sentence}");
    assert!([before, after].iter().all(|side| side.split_whitespace().all(|word| around.split_whitespace().any(|known| known == word))), "whole words");
}

#[test]
fn the_question_is_in_the_language_of_the_line() {
    for (lang, one, two, question) in [
        ("en", "We give fifteen percent today", "We give fifty percent today", "fifteen percent or fifty percent?"),
        ("ar", "السعر سبعة آلاف ريال للكل", "السعر تسعة آلاف ريال للكل", "سبعة آلاف ريال أو تسعة آلاف ريال؟"),
        ("ur", "قیمت سات ہزار روپے ہے", "قیمت نو ہزار روپے ہے", "سات ہزار روپے یا نو ہزار روپے؟"),
        ("en", "We can deliver today", "We can not deliver today", "deliver or not deliver?"),
    ] {
        let (done, _) = Bench::new().listen(&place(lang, one, two));
        assert_eq!((done.news.state, done.news.tries), (State::Ask, 0), "nobody can be asked");
        assert_eq!(done.news.question.unwrap().text, question);
    }
}

#[test]
fn riyals_and_dollars_are_two_readings_and_a_bare_number_is_a_vote_for_neither() {
    let dollars = "The price is 9,000 dollars for the whole order";
    let bare = "The price is 9,000 for the whole order";
    let run = |second: &str| {
        let bench = Bench::new().engine("mai-2.5", [(400, words(dollars))]).engine("gpt-transcribe", [(500, words(second))]);
        bench.listen(&place("en", NINE, dollars)).0
    };
    let done = run(bare);
    assert_eq!((done.news.state, answers(&done)[1].1), (State::Ask, "fits_both"), "9,000 riyals or 9,000 dollars, not a clear 9,000");
    assert_eq!(done.news.question.unwrap().text, "9,000 riyals or 9,000 dollars?");
    let done = run(dollars);
    assert_eq!((done.news.state, done.news.words.as_deref()), (State::Clear, Some("9,000 dollars")));
    assert_eq!(done.news.fact.unwrap().unit.as_deref(), Some("dollar"));

    // Both ears heard 9,000 and only one of them the riyals: the third one decides whether riyals were said.
    let run = |third: &str| {
        let place = Place { quiet: true, ..place("en", NINE, bare) };
        Bench::new().engine("gpt-transcribe", [(500, words(third))]).listen(&place).0
    };
    assert_eq!(run(NINE).news.fact.unwrap().unit.as_deref(), Some("riyal"));
    let done = run(bare);
    assert_eq!((done.news.state, number(&done), done.news.fact.unwrap().unit), (State::Clear, Some(9_000.0), None), "one ear is not enough for riyals");
}

/// Language, the day alone, the same day with its month, with a word that no list has for it, and with another month.
const ONE_MONTH: [(&str, [&str; 4], &str); 6] = [
    ("en", ["The tenant leaves on the 14th for good.", "The tenant leaves on the 14th of August for good.", "The tenant leaves on the 14th of Ogust for good.", "The tenant leaves on the 14th of April for good."], "14-8"),
    ("en", ["You owe me the rent by the 5th of it.", "You owe me the rent by the 5th of May of it.", "You owe me the rent by the 5th of me of it.", "You owe me the rent by the 5th of March of it."], "5-5"),
    ("ar", ["العقد يخلص يوم 12 إن شاء الله.", "العقد يخلص يوم 12 سبتمبر إن شاء الله.", "العقد يخلص يوم 12 سبتمبل إن شاء الله.", "العقد يخلص يوم 12 ديسمبر إن شاء الله."], "12-9"),
    ("ar", ["الـ handover يوم 18 في الـ office.", "الـ handover يوم 18 August في الـ office.", "الـ handover يوم 18 Ogust في الـ office.", "الـ handover يوم 18 April في الـ office."], "18-8"),
    ("ur", ["شادی 25 تاریخ کو ہے اور ہم آئیں گے۔", "شادی 25 دسمبر کو ہے اور ہم آئیں گے۔", "شادی 25 تاریخ ڈیسمبل کو ہے اور ہم آئیں گے۔", "شادی 25 ستمبر کو ہے اور ہم آئیں گے۔"], "25-12"),
    ("ur-Latn", ["Shaadi 25 tareekh ko hai aur hum aayenge.", "Shaadi 25 December ko hai aur hum aayenge.", "Shaadi 25 tareekh Disambal ko hai aur hum aayenge.", "Shaadi 25 September ko hai aur hum aayenge."], "25-12"),
];

/// What came out of it: the state, the date that is clear, and the dates that were heard.
fn date_of(done: &Done) -> (State, Option<String>, Vec<String>) {
    let is_clear = done.news.state == State::Clear;
    let heard = done.news.readings.iter().filter_map(|reading| reading.fact.as_ref()).map(|fact| fact.value.py_str()).collect();
    (done.news.state, done.news.fact.as_ref().filter(|_| is_clear).map(|fact| fact.value.py_str()), heard)
}

/// "The 14th" and "14 August" can be one day, and still only one ear has heard the month. It is clear when a second engine writes the same month,
/// and never because others leave it out: nobody knows whether they heard none, or did not hear it well. A word that only sounds like the month
/// says neither.
#[test]
fn a_month_of_one_ear_needs_a_second_engine_that_writes_it() {
    let mut wrong = Vec::new();
    for (lang, [alone, month, strange, other], date) in ONE_MONTH {
        for (one, two) in [(alone, month), (month, alone)] {
            let place = place(lang, one, two);
            let run = |again: Option<&str>, third: Option<&str>| {
                let said = |text: Option<&str>| text.map_or(Says::Fails(EngineError::Network), words);
                Bench::new().engine("mai-2.5", [(400, said(again))]).engine("gpt-transcribe", [(500, said(third))]).listen(&place).0
            };
            for again in [None, Some(two)] {
                let done = run(again, Some(month));
                let words = done.news.words.is_some();
                if date_of(&done).1.as_deref() != Some(date) || words != (one == alone) {
                    wrong.push(format!("{one} / {two}, then the month: {:?} {words}", date_of(&done)));
                }
                for (name, third) in [("without it", Some(alone)), ("a word like it", Some(strange)), ("another month", Some(other)), ("nothing", None)] {
                    let done = run(again, third);
                    let (state, _, heard) = date_of(&done);
                    // Nobody could be asked: the record keeps its two readings and its question.
                    let is_open = state == State::Ask && heard.iter().any(|heard| *heard == date) && heard.len() > 1;
                    if !is_open {
                        wrong.push(format!("{one} / {two}, then {name}: {:?}", date_of(&done)));
                    }
                }
            }
            // The second ear hears it once more and leaves the month out: it was heard all the same.
            for third in [Some(alone), Some(strange), None] {
                let done = run(Some(alone), third);
                if done.news.state == State::Clear {
                    wrong.push(format!("{one} / {two}, then twice without it: {:?}", date_of(&done)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// Ear 1 has another date or none, the second ear has the day alone and rests, so two others are asked, and both write that day with its month. The
/// reading that wins is the whole date, not the day as the first of them wrote it. A year that only one of them wrote is not in it.
#[test]
fn the_reading_that_wins_has_the_month_that_two_engines_wrote() {
    let mut wrong = Vec::new();
    for (lang, others, bare, whole, with_year) in [
        ("en", ["We leave on the 15th of August for good.", "We leave on the 22nd of September for good.", "We leave for good."], "We leave on the 14th for good.", "We leave on the 14th of August for good.", "We leave on the 14th of August 2027 for good."),
        ("ar", ["نطلع يوم 15 أغسطس إن شاء الله.", "نطلع يوم 22 سبتمبر إن شاء الله.", "نطلع إن شاء الله."], "نطلع يوم 14 إن شاء الله.", "نطلع يوم 14 أغسطس إن شاء الله.", "نطلع يوم 14 أغسطس 2027 إن شاء الله."),
        ("ur", ["ہم 15 اگست کو نکلیں گے۔", "ہم 22 ستمبر کو نکلیں گے۔", "ہم نکلیں گے۔"], "ہم 14 تاریخ کو نکلیں گے۔", "ہم 14 اگست کو نکلیں گے۔", "ہم 14 اگست 2027 کو نکلیں گے۔"),
    ] {
        for one in others {
            for [third, fourth] in [[whole, whole], [with_year, whole], [whole, with_year]] {
                let bench = Bench::new()
                    .engine("mai-2.5", [(0, Says::Fails(EngineError::Off))])
                    .engine("gpt-transcribe", [(500, words(third))])
                    .engine("scribe-v3", [(600, words(fourth))]);
                let done = bench.listen(&Place { sounds_alike: true, ..place(lang, one, bare) }).0;
                let won = done.news.readings.iter().max_by_key(|reading| reading.ears).and_then(|reading| reading.fact.as_ref());
                let won = won.map(|fact| (fact.value.py_str(), fact.unit.clone()));
                let has_year = done.news.words.as_ref().is_none_or(|words| words.contains("2027"));
                if date_of(&done).1.as_deref() != Some("14-8") || won != Some(("14-8".to_owned(), None)) || has_year {
                    wrong.push(format!("{one} / {bare}, then {third} / {fourth}: {:?}, won {won:?}", date_of(&done)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// A judge chooses between two readings and hears no month by itself: one engine that wrote it stays one.
#[test]
fn a_judge_alone_does_not_make_a_month_clear() {
    for (lang, [alone, month, ..], date) in ONE_MONTH {
        for (one, two) in [(alone, month), (month, alone)] {
            let name = month.split_whitespace().filter(|word| !alone.contains(word)).max_by_key(|word| word.len()).unwrap();
            for choice in [name.to_owned(), format!("!{name}")] {
                let bench = Bench::new()
                    .engine("mai-2.5", [(400, Says::Fails(EngineError::Network))])
                    .engine("gpt-transcribe", [(500, Says::Fails(EngineError::Network))])
                    .judge("gemini-3.8-flash", [(600, words(&choice))]);
                let done = bench.listen(&place(lang, one, two)).0;
                let (state, _, heard) = date_of(&done);
                assert!(answers(&done).contains(&("gemini-3.8-flash", "vote")) || answers(&done).contains(&("gemini-3.8-flash", "fits_both")), "{one} / {two}: {:?}", answers(&done));
                assert!(state == State::Ask && heard.contains(&date.to_owned()), "{one} / {two}, {choice}: {state:?} {heard:?}");
            }
        }
    }
}

/// The other ear has an hour at the place, or nothing at all. That is one engine with the date too.
#[test]
fn a_judge_alone_does_not_make_a_date_clear_that_one_ear_wrote() {
    for (lang, other, month, name) in [
        ("en", "The offer stands until 9 o'clock for you.", "The offer stands until 9 August for you.", "August"),
        ("en", "The offer stands for you.", "The offer stands until 9 August for you.", "August"),
        ("ar", "العرض ثابت لكم.", "العرض ثابت لين 9 أغسطس لكم.", "أغسطس"),
        ("ur", "یہ آفر آپ کے لیے ہے۔", "یہ آفر 9 اگست تک آپ کے لیے ہے۔", "اگست"),
    ] {
        for (one, two) in [(other, month), (month, other)] {
            let run = |third: Says| {
                let bench = Bench::new()
                    .engine("mai-2.5", [(400, Says::Fails(EngineError::Network))])
                    .engine("gpt-transcribe", [(500, third)])
                    .judge("gemini-3.8-flash", [(600, words(name))]);
                date_of(&bench.listen(&place(lang, one, two)).0)
            };
            let (state, date, heard) = run(Says::Fails(EngineError::Network));
            assert!(state != State::Clear, "{one} / {two}: {date:?} {heard:?}");
            assert_eq!(run(words(month)).1.as_deref(), Some("9-8"), "{one} / {two}: two engines wrote it");
        }
    }
}

/// Ear 2 was late, and another engine stands in for it with another day of the same month. The judge takes the day of ear 1. That whole date has
/// been written by one engine, whatever ear 2 writes then: only when it is the same date, two have written it.
#[test]
fn a_date_is_clear_only_when_two_engines_wrote_all_of_it() {
    let mut wrong = Vec::new();
    for (lang, before, name, after) in [
        ("en", "The offer stands until", "August", "for you."),
        ("ar", "العرض ثابت لين", "أغسطس", "لكم."),
        ("ur", "یہ آفر", "اگست", "تک آپ کے لیے ہے۔"),
    ] {
        for (day, other) in [(21, 22), (22, 21), (1, 2), (14, 15), (13, 30)] {
            let line = |date: String| format!("{before} {date} {after}");
            let (own, stand_in) = (line(format!("{day} {name}")), line(format!("{other} {name}")));
            let run = |late: Says| {
                let place = place(lang, &own, &stand_in);
                let ear2 = place.ear2.clone().map(|ear| Ear { family: info("gpt-transcribe").family.to_owned(), ..ear });
                let bench = Bench::new().engine("mai-2.5", [(400, late)]).judge("gemini-3.8-flash", [(600, words(&day.to_string()))]);
                date_of(&bench.listen(&Place { ear2, ..place }).0)
            };
            for late in [Says::Fails(EngineError::Network), words(&line(other.to_string())), words(&line(day.to_string()))] {
                let (state, date, heard) = run(late.clone());
                if state == State::Clear {
                    let late = if let Says::Words(text) = &late { text.as_str() } else { "-" };
                    wrong.push(format!("{own} / {stand_in} / {late}: {date:?} {heard:?}"));
                }
            }
            assert_eq!(run(words(&own)).1, Some(format!("{day}-8")), "{own} / {stand_in}: two engines wrote it");
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// Two months at one place: the second ear, or who stands in for it, wrote another one. The judge's choice makes no second engine out of one. With
/// a second engine it is clear as before.
#[test]
fn a_judge_alone_does_not_choose_between_two_months() {
    let mut wrong = Vec::new();
    for (lang, before, [name, other], after) in [
        ("en", "The offer stands until", ["August", "April"], "for you."),
        ("ar", "العرض ثابت لين", ["أغسطس", "أبريل"], "لكم."),
        ("ur", "یہ آفر", ["اگست", "اپریل"], "تک آپ کے لیے ہے۔"),
    ] {
        for day in [1, 9, 14, 22, 28] {
            let [alone, august, april] = [String::new(), format!(" {name}"), format!(" {other}")].map(|month| format!("{before} {day}{month} {after}"));
            for (one, two) in [(&august, &april), (&april, &august)] {
                let run = |third: Says| {
                    let bench = Bench::new()
                        .engine("mai-2.5", [(400, Says::Fails(EngineError::Network))])
                        .engine("gpt-transcribe", [(500, third)])
                        .judge("gemini-3.8-flash", [(600, words(name))]);
                    date_of(&bench.listen(&place(lang, one, two)).0)
                };
                for third in [Says::Fails(EngineError::Network), words(&alone)] {
                    let (state, date, heard) = run(third);
                    if state == State::Clear {
                        wrong.push(format!("{one} / {two}: {date:?} {heard:?}"));
                    }
                }
                assert_eq!(run(words(&august)).1, Some(format!("{day}-8")), "{one} / {two}: two engines wrote it");
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// "Until 1" is a number for the reader, and its writer has not heard the month either. Every day, because some of them sound more alike than others.
#[test]
fn a_judge_alone_does_not_make_the_month_beside_a_number_clear() {
    let mut wrong = Vec::new();
    for (lang, before, name, after) in [
        ("en", "The offer stands until", "August", "for you."),
        ("ar", "العرض ثابت لين", "أغسطس", "لكم."),
        ("ur", "یہ آفر", "اگست", "تک آپ کے لیے ہے۔"),
    ] {
        for day in 1..=31 {
            let (alone, month) = (format!("{before} {day} {after}"), format!("{before} {day} {name} {after}"));
            for (one, two) in [(&alone, &month), (&month, &alone)] {
                for others in [Says::Fails(EngineError::Network), words(&alone)] {
                    let bench = Bench::new()
                        .engine("mai-2.5", [(400, Says::Fails(EngineError::Network))])
                        .engine("gpt-transcribe", [(500, others)])
                        .judge("gemini-3.8-flash", [(600, words(name))]);
                    let done = bench.listen(&place(lang, one, two)).0;
                    let date = done.news.fact.as_ref().map(|fact| fact.value.py_str());
                    if done.news.state == State::Clear {
                        wrong.push(format!("{one} / {two}: {date:?} {:?}", answers(&done)));
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// Both ears wrote the same, and ear 1 was not sure of it.
#[test]
fn a_quiet_check_finds_a_month_that_both_ears_left_out_and_loses_none_that_both_wrote() {
    for (lang, [alone, month, ..], date) in ONE_MONTH {
        let run = |line: &str, third: &str| {
            let place = Place { quiet: true, ..place(lang, line, line) };
            date_of(&Bench::new().engine("gpt-transcribe", [(500, words(third))]).listen(&place).0)
        };
        assert_eq!(run(month, alone).1.as_deref(), Some(date), "{month}: two ears wrote the month");
        assert_ne!(run(alone, month).0, State::Clear, "{alone}: a month that both ears left out");
        assert_eq!(run(alone, alone).0, State::Clear, "{alone}");
    }
}

/// The second ear never came. Then two other engines decide, by the same rule.
#[test]
fn without_a_second_ear_a_month_needs_two_engines_too() {
    for (lang, [alone, month, ..], date) in ONE_MONTH {
        let run = |line: &str, others: [&str; 2]| {
            let place = Place { ear2: None, quiet: true, ..place(lang, line, line) };
            let [first, second] = others.map(words);
            date_of(&Bench::new().engine("mai-2.5", [(400, first)]).engine("gpt-transcribe", [(500, second)]).listen(&place).0)
        };
        assert_ne!(run(alone, [month, alone]).0, State::Clear, "{alone}: one engine has the month");
        // Two of two have the day alone. Nobody has heard a month, and nobody waits for a third one.
        assert_eq!(run(alone, [alone, month]).0, State::Clear, "{alone}");
        for others in [[month, alone], [alone, month]] {
            assert_eq!(run(month, others).1.as_deref(), Some(date), "{month} / {others:?}");
        }
        assert_ne!(run(month, [alone, alone]).0, State::Clear, "{month}: one engine has the month");
        assert_eq!(run(alone, [month, month]).1.as_deref(), Some(date), "{alone}: two engines have the month");
    }
}

/// "روز آنا" behind a price may be "روزانہ", and "في الشهر" may be "in the month". Such a word is no vote for the sure rate of the other ear, in
/// whichever ear it stands: a second engine has to write the sure one. The lists have no such word in English, so nothing changes there.
#[test]
fn a_word_that_only_may_be_a_rate_is_no_vote_for_one_that_is() {
    let rate = |line: &str, lang: &str| madad_core::key_facts::read(line, Some(lang)).into_iter().find(|fact| fact.kind == "per").unwrap_or_else(|| panic!("no rate in {line}"));
    let mut wrong = Vec::new();
    for (lang, sure, maybe, is_maybe) in [
        ("ur", "کرایہ 300 درہم روزانہ ہے۔", "کرایہ 300 درہم روز آنا ہے۔", true),
        ("ur", "کرایہ 300 درہم روزانہ ہے۔", "کرایہ 300 درہم روز ہے۔", true),
        ("ar", "الإيجار 2,000 ريال شهريا.", "الإيجار 2,000 ريال في الشهر.", true),
        ("en", "The rent is 2,000 riyals monthly.", "The rent is 2,000 riyals a month.", false),
    ] {
        assert_eq!((rate(sure, lang).maybe, rate(maybe, lang).maybe), (false, is_maybe), "{sure} / {maybe}");
        for (one, two) in [(sure, maybe), (maybe, sure)] {
            let run = |third: Says| {
                let line = place(lang, sure, "?");
                let ear = |ear: &Ear, text: &str| Ear { text: text.to_owned(), fact: None, ..ear.clone() };
                let line = Place { ear1: ear(&line.ear1, one), ear2: line.ear2.as_ref().map(|own| ear(own, two)), ..line };
                let place = Place { sounds_alike: false, ..line.at(&Doubt::new("per", Some(rate(one, lang)), Some(rate(two, lang)))) };
                Bench::new().engine("mai-2.5", [(400, Says::Fails(EngineError::Network))]).engine("gpt-transcribe", [(500, third)]).listen(&place).0.news.state
            };
            let alone = run(Says::Fails(EngineError::Network));
            if (alone == State::Clear) == is_maybe {
                wrong.push(format!("{one} / {two}: {alone:?} with nobody else"));
            }
            let second = run(words(sure));
            if second != State::Clear {
                wrong.push(format!("{one} / {two}: {second:?} although a second engine wrote {sure}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// "The 15th" is no vote for the whole of "15 January", also when both ears have heard January: two engines have to write the same whole date. And
/// a month that only one of them has must not get lost.
#[test]
fn a_day_without_its_month_makes_no_date_clear() {
    let run = |one: &str, two: &str, third: &str| {
        let line = |day: &str| format!("The tenant leaves on {day} for good.");
        let [first, second, last] = [one, two, third].map(line);
        let failed = Says::Fails(EngineError::Network);
        date_of(&Bench::new().engine("mai-2.5", [(400, failed)]).engine("gpt-transcribe", [(500, words(&last))]).listen(&place("en", &first, &second)).0)
    };
    for (one, two, third, clear) in [
        ("15 January", "16 January", "the 15th", None),
        ("15 January", "16 January", "the 16th", None),
        ("15 January", "16 January", "16 January", Some("16-1")),
        ("15 January", "the 16th", "the 15th", None),
        ("15 January", "the 16th", "the 16th", None),
        ("the 15th", "16 January", "the 15th", None),
        ("the 15th", "16 January", "the 16th", None),
        ("the 15th", "the 16th", "16 January", None),
        // One ear left the month out, and nobody else wrote this whole date: two have the day and two the month, but not the same two.
        ("14 August", "the 14th", "15 August", None),
        ("the 14th", "14 August", "15 August", None),
        ("15 January", "the 16th", "15 January", Some("15-1")),
        ("the 15th", "16 January", "16 January", Some("16-1")),
        // As before: nobody left a month out, or nobody has one.
        ("14 August", "14 September", "14 August", Some("14-8")),
        ("the 15th", "the 16th", "the 16th", Some("16")),
    ] {
        let (state, date, heard) = run(one, two, third);
        assert_eq!(date.as_deref(), clear, "{one} / {two} / {third}: {state:?} {heard:?}");
    }
}

/// "Until 9" is a number for the reader. Two that write it alone do not outvote the ear that heard "until 9 August". Without a month in the
/// lines it is a number like any other, and an hour is another thing than a day.
#[test]
fn a_number_does_not_outvote_the_month_of_one_ear() {
    for (lang, alone, month, hour) in [
        ("en", "The offer stands until 9 for you.", "The offer stands until 9 August for you.", "The offer stands until 9 o'clock for you."),
        ("ar", "العرض ثابت لين 9 لكم.", "العرض ثابت لين 9 أغسطس لكم.", "العرض ثابت لين الساعة 9 لكم."),
    ] {
        let run = |one: &str, two: &str, third: &str| {
            let failed = Says::Fails(EngineError::Network);
            Bench::new().engine("mai-2.5", [(400, failed)]).engine("gpt-transcribe", [(500, words(third))]).listen(&place(lang, one, two)).0.news.state
        };
        for (one, two) in [(alone, month), (month, alone)] {
            assert_eq!(run(one, two, alone), State::Ask, "{one} / {two}");
            assert_eq!(run(one, two, month), State::Clear, "{one} / {two}");
        }
        assert_eq!(run(hour, month, hour), State::Clear, "{hour}");
        let quiet = Place { quiet: true, ..place(lang, alone, alone) };
        let done = Bench::new().engine("gpt-transcribe", [(500, words(alone))]).listen(&quiet).0;
        assert_eq!((done.news.state, number(&done)), (State::Clear, Some(9.0)), "{alone}");
    }
}

/// Two ears with two years, and the judge takes one of them. Whoever listens later and leaves the year out has heard neither: each year has one engine.
/// A second engine with the same year makes it clear. And where nobody wrote a year, nobody is asked for one.
#[test]
fn a_judge_alone_does_not_choose_between_two_years() {
    let mut wrong = Vec::new();
    for (lang, before, name, after) in [
        ("en", "The offer stands until", "August", "for you."),
        ("ar", "العرض ثابت لين", "أغسطس", "لكم."),
        ("ur", "یہ آفر", "اگست", "تک آپ کے لیے ہے۔"),
    ] {
        for day in [3, 14, 21, 22] {
            let [none, first, second] = ["", " 2026", " 2027"].map(|year| format!("{before} {day} {name}{year} {after}"));
            let next_day = format!("{before} {} {name} {after}", day + 1);
            for (one, two, wanted, year) in [
                (&first, &second, &first, Some("2026")),
                (&second, &first, &first, Some("2026")),
                (&none, &next_day, &none, None),
                (&next_day, &none, &none, None),
            ] {
                let run = |third: Says| {
                    let bench = Bench::new()
                        .engine("mai-2.5", [(400, Says::Fails(EngineError::Network))])
                        .engine("gpt-transcribe", [(500, third)])
                        .judge("gemini-3.8-flash", [(600, words("2026"))]);
                    bench.listen(&place(lang, one, two)).0.news
                };
                for third in [Says::Fails(EngineError::Network), words(&none)] {
                    let news = run(third);
                    if year.is_some() && news.state == State::Clear {
                        wrong.push(format!("{one} / {two}: {:?}", news.fact.map(|fact| (fact.value.py_str(), fact.unit))));
                    }
                }
                let news = run(words(wanted));
                let date = news.fact.filter(|_| news.state == State::Clear).map(|fact| (fact.value.py_str(), fact.unit));
                assert_eq!(date, Some((format!("{day}-8"), year.map(str::to_owned))), "{one} / {two} / {wanted}: two engines wrote it");
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// Ear 1 has a year and the second ear is late: a listener that leaves the year out has not confirmed it. When both ears have none, a year that comes
/// later is no doubt about the day.
#[test]
fn a_year_of_one_ear_needs_a_second_engine_that_writes_it() {
    let line = |date: &str| format!("The tenant leaves on {date} for good.");
    let run = |one: &str, two: Option<&str>, third: &str| {
        let [first, last] = [one, third].map(line);
        let second = two.map(line);
        let place = place("en", &first, second.as_deref().unwrap_or(&first));
        let place = Place { ear2: place.ear2.filter(|_| two.is_some()), quiet: true, ..place };
        let done = Bench::new().engine("gpt-transcribe", [(500, words(&last))]).listen(&place).0;
        (done.news.state == State::Clear, done.news.fact.and_then(|fact| fact.unit))
    };
    let (none, year) = ("14 August", "14 August 2026");
    assert!(!run(year, None, none).0);
    assert!(!run(year, Some(none), none).0);
    assert!(!run(none, Some(year), none).0);
    for (one, two) in [(year, None), (year, Some(none)), (none, Some(year)), (year, Some(year))] {
        assert_eq!(run(one, two, year), (true, Some("2026".to_owned())), "{one} / {two:?}");
    }
    assert_eq!(run(year, Some(year), none), (true, Some("2026".to_owned())));
    assert_eq!(run(none, Some(none), year), (true, None));
}

/// Language, the date without a year, with one, with another year, and the day alone.
const ONE_YEAR: [(&str, [&str; 4]); 4] = [
    ("en", ["The tenant leaves on 14 August for good.", "The tenant leaves on 14 August 2026 for good.", "The tenant leaves on 14 August 2027 for good.", "The tenant leaves on the 14th for good."]),
    ("en", ["The offer stands until 21 August for you.", "The offer stands until 21/8/2026 for you.", "The offer stands until 21 August 2027 for you.", "The offer stands until the 21st for you."]),
    ("ar", ["العرض ثابت لين 21 أغسطس لكم.", "العرض ثابت لين 21 أغسطس 2026 لكم.", "العرض ثابت لين 21 أغسطس 2027 لكم.", "العرض ثابت لين يوم 21 لكم."]),
    ("ur", ["یہ آفر 21 اگست تک آپ کے لیے ہے۔", "یہ آفر 21 اگست 2026 تک آپ کے لیے ہے۔", "یہ آفر 21 اگست 2027 تک آپ کے لیے ہے۔", "یہ آفر 21 تاریخ تک آپ کے لیے ہے۔"]),
];

/// Only one ear has the year, in time or as the first of the two. The date is clear with it when a second engine writes the same year, and never
/// because others leave it out, write another one, or because a judge takes one of the two.
#[test]
fn a_year_of_one_ear_is_a_reading_of_its_own() {
    let year_of = |fact: &Fact| fact.unit.clone();
    let mut wrong = Vec::new();
    for (lang, [none, year, other, day]) in ONE_YEAR {
        for (one, two) in [(none, year), (year, none), (day, year), (year, day)] {
            let place = place(lang, one, two);
            let run = |again: Option<&str>, third: Option<&str>, judge: Option<&str>| {
                let said = |text: Option<&str>| text.map_or(Says::Fails(EngineError::Network), words);
                let bench = Bench::new().engine("mai-2.5", [(400, said(again))]).engine("gpt-transcribe", [(500, said(third))]);
                let bench = if let Some(judge) = judge { bench.judge("gemini-3.8-flash", [(600, words(judge))]) } else { bench };
                bench.listen(&place).0
            };
            for again in [None, Some(two), Some(none)] {
                let done = run(again, Some(year), None);
                let fact = done.news.fact.as_ref().filter(|_| done.news.state == State::Clear);
                let is_changed = done.news.words.as_ref().is_some_and(|words| words.contains("2026"));
                let won = done.news.readings.iter().max_by_key(|reading| reading.ears).and_then(|reading| reading.fact.as_ref()).and_then(year_of);
                if fact.and_then(year_of).as_deref() != Some("2026") || is_changed != (one != year) || won.as_deref() != Some("2026") {
                    wrong.push(format!("{one} / {two}, then {again:?} and the year: {:?} {:?} {won:?}", date_of(&done), done.news.words));
                }
                for third in [Some(none), Some(other), Some(day), None] {
                    for judge in [None, Some("2026"), Some("!2026")] {
                        let done = run(again, third, judge);
                        let years: Vec<Option<String>> = done.news.readings.iter().filter_map(|reading| reading.fact.as_ref()).map(year_of).collect();
                        if done.news.state != State::Ask || years.len() < 2 || !years.contains(&Some("2026".to_owned())) {
                            wrong.push(format!("{one} / {two}, then {again:?} and {third:?}, judge {judge:?}: {:?} {years:?}", date_of(&done)));
                        }
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// One ear has another day with a year, and two have written this day without one. Nobody else has heard whether a year was said.
#[test]
fn a_year_beside_another_day_is_still_heard() {
    let line = |date: &str| format!("The tenant leaves on {date} for good.");
    let run = |one: &str, two: &str, third: &str| {
        let failed = Says::Fails(EngineError::Network);
        let done = Bench::new().engine("mai-2.5", [(400, failed)]).engine("gpt-transcribe", [(500, words(&line(third)))]).listen(&place("en", &line(one), &line(two))).0;
        (done.news.state, done.news.fact.map(|fact| (fact.value.py_str(), fact.unit)))
    };
    for (one, two) in [("15 August 2026", "16 August"), ("16 August", "15 August 2026")] {
        assert_eq!(run(one, two, "16 August").0, State::Ask, "{one} / {two}");
    }
    for (one, two) in [("15 August 2026", "16 August 2026"), ("16 August 2026", "15 August 2026")] {
        assert_eq!(run(one, two, "16 August 2026"), (State::Clear, Some(("16-8".to_owned(), Some("2026".to_owned())))), "{one} / {two}");
    }
    // Nobody has a year: the third one decides about the day alone, as before.
    assert_eq!(run("15 August", "16 August", "16 August"), (State::Clear, Some(("16-8".to_owned(), None))));
}

/// Who leaves the year out says nothing about it, and no vote for the year that stands on the screen.
#[test]
fn an_answer_without_a_year_is_no_vote_for_one_of_two_years() {
    let line = |year: &str| format!("The tenant leaves on 14 August{year} for good.");
    let [first, second, none] = ["2026", "2027", ""].map(|year| line(&format!(" {year}").trim_end().replace("  ", " ")));
    for (one, two) in [(&first, &second), (&second, &first)] {
        for again in [&none, two] {
            let run = |third: &str| Bench::new().engine("mai-2.5", [(400, words(again))]).engine("gpt-transcribe", [(500, words(third))]).listen(&place("en", one, two)).0;
            let done = run(&none);
            assert_eq!(done.news.state, State::Ask, "{one} / {two} / {again}: {:?}", done.news.fact.map(|fact| (fact.text, fact.unit)));
            let done = run(two);
            assert_eq!((done.news.state, done.news.fact.and_then(|fact| fact.unit)), (State::Clear, two.split(' ').nth(6).map(str::to_owned)), "{one} / {two} / {again}");
        }
    }
}

#[test]
fn the_words_of_the_neighbours_never_change_the_place() {
    let place = place("en", "I can give you fifteen percent", "I can give you fifty percent");
    let run = |text: &str| {
        let done = Bench::new().engine("mai-2.5", [(400, words(text))]).listen(&place).0;
        (answers(&done)[0].1, done.news.state)
    };
    assert_eq!(run("Okay. We need 30 days. I can give you fifteen percent. And we start on Monday."), ("vote", State::Clear));
    assert_eq!(run("Okay. We need 30 days. I can give you fifteen percent. And 40 boxes."), ("elsewhere", State::Ask), "no ear wrote the 40");
    assert_eq!(run("Fifty percent? No, no. I can give you fifteen percent"), ("elsewhere", State::Ask), "both readings are in the clip");
    assert_eq!(run("I can give you"), ("elsewhere", State::Ask), "a cut answer does not say that nobody said it");
    assert_eq!(run("I can give you fifteen hundred"), ("vote", State::Ask), "a third reading, never half a number");
    assert_eq!(run("मैं पंद्रह प्रतिशत दे सकता हूँ"), ("wrong_letters", State::Ask));
    assert_eq!(run(" . "), ("empty", State::Ask));
}

#[test]
fn a_lost_not_needs_two_engines_that_heard_the_words_around_it() {
    let (with, without) = ("We can not deliver the goods today", "We can deliver the goods today");
    let bench = |text: &str| Bench::new().engine("mai-2.5", []).engine("gpt-transcribe", [(300, words(text))]);
    let done = bench(without).listen(&place("en", with, without)).0;
    assert_eq!((done.news.state, done.news.fact, done.news.words.as_deref(), done.news.ears), (State::Clear, None, Some(""), 2), "nobody said not");
    let done = bench(with).listen(&place("en", with, without)).0;
    assert_eq!((done.news.state, done.news.fact.map(|fact| fact.kind), done.news.words), (State::Clear, Some("not".into()), None));
    let done = bench("We can now deliver the goods").listen(&place("en", with, without)).0;
    assert_eq!((done.news.state, done.news.ears), (State::Clear, 2));
}

#[test]
fn a_name_is_the_same_name_in_two_spellings_but_two_names_stay_two() {
    let line = |name: &str| format!("Please call {name} about the papers");
    let run = |one: &str, two: &str, third: &str| {
        let place = name_place("en", &line(one), &line(two), [one, two]);
        let bench = Bench::new().engine("gpt-transcribe", [(300, words(&line(third)))]);
        assert_eq!(bench.listen(&place).0.news.state, State::Ask, "two against one is not enough for a name");
        let bench = ["gpt-transcribe", "groq-whisper"].into_iter().fold(Bench::new(), |bench, id| bench.engine(id, [(300, words(&line(third)))]));
        let done = bench.listen(&place).0;
        (done.news.state, done.news.fact.map(|fact| fact.text))
    };
    assert_eq!(run("Khalid", "Walid", "Khaled"), (State::Clear, Some("Khalid".into())), "the user's own spelling stays");
    assert_eq!(run("Khalid", "Walid", "Majid"), (State::Ask, None));
    assert_eq!(run("Samir", "Samira", "Samira"), (State::Clear, Some("Samira".into())), "one letter is the whole difference");
}

/// A place with the answer about sounding alike that a real call gives it.
fn as_in_a_call(place: Place) -> Place {
    Place { sounds_alike: sound_alike(place.ear1.fact.as_ref(), place.ear2.as_ref().and_then(|ear| ear.fact.as_ref()), &place.language), ..place }
}

/// Every engine loses a short word more often than it invents one. So two engines without it do not beat the one that heard it.
#[test]
fn two_against_one_never_take_a_not_away() {
    for (lang, with, without) in [
        ("en", "We can not deliver the goods today", "We can deliver the goods today"),
        ("ar", "إحنا ما نقدر نسلم البضاعة اليوم", "إحنا نقدر نسلم البضاعة اليوم"),
        ("ur", "ہم آج مال نہیں بھیج سکتے", "ہم آج مال بھیج سکتے"),
    ] {
        let place = as_in_a_call(place(lang, with, without));
        let run = |ids: &[&str], text: &str| ids.iter().fold(Bench::new(), |bench, id| bench.engine(id, [(300, words(text))])).listen(&place).0;
        assert_eq!(run(&["gpt-transcribe"], without).news.state, State::Ask, "{lang}");
        let done = run(&["gpt-transcribe", "groq-whisper"], without);
        assert_eq!((done.news.state, done.news.fact, done.news.ears), (State::Clear, None, 3), "{lang}: three against one");
        let done = run(&["gpt-transcribe", "groq-whisper"], with);
        assert_eq!((done.news.state, done.news.fact.map(|fact| fact.kind)), (State::Clear, Some("not".into())), "{lang}");
    }
}

/// What one engine that wrote `text` votes for: the words of the reading that it makes the stronger one, "" for "nothing was
/// said there", or no vote.
fn vote(place: &Place, text: &str) -> Option<String> {
    let done = Bench::new().engine("gpt-transcribe", [(300, words(text))]).listen(&Place { sounds_alike: true, ..place.clone() }).0;
    let before: Vec<Option<f64>> = [Some(&place.ear1), place.ear2.as_ref()].into_iter().flatten().map(|ear| ear.fact.as_ref().and_then(|fact| fact.value.num())).collect();
    (answers(&done)[0].1 == "vote").then(|| {
        let readings = &done.news.readings;
        let own = readings.iter().max_by_key(|reading| reading.ears).filter(|most| most.ears > 1).or(readings.get(before.len())).expect("its reading");
        own.fact.as_ref().map_or_else(String::new, |fact| fact.text.clone())
    })
}

#[test]
fn an_answer_with_both_readings_in_the_line_is_no_vote() {
    let mut wrong = Vec::new();
    let (rent, two_prices) = ("the rent is 9,000 riyals a month", "5,000 riyals for the first and 5,000 riyals for the second");
    for (lang, one, two, heard, want) in [
        ("en", "the price is 5,000 per month", "the price is 8,000 per month", "the price is 5,000 no 8,000 per month", None),
        ("en", "the price is 5,000 per month", "the price is 8,000 per month", "the price is 5,000, sorry, 8,000 per month", None),
        ("en", "the price is 5,000 per month", "the price is 8,000 per month", "the price is not 5,000 it's 8,000 per month", None),
        ("en", "the price is 5,000 per month", "the price is 8,000 per month", "the price is 8,000 per month", Some("8,000")),
        ("en", "the price is 7,000 per month", "the price is 9,000 per month", "the price is 7,000 no 6,000 per month", None),
        ("en", "it is nine thousand for all", "it is five thousand for all", "it is nine thousand, sorry, five thousand for all", None),
        ("en", "we meet on the 15th in the office", "we meet on the 16th in the office", "we meet on the 15th no the 16th in the office", None),
        ("en", "we meet on the 15th in the office", "we meet on the 16th in the office", "we meet on the 16th in the office", Some("16th")),
        ("ar", "السعر خمسة آلاف درهم في الشهر", "السعر ثمانية آلاف درهم في الشهر", "السعر خمسة آلاف درهم لا ثمانية آلاف درهم في الشهر", None),
        ("ar", "السعر خمسة آلاف درهم في الشهر", "السعر ثمانية آلاف درهم في الشهر", "السعر خمسة آلاف لا ثمانية آلاف درهم في الشهر", None),
        ("ar", "السعر خمسة آلاف درهم في الشهر", "السعر ثمانية آلاف درهم في الشهر", "السعر 8000 درهم في الشهر", Some("ثمانية آلاف درهم")),
        ("ur", "قیمت پانچ ہزار روپے مہینہ ہے", "قیمت آٹھ ہزار روپے مہینہ ہے", "قیمت پانچ ہزار روپے نہیں آٹھ ہزار روپے مہینہ ہے", None),
        ("ur", "قیمت پانچ ہزار روپے مہینہ ہے", "قیمت آٹھ ہزار روپے مہینہ ہے", "قیمت پانچ ہزار نہیں آٹھ ہزار روپے مہینہ ہے", None),
        ("ur", "قیمت پانچ ہزار روپے مہینہ ہے", "قیمت آٹھ ہزار روپے مہینہ ہے", "قیمت 8000 روپے مہینہ ہے", Some("آٹھ ہزار روپے")),
        // The line itself has two numbers, and each has its partner.
        ("en", "9,000 riyals for the first and 5,000 riyals for the second", two_prices, "9,000 riyals for the first and 5,000 riyals for the second", Some("9,000 riyals")),
        // Something stands there, and nobody can read it. That is not "nobody said it".
        ("en", rent, "the rent is 7,000 riyals a month", "the rent is ninetausend riyals a month", None),
        ("en", rent, "the rent is 7,000 riyals a month", "the rent is a month", Some("")),
        ("ur", "کرایہ نو ہزار روپے مہینہ ہو گا", "کرایہ سات ہزار روپے مہینہ ہو گا", "کرایہ نوہزاار روپے مہینہ ہو گا", None),
    ] {
        let got = vote(&place(lang, one, two), heard);
        if got.as_deref() != want {
            wrong.push(format!("{heard}: {got:?}, not {want:?}"));
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

#[test]
fn a_line_that_is_only_a_number_can_be_corrected_by_a_number_alone() {
    for (lang, one, heard, want) in [
        ("en", "Nine thousand.", "Five thousand.", Some("Five thousand")),
        ("ar", "تسعة آلاف", "خمسة آلاف", Some("خمسة آلاف")),
        ("ur", "نو ہزار", "پانچ ہزار", Some("پانچ ہزار")),
        // Nobody knows whether that is a price for the people, so it is asked too.
        ("en", "Nine thousand.", "Five thousand people were there.", Some("Five thousand")),
        ("en", "Nine thousand.", "Five thousand. Six thousand.", None),
        ("en", "Nine thousand.", "On Friday.", None),
        // Another number of the same sort is always asked (decided on 26 December), also when nothing else of the line is there.
        ("en", "The price is nine thousand.", "Five thousand.", Some("Five thousand")),
    ] {
        let place = Place { quiet: true, ..place(lang, one, one) };
        let done = Bench::new().engine("gpt-transcribe", [(300, words(heard))]).listen(&place).0;
        let other = done.news.readings.get(1).and_then(|reading| reading.fact.as_ref()).map(|fact| fact.text.trim_end_matches('.').to_owned());
        assert_eq!((done.news.state == State::Ask, other.as_deref()), (want.is_some(), want), "{heard}");
    }
}

#[test]
fn a_yes_and_a_no_in_one_answer_are_no_vote() {
    let place = |lang: &str, one: &str, yes: &str, two: &str, no: &str| {
        let ear = |family: &str, text: &str, word: &str, says: &str| Ear { family: family.to_owned(), text: text.to_owned(), fact: Some(Fact { value: Value::from(says), ..fact_in(text, word, "yesno") }) };
        Place { language: lang.into(), ear1: ear("soniox", one, yes, "yes"), ear2: Some(ear("microsoft", two, no, "no")), ..place("en", SEVEN, NINE) }
    };
    let (short, long) = (place("en", "yes", "yes", "no", "no"), place("en", "yes we can", "yes", "no we can't", "no"));
    let (arabic, urdu) = (place("ar", "نعم", "نعم", "لا", "لا"), place("ur", "ہاں", "ہاں", "نہیں", "نہیں"));
    assert!(as_in_a_call(short.clone()).sounds_alike);
    let mut wrong = Vec::new();
    for (place, heard, want) in [
        (&short, "yes", Some("yes")),
        (&short, "no", Some("no")),
        (&short, "yeah", Some("yes")),
        (&short, "yes okay", Some("yes")),
        (&short, "nope", Some("no")),
        (&short, "no problem", Some("yes")),
        (&short, "No problem, that works.", Some("yes")),
        (&short, "yes, no problem", Some("yes")),
        // Nobody heard the line before it, and behind anything but a question it is no yes.
        (&short, "why not", None),
        (&short, "absolutely not", None),
        (&short, "yeah, no", None),
        (&short, "no worries", None),
        (&short, "no worries, yes", Some("yes")),
        (&short, "No, problem is the price", Some("no")),
        (&short, "no no yes", None),
        (&short, "yes. no.", None),
        (&short, "no, wait, yes", None),
        (&short, "hello", None),
        (&long, "yes we can", Some("yes")),
        (&long, "yeah we can", Some("yes")),
        (&long, "no we can't", Some("no")),
        (&long, "yes we can no we can't", None),
        (&long, "no problem we can", Some("yes")),
        (&long, "no worries we can", None),
        (&arabic, "نعم", Some("نعم")),
        (&arabic, "ايوه", Some("نعم")),
        (&arabic, "ما في مشكلة", Some("نعم")),
        (&arabic, "لا مشكلة", Some("نعم")),
        (&arabic, "ليش لا", None),
        (&arabic, "طبعا لا", None),
        (&arabic, "ما في مانع", None),
        (&arabic, "لا مانع", None),
        (&arabic, "لا", Some("لا")),
        (&arabic, "لا نعم", None),
        (&urdu, "جی ہاں", Some("ہاں")),
        (&urdu, "کوئی مسئلہ نہیں", Some("ہاں")),
        (&urdu, "کیوں نہیں", None),
        (&urdu, "جی بالکل نہیں", None),
        (&urdu, "ok نہیں", None),
        (&urdu, "کوئی بات نہیں", None),
        (&urdu, "نہیں", Some("نہیں")),
        (&urdu, "نہیں ہاں", None),
    ] {
        let got = vote(place, heard);
        if got.as_deref() != want {
            wrong.push(format!("{heard}: {got:?}, not {want:?}"));
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
    // As the two ears are compared today: a "no" on one side, nothing on the other.
    let place = self::place("en", "yes", "no");
    for heard in ["yes. no.", "no problem", "why not", "no worries"] {
        assert_eq!(vote(&place, heard), None, "{heard}");
    }
    assert_eq!(vote(&place, "no").as_deref(), Some("no"));
}

/// Two ears that differ in the "no" of one answer are always asked, whatever a third one hears. An answer that both heard, and that has a yes
/// word and a no word in it, is confirmed by the same answer and by no other.
#[test]
fn a_no_beside_a_yes_word_is_asked_and_never_a_yes() {
    let place = |lang: &str, one: (&str, &str), two: (&str, &str)| {
        let ear = |family: &str, (text, says): (&str, &str)| Ear { family: family.to_owned(), text: text.to_owned(), fact: Some(Fact { value: Value::from(says), ..fact_in(text, text, "yesno") }) };
        Place { language: lang.into(), ear1: ear("soniox", one), ear2: Some(ear("microsoft", two)), ..place("en", SEVEN, NINE) }
    };
    for (lang, one, two, heard, want) in [
        ("ur", ("جی بالکل", "yes"), ("جی بالکل نہیں", "no"), ["جی بالکل", "جی بالکل نہیں", "ہاں", "نہیں"], [None; 4]),
        ("en", ("absolutely", "yes"), ("absolutely not", "no"), ["absolutely", "absolutely not", "yes", "no"], [None; 4]),
        ("ar", ("طبعا", "yes"), ("طبعا لا", "no"), ["طبعا", "طبعا لا", "نعم", "لا"], [None; 4]),
        // Both heard the same words, and nobody can know what they say.
        ("ur", ("ok نہیں", "no"), ("ok نہیں", "yes"), ["ok نہیں", "ok", "ہاں", "نہیں"], [None; 4]),
        ("en", ("why not", "no"), ("why not", "yes"), ["why not", "yes", "no", "okay"], [None; 4]),
        ("ur", ("جی بالکل نہیں", "no"), ("جی بالکل نہیں", "no"), ["جی بالکل نہیں", "ok نہیں", "کیوں نہیں", "نہیں"], [Some("جی بالکل نہیں"), None, None, Some("جی بالکل نہیں")]),
        // The line before was a question, so both ears' "why not" is a yes.
        ("ur", ("کیوں نہیں", "yes"), ("کیوں نہیں", "yes"), ["کیوں نہیں", "ok نہیں", "جی بالکل نہیں", "ہاں"], [Some("کیوں نہیں"), None, None, Some("کیوں نہیں")]),
    ] {
        // Two ears that say the same are listened to again only when ear 1 was not sure.
        let place = Place { quiet: one == two, ..place(lang, one, two) };
        assert_eq!(heard.map(|heard| vote(&place, heard)), want.map(|want| want.map(str::to_owned)), "{one:?} and {two:?}");
    }
}

#[test]
fn one_engine_is_never_enough() {
    let down = || [(300, Says::Fails(EngineError::Refused(503)))];
    // Both ears are one and the same engine: what it says twice is one vote.
    let mut twice = place("en", NINE, NINE);
    twice.ear2.as_mut().unwrap().family = twice.ear1.family.clone();
    for quiet in [true, false] {
        let done = Bench::new().engine("gpt-transcribe", down()).listen(&Place { quiet, ..twice.clone() }).0;
        assert_eq!((done.news.state, done.news.why), (State::NotChecked, Some(Why::NoOtherEar)));
        assert_eq!((done.news.fact, done.news.readings[0].ears), (None, 1));
    }
    // No second ear at all: two other engines are asked, and one of them is enough.
    let alone = Place { ear2: None, quiet: true, ..place("en", NINE, NINE) };
    let done = Bench::new().engine("gpt-transcribe", down()).engine("scribe-v3", down()).listen(&alone).0;
    assert_eq!((done.news.state, done.news.why, done.counts.listens.len()), (State::NotChecked, Some(Why::NoOtherEar), 2));
    let (done, told) = Bench::new().engine("gpt-transcribe", down()).engine("scribe-v3", [(800, words(NINE))]).listen(&alone);
    assert_eq!((done.news.state, number(&done), done.news.ears, told.len()), (State::Clear, Some(9_000.0), 2, 0));
}

#[test]
fn a_number_that_nobody_can_read_is_never_clear() {
    let line = "The price is 9,000 riyals for the whole order";
    let mut unread = place("en", line, line);
    for ear in [Some(&mut unread.ear1), unread.ear2.as_mut()].into_iter().flatten() {
        ear.fact.as_mut().unwrap().value = Value::from("nain thousand");
    }
    let done = Bench::new().listen(&unread).0;
    assert_eq!((done.news.state, done.news.why), (State::NotChecked, Some(Why::Unreadable)));
}

/// "With 150" and سات سو پچاس, 750, are one sound, and "ten minutes" and "ten months" are one word in Urdu letters. However many engines write
/// the same, nobody has heard which it is. One that writes it plainly settles it.
#[test]
fn a_number_that_sounds_like_another_one_needs_somebody_who_writes_it_plainly() {
    for (line, plain, value) in [
        ("ٹرے کے ساتھ 150 روپے لوں گا", "ٹرے کے ساتھ ایک سو پچاس روپے لوں گا", 150.0),
        ("مستری 10 منٹس لیٹ آیا", "مستری 10 منٹ لیٹ آیا", 10.0),
    ] {
        // The check that nobody sees, and "listen again" of our user.
        for (quiet, round) in [(true, 1), (false, 2)] {
            let heard = |third: &str| {
                let bench = Bench::new().engine("gpt-transcribe", [(400, words(third))]).engine("scribe-v3", [(500, words(third))]);
                bench.listen(&Place { quiet, round, ..place("ur", line, line) }).0
            };
            let same = heard(line);
            assert_eq!((same.news.state, same.news.fact), (State::NotChecked, None), "{line}, round {round}");
            let plainly = heard(plain);
            assert_eq!((plainly.news.state, number(&plainly)), (State::Clear, Some(value)), "{line}, round {round}");
        }
    }
    // One ear wrote the number in two pieces: put together it is still the doubtful word.
    for (pieces, line, plain, value) in [
        ("ٹرے کے ساتھ 1,000 200 روپے لوں گا", "ٹرے کے ساتھ 1,200 روپے لوں گا", "ٹرے کے ساتھ ایک ہزار دو سو روپے لوں گا", 1200.0),
        ("ٹرے کے ساتھ 100 50 روپے لوں گا", "ٹرے کے ساتھ 150 روپے لوں گا", "ٹرے کے ساتھ ایک سو پچاس روپے لوں گا", 150.0),
    ] {
        for (ear1, ear2) in [(pieces, line), (line, pieces)] {
            let heard = |third: &str| {
                let bench = Bench::new().engine("gpt-transcribe", [(400, words(third))]).engine("scribe-v3", [(500, words(third))]);
                bench.listen(&Place { quiet: true, ..place("ur", ear1, ear2) }).0
            };
            assert_eq!(heard(line).news.state, State::NotChecked, "{ear1} | {ear2}");
            let plainly = heard(plain);
            assert_eq!((plainly.news.state, number(&plainly)), (State::Clear, Some(value)), "{ear1} | {ear2}");
        }
    }
    // A 70 sounds like 77 in Urdu, and nobody can write it more plainly: three who heard it are enough, as for every other number.
    for line in ["قیمت 70 روپے ہے", "قیمت ستر روپے ہے", "قیمت 70,000 روپے ہے", "قیمت 270 روپے ہے"] {
        for (quiet, round) in [(true, 1), (false, 2)] {
            let bench = Bench::new().engine("gpt-transcribe", [(400, words(line))]).engine("scribe-v3", [(500, words(line))]);
            let done = bench.listen(&Place { quiet, round, ..place("ur", line, line) }).0;
            assert_eq!(done.news.state, State::Clear, "{line}, round {round}");
        }
    }
}

#[test]
fn other_is_counted_and_never_a_vote() {
    let bench = Bench::new().engine("mai-2.5", [(400, words(NINE))]).judge("gemini-3.8-flash", [(900, words("8,000"))]);
    let (done, _) = bench.listen(&Place { sounds_alike: true, ..place("en", SEVEN, NINE) });
    assert_eq!((done.news.state, answers(&done)[1]), (State::Ask, ("gemini-3.8-flash", "other")));
    assert_eq!(done.news.readings.len(), 2, "8,000 is not among the readings");
}

#[test]
fn the_users_own_listen_again_is_the_same_loop() {
    // Clear already, and both ears agree: the user sees at once that it is heard again.
    let again = Place { round: 2, ..place("en", NINE, NINE) };
    let (done, told) = Bench::new().engine("gpt-transcribe", [(700, words(NINE))]).listen(&again);
    assert_eq!(told, [(0, Checking { tries: 1 })]);
    assert_eq!((done.news.state, done.news.round, done.news.ears, done.counts.ms), (State::Clear, 2, 3, 700));
    // The third engine hears something else: now it is open again.
    let (done, _) = Bench::new().engine("gpt-transcribe", [(700, words(SEVEN))]).listen(&again);
    assert_eq!((done.news.state, done.news.round), (State::Ask, 2));
}

#[test]
fn the_judge_comes_from_a_family_that_has_not_listened() {
    let bench = Bench::new()
        .engine("gpt-transcribe", [(400, words(NINE))])
        .judge("gpt-6.3-astra", [(500, words("9,000"))])
        .judge("gemini-3.8-flash", [(500, words("9,000"))]);
    let (done, _) = bench.listen(&Place { sounds_alike: true, ..place("en", SEVEN, NINE) });
    assert_eq!(answers(&done), [("gpt-transcribe", "vote"), ("gemini-3.8-flash", "vote")]);
    assert_eq!((done.news.state, done.news.ears), (State::Clear, 3));
    let right: Vec<Option<bool>> = done.counts.listens.iter().map(|listen| listen.right).collect();
    assert_eq!(right, [Some(true), Some(true)]);

    // The only judge is of a family that has a vote: it would be the same voice twice. Nobody asks it.
    let run = |says: Says| {
        let bench = Bench::new().engine("gpt-transcribe", [(400, says)]).judge("gpt-6.3-astra", [(500, words("9,000"))]);
        let done = bench.listen(&Place { sounds_alike: true, ..place("en", SEVEN, NINE) }).0;
        (done.news.state, bench.asked("gpt-6.3-astra").len(), done.news.readings[1].ears)
    };
    assert_eq!(run(words(NINE)), (State::Ask, 0, 2));
    // Its engine was asked and has not voted: the judge is a new voice.
    assert_eq!(run(Says::Fails(EngineError::Network)), (State::Ask, 1, 2));
}

/// An engine that waits for ear 1's next line has no vote yet, and may still get one. The judge of its company would be the same voice twice, whether
/// that line comes while the judge listens or when it has chosen.
#[test]
fn the_judge_is_not_of_a_family_that_waits_for_the_next_line() {
    // How it ends, how often the judge was asked, and how many heard 15 and 50.
    let run = |judge: &str, sounds_alike: bool, next_at: i64| {
        let mut bench = Bench::new()
            .engine("assemblyai-sync", [(500, words("The price is 50 riyals."))])
            .engine("gpt-transcribe", [(700, words("The price is 50 riyals and the deposit is 900 riyals."))])
            .judge(judge, [(400, words("50"))]);
        bench.sound.next = Some((next_at, "And the deposit is 900 riyals.".to_owned()));
        let mut place = place("en", "The price is 15 riyals.", "The price is 50 riyals.");
        place.ear2.as_mut().unwrap().family = info("assemblyai-sync").family.to_owned();
        place.sounds_alike = sounds_alike;
        let done = bench.listen(&place).0;
        (done.news.state, bench.asked(judge).len(), done.news.readings.iter().map(|reading| reading.ears).collect::<Vec<_>>())
    };
    // The judge would listen from 700 to 1,100. Two companies against one are not enough for two numbers that sound alike.
    for (next_at, ears) in [(900, vec![1, 2]), (3_000, vec![1, 2]), (i64::MAX, vec![1, 1])] {
        assert_eq!(run("gpt-6.3-astra", true, next_at), (State::Ask, 0, ears), "{next_at}");
    }
    // They are for two that do not, and a third company is a new voice at any time.
    assert_eq!(run("gpt-6.3-astra", false, 3_000), (State::Clear, 0, vec![1, 2]));
    for next_at in [900, 3_000] {
        assert_eq!(run("gemini-3.8-flash", true, next_at), (State::Clear, 1, vec![1, 3]), "{next_at}");
    }
}

// ---------------------------------------------------------------- money, loops, stop

#[test]
fn a_thousand_places_and_three_calls_never_cost_more_than_the_limits() {
    let clock: Arc<PretendClock> = Arc::default();
    let dear = Says::Fails(EngineError::Network); // counts at its highest price: nobody knows whether it is on the bill
    let engines: Vec<Arc<Pretend>> =
        ["mai-2.5", "gpt-transcribe"].map(|id| Pretend::with(&clock, info(id), (0..5_000).map(|n| (n % 3_000 + 1, dear.clone())))).to_vec();
    let judge = Pretend::with(&clock, info("gemini-3.8-flash"), (0..5_000).map(|n| (n % 900 + 1, words("9,000"))));
    let again = Again::new(engines.iter().map(|engine| Arc::clone(engine) as Arc<dyn ClipEngine>).collect(), vec![Arc::clone(&judge) as Arc<dyn Judge>])
        .with_clock(Arc::clone(&clock) as Arc<dyn Clock>);
    let (whole, own) = (130_000, 50_000);
    let everything = Limit::new(Highest { loops: 60, micro_usd: whole });
    let calls = [(); 3].map(|()| everything.inside(Highest { loops: 25, micro_usd: own }));
    let place = Place { sounds_alike: true, ..place("en", SEVEN, NINE) };
    let sound = Sound::default();
    let (mut too_many, mut no_money, mut asked) = (0, 0, 0);
    for _ in 0..12 {
        let running = (0..90).map(|n| {
            let (again, place, call) = (&again, &place, InCall { clips: &sound, names: &[], limit: &calls[n % 3] });
            Box::pin(async move { again.listen(place, &call, &mut |_| {}).await }) as Pin<Box<dyn Future<Output = Done> + '_>>
        });
        for done in clock.run(all(running.collect())) {
            match done.news.why {
                Some(Why::TooMany) => too_many += 1,
                Some(Why::Money) => no_money += 1,
                _ => asked += 1,
            }
            assert_eq!(done.news.fact, None);
        }
        assert!(everything.micro_usd() <= whole && calls.iter().all(|call| call.micro_usd() <= own));
    }
    println!("{asked} asked, {too_many} too many at once, {no_money} without money; {} of {whole} spent", everything.micro_usd());
    assert_eq!(too_many + no_money + asked, 1_080);
    // Every answer takes a millisecond or more, so nobody makes room while the 90 of the first round ask one after another.
    assert!(too_many >= 30, "60 at the same time, and 90 wanted to");
    assert!(no_money > 100 && asked > 10 && everything.micro_usd() > whole / 2);
    assert_eq!(everything.micro_usd(), calls.iter().map(Limit::micro_usd).sum::<u64>());
}

#[test]
fn what_is_off_is_no_try_and_the_next_one_takes_its_place() {
    let off = || [(0, Says::Fails(EngineError::Off))];
    let place = Place { sounds_alike: true, ..place("en", SEVEN, NINE) };
    // The engine of ear 2 is off, and the first judge too: still three listens, and the clip keeps its length.
    let bench = Bench::new()
        .engine("mai-2.5", off())
        .engine("groq-whisper", [(500, words(NINE))])
        .engine("scribe-v3", [(400, words(SEVEN))])
        .judge("gemini-3.8-flash", off())
        .judge("gpt-6.3-astra", [(300, words("9,000"))]);
    let (done, told) = bench.listen(&place);
    let mut all = answers(&done);
    all.sort_unstable();
    assert_eq!(all, [("gemini-3.8-flash", "off"), ("gpt-6.3-astra", "vote"), ("groq-whisper", "vote"), ("mai-2.5", "off"), ("scribe-v3", "vote")]);
    assert_eq!((done.news.state, done.news.tries, done.counts.tries), (State::Ask, 3, 3), "3 against 2, and they sound alike");
    assert!(told.iter().all(|(_, checking)| checking.tries <= 3));
    assert_eq!((bench.asked("scribe-v3")[0].clip_ms, bench.asked("gpt-6.3-astra")[0].clip_ms), (5_600, 5_600));
    assert_eq!(bench.asked("groq-whisper")[0].clip_ms, 2_600);
    // Nobody else is there: no try, no money, and the question.
    let bench = Bench::new().engine("mai-2.5", off()).judge("gemini-3.8-flash", off());
    let done = bench.listen(&place).0;
    assert_eq!((done.news.state, done.news.tries, done.counts.micro_usd, done.counts.ms), (State::Ask, 0, 0, 0));
}

#[test]
fn an_engine_without_a_price_is_never_asked() {
    let clock: Arc<PretendClock> = Arc::default();
    let free = Price { rate: Rate::per_hour(0), ..info("gpt-transcribe").price };
    let free: &'static Info = Box::leak(Box::new(Info { price: free, ..*info("gpt-transcribe") }));
    let engine = Pretend::with(&clock, free, [(100, words(NINE))]);
    let bench = Bench { clock, engines: vec![Arc::clone(&engine)], ..Bench::new() };
    let done = bench.listen(&place("en", SEVEN, NINE)).0;
    assert_eq!((engine.asked().len(), answers(&done)[0].1), (0, "no_price"));
    assert_eq!((done.news.state, done.news.why, done.counts.micro_usd), (State::NotChecked, Some(Why::Money), 0));
}

#[test]
fn when_the_money_is_enough_for_the_engines_only_the_judge_is_not_asked() {
    let mut bench = Bench::new().engine("mai-2.5", [(400, words(NINE))]).judge("gemini-3.8-flash", [(500, words("9,000"))]);
    bench.limit = Limit::new(Highest { loops: 1, micro_usd: 1_000 });
    let done = bench.listen(&Place { sounds_alike: true, ..place("en", SEVEN, NINE) }).0;
    assert_eq!(answers(&done), [("mai-2.5", "vote"), ("gemini-3.8-flash", "no_money")]);
    assert_eq!(done.news.state, State::Ask, "both readings are there, so the question is honest");
    assert!(bench.asked("gemini-3.8-flash").is_empty() && bench.limit.micro_usd() == done.counts.micro_usd);
}

#[test]
fn a_stop_ends_the_loops_that_run_and_starts_no_new_one() {
    let bench = Bench::new().engine("mai-2.5", [(3_000, words(NINE)), (3_000, words(NINE))]);
    let place = place("en", SEVEN, NINE);
    let again = bench.again();
    let call = bench.call();
    let listen = || Box::pin(async { Some(again.listen(&place, &call, &mut |_| {}).await) }) as Pin<Box<dyn Future<Output = Option<Done>> + '_>>;
    let stop = Box::pin(async {
        bench.clock.sleep_until(1_200).await;
        bench.limit.stop();
        None::<Done>
    });
    let ended = bench.clock.run(all(vec![listen(), listen(), stop]));
    for done in ended.into_iter().flatten() {
        assert_eq!((done.news.state, done.news.why, done.counts.ms), (State::NotChecked, Some(Why::Stopped), 1_200));
        assert!(done.counts.micro_usd > 0, "its clip had left");
        assert_eq!(done.news.readings.len(), 2, "both readings are still told");
    }
    let done = bench.listen(&place).0;
    assert_eq!((done.news.why, done.counts.ms, bench.asked("mai-2.5").len()), (Some(Why::Stopped), 0, 2));
    assert_eq!(bench.limit.loops(), 0);
}

#[test]
fn a_line_that_is_longer_than_a_clip_may_be_is_not_checked() {
    let run = |end_ms: i64| {
        let bench = Bench::new().engine("mai-2.5", [(400, words(NINE))]).engine("gpt-transcribe", [(500, words(NINE))]);
        let (done, told) = bench.listen(&Place { end_ms, ..place("en", SEVEN, NINE) });
        let clips: Vec<u64> = bench.asked("mai-2.5").iter().map(|asked| asked.clip_ms).collect();
        (done.news.state, done.news.why, clips, bench.limit.micro_usd() > 0, told.is_empty())
    };
    // The line begins at 20,000, and the longer clip has 1,800 ms more on both sides.
    assert_eq!(run(46_400), (State::Clear, None, vec![30_000], true, false));
    assert_eq!(run(46_401), (State::NotChecked, Some(Why::TooLong), vec![], false, true));
    assert_eq!(run(i64::MAX), (State::NotChecked, Some(Why::TooLong), vec![], false, true));
}

#[test]
fn an_answer_that_is_read_after_the_end_is_no_vote() {
    // The answer came in time, but the machine slept until long after the six seconds: too late is too late.
    let run = |oversleeps: i64| {
        let bench = Bench::new().engine("mai-2.5", [(400, words(NINE))]).engine("gpt-transcribe", [(700, words(NINE))]);
        *bench.clock.oversleeps.lock().unwrap() = oversleeps;
        let (done, _) = bench.listen(&place("en", SEVEN, NINE));
        let listens: Vec<_> = done.counts.listens.iter().map(|listen| (listen.answer, listen.micro_usd > 0)).collect();
        (done.news.state, listens, bench.limit.loops())
    };
    assert_eq!(run(0).0, State::Clear);
    assert_eq!(run(LIMIT_MS - 400).0, State::Clear, "read in the last millisecond");
    let (state, listens, loops) = run(LIMIT_MS - 399);
    assert_eq!((state, loops), (State::Ask, 0));
    assert!(listens.iter().all(|listen| *listen == ("late", true)), "no vote, but on the bill: {listens:?}");
}

#[test]
fn when_the_sound_is_gone_nothing_leaves_and_the_question_is_there() {
    let mut bench = Bench::new().engine("mai-2.5", [(400, words(NINE))]).judge("gemini-3.8-flash", [(500, words("9,000"))]);
    bench.sound.gone = true;
    let done = bench.listen(&place("en", SEVEN, NINE)).0;
    assert_eq!(answers(&done), [("mai-2.5", "gone"), ("gemini-3.8-flash", "gone")]);
    assert_eq!((done.news.state, done.counts.micro_usd), (State::Ask, 0));
    assert!(bench.asked("mai-2.5").is_empty() && bench.asked("gemini-3.8-flash").is_empty());
}

// ---------------------------------------------------------------- how long it takes

/// ASSUMED, not measured: nobody has asked the vendors yet. Half of the answers are faster than this, half are slower.
/// Measured ones come in `MADAD_ANSWER_TIMES`: a JSON file `{"mai-2.5": 640, ...}`.
const ASSUMED_MS: &str = r#"{"mai-2.5": 600, "sada": 1000, "gpt-transcribe": 900, "gemini-3.8-flash": 1300}"#;

fn answer_times() -> (&'static str, HashMap<String, i64>) {
    let (name, text) = match std::env::var("MADAD_ANSWER_TIMES") {
        Ok(file) => ("measured", std::fs::read_to_string(file).unwrap()),
        Err(_) => ("ASSUMED", ASSUMED_MS.to_owned()),
    };
    (name, serde_json::from_str(&text).unwrap())
}

#[test]
fn half_of_the_places_are_decided_within_two_and_a_half_seconds() {
    let (name, usual) = answer_times();
    // Mostly near the usual time, now and then much slower.
    let time = |dice: &mut Dice, id: &str| {
        let spread = if dice.percent(90) { 80 } else { 400 };
        usual[id] * (60 + dice.below(spread) as i64) / 100
    };
    let mut dice = Dice(5);
    println!("{name} times in ms, half of the answers faster: {usual:?}");
    println!("{:<28}{:>8}{:>10}{:>10}{:>10}{:>10}", "", "places", "half at", "in 2.5 s", "clear", "question");
    let mut everything = Vec::new();
    for (lang, second) in [("ar", "sada"), ("ur", "gpt-transcribe"), ("en", "gpt-transcribe")] {
        for sounds_alike in [false, true] {
            let kind = KINDS.iter().find(|kind| kind.lang == lang).unwrap();
            let mut ms = Vec::new();
            let (mut clear, mut ask) = (0, 0);
            for _ in 0..150 {
                // ASSUMED: one of the two ears was right, an engine that hears it again is right 8 times in 10, the judge 9.
                let truth = dice.below(2);
                let mut hears = |right: usize| if dice.percent(right) { truth } else { 1 - truth };
                let (one, two, three) = (hears(80), hears(80), hears(90));
                let bench = Bench::new()
                    .engine("mai-2.5", [(time(&mut dice, "mai-2.5"), words(&kind.write(one)))])
                    .engine(second, [(time(&mut dice, second), words(&kind.write(two)))])
                    .judge("gemini-3.8-flash", [(time(&mut dice, "gemini-3.8-flash"), words(kind.readings[three]))]);
                let done = bench.listen(&Place { sounds_alike, ..place(lang, &kind.write(0), &kind.write(1)) }).0;
                ms.push(done.counts.ms);
                clear += usize::from(done.news.state == State::Clear);
                ask += usize::from(done.news.state == State::Ask);
            }
            let name = format!("{lang}, {}", if sounds_alike { "they sound alike" } else { "other readings" });
            table_row(&name, &mut ms, clear, ask);
            everything.extend(ms);
        }
    }
    let half = table_row("all", &mut everything, 0, 0);
    assert!(half <= 2_500, "half of the places took longer than {half} ms");
}

fn table_row(name: &str, ms: &mut [i64], clear: usize, ask: usize) -> i64 {
    ms.sort_unstable();
    let half = ms[ms.len() / 2];
    let quick = ms.iter().filter(|ms| **ms <= 2_500).count() * 100 / ms.len();
    println!("{name:<28}{:>8}{:>7} ms{:>8} %{clear:>10}{ask:>10}", ms.len(), half, quick);
    half
}

// ---------------------------------------------------------------- nothing that was said gets out

mod logs {
    //! Everything that `tracing` is given, as text.
    use std::fmt::{self, Write};
    use std::sync::{Arc, Mutex};

    use tracing::field::{Field, Visit};
    use tracing::span::{Attributes, Id, Record};
    use tracing::{Event, Metadata, Subscriber};

    #[derive(Clone, Default)]
    pub struct Logs(Arc<Mutex<String>>);

    impl Logs {
        pub fn text(&self) -> String {
            self.0.lock().unwrap().clone()
        }
    }

    struct Writer<'a>(&'a mut String);

    impl Visit for Writer<'_> {
        fn record_debug(&mut self, field: &Field, value: &dyn fmt::Debug) {
            write!(self.0, " {field}={value:?}").unwrap();
        }
    }

    impl Subscriber for Logs {
        fn enabled(&self, _: &Metadata<'_>) -> bool {
            true
        }
        fn new_span(&self, attributes: &Attributes<'_>) -> Id {
            attributes.record(&mut Writer(&mut self.0.lock().unwrap()));
            Id::from_u64(1)
        }
        fn record(&self, _: &Id, values: &Record<'_>) {
            values.record(&mut Writer(&mut self.0.lock().unwrap()));
        }
        fn record_follows_from(&self, _: &Id, _: &Id) {}
        fn event(&self, event: &Event<'_>) {
            event.record(&mut Writer(&mut self.0.lock().unwrap()));
        }
        fn enter(&self, _: &Id) {}
        fn exit(&self, _: &Id) {}
    }
}

#[test]
fn no_log_no_count_and_no_debug_text_holds_a_word() {
    let logs = logs::Logs::default();
    // With one listener only, `tracing` asks the thread that logs first, and that may be another test's: then it is
    // silent for all. A second listener keeps it from that.
    let _second = tracing::Dispatch::new(logs::Logs::default());
    // Two readings and a third one, as whole lines; what the judge hears; the name of a company.
    let lines = [
        ("en", SEVEN, NINE, "The price is 7,500 riyals for the whole order", ["9,000", "8,000"], "Falcon Trading"),
        ("ar", "السعر هو سبعة آلاف ريال لكل الطلب", "السعر هو تسعة آلاف ريال لكل الطلب", "السعر هو خمسة آلاف ريال لكل الطلب", ["تسعة", "ستة"], "شركة الصقر"),
        ("ur", "قیمت سات ہزار روپے ہے پورے آرڈر کی", "قیمت نو ہزار روپے ہے پورے آرڈر کی", "قیمت پانچ ہزار روپے ہے پورے آرڈر کی", ["نو", "چھ"], "فالکن ٹریڈنگ"),
    ];
    let mut seen = String::new();
    tracing::subscriber::with_default(logs.clone(), || {
        for (lang, seven, nine, third, [right, other], name) in lines {
            let mut ends = Vec::new();
            for (says, second, judge) in [(words(nine), nine, right), (words(third), third, other), (Says::Never, nine, "")] {
                let mut bench = Bench::new()
                    .engine("mai-2.5", [(400, says)])
                    .engine("gpt-transcribe", [(300, words(second))])
                    .judge("gemini-3.8-flash", [(500, words(judge))]);
                bench.names = vec![name.into()];
                let place = Place { sounds_alike: true, ..place(lang, seven, nine) };
                let (done, told) = bench.listen(&place);
                seen += &format!("{place:?} {:?} {done:?} {told:?} {:?}", bench.call(), bench.again());
                seen += &serde_json::to_string(&done.counts).unwrap();
                ends.push(done.news.state);
            }
            assert_eq!(ends, [State::Clear, State::Ask, State::Ask], "{lang}");
        }
    });
    let logs = logs.text();
    assert!(logs.contains("listened_again") && logs.contains("Clear") && logs.contains("Ask"), "{logs}");
    // No letter of Arabic or Urdu, written out or as its number.
    assert!(logs.is_ascii() && seen.is_ascii() && !logs.contains("\\u{") && !seen.contains("\\u{"), "{logs}\n{seen}");
    for word in ["7,000", "9,000", "8,000", "7,500", "7000", "9000", "8000", "7500", "5000", "riyal", "price", "whole", "order", "Falcon", "them-1"] {
        assert!(!logs.contains(word) && !seen.contains(word), "{word:?} in {logs}\n{seen}");
    }
}

// ---------------------------------------------------------------- the real drivers and HTTP

fn assembly(text: &str) -> Reply {
    Reply::json(&serde_json::json!({ "text": text, "words": [], "confidence": 0.9 }).to_string())
}

#[tokio::test]
async fn the_same_loop_with_a_real_driver_over_http() {
    const ROUTE: &str = "POST /v1/transcribe";
    let vendor = PretendVendor::start().await;
    let again = Again::new(vec![vendor.engine("assemblyai-sync")], Vec::new());
    let limit = Limit::new(PLENTY);
    let sound = Sound::default();
    let names = ["Falcon Trading".to_owned()];
    let call = InCall { clips: &sound, names: &names, limit: &limit };
    let mut place = place("en", SEVEN, NINE);
    place.ear2.as_mut().unwrap().family = "assemblyai".into();

    // Ear 2 heard wrong and corrects itself with more of the sound: two different engines say 7,000.
    vendor.on(ROUTE, assembly(SEVEN));
    let done = again.listen(&place, &call, &mut |_| {}).await;
    assert_eq!((done.news.state, number(&done), done.news.ears, done.news.words), (State::Clear, Some(7_000.0), 2, None));
    assert_eq!(done.counts.micro_usd, info("assemblyai-sync").price.sound_cost(5_600, 1));
    assert_eq!(vendor.requests().len(), 1);

    // An answer that is no JSON, and too many requests: both readings and the question. After that the engine is left alone.
    // What went out counts at its full price, and what never left costs nothing and is no try.
    let (broken, full) = (Reply::json("{\"text\": \"The"), info("assemblyai-sync").price.sound_cost(5_600, 1));
    let replies = [(broken, "bad_answer", 2, full), (Reply::status(429), "rate_limited", 3, full), (assembly(SEVEN), "rate_limited", 3, 0)];
    for (reply, why, requests, price) in replies {
        vendor.on(ROUTE, reply);
        let done = again.listen(&place, &call, &mut |_| {}).await;
        assert_eq!((done.news.state, answers(&done)[0].1, vendor.requests().len()), (State::Ask, why, requests));
        assert_eq!((done.counts.micro_usd, done.news.tries), (price, u32::from(price > 0)));
    }
}

/// The highest price of one question to this judge, as it is set aside before the clip leaves.
fn highest_price(judge: &str, clip_ms: u64, texts: [&str; 3]) -> u64 {
    let price = info(judge).price;
    let Rate::Tokens { sound_per_second, .. } = price.rate else { panic!("a judge has a price for tokens") };
    let input = (clip_ms * sound_per_second).div_ceil(1000) + 1_000 + texts.map(str::len).iter().sum::<usize>() as u64;
    2 * price.token_cost(input, MAX_OUTPUT_TOKENS.into())
}

#[tokio::test]
async fn a_judge_that_answers_one_question_and_refuses_the_other_counts_at_its_full_price() {
    const ROUTE: &str = "POST /v1beta/models/gemini-3.8-flash:generateContent";
    let text = r#"{"answer": "A", "words": "seven"}"#;
    let good = serde_json::json!({
        "candidates": [{ "content": { "parts": [{ "text": text }], "role": "model" }, "finishReason": "STOP" }],
        "usageMetadata": { "promptTokenCount": 230, "candidatesTokenCount": 18, "thoughtsTokenCount": 96 }
    });
    let good = || Reply::json(&good.to_string());
    let full = highest_price("gemini-3.8-flash", 5_600, ["The price is ___ for the whole order", "7,000 riyals", "9,000 riyals"]);
    let (sound, place) = (Sound::default(), place("en", SEVEN, NINE));
    for (status, why) in [(429, "rate_limited"), (401, "auth")] {
        for good_first in [true, false] {
            let vendor = PretendVendor::start().await;
            let late = Duration::from_millis(400);
            let replies = if good_first { [good(), Reply::status(status).after(late)] } else { [Reply::status(status), good().after(late)] };
            replies.into_iter().for_each(|reply| vendor.on(ROUTE, reply));
            let again = Again::new(Vec::new(), vec![vendor.judge("gemini-3.8-flash")]);
            let limit = Limit::new(PLENTY);
            let call = InCall { clips: &sound, names: &[], limit: &limit };
            let done = again.listen(&place, &call, &mut |_| {}).await;
            assert_eq!((done.news.state, answers(&done)), (State::Ask, vec![("gemini-3.8-flash", why)]));
            assert_eq!((done.counts.micro_usd, limit.micro_usd(), vendor.requests().len()), (full, full, 2), "{status}: something has left");
            // After a 429 the judge is left alone. The error is the same, but nothing was sent, so nothing is on the bill.
            if status == 429 {
                let done = again.listen(&place, &call, &mut |_| {}).await;
                assert_eq!((answers(&done)[0].1, done.counts.micro_usd, done.news.tries), (why, 0, 0));
                assert_eq!((limit.micro_usd(), vendor.requests().len()), (full, 2));
            }
        }
    }
}

#[test]
fn the_careful_answer_about_sounding_alike_is_yes_when_one_reading_sounds_like_anything() {
    let fact = |line: &str| place("en", line, line).ear1.fact.unwrap();
    assert!(sound_alike(None, Some(&fact("It is fifteen percent")), "en"));
    assert!(!sound_alike(None, None, "en"));
    // Every engine loses these, or takes one for the other.
    for kind in ["name", "not", "yesno"] {
        let reading = Fact::new(kind, "x", None);
        assert!(sound_alike(Some(&reading), None, "en") && sound_alike(None, Some(&reading), "ar"), "{kind}");
    }
    assert!(!sound_alike(Some(&Fact::new("word", "design", None)), Some(&Fact::new("word", "desire", None)), "en"));
}

#[test]
fn a_quiet_check_asks_another_family_when_the_third_engine_is_down() {
    let quiet = Place { quiet: true, ..place("en", NINE, NINE) };
    let down = || [(300, Says::Fails(EngineError::Timeout))];
    let judge = |bench: Bench| bench.judge("gemini-3.8-flash", [(500, words("9,000"))]);
    let run = |third: &str| {
        let bench = judge(Bench::new().engine("gpt-transcribe", down()).engine("scribe-v3", [(400, words(third))]));
        let (done, told) = bench.listen(&quiet);
        (done.news.state, answers(&done), told.len(), done.news.why)
    };
    assert_eq!(run(NINE), (State::Clear, vec![("gpt-transcribe", "timeout"), ("scribe-v3", "vote")], 0, None));
    // It hears something else: now there are two readings, and the judge is the last one.
    let all_three = vec![("gpt-transcribe", "timeout"), ("scribe-v3", "vote"), ("gemini-3.8-flash", "vote")];
    assert_eq!(run(SEVEN), (State::Clear, all_three, 1, None));
    // No other family is left. The judge gets no question with one reading, and nothing is clear.
    let bench = judge(Bench::new().engine("gpt-transcribe", down()));
    let (done, told) = bench.listen(&quiet);
    assert_eq!((done.news.state, done.news.why, done.news.tries, told.len()), (State::NotChecked, Some(Why::NoOtherEar), 1, 0));
    assert!(bench.asked("gemini-3.8-flash").is_empty());
    assert_eq!(done.news.readings[0].ears, 2, "what both ears heard is still told");
}

// ---------------------------------------------------------------- the times of the words

/// A line that both ears wrote like this, with a check that nobody sees. The number was said at these milliseconds of the call; a normal clip of
/// the line begins at 19,700.
fn said_at(lang: &str, line: &str, said_ms: Option<(i64, i64)>) -> Place {
    Place { quiet: true, said_ms, end_ms: 24_000, ..place(lang, line, line) }
}

/// How it ends when one engine writes this, and the readings of the question. `oldest_ms`: the call has no older sound.
fn ends(place: &Place, third: &str, oldest_ms: i64) -> (State, Vec<String>) {
    let mut bench = Bench::new().engine("groq-whisper", [(300, words(third))]);
    bench.sound.oldest_ms = oldest_ms;
    let done = bench.listen(place).0;
    let texts = done.news.readings.iter().filter_map(|reading| Some(reading.fact.as_ref()?.text.trim_end_matches(['.', '۔']).to_owned())).collect();
    (done.news.state, texts)
}

/// The same when ear 1 has the next line of this person already.
fn ends_before(place: &Place, third: &str, next: &str) -> (State, Vec<String>) {
    let mut bench = Bench::new().engine("groq-whisper", [(300, words(third))]);
    bench.sound.next = Some((0, next.to_owned()));
    let done = bench.listen(place).0;
    (done.news.state, done.news.readings.iter().filter_map(|reading| Some(reading.fact.as_ref()?.text.clone())).collect())
}

/// Whether the number of these words is a price with its coin. A percent, years, an hour and a day have none.
fn has_its_coin(text: &str, lang: &str) -> bool {
    read(text, Some(lang)).iter().any(|fact| fact.kind == "amount")
}

fn without_times(marked: &str) -> String {
    marked.split_whitespace().filter(|word| !word.starts_with('|')).collect::<Vec<_>>().join(" ")
}

/// A second later or right behind it, with a pause or without one: "and for the rest 900" is no yes for the price before it as long as only the
/// third engine has written it. When it stands in the next line of ear 1 too, with its coin, the person sees both, and the yes stays.
#[test]
fn a_number_a_second_later_needs_ear_1_too() {
    let mut wrong = Vec::new();
    for (lang, line, third, next) in [
        ("en", "The price is 5000 riyals.", "|300 The price is |900 5000 riyals |2600 and for the rest |3400 900 riyals.", "And for the rest 900 riyals."),
        ("ar", "السعر 5000 ريال.", "|300 السعر |900 5000 ريال |2600 والباقي |3400 900 ريال.", "والباقي 900 ريال."),
        ("ur", "قیمت 5000 روپے ہے۔", "|300 قیمت |900 5000 روپے ہے |2600 اور باقی |3400 900 روپے۔", "اور باقی 900 روپے۔"),
        ("en", "The price is 5000 riyals.", "|300 The price is |900 5000 riyals |2600 and for the rest |3400 900.", "And for the rest 900."),
        ("en", "The price is 5000 riyals.", "|300 The price is |900 5000 riyals and for the rest 900.", "And for the rest 900."),
        ("en", "The price is 5000 riyals.", "|300 The price is |900 5000 riyals, |2600 let me check, |3400 7000 riyals.", "Let me check, 7000 riyals."),
        ("en", "The price is 5000 riyals.", "|300 The price is |900 5000 riyals, |2600 no, sorry, |3400 7000.", "No, sorry, 7000."),
        ("en", "The price is 5000 riyals.", "|300 The price is |900 5000 riyals |2600 or let us say |3400 4500.", "Or let us say 4500."),
        ("en", "The price is 5000 riyals.", "|300 The price is |900 5000 riyals |2600 and hold on |3400 7000.", "Hold on, 7000."),
        ("en", "The price is 5000 riyals.", "|300 The price is |900 5000 riyals |2600 and I meant |3400 7000.", "And I meant 7000."),
        ("en", "The price is 5000 riyals.", "|300 The price is |900 5000 riyals |2600 and let me see |3600 900 riyals.", "And let me see, 900 riyals."),
        ("en", "It takes 1 year.", "|300 It takes |900 1 year. |2600 Let's say and |3400 6 months.", "Let's say and 6 months."),
        ("ar", "السعر 5000 ريال.", "|300 السعر |900 5000 ريال |2600 وخلني أشوف |3400 900 ريال.", "وخلني أشوف 900 ريال."),
        ("ur", "قیمت 5000 روپے ہے۔", "|300 قیمت |900 5000 روپے ہے |2600 اور میرا مطلب |3400 7000۔", "اور میرا مطلب 7000۔"),
        ("ar", "السعر 5000 ريال.", "|300 السعر |900 5000 ريال |2600 والباقي |3400 900.", "والباقي 900."),
        ("ur", "قیمت 5000 روپے ہے۔", "|300 قیمت |900 5000 روپے ہے |2600 اور باقی |3400 900۔", "اور باقی 900۔"),
    ] {
        let place = said_at(lang, line, Some((20_600, 21_000)));
        for text in [third.to_owned(), without_times(third)] {
            for (next, want) in [("", false), ("We start on Monday.", false), (next, true)] {
                // Without a coin the digits may be those of something else.
                let want = want && has_its_coin(next, lang);
                let (state, texts) = ends_before(&place, &text, next);
                if (state == State::Clear) != want {
                    wrong.push(format!("{text} / {next:?}: {state:?} {texts:?}"));
                }
            }
            // In ear 1's own line it needs no coin.
            let (state, texts) = ends_before(&said_at(lang, &without_times(third), Some((20_600, 21_000))), &text, "");
            if state != State::Clear {
                wrong.push(format!("{text} / in its own line: {state:?} {texts:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// The ears' number is in the answer, but it was said a second or more before the place. What stands at the place counts: another number is
/// asked, and other words are no yes.
#[test]
fn a_number_at_another_moment_is_no_yes() {
    let mut wrong = Vec::new();
    // The place is at 1,900 to 2,300 of the clip.
    let said = Some((21_600, 22_000));
    for (lang, line, third, want) in [
        ("en", "Now the price is 5000 riyals.", "|0 Price 5000 riyals |1900 6000 riyals.", State::Ask),
        ("en", "Now the new price is 5000 riyals.", "|0 5000 riyals was the old |1500 and now |1900 6000 riyals.", State::Ask),
        ("ar", "الآن السعر 5000 ريال.", "|0 5000 ريال كان القديم |1500 والآن |1900 6000 ريال.", State::Ask),
        ("ur", "اب قیمت 5000 روپے ہے۔", "|0 5000 روپے پہلے تھی |1500 اور اب |1900 6000 روپے ہے۔", State::Ask),
        ("en", "Now the price is 5000 riyals.", "|0 The price 5000 riyals |1900 for all of it.", State::NotChecked),
    ] {
        let (state, texts) = ends(&said_at(lang, line, said), third, 0);
        let is_right = state == want && (want != State::Ask || texts.len() == 2 && texts[1].contains("6000"));
        if !is_right {
            wrong.push(format!("{third}: {state:?} {texts:?}"));
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A time never takes a "no" away: another number is asked wherever the engine says that it stood.
#[test]
fn another_number_is_asked_whatever_its_time_is() {
    for third in ["|0 The price is |3000 6000 riyals.", "|0 It costs |3000 6000.", "|2000 6000 riyals."] {
        let (state, texts) = ends(&said_at("en", "The price is 5000 riyals.", Some((20_300, 20_700))), third, 0);
        assert_eq!((state, texts.len()), (State::Ask, 2), "{third}");
    }
}

/// Where the call has no older sound the clip begins later than it was asked for, and so do the times of its words.
#[test]
fn the_times_count_from_where_the_clip_really_begins() {
    let place = said_at("en", "The price is 5000 riyals.", Some((21_600, 22_000)));
    let third = "|0 price |300 5000 riyals |1900 for all of it.";
    assert_eq!(ends(&place, third, 21_300).0, State::Clear, "300 of a clip that begins at 21,300 is the place");
    assert_ne!(ends(&place, third, 0).0, State::Clear, "300 of a clip that begins at 19,700 is more than a second before it");
}

/// Times that go back, and a place whose moment nobody knows: the words alone decide, as for an engine without times.
#[test]
fn without_times_to_trust_the_words_decide() {
    let line = "The price is 5000 riyals.";
    for third in [
        "|300 The price is |3000 5000 riyals |900 and for the rest |2000 900.",
        "|300 The price is |3000 5000 riyals |900 for all of it.",
        "|300 The price is |3000 5000 riyals |900 in January.",
        // Behind the end of the clip.
        "|300 The price is |900 5000 riyals |4000 and for the rest |5000 900.",
    ] {
        let place = said_at("en", line, Some((20_600, 21_000)));
        assert_eq!(ends(&place, third, 0), ends(&place, &without_times(third), 0), "{third}");
    }
    let third = "|0 The price is 5000 riyals |2300 for all of it.";
    assert_eq!(ends(&said_at("en", line, None), third, 0).0, State::Clear, "nobody knows when it was said");
}

/// Nobody can list what people say when they correct a number. So the words here mean nothing at all: up to three of them, with an "and" or without
/// one, with times or without, and the first number is never clear when another one of its sort and size stands behind them.
#[test]
fn whatever_words_stand_between_a_second_number_takes_the_yes_away() {
    /// What stands before the number, the number, and the second one.
    type Rows = &'static [(&'static str, &'static str, &'static str)];
    let mut wrong = Vec::new();
    let mut tried = 0;
    let of_all: [(&str, &str, [&str; 3], Rows); 3] = [
        ("en", "and", ["blorp", "zint", "wemmy"], &[
            ("The price is", "5000 riyals", "7000 riyals"),
            ("The price is", "5000 riyals", "7000"),
            ("The price is", "5000", "7000"),
            ("The price is", "5000 riyals", "900 riyals"),
            ("I can pay", "15 percent", "50 percent"),
            ("It takes", "2 years", "3 years"),
            ("We meet at", "5 pm", "6 pm"),
            ("We meet on", "Monday", "Tuesday"),
            ("We come on", "March 15", "March 16"),
        ]),
        ("ar", "و", ["زلمبو", "الطرخوش", "كنبوط"], &[
            ("السعر", "5000 ريال", "7000 ريال"),
            ("السعر", "5000 ريال", "7000"),
            ("السعر", "5000 ريال", "900 ريال"),
            ("أدفع", "15 بالمئة", "50 بالمئة"),
            ("المدة", "2 سنة", "3 سنوات"),
            ("نلتقي يوم", "الاثنين", "الثلاثاء"),
        ]),
        ("ur", "اور", ["زلمبو", "ٹرخوش", "کنبوط"], &[
            ("قیمت ہے", "5000 روپے", "7000 روپے"),
            ("قیمت ہے", "5000 روپے", "7000"),
            ("قیمت ہے", "5000 روپے", "900 روپے"),
            ("میں دوں گا", "15 فیصد", "50 فیصد"),
            ("مدت ہے", "2 سال", "3 سال"),
            ("ہم ملیں گے", "پیر", "منگل"),
        ]),
    ];
    for (lang, and, nonsense, rows) in of_all {
        for (before, first, second) in rows {
            let place = said_at(lang, &format!("{before} {first}."), Some((20_600, 21_000)));
            for many in 0..=3 {
                for with_and in [false, true] {
                    let mut between = nonsense[..many].join(" ");
                    if with_and {
                        // In Arabic the "and" stands on the next word.
                        between = if lang == "ar" { format!("و{between}") } else { format!("{and} {between}") };
                    }
                    let glue = if lang == "ar" && with_and && many == 0 { "" } else { " " };
                    for third in [
                        format!("{before} {first} {between}{glue}{second}."),
                        format!("{before} {first}, {between}{glue}{second}."),
                        format!("{before} {first}. {between}{glue}{second}."),
                        format!("{before} {first}. {between}. {second}."),
                        format!("|100 {before} |900 {first} |2500 {between}{glue}{second}."),
                    ] {
                        tried += 1;
                        let (state, texts) = ends(&place, &third, 0);
                        if state == State::Clear {
                            wrong.push(format!("{lang} {third}: {texts:?}"));
                        }
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} of {tried}:\n{}", wrong.len(), wrong.join("\n"));
}

// ---------------------------------------------------------------- a second number, and who wrote it

/// A line, and what the third engine heard behind its number. Every number there is one of the same sort, and only ear 1 can say that nothing is
/// hidden: in its own line, or in the next one. The words between do not count, and neither does how far or how big the number is.
const SECOND_NUMBERS: &[(&str, &str, &str)] = &[
    // The thing belongs to the first number.
    ("en", "I can pay 5000 riyals deposit", ", I mean 7000 riyals"),
    ("en", "I can pay 5000 riyals deposit", ", 7000 riyals"),
    ("en", "I can pay 5000 riyals deposit", ", let me check, 7000 riyals"),
    ("en", "I can pay 5000 riyals rent", ", maybe 7000 riyals"),
    ("en", "I can give 15 percent discount", ", I mean 50 percent"),
    ("ar", "أدفع 5000 ريال عربون", "، يعني 7000 ريال"),
    ("ar", "أدفع 5000 ريال عربون", "، والله 7000 ريال"),
    ("ar", "أعطيك 15 بالمئة خصم", "، يعني 50 بالمئة"),
    ("ur", "15 فیصد ڈسکاؤنٹ ہے", "، میرا مطلب 50 فیصد"),
    ("ur", "5000 روپے کرایہ ہے", "، یعنی 7000 روپے"),
    // Something new with a price of its own: only the third engine has it.
    ("en", "The price is 5000 riyals", " and the deposit is 900 riyals"),
    ("en", "The price is 5000 riyals", ". The salary is 2000 riyals"),
    ("ar", "السعر 5000 ريال", " والعربون 900 ريال"),
    ("ur", "قیمت 5000 روپے ہے", " اور ایڈوانس 900 روپے"),
    // A count of something else.
    ("en", "I need 15 workers", ", I mean 50 people"),
    ("en", "I need 15 boxes", ", I mean 50 pieces"),
    ("en", "I need 15 boxes", ", let me check, 50"),
    ("en", "I need 15", ", let me check, 50 people"),
    ("ar", "أحتاج 15 عامل", "، يعني 50 قطعة"),
    ("ur", "مجھے 15 مزدور چاہیے", "، یعنی 50 لوگ"),
    // A day in another form.
    ("en", "We meet tomorrow", ", I mean Tuesday"),
    ("en", "We meet on Monday", ", I mean March 16"),
    ("en", "We come on March 15", ", or rather on Friday"),
    ("ar", "نلتقي بكرة", "، يعني الثلاثاء"),
    ("ur", "ہم پیر کو ملیں گے", "، میرا مطلب منگل کو"),
    // Much more, or much less.
    ("en", "It costs 5 dirhams", ", let me check, 5000 dirhams"),
    ("en", "The price is 5000 riyals", ", no way, 20 riyals"),
    ("ar", "السعر 5 دراهم", "، خلني أشوف، 5000 درهم"),
    // Many words between.
    ("en", "The price is 5000 dirhams", ", in fact it is now 7000 dirhams"),
    ("en", "The price is 5000 dirhams", " but as I have told your brother last week on the phone it is 7000 dirhams"),
    ("en", "I can pay 15 percent", " and when I think about it once more I can also pay 50 percent"),
    ("ar", "السعر 5000 درهم", " بس مثل ما قلت لأخوك الأسبوع الماضي بالتلفون صار 7000 درهم"),
    ("ur", "قیمت 5000 روپے ہے", " لیکن جیسا میں نے آپ کے بھائی کو بتایا تھا اب 7000 روپے ہے"),
    // Without its unit.
    ("en", "The price is 5000 dirhams", ", let me look at my papers once more, 7000"),
    ("en", "I can pay 15 percent", ", let me see, 50"),
    ("en", "It takes 2 years", ", let me look, 3"),
    ("en", "The price is 5000", ", let me look at my papers, 7000 dirhams"),
    // Hours and years.
    ("en", "We meet at 5 pm", ", no no, better let us say at 6 pm"),
    ("en", "It takes 2 years", ", if I am honest with you 3 years"),
    ("ar", "المدة 2 سنة", "، إذا بغيت الصدق 3 سنوات"),
];

/// The check that nobody sees, on a line that both ears wrote like this.
fn quiet(lang: &str, line: &str) -> Place {
    Place { quiet: true, ..place(lang, line, line) }
}

#[test]
fn a_second_number_is_no_yes_unless_ear_1_wrote_it_too() {
    let mut wrong = Vec::new();
    for (lang, line, more) in SECOND_NUMBERS {
        let third = format!("{line}{more}.");
        let place = quiet(lang, &format!("{line}."));
        let own = more.trim_start_matches([',', '.', '،', ' ']);
        for (next, want) in [("", false), ("Okay, so what do you think?", false), (own, has_its_coin(own, lang))] {
            let (state, texts) = ends_before(&place, &third, next);
            if (state == State::Clear) != want {
                wrong.push(format!("{lang} {third} / next {next:?}: {state:?} {texts:?}"));
            }
        }
        // In ear 1's own line, and in that of ear 2 alone: our user does not see what only ear 2 has.
        let both = Place { quiet: true, ..self::place(lang, &third, &third) };
        let (state, texts) = ends_before(&both, &third, "");
        if state != State::Clear {
            wrong.push(format!("{lang} {third} / in its own line: {state:?} {texts:?}"));
        }
        let mut second = place.clone();
        second.ear2.as_mut().unwrap().text = third.clone();
        let (state, texts) = ends_before(&second, &third, "");
        if state == State::Clear {
            wrong.push(format!("{lang} {third} / only in ear 2: {texts:?}"));
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A number that counts something else takes no yes away, also when only the third engine has it.
#[test]
fn a_number_of_another_sort_takes_no_yes_away() {
    let mut wrong = Vec::new();
    for (lang, line, more) in [
        ("en", "The price is 5000 riyals", " for 12 months"),
        ("en", "The price is 5000 riyals", " and we meet on Monday at 5 pm"),
        ("en", "The price is 5000 riyals", " with 15 percent tax"),
        ("en", "We meet on Monday", " at 5 pm"),
        ("en", "It takes 2 years", " and it costs 5000 riyals"),
        ("ar", "السعر 5000 ريال", " لمدة 12 شهر"),
        ("ur", "قیمت 5000 روپے ہے", " 12 مہینے کے لیے"),
    ] {
        let (state, texts) = ends_before(&quiet(lang, &format!("{line}.")), &format!("{line}{more}."), "");
        if state != State::Clear {
            wrong.push(format!("{lang} {line}{more}: {state:?} {texts:?}"));
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A thing behind the second number excuses nothing: "7000 shop rent" is a price. Ear 1 must have written it, like every other number, and in its
/// next line with a coin.
#[test]
fn a_counted_thing_needs_ear_1_too() {
    for (line, more) in [
        ("The price is 5000 riyals", "and as I told you on the phone we need 12 workers"),
        ("I need 15 workers", "for 5000 riyals"),
        ("The rent is 5000 riyals", "no, 7000 shop rent"),
        ("The price is 5000 riyals", "and 3 shops"),
    ] {
        let (alone, third) = (format!("{line}."), format!("{line}, {more}."));
        for (ear1, next, want) in [(&alone, "", false), (&alone, more, has_its_coin(more, "en")), (&third, "", true)] {
            let (state, texts) = ends_before(&quiet("en", ear1), &third, next);
            assert_eq!(state == State::Clear, want, "{ear1} / {third} / {next}: {texts:?}");
        }
    }
}

/// The number stands inside of the line, where ear 1 did not hear it. The next line is another place, so it says nothing about that.
#[test]
fn the_next_line_excuses_no_number_inside_of_this_one() {
    for (line, third) in [
        ("The price is 5000 dirhams for all of it.", "The price is 5000 dirhams, I mean 7000 dirhams for all of it."),
        ("Now the price is 5000 dirhams.", "Now 7000 dirhams, no, the price is 5000 dirhams."),
    ] {
        let (state, texts) = ends_before(&quiet("en", line), third, "And 7000 dirhams for the other one.");
        assert_ne!(state, State::Clear, "{third}: {texts:?}");
    }
}

/// One number that ear 1 wrote in two lines: "5000 and" and then "900 dirhams". Both stand there, and still nobody has said 5,000.
#[test]
fn a_number_that_goes_on_in_the_next_line_is_not_clear() {
    for (lang, line, third, next) in [
        ("en", "The price is 5000.", "The price is 5000 and 900 dirhams.", "And 900 dirhams."),
        ("en", "The price is 200.", "The price is 200 and 50 thousand riyals.", "And 50 thousand riyals."),
        ("ar", "السعر 5000.", "السعر 5000 و900 درهم.", "و900 درهم."),
        ("ur", "قیمت 5000", "قیمت 5000 اور 900 درہم ہے۔", "اور 900 درہم ہے۔"),
    ] {
        let (state, texts) = ends_before(&quiet(lang, line), third, next);
        assert_ne!(state, State::Clear, "{third}: {texts:?}");
    }
}

const TWO_PRICES: &str = "The price is 5000 riyals and the deposit is 900 riyals.";

/// How it ends when the next line comes at `next_at`, and when the user saw the red line. Two engines, and each writes what `thirds` says.
fn with_next(thirds: [&str; 2], next_at: i64, next: &str) -> (Done, Vec<i64>) {
    let [one, two] = thirds.map(words);
    let mut bench = Bench::new().engine("groq-whisper", [(700, one)]).engine("gpt-transcribe", [(700, two)]);
    bench.sound.next = Some((next_at, next.to_owned()));
    let (done, told) = bench.listen(&quiet("en", "The price is 5000 riyals."));
    let asked = bench.engines.iter().map(|engine| engine.asked().len()).sum::<usize>();
    assert_eq!(done.counts.listens.len(), asked, "nobody is asked twice while the line is awaited");
    (done, told.into_iter().map(|(at, _)| at).collect())
}

#[test]
fn the_next_line_is_awaited_within_the_six_seconds_and_never_longer() {
    let next = "And the deposit is 900 riyals.";
    // Before the first answer: nobody sees anything, and no second engine is asked.
    for at in [0, 500, 700] {
        let (done, told) = with_next([TWO_PRICES; 2], at, next);
        assert_eq!((done.news.state, done.counts.ms, done.counts.listens.len(), told.len()), (State::Clear, 700, 1, 0), "{at}");
    }
    // While the second engine listens.
    let (done, told) = with_next([TWO_PRICES; 2], 1_000, next);
    assert_eq!((done.news.state, done.counts.ms, told.len()), (State::Clear, 1_000, 0));
    // Nobody is left to ask: the red line stands until the next line is there.
    for at in [1_401, 3_000, 5_999] {
        let (done, told) = with_next([TWO_PRICES; 2], at, next);
        assert_eq!((done.news.state, done.counts.ms, &told[..]), (State::Clear, at, &[1_400][..]), "{at}");
        assert_eq!(done.news.fact.as_ref().and_then(|fact| fact.value.num()), Some(5000.0));
        assert!(done.news.words.is_none(), "the words stay");
    }
    // Too late, or never.
    for at in [6_001, 60_000, i64::MAX] {
        let (done, told) = with_next([TWO_PRICES; 2], at, next);
        assert_eq!((done.news.state, done.counts.ms, &told[..]), (State::NotChecked, 6_000, &[1_400][..]), "{at}");
        assert!(done.counts.listens.iter().all(|listen| listen.answer == "elsewhere"), "{:?}", done.counts.listens);
    }
    // It has no number, or another one.
    for next in ["We start on Monday.", "And the deposit is 700 riyals.", ""] {
        let (done, told) = with_next([TWO_PRICES; 2], 3_000, next);
        assert_eq!((done.news.state, done.counts.ms, &told[..]), (State::NotChecked, 3_000, &[1_400][..]), "{next}");
    }
}

/// An engine that heard no second number says yes by itself, as before: nobody waits for a line then.
#[test]
fn a_plain_yes_of_the_next_engine_needs_no_next_line() {
    let (done, told) = with_next([TWO_PRICES, "The price is 5000 riyals."], i64::MAX, "");
    assert_eq!((done.news.state, done.counts.ms, told.len()), (State::Clear, 1_400, 0));
}

/// The same digits in ear 1's next line are the other number only when the same coin stands behind both. A same word is not enough ("is", "in"),
/// and neither is nothing at all: "Extension 7000." is no price. A number in two pieces is one number here.
#[test]
fn the_same_digits_of_something_else_in_the_next_line_do_not_count() {
    let mut wrong = Vec::new();
    let [price, price_ar, price_ur] = [("en", "The price is 5000 riyals"), ("ar", "السعر 5000 ريال"), ("ur", "قیمت 5000 روپے ہے")];
    let workers = ("en", "We need 15 workers");
    for ((lang, line), more, next, is_clear) in [
        (price, "I mean 7000 riyals", "I mean 7000 riyals.", true),
        (price, "I mean 7000 riyals", "The other one is 7000 riyals.", true),
        (price_ar, "لا، 7000 ريال", "الثاني 7000 ريال.", true),
        (price_ur, "نہیں، 7000 روپے", "دوسرا 7000 روپے ہے۔", true),
        (price, "I mean 7000 riyals", "I mean 7000.", false),
        (price, "I mean 7000 riyals", "7000.", false),
        (price, "I mean 7000", "I mean 7000 riyals.", false),
        (price, "I mean 7000", "I mean 7000.", false),
        (price, "no, 7000 works", "No, 7000 works.", false),
        (price, "I mean 7000 works", "I mean 7000.", false),
        (price, "I mean 7000 riyals", "I mean 7000 dirhams.", false),
        (price, "I mean 7000 riyals", "We have 7000 people here.", false),
        (price, "I mean 7000 riyals", "We have 7000 laptops here.", false),
        (price, "I mean 7000 riyals", "It takes 7000 days.", false),
        (price, "no, 7000 riyals", "Extension 7000.", false),
        (price, "no, it is 7000 riyals", "My extension is 7000.", false),
        (price, "no, 7000 works", "We have 7000 people here.", false),
        (price, "no, 7000 works", "We sold 7000 laptops.", false),
        (price, "I mean 7000", "I mean 7000 people.", false),
        (price, "I mean 7000 riyals for you", "I mean 7000 for you.", false),
        // The same word behind both.
        (price, "no, 7000 is better", "7000 is my extension.", false),
        (price_ar, "لا، 7000 في السنة", "عندنا 7000 في المخزن.", false),
        (price_ur, "نہیں، 7000 ہے", "میرا ایکسٹینشن 7000 ہے۔", false),
        // In two pieces, by the engine, by ear 1 or by both.
        (price, "no, 7000 and 500 works", "We have 7500 people here.", false),
        (price, "no, 7000 and 500 works", "We have 7000 and 500 people here.", false),
        (price, "no, 7000 and 500 works", "No, 7000 and 500 works.", false),
        (price, "no, 7000 and 500", "Extension 7500.", false),
        (price, "no, 7000 and 500 riyals", "Extension 7500.", false),
        (price, "no, 7000 and 500 riyals", "We have 7500 people here.", false),
        (price, "I mean 7000 and 500 riyals", "I mean 7500 people.", false),
        (price, "no, 7000 and 500 riyals", "So 7500 dirhams.", false),
        (price, "no, 500 riyals", "The other one is 7000 and 500 riyals.", false),
        (price_ar, "لا، 7000 و500 بالذات", "عندنا 7500 شخص هنا.", false),
        (price_ar, "لا، 7000 و500 ريال", "التحويلة 7500.", false),
        (price_ur, "نہیں، 7000 اور 500 رکھیں", "7500 لوگ آئیں گے۔", false),
        (price_ur, "نہیں، 7000 اور 500 روپے", "ایکسٹینشن 7500۔", false),
        (price, "no, 7000 and 500 riyals", "So 7500 riyals then.", true),
        (price, "no, 7000 and 500 riyals", "No, 7000 and 500 riyals.", true),
        (price_ar, "لا، 7000 و500 ريال", "يعني 7500 ريال.", true),
        (price_ur, "نہیں، 7000 اور 500 روپے", "یعنی 7500 روپے۔", true),
        // A percent, years, an hour and a day have no coin, so nobody knows what they are there: "کل" is tomorrow, yesterday and "in total".
        (("ur", "ہم پیر کو ملیں گے"), "نہیں، کل ملیں گے", "کل میں بیمار تھا۔", false),
        (("ur", "ہم پیر کو ملیں گے"), "نہیں، کل ملیں گے", "کل 3 لوگ ہیں۔", false),
        (("en", "We meet on Monday"), "no, Tuesday", "Tuesday I was ill.", false),
        (("en", "It takes 2 years"), "no, 3 years", "I have lived here 3 years.", false),
        (("ar", "نلتقي الساعة 5"), "لا، الساعة 6", "الساعة 6 عندي طبيب.", false),
        (("ar", "نلتقي يوم 15"), "لا، يوم 20", "يوم 20 عندي سفر.", false),
        (("en", "We come on March 15"), "no, the 20th", "The 20th is better.", false),
        (("ur", "ہم 15 تاریخ کو ملیں گے"), "نہیں، 20 تاریخ کو", "20 تاریخ کو چھٹی ہے۔", false),
        (("en", "We come on March 15"), "no, on March 20", "So on March 20.", false),
        (("en", "We meet at 5 pm"), "no, at 6 pm", "So at 6 pm.", false),
        (("en", "I can pay 15 percent"), "no, 50 percent", "So 50 percent.", false),
        (workers, "I mean 50 people", "I mean 50 people.", false),
        (workers, "I mean 50 people", "I mean 50.", false),
        (workers, "I mean 50 people", "I mean 50 boxes.", false),
        (workers, "I mean 50 people", "It costs 50 percent more.", false),
        (workers, "I mean 50 people", "It costs 50 riyals.", false),
    ] {
        let third: &'static str = String::leak(format!("{line}, {more}."));
        let mut bench = Bench::new().engine("groq-whisper", [(700, words(third))]).engine("gpt-transcribe", [(700, words(third))]);
        bench.sound.next = Some((0, next.to_owned()));
        let (done, _) = bench.listen(&quiet(lang, &format!("{line}.")));
        if (done.news.state == State::Clear) != is_clear {
            wrong.push(format!("{third} / {next}: {:?}", done.news.state));
        }
        // Whatever it is: when ear 1 has it in its own line, our user sees it. (A number in two pieces has a question of its own there.)
        let (state, texts) = ends_before(&quiet(lang, third), third, "");
        if state != State::Clear && read(third, Some(lang)).iter().all(|fact| fact.pieces.is_none()) {
            wrong.push(format!("{third} / in its own line: {state:?} {texts:?}"));
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A second number in two pieces is one number, whatever ear 1 has. A piece of it that is a price or may be one is not let go because the other
/// one counts days, and it is no second yes for the first number.
#[test]
fn a_second_number_in_two_pieces_is_put_together_first() {
    let mut wrong = Vec::new();
    for (lang, ear1, third, is_clear) in [
        ("en", "The price is 5000 riyals and 7500 people came.", "The price is 5000 riyals, no, 7000 and 500 works.", false),
        ("en", "The price is 5000 riyals and 7000 and 500 people came.", "The price is 5000 riyals, no, 7000 and 500 works.", false),
        ("en", "The price is 5000 riyals and 7000 and 500 people came.", "The price is 5000 riyals, no, 7000 and we start.", false),
        ("en", "The price is 5000 riyals and 7500 people came.", "The price is 5000 riyals, no, 7000 and 500 riyals.", false),
        ("en", "The price is 5000 riyals and 7000 and 3 people came.", "The price is 5000 riyals, no, 7000 and 3 shops.", false),
        ("en", "The price is 5000 riyals and 7000 and 3 shops are ready.", "The price is 5000 riyals and 7000 and 3 shops are ready.", true),
        ("ar", "السعر 5000 ريال وعندنا 7500 شخص.", "السعر 5000 ريال، لا، 7000 و500 بالذات.", false),
        ("ur", "قیمت 5000 روپے ہے اور 7500 لوگ آئے۔", "قیمت 5000 روپے ہے، نہیں، 7000 اور 500 رکھیں۔", false),
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 and 30 days to pay.", false),
        ("en", "The price is 7500 riyals.", "The price is 7500 riyals, no, 7000 and 500 deposit.", false),
        ("en", "The price is 5000 riyals and the rent is 7500 riyals.", "The price is 5000 riyals and the rent is 7000 and 500 riyals.", true),
        ("en", "The price is 5000 riyals and the rent is 7000 and 500 riyals.", "The price is 5000 riyals and the rent is 7000 and 500 riyals.", true),
        ("en", "The price is 5000 riyals and we have 7500 people.", "The price is 5000 riyals and we have 7000 and 500 people.", true),
        ("ar", "السعر 5000 ريال والإيجار 7500 ريال.", "السعر 5000 ريال والإيجار 7000 و500 ريال.", true),
        ("ur", "قیمت 5000 روپے ہے اور کرایہ 7500 روپے ہے۔", "قیمت 5000 روپے ہے اور کرایہ 7000 اور 500 روپے ہے۔", true),
    ] {
        let (state, texts) = ends_before(&quiet(lang, ear1), third, "");
        if (state == State::Clear) != is_clear {
            wrong.push(format!("{ear1} / {third}: {state:?} {texts:?}"));
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// In its own line ear 1 and the engine wrote the same sound, so each may have its own word for the thing. It is the same one when it is written
/// nearly alike, or when a word beside it is the same.
#[test]
fn another_word_for_the_thing_in_the_same_line_is_no_other_number() {
    let mut wrong = Vec::new();
    for (lang, ear1, third, is_clear) in [
        ("en", "The price is 5000 riyals and we need 79 boxes today.", "The price is 5000 riyals and we need 79 crates today.", true),
        ("en", "The price is 5000 riyals and we need 79 boxes today.", "The price is 5000 riyals and he needs 79 boxis now.", true),
        ("ar", "السعر 5000 ريال ودعوت 87 شخصًا للحفلة.", "السعر 5000 ريال ودعوة 87 شخص الحفلة.", true),
        ("ur", "قیمت 5000 روپے ہے اور ہمیں 87 کرسیاں چاہییں۔", "قیمت 5000 روپے ہے اور ہم 87 کرسیوں چاہیے۔", true),
        ("en", "The price is 5000 riyals and 7000 people came.", "The price is 5000 riyals, no, 7000 works.", false),
        ("en", "The price is 5000 riyals and 7000 people came.", "The price is 5000 riyals, no, 7000 riyals.", false),
    ] {
        let (state, texts) = ends_before(&quiet(lang, ear1), third, "");
        if (state == State::Clear) != is_clear {
            wrong.push(format!("{ear1} / {third}: {state:?} {texts:?}"));
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// An engine that writes much more than anybody can say in one clip has made it up. It is not read, so it holds nobody up and says no yes.
#[test]
fn an_endless_answer_is_no_yes_and_takes_no_time() {
    let line = "The price is 5000 riyals.";
    for (more, is_clear) in [(1, true), (100_000, false)] {
        let third: &'static str = String::leak(format!("{line} {}", "okay ".repeat(more)));
        let bench = Bench::new().engine("groq-whisper", [(700, words(third))]).engine("gpt-transcribe", [(700, words(third))]);
        let began = std::time::Instant::now();
        let (done, _) = bench.listen(&quiet("en", line));
        assert_eq!(done.news.state == State::Clear, is_clear, "{more}");
        assert!(began.elapsed().as_secs() < 5, "{:?}", began.elapsed());
    }
}

/// While the line is awaited nothing more is paid, and what was paid is booked at its real price.
#[test]
fn waiting_for_the_next_line_costs_nothing() {
    let spent = |at: i64| with_next([TWO_PRICES; 2], at, "And the deposit is 900 riyals.").0.counts;
    let (soon, never) = (spent(1_401), spent(i64::MAX));
    let [paid_soon, paid_never] = [&soon, &never].map(|counts| counts.listens.iter().map(|listen| (listen.engine, listen.micro_usd)).collect::<Vec<_>>());
    assert_eq!((soon.micro_usd, paid_soon), (never.micro_usd, paid_never));
    // Both engines were asked once, and each has its own price.
    assert_eq!(never.listens.len(), 2, "{never:?}");
    assert!(never.listens.iter().all(|listen| listen.micro_usd > 0), "{never:?}");
    assert_eq!(never.micro_usd, never.listens.iter().map(|listen| listen.micro_usd).sum::<u64>());
}

/// Somebody stops the call in the middle of it.
#[test]
fn a_stop_ends_the_wait_for_the_next_line() {
    let mut bench = Bench::new().engine("groq-whisper", [(700, words(TWO_PRICES))]);
    bench.sound.next = Some((i64::MAX, String::new()));
    let place = quiet("en", "The price is 5000 riyals.");
    let limit = bench.limit.clone();
    let stop = async {
        bench.clock.sleep_until(2_000).await;
        limit.stop();
        None
    };
    let again = bench.again();
    let call = bench.call();
    let mut tell = |_| {};
    let listen = async { Some(again.listen(&place, &call, &mut tell).await) };
    let both: Vec<Pin<Box<dyn Future<Output = Option<Done>> + '_>>> = vec![Box::pin(listen), Box::pin(stop)];
    let done = bench.clock.run(all(both)).into_iter().flatten().next().unwrap();
    assert_eq!((done.news.state, done.news.why, done.counts.ms), (State::NotChecked, Some(Why::Stopped), 2_000));
}
