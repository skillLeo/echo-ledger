//! Another language in the middle of a call (`madad::languages::change`), from the sound to the lines of its record: an
//! invented call is played through the real relays, hand-over, seams and ears, with made-up engines behind them. An engine
//! writes down the words of its own language; of any other it only hears that somebody spoke.

use std::sync::atomic::Ordering;
use std::sync::{Arc, Mutex, MutexGuard, OnceLock};
use std::time::{Duration, Instant};

use desktop_lib::audio::types::Channel;
use desktop_lib::error::AppError;
use desktop_lib::madad::languages::{Around, By, Changes, No, Pair, Since};
use desktop_lib::madad::recorded::{Recorded, changed};
use desktop_lib::madad::speaks::Watch;
use desktop_lib::net::api::EarSide;
use desktop_lib::stt::caption_event;
use desktop_lib::stt::captions::Heard;
use desktop_lib::stt::handover::{Chain, NowTiming, Opener, Outcome, Run, Socket, Timeline, hand_over, hand_over_now, relay};
use desktop_lib::stt::heard::{ASK_SOON, Became, Ears, Languages, Recording, Told, with_patience};
use desktop_lib::stt::one_stream::HandoverTiming;
use desktop_lib::stt::protocol::SttEvent;
use desktop_lib::stt::seam::{Said, Words};
use futures_util::future::BoxFuture;
use madad_record::input::Relay;
use madad_record::record::Captions;
use madad_record::{Input, Keeper, Now, Out, Settings};
use serde_json::Value;
use tokio::sync::mpsc::{UnboundedReceiver, UnboundedSender};
use tokio::sync::watch;

const CALL: &str = "c_1";
/// A piece of sound of 20 ms. A word is three of them, a pause after a sentence sixteen.
const PIECE_MS: u64 = 20;
const SAMPLES: usize = 16 * PIECE_MS as usize;
const A_WORD: usize = 3;
const A_PAUSE: usize = 16;
/// What an engine writes for a word of another language.
const NOT_MINE: &str = "?";
/// An engine whose language is only a hint writes down all of them.
const ANY: &str = "any";

/// What is said in the call, sentence by sentence, and in which language.
type Script = &'static [(&'static str, &'static str)];

const ENGLISH_THEN_ARABIC: Script = &[
    ("en", "Good morning everybody."),
    ("en", "The site will be ready in March."),
    ("ar", "نبدأ يوم الاثنين."),
    ("ar", "السعر خمسة آلاف ريال."),
];

fn lock<T>(of: &Mutex<T>) -> MutexGuard<'_, T> {
    of.lock().unwrap_or_else(|p| p.into_inner())
}

/// Every word of `script`, by the number it sounds as.
fn words(script: Script) -> Vec<(&'static str, &'static str)> {
    script.iter().flat_map(|(lang, sentence)| sentence.split(' ').map(move |word| (*lang, word))).collect()
}

/// Word `n` as sound: loud, and no other word sounds the same.
fn sound(n: usize) -> Vec<u8> {
    (0..SAMPLES).flat_map(|_| (3_000 + n as i16).to_le_bytes()).collect()
}

fn word_in(piece: &[u8]) -> Option<usize> {
    let sample = i16::from_le_bytes([piece[0], piece[1]]);
    (sample >= 3_000).then(|| (sample - 3_000) as usize)
}

/// How a made-up engine behaves.
#[derive(Clone, Copy)]
struct Engine {
    lang: &'static str,
    /// Until it hears. `None`: it never does.
    begins: Option<Duration>,
    /// After its sound has ended: until its last sentence is there.
    last_words: Duration,
    /// After its last sentence: until its connection is closed.
    closes: Duration,
    /// Its connection breaks with the first piece of sound.
    breaks: bool,
}

/// Who gives a call its translated streams (docs/MADAD_API.md, `ear1`): a side gets one beside the one it has, and the next one
/// only when the app has reported that the one before has ended.
struct Server {
    /// How long after its end the report of a stream is there.
    reports_after: Duration,
    /// Those that still run as far as it has heard.
    running: Mutex<usize>,
    /// How often it said no.
    refused: Mutex<usize>,
}

impl Server {
    fn asked(&self) -> Result<(), AppError> {
        let mut running = lock(&self.running);
        if *running > 1 {
            *lock(&self.refused) += 1;
            return Err(AppError::Server { status: 503, message: "No room.".into(), code: Some("translation_unavailable".into()), retry_after_secs: Some(30) });
        }
        *running += 1;
        Ok(())
    }
}

/// The call: what the engines hear and say, and its record.
struct Call {
    script: Script,
    recording: Recording,
    chain: Arc<Chain>,
    /// The runs that are listed.
    runs: Mutex<Vec<Arc<Run>>>,
    /// Each run and the words it got as sound.
    got: Mutex<Vec<(u64, usize)>>,
    /// Everything on its way into the record, in the order it goes there, and when in the call that was.
    door: UnboundedSender<(u64, Input)>,
    began: Instant,
    /// How the call is recorded now.
    recorded: Mutex<Recorded>,
    /// The next engines, or why there is none.
    next: Mutex<Vec<Result<Engine, &'static str>>>,
    /// How many runs were on the list at the same time, at most.
    most: Mutex<usize>,
    /// How many ears are open now, and how many were at the same time, at most: from being opened until its connection is closed.
    open_now: Mutex<(usize, usize)>,
    /// Since when each change that was kept is heard.
    since: Mutex<Vec<Option<u64>>>,
    /// Who said each of them.
    by: Mutex<Vec<By>>,
    /// Without one, every stream that is asked for is given.
    server: Mutex<Option<Arc<Server>>>,
    /// Of each run after the first one: whether it translates.
    translates: Mutex<Vec<bool>>,
    /// Hears which language they speak. Then each line says its own and how sure the engine was, as the real one's lines do.
    watch: Arc<OnceLock<Arc<Watch>>>,
}

impl Call {
    fn new(script: Script) -> (Arc<Self>, UnboundedReceiver<(u64, Input)>) {
        let began = Instant::now();
        let ears = Arc::new(Ears::default());
        let mut told: UnboundedReceiver<Told> = ears.listen();
        let recording = ears.start(CALL, false);
        let (door, record) = tokio::sync::mpsc::unbounded_channel();
        // As `madad::pass_on`.
        let (words, watch) = (door.clone(), Arc::new(OnceLock::<Arc<Watch>>::new()));
        let hears = watch.clone();
        tokio::spawn(async move {
            while let Some(mut told) = told.recv().await {
                if let Some(watch) = hears.get() {
                    if let Input::End(line) = &mut told.input {
                        line.lang = script.iter().find(|(_, sentence)| *sentence == line.text).map(|(lang, _)| lang.to_string());
                        line.conf = Some(if line.lang.is_some() { 0.9 } else { 0.2 });
                    }
                    watch.hears(&told);
                }
                let _ = words.send((began.elapsed().as_millis() as u64, told.input));
            }
        });
        let chain = Chain::new();
        let heard = recording.clone();
        chain.seams.keep_with(Arc::new(move |channel: Channel, words: Words| heard.kept(channel, &words, &Heard::Kept)));
        let recorded = Recorded { recording: CALL.into(), paused: false, elapsed_ms: 0, captions: Captions::On, app: None, reads: "en".into(), speaks: Some("en".into()), with: None, keeps_nothing: false };
        let call = Self { script, recording, chain, runs: Mutex::default(), got: Mutex::default(), door, began, recorded: Mutex::new(recorded), next: Mutex::default(), most: Mutex::new(0), open_now: Mutex::default(), since: Mutex::default(), by: Mutex::default(), server: Mutex::default(), translates: Mutex::default(), watch };
        (Arc::new(call), record)
    }

    /// One run of the call's one side, heard by `engine`, wired as the app wires it (`stt::RunSpec::spawn_run`).
    fn open(self: &Arc<Self>, first: bool, engine: Engine) -> Arc<Run> {
        // The first one's grant ends first.
        let grant = if first { 900 } else { 1_800 };
        let (socket, sound, stop) = Socket::new(Channel::System, Some(grant), Timeline::new(0, Instant::now()));
        let make = if first { Run::first } else { Run::next };
        let run = make(self.chain.clone(), vec![socket], "made up".into(), Instant::now());
        run.translates.store(true, Ordering::SeqCst);
        {
            let (now, most) = &mut *lock(&self.open_now);
            *now += 1;
            *most = (*most).max(*now);
        }
        tokio::spawn(self.clone().hears(run.clone(), engine, sound, stop));
        run
    }

    async fn hears(self: Arc<Self>, run: Arc<Run>, engine: Engine, mut sound: UnboundedReceiver<Vec<u8>>, mut stop: watch::Receiver<bool>) {
        let ear = self.recording.ear(Channel::System, run.serial);
        let said = words(self.script);
        if let Some(begins) = engine.begins {
            tokio::time::sleep(begins).await;
            run.sockets[0].clock.opened_at(Instant::now());
            run.socket_started();
            let (mut sentence, mut pieces, mut quiet) = (Vec::<(usize, u64)>::new(), 0_u64, 0);
            loop {
                let piece = tokio::select! {
                    piece = sound.recv() => piece,
                    _ = stop.wait_for(|stop| *stop) => None,
                };
                let is_over = piece.is_none();
                if engine.breaks {
                    break;
                }
                if let Some(piece) = piece {
                    match word_in(&piece) {
                        Some(word) => {
                            quiet = 0;
                            if sentence.last().is_none_or(|(last, _)| *last != word) {
                                lock(&self.got).push((run.serial, word));
                                sentence.push((word, pieces * PIECE_MS));
                                self.event(&run, &ear, sentence[0].1, SttEvent::Partial { text: text_of(&sentence, &said, engine.lang) });
                            }
                        }
                        None => quiet += 1,
                    }
                    pieces += 1;
                }
                if is_over {
                    tokio::time::sleep(engine.last_words).await;
                }
                // It ends a sentence in the pause after it, or when its sound ends.
                if !sentence.is_empty() && (is_over || quiet >= A_PAUSE - 2) {
                    let (start, end) = (sentence[0].1, sentence.last().unwrap().1 + A_WORD as u64 * PIECE_MS);
                    self.event(&run, &ear, start, SttEvent::Final { text: text_of(&sentence, &said, engine.lang), start_ms: Some(start), end_ms: Some(end) });
                    sentence.clear();
                }
                if is_over {
                    break;
                }
            }
        } else {
            let _ = stop.wait_for(|stop| *stop).await;
        }
        tokio::time::sleep(engine.closes).await;
        lock(&self.open_now).0 -= 1;
        run.socket_ended();
        run.chain.seams.ended(Channel::System, run.serial);
        ear.ended(false);
        let server = lock(&self.server).clone().filter(|_| run.translates.load(Ordering::SeqCst));
        if let Some(server) = server {
            tokio::time::sleep(server.reports_after).await;
            *lock(&server.running) -= 1;
        }
    }

    /// `begins`: where the first word of the sentence lies in the sound of this engine. The real ones tell it with their words.
    fn event(&self, run: &Arc<Run>, ear: &desktop_lib::stt::heard::Ear, begins: u64, event: SttEvent) {
        let (socket, now) = (&run.sockets[0], Instant::now());
        if matches!(event, SttEvent::Partial { .. }) && socket.moved_on() {
            return;
        }
        let caption = caption_event(Channel::System, socket.timeline.get(), &event);
        let part = ear.part(caption.as_ref(), socket.timeline.get().0 + begins);
        let said = caption.as_ref().and_then(Said::of).map(|said| said.with(part.as_ref()));
        run.chain.seams.hear(Channel::System, run.serial, said, now, |treat| {
            if let Some(part) = part {
                ear.became(part, &treat, &Became::default(), socket.moved_on(), now);
            }
        });
    }
}

fn text_of(sentence: &[(usize, u64)], said: &[(&str, &str)], lang: &str) -> String {
    sentence.iter().map(|(word, _)| if lang == ANY || said[*word].0 == lang { said[*word].1 } else { NOT_MINE }).collect::<Vec<_>>().join(" ")
}

struct Opens(Arc<Call>);

impl Opener for Opens {
    fn open_next(&self, _: &Arc<Run>) -> BoxFuture<'static, Result<Arc<Run>, String>> {
        let next = lock(&self.0.next).pop().expect("no more runs are asked for than there are engines");
        let call = self.0.clone();
        Box::pin(async move {
            let server = lock(&call.server).clone();
            // As the app (`RunSpec::translated_grants`): without a translated stream the call has ordinary captions.
            let is_translated = match server {
                Some(server) => with_patience(&QUICK_AGAIN, || std::future::ready(Some(server.asked()))).await.is_some_and(|answer| answer.is_ok()),
                None => true,
            };
            let run = next.map(|engine| call.open(false, engine)).map_err(str::to_string)?;
            run.translates.store(is_translated, Ordering::SeqCst);
            lock(&call.translates).push(is_translated);
            Ok(run)
        })
    }

    fn list(&self, _: &Run, next: &Arc<Run>) -> bool {
        let mut runs = lock(&self.0.runs);
        runs.push(next.clone());
        let mut most = lock(&self.0.most);
        *most = runs.len().max(*most);
        true
    }

    fn unlist(&self, run: &Run) {
        lock(&self.0.runs).retain(|listed| listed.serial != run.serial);
    }
}

/// Times a test can wait for.
const QUICK: NowTiming = NowTiming { start: Duration::from_millis(700), pause: Duration::from_millis(1_500), last_words: Duration::from_secs(2) };

/// It asks again so soon, as [`ASK_SOON`] does within [`NowTiming::LANGUAGE`].
const QUICK_AGAIN: [Duration; 3] = [Duration::from_millis(60), Duration::from_millis(90), Duration::from_millis(120)];

struct App(Arc<Call>);

impl Around for App {
    fn pair(&self, recording: &str) -> Option<Pair> {
        let recorded = lock(&self.0.recorded);
        (recording == CALL).then(|| Pair { reads: recorded.reads.clone(), speaks: recorded.speaks.clone() })
    }

    fn is_picked(&self, _: &str) -> bool {
        lock(&self.0.by).last() == Some(&By::Person)
    }

    fn hears(&self, _: String, _: Pair, _: By) -> BoxFuture<'_, Result<Since, String>> {
        Box::pin(async move {
            let call = self.0.clone();
            let current = {
                let call = call.clone();
                move || lock(&call.runs).iter().find(|run| call.chain.is_current(run.serial)).cloned()
            };
            let changed = hand_over_now(Arc::new(Opens(call.clone())), call.chain.clone(), current, QUICK, HandoverTiming::GRANTS, false).await?;
            Ok(Since { at_ms: changed.at_ms.filter(|_| changed.hears()), waits: Some(Box::new(changed)) })
        })
    }

    /// As the state of the recording goes to the record.
    fn keeps(&self, _: &str, pair: &Pair, by: By, at_ms: Option<u64>) {
        lock(&self.0.since).push(at_ms);
        lock(&self.0.by).push(by);
        let mut recorded = lock(&self.0.recorded);
        let before = recorded.state(String::new());
        (recorded.reads, recorded.speaks) = (pair.reads.clone(), pair.speaks.clone());
        let _ = self.0.door.send((self.0.began.elapsed().as_millis() as u64, Input::Call(changed(&before, &recorded.state(String::new())))));
    }
}

/// The language of both sides as the call begins.
const AT_FIRST: &str = "en";

/// What the window shows of the call after each thing that went into its record.
#[derive(Default)]
struct Shown {
    /// Every line in the order they began: its text and its state.
    lines: Vec<Value>,
    /// Each other language of the other side than [`AT_FIRST`], and how many lines there were when it changed.
    theirs: Vec<(String, usize)>,
    gone: usize,
    /// The names of the lines that went away.
    away: Vec<Value>,
}

impl Shown {
    fn of(mut record: UnboundedReceiver<(u64, Input)>) -> Self {
        let state = serde_json::json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00",
            "level": "needed", "sides": {"me": {"lang": AT_FIRST}, "them": {"lang": AT_FIRST}}});
        let at = |ms: u64| Now { steady_ms: ms, rec_ms: ms };
        let (mut keeper, _) = Keeper::new(CALL, at(0), serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: false });
        let mut shown = Self::default();
        shown.read(keeper.take(at(0), Input::Relay(Relay::Away)));
        while let Ok((ms, input)) = record.try_recv() {
            // As in the app, what is due before it is done before it.
            while let Some(due) = keeper.next_ms().filter(|due| *due <= ms) {
                shown.read(keeper.tick(at(due)));
            }
            shown.read(keeper.take(at(ms), input));
        }
        while let Some(due) = keeper.next_ms().filter(|due| *due < 600_000) {
            shown.read(keeper.tick(at(due)));
        }
        assert_eq!(keeper.counts().unreadable, 0);
        shown
    }

    fn read(&mut self, outs: Vec<Out>) {
        for out in outs {
            let Out::Send(message) = out else { continue };
            let message: Value = serde_json::from_str(&message.json).unwrap();
            if message["type"] == "line.gone" {
                self.gone += 1;
                self.away.push(message["data"]["line_id"].clone());
            }
            if let Some(lang) = message["data"]["sides"]["them"]["lang"].as_str()
                && self.theirs.last().map_or(AT_FIRST, |(last, _)| last) != lang
            {
                self.theirs.push((lang.to_string(), self.lines.len()));
            }
            let line = &message["data"]["line"];
            match self.lines.iter_mut().find(|known| known["id"] == line["id"]) {
                _ if line["id"].is_null() => {}
                Some(known) => *known = line.clone(),
                None => self.lines.push(line.clone()),
            }
        }
    }

    fn texts(&self) -> Vec<&str> {
        self.lines.iter().map(text_in).collect()
    }

    /// The lines that stand in the end, in the order they were said, as every reader puts them.
    fn as_said(&self) -> Vec<&str> {
        let mut lines: Vec<&Value> = self.lines.iter().filter(|line| !self.away.contains(&line["id"])).collect();
        lines.sort_by_key(|line| line["start_ms"].as_u64());
        lines.into_iter().map(text_in).collect()
    }
}

fn text_in(line: &Value) -> &str {
    line["heard"]["text"].as_str().or_else(|| line["shown"]["text"].as_str()).unwrap_or_default()
}

/// The sound of `script` goes to the first run, in real time; `then` is told of every word before it is said.
async fn plays(call: &Arc<Call>, first: Engine, mut then: impl FnMut(usize)) {
    let run = call.open(true, first);
    lock(&call.runs).push(run.clone());
    let (input, link) = relay(run.sockets[0].take_input().unwrap(), run.sockets[0].timeline.clone());
    call.chain.set_relays(vec![(Channel::System, link)]);
    while !run.hears() {
        tokio::time::sleep(Duration::from_millis(5)).await;
    }
    let mut ticks = tokio::time::interval(Duration::from_millis(PIECE_MS));
    let mut word = 0;
    for (_, sentence) in call.script {
        for _ in sentence.split(' ') {
            then(word);
            for _ in 0..A_WORD {
                ticks.tick().await;
                input.send(sound(word)).unwrap();
            }
            word += 1;
        }
        for _ in 0..A_PAUSE {
            ticks.tick().await;
            input.send(vec![0; SAMPLES * 2]).unwrap();
        }
    }
    drop(input);
    // The last run ends as a stop ends it.
    while !lock(&call.runs).iter().all(|run| !run.hears()) {
        tokio::time::sleep(Duration::from_millis(5)).await;
    }
    tokio::time::sleep(Duration::from_millis(50)).await;
}

const FIRST: Engine = Engine { lang: "en", begins: Some(Duration::from_millis(10)), last_words: Duration::from_millis(250), closes: Duration::ZERO, breaks: false };

fn sentences(script: Script) -> Vec<&'static str> {
    script.iter().map(|(_, sentence)| *sentence).collect()
}

fn in_arabic() -> Pair {
    Pair { reads: "en".into(), speaks: Some("ar".into()) }
}

/// Every word reached an engine once, in the order said.
fn assert_each_word_once(call: &Call) {
    let got: Vec<usize> = lock(&call.got).iter().map(|(_, word)| *word).collect();
    assert_eq!(got, (0..words(call.script).len()).collect::<Vec<_>>(), "each word once, in the order said");
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_call_goes_on_in_arabic_with_every_line_of_before_and_the_words_said_meanwhile_once() {
    let (call, record) = Call::new(ENGLISH_THEN_ARABIC);
    // The new engine is fast and the old one's last sentence late: the first Arabic words are there before it.
    *lock(&call.next) = vec![Ok(Engine { lang: "ar", begins: Some(Duration::from_millis(120)), last_words: Duration::from_millis(20), closes: Duration::ZERO, breaks: false })];
    let changes = Changes::new(Arc::new(App(call.clone())));
    let mut pressed = None;
    plays(&call, FIRST, |word| {
        // In the middle of the second sentence.
        if word == 5 {
            let changes = changes.clone();
            pressed = Some(tokio::spawn(async move { changes.change(CALL, in_arabic(), By::Person).await }));
        }
    })
    .await;
    assert_eq!(pressed.expect("the button was pressed").await.unwrap(), Ok(()));

    assert_each_word_once(&call);
    let shown = Shown::of(record);
    assert_eq!(shown.texts(), sentences(ENGLISH_THEN_ARABIC), "each sentence is a line of its own, in its language");
    assert_eq!(shown.gone, 0, "no line of before goes away");
    assert_eq!(shown.theirs.last(), Some(&("ar".to_string(), 2)), "the call is in Arabic before its first Arabic line, and after its last English one");
    assert_eq!(*lock(&call.most), 2, "the old ear heard until the new one did");
    assert!(matches!(lock(&call.since)[..], [Some(_)]), "the change has its moment on the recording's clock");
}

const THEY_CHANGE: Script = &[
    ("en", "Good morning everybody."),
    ("en", "The site will be ready in March."),
    ("ar", "نبدأ يوم الاثنين."),
    ("ar", "السعر خمسة آلاف ريال."),
    ("ar", "ننتظر الصور منكم."),
    ("ar", "نرسل العقد يوم الثلاثاء."),
    ("ar", "نتكلم بعد الظهر."),
    ("ar", "نوقع بعد أسبوع واحد."),
    ("ar", "شكرا لكم جميعا اليوم."),
];
/// The language it is asked for is only a hint: it writes down what is said.
const HINTED: Engine = Engine { lang: ANY, begins: Some(Duration::from_millis(60)), last_words: Duration::from_millis(60), closes: Duration::ZERO, breaks: false };

/// Where the lines `at` of the call began.
fn began(shown: &Shown, at: usize) -> u64 {
    shown.lines[at]["start_ms"].as_u64().expect("a line has its place")
}

/// Nobody presses anything: they go on in Arabic, and after three lines the ear is asked for that.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_call_goes_on_in_the_language_that_is_heard_and_no_line_of_it_is_lost() {
    // English from the settings, and a call of which nobody has said the language.
    for speaks in [Some("en"), None] {
        let (call, record) = Call::new(THEY_CHANGE);
        lock(&call.recorded).speaks = speaks.map(str::to_string);
        *lock(&call.next) = vec![Ok(HINTED)];
        let changes = Changes::new(Arc::new(App(call.clone())));
        assert!(call.watch.set(Watch::new(changes.clone())).is_ok());
        plays(&call, HINTED, |_| {}).await;

        assert_each_word_once(&call);
        let shown = Shown::of(record);
        assert_eq!((shown.texts(), shown.gone), (sentences(THEY_CHANGE), 0), "{speaks:?}: each sentence is a line of its own");
        assert_eq!(*lock(&call.by), [By::Heard { from_ms: began(&shown, 2) }], "{speaks:?}: one change, since the first Arabic line");
        assert!(matches!(&shown.theirs[..], [(lang, 5..=7)] if lang == "ar"), "{speaks:?}: {:?}", shown.theirs);
        assert_eq!(*lock(&call.most), 2);
        assert_ne!(lock(&call.got).last().map(|(run, _)| *run), Some(0), "the new ear hears the end of the call");
        assert_eq!(changes.pair(CALL), Some(in_arabic()));
    }
}

/// English was picked for the call, so the engine names no other language and only hears badly. First it is asked for the same
/// one as a hint; then it can say what they speak.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_call_that_was_set_to_the_wrong_language_finds_the_right_one_by_itself() {
    let (call, record) = Call::new(THEY_CHANGE);
    // It was picked.
    lock(&call.by).push(By::Person);
    // The last one is asked for first.
    *lock(&call.next) = vec![Ok(HINTED), Ok(HINTED)];
    let changes = Changes::new(Arc::new(App(call.clone())));
    assert!(call.watch.set(Watch::new(changes.clone())).is_ok());
    plays(&call, FIRST, |_| {}).await;

    assert_each_word_once(&call);
    let shown = Shown::of(record);
    assert_eq!((shown.lines.len(), shown.gone), (THEY_CHANGE.len(), 0));
    let texts = shown.texts();
    assert_eq!(texts[2], "? ? ?", "a line that was heard badly stays as it was heard");
    let named = (2..texts.len()).find(|at| !texts[*at].contains(NOT_MINE)).expect("the hinted ear writes Arabic");
    assert_eq!(texts[named..], sentences(THEY_CHANGE)[named..]);
    assert_eq!(*lock(&call.by), [By::Person, By::Heard { from_ms: began(&shown, 4) }, By::Heard { from_ms: began(&shown, named) }]);
    assert_eq!((changes.pair(CALL), *lock(&call.most)), (Some(in_arabic()), 2));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_new_ear_that_breaks_at_once_is_not_taken_for_one_that_hears() {
    let (call, record) = Call::new(ENGLISH_THEN_ARABIC);
    // It is gone long before the old one's last sentence is there.
    *lock(&call.next) = vec![Ok(Engine { lang: "ar", begins: Some(Duration::from_millis(60)), last_words: Duration::ZERO, closes: Duration::ZERO, breaks: true })];
    let changes = Changes::new(Arc::new(App(call.clone())));
    let mut pressed = None;
    plays(&call, FIRST, |word| {
        if word == 5 {
            let changes = changes.clone();
            pressed = Some(tokio::spawn(async move { changes.change(CALL, in_arabic(), By::Person).await }));
        }
    })
    .await;
    assert_eq!(pressed.expect("the button was pressed").await.unwrap(), Ok(()));
    assert_eq!(*lock(&call.since), [None], "the app opens the stream again, in the new language");
    assert_eq!(changes.pair(CALL).unwrap().speaks.as_deref(), Some("ar"));
    let shown = Shown::of(record);
    assert_eq!((&shown.texts()[..2], shown.gone), (&sentences(ENGLISH_THEN_ARABIC)[..2], 0), "the old ear's last sentence is there");
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_new_ear_that_is_refused_or_never_begins_leaves_the_old_one_to_hear_everything() {
    const ALL_ENGLISH: Script = &[("en", "Good morning everybody."), ("en", "The site will be ready in March."), ("en", "We start on Monday.")];
    let never = Engine { lang: "ar", begins: None, last_words: Duration::ZERO, closes: Duration::ZERO, breaks: false };
    for next in [Err("budget_exceeded"), Ok(never)] {
        let is_refused = next.is_err();
        let (call, record) = Call::new(ALL_ENGLISH);
        *lock(&call.next) = vec![next];
        let changes = Changes::new(Arc::new(App(call.clone())));
        let mut pressed = None;
        plays(&call, FIRST, |word| {
            if word == 5 {
                let changes = changes.clone();
                pressed = Some(tokio::spawn(async move { changes.change(CALL, in_arabic(), By::Person).await }));
            }
        })
        .await;
        assert_eq!(pressed.expect("the button was pressed").await.unwrap(), Err(No::NotOpened), "refused: {is_refused}");
        assert_each_word_once(&call);
        assert!(lock(&call.got).iter().all(|(run, _)| *run == 0), "the old ear heard all of it");
        let shown = Shown::of(record);
        assert_eq!(shown.texts(), sentences(ALL_ENGLISH), "refused: {is_refused}");
        assert_eq!((shown.gone, shown.theirs), (0, vec![]), "nothing of the call has changed");
        assert_eq!(changes.pair(CALL).unwrap().speaks.as_deref(), Some("en"));
    }
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn two_presses_are_two_changes_and_never_three_open_ears() {
    const THREE: Script = &[
        ("en", "Good morning everybody."),
        ("en", "The site will be ready in March."),
        ("ar", "نبدأ يوم الاثنين."),
        ("ur", "ہم پیر کو شروع کریں گے۔"),
        ("ur", "قیمت پانچ ہزار ہے۔"),
    ];
    let (call, record) = Call::new(THREE);
    let engine = |lang: &'static str| Ok(Engine { lang, begins: Some(Duration::from_millis(60)), last_words: Duration::from_millis(60), closes: Duration::ZERO, breaks: false });
    // The last one is asked for first.
    *lock(&call.next) = vec![engine("ur"), engine("ar")];
    let changes = Changes::new(Arc::new(App(call.clone())));
    let mut pressed = Vec::new();
    plays(&call, FIRST, |word| {
        // Both in the second sentence, one right after the other.
        if let Some(to) = [(5, "ar"), (6, "ur")].iter().find(|(at, _)| *at == word).map(|(_, to)| *to) {
            let changes = changes.clone();
            pressed.push(tokio::spawn(async move { changes.change(CALL, Pair { reads: "en".into(), speaks: Some(to.into()) }, By::Person).await }));
        }
    })
    .await;
    for pressed in pressed {
        assert_eq!(pressed.await.unwrap(), Ok(()));
    }
    assert_each_word_once(&call);
    let shown = Shown::of(record);
    assert_eq!(shown.theirs.iter().map(|(lang, _)| lang.as_str()).collect::<Vec<_>>(), ["ar", "ur"], "one after the other");
    let texts = shown.texts();
    assert_eq!((texts[..2].to_vec(), texts.last().copied()), (sentences(THREE)[..2].to_vec(), Some("قیمت پانچ ہزار ہے۔")));
    assert_eq!(*lock(&call.most), 2, "never a third ear beside the two");
    assert_eq!(lock(&call.open_now).1, 2, "never a third ear beside the two");
}

/// Long enough for an old ear that takes its time.
const LONG: Script = &[
    ("en", "Good morning everybody."),
    ("en", "The site will be ready in March."),
    ("ar", "نبدأ يوم الاثنين."),
    ("ar", "السعر خمسة آلاف ريال."),
    ("ar", "الموقع جاهز في مارس."),
    ("ar", "نحتاج إلى عشرين عاملا."),
    ("ar", "الدفعة الأولى يوم الخميس."),
    ("ar", "المهندس يزور الموقع غدا."),
    ("ur", "ہم پیر کو شروع کریں گے۔"),
    ("ur", "قیمت پانچ ہزار ہے۔"),
    ("ur", "کام مارچ میں ختم ہوگا۔"),
];

/// One that begins at once and writes down every language.
const NEXT: Engine = Engine { lang: ANY, begins: Some(Duration::from_millis(60)), last_words: Duration::from_millis(60), closes: Duration::ZERO, breaks: false };

/// The languages in `presses` are picked in the call `script`, each at its word, and `first` hears it at first. The call, what
/// became of each press, and what the window shows.
async fn pressed_in(script: Script, first: Engine, presses: &[(usize, &'static str)]) -> (Arc<Call>, Vec<Result<(), No>>, Shown) {
    pressed_with(None, script, first, presses).await
}

/// The same, and `server` gives the streams.
async fn pressed_with(server: Option<Server>, script: Script, first: Engine, presses: &[(usize, &'static str)]) -> (Arc<Call>, Vec<Result<(), No>>, Shown) {
    let (call, record) = Call::new(script);
    *lock(&call.server) = server.map(Arc::new);
    *lock(&call.next) = vec![Ok(NEXT); presses.len()];
    let changes = Changes::new(Arc::new(App(call.clone())));
    let mut pressed = Vec::new();
    plays(&call, first, |word| {
        if let Some((_, to)) = presses.iter().find(|(at, _)| *at == word) {
            let (changes, to) = (changes.clone(), to.to_string());
            pressed.push(tokio::spawn(async move { changes.change(CALL, Pair { reads: "en".into(), speaks: Some(to) }, By::Person).await }));
        }
    })
    .await;
    let mut became = Vec::new();
    for pressed in pressed {
        became.push(pressed.await.unwrap());
    }
    (call, became, Shown::of(record))
}

/// The second one asks for its stream at the moment the first ear has ended, and the server hears of that end a little later. When it
/// hears nothing of it, the call goes on with ordinary captions, and nobody asks for ever.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn two_languages_picked_quickly_keep_the_translation_though_the_first_ear_s_report_is_on_its_way() {
    for (reports_after, translates, refused) in [(Duration::ZERO, [true, true], 0..=1), (Duration::from_millis(150), [true, true], 1..=3), (Duration::from_secs(30), [true, false], 4..=4)] {
        let server = Server { reports_after, running: Mutex::new(1), refused: Mutex::default() };
        let (call, became, shown) = pressed_with(Some(server), LONG, FIRST, &[(5, "ar"), (6, "ur")]).await;
        assert_eq!(became, [Ok(()), Ok(())], "reports after {reports_after:?}");
        assert_eq!(*lock(&call.translates), translates, "reports after {reports_after:?}");
        let server = lock(&call.server).clone().unwrap();
        assert!(refused.contains(&*lock(&server.refused)), "reports after {reports_after:?}: {} times no", lock(&server.refused));
        assert_eq!((lock(&call.open_now).1, *lock(&call.most)), (2, 2), "never a third ear beside the two");
        assert_each_word_once(&call);
        assert_eq!(shown.as_said(), sentences(LONG));
    }
}

#[test]
fn a_change_has_time_for_every_try_and_for_its_ear_to_open() {
    // Each answer may take half a second, and an ear opens in less than three.
    let asked = ASK_SOON.iter().sum::<Duration>() + Duration::from_millis(500) * (ASK_SOON.len() as u32 + 1);
    assert!(asked + Duration::from_secs(3) < NowTiming::LANGUAGE.start, "{asked:?}");
}

#[tokio::test]
async fn only_a_server_without_room_is_asked_again_and_only_a_few_times() {
    let no = |status: u16, code: &str, retry_after_secs: Option<u64>| Some(Err(AppError::Server { status, message: "No.".into(), code: Some(code.into()), retry_after_secs }));
    // What it answers, the last one again and again; how often it is asked, and whether a stream came.
    let full = || no(503, "translation_unavailable", Some(30));
    type Answer = Option<Result<(), AppError>>;
    let rows: Vec<(&str, Vec<Answer>, usize, Option<bool>)> = vec![
        ("at once", vec![Some(Ok(()))], 1, Some(true)),
        ("the second time", vec![full(), Some(Ok(()))], 2, Some(true)),
        ("the last time", vec![full(), full(), full(), Some(Ok(()))], 4, Some(true)),
        ("never", vec![full()], 4, Some(false)),
        ("too many streams in a quarter of an hour", vec![no(503, "translation_unavailable", Some(835))], 1, Some(false)),
        ("not in the plan", vec![no(403, "feature_locked", None)], 1, Some(false)),
        ("switched off", vec![full(), no(403, "turned_off", None)], 2, Some(false)),
        ("no answer in time", vec![full(), None], 2, None),
        ("no connection", vec![Some(Err(AppError::msg("no answer")))], 1, Some(false)),
    ];
    for (name, answers, asked, came) in rows {
        let (answers, count, began) = (Mutex::new(answers), Mutex::new(0), Instant::now());
        let answer = with_patience(&QUICK_AGAIN, || {
            *lock(&count) += 1;
            let mut answers = lock(&answers);
            let answer = if answers.len() > 1 { answers.remove(0) } else { answers[0].as_ref().map(|last| last.as_ref().copied().map_err(again)) };
            std::future::ready(answer)
        })
        .await;
        assert_eq!((*lock(&count), answer.map(|answer| answer.is_ok())), (asked, came), "{name}");
        assert!(began.elapsed() >= QUICK_AGAIN[..asked - 1].iter().sum::<Duration>(), "{name}: it waits before it asks again");
    }
}

/// The same no once more.
fn again(no: &AppError) -> AppError {
    match no.status() {
        Some(status) => AppError::Server { status, message: "No.".into(), code: no.code().map(str::to_string), retry_after_secs: no.retry_after_secs() },
        None => AppError::msg("no answer"),
    }
}

/// The new ear's sentences go into the record two seconds after the change. The old one may end its last sentence only then.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_last_sentence_that_comes_late_stands_once_at_its_place_and_cuts_no_other() {
    // While the next sentence is spoken, and between two of them.
    for late in [400, 850] {
        let slow = Engine { last_words: QUICK.last_words + Duration::from_millis(late), ..FIRST };
        let (call, became, shown) = pressed_in(LONG, slow, &[(5, "ar")]).await;
        assert_eq!(became, [Ok(())]);
        assert_each_word_once(&call);
        assert_eq!(shown.as_said(), sentences(LONG), "every sentence is there, once, {late} ms late");
    }
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_third_ear_waits_until_a_slow_old_one_is_closed() {
    // Longer than a change waits for it: the second one begins while the first ear is still open.
    let slow = Engine { closes: QUICK.last_words + Duration::from_millis(200), ..FIRST };
    let (call, became, shown) = pressed_in(LONG, slow, &[(5, "ar"), (6, "ur")]).await;
    assert_eq!(became, [Ok(()), Ok(())]);
    assert_eq!((lock(&call.open_now).1, *lock(&call.most)), (2, 2), "never a third ear beside the two");
    assert_each_word_once(&call);
    assert_eq!(shown.theirs.iter().map(|(lang, _)| lang.as_str()).collect::<Vec<_>>(), ["ar", "ur"], "one after the other");
    assert_eq!(shown.texts(), sentences(LONG), "every sentence is there, once");
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn no_third_ear_opens_beside_an_old_one_that_does_not_come_to_its_end() {
    let slow = Engine { closes: QUICK.last_words + QUICK.start + Duration::from_millis(400), ..FIRST };
    // The last press comes when the first ear is closed.
    let (call, became, shown) = pressed_in(LONG, slow, &[(5, "ar"), (6, "ur"), (35, "ur")]).await;
    assert_eq!(became, [Ok(()), Err(No::NotOpened), Ok(())], "refused, and it can be picked again");
    assert_eq!((lock(&call.open_now).1, *lock(&call.most)), (2, 2), "never a third ear beside the two");
    assert_each_word_once(&call);
    assert_eq!(shown.theirs.iter().map(|(lang, _)| lang.as_str()).collect::<Vec<_>>(), ["ar", "ur"]);
    assert_eq!(shown.texts(), sentences(LONG), "every sentence is there, once");
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_language_picked_beside_a_grant_that_moves_on_opens_no_third_ear_either() {
    // Right after the sound has moved, and while the grant still waits for its new ear, longer than a change waits for an old one.
    for (begins, is_early) in [(NEXT.begins, false), (Some(QUICK.start + Duration::from_millis(300)), true)] {
        let (call, record) = Call::new(LONG);
        *lock(&call.next) = vec![Ok(NEXT), Ok(Engine { begins, ..NEXT })];
        let changes = Changes::new(Arc::new(App(call.clone())));
        let (mut moves, mut pressed) = (None, None);
        let slow = Engine { lang: ANY, closes: Duration::from_millis(400), ..FIRST };
        // The first ear's grant asks for the next one after a second.
        let soon = HandoverTiming { lead: Duration::from_secs(899), ..HandoverTiming::GRANTS };
        plays(&call, slow, |_| {
            let runs = lock(&call.runs).clone();
            let first = &runs[0];
            moves.get_or_insert_with(|| tokio::spawn(hand_over(Arc::new(Opens(call.clone())), first.clone(), soon, false)));
            if first.sockets[0].moved_on() || is_early && runs.len() == 2 {
                let changes = changes.clone();
                pressed.get_or_insert_with(|| tokio::spawn(async move { changes.change(CALL, in_arabic(), By::Person).await }));
            }
        })
        .await;
        assert!(matches!(moves.unwrap().await.unwrap(), Outcome::HandedOver(_)), "the grant moved on");
        assert_eq!(pressed.expect("the language was picked").await.unwrap(), Ok(()), "early: {is_early}");
        assert_eq!((lock(&call.open_now).1, *lock(&call.most)), (2, 2), "never a third ear beside the two, early: {is_early}");
        assert_each_word_once(&call);
        let shown = Shown::of(record);
        // The sentence before a grant's move and the one after it may be one line there.
        assert_eq!((shown.texts().join(" "), shown.theirs.len()), (sentences(LONG).join(" "), 1), "every word is there, once");
    }
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_change_that_waits_for_an_old_ear_ends_with_the_call() {
    let slow = Engine { closes: QUICK.last_words + QUICK.start + Duration::from_millis(400), ..FIRST };
    let started = Instant::now();
    let (call, became, shown) = pressed_in(ENGLISH_THEN_ARABIC, slow, &[(5, "ar"), (6, "ur")]).await;
    assert_eq!(became, [Ok(()), Err(No::NotOpened)]);
    assert!(started.elapsed() < Duration::from_secs(8), "it does not wait for ever");
    assert_eq!((lock(&call.open_now).1, *lock(&call.most)), (2, 2), "never a third ear beside the two");
    assert_each_word_once(&call);
    assert_eq!(shown.texts(), sentences(ENGLISH_THEN_ARABIC));
}

#[test]
fn the_new_ear_is_asked_for_in_the_new_languages_before_the_call_itself_says_so() {
    let side = |language: Option<&str>, into: &str| EarSide { language: language.map(str::to_string), chosen: language.is_some(), into: into.into(), speaks: None };
    let ears = Arc::new(Ears::default());
    let call = ears.start(CALL, false);
    ears.translate(Some(Languages { me: side(Some("en"), "en"), them: side(Some("en"), "en") }));
    let (both, now) = ([Channel::Mic, Channel::System], Instant::now());
    let new = Languages { me: side(None, "ar"), them: side(Some("ar"), "en") };
    assert_eq!(call.sides(&new, &both), [("me", side(None, "ar")), ("client", side(Some("ar"), "en"))]);
    assert_eq!(call.translated(&both, now), Some(vec![("me", side(Some("en"), "en")), ("client", side(Some("en"), "en"))]), "the call is still in its old ones");
    // From then on every next stream has them.
    ears.translate(Some(new.clone()));
    assert_eq!(call.translated(&both, now), Some(call.sides(&new, &both)));
}
