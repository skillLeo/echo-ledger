//! For tests only (feature `testing`): a pretend vendor on 127.0.0.1, an engine that talks to it, and the checks every
//! driver must pass ([`check_engine`], [`check_judge`]). No request leaves this machine, and no real key is needed.
//!
//! ```no_run
//! # async fn example() {
//! use madad_engines::testing::{PretendVendor, Reply, clip};
//! use madad_engines::Ask;
//!
//! let vendor = PretendVendor::start().await;
//! vendor.on("POST /v1/transcribe", Reply::json(r#"{"text": "hello"}"#));
//! let engine = vendor.engine("assemblyai-sync");
//! let heard = engine.hear(&clip(1_000), &Ask::new("en", &[])).await.unwrap();
//! let request = vendor.one("POST /v1/transcribe");
//! assert_eq!(request.part("audio").mime, "audio/pcm");
//! # }
//! ```
#![allow(clippy::unwrap_used, clippy::expect_used, clippy::panic)]

use std::cell::RefCell;
use std::collections::{HashMap, VecDeque};
use std::fmt::{self, Write as _};
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex, Once, OnceLock};
use std::time::{Duration, Instant};

use axum::body::{Body, Bytes};
use axum::http::{HeaderMap, Method, StatusCode, Uri};
use axum::response::Response;
use futures_util::{StreamExt as _, stream};
use serde_json::Value;
use tokio::sync::Semaphore;
use tracing::field::{Field, Visit};
use tracing::span;

use crate::clip::Clip;
use crate::copies::Pace;
use crate::engine::{Ask, ClipEngine};
use crate::error::EngineError;
use crate::http::Host;
use crate::info::{Info, Settings};
use crate::judge::{Judge, JudgeAsk};
use crate::key::Key;
use crate::registry;

/// The key every pretend engine has. It must show up in one request header and nowhere else.
pub const KEY: &str = "test-key-aaaaaaaaaaaa";

/// A clip of a soft tone, `ms` long.
pub fn clip(ms: u64) -> Clip {
    let samples = ms * u64::from(crate::clip::SAMPLE_RATE) / 1000;
    Clip::new((0..samples).map(|i| if i % 40 < 20 { 400 } else { -400 }).collect::<Vec<i16>>())
}

/// Turned on, with a long time limit: a busy test machine is no slow vendor. And the pretend vendor trains on nothing.
pub fn patient() -> Settings {
    Settings { timeout_ms: Some(30_000), opted_out: true, ..Settings::on() }
}

/// A names list from plain texts.
pub fn terms(terms: &[&str]) -> Vec<String> {
    terms.iter().map(|term| (*term).to_owned()).collect()
}

/// One answer of the pretend vendor.
#[derive(Debug, Clone)]
pub struct Reply {
    status: u16,
    headers: Vec<(&'static str, String)>,
    body: Vec<u8>,
    /// Send this many bytes in small pieces, without saying the length first.
    endless: usize,
    /// The connection breaks after the body.
    cut: bool,
    after: Duration,
}

impl Reply {
    pub fn json(body: &str) -> Reply {
        Reply::status(200).with("content-type", "application/json").body(body)
    }

    pub fn status(status: u16) -> Reply {
        Reply { status, headers: Vec::new(), body: Vec::new(), endless: 0, cut: false, after: Duration::ZERO }
    }

    /// `bytes` of spaces, in pieces.
    pub fn endless(bytes: usize) -> Reply {
        Reply { endless: bytes, ..Reply::status(200) }
    }

    pub fn with(mut self, header: &'static str, value: &str) -> Reply {
        self.headers.push((header, value.to_owned()));
        self
    }

    pub fn body(self, body: &str) -> Reply {
        Reply { body: body.as_bytes().to_vec(), ..self }
    }

    /// The connection breaks once the body is sent, so that nobody can know whether it was all.
    pub fn cut(self) -> Reply {
        Reply { cut: true, ..self }
    }

    /// The answer comes this long after the request.
    pub fn after(self, after: Duration) -> Reply {
        Reply { after, ..self }
    }
}

/// One request as the vendor got it.
#[derive(Clone)]
pub struct Request {
    /// `POST /v1/transcribe`, with the query when there is one.
    pub line: String,
    pub headers: HeaderMap,
    pub body: Vec<u8>,
    /// When it came.
    pub at: Instant,
}

impl fmt::Debug for Request {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "{} ({} bytes)", self.line, self.body.len())
    }
}

/// One part of a multipart request.
#[derive(Debug, Clone)]
pub struct Part {
    pub name: String,
    pub file_name: Option<String>,
    /// Empty when the part names none.
    pub mime: String,
    pub body: Vec<u8>,
}

impl Part {
    pub fn text(&self) -> String {
        String::from_utf8(self.body.clone()).expect("the part is text")
    }

    pub fn json(&self) -> Value {
        serde_json::from_slice(&self.body).expect("the part is JSON")
    }
}

impl Request {
    /// A header's value, or an empty text.
    pub fn header(&self, name: &str) -> &str {
        self.headers.get(name).map_or("", |value| value.to_str().expect("a readable header"))
    }

    pub fn json(&self) -> Value {
        serde_json::from_slice(&self.body).expect("the request is JSON")
    }

    /// The parts of a multipart request, in the order they were sent.
    pub fn parts(&self) -> Vec<Part> {
        let boundary = self.header("content-type").split_once("boundary=").expect("a multipart request").1.trim_matches('"');
        let mark = format!("--{boundary}");
        let mut parts = Vec::new();
        let mut rest = after(&self.body, mark.as_bytes()).expect("a first boundary");
        while rest.starts_with(b"\r\n") {
            let end = find(rest, format!("\r\n{mark}").as_bytes()).expect("a next boundary");
            let split = find(rest, b"\r\n\r\n").expect("an empty line after the part's headers");
            let headers = String::from_utf8(rest[..split].to_vec()).expect("readable part headers");
            let quoted = |name: &str| headers.split_once(&format!("; {name}=\"")).map(|(_, v)| v.split('"').next().unwrap().to_owned());
            let mime = headers.lines().find_map(|line| line.to_lowercase().strip_prefix("content-type: ").map(str::to_owned));
            parts.push(Part {
                name: quoted("name").expect("a part's name"),
                file_name: quoted("filename"),
                mime: mime.unwrap_or_default(),
                body: rest[split + 4..end].to_vec(),
            });
            rest = &rest[end + 2 + mark.len()..];
        }
        parts
    }

    /// The only part with this name.
    pub fn part(&self, name: &str) -> Part {
        let mut parts = self.parts();
        parts.retain(|part| part.name == name);
        assert_eq!(parts.len(), 1, "parts named {name}");
        parts.remove(0)
    }

    /// The texts of every part with this name, for a list sent as repeated fields.
    pub fn texts(&self, name: &str) -> Vec<String> {
        self.parts().iter().filter(|part| part.name == name).map(Part::text).collect()
    }
}

fn find(bytes: &[u8], what: &[u8]) -> Option<usize> {
    bytes.windows(what.len()).position(|window| window == what)
}

fn after<'a>(bytes: &'a [u8], what: &[u8]) -> Option<&'a [u8]> {
    find(bytes, what).map(|at| &bytes[at + what.len()..])
}

fn holds(bytes: &[u8], text: &str) -> bool {
    find(bytes, text.as_bytes()).is_some()
}

#[derive(Default)]
struct Script {
    once: HashMap<String, VecDeque<Reply>>,
    always: HashMap<String, Reply>,
    requests: Vec<Request>,
}

/// A vendor on 127.0.0.1 that answers as it is told and keeps every request.
#[derive(Clone)]
pub struct PretendVendor {
    port: u16,
    script: Arc<Mutex<Script>>,
    /// Bytes given out by [`Reply::endless`].
    given: Arc<AtomicUsize>,
    /// Requests it answers at the same time ([`PretendVendor::at_most`]).
    places: Arc<OnceLock<Arc<Semaphore>>>,
}

impl fmt::Debug for PretendVendor {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "PretendVendor({})", self.port)
    }
}

impl PretendVendor {
    pub async fn start() -> PretendVendor {
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let vendor = PretendVendor::at(listener.local_addr().unwrap().port());
        let state = vendor.clone();
        let answer = move |method: Method, uri: Uri, headers: HeaderMap, body: Bytes| {
            let state = state.clone();
            async move { state.answer(&method, &uri, headers, body).await }
        };
        // Clips in tests are short, but a WAV of 20 s is over axum's usual 2 MB once it is base64.
        let app = axum::Router::new().fallback(answer).layer(axum::extract::DefaultBodyLimit::disable());
        tokio::spawn(async move { axum::serve(listener, app).await.unwrap() });
        vendor
    }

    /// Nobody answers here: a connection is refused. It is port 1, which the system gives to nobody who asks for any free
    /// one. A port that was free a moment ago may go to the vendor of a test beside this one, and that vendor then answers
    /// a question meant for nobody.
    pub fn nobody() -> PretendVendor {
        PretendVendor::at(1)
    }

    /// Whoever listens on this port, or nobody.
    pub fn at(port: u16) -> PretendVendor {
        PretendVendor { port, script: Arc::default(), given: Arc::default(), places: Arc::default() }
    }

    /// The next answer for `POST /path` (without the query). Answers for one path are used in the order given.
    pub fn on(&self, route: &str, reply: Reply) {
        self.script.lock().unwrap().once.entry(route.to_owned()).or_default().push_back(reply);
    }

    /// The answer for `route` whenever none from [`PretendVendor::on`] is left.
    pub fn always(&self, route: &str, reply: Reply) {
        self.script.lock().unwrap().always.insert(route.to_owned(), reply);
    }

    /// It takes so many requests at the same time. One more is answered with a 429.
    pub fn at_most(&self, requests: usize) {
        self.places.set(Arc::new(Semaphore::new(requests))).expect("said once");
    }

    async fn answer(&self, method: &Method, uri: &Uri, headers: HeaderMap, body: Bytes) -> Response {
        let place = self.places.get().map(|places| Arc::clone(places).try_acquire_owned());
        if matches!(place, Some(Err(_))) {
            return Response::builder().status(StatusCode::TOO_MANY_REQUESTS).body(Body::empty()).unwrap();
        }
        let route = format!("{method} {}", uri.path());
        let reply = {
            let mut script = self.script.lock().unwrap();
            script.requests.push(Request { line: format!("{method} {uri}"), headers, body: body.to_vec(), at: Instant::now() });
            let once = script.once.get_mut(&route).and_then(VecDeque::pop_front);
            once.or_else(|| script.always.get(&route).cloned()).unwrap_or_else(|| Reply::status(500).body("no answer was scripted"))
        };
        tokio::time::sleep(reply.after).await;
        let mut response = Response::builder().status(StatusCode::from_u16(reply.status).unwrap());
        for (name, value) in &reply.headers {
            response = response.header(*name, value);
        }
        if reply.cut {
            let body = stream::once(async move { Ok(Bytes::from(reply.body)) });
            // The body is on its way before the break.
            let cut = stream::once(async {
                tokio::time::sleep(Duration::from_millis(100)).await;
                Err(std::io::Error::other("cut"))
            });
            return response.body(Body::from_stream(body.chain(cut))).unwrap();
        }
        if reply.endless == 0 {
            return response.body(Body::from(reply.body)).unwrap();
        }
        const PIECE: usize = 64 * 1024;
        let given = Arc::clone(&self.given);
        let pieces = stream::iter((0..reply.endless.div_ceil(PIECE)).map(move |_| {
            given.fetch_add(PIECE, Ordering::Relaxed);
            Ok::<Bytes, std::io::Error>(Bytes::from(vec![b' '; PIECE]))
        }));
        response.body(Body::from_stream(pieces)).unwrap()
    }

    /// Every request so far, in order.
    pub fn requests(&self) -> Vec<Request> {
        self.script.lock().unwrap().requests.clone()
    }

    /// The lines of every request so far: `["POST /v1/files", ...]`.
    pub fn lines(&self) -> Vec<String> {
        self.requests().into_iter().map(|request| request.line).collect()
    }

    /// The only request with this line.
    pub fn one(&self, line: &str) -> Request {
        let mut requests = self.requests();
        requests.retain(|request| request.line == line);
        assert_eq!(requests.len(), 1, "requests {line} among {:?}", self.lines());
        requests.remove(0)
    }

    /// An engine from the registry, turned on ([`patient`]), that sends to this vendor.
    pub fn engine(&self, id: &str) -> Arc<dyn ClipEngine> {
        self.engine_with(id, &patient())
    }

    /// The opt-out is done: the pretend vendor trains on nothing.
    pub fn engine_with(&self, id: &str, settings: &Settings) -> Arc<dyn ClipEngine> {
        self.engine_of(registry::info(id).expect("a registered engine"), KEY, &Settings { opted_out: true, ..settings.clone() })
    }

    /// An engine that need not be in the registry.
    pub fn engine_of(&self, info: &'static Info, key: &str, settings: &Settings) -> Arc<dyn ClipEngine> {
        Arc::new(registry::front_door(info, &Key::new(key), settings, Some(self.host())).expect("the engine is set up"))
    }

    /// The same, and it looks for the copies an earlier run forgot: those that are there for `old`, once in `every`.
    pub fn engine_that_cleans_up(&self, info: &'static Info, old: Duration, every: Duration) -> Arc<dyn ClipEngine> {
        let door = registry::clean_front_door(info, &Key::new(KEY), &patient(), Some(self.host()), Pace { old, every });
        Arc::new(door.expect("the engine is set up"))
    }

    /// A judge from the registry, turned on ([`patient`]), that sends to this vendor.
    pub fn judge(&self, id: &str) -> Arc<dyn Judge> {
        self.judge_of(registry::info(id).expect("a registered judge"), KEY, &patient())
    }

    /// A judge that need not be in the registry.
    pub fn judge_of(&self, info: &'static Info, key: &str, settings: &Settings) -> Arc<dyn Judge> {
        Arc::new(registry::bench(info, &Key::new(key), settings, Some(self.host())).expect("the judge is set up"))
    }

    fn host(&self) -> Host {
        Host::ThisMachine(self.port)
    }

    /// For the command `madad-clip` ([`crate::cli::TEST_PORT`]).
    pub fn port(&self) -> u16 {
        self.port
    }
}

/// One of [`Info::options`], to compare it with what the driver sent.
pub fn option(engine: &str, name: &str) -> &'static str {
    let info = registry::info(engine).expect("a registered engine");
    info.options.iter().find(|(option, _)| *option == name).map(|(_, value)| *value).expect("an option in the engine's row")
}

/// What [`check_engine`] needs to know of a driver.
#[derive(Debug, Clone, Copy)]
pub struct Contract<'a> {
    pub engine: &'a str,
    /// A language it hears, and one it does not.
    pub language: &'a str,
    pub not_heard: &'a str,
    /// The good answers of the requests before the one under test: `("POST /v1/files", r#"{"id": "f1"}"#)`.
    pub before: &'a [(&'a str, &'a str)],
    /// The request under test, and its good answer. A driver with several requests is checked once for each.
    pub route: &'a str,
    pub good: &'a str,
}

/// What [`check_judge`] needs to know of a judge's driver.
#[derive(Debug, Clone, Copy)]
pub struct JudgeContract<'a> {
    pub judge: &'a str,
    pub route: &'a str,
    /// The vendor's whole answer, with the model's JSON inside.
    pub good: &'a str,
}

/// Names with numbers, a day and a price among them, in Arabic, Urdu, Roman Urdu and English. These must never be sent.
pub const NUMBERS: [&str; 11] = [
    "تسعة آلاف ريال", "عشرين بالمية", "۱۵ جنوری", "ڈیڑھ لاکھ", "pandrah hazar", "nine thousand", "15 January", "SAR 9,000", "INV-2041", "Monday", "نصف السعر",
];
/// The names that may be sent.
pub const NAMES: [&str; 2] = ["خالد", "Al Noor Trading"];

/// A word the pretend vendor puts into its error answers. It must not come back in an error.
const HEARD: &str = "secretword";

/// Everything this thread logs at any level, through `tracing` or `log`, for as long as this is there. A test's runtime
/// has one thread, unless the test asks for more.
pub struct Logged {
    lines: Lines,
    _tracing: tracing::subscriber::DefaultGuard,
}

type Lines = Arc<Mutex<Vec<String>>>;

impl fmt::Debug for Logged {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Logged({})", self.lines().len())
    }
}

impl Logged {
    pub fn start() -> Logged {
        static LOG: Once = Once::new();
        LOG.call_once(|| {
            log::set_logger(&ThreadLog).expect("no other logger in a test");
            log::set_max_level(log::LevelFilter::Trace);
        });
        // While there is one collector only, `tracing` asks the thread that reaches a line first whether anybody listens,
        // and keeps a "no" of another test's thread for all. A second one that is never dropped makes it ask them all.
        static ALWAYS: OnceLock<tracing::Dispatch> = OnceLock::new();
        ALWAYS.get_or_init(|| tracing::Dispatch::new(Collector(Lines::default())));
        let lines = Lines::default();
        THREAD_LOG.set(Some(Arc::clone(&lines)));
        Logged { _tracing: tracing::subscriber::set_default(Collector(Arc::clone(&lines))), lines }
    }

    /// Every line so far: where it was written, then its fields.
    pub fn lines(&self) -> Vec<String> {
        self.lines.lock().unwrap().clone()
    }
}

impl Drop for Logged {
    fn drop(&mut self) {
        THREAD_LOG.set(None);
    }
}

thread_local! {
    static THREAD_LOG: RefCell<Option<Lines>> = const { RefCell::new(None) };
}

/// For packages that use `log`, as the HTTP client does.
struct ThreadLog;

impl log::Log for ThreadLog {
    fn enabled(&self, _: &log::Metadata<'_>) -> bool {
        true
    }

    fn log(&self, record: &log::Record<'_>) {
        THREAD_LOG.with_borrow(|lines| {
            if let Some(lines) = lines {
                lines.lock().unwrap().push(format!("{}: {}", record.target(), record.args()));
            }
        });
    }

    fn flush(&self) {}
}

/// For packages that use `tracing`.
struct Collector(Lines);

impl Collector {
    fn keep(&self, from: &str, record: impl FnOnce(&mut Fields)) {
        let mut fields = Fields(format!("{from}:"));
        record(&mut fields);
        self.0.lock().unwrap().push(fields.0);
    }
}

struct Fields(String);

impl Visit for Fields {
    fn record_str(&mut self, field: &Field, value: &str) {
        write!(self.0, " {field}={value}").unwrap();
    }

    fn record_debug(&mut self, field: &Field, value: &dyn fmt::Debug) {
        write!(self.0, " {field}={value:?}").unwrap();
    }
}

impl tracing::Subscriber for Collector {
    fn enabled(&self, _: &tracing::Metadata<'_>) -> bool {
        true
    }

    fn new_span(&self, span: &span::Attributes<'_>) -> span::Id {
        self.keep(span.metadata().target(), |fields| span.record(fields));
        span::Id::from_u64(1)
    }

    fn record(&self, _: &span::Id, values: &span::Record<'_>) {
        self.keep("a span", |fields| values.record(fields));
    }

    fn record_follows_from(&self, _: &span::Id, _: &span::Id) {}

    fn event(&self, event: &tracing::Event<'_>) {
        self.keep(event.metadata().target(), |fields| event.record(fields));
    }

    fn enter(&self, _: &span::Id) {}

    fn exit(&self, _: &span::Id) {}
}

/// What every driver must do, whatever its vendor: turn each failure into its own error, stop at the time limit, read
/// no endless answer, follow no redirect, send nothing when it should not, never send a price or a date as a hint,
/// show the key in one header only, and write no key, heard word or name to a log. Panics with what is wrong.
pub async fn check_engine(contract: &Contract<'_>) {
    check_engine_of(registry::info(contract.engine).expect("a registered engine"), contract).await;
}

/// The same for an engine that need not be in the registry.
pub async fn check_engine_of(info: &'static Info, contract: &Contract<'_>) {
    let logged = Logged::start();
    let check = Check { info, of: Of::Engine(contract) };
    check.failures().await;
    check.nothing_is_sent().await;
    let heard = check.names(contract).await;
    let said = heard.split_whitespace().filter(|word| word.chars().count() > 3);
    check.log(&logged, "engine_heard", said.chain(NAMES).chain(NUMBERS));
}

/// The same for a judge's driver. An answer that is not the vendor's JSON is `BadAnswer`; what the model wrote inside
/// it is read by [`crate::judge`], so a driver hands on any text, an empty one too.
pub async fn check_judge(contract: &JudgeContract<'_>) {
    let logged = Logged::start();
    let check = Check { info: registry::info(contract.judge).expect("a registered judge"), of: Of::Judge(contract) };
    check.failures().await;
    check.nothing_is_sent().await;
    let vendor = check.vendor(Reply::json(contract.good)).await;
    assert_eq!(check.ask(&vendor, &patient()).await, Ok(()), "{}: the good answer", check.id());
    assert_eq!(vendor.requests().len(), 2, "{}: asked twice", check.id());
    check.key(&vendor);
    check.log(&logged, "judge_asked", ["we meet at", QUESTION.a, QUESTION.b]);
}

struct Check<'a> {
    info: &'static Info,
    of: Of<'a>,
}

enum Of<'a> {
    Engine(&'a Contract<'a>),
    Judge(&'a JudgeContract<'a>),
}

/// What [`check_judge`] asks.
const QUESTION: JudgeAsk<'static> = JudgeAsk { language: "en", sentence: "we meet at ___", a: "the office", b: "the hotel" };

/// One try of [`Check::ask_with`].
struct Try<'a> {
    key: &'a str,
    settings: &'a Settings,
    clip: Clip,
    language: &'a str,
    /// Turned off again after it was set up.
    switched_off: bool,
}

impl Check<'_> {
    fn id(&self) -> &str {
        self.info.id
    }

    fn good(&self) -> &str {
        match self.of {
            Of::Engine(contract) => contract.good,
            Of::Judge(contract) => contract.good,
        }
    }

    fn languages(&self) -> (&str, &str) {
        match self.of {
            Of::Engine(contract) => (contract.language, contract.not_heard),
            Of::Judge(_) => (QUESTION.language, "xx"),
        }
    }

    /// No key, no text of an error answer and none of `words` in any line of the log.
    fn log<'w>(&self, logged: &Logged, sure: &str, words: impl IntoIterator<Item = &'w str>) {
        let lines = logged.lines();
        assert!(lines.iter().any(|line| line.contains(sure)), "{}: nothing was logged, so nothing is proven", self.id());
        for secret in [KEY, HEARD].into_iter().chain(words) {
            let line = lines.iter().find(|line| line.contains(secret));
            assert!(line.is_none(), "{}: \"{secret}\" is in the log: {}", self.id(), line.unwrap());
        }
    }

    /// A vendor that gives the good answers of the requests before, and `reply` to the one under test.
    async fn vendor(&self, reply: Reply) -> PretendVendor {
        let vendor = PretendVendor::start().await;
        let route = match self.of {
            Of::Engine(contract) => {
                for (route, good) in contract.before {
                    vendor.on(route, Reply::json(good));
                }
                contract.route
            }
            Of::Judge(contract) => contract.route,
        };
        vendor.always(route, reply);
        vendor
    }

    async fn ask(&self, vendor: &PretendVendor, settings: &Settings) -> Result<(), EngineError> {
        let language = self.languages().0;
        self.ask_with(vendor, Try { key: KEY, settings, clip: clip(1_200), language, switched_off: false }).await
    }

    async fn ask_with(&self, vendor: &PretendVendor, a_try: Try<'_>) -> Result<(), EngineError> {
        let Try { key, settings, clip, language, switched_off } = a_try;
        let shown;
        let result = match self.of {
            Of::Engine(_) => {
                let engine = vendor.engine_of(self.info, key, settings);
                if switched_off {
                    engine.set_enabled(false);
                }
                let heard = engine.hear(&clip, &Ask::new(language, &[])).await;
                shown = format!("{engine:?} {heard:?}");
                heard.map(|_| ())
            }
            Of::Judge(_) => {
                let judge = vendor.judge_of(self.info, key, settings);
                if switched_off {
                    judge.set_enabled(false);
                }
                let ask = JudgeAsk { language, ..QUESTION };
                let verdict = judge.decide(&clip, &ask).await;
                shown = format!("{judge:?} {verdict:?}");
                verdict.map(|_| ())
            }
        };
        let shown = format!("{shown} {}", result.err().map(|error| error.to_string()).unwrap_or_default());
        for secret in [HEARD, KEY, "127.0.0.1"] {
            assert!(!shown.contains(secret), "{}: {secret} is in {shown}", self.id());
        }
        result
    }

    async fn failures(&self) {
        self.statuses().await;
        self.redirects().await;
        self.time_limit().await;
        self.broken_answers().await;
        self.endless_answers().await;
        self.no_connection().await;
    }

    async fn fails_with(&self, reply: Reply, error: EngineError, why: &str) {
        let vendor = self.vendor(reply).await;
        assert_eq!(self.ask(&vendor, &patient()).await, Err(error), "{}: {why}", self.id());
    }

    async fn statuses(&self) {
        let body = format!(r#"{{"error": "{HEARD}", "key": "{KEY}"}}"#);
        let refuse = |status: u16| Reply::status(status).body(&body);
        for (status, error) in [
            (400, EngineError::Refused(400)),
            (401, EngineError::Auth),
            (402, EngineError::Refused(402)),
            (403, EngineError::Auth),
            (413, EngineError::TooLarge),
            (429, EngineError::RateLimited { retry_after: None }),
            (500, EngineError::Refused(500)),
            (503, EngineError::Refused(503)),
        ] {
            self.fails_with(refuse(status), error, &format!("the vendor answers {status}")).await;
        }
        let wait = EngineError::RateLimited { retry_after: Some(Duration::from_secs(7)) };
        self.fails_with(refuse(429).with("retry-after", "7"), wait, "a busy vendor that names a wait").await;
    }

    async fn redirects(&self) {
        for status in [301, 302, 307, 308] {
            let vendor = self.vendor(Reply::status(status).with("location", "/elsewhere")).await;
            assert_eq!(self.ask(&vendor, &patient()).await, Err(EngineError::Refused(status)), "{}: a redirect", self.id());
            assert!(vendor.lines().iter().all(|line| !line.contains("elsewhere")), "{}: a redirect was followed", self.id());
        }
    }

    async fn time_limit(&self) {
        let vendor = self.vendor(Reply::json(self.good()).after(Duration::from_secs(20))).await;
        let started = Instant::now();
        let limited = Settings { timeout_ms: Some(300), ..patient() };
        assert_eq!(self.ask(&vendor, &limited).await, Err(EngineError::Timeout), "{}", self.id());
        assert!(started.elapsed() < Duration::from_secs(10), "{}: the caller waited too long", self.id());
    }

    async fn broken_answers(&self) {
        let good = self.good().trim();
        let half: String = good.chars().take(good.chars().count() / 2).collect();
        for body in [half.as_str(), "", "[]", "{}", "null", "\"text\"", "<html>busy</html>"] {
            self.fails_with(Reply::json(body), EngineError::BadAnswer, "an answer that is not the vendor's JSON").await;
        }
        self.fails_with(Reply::json(good).cut(), EngineError::Network, "a connection that breaks in the answer").await;
    }

    async fn endless_answers(&self) {
        const HUGE: usize = 50 * 1024 * 1024;
        let vendor = self.vendor(Reply::endless(HUGE)).await;
        assert_eq!(self.ask(&vendor, &patient()).await, Err(EngineError::TooLarge), "{}", self.id());
        assert!(vendor.given.load(Ordering::Relaxed) < HUGE, "{}: the whole answer was read", self.id());
        // The length told first.
        self.fails_with(Reply::json(&" ".repeat(3 * 1024 * 1024)), EngineError::TooLarge, "a large answer").await;
    }

    async fn no_connection(&self) {
        assert_eq!(self.ask(&PretendVendor::nobody(), &patient()).await, Err(EngineError::Network), "{}", self.id());
    }

    async fn nothing_is_sent(&self) {
        let vendor = self.vendor(Reply::json(self.good())).await;
        let (language, not_heard) = self.languages();
        let (on, off) = (patient(), Settings { enabled: false, ..patient() });
        let usual = || Try { key: KEY, settings: &on, clip: clip(1_200), language, switched_off: false };
        for (a_try, error) in [
            (Try { language: not_heard, ..usual() }, EngineError::Unsupported),
            (Try { clip: clip(0), ..usual() }, EngineError::TooShort),
            (Try { clip: clip(self.info.min_ms.saturating_sub(1)), ..usual() }, EngineError::TooShort),
            (Try { key: " ", ..usual() }, EngineError::Auth),
            (Try { settings: &off, ..usual() }, EngineError::Off),
            (Try { switched_off: true, ..usual() }, EngineError::Off),
        ] {
            assert_eq!(self.ask_with(&vendor, a_try).await, Err(error), "{}", self.id());
        }
        assert_eq!(vendor.lines(), Vec::<String>::new(), "{}: something was sent", self.id());
    }

    /// The names that go out, for an engine. Of the requests up to the one under test: a later one may carry them. Gives
    /// back what it heard.
    async fn names(&self, contract: &Contract<'_>) -> String {
        let vendor = self.vendor(Reply::json(contract.good)).await;
        let given = terms(&[&NUMBERS[..], &NAMES[..]].concat());
        let engine = vendor.engine_of(self.info, KEY, &patient());
        let heard = engine.hear(&clip(1_200), &Ask::new(contract.language, &given)).await;
        self.key(&vendor);
        let requests = vendor.requests();
        for request in &requests {
            for number in NUMBERS {
                assert!(!holds(&request.body, number) && !request.line.contains(number), "{} holds {number}", request.line);
            }
        }
        if let Ok(heard) = &heard {
            let sent = NAMES.iter().filter(|name| requests.iter().any(|request| holds(&request.body, name))).count();
            let takes_names = self.info.terms.max_terms > 0;
            assert_eq!(sent, if takes_names { NAMES.len() } else { 0 }, "{}: names sent", self.id());
            assert_eq!(heard.terms_dropped, given.len() - sent, "{}: names dropped", self.id());
        }
        heard.map(|heard| heard.text).unwrap_or_default()
    }

    /// The key is in the vendor's own header of every request, and nowhere else.
    fn key(&self, vendor: &PretendVendor) {
        let requests = vendor.requests();
        assert!(!requests.is_empty(), "{}: nothing was sent", self.id());
        for request in &requests {
            let line = &request.line;
            assert!(!holds(&request.body, KEY) && !line.contains(KEY), "{line}: the key belongs in a header");
            let with_key = request.headers.values().filter(|value| holds(value.as_bytes(), KEY)).count();
            assert_eq!(with_key, 1, "{line}: the key belongs in one header");
            assert!(request.header(self.info.auth.header).ends_with(KEY), "{line}");
        }
    }
}

/// An engine from the registry that sends to another program on this machine, such as `tools/madad-pretend-engines`.
pub fn engine_at(port: u16, id: &str, settings: &Settings) -> Arc<dyn ClipEngine> {
    PretendVendor::at(port).engine_with(id, settings)
}

/// The same for a judge.
pub fn judge_at(port: u16, id: &str, settings: &Settings) -> Arc<dyn Judge> {
    PretendVendor::at(port).judge_of(registry::info(id).expect("a registered judge"), KEY, settings)
}
