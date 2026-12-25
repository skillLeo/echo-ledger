//! The command `madad-clip`, driven as a test bench drives it: the real program, a line in, a line out. Its requests go
//! to a pretend vendor on this machine, and every sentence is invented.
#![allow(clippy::unwrap_used)]

use std::io::{BufRead, BufReader, Read, Write};
use std::path::PathBuf;
use std::process::{Child, ChildStdout, Command, Output, Stdio};
use std::time::{Duration, Instant};

use madad_engines::info::Kind;
use madad_engines::testing::{KEY, PretendVendor, Reply, clip};
use madad_engines::{cli, registry};
use serde_json::{Value, json};

const ROUTE: &str = "POST /v1/transcribe";
const GOOD: &str = r#"{"text": "hello Khalid", "words": [
    {"text": "hello", "start": 10, "end": 300, "confidence": 0.61}, {"text": "Khalid", "start": 310, "end": 700}
], "confidence": 0.8}"#;

/// A test file with a name of its own.
fn file(name: &str, bytes: &[u8]) -> String {
    let path = PathBuf::from(env!("CARGO_TARGET_TMPDIR")).join(name);
    std::fs::write(&path, bytes).unwrap();
    path.to_str().unwrap().to_owned()
}

fn program(options: &[&str]) -> Command {
    let mut program = Command::new(env!("CARGO_BIN_EXE_madad-clip"));
    program.env_clear().args(options);
    program
}

/// The running program.
struct Ear {
    program: Child,
    output: BufReader<ChildStdout>,
}

impl Ear {
    fn start(port: u16, options: &[&str]) -> Ear {
        let mut program = program(&["--engine", "assemblyai-sync", "--opted-out"]);
        program.args(options).env("ASSEMBLYAI_API_KEY", KEY).env(cli::TEST_PORT, port.to_string());
        let mut program = program.stdin(Stdio::piped()).stdout(Stdio::piped()).stderr(Stdio::piped()).spawn().unwrap();
        let output = BufReader::new(program.stdout.take().unwrap());
        Ear { program, output }
    }

    /// The same, past its first line.
    fn ready(port: u16, options: &[&str]) -> Ear {
        let mut ear = Ear::start(port, options);
        assert_eq!(ear.line()["ready"], true);
        ear
    }

    fn say(&mut self, line: &str) {
        self.program.stdin.as_mut().unwrap().write_all(format!("{line}\n").as_bytes()).unwrap();
    }

    /// The next line it prints.
    fn line(&mut self) -> Value {
        let mut line = String::new();
        self.output.read_line(&mut line).unwrap();
        assert!(line.ends_with('\n'), "a whole line: {line}");
        serde_json::from_str(&line).unwrap()
    }

    /// The next line and its `ms`, which no test can know.
    fn timed(&mut self) -> (Value, u64) {
        let mut line = self.line();
        let ms = line.as_object_mut().unwrap().remove("ms").unwrap().as_u64().unwrap();
        (line, ms)
    }

    /// Ends the input: what it still prints, its notes and its exit code.
    fn close(mut self) -> (String, String, Option<i32>) {
        drop(self.program.stdin.take());
        let (mut rest, mut notes) = (String::new(), String::new());
        self.output.read_to_string(&mut rest).unwrap();
        self.program.stderr.take().unwrap().read_to_string(&mut notes).unwrap();
        (rest, notes, self.program.wait().unwrap().code())
    }
}

impl Drop for Ear {
    fn drop(&mut self) {
        let _ = self.program.kill();
        let _ = self.program.wait();
    }
}

fn job(id: &str, wav: &str) -> String {
    json!({"id": id, "wav": wav, "lang": "en"}).to_string()
}

#[tokio::test(flavor = "multi_thread")]
async fn a_good_a_late_and_a_bad_line() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    vendor.on(ROUTE, Reply::json(GOOD).after(Duration::from_secs(60)));
    vendor.on(ROUTE, Reply::json(GOOD));
    let mut ear = Ear::start(vendor.port(), &["--region", "eu", "--with-english", "--timeout-ms", "5000"]);

    let mut ready = ear.line();
    let langs = ready.as_object_mut().unwrap().remove("langs").unwrap();
    assert_eq!(langs, json!(registry::info("assemblyai-sync").unwrap().languages));
    assert_eq!(
        ready,
        json!({
            "ready": true,
            "engine": "assemblyai-sync",
            "family": "assemblyai",
            "settings": {
                "model": "universal-3-6-pro",
                "region": "eu",
                "with_english": true,
                "timeout_ms": 5000,
                "max_names": 100,
                "options": {
                    "language_codes": "the language of the clip, and en when English is mixed in",
                    "timestamps": "true",
                    "audio": "audio/pcm",
                },
            },
        })
    );

    let wav = file("good.wav", &clip(900).wav());
    ear.say(&json!({"id": "7", "wav": wav, "lang": "ur", "names": ["Khalid", "SAR 9,000", "نور"]}).to_string());
    let words = json!([
        {"text": "hello", "conf": 0.61, "start_ms": 10, "end_ms": 300},
        {"text": "Khalid", "start_ms": 310, "end_ms": 700}, // no confidence came, so none is told
    ]);
    // 0.9 s at 0.30 USD an hour
    assert_eq!(ear.timed().0, json!({"id": "7", "text": "hello Khalid", "words": words, "cost_usd": 0.000075}));
    let request = vendor.one(ROUTE);
    let config = request.part("config").json();
    assert_eq!((&config["language_codes"], &config["keyterms_prompt"]), (&json!(["ur", "en"]), &json!(["Khalid", "نور"])));
    assert_eq!(request.part("audio").body, clip(900).pcm());

    ear.say(&job("8", &wav));
    let (late, ms) = ear.timed();
    assert_eq!(late, json!({"id": "8", "error": "timeout"}));
    assert!((5_000..30_000).contains(&ms), "{ms}");

    ear.say("Khalid, this is no JSON");
    assert_eq!(ear.timed().0, json!({"id": null, "error": "bad_line"}));
    ear.say(r#"{"id": 9, "wav": "/x.wav", "lang": "en", "names": "Khalid"}"#);
    assert_eq!(ear.timed().0, json!({"id": 9, "error": "bad_line"}), "the id is told when it can be read");
    ear.say("");

    ear.say(&job("10", &wav));
    assert_eq!(ear.line()["text"], "hello Khalid", "a bad line stops nothing");

    let (rest, notes, code) = ear.close();
    assert_eq!((rest.as_str(), code), ("", Some(0)));
    assert!(notes.contains("over the engine's limit: 1\n"), "{notes}");
    for secret in [KEY, "Khalid", "hello", "9,000"] {
        assert!(!notes.contains(secret), "{secret} is in {notes}");
    }
}

#[tokio::test(flavor = "multi_thread")]
async fn several_at_once_come_as_they_are_done_and_the_end_waits_for_the_open_ones() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(r#"{"text": "slow"}"#).after(Duration::from_secs(5)));
    vendor.on(ROUTE, Reply::json(r#"{"text": "quick"}"#));
    let wav = file("several.wav", &clip(900).wav());
    let mut ear = Ear::ready(vendor.port(), &["--parallel", "2", "--timeout-ms", "30000"]);
    ear.say(&job("slow", &wav));
    let asked = Instant::now();
    while vendor.requests().is_empty() {
        assert!(asked.elapsed() < Duration::from_secs(30), "nothing was sent");
        tokio::time::sleep(Duration::from_millis(5)).await;
    }
    // Without a line end: the last line counts too.
    ear.program.stdin.as_mut().unwrap().write_all(job("quick", &wav).as_bytes()).unwrap();
    let (rest, notes, code) = ear.close();
    let answers: Vec<Value> = rest.lines().map(|line| serde_json::from_str(line).unwrap()).collect();
    let answers: Vec<_> = answers.iter().map(|answer| (answer["id"].as_str().unwrap(), answer["text"].as_str().unwrap())).collect();
    assert_eq!(answers, [("quick", "quick"), ("slow", "slow")]);
    assert_eq!((notes.as_str(), code), ("", Some(0)));
}

#[tokio::test(flavor = "multi_thread")]
async fn every_failure_has_its_fixed_word_and_the_next_line_goes_on() {
    let vendor = PretendVendor::start().await;
    let mut stereo = clip(900).wav();
    stereo[22] = 2;
    let wav = file("words.wav", &clip(900).wav());
    let mut ear = Ear::ready(vendor.port(), &["--timeout-ms", "30000"]);
    let secret = format!(r#"{{"error": "secretword {KEY}"}}"#);
    for (reply, word, told) in [
        (Reply::status(400), "refused", "answered 400"),
        (Reply::status(401), "refused", "the key"),
        (Reply::status(402), "refused", "answered 402"),
        (Reply::status(302).with("location", "/elsewhere"), "refused", "answered 302"),
        (Reply::status(429).with("retry-after", "3"), "busy", "wait 3 s"),
        (Reply::status(500), "vendor_error", "answered 500"),
        (Reply::json("{"), "vendor_error", "not readable"),
        (Reply::endless(3 * 1024 * 1024), "vendor_error", "too large"),
    ] {
        vendor.on(ROUTE, reply.body(&secret));
        ear.say(&job(told, &wav));
        assert_eq!(ear.timed().0, json!({"id": told, "error": word}));
    }
    let sent = vendor.requests().len();
    for (wav, lang, word) in [
        ("/nowhere/clip.wav".to_owned(), "en", "bad_sound"),
        (file("stereo.wav", &stereo), "en", "bad_sound"),
        (file("not.wav", b"this is no sound"), "en", "bad_sound"),
        (file("short.wav", &clip(20).wav()), "en", "bad_sound"),
        (wav, "sw", "unsupported"),
    ] {
        ear.say(&json!({"id": word, "wav": wav, "lang": lang}).to_string());
        assert_eq!(ear.timed().0, json!({"id": word, "error": word}), "{wav}");
    }
    assert_eq!(vendor.requests().len(), sent, "none of these is sent");
    let (rest, notes, code) = ear.close();
    assert_eq!((rest.as_str(), code), ("", Some(0)), "a failed line is no failure of the program");
    for told in ["answered 400", "the key", "answered 402", "answered 302", "wait 3 s", "answered 500", "not readable", "too large"] {
        let line = notes.lines().find(|line| line.starts_with(&format!("madad-clip: id \"{told}\": "))).unwrap();
        assert!(line.matches(told).count() == 2, "{line}");
    }
    assert!(notes.contains("16000 Hz, 2 channel(s), 16 bit"), "{notes}");
    assert!(!notes.contains(KEY) && !notes.contains("secretword"), "{notes}");

    let nobody = std::net::TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port();
    let mut ear = Ear::ready(nobody, &["--timeout-ms", "30000"]);
    ear.say(&job("7", &file("nobody.wav", &clip(900).wav())));
    assert_eq!(ear.timed().0, json!({"id": "7", "error": "network"}));
}

/// The first line, the notes and the exit code of a program that must not start.
fn refused(output: &Output) -> (Value, String, u8) {
    let notes = String::from_utf8(output.stderr.clone()).unwrap();
    (serde_json::from_slice(&output.stdout).unwrap(), notes, output.status.code().unwrap().try_into().unwrap())
}

#[test]
fn what_cannot_start_says_why_and_ends() {
    let not_told = ["--engine", "assemblyai-sync"];
    let clip = [&not_told[..], &["--opted-out"]].concat();
    let mut cases = vec![
        (vec![], cli::BAD_OPTION, "bad_option", "--engine is missing"),
        (vec!["--engine"], cli::BAD_OPTION, "bad_option", "--engine needs a value"),
        (vec!["--engine", "nobody"], cli::BAD_OPTION, "bad_option", "no engine with this id"),
        (vec!["--engine", "gpt-6.3-astra"], cli::BAD_OPTION, "bad_option", "a judge, not an engine"),
        ([&clip[..], &["--region", "moon"]].concat(), cli::BAD_OPTION, "bad_option", "no such region"),
        ([&clip[..], &["--model", "universal-3-5-pro"]].concat(), cli::BAD_OPTION, "bad_option", "does not offer this model"),
        ([&clip[..], &["--timeout-ms", "0"]].concat(), cli::BAD_OPTION, "bad_option", "a number from 1 to 600000"),
        ([&clip[..], &["--parallel", "33"]].concat(), cli::BAD_OPTION, "bad_option", "a number from 1 to 32"),
        ([&clip[..], &[KEY]].concat(), cli::BAD_OPTION, "bad_option", "an option it does not know"),
        (not_told.to_vec(), cli::NOT_BUILT, "not_opted_out", "start it with --opted-out"),
        (clip.clone(), cli::NO_KEY, "no_key", "set ASSEMBLYAI_API_KEY"),
    ];
    // Until the last engine has its driver.
    if let Some(info) = registry::ALL.iter().find(|info| info.kind == Kind::Engine && !info.is_built()) {
        cases.push((vec!["--engine", info.id], cli::NOT_BUILT, "not_built", "no driver yet"));
    }
    for (options, code, word, told) in cases {
        let (line, notes, exit) = refused(&program(&options).output().unwrap());
        assert_eq!((line, exit), (json!({"ready": false, "error": word}), code), "{options:?}");
        assert!(notes.contains(told) && !notes.contains(KEY), "{options:?}: {notes}");
    }
    let blank = program(&clip).env("ASSEMBLYAI_API_KEY", " \n").output().unwrap();
    assert_eq!(refused(&blank).0, json!({"ready": false, "error": "no_key"}));
}

#[test]
fn it_lists_every_engine_and_explains_itself() {
    let list = program(&["--list"]).output().unwrap();
    assert!(list.status.success() && list.stderr.is_empty());
    let rows: Vec<Value> = String::from_utf8(list.stdout).unwrap().lines().map(|line| serde_json::from_str(line).unwrap()).collect();
    assert_eq!(rows.len(), registry::ALL.len());
    let row = rows.iter().find(|row| row["id"] == "assemblyai-sync").unwrap();
    assert_eq!((&row["built"], &row["key_env"]), (&json!(true), &json!("ASSEMBLYAI_API_KEY")));
    assert_eq!(row["price"]["rate"]["sound"]["per_hour"], 300_000);
    assert_eq!(row["privacy"], json!({"keeps": "nothing", "trains": false, "deletes": "nothing", "on_our_page": true}));
    assert_eq!(row["needs"], json!(["the vendor's opt-out from training, then --opted-out"]));
    for (row, info) in rows.iter().zip(registry::ALL) {
        assert_eq!(row["needs"] == json!([]), info.is_built() && !info.trains_unless_opted_out, "{row}");
    }
    let help = program(&["--help"]).output().unwrap();
    assert!(help.status.success());
    assert_eq!(String::from_utf8(help.stdout).unwrap(), cli::HELP);
    assert!(cli::HELP.contains("sound the speaker has allowed for tests"));
}
