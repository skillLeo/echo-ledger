//! The command `madad-clip`: one engine as one process that speaks JSON lines, for a test bench (README.md, "The
//! command"). It prints one line when it is ready, then one line for each clip it is asked about, until its input ends.
//!
//! Standard output carries these lines and nothing else. Notes go to standard error, never with a heard word, a name or
//! a key. Only invented or permitted test sound goes in: the words it prints are what the engine heard.

use std::collections::BTreeMap;
use std::fmt;
use std::fs::File;
use std::io::{self, BufRead, Read, Write};
use std::path::{Path, PathBuf};
use std::process::ExitCode;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::{Duration, Instant};

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use tokio::sync::mpsc;
use tokio::task::JoinSet;

use crate::clip::Clip;
use crate::engine::{Ask, ClipEngine, FrontDoor, Word, elapsed_ms};
use crate::error::{EngineError, SetupError};
use crate::http::Host;
use crate::info::{Info, Kind, Settings};
use crate::key::Key;
use crate::registry;

pub const HELP: &str = r#"madad-clip: one speech engine for a test bench.

It reads one line of JSON for each clip and prints one line of JSON for each, until its input ends.

  madad-clip --engine <id> [options]
  madad-clip --list

Use only invented sound, or sound the speaker has allowed for tests. The clips go to the engine's vendor, and the
words it heard are printed.

It starts with one line, what it is or why it cannot run:
  {"ready":true,"engine":"mai-2.5","family":"microsoft","langs":["ar","ur","en"],"settings":{"model":"..."}}
  {"ready":false,"error":"no_key"}
Then a line in, and its line out:
  {"id":"7","wav":"/sound/7.wav","lang":"ar","names":["Khalid"]}
  {"id":"7","text":"...","words":[{"text":"...","conf":0.61,"start_ms":100,"end_ms":420}],"ms":640,"cost_usd":0.0001}
  {"id":"7","error":"timeout","ms":4000}

  --engine <id>      one of the ids from --list
  --region <name>    one of the engine's regions from --list (the first one when left out)
  --model <name>     one of the engine's models from --list (the first one when left out)
  --with-english     the speakers mix English words in (for one line: "lang":"ar-mixed")
  --opted-out        our account at the vendor has opted out of training; some engines do not start without it (--list)
  --timeout-ms <n>   the time limit of one clip (4000 when left out)
  --parallel <n>     how many clips at once, 1 to 32 (1 when left out); the answers may then come in another order
  --list             every engine with its languages, regions, limits and price, one line of JSON each
  --help             this text

A clip is a WAV file of 16000 Hz, one channel, 16 bit. A name with a number in it is never sent, and a day, a month or a
price is cut out of a name. The key is read from the engine's environment variable (--list names it), never from the
command line.

Errors of a line: timeout, busy, refused, bad_sound, network, vendor_error, unsupported (the engine does not hear this
language), bad_line (the line itself cannot be read).

Exit codes: 0 the input ended and every line has its answer, 1 the input or the output broke, 2 wrong option, 3 no key,
4 this engine has no driver yet, or its vendor trains on what it gets and --opted-out is missing.
"#;

/// Exit codes other than 0.
pub const STOPPED: u8 = 1;
pub const BAD_OPTION: u8 = 2;
pub const NO_KEY: u8 = 3;
pub const NOT_BUILT: u8 = 4;

/// In a test build: the port of a pretend vendor on this machine that every request goes to.
#[cfg(feature = "testing")]
pub const TEST_PORT: &str = "MADAD_CLIP_TEST_PORT";

/// The longest file it reads: over half an hour, more than any clip.
const MAX_FILE_BYTES: u64 = 64 * 1024 * 1024;
const MAX_PARALLEL: u64 = 32;
const MAX_TIMEOUT_MS: u64 = 600_000;
/// How long it stays for the last deletes at a vendor, once the last call is over.
const LAST_DELETES: Duration = Duration::from_secs(80);

struct Options {
    engine: Option<String>,
    settings: Settings,
    with_english: bool,
    parallel: usize,
}

enum Asked {
    Help,
    List,
    Engine(Options),
}

fn parse(args: &[String]) -> Result<Asked, String> {
    let mut options = Options { engine: None, settings: Settings::on(), with_english: false, parallel: 1 };
    let mut args = args.iter();
    while let Some(arg) = args.next() {
        let mut value = || args.next().cloned().ok_or(format!("{arg} needs a value"));
        let number = |text: String, most: u64| {
            let number = text.parse::<u64>().ok().filter(|n| (1..=most).contains(n));
            number.ok_or(format!("{arg} needs a number from 1 to {most}"))
        };
        match arg.as_str() {
            "--help" | "-h" => return Ok(Asked::Help),
            "--list" => return Ok(Asked::List),
            "--engine" => options.engine = Some(value()?),
            "--region" => options.settings.region = Some(value()?),
            "--model" => options.settings.model = Some(value()?),
            "--with-english" => options.with_english = true,
            "--opted-out" => options.settings.opted_out = true,
            "--timeout-ms" => options.settings.timeout_ms = Some(number(value()?, MAX_TIMEOUT_MS)?),
            "--parallel" => options.parallel = number(value()?, MAX_PARALLEL)? as usize,
            // The text itself is not repeated: someone may have put a key there.
            _ => return Err("an option it does not know; see --help".to_owned()),
        }
    }
    Ok(Asked::Engine(options))
}

/// Runs the command with the process's own arguments, environment, input and output.
pub async fn run() -> ExitCode {
    keep_panics_quiet();
    let args: Vec<String> = std::env::args_os().skip(1).map(|arg| arg.to_string_lossy().into_owned()).collect();
    let done = match parse(&args) {
        Ok(Asked::Help) => print(HELP.as_bytes()),
        Ok(Asked::List) => registry::ALL.iter().try_for_each(|info| print_line(&row(info))),
        Ok(Asked::Engine(options)) => match Ear::new(&options) {
            Ok(ear) => ear.serve(options.parallel).await,
            Err(not_ready) => return not_ready.tell(),
        },
        Err(wrong) => return NotReady::option(wrong).tell(),
    };
    match done {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            note(format_args!("stopped: {error}"));
            ExitCode::from(STOPPED)
        }
    }
}

/// Why it does not start.
struct NotReady {
    code: u8,
    error: &'static str,
    note: String,
}

impl NotReady {
    fn option(note: String) -> Self {
        NotReady { code: BAD_OPTION, error: "bad_option", note }
    }

    fn tell(self) -> ExitCode {
        #[derive(Serialize)]
        struct Line {
            ready: bool,
            error: &'static str,
        }
        note(self.note);
        // It ends here either way.
        let _ = print_line(&Line { ready: false, error: self.error });
        ExitCode::from(self.code)
    }
}

/// One engine as a line of `--list`.
fn row(info: &Info) -> Value {
    json!({
        "id": info.id,
        "kind": match info.kind { Kind::Engine => "engine", Kind::Judge => "judge" },
        "built": info.is_built(),
        "vendor": info.vendor,
        "privacy": info.privacy,
        "needs": needs(info),
        "family": info.family,
        "models": info.models,
        "languages": info.languages,
        "regions": info.regions.iter().map(|region| region.name).collect::<Vec<_>>(),
        "max_names": info.terms.max_terms,
        "options": options_of(info),
        "keeps_copy": info.keeps_copy,
        "key_env": info.key_env,
        "price": info.price,
    })
}

/// What is still missing before it can be asked about test sound.
fn needs(info: &Info) -> Vec<&'static str> {
    let driver = (!info.is_built()).then_some("a driver");
    let opt_out = info.trains_unless_opted_out.then_some("the vendor's opt-out from training, then --opted-out");
    driver.into_iter().chain(opt_out).collect()
}

fn options_of(info: &Info) -> BTreeMap<&'static str, &'static str> {
    info.options.iter().copied().collect()
}

/// One line of the input. Fields it does not know are left alone.
#[derive(Deserialize)]
struct Job {
    /// Given back as it came.
    id: Value,
    wav: PathBuf,
    lang: String,
    #[serde(default)]
    names: Vec<String>,
}

/// One line of the output for one line of the input.
#[derive(Serialize)]
#[serde(untagged)]
enum Line {
    Heard { id: Value, text: String, words: Vec<HeardWord>, ms: u64, cost_usd: f64 },
    Failed { id: Value, error: &'static str, ms: u64 },
}

#[derive(Serialize)]
struct HeardWord {
    text: String,
    /// Left out when the vendor gives none.
    #[serde(skip_serializing_if = "Option::is_none")]
    conf: Option<f64>,
    start_ms: u64,
    end_ms: u64,
}

impl From<Word> for HeardWord {
    fn from(word: Word) -> Self {
        HeardWord { text: word.text, conf: word.confidence, start_ms: word.start_ms, end_ms: word.end_ms }
    }
}

/// The first line. `settings` is everything that changes an answer, so two runs can be compared.
#[derive(Serialize)]
struct Ready<'a> {
    ready: bool,
    engine: &'static str,
    family: &'static str,
    langs: Vec<&'static str>,
    settings: Chosen<'a>,
}

#[derive(Serialize)]
struct Chosen<'a> {
    model: &'static str,
    region: &'a str,
    with_english: bool,
    timeout_ms: u128,
    max_names: usize,
    options: BTreeMap<&'static str, &'static str>,
}

/// The engine behind the lines.
struct Ear {
    engine: FrontDoor,
    region: String,
    with_english: bool,
    names_left_out: AtomicUsize,
}

impl Ear {
    fn new(options: &Options) -> Result<Self, NotReady> {
        let wrong = |error: SetupError| NotReady::option(format!("{error}; see --list"));
        let id = options.engine.as_deref().ok_or_else(|| NotReady::option("--engine is missing; see --help".to_owned()))?;
        let info = registry::info(id).ok_or_else(|| wrong(SetupError::UnknownEngine))?;
        let key = Key::new(&std::env::var(info.key_env).unwrap_or_default());
        let mut engine = registry::front_door(info, &key, &options.settings, test_host()).map_err(wrong)?;
        // A test bench has time, and a line that says "busy" is of no use to it.
        engine.waits = true;
        if let Err(closed) = engine.driver {
            let hint = if closed == EngineError::NotOptedOut { "; once that is done, start it with --opted-out" } else { "" };
            return Err(NotReady { code: NOT_BUILT, error: closed.name(), note: format!("{closed}{hint}") });
        }
        if !engine.has_key {
            return Err(NotReady { code: NO_KEY, error: "no_key", note: format!("no key: set {}", info.key_env) });
        }
        let first = info.regions.first().map(|region| region.name).unwrap_or_default();
        let region = options.settings.region.as_deref().unwrap_or(first).to_owned();
        Ok(Ear { engine, region, with_english: options.with_english, names_left_out: AtomicUsize::new(0) })
    }

    fn ready(&self) -> Ready<'_> {
        let info = self.engine.info;
        Ready {
            ready: true,
            engine: info.id,
            family: info.family,
            langs: self.engine.languages(),
            settings: Chosen {
                model: self.engine.model,
                region: &self.region,
                with_english: self.with_english,
                timeout_ms: self.engine.time_limit.as_millis(),
                max_names: info.terms.max_terms,
                options: options_of(info),
            },
        }
    }

    /// The first line, an answer for every line of the input, and the last deletes at the vendor.
    async fn serve(self, parallel: usize) -> io::Result<()> {
        let ear = Arc::new(self);
        print_line(&ear.ready())?;
        let done = Arc::clone(&ear).answer_all(parallel).await;
        if !ear.engine.copies_gone(ear.engine.linger() + LAST_DELETES).await {
            note("the vendor may still have a copy of a clip");
        }
        match ear.names_left_out.load(Ordering::Relaxed) {
            0 => {}
            left_out => note(format_args!("names left out, for a number in them or over the engine's limit: {left_out}")),
        }
        done
    }

    /// Takes the next line as soon as fewer than `parallel` are open; done when the input has ended and none is open.
    async fn answer_all(self: Arc<Self>, parallel: usize) -> io::Result<()> {
        let mut lines = input_lines();
        let mut more = true;
        let mut open = JoinSet::new();
        loop {
            tokio::select! {
                line = lines.recv(), if more && open.len() < parallel => match line.transpose()? {
                    Some(line) if line.trim_ascii().is_empty() => {}
                    Some(line) => {
                        open.spawn(Arc::clone(&self).answer(line));
                    }
                    None => more = false,
                },
                Some(answer) = open.join_next() => {
                    print_line(&answer.map_err(|_| io::Error::other("a line could not be answered"))?)?;
                }
                else => return Ok(()),
            }
        }
    }

    async fn answer(self: Arc<Self>, line: Vec<u8>) -> Line {
        let started = Instant::now();
        let failed = |id: Value, error: &'static str, why: &str| {
            note(format_args!("id {id}: {why}"));
            Line::Failed { id, error, ms: elapsed_ms(started) }
        };
        let Ok(Job { id, wav, lang, names }) = serde_json::from_slice::<Job>(&line) else {
            // What stands in the line is not repeated: it may be a name.
            return failed(id_of(&line), "bad_line", "a line has id, wav and lang, and a list of names if there are any");
        };
        let clip = tokio::task::spawn_blocking(move || read_clip(&wav)).await;
        let clip = match clip.unwrap_or_else(|_| Err("the file could not be read".to_owned())) {
            Ok(clip) => clip,
            Err(why) => return failed(id, "bad_sound", &why),
        };
        let too_long = clip.ms() > self.engine.info.max_ms;
        let ear = Arc::clone(&self);
        // A task of its own: a driver that stops badly costs one line, not the whole run.
        let heard = tokio::spawn(async move {
            let ask = Ask::new(&lang, &names).with_english(ear.with_english);
            ear.engine.hear(&clip, &ask).await
        });
        match heard.await.unwrap_or(Err(EngineError::BadAnswer)) {
            Ok(heard) => {
                self.names_left_out.fetch_add(heard.terms_dropped, Ordering::Relaxed);
                Line::Heard {
                    id,
                    text: heard.text,
                    words: heard.words.into_iter().map(HeardWord::from).collect(),
                    ms: heard.ms,
                    cost_usd: heard.cost_micro_usd as f64 / 1e6,
                }
            }
            Err(error) => failed(id, word_for(error, too_long), &told(error)),
        }
    }
}

/// The id of a line that is no [`Job`], when it can be read.
fn id_of(line: &[u8]) -> Value {
    serde_json::from_slice::<Value>(line).ok().and_then(|line| line.get("id").cloned()).unwrap_or_default()
}

/// The clip, or why the file cannot be used.
fn read_clip(path: &Path) -> Result<Clip, String> {
    let mut bytes = Vec::new();
    let file = File::open(path).map_err(|error| error.to_string())?;
    file.take(MAX_FILE_BYTES + 1).read_to_end(&mut bytes).map_err(|error| error.to_string())?;
    if bytes.len() as u64 > MAX_FILE_BYTES {
        return Err("the file is too large for a clip".to_owned());
    }
    Clip::from_wav(&bytes).map_err(|error| error.to_string())
}

/// The fixed word for a line's error. `too_long`: the clip is longer than the engine takes.
fn word_for(error: EngineError, too_long: bool) -> &'static str {
    match error {
        EngineError::Timeout => "timeout",
        EngineError::RateLimited { .. } => "busy",
        EngineError::Network => "network",
        EngineError::Unsupported => "unsupported",
        EngineError::TooShort => "bad_sound",
        EngineError::TooLarge if too_long => "bad_sound",
        // The key, the request or the account: another try gives the same.
        EngineError::Auth | EngineError::Refused(..500) => "refused",
        EngineError::Refused(_) | EngineError::TooLarge | EngineError::BadAnswer => "vendor_error",
        // Never for a clip: seen before the first line.
        EngineError::Off
        | EngineError::NotBuilt
        | EngineError::NotOptedOut
        | EngineError::NotForCustomers
        | EngineError::BadAsk => "refused",
    }
}

fn told(error: EngineError) -> String {
    match error {
        EngineError::RateLimited { retry_after: Some(wait) } => format!("{error}; it asks to wait {} s", wait.as_secs_f64()),
        error => error.to_string(),
    }
}

/// The lines of the input. They are read on a thread of their own, which may wait for a next line for ever without
/// keeping the program from its end.
fn input_lines() -> mpsc::Receiver<io::Result<Vec<u8>>> {
    let (send, lines) = mpsc::channel(1);
    std::thread::spawn(move || {
        for line in io::stdin().lock().split(b'\n') {
            if send.blocking_send(line).is_err() {
                return;
            }
        }
    });
    lines
}

/// One line on standard output, sent at once.
fn print_line(line: &impl Serialize) -> io::Result<()> {
    let mut text = serde_json::to_vec(line)?;
    text.push(b'\n');
    print(&text)
}

fn print(text: &[u8]) -> io::Result<()> {
    let mut out = io::stdout().lock();
    out.write_all(text)?;
    out.flush()
}

/// A note for people, on standard error.
fn note(text: impl fmt::Display) {
    let _ = writeln!(io::stderr(), "madad-clip: {text}");
}

/// The message of a panic may hold a heard word: only its place is told.
fn keep_panics_quiet() {
    std::panic::set_hook(Box::new(|panic| {
        let place = panic.location().map(ToString::to_string).unwrap_or_default();
        note(format_args!("a mistake in the program at {place}"));
    }));
}

/// The pretend vendor, in a test build that was given one. A release build knows the vendors' own hosts only.
fn test_host() -> Option<Host> {
    #[cfg(feature = "testing")]
    if let Some(port) = std::env::var(TEST_PORT).ok().and_then(|port| port.parse().ok()) {
        return Some(Host::ThisMachine(port));
    }
    None
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_clip_that_is_too_long_is_bad_sound_and_an_answer_that_is_too_large_is_not() {
        assert_eq!(word_for(EngineError::TooLarge, true), "bad_sound");
        assert_eq!(word_for(EngineError::TooLarge, false), "vendor_error");
    }

    #[test]
    fn the_id_of_a_bad_line_is_told_when_it_can_be_read() {
        assert_eq!(id_of(br#"{"id": 7, "wav": 1}"#), json!(7));
        for no_id in [&b"{}"[..], b"[7]", b"7", b"{\"id\": \"7\"", b"\xff\xfe", b""] {
            assert_eq!(id_of(no_id), Value::Null);
        }
    }
}
