//! The gate between the relay and the real Claude, for `real_answers.rs`. The relay asks as it always does; the gate stands where
//! Claude's address is.
//!
//! - It writes another model into the question, so that models can be compared, and changes nothing else but what that model
//!   refuses ([`Claude::asks`]).
//! - **Every answer is paid once.** It is kept in a file, whole, with how long it took. The same question gets it from there, also
//!   in the next run, and two that ask at the same moment wait for one answer. When the relay stops waiting, the gate does not.
//! - **It stops itself.** Before a question leaves, the highest price it can have is set aside. What all answers of the file have
//!   cost together never goes over the limit. A wrong key, no credit, or a question that the company refuses ends everything.
//! - **It is slow on purpose** ([`Pace`]): our customers use the same account.
//! - The key is in the header of a question and nowhere else. A question with a private number of our user never leaves.
#![allow(dead_code, reason = "each test file uses its own part")]

use std::collections::{HashMap, VecDeque};
use std::fmt;
use std::fs::{File, OpenOptions};
use std::io::{Read, Write};
use std::path::Path;
use std::sync::atomic::{AtomicBool, AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::budget::cost_micros;
use assist_relay::config::{ModelSpec, RelayConfig};
use assist_relay::provider::{Usage, http};
use assist_relay::text::upper_tokens;
use axum::extract::State as Of;
use axum::http::{HeaderMap, StatusCode};
use axum::response::{IntoResponse, Response};
use reqwest::header::{CONTENT_TYPE, HeaderValue};
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use tokio::sync::OnceCell;
use tokio::time::{Instant, sleep, sleep_until, timeout};

use crate::checks::{KEY, block, listen};
use crate::phone::digits;

// ---- the models

/// A model as it is asked here.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Claude {
    /// How it is called on the command line and in the tables.
    pub name: &'static str,
    pub model: &'static str,
    pub is_fast: bool,
}

const fn claude(name: &'static str, model: &'static str, is_fast: bool) -> Claude {
    Claude { name, model, is_fast }
}

pub const HAIKU: Claude = claude("haiku-5.5", "claude-haiku-5-5", false);
/// The same with a little thinking: it thinks when nobody says a word about it, and the relay asks for the lowest effort.
pub const HAIKU_THINKS: Claude = claude("haiku-5.5-thinks", "claude-haiku-5-5", false);
pub const SONNET: Claude = claude("sonnet-5.6", "claude-sonnet-5-6", false);
pub const OPUS: Claude = claude("opus-5.6", "claude-opus-5-6", false);
/// What the relay asks for a sentence today (`checks/say.rs`).
pub const TODAY: Claude = claude("opus-5.5-fast", "claude-opus-5-5", true);
/// What the relay asks when it looks something up (`checks/web.rs`).
pub const LOOKS_UP: Claude = claude("opus-5.5", "claude-opus-5-5", false);
pub const ALL: [Claude; 6] = [HAIKU, HAIKU_THINKS, SONNET, OPUS, TODAY, LOOKS_UP];
/// For a first look without thinking.
const ROOM_OF_HAIKU: u32 = 300;

impl Claude {
    pub fn named(name: &str) -> Option<Claude> {
        ALL.into_iter().find(|claude| claude.name == name)
    }

    /// The question of the relay, for this model. Only Haiku can be asked not to think, and then it needs less room; the others
    /// refuse the word (400).
    pub fn asks(self, body: &mut Value) {
        body["model"] = json!(self.model);
        let fields = body.as_object_mut().expect("a question");
        fields.remove("speed");
        if self.is_fast {
            fields.insert("speed".into(), json!("fast"));
        }
        if self == HAIKU {
            fields.insert("thinking".into(), json!({"type": "disabled"}));
        }
        if fields.get("output_config").is_some_and(|how| how.get("format").is_some()) {
            // An answer is found by the letters of its question: the order is that of the paid run of 26 December 2026.
            let order: &[&str] = if self == HAIKU {
                fields.insert("max_tokens".into(), json!(ROOM_OF_HAIKU));
                &["model", "thinking", "output_config", "system", "messages", "max_tokens"]
            } else {
                &["model", "max_tokens", "output_config", "system", "messages"]
            };
            assert_eq!(order.len(), fields.len(), "every field goes");
            *fields = order.iter().map(|name| ((*name).to_owned(), fields[*name].take())).collect();
        }
    }

    /// The relay's own list. Opus 5.6 is not in it and costs the same as Opus 5.5 in its usual way: $4 and $20, $5 into the cache,
    /// $0.20 out of it (the company's price list, read on 26 December 2026).
    pub fn price(self) -> ModelSpec {
        let config = RelayConfig::built_in();
        let mut spec = config.model(if self.model == OPUS.model { TODAY.model } else { self.model }).expect("a price").clone();
        if self.is_fast {
            (spec.price, spec.long_context) = (spec.fast.expect("a price of the fast way"), None);
        }
        spec
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
pub enum Step {
    FirstLook,
    Sentence,
    /// A strong model reads a sentence and does not know who wrote it.
    Judge,
    /// "What did I miss?"
    Missed,
    /// A question to the web.
    Web,
}

impl Step {
    const EVERY: [Step; 5] = [Step::FirstLook, Step::Sentence, Step::Judge, Step::Missed, Step::Web];

    pub fn name(self) -> &'static str {
        match self {
            Step::FirstLook => "first_look",
            Step::Sentence => "sentence",
            Step::Judge => "judge",
            Step::Missed => "missed",
            Step::Web => "web",
        }
    }
}

// ---- the money and the pace

/// In millionths of a US dollar.
pub struct Purse {
    most: u64,
    /// What was paid, and what is set aside for the questions on their way.
    used: Mutex<(u64, u64)>,
}

impl Purse {
    fn hold(&self, price: u64) -> bool {
        let mut used = self.used.lock().unwrap();
        let fits = used.0 + used.1 + price <= self.most;
        if fits {
            used.1 += price;
        }
        fits
    }

    fn pays(&self, held: u64, price: u64) {
        let mut used = self.used.lock().unwrap();
        (used.0, used.1) = (used.0 + price, used.1 - held);
    }

    pub fn paid(&self) -> u64 {
        self.used.lock().unwrap().0
    }
}

/// How much may leave in a minute, for all questions together: a fifth of what the company allows us (26 December 2026), because
/// the calls of our customers come from the same account.
#[derive(Debug, Clone, Copy)]
pub struct Limits {
    pub questions: usize,
    pub tokens_in: u64,
    pub tokens_out: u64,
}

pub const A_FIFTH: Limits = Limits { questions: 800, tokens_in: 400_000, tokens_out: 80_000 };
const A_MINUTE: Duration = Duration::from_secs(60);

pub struct Pace {
    limits: Limits,
    /// When it left, its number, and its tokens: first the most it can have, then what it had.
    left: Mutex<VecDeque<(Instant, u64, u64, u64)>>,
    next: AtomicU64,
}

impl Pace {
    pub fn new(limits: Limits) -> Pace {
        Pace { limits, left: Mutex::default(), next: AtomicU64::new(0) }
    }

    fn may(&self, tokens_in: u64, tokens_out: u64) -> Option<u64> {
        let mut left = self.left.lock().unwrap();
        while left.front().is_some_and(|(at, ..)| at.elapsed() >= A_MINUTE) {
            left.pop_front();
        }
        let sum = |of: fn(&(Instant, u64, u64, u64)) -> u64| left.iter().map(of).sum::<u64>();
        let fits = left.len() < self.limits.questions && sum(|one| one.2) + tokens_in <= self.limits.tokens_in && sum(|one| one.3) + tokens_out <= self.limits.tokens_out;
        fits.then(|| {
            let id = self.next.fetch_add(1, Ordering::SeqCst);
            left.push_back((Instant::now(), id, tokens_in, tokens_out));
            id
        })
    }

    pub async fn turn(&self, tokens_in: u64, tokens_out: u64) -> u64 {
        loop {
            if let Some(id) = self.may(tokens_in, tokens_out) {
                return id;
            }
            sleep(Duration::from_millis(100)).await;
        }
    }

    pub fn had(&self, id: u64, tokens_in: u64, tokens_out: u64) {
        if let Some(one) = self.left.lock().unwrap().iter_mut().find(|one| one.1 == id) {
            (one.2, one.3) = (tokens_in, tokens_out);
        }
    }
}

// ---- the answers that are kept

/// An answer of the company as it came.
#[derive(Clone)]
pub struct Saved {
    /// The hash of the question.
    pub asked: String,
    pub step: Step,
    /// [`Claude::name`]
    pub by: String,
    pub ms: u64,
    /// The first letter of a sentence.
    pub first_ms: Option<u64>,
    /// JSON, or the stream as text.
    pub answer: String,
    pub is_stream: bool,
    pub used: Usage,
    pub micro_usd: u64,
}

/// The words of an answer are not printed by accident.
impl fmt::Debug for Saved {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Saved").field("step", &self.step).field("by", &self.by).field("ms", &self.ms).field("micro_usd", &self.micro_usd).finish_non_exhaustive()
    }
}

/// The events of a stream.
fn events(stream: &str) -> impl Iterator<Item = Value> + '_ {
    stream.lines().filter_map(|line| line.strip_prefix("data:")).filter_map(|data| serde_json::from_str(data.trim()).ok())
}

impl Saved {
    /// What it wrote, when it came to its end by itself.
    pub fn text(&self) -> Option<String> {
        if !self.is_stream {
            let answer: Value = serde_json::from_str(&self.answer).ok()?;
            let text = || answer["content"].as_array().into_iter().flatten().filter_map(|block| block["text"].as_str()).collect();
            return (answer["stop_reason"] == "end_turn").then(text);
        }
        let mut text = String::new();
        let mut is_whole = false;
        for event in events(&self.answer) {
            text.push_str(event["delta"]["text"].as_str().or(event["content_block"]["text"].as_str()).unwrap_or_default());
            is_whole |= event["delta"]["stop_reason"] == "end_turn";
        }
        is_whole.then_some(text)
    }

    /// What it costs in the middle of a long call: the file is in the company's memory already. In the short calls of the table
    /// nearly every question pays for writing it there.
    pub fn micro_usd_when_warm(&self) -> u64 {
        let used = Usage { cached_input_tokens: self.used.cached_input_tokens + self.used.cache_write_tokens, cache_write_tokens: 0, ..self.used };
        Claude::named(&self.by).map_or(self.micro_usd, |by| cost_micros(&by.price(), &used))
    }

    /// Each row can be read by `php artisan echoledger:call-costs` too.
    fn row(&self, call: &str) -> Value {
        let answer = if self.is_stream { json!(self.answer) } else { serde_json::from_str(&self.answer).unwrap_or(Value::Null) };
        let mut row = json!({"call": call, "step": self.step.name(), "model": self.by, "ms": self.ms, "asked": self.asked, "micro_usd": self.micro_usd, "answer": answer});
        if let Some(claude) = Claude::named(&self.by) {
            row["model"] = json!(claude.model);
            row["speed"] = json!(if claude.is_fast { "fast" } else { "standard" });
        }
        if let Some(first_ms) = self.first_ms {
            row["first_ms"] = json!(first_ms);
        }
        row
    }

    fn read(row: &Value) -> Option<Saved> {
        let step = Step::EVERY.into_iter().find(|step| row["step"] == step.name())?;
        let by = ALL.into_iter().find(|claude| row["model"] == claude.model && claude.is_fast == (row["speed"] == "fast"))?;
        let is_stream = row["answer"].is_string();
        let answer = row["answer"].as_str().map_or_else(|| row["answer"].to_string(), str::to_owned);
        let used = used(&answer, is_stream)?;
        Some(Saved { asked: row["asked"].as_str()?.into(), step, by: by.name.into(), ms: row["ms"].as_u64()?, first_ms: row["first_ms"].as_u64(), answer, is_stream, used, micro_usd: row["micro_usd"].as_u64()? })
    }
}

/// What the company says it has read and written. The newest word of a stream counts.
fn used(answer: &str, is_stream: bool) -> Option<Usage> {
    let words: Vec<Value> = if is_stream { events(answer).map(|event| if event["usage"].is_object() { event["usage"].clone() } else { event["message"]["usage"].clone() }).collect() } else { vec![serde_json::from_str::<Value>(answer).ok()?["usage"].clone()] };
    let of = |name: &str| words.iter().rev().find_map(|usage| usage[name].as_u64()).map(|count| u32::try_from(count).unwrap_or(u32::MAX));
    Some(Usage {
        input_tokens: of("input_tokens")?,
        cached_input_tokens: of("cache_read_input_tokens").unwrap_or(0),
        cache_write_tokens: of("cache_creation_input_tokens").unwrap_or(0),
        cache_write_hour_tokens: 0,
        output_tokens: of("output_tokens")?,
    })
}

/// What one search costs beside the words that are read and written: 10 US dollars for 1,000 of them.
const A_SEARCH: u64 = 10_000;
/// A question that searches once brings pages, and they are read and paid like the question itself. The relay sets so much aside
/// (`MOST_READ` in `checks/web.rs`).
const MOST_READ: u32 = 25_000;

/// The searches that the company counted.
pub fn searches(answer: &str) -> u64 {
    serde_json::from_str::<Value>(answer).ok().and_then(|answer| answer["usage"]["server_tool_use"]["web_search_requests"].as_u64()).unwrap_or(0)
}

// ---- the gate

/// A question that got no answer.
#[derive(Debug)]
struct Fault {
    why: String,
    /// The company took nothing on, so it costs nothing.
    is_free: bool,
    /// Asking again would be the same.
    is_final: bool,
    wait: Option<Duration>,
}

type Cell = Arc<OnceCell<Arc<Saved>>>;

pub struct Gate {
    url: String,
    key: HeaderValue,
    http: reqwest::Client,
    pub purse: Purse,
    pace: Pace,
    known: Mutex<HashMap<String, Cell>>,
    file: Mutex<File>,
    /// Notes of what is on its way.
    away: Mutex<std::fs::File>,
    /// Why nothing is asked any more.
    over: Mutex<Option<String>>,
    /// Questions that left.
    pub sent: AtomicUsize,
}

impl fmt::Debug for Gate {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Gate").field("sent", &self.sent).field("over", &self.over).finish_non_exhaustive()
    }
}

/// So often one question is asked, when the company is busy or the line breaks.
const TRIES: u32 = 6;
/// Nobody waits longer for one answer.
const AT_MOST: Duration = Duration::from_secs(90);

/// The file beside the answers with the questions that left, and the rows of those that never came back.
fn on_their_way(file: &Path) -> std::io::Result<(std::fs::File, Vec<Value>)> {
    let mut away = OpenOptions::new().read(true).append(true).create(true).open(file.with_extension("away"))?;
    let mut notes = String::new();
    away.read_to_string(&mut notes)?;
    let mut lost: Vec<(Value, Value)> = Vec::new();
    for note in notes.lines().filter_map(|note| serde_json::from_str::<Value>(note).ok()) {
        if note["back"].is_null() {
            lost.push((note["number"].clone(), note["row"].clone()));
        } else {
            lost.retain(|(number, _)| *number != note["back"]);
        }
    }
    Ok((away, lost.into_iter().map(|(_, row)| row).collect()))
}

impl Gate {
    /// `file`: the answers so far. Only one program at a time may write in it. `most`: what everything in it may have cost. Without a
    /// key only what is in the file is given.
    pub fn open(base: &str, key: &str, file: &Path, most: u64, limits: Limits) -> Result<Arc<Gate>, String> {
        let mut key = HeaderValue::from_str(key.trim()).map_err(|_| "this is no key")?;
        key.set_sensitive(true);
        let key_is_empty = key.is_empty();
        let mut answers = OpenOptions::new().read(true).append(true).create(true).open(file).map_err(|error| format!("the file of the answers: {error}"))?;
        answers.try_lock().map_err(|_| "another run writes in this file of answers")?;
        let mut rows = String::new();
        answers.read_to_string(&mut rows).map_err(|error| format!("the file of the answers: {error}"))?;
        if !rows.is_empty() && !rows.ends_with('\n') {
            // The last run ended in the middle of a row. That one is asked again.
            answers.write_all(b"\n").map_err(|error| error.to_string())?;
        }
        let mut rows: Vec<Value> = rows.lines().filter_map(|row| serde_json::from_str(row).ok()).collect();
        let (away, lost) = on_their_way(file).map_err(|error| format!("the file of the questions on their way: {error}"))?;
        for row in lost {
            // The last run was killed while this one was away: nobody knows what it cost, so it counts as much as it can have been.
            answers.write_all(format!("{row}\n").as_bytes()).map_err(|error| error.to_string())?;
            rows.push(row);
        }
        away.set_len(0).map_err(|error| error.to_string())?;
        let paid = rows.iter().filter_map(|row| row["micro_usd"].as_u64()).sum();
        let known = rows.iter().filter_map(Saved::read).map(|saved| (saved.asked.clone(), Arc::new(OnceCell::new_with(Some(Arc::new(saved)))))).collect();
        Ok(Arc::new(Gate {
            url: format!("{}/v1/messages", base.trim_end_matches('/')),
            key,
            http: http::client(),
            purse: Purse { most, used: Mutex::new((paid, 0)) },
            pace: Pace::new(limits),
            known: Mutex::new(known),
            file: Mutex::new(answers),
            away: Mutex::new(away),
            over: Mutex::new(key_is_empty.then(|| "there is no key: only what is in the file".to_owned())),
            sent: AtomicUsize::new(0),
        }))
    }

    pub fn over(&self) -> Option<String> {
        self.over.lock().unwrap().clone()
    }

    pub fn stop(&self, why: &str) {
        self.over.lock().unwrap().get_or_insert_with(|| why.to_owned());
    }

    /// Nothing is asked any more, and another run may write in the file. The lanes of this one still hold it.
    pub fn close(&self) {
        self.stop("this run is over");
        let _ = self.file.lock().unwrap().unlock();
    }

    /// The answer, and whether it was there already. `Err`: nothing is asked any more ([`Gate::over`]).
    pub async fn ask(self: &Arc<Self>, step: Step, by: Claude, call: &str, words: &HeaderMap, body: &Value) -> (Result<Arc<Saved>, ()>, bool) {
        self.ask_anew(0, step, by, call, words, body).await
    }

    /// The same question once more, for the time `again`: a model does not answer every time the same. Each time is paid once.
    pub async fn ask_anew(self: &Arc<Self>, again: usize, step: Step, by: Claude, call: &str, words: &HeaderMap, body: &Value) -> (Result<Arc<Saved>, ()>, bool) {
        let text = body.to_string();
        let name = if again == 0 { text.clone() } else { format!("{text}\n{again}") };
        let asked: String = Sha256::digest(&name).iter().map(|byte| format!("{byte:02x}")).collect();
        let cell: Cell = self.known.lock().unwrap().entry(asked.clone()).or_default().clone();
        if let Some(saved) = cell.get() {
            return (Ok(saved.clone()), true);
        }
        let (gate, call, words) = (self.clone(), call.to_owned(), words.clone());
        // It is paid, so it is waited for, whoever has gone.
        let asking = tokio::spawn(async move { cell.get_or_try_init(|| gate.really(step, by, &call, &words, text, asked)).await.cloned() });
        (asking.await.unwrap_or(Err(())), false)
    }

    async fn really(&self, step: Step, by: Claude, call: &str, words: &HeaderMap, body: String, asked: String) -> Result<Arc<Saved>, ()> {
        let spec = by.price();
        let most_out = serde_json::from_str::<Value>(&body).ok().and_then(|body| body["max_tokens"].as_u64()).and_then(|most| u32::try_from(most).ok()).expect("every question has its end");
        let looks_up = step == Step::Web;
        let most_in = upper_tokens(&body) + if looks_up { MOST_READ } else { 0 };
        let most = cost_micros(&spec, &Usage { cache_write_tokens: most_in, output_tokens: most_out, ..Usage::default() }) + if looks_up { A_SEARCH } else { 0 };
        for again in 0..TRIES {
            let turn = self.pace.turn(u64::from(most_in), u64::from(most_out)).await;
            if self.over().is_some() {
                return Err(());
            }
            if !self.purse.hold(most) {
                self.stop("the highest cost is reached");
                return Err(());
            }
            let number = self.sent.fetch_add(1, Ordering::SeqCst);
            let broken = json!({"call": call, "step": step.name(), "model": by.model, "ms": 0, "asked": asked, "micro_usd": most, "answer": {"error": "broken"}});
            if !self.note(&json!({"number": number, "row": broken})) {
                self.purse.pays(most, 0);
                return Err(());
            }
            let fault = match timeout(AT_MOST, self.send(words, &body)).await {
                Ok(Ok((answer, is_stream, ms, first_ms, used))) => {
                    let micro_usd = cost_micros(&spec, &used) + searches(&answer) * A_SEARCH;
                    self.purse.pays(most, micro_usd);
                    self.pace.had(turn, u64::from(used.prompt_tokens()), u64::from(used.output_tokens));
                    let saved = Saved { asked, step, by: by.name.into(), ms, first_ms, answer, is_stream, used, micro_usd };
                    self.write(&saved.row(call));
                    self.note(&json!({"back": number}));
                    return Ok(Arc::new(saved));
                }
                Ok(Err(fault)) => fault,
                Err(_) => Fault { why: "it never answered".into(), is_free: false, is_final: false, wait: None },
            };
            self.purse.pays(most, if fault.is_free { 0 } else { most });
            if fault.is_free {
                self.pace.had(turn, 0, 0);
            } else {
                // Nobody knows what it cost: it counts as much as it can have been, also in the next run.
                self.write(&broken);
            }
            self.note(&json!({"back": number}));
            if fault.is_final {
                self.stop(&fault.why);
                return Err(());
            }
            sleep(fault.wait.unwrap_or(Duration::from_secs(1 << again)).min(A_MINUTE)).await;
            if again + 1 == TRIES {
                self.stop(&format!("no answer after {TRIES} times: {}", fault.why));
            }
        }
        Err(())
    }

    /// Before a question leaves and after its answer is kept: a run that is killed in between is seen by the next one.
    fn note(&self, what: &Value) -> bool {
        let is_noted = self.away.lock().unwrap().write_all(format!("{what}\n").as_bytes()).is_ok();
        if !is_noted {
            self.stop("the file of the questions on their way cannot be written");
        }
        is_noted
    }

    fn write(&self, row: &Value) {
        let mut file = self.file.lock().unwrap();
        // An answer that nobody can keep would be paid again.
        if file.write_all(format!("{row}\n").as_bytes()).and_then(|()| file.flush()).is_err() {
            self.stop("the file of the answers cannot be written");
        }
    }

    async fn send(&self, words: &HeaderMap, body: &str) -> Result<(String, bool, u64, Option<u64>, Usage), Fault> {
        let broken = |error: &reqwest::Error| Fault { why: "the line broke".into(), is_free: error.is_connect(), is_final: false, wait: None };
        let mut post = self.http.post(&self.url).header("x-api-key", self.key.clone()).header(CONTENT_TYPE, "application/json");
        for name in ["anthropic-version", "anthropic-beta"] {
            if let Some(word) = words.get(name) {
                post = post.header(name, word.clone());
            }
        }
        let began = Instant::now();
        let ms = || u64::try_from(began.elapsed().as_millis()).unwrap_or(u64::MAX);
        let mut response = post.body(body.to_owned()).send().await.map_err(|error| broken(&error))?;
        let (status, headers) = (response.status(), response.headers().clone());
        let is_stream = headers.get(CONTENT_TYPE).and_then(|kind| kind.to_str().ok()).is_some_and(|kind| kind.starts_with("text/event-stream"));
        let (mut bytes, mut first_ms) = (Vec::new(), None);
        while let Some(part) = response.chunk().await.map_err(|error| broken(&error))? {
            bytes.extend_from_slice(&part);
            if first_ms.is_none() && is_stream && bytes.windows(10).any(|word| word == b"text_delta") {
                first_ms = Some(ms());
            }
        }
        let ms = ms();
        let answer = String::from_utf8_lossy(&bytes).into_owned();
        if !status.is_success() {
            return Err(self.refused(status.as_u16(), &headers, &answer));
        }
        let is_whole = !is_stream || events(&answer).any(|event| event["type"] == "message_stop");
        match used(&answer, is_stream).filter(|_| is_whole) {
            Some(used) => Ok((answer, is_stream, ms, first_ms, used)),
            None => Err(Fault { why: "the answer broke off".into(), is_free: false, is_final: false, wait: None }),
        }
    }

    /// The company's own word for it, without the key, in case it repeats what it got.
    fn refused(&self, status: u16, headers: &reqwest::header::HeaderMap, answer: &str) -> Fault {
        let answer: Value = serde_json::from_str(answer).unwrap_or_default();
        let word = |name: &str| answer["error"][name].as_str().unwrap_or_default().replace(self.key.to_str().unwrap_or("\0"), "(key)");
        let (kind, message) = (word("type"), word("message"));
        let is_poor = status == 402 || message.to_lowercase().contains("credit balance");
        let why = if is_poor { format!("THE CREDIT IS TOO LOW, the owner has to know now ({status} {kind})") } else { format!("{status} {kind}: {message}") };
        let is_busy = matches!(status, 408 | 409 | 429 | 500..);
        let wait = headers.get("retry-after").and_then(|wait| wait.to_str().ok()?.parse().ok()).map(Duration::from_secs);
        Fault { why, is_free: status < 500 || status == 529, is_final: is_poor || !is_busy, wait }
    }
}

// ---- the place where one call after the other is played

/// Who takes the first look at a line.
#[derive(Clone)]
pub enum Looks {
    By(Claude),
    /// The same without [`WHEN_NOT_SURE`].
    Dares(Claude),
    /// The right answer is known: nobody is asked. So every model gets the same cards to write a sentence for.
    Right(Arc<dyn Fn(&Value) -> Value + Send + Sync>),
}

/// The words of the question that let a model say nothing.
const WHEN_NOT_SURE: &str = "When you are not sure, take none or other, or leave the fact out. To say less is always allowed. A wrong pointer is worse than none.\n\n";

/// Takes them out, so that a run can show what they cost and what they save.
fn without_when_not_sure(body: &mut Value) {
    let text = body["system"][0]["text"].as_str().expect("an instruction");
    let (before, after) = text.split_once(WHEN_NOT_SURE).expect("the question has these words");
    body["system"][0]["text"] = json!(format!("{before}{after}"));
}

#[derive(Clone)]
struct Now {
    call: String,
    look: Looks,
    /// `None`: this relay asks for no sentence.
    say: Option<Claude>,
    /// An answer takes as long as it really took.
    is_live: bool,
    /// The numbers that no question may hold.
    private: Vec<String>,
    /// Whatever is asked, this is the answer.
    exactly: Option<Arc<Saved>>,
}

/// The address of Claude for the relay of one call.
pub struct Lane {
    pub gate: Arc<Gate>,
    now: Mutex<Now>,
    open: AtomicUsize,
    begun: AtomicUsize,
    last: Mutex<Instant>,
    anew: AtomicUsize,
    failed: AtomicUsize,
    got: Mutex<Vec<(Arc<Saved>, Value)>>,
}

struct Open(Arc<Lane>);

impl Drop for Open {
    fn drop(&mut self) {
        *self.0.last.lock().unwrap() = Instant::now();
        self.0.open.fetch_sub(1, Ordering::SeqCst);
    }
}

impl Lane {
    /// The lane and its address.
    pub async fn new(gate: &Arc<Gate>) -> (Arc<Lane>, String) {
        let now = Now { call: String::new(), look: Looks::By(HAIKU), say: None, is_live: false, private: Vec::new(), exactly: None };
        let lane = Arc::new(Lane { gate: gate.clone(), now: Mutex::new(now), open: AtomicUsize::new(0), begun: AtomicUsize::new(0), last: Mutex::new(Instant::now()), anew: AtomicUsize::new(0), failed: AtomicUsize::new(0), got: Mutex::default() });
        let base = listen(axum::Router::new().route("/v1/messages", axum::routing::post(pass)).with_state(lane.clone())).await;
        (lane, base)
    }

    /// The next call begins.
    pub fn begins(&self, call: &str, look: Looks, say: Option<Claude>, is_live: bool, private: &[u32]) {
        let private = private.iter().map(ToString::to_string).collect();
        *self.now.lock().unwrap() = Now { call: call.into(), look, say, is_live, private, exactly: None };
        self.anew.store(0, Ordering::SeqCst);
        self.failed.store(0, Ordering::SeqCst);
        self.got.lock().unwrap().clear();
    }

    pub fn says_exactly(&self, saved: &Arc<Saved>) {
        self.now.lock().unwrap().exactly = Some(saved.clone());
    }

    /// Questions of this call whose answer was not in the file, also those whose answer the relay did not wait for.
    pub fn anew(&self) -> usize {
        self.anew.load(Ordering::SeqCst)
    }

    /// Everything the relay has asked here so far.
    pub fn begun(&self) -> usize {
        self.begun.load(Ordering::SeqCst)
    }

    pub fn has_sentences(&self) -> bool {
        self.now.lock().unwrap().say.is_some()
    }

    /// Questions of this call that will never have an answer.
    pub fn failed(&self) -> usize {
        self.failed.load(Ordering::SeqCst)
    }

    /// Nobody asks, and nobody has asked for so long.
    pub fn is_quiet(&self, long: Duration) -> bool {
        self.open.load(Ordering::SeqCst) == 0 && self.last.lock().unwrap().elapsed() >= long
    }

    /// The answers that the relay got in this call, each with the block `<call>` of its question.
    pub fn got(&self) -> Vec<(Arc<Saved>, Value)> {
        self.got.lock().unwrap().clone()
    }
}

async fn pass(Of(lane): Of<Arc<Lane>>, headers: HeaderMap, body: String) -> Response {
    lane.open.fetch_add(1, Ordering::SeqCst);
    lane.begun.fetch_add(1, Ordering::SeqCst);
    let _open = Open(lane.clone());
    let began = Instant::now();
    let down = || StatusCode::from_u16(529).expect("a status").into_response();
    if headers.get("x-api-key").is_none_or(|key| key != KEY) {
        return StatusCode::UNAUTHORIZED.into_response();
    }
    let now = lane.now.lock().unwrap().clone();
    let mut body: Value = serde_json::from_str(&body).expect("JSON");
    let about = block(&body, 1, "call");
    let said = digits(&body["messages"].to_string());
    if now.private.iter().any(|number| said.contains(number)) {
        lane.gate.stop(&format!("a private number stood in a question of the call {}", now.call));
        return down();
    }
    let is_sentence = body["stream"] == true;
    let saved = match (&now.exactly, &now.look) {
        (Some(saved), _) if is_sentence => saved.clone(),
        (_, Looks::Right(right)) if !is_sentence => {
            let usage = json!({"input_tokens": 1, "output_tokens": 1});
            return json!({"content": [{"type": "text", "text": right(&about).to_string()}], "stop_reason": "end_turn", "usage": usage}).to_string().into_response();
        }
        (_, look) => {
            let (step, by) = match look {
                Looks::By(by) if !is_sentence => (Step::FirstLook, *by),
                Looks::Dares(by) if !is_sentence => {
                    without_when_not_sure(&mut body);
                    (Step::FirstLook, *by)
                }
                _ => (Step::Sentence, now.say.unwrap_or(TODAY)),
            };
            by.asks(&mut body);
            // Counted before the answer: a relay that does not wait for it ends this function here.
            lane.anew.fetch_add(1, Ordering::SeqCst);
            let (answer, was_there) = lane.gate.ask(step, by, &now.call, &headers, &body).await;
            if was_there {
                lane.anew.fetch_sub(1, Ordering::SeqCst);
            }
            let Ok(saved) = answer else {
                lane.failed.fetch_add(1, Ordering::SeqCst);
                return down();
            };
            saved
        }
    };
    if now.is_live {
        sleep_until(began + Duration::from_millis(saved.ms)).await;
    }
    lane.got.lock().unwrap().push((saved.clone(), about));
    let kind = if saved.is_stream { "text/event-stream; charset=utf-8" } else { "application/json" };
    ([("content-type", kind)], saved.answer.clone()).into_response()
}

// ---- the place of Claude for a question that is asked as the relay asks it

/// The address of Claude for one lane of `real_more.rs`: whatever comes here goes through the gate.
pub struct Desk {
    gate: Arc<Gate>,
    step: Step,
    by: Claude,
    /// The case, and for which time it is asked.
    now: Mutex<(String, usize)>,
    /// An answer out of the file takes as long as it really took.
    is_live: AtomicBool,
    open: AtomicUsize,
    /// Questions that were not in the file.
    pub anew: AtomicUsize,
    failed: AtomicUsize,
    got: Mutex<Vec<Arc<Saved>>>,
}

impl Desk {
    /// The desk and its address.
    pub async fn new(gate: &Arc<Gate>, step: Step, by: Claude) -> (Arc<Desk>, String) {
        let desk = Arc::new(Desk { gate: gate.clone(), step, by, now: Mutex::default(), is_live: AtomicBool::new(true), open: AtomicUsize::new(0), anew: AtomicUsize::new(0), failed: AtomicUsize::new(0), got: Mutex::default() });
        let base = listen(axum::Router::new().route("/v1/messages", axum::routing::post(hand)).with_state(desk.clone())).await;
        (desk, base)
    }

    /// The next case begins.
    pub fn begins(&self, case: &str, again: usize, is_live: bool) {
        *self.now.lock().unwrap() = (case.to_owned(), again);
        self.is_live.store(is_live, Ordering::SeqCst);
        self.anew.store(0, Ordering::SeqCst);
        self.failed.store(0, Ordering::SeqCst);
        self.got.lock().unwrap().clear();
    }

    /// Every answer to this case, also those that the relay did not wait for. `None`: one of them will never come.
    pub async fn got(&self) -> Option<Vec<Arc<Saved>>> {
        while self.open.load(Ordering::SeqCst) > 0 {
            sleep(Duration::from_millis(20)).await;
        }
        (self.failed.load(Ordering::SeqCst) == 0).then(|| self.got.lock().unwrap().clone())
    }

    async fn answers(self: Arc<Self>, headers: HeaderMap, mut body: Value) -> Option<Arc<Saved>> {
        let began = Instant::now();
        let (case, again) = self.now.lock().unwrap().clone();
        // Another model than the relay's own: to compare the two.
        if body["model"] != self.by.model {
            self.by.asks(&mut body);
        }
        let (answer, was_there) = self.gate.ask_anew(again, self.step, self.by, &case, &headers, &body).await;
        match &answer {
            Ok(saved) if was_there && self.is_live.load(Ordering::SeqCst) => sleep_until(began + Duration::from_millis(saved.ms)).await,
            Ok(_) if was_there => {}
            Ok(_) => _ = self.anew.fetch_add(1, Ordering::SeqCst),
            Err(()) => _ = self.failed.fetch_add(1, Ordering::SeqCst),
        }
        self.got.lock().unwrap().extend(answer.clone());
        self.open.fetch_sub(1, Ordering::SeqCst);
        answer.ok()
    }
}

async fn hand(Of(desk): Of<Arc<Desk>>, headers: HeaderMap, body: String) -> Response {
    if headers.get("x-api-key").is_none_or(|key| key != KEY) {
        return StatusCode::UNAUTHORIZED.into_response();
    }
    desk.open.fetch_add(1, Ordering::SeqCst);
    // Who does not wait any more ends this function here, and not the question: it is paid.
    let answer = tokio::spawn(desk.answers(headers, serde_json::from_str(&body).expect("JSON"))).await.expect("the desk");
    match answer {
        Some(saved) => ([("content-type", "application/json")], saved.answer.clone()).into_response(),
        None => StatusCode::from_u16(529).expect("a status").into_response(),
    }
}

/// What a run of `real_more.rs` gets from outside: the key through the pipe, the folder of its answers, and the
/// highest cost of everything in it.
pub fn from_outside(name: &str) -> (String, std::path::PathBuf, u64) {
    let set = |name: &str| std::env::var(name).unwrap_or_default();
    let mut key = String::new();
    if set("REAL_KEY") == "pipe" {
        std::io::stdin().read_to_string(&mut key).expect("the key");
    }
    let folder = Path::new(&set("REAL_FOLDER")).join(name);
    std::fs::create_dir_all(&folder).expect("a folder for the answers");
    let most: f64 = set("REAL_MOST_USD").parse().expect("the highest cost");
    (key, folder, (most * 1_000_000.0) as u64)
}

/// The value in seconds that `part` of 100 are not above.
pub fn within(times: &mut [u64], part: usize) -> f64 {
    times.sort_unstable();
    let at = (times.len() * part).div_ceil(100).max(1) - 1;
    times.get(at).map_or(0.0, |ms| *ms as f64 / 1_000.0)
}
