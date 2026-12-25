//! The load test of the captioned calls (src/hearing): many pretend calls at once on the real relay, with live answers in
//! the same process. The memory must stay flat and under 80 % of what the service may use, the live answers must not get
//! slower, and 99 of 100 lines must get their clip. It is not part of the ordinary tests:
//!
//! ```text
//! cargo test --release --test hearing_load -- --ignored --nocapture
//! ```
//!
//! That is the small one, about a minute and a half: 250 calls that speak four times as fast as people do, so the relay
//! gets as much sound in a second as from 1,000. The full one, on a machine of its own, with a place for the sound of all
//! its calls (`calls.all_calls_bytes`; the relay's own setting has room for about 400 with both sides full):
//!
//! ```text
//! HEARING_CALLS=1000 HEARING_SPEED=1 HEARING_SECS=600 HEARING_LINE_MS=5000 HEARING_ALL_BYTES=1200000000 \
//!   cargo test --release --test hearing_load -- --ignored --nocapture
//! ```
//!
//! Without `HEARING_ALL_BYTES` the full one shows the ceiling at work: some calls lose their checks for a while, and
//! nothing else changes. `HEARING_TOGETHER=100` lets 100 calls speak at the same moments, so that their clips are cut at
//! once.
//!
//! The second test has every part of a call on: `with_every_part_on_a_call_keeps_its_memory_and_its_times`.

mod common;

use std::collections::BTreeMap;
use std::io::{BufRead, BufReader, Read};
use std::net::SocketAddr;
use std::process::{Child, Command, Stdio};
use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use assist_relay::auth::MAX_TTL_SECS;
use assist_relay::checks::look::MODEL;
use assist_relay::checks::run::Kit;
use assist_relay::checks::used::LogCosts;
use assist_relay::config::{DEFAULT_CONFIG, RelayConfig, Secret, Shared};
use assist_relay::hearing::Calls;
use assist_relay::hearing::ears::{Ears, SecondEars};
use assist_relay::hearing::ticket::{CALL_AUDIENCE, CallClaims, CallSigner};
use assist_relay::internal::{InternalApi, NoReports};
use assist_relay::pack::Pack;
use assist_relay::provider::Providers;
use assist_relay::server::AppState;
use assist_relay::telemetry::LogSink;
use assist_relay::time::unix_now;
use axum::extract::State as Of;
use axum::http::StatusCode;
use axum::response::{IntoResponse, Response};
use axum::routing::post;
use common::{SECRET, claims, receive, sign};
use futures_util::{SinkExt, StreamExt};
use madad_engines::engine::Pending;
use madad_engines::{Ask, Choice, Clip, ClipEngine, EngineError, Heard, Info, Judge, JudgeAsk, Verdict, registry};
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use madad_sound::frame::write;
use madad_sound::{Encoder, Format, Packet, Side};
use serde_json::{Value, json};
use tokio::time::{MissedTickBehavior, interval, sleep, timeout_at};
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::client::IntoClientRequest;

/// What is measured here is a whole machine: one test at a time.
static ALONE: tokio::sync::Mutex<()> = tokio::sync::Mutex::const_new(());

/// Live sessions that ask for an answer again and again.
const ASKING: usize = 20;
/// How long a line is.
const LINE_MS: u64 = 4_000;
/// What the relay's log says about the lines of an ended call that got no clip: too many waited, no memory, the call has had
/// its seconds of clips, too many cuts at that moment, no sound there.
const NO_CLIP: [&str; 5] = ["no_row", "no_memory", "spent", "no_turn", "no_sound"];

fn setting(name: &str, usual: u64) -> u64 {
    std::env::var(name)
        .ok()
        .map_or(usual, |value| value.parse().expect("a number"))
}

/// 60 seconds of an invented voice in packets of 20 ms.
fn voice() -> Vec<Vec<u8>> {
    let mut encoder = Encoder::new(Format::Opus).unwrap();
    (0..3_000usize)
        .map(|packet| {
            let samples = std::array::from_fn(|n| {
                let at = (packet * 320 + n) as f32 / 16_000.0;
                let pitch = 130.0 + 40.0 * (at * 2.0).sin();
                let voice: f32 = (1..6u8)
                    .map(|k| (at * pitch * f32::from(k) * std::f32::consts::TAU).sin())
                    .sum();
                (voice * 2_500.0 * (at * 7.0).sin().abs()) as i16
            });
            encoder.encode(&samples).unwrap().as_ref().to_vec()
        })
        .collect()
}

#[derive(Default)]
struct Counts {
    pieces: AtomicU64,
    /// The bytes of all sound that was sent.
    bytes: AtomicU64,
    lines: AtomicU64,
    /// Lines without a clip, by what the app heard.
    no_clip: Mutex<BTreeMap<String, u64>>,
    paused: AtomicUsize,
    lost: AtomicUsize,
}

/// How the calls talk.
#[derive(Clone, Copy)]
struct Talk {
    /// How many times faster than people.
    speed: u64,
    /// A line to hear again every so often, from one side and then the other. One call may have 90 seconds of clips at
    /// once and then 1.5 a second: at four times the speed that is a line every 10 seconds.
    line_every_ms: u64,
}

/// One call: both sides all the time, on the clock of its own recording.
async fn call(
    addr: SocketAddr,
    ticket: String,
    call_id: String,
    voice: Arc<Vec<Vec<u8>>>,
    talk: Talk,
    until: Instant,
    counts: Arc<Counts>,
) {
    let Talk {
        speed,
        line_every_ms,
    } = talk;
    let mut request = format!("ws://{addr}/v1/call")
        .into_client_request()
        .unwrap();
    request
        .headers_mut()
        .insert("authorization", format!("Bearer {ticket}").parse().unwrap());
    let (socket, _) = tokio_tungstenite::connect_async(request)
        .await
        .expect("a place for the call");
    let (mut to, mut from) = socket.split();
    let reading = {
        let counts = counts.clone();
        tokio::spawn(async move {
            while let Some(Ok(message)) = from.next().await {
                let Message::Text(text) = message else {
                    continue;
                };
                let message: Value = serde_json::from_str(text.as_str()).unwrap();
                match (message["type"].as_str(), message["state"].as_str()) {
                    (Some("result"), _) => {
                        let why = message["data"]["no_clip"].to_string();
                        *counts.no_clip.lock().unwrap().entry(why).or_default() += 1;
                    }
                    (Some("checks"), Some("paused")) => {
                        counts.paused.fetch_add(1, Ordering::Relaxed);
                    }
                    _ => {}
                };
            }
        })
    };
    let say = |kind: &str, at_ms: u64, data: Value| {
        Message::Text(
            json!({"v": 1, "seq": 1, "type": kind, "call": call_id, "at_ms": at_ms, "data": data})
                .to_string()
                .into(),
        )
    };
    let mut alive = to
        .send(say(
            "call.state",
            0,
            json!({"state": "live", "checks": "on"}),
        ))
        .await
        .is_ok();
    let mut every = interval(Duration::from_millis(100) / u32::try_from(speed).unwrap());
    every.set_missed_tick_behavior(MissedTickBehavior::Burst);
    let mut start_ms = 0;
    while alive && Instant::now() < until {
        every.tick().await;
        for side in [Side::Me, Side::Them] {
            let first = (start_ms / 20) as usize % voice.len();
            let packets: Vec<Packet> = voice[first..first + 5]
                .iter()
                .map(|bytes| Packet::new(Format::Opus, bytes).unwrap())
                .collect();
            let piece = write(side, start_ms, &packets).unwrap().as_ref().to_vec();
            let bytes = u64::try_from(piece.len()).unwrap();
            alive &= to.feed(Message::Binary(piece.into())).await.is_ok();
            counts.bytes.fetch_add(bytes, Ordering::Relaxed);
            counts.pieces.fetch_add(1, Ordering::Relaxed);
        }
        start_ms += 100;
        if start_ms % line_every_ms == 0 {
            let side = if (start_ms / line_every_ms).is_multiple_of(2) {
                "me"
            } else {
                "them"
            };
            let (id, text) = (
                format!("{side}-{}", start_ms / line_every_ms),
                "Seven thousand riyals, and the rest in March.",
            );
            let (from_ms, to_ms) = (start_ms - LINE_MS - 400, start_ms - 400);
            let words: Vec<Value> = text
                .split(' ')
                .map(
                    |word| json!({"text": word, "start_ms": from_ms, "end_ms": to_ms, "conf": 0.9}),
                )
                .collect();
            let line = json!({"id": id, "side": side, "rev": 1, "start_ms": from_ms, "end_ms": to_ms, "lang": "en", "heard": {"text": text}});
            let job = json!({"type": "job", "do": "second_ear", "call": call_id, "at_ms": start_ms,
                "data": {"line_id": id, "side": side, "start_ms": from_ms, "end_ms": to_ms, "lang": "en", "heard": text, "words": words, "facts": []}});
            for message in [
                say("line.final", start_ms, json!({ "line": line })),
                Message::Text(job.to_string().into()),
            ] {
                alive &= to.feed(message).await.is_ok();
            }
            counts.lines.fetch_add(1, Ordering::Relaxed);
        }
        alive &= to.flush().await.is_ok();
    }
    if !alive {
        counts.lost.fetch_add(1, Ordering::Relaxed);
    }
    let _ = to
        .send(say(
            "call.state",
            start_ms,
            json!({"state": "ended", "checks": "on"}),
        ))
        .await;
    let _ = tokio::time::timeout(Duration::from_secs(5), reading).await;
}

/// Asks for answers for `long`, on every session, and gives how long each took to its first word, in ms, sorted.
async fn ask(sockets: &mut [common::Socket], long: Duration) -> Vec<f64> {
    let until = Instant::now() + long;
    let asked = sockets.iter_mut().map(|socket| async move {
        let mut took = Vec::new();
        while Instant::now() < until {
            let started = Instant::now();
            common::send(socket, json!({"type": "help_now"})).await;
            let mut first = None;
            loop {
                let message = receive(socket).await;
                match message["type"].as_str() {
                    Some("token") if first.is_none() => first = Some(started.elapsed()),
                    Some("suggestion_end") => break,
                    Some("close" | "error") => panic!("an answer failed: {message}"),
                    _ => {}
                }
            }
            took.push(first.expect("a first word").as_secs_f64() * 1_000.0);
            sleep(Duration::from_millis(100)).await;
        }
        took
    });
    let mut all: Vec<f64> = futures_util::future::join_all(asked).await.concat();
    all.sort_by(f64::total_cmp);
    all
}

/// Lets `long` go by without a question, and goes on reading as an app does: a connection that answers no ping for a
/// minute is closed by the relay.
async fn quiet(sockets: &mut [common::Socket], long: Duration) {
    let until = Instant::now() + long;
    let reading = sockets.iter_mut().map(|socket| async move {
        while let Ok(read) = timeout_at(until.into(), socket.next()).await {
            match read {
                Some(Ok(Message::Close(why))) => panic!("a live session was closed: {why:?}"),
                Some(Ok(_)) => {}
                Some(Err(error)) => panic!("a live session was lost: {error}"),
                None => panic!("a live session is over"),
            }
        }
    });
    futures_util::future::join_all(reading).await;
}

fn at(sorted: &[f64], share: f64) -> f64 {
    sorted[((sorted.len() - 1) as f64 * share).round() as usize]
}

/// The memory in MB and the processor time in seconds of a process.
fn used(process: u32) -> (f64, f64) {
    let out = Command::new("ps")
        .args(["-o", "rss=,time=", "-p", &process.to_string()])
        .output()
        .unwrap();
    let out = String::from_utf8(out.stdout).unwrap();
    let mut parts = out.split_whitespace();
    let rss: f64 = parts.next().unwrap().parse().unwrap();
    let seconds = parts
        .next()
        .unwrap()
        .split(':')
        .fold(0.0, |all, part| all * 60.0 + part.parse::<f64>().unwrap());
    (rss / 1024.0, seconds)
}

/// The relay's process, and what it says in its log.
struct Relay(Child, std::thread::JoinHandle<String>);

impl Relay {
    /// Lets it end by itself, and adds up what it said of the lines without a clip.
    fn no_clip(mut self) -> BTreeMap<&'static str, u64> {
        let ended = Command::new("kill").arg(self.0.id().to_string()).status();
        assert!(ended.expect("kill").success());
        let log = std::mem::replace(&mut self.1, std::thread::spawn(String::new));
        let log = log.join().expect("its log");
        let mut sums = BTreeMap::new();
        for line in log.lines().filter(|line| line.contains("\"call_ended\"")) {
            let line: Value = serde_json::from_str(line).unwrap();
            for name in NO_CLIP {
                *sums.entry(name).or_default() += line[name].as_u64().unwrap();
            }
        }
        sums
    }
}

impl Drop for Relay {
    fn drop(&mut self) {
        let _ = self.0.kill();
        let _ = self.0.wait();
    }
}

/// The relay's settings with the calls switched on and a place for so many, and the ceiling for the sound of all calls.
fn settings_for(signer: &CallSigner, calls: u64) -> (String, u64) {
    let public = signer.public();
    let on = format!(
        "\nenabled = true\nkeys = [{{ kid = {:?}, alg = \"EdDSA\", public = {:?} }}]\n# The server signs",
        public.kid, public.public
    );
    let file = DEFAULT_CONFIG.replacen("\nenabled = false\n# The server signs", &on, 1);
    let file = file.replacen(
        "max_calls = 1000",
        &format!("max_calls = {}", calls.max(1_000)),
        1,
    );
    let usual = RelayConfig::built_in().calls.all_calls_bytes as u64;
    let all_bytes = setting("HEARING_ALL_BYTES", usual);
    let file = file.replacen(
        &format!("all_calls_bytes = {usual}"),
        &format!("all_calls_bytes = {all_bytes}"),
        1,
    );
    let set = RelayConfig::parse(&file).expect("settings").calls;
    assert!(set.enabled && set.all_calls_bytes as u64 == all_bytes);
    (file, all_bytes)
}

/// Starts the relay with the calls switched on. Also gives the ceiling for the sound of all calls.
fn start(signer: &CallSigner, calls: u64) -> (Relay, SocketAddr, u64) {
    let (file, all_bytes) = settings_for(signer, calls);
    let settings = std::env::temp_dir().join(format!(
        "assist-relay-hearing-load-{}.toml",
        std::process::id()
    ));
    std::fs::write(&settings, file).unwrap();
    let port = std::net::TcpListener::bind("127.0.0.1:0")
        .and_then(|l| l.local_addr())
        .unwrap()
        .port();
    let addr = SocketAddr::from(([127, 0, 0, 1], port));
    let mut child = Command::new(env!("CARGO_BIN_EXE_assist-relay"))
        .env_remove("RELAY_SERVER_URL")
        .env_remove("RELAY_PACK_DIR")
        .envs([
            ("RELAY_SECRET", SECRET),
            ("RELAY_PROVIDERS", "mock"),
            ("RELAY_LOG", "info"),
        ])
        .env("RELAY_BIND", addr.to_string())
        .env("RELAY_CONFIG", &settings)
        .stdout(Stdio::piped())
        .spawn()
        .expect("the relay starts");
    let mut out = BufReader::new(child.stdout.take().unwrap());
    let mut said = String::new();
    while !said.contains("\"listening\"") {
        assert!(out.read_line(&mut said).unwrap() > 0, "it stopped: {said}");
    }
    let log = std::thread::spawn(move || {
        let mut log = String::new();
        let _ = out.read_to_string(&mut log);
        log
    });
    let _ = std::fs::remove_file(&settings);
    (Relay(child, log), addr, all_bytes)
}

#[tokio::test(flavor = "multi_thread")]
#[ignore = "a load test: see the top of this file"]
async fn calls_keep_their_memory_flat_and_the_live_answers_fast() {
    let _alone = ALONE.lock().await;
    let (calls, secs) = (setting("HEARING_CALLS", 250), setting("HEARING_SECS", 50));
    let talk = Talk {
        speed: setting("HEARING_SPEED", 4),
        line_every_ms: setting("HEARING_LINE_MS", 10_000),
    };
    let speed = talk.speed;
    // People do not all begin to speak at the same moment: the calls start one after the other, or some at a time, and so
    // do their lines.
    let together = setting("HEARING_TOGETHER", 1);
    let between = Duration::from_millis(talk.line_every_ms / speed) / u32::try_from(calls).unwrap();
    // Both sides of the last call with their 90 seconds full.
    let full = Duration::from_millis((90_000 + talk.line_every_ms) / speed);
    let long = Duration::from_secs(secs);
    assert!(
        long > full + Duration::from_secs(20),
        "the calls must run on after their 90 seconds are full"
    );
    let voice = Arc::new(voice());
    let signer = CallSigner::new("load", &[5; 32]).unwrap();
    let (relay, addr, all_bytes) = start(&signer, calls);
    let process = relay.0.id();

    let mut sockets = Vec::new();
    for n in 0..ASKING {
        // Longer than the run: nobody fetches a new ticket here.
        let mut claims = claims(&format!("s-{n}"));
        claims.exp = claims.iat + MAX_TTL_SECS;
        let mut socket = common::open(addr, Some(&sign(&claims)))
            .await
            .expect("live answers");
        assert_eq!(receive(&mut socket).await["type"], "ready");
        sockets.push(socket);
    }
    ask(&mut sockets, Duration::from_secs(3)).await;
    let before = ask(&mut sockets, Duration::from_secs(15)).await;
    let (quiet_mb, _) = used(process);

    let counts = Arc::new(Counts::default());
    let started = Instant::now();
    let until = started + long;
    let running: Vec<_> = (0..calls)
        .map(|n| {
            let now = unix_now();
            let ticket = signer.sign(&CallClaims {
                iss: "echoledger".into(),
                aud: CALL_AUDIENCE.into(),
                sub: format!("user-{n}"),
                ws: "ws-1".into(),
                sid: format!("c-{n}"),
                dev: "d-1".into(),
                n: 1,
                rights: Some(vec!["ear2".into()]),
                iat: now,
                exp: now + 900,
                jti: "t-1".into(),
                role: None,
                cents: None,
                file_id: None,
                file_v: None,
            });
            let call = call(
                addr,
                ticket,
                format!("c_{n}"),
                voice.clone(),
                talk,
                until,
                counts.clone(),
            );
            tokio::spawn(async move {
                sleep(between * u32::try_from(n / together * together).unwrap()).await;
                call.await;
            })
        })
        .collect();

    // The memory once a second, and the answers from the moment every call has its 90 seconds.
    let memory = tokio::spawn(async move {
        let mut seen = Vec::new();
        while Instant::now() < until {
            sleep(Duration::from_secs(1)).await;
            seen.push((started.elapsed(), used(process)));
        }
        seen
    });
    quiet(&mut sockets, full + Duration::from_secs(3)).await;
    let during = ask(
        &mut sockets,
        until
            .saturating_duration_since(Instant::now())
            .saturating_sub(Duration::from_secs(1)),
    )
    .await;
    let memory = memory.await.unwrap();
    for call in running {
        call.await.unwrap();
    }
    quiet(&mut sockets, Duration::from_secs(2)).await;
    let (after_mb, _) = used(process);
    let after = ask(&mut sockets, Duration::from_secs(15)).await;

    let filled: Vec<&(Duration, (f64, f64))> = memory
        .iter()
        .filter(|(at, _)| *at > full + Duration::from_secs(3))
        .collect();
    let (first, last) = (filled[0], filled[filled.len() - 1]);
    let most = memory.iter().map(|(_, (mb, _))| *mb).fold(0.0, f64::max);
    let processors = (last.1.1 - first.1.1) / (last.0 - first.0).as_secs_f64();
    let load = |counter: &AtomicU64| counter.load(Ordering::Relaxed);
    let (paused, lost) = (
        counts.paused.load(Ordering::Relaxed),
        counts.lost.load(Ordering::Relaxed),
    );
    let lines = load(&counts.lines);
    println!(
        "{calls} calls at {speed} times the speed of speech for {secs} s, {together} speak at once: {} pieces, {lines} lines, {:.0} lines a second",
        load(&counts.pieces),
        lines as f64 / long.as_secs_f64()
    );
    let heard = counts.no_clip.lock().unwrap().clone();
    let without: u64 = heard.values().sum();
    let reasons = relay.no_clip();
    println!(
        "lines without a clip: {without}; the apps heard {heard:?}; the relay's reasons {reasons:?}"
    );
    println!("checks paused {paused} times, connections lost {lost}");
    // 90 seconds of both sides are 1,800 pieces, each with 10 bytes before its sound.
    let sound = (load(&counts.bytes) / load(&counts.pieces).max(1) - 10) * 1_800 * calls;
    println!(
        "sound with every call full: {} MB, the ceiling: {} MB",
        sound / 1_048_576,
        all_bytes / 1_048_576
    );
    let every_5_s: Vec<String> = memory
        .iter()
        .step_by(5)
        .map(|(_, (mb, _))| format!("{mb:.0}"))
        .collect();
    println!("memory every 5 s: {} MB", every_5_s.join(" "));
    println!(
        "memory: {quiet_mb:.0} MB before, {:.0} MB with every call full, {:.0} MB at the end, {most:.0} MB at most, {after_mb:.0} MB after",
        first.1.0, last.1.0
    );
    println!("processors in use with every call full: {processors:.2}");
    for (when, times) in [("before", &before), ("during", &during), ("after", &after)] {
        println!(
            "first word of a live answer {when}: p50 {:.1} ms, p95 {:.1} ms, {} answers",
            at(times, 0.5),
            at(times, 0.95),
            times.len()
        );
    }

    println!(
        "| calls | speak at once | ceiling | memory at most | for each call | answer p95 before | during | after | paused | lines without a clip | why |"
    );
    println!(
        "| {calls} | {together} | {} MB | {most:.0} MB | {:.2} MB | {:.0} ms | {:.0} ms | {:.0} ms | {paused} | {:.2} % | {reasons:?} |",
        all_bytes / 1_048_576,
        (last.1.0 - quiet_mb) / calls as f64,
        at(&before, 0.95),
        at(&during, 0.95),
        at(&after, 0.95),
        without as f64 * 100.0 / lines.max(1) as f64
    );

    // From the middle of the run to its end: ten measurements each, because one alone jumps.
    let half = memory.len().max(20) / 2;
    let second_half = &memory[half.max(memory.len() - filled.len())..];
    let some = (second_half.len() / 2).clamp(1, 10);
    let mean = |part: &[(Duration, (f64, f64))]| {
        part.iter().map(|(_, (mb, _))| mb).sum::<f64>() / part.len() as f64
    };
    let (middle_mb, end_mb) = (
        mean(&second_half[..some]),
        mean(&second_half[second_half.len() - some..]),
    );
    println!(
        "memory from the middle to the end: {middle_mb:.1} to {end_mb:.1} MB, {:+.1} %",
        (end_mb / middle_mb - 1.0) * 100.0
    );

    let limit_mb = 2_048.0;
    assert_eq!(lost, 0, "connections");
    assert!(most < 0.8 * limit_mb, "{most:.0} MB");
    assert!(
        end_mb <= middle_mb * 1.03,
        "it grows: {middle_mb:.0} to {end_mb:.0} MB"
    );
    if sound <= all_bytes {
        assert_eq!(paused, 0, "checks paused");
        assert!(
            without * 100 <= lines,
            "{without} of {lines} lines without a clip"
        );
    } else if sound > all_bytes / 100 * 110 {
        assert!(
            paused > 0,
            "more sound than the ceiling, and no call paused"
        );
    }
    // The machine has other work too: the slower of the two quiet times counts.
    for share in [0.5, 0.95] {
        let quiet = at(&before, share).max(at(&after, share));
        assert!(
            at(&during, share) <= quiet * 1.1,
            "p{:.0}: {:.1} ms, {quiet:.1} ms without calls",
            share * 100.0,
            at(&during, share)
        );
    }
}

// ---- every part on ----

/// What is said in a call with every part on, one line after the other, and then again from the start: both sides, names,
/// numbers, two prices that are not those of the file, a deal that is read back, and a number that two ears hear differently.
/// Everything is invented.
struct Said {
    side: Side,
    text: &'static str,
    /// What a second engine hears.
    again: &'static str,
    /// What our user presses 0.9 s after it.
    press: Option<&'static str>,
}

const fn said(side: Side, text: &'static str) -> Said {
    Said {
        side,
        text,
        again: text,
        press: None,
    }
}

const TALK: [Said; 16] = [
    said(Side::Them, "Good morning, how is the family?"),
    said(Side::Me, "All well, let us talk about the website."),
    Said {
        press: Some("agreed.read_back"),
        ..said(Side::Them, "The website is 6,000 riyals.")
    },
    said(Side::Me, "The website is 6,000 riyals."),
    said(Side::Them, "Yes, that works."),
    said(Side::Me, "Good, then we start after the holidays."),
    Said {
        again: "The app is 50,000 riyals.",
        ..said(Side::Them, "The app is 15,000 riyals.")
    },
    said(Side::Me, "Did you send the pictures to Nadia?"),
    said(Side::Them, "Karim has the pictures, and Nadia has the words."),
    said(Side::Me, "And who looks after the domain?"),
    said(Side::Them, "The website is 7,000 riyals."),
    Said {
        press: Some("say.missed"),
        ..said(Side::Me, "That is new to me.")
    },
    said(Side::Them, "Then the website is 6,000 riyals again."),
    said(Side::Me, "Thank you, that is better."),
    said(Side::Them, "The app is 16,000 riyals."),
    said(Side::Me, "Let us speak again next week."),
];
/// From the beginning of a line to that of the next one, and how long it is spoken.
const EVERY_MS: u64 = 3_600;
const SPOKEN_MS: u64 = 2_400;
/// Nobody speaks in the first moment of a call.
const FIRST_MS: u64 = 600;

/// Each line has a tone of its own, so that an engine that only pretends can hear which one it is.
fn tone_hz(line: usize) -> usize {
    300 + 100 * line
}

/// Which line this is, by its tone. `None`: nobody speaks in it.
fn line_of(samples: &[i16]) -> Option<usize> {
    let mut tones: Vec<usize> = samples
        .chunks_exact(1_600)
        .filter(|part| part.iter().filter(|sample| sample.unsigned_abs() > 2_000).count() > 800)
        // A tone goes through zero twice in each of its waves, and this is a tenth of a second.
        .map(|part| {
            let through = part.windows(2).filter(|two| (two[0] < 0) != (two[1] < 0));
            through.count() * 5
        })
        .collect();
    tones.sort_unstable();
    let tone = *tones.get(tones.len() / 2)?;
    Some((tone + 50).checked_sub(tone_hz(0))? / 100).filter(|line| *line < TALK.len())
}

/// 100 ms of the tone of a line, or of a quiet room. Each tone has whole waves in it, so the pieces fit together.
fn packed(line: Option<usize>) -> Vec<Vec<u8>> {
    let mut encoder = Encoder::new(Format::Opus).unwrap();
    let packets: Vec<Vec<u8>> = (0..15usize)
        .map(|packet| {
            let samples = std::array::from_fn(|n| {
                let at = (packet * 320 + n) as f32 / 16_000.0;
                let wave = |hz: usize| (at * hz as f32 * std::f32::consts::TAU).sin();
                line.map_or(wave(100) * 20.0, |line| wave(tone_hz(line)) * 9_000.0) as i16
            });
            encoder.encode(&samples).unwrap().as_ref().to_vec()
        })
        .collect();
    packets[10..].to_vec()
}

/// One message with 100 ms of sound.
fn sound_of(side: Side, start_ms: u64, packets: &[Vec<u8>]) -> Vec<u8> {
    let packets: Vec<Packet> = packets
        .iter()
        .map(|bytes| Packet::new(Format::Opus, bytes).unwrap())
        .collect();
    write(side, start_ms, &packets).unwrap().as_ref().to_vec()
}

#[test]
fn an_engine_that_pretends_hears_which_line_it_is() {
    for line in 0..TALK.len() {
        let (tone, quiet) = (packed(Some(line)), packed(None));
        let mut ring = madad_sound::Ring::new();
        for piece in 0..30 {
            let packets = if (4..26).contains(&piece) { &tone } else { &quiet };
            let bytes = sound_of(Side::Them, piece * 100, packets);
            ring.push(madad_sound::frame::read(&bytes).unwrap()).unwrap();
        }
        let clip = ring.cut(Side::Them, 400, 2_600, 200, 200).unwrap();
        assert_eq!(line_of(clip.samples()), Some(line), "{} Hz", tone_hz(line));
        let nobody = ring.cut(Side::Them, 0, 300, 0, 0).unwrap();
        assert_eq!(line_of(nobody.samples()), None);
    }
}

// ---- the relay of this test, in a process of its own

/// How many questions a company has open at the same moment: each needs a connection.
#[derive(Debug, Default)]
struct Open {
    now: AtomicUsize,
    most: AtomicUsize,
}

struct Holds<'a>(&'a Open);

impl Open {
    fn one(&self) -> Holds<'_> {
        let now = self.now.fetch_add(1, Ordering::SeqCst) + 1;
        self.most.fetch_max(now, Ordering::SeqCst);
        Holds(self)
    }
}

impl Drop for Holds<'_> {
    fn drop(&mut self) {
        self.0.now.fetch_sub(1, Ordering::SeqCst);
    }
}

type AllOpen = Arc<Mutex<BTreeMap<&'static str, Arc<Open>>>>;

/// An engine or a judge that only pretends.
#[derive(Debug)]
struct Pretends {
    info: &'static Info,
    after: Duration,
    open: Arc<Open>,
}

impl ClipEngine for Pretends {
    fn info(&self) -> &'static Info {
        self.info
    }

    fn hear<'a>(&'a self, clip: &'a Clip, ask: &'a Ask<'a>) -> Pending<'a, Result<Heard, EngineError>> {
        Box::pin(async move {
            let _open = self.open.one();
            sleep(self.after).await;
            Ok(Heard {
                engine: self.info.id,
                model: self.info.models[0],
                text: line_of(clip.samples()).map_or("", |line| TALK[line].again).to_owned(),
                words: Vec::new(),
                confidence: None,
                ms: self.after.as_millis() as u64,
                billed_ms: clip.ms(),
                cost_micro_usd: self.info.price.sound_cost(clip.ms(), ask.terms.len()),
                terms_dropped: 0,
            })
        })
    }

    fn set_enabled(&self, _: bool) {}

    fn copies_gone(&self, _: Duration) -> Pending<'_, bool> {
        Box::pin(async { true })
    }

    fn copies_left(&self) -> u64 {
        0
    }

    fn give_way(&self, _: Duration) {}
}

impl Judge for Pretends {
    fn info(&self) -> &'static Info {
        self.info
    }

    /// It hears what was really said.
    fn decide<'a>(&'a self, clip: &'a Clip, ask: &'a JudgeAsk<'a>) -> Pending<'a, Result<Verdict, EngineError>> {
        Box::pin(async move {
            let _open = self.open.one();
            sleep(self.after).await;
            let number = |text: &str| text.split(' ').find(|word| word.contains(',')).map(str::to_owned);
            let truth = line_of(clip.samples()).and_then(|line| number(TALK[line].text));
            let choice = match truth {
                Some(truth) if ask.a.contains(&truth) => Choice::A,
                Some(truth) if ask.b.contains(&truth) => Choice::B,
                _ => Choice::CannotTell,
            };
            Ok(Verdict {
                judge: self.info.id,
                model: self.info.models[0],
                choice,
                ms: self.after.as_millis() as u64,
                cost_micro_usd: 1_000,
            })
        })
    }

    fn set_enabled(&self, _: bool) {}

    fn give_way(&self, _: Duration) {}
}

/// The relay of the test below. The test starts its own program again with this one test, so that the memory of the process is
/// the relay's and nobody else's. Whoever runs it alone runs nothing.
#[test]
#[ignore = "the load test starts it as its relay"]
fn the_relay_with_every_part() {
    let Ok(at) = std::env::var("HEARING_RELAY") else {
        return;
    };
    let at: Value = serde_json::from_str(&at).unwrap();
    assist_relay::logging::init("info");
    assist_relay::runtime().unwrap().block_on(every_part(&at));
}

async fn every_part(at: &Value) {
    let text = |name: &str| at[name].as_str().unwrap();
    let ms = |name: &str| Duration::from_millis(at[name].as_u64().unwrap());
    let mut config = RelayConfig::parse(text("config")).expect("settings");
    config.calls.enabled = true;
    // Only the money of all calls together is raised: here it is the load that is measured.
    (config.again.usd_per_person, config.again.usd_per_day) = (1_000_000.0, 1_000_000.0);
    let config = Arc::new(Shared::new(config));

    let open = AllOpen::default();
    let (ears_after, judge_after) = (ms("ears_ms"), ms("judge_ms"));
    let pretends = |after: Duration| {
        let open = open.clone();
        move |id: &str| {
            let info = registry::info(id).unwrap();
            let open = open.lock().unwrap().entry(info.id).or_default().clone();
            Arc::new(Pretends { info, after, open })
        }
    };
    let (engine, judge) = (pretends(ears_after), pretends(judge_after));
    let set = config.get();
    let ears = Arc::new(SecondEars::made_by(
        set.ears.clone(),
        set.again.clone(),
        Box::new(move |id, _, _| Ok(engine(id))),
        Box::new(move |id, _, _| Ok(judge(id))),
    ));
    let companies = ["azure_mai", "openai", "groq", "gemini"];
    let keys: serde_json::Map<String, Value> = companies
        .iter()
        .map(|company| ((*company).to_owned(), json!({"key": "made-up-key"})))
        .collect();
    ears.take_keys(serde_json::from_value(json!({ "keys": keys })).unwrap());

    let kit = Arc::new(Kit::at(text("model"), config.clone(), Arc::new(LogCosts)));
    kit.take_key(Some(Secret::new("made-up-key")));
    kit.take_rows(&serde_json::from_value(at["rows"].clone()).unwrap());
    let api = Arc::new(InternalApi::new(text("server"), vec![Secret::new(SECRET)]).unwrap());
    let calls = Calls::with_checks(config.clone(), "echoledger", ears, kit);
    calls.fetch_packs(api.clone());
    calls.save_agreements(api);

    let parts = assist_relay::Parts {
        providers: Providers::mock_service(&set),
        config,
        pack: Pack::built_in(),
        telemetry: Arc::new(LogSink),
        reports: Arc::new(NoReports),
        secrets: vec![Secret::new(SECRET)],
        issuer: "echoledger".into(),
    };
    let state = AppState {
        calls: calls.clone(),
        ..assist_relay::app_state(parts)
    };
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    println!("{}", json!({"event": "listening", "addr": listener.local_addr().unwrap()}));
    // What the relay holds, twice a second.
    tokio::spawn(async move {
        let mut every = interval(Duration::from_millis(500));
        loop {
            every.tick().await;
            let most: BTreeMap<&str, usize> = open
                .lock()
                .unwrap()
                .iter()
                .map(|(id, open)| (*id, open.most.load(Ordering::SeqCst)))
                .collect();
            let tasks = tokio::runtime::Handle::current().metrics().num_alive_tasks();
            println!(
                "{}",
                json!({"event": "inside", "calls": calls.len(), "held": calls.held_bytes(), "tasks": tasks, "most": most})
            );
        }
    });
    let over = async {
        let mut asked = tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate()).unwrap();
        asked.recv().await;
    };
    assist_relay::server::serve(listener, state, over).await.unwrap();
}

// ---- the model and the server, which only pretend

#[derive(Default)]
struct Outside {
    model: Open,
    server: Open,
    model_ms: u64,
    /// More questions than this at the same moment, and the company says "too many".
    model_at_once: usize,
    saved: AtomicUsize,
}

/// The small model: what a number of a line is for.
async fn the_model(Of(outside): Of<Arc<Outside>>, body: String) -> Response {
    let _open = outside.model.one();
    if outside.model.now.load(Ordering::SeqCst) > outside.model_at_once {
        return StatusCode::TOO_MANY_REQUESTS.into_response();
    }
    sleep(Duration::from_millis(outside.model_ms)).await;
    let asked: Value = serde_json::from_str(&body).unwrap();
    let call = asked["messages"][0]["content"][1]["text"].as_str().unwrap_or_default();
    let call: Value = call
        .split_once("<call>\n")
        .and_then(|(_, rest)| rest.split_once("\n</call>"))
        .map_or(Value::Null, |(call, _)| serde_json::from_str(call).unwrap());
    let line = call["line"]["text"].as_str().unwrap_or_default();
    let topic = if line.contains("app") { "t-app" } else { "t-website" };
    let facts: Vec<Value> = line
        .contains("riyals")
        .then(|| json!({"f": "f1", "topic": topic, "is": "total", "use": "now", "covers": []}))
        .into_iter()
        .collect();
    let look = json!({"act": if facts.is_empty() { "statement" } else { "offer" }, "use": "now", "facts": facts, "includes": [],
        "new_topics": [], "asks_me": false, "answer_from": "none"});
    let usage = json!({"input_tokens": 310, "cache_creation_input_tokens": 0, "cache_read_input_tokens": 2_400, "output_tokens": 75});
    json!({"id": "msg_1", "type": "message", "role": "assistant", "model": MODEL, "content": [{"type": "text", "text": look.to_string()}],
        "stop_reason": "end_turn", "usage": usage})
    .to_string()
    .into_response()
}

/// The file of an invented supplier, as large as that of a person one works with for a year: 40 topics with their proof, 60
/// names and 10 rules of our own. Only the website and the app are spoken of.
fn pack_of(user: &str) -> Value {
    let topic = |id: &str, name: &str, word: &str, price: u32| {
        let quote = format!("{name}: {price} riyals, paid in two halves, the second one when it is finished and both have looked at it");
        json!({"id": id, "kind": "price", "names": {"en": name, "ar": name, "ur": name}, "words": {"en": [word]},
            "deal": {"value": {"kind": "amount", "value": price, "unit": "SAR"},
                     "proof": [{"kind": "document", "file_id": format!("f-{id}"), "name": "offer.pdf", "page": 2, "quote": quote, "quote_lang": "en", "confirmed": true}]}})
    };
    let mut topics = vec![topic("t-website", "Website", "website", 5_000), topic("t-app", "App", "app", 15_000)];
    topics.extend((3..=40).map(|n| topic(&format!("t-{n}"), &format!("Part number {n}"), &format!("part{n}"), 1_000 + n)));
    let names: Vec<Value> = (0..60)
        .map(|n| {
            let name = match n {
                0 => "Nadia".to_owned(),
                1 => "Karim".to_owned(),
                n => format!("Invented Person {n}"),
            };
            json!({"id": format!("n-{n}"), "kind": "person", "en": name, "ar": name, "ur": name})
        })
        .collect();
    let rules: Vec<Value> = (3..13)
        .map(|n| json!({"id": format!("r-{n}"), "topic": format!("t-{n}"), "kind": "price", "op": "at_most", "value": {"kind": "amount", "value": 9_000, "unit": "SAR"}, "text": "an invented rule"}))
        .collect();
    json!({"pack": "1.0", "version": 1, "workspace_id": "ws-1", "user_id": user, "file_id": "p_1", "kind": "supplier",
        "money": {"bare": "SAR", "riyal": "SAR", "dollar": "USD"}, "topics": topics, "names": names, "private": {"rules": rules}})
}

async fn the_pack(Of(outside): Of<Arc<Outside>>, body: String) -> String {
    let _open = outside.server.one();
    let asked: Value = serde_json::from_str(&body).unwrap();
    let user = asked["call"].as_str().unwrap().replacen("c-", "user-", 1);
    pack_of(&user).to_string()
}

async fn the_agreement(Of(outside): Of<Arc<Outside>>) -> String {
    let _open = outside.server.one();
    outside.saved.fetch_add(1, Ordering::SeqCst);
    json!({"saved": true, "agreement": "01J", "version": 1}).to_string()
}

// ---- the apps

/// What all apps saw.
#[derive(Default)]
struct Seen {
    /// How long each thing took after the end of its line, in ms.
    took: Mutex<BTreeMap<&'static str, Vec<f64>>>,
    /// What gave way: how often, and when first, in seconds after the start.
    gave_way: Mutex<BTreeMap<String, (u64, f64)>>,
    lines: AtomicUsize,
    lost: AtomicUsize,
}

impl Seen {
    fn took(&self, what: &'static str, ms: f64) {
        self.took.lock().unwrap().entry(what).or_default().push(ms);
    }

    fn gave_way(&self, what: &str, since: Instant) {
        let first = since.elapsed().as_secs_f64();
        let mut all = self.gave_way.lock().unwrap();
        all.entry(what.to_owned()).or_insert((0, first)).0 += 1;
    }
}

type Socket = tokio_tungstenite::WebSocketStream<tokio_tungstenite::MaybeTlsStream<tokio::net::TcpStream>>;

/// The app of one call: its real record on this side, the relay on the other.
struct App {
    record: String,
    keeper: Keeper,
    socket: Socket,
    /// The beginning of this call, and of the whole test.
    began: Instant,
    all_began: Instant,
    wants_sound: bool,
    /// Where each line ended.
    ends: BTreeMap<String, u64>,
    pressed_at: Option<u64>,
    seen: Arc<Seen>,
    alive: bool,
}

impl App {
    async fn new(addr: SocketAddr, ticket: String, n: u64, seen: Arc<Seen>, all_began: Instant) -> Self {
        let mut request = format!("ws://{addr}/v1/call").into_client_request().unwrap();
        request
            .headers_mut()
            .insert("authorization", format!("Bearer {ticket}").parse().unwrap());
        let (socket, _) = tokio_tungstenite::connect_async(request).await.expect("a place for the call");
        let record = format!("c_{n}");
        let state = json!({"contract": "1.1.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "en"}, "them": {"lang": "en"}}, "file_id": "p_1"});
        let first = Now { steady_ms: 1_000_000, rec_ms: 0 };
        let settings = Settings { hear_all_of_me: true };
        let (keeper, out) = Keeper::new(&record, first, serde_json::from_value(state).unwrap(), settings);
        let mut app = App {
            record,
            keeper,
            socket,
            began: Instant::now(),
            all_began,
            wants_sound: false,
            ends: BTreeMap::new(),
            pressed_at: None,
            seen,
            alive: true,
        };
        let ready = app.socket.next().await.unwrap().unwrap();
        app.on_message(ready).await;
        app.give(out).await;
        let names: Vec<Value> = ["Nadia", "Karim", "Nordlicht"]
            .iter()
            .enumerate()
            .map(|(n, name)| json!({"id": format!("n-{n}"), "kind": "person", "forms": [name]}))
            .collect();
        app.send(&json!({"type": "names", "call": app.record, "at_ms": 0, "data": {"names": names}})).await;
        app
    }

    fn at_ms(&self) -> u64 {
        self.began.elapsed().as_millis() as u64
    }

    fn now(&self) -> Now {
        let at = self.at_ms();
        Now { steady_ms: 1_000_000 + at, rec_ms: at }
    }

    async fn send(&mut self, message: &Value) {
        self.alive &= self.socket.send(Message::Text(message.to_string().into())).await.is_ok();
    }

    /// What the record says goes to the windows, which here only look at the clock, and to the relay; its jobs go to the relay.
    async fn give(&mut self, out: Vec<Out>) {
        for out in out {
            let (job, data) = match out {
                Out::Send(message) => {
                    self.look_at(message.kind, &message.json);
                    self.alive &= self.socket.send(Message::Text(message.json.to_string().into())).await.is_ok();
                    continue;
                }
                Out::Do(Job::SecondEar(job)) => ("second_ear", json!(job)),
                Out::Do(Job::ListenAgain(job)) => ("listen_again", json!(job)),
                Out::Do(Job::StopListening { line_id, fact_id, round }) => {
                    ("stop_listening", json!({"line_id": line_id, "fact_id": fact_id, "round": round}))
                }
                Out::Do(Job::Command(command)) => ("command", json!(command)),
                Out::Do(_) => continue,
            };
            let message = json!({"type": "job", "call": self.record, "at_ms": self.at_ms(), "do": job, "data": data});
            self.send(&message).await;
        }
    }

    /// The windows get this message now.
    fn look_at(&mut self, kind: &'static str, json: &str) {
        let is_timed = matches!(kind, "line.final" | "line.settled" | "fact.checking" | "fact.ask" | "check.card" | "agreed.changed" | "say.text");
        if !is_timed {
            return;
        }
        let message: Value = serde_json::from_str(json).unwrap();
        let (now, data) = (self.at_ms(), &message["data"]);
        let after = |end: Option<&u64>| end.map(|end| now.saturating_sub(*end) as f64);
        let line = &data["line"];
        let of_line = line["id"].as_str().and_then(|id| self.ends.get(id));
        match kind {
            "line.final" => {
                let end = line["end_ms"].as_u64().unwrap();
                self.ends.insert(line["id"].as_str().unwrap().to_owned(), end);
                self.seen.lines.fetch_add(1, Ordering::Relaxed);
                self.seen.took("the caption", (now - end) as f64);
            }
            "line.settled" => {
                if line["ears"] == 1 {
                    self.seen.gave_way("a line that only one ear heard", self.all_began);
                }
                if let Some(ms) = after(of_line) {
                    self.seen.took("a line that is settled", ms);
                }
            }
            "fact.checking" => {
                if let Some(ms) = after(of_line) {
                    self.seen.took("the red line", ms);
                }
            }
            "fact.ask" => self.seen.gave_way("a question with both readings", self.all_began),
            "check.card" if data["card"]["check"] != 9 => {
                let line = data["card"]["why"]["line_id"].as_str();
                if let Some(ms) = after(line.and_then(|line| self.ends.get(line))) {
                    self.seen.took("a card", ms);
                }
            }
            "agreed.changed" if data["state"] == "agreed" => {
                if let Some(ms) = after(self.ends.values().max()) {
                    self.seen.took("a yes that is agreed", ms);
                }
            }
            "say.text" if json.contains(r#""purpose":"missed""#) => {
                if let Some(ms) = self.pressed_at.take().map(|pressed| (now - pressed) as f64) {
                    self.seen.took("what did I miss", ms);
                }
            }
            _ => {}
        }
    }

    async fn put(&mut self, name: &str, data: Value) {
        let input: Input = serde_json::from_value(json!({"in": name, "data": data})).unwrap();
        let out = self.keeper.take(self.now(), input);
        self.give(out).await;
    }

    async fn on_message(&mut self, message: Message) {
        let Message::Text(text) = message else {
            return;
        };
        let said: Value = serde_json::from_str(text.as_str()).unwrap();
        match said["type"].as_str().unwrap() {
            "ready" | "ticket" => self.wants_sound = said["sound"] == true,
            "checks" => {
                let code = format!("the checks, {}", said["code"].as_str().unwrap_or("?"));
                self.seen.gave_way(&code, self.all_began);
            }
            "result" => {
                let mut data = said["data"].clone();
                if let Some(why) = data.get("no_clip") {
                    self.seen.gave_way(&format!("a clip, {}", why.as_str().unwrap()), self.all_began);
                    return;
                }
                match said["of"].as_str().unwrap() {
                    "ear2" => {
                        (data["line_id"], data["made_from"]) = (said["line_id"].clone(), said["text"].clone());
                        self.put("settled", data).await;
                    }
                    of => self.put(&of.to_owned(), data).await,
                }
            }
            _ => {}
        }
    }

    /// The live engine ends a line. The words are there at once: how long that engine takes is not measured here.
    async fn ends(&mut self, line: &Said, start_ms: u64) {
        let side = if line.side == Side::Me { "me" } else { "them" };
        let words: Vec<Value> = line.text.split(' ').map(|word| json!({"text": word, "conf": 0.97})).collect();
        let end = json!({"side": side, "ear_line": start_ms, "start_ms": start_ms, "end_ms": start_ms + SPOKEN_MS, "text": line.text,
            "words": words, "conf": 0.9, "lang": "en"});
        self.put("end", end).await;
    }

    /// 100 ms of the call: the sound of both sides, and what happens in them.
    async fn piece(&mut self, start_ms: u64, sound: &Sound) {
        let line = start_ms.checked_sub(FIRST_MS).map(|at| (at / EVERY_MS, at % EVERY_MS));
        let speaks = line.filter(|(_, at)| *at < SPOKEN_MS).map(|(n, _)| n as usize % TALK.len());
        if self.wants_sound {
            for side in [Side::Me, Side::Them] {
                let packets = match speaks.filter(|n| TALK[*n].side == side) {
                    Some(n) => &sound.lines[n],
                    None => &sound.quiet,
                };
                let piece = sound_of(side, start_ms, packets);
                self.alive &= self.socket.send(Message::Binary(piece.into())).await.is_ok();
            }
        }
        // A piece is sent when it is over, so the line is over with its last one.
        let Some((n, at)) = line else {
            return;
        };
        let said = &TALK[n as usize % TALK.len()];
        if at == SPOKEN_MS - 100 {
            self.ends(said, FIRST_MS + n * EVERY_MS).await;
        }
        if let (true, Some(command)) = (at == SPOKEN_MS + 800, said.press) {
            if command == "say.missed" {
                if self.pressed_at.replace(self.at_ms()).is_some() {
                    self.seen.gave_way("what did I miss, no answer", self.all_began);
                }
            }
            let id = format!("k-{}", self.at_ms());
            self.put("command", json!({"command": command, "command_id": id, "call": self.record, "data": {}})).await;
        }
    }

    async fn talk(mut self, until: Instant, sound: Arc<Sound>) {
        let mut sent = 0;
        while self.alive && Instant::now() < until {
            let piece_at = self.began + Duration::from_millis((sent + 1) * 100);
            let due = self.keeper.next_ms().map(|due| self.began + Duration::from_millis(due.saturating_sub(1_000_000)));
            let wake = due.map_or(piece_at, |due| due.min(piece_at));
            match timeout_at(wake.into(), self.socket.next()).await {
                Ok(Some(Ok(message))) => self.on_message(message).await,
                Ok(_) => self.alive = false,
                Err(_) => {
                    let out = self.keeper.tick(self.now());
                    self.give(out).await;
                    if Instant::now() >= piece_at {
                        self.piece(sent * 100, &sound).await;
                        sent += 1;
                    } else {
                        // The record's clock counts whole milliseconds.
                        sleep(Duration::from_millis(1)).await;
                    }
                }
            }
        }
        if !self.alive {
            self.seen.lost.fetch_add(1, Ordering::Relaxed);
        }
        self.put("call", json!({"state": "ended"})).await;
        let goodbye = async { while let Some(Ok(_)) = self.socket.next().await {} };
        let _ = tokio::time::timeout(Duration::from_secs(5), goodbye).await;
    }
}

/// The sound of every line, and of a quiet room.
struct Sound {
    lines: Vec<Vec<Vec<u8>>>,
    quiet: Vec<Vec<u8>>,
}

// ---- the test

/// What the relay's process says of itself, and what its log says.
#[derive(Default)]
struct Told {
    /// The newest `inside`.
    inside: Value,
    /// The most tasks at once.
    most_tasks: u64,
    /// How long each question to the small model took, and how those ended that had no answer.
    looks_ms: Vec<f64>,
    looks: BTreeMap<String, u64>,
    /// Why lines had no clip.
    no_clip: BTreeMap<&'static str, u64>,
    warned: BTreeMap<String, u64>,
}

impl Told {
    fn line(&mut self, line: &str) {
        let Ok(line) = serde_json::from_str::<Value>(line) else {
            return;
        };
        match line["event"].as_str().unwrap_or_default() {
            "inside" => {
                self.most_tasks = self.most_tasks.max(line["tasks"].as_u64().unwrap());
                self.inside = line;
            }
            "checks_cost" => self.looks_ms.extend(line["total_ms"].as_f64()),
            // `LookCounts { sent: 12, answered: 11, late: 1, ... }`
            "checks_ended" => {
                let sent = line["sent"].as_str().unwrap_or_default();
                let counts = sent.trim_start_matches("LookCounts { ").trim_end_matches(" }");
                for (name, count) in counts.split(", ").filter_map(|one| one.split_once(": ")) {
                    *self.looks.entry(name.to_owned()).or_default() += count.parse::<u64>().unwrap_or(0);
                }
            }
            "call_ended" => {
                for name in NO_CLIP {
                    *self.no_clip.entry(name).or_default() += line[name].as_u64().unwrap_or(0);
                }
            }
            event if matches!(line["level"].as_str(), Some("WARN" | "ERROR")) => {
                *self.warned.entry(event.to_owned()).or_default() += 1;
            }
            _ => {}
        }
    }

    fn inside(&self, name: &str) -> u64 {
        self.inside[name].as_u64().unwrap_or(0)
    }
}

/// Starts the relay with every part on.
fn start_every_part(at: &Value) -> (Child, SocketAddr, Arc<Mutex<Told>>) {
    let mut relay = Command::new(std::env::current_exe().unwrap());
    relay
        .args(["the_relay_with_every_part", "--exact", "--ignored", "--nocapture"])
        .env("HEARING_RELAY", at.to_string())
        .stdout(Stdio::piped());
    if let Ok(threads) = std::env::var("HEARING_THREADS") {
        relay.env("TOKIO_WORKER_THREADS", threads);
    }
    let mut child = relay.spawn().expect("the relay starts");
    let mut out = BufReader::new(child.stdout.take().unwrap());
    let addr = loop {
        let mut line = String::new();
        assert!(out.read_line(&mut line).unwrap() > 0, "it stopped");
        // The test's own frame writes before it, on the same line.
        let Some(said) = line.find('{').map(|from| &line[from..]) else {
            continue;
        };
        let said: Value = serde_json::from_str(said).unwrap();
        if said["event"] == "listening" {
            break said["addr"].as_str().unwrap().parse().unwrap();
        }
    };
    let told = Arc::new(Mutex::new(Told::default()));
    let tells = told.clone();
    std::thread::spawn(move || {
        for line in out.lines().map_while(Result::ok) {
            tells.lock().unwrap().line(&line);
        }
    });
    (child, addr, told)
}

/// Every part of a call at once, for many calls: how much memory a call needs, how long a card takes, what gives way first
/// when it is too much, and that nothing of a call is left two minutes after its end.
///
/// ```text
/// HEARING_CALLS=200 cargo test --release --test hearing_load every_part_on -- --ignored --nocapture
/// ```
///
/// `HEARING_SECS` how long they talk (at most 800, for a ticket ends after 900), `HEARING_THREADS` the relay's threads (our
/// server has 2), `HEARING_MODEL_AT_ONCE` how many questions the small model takes at the same moment, `HEARING_ALL_BYTES` the
/// room for the sound of all calls. With many calls: `ulimit -n 8192`.
#[tokio::test(flavor = "multi_thread")]
#[ignore = "a load test: see the top of this file"]
async fn with_every_part_on_a_call_keeps_its_memory_and_its_times() {
    let _alone = ALONE.lock().await;
    let (calls, secs) = (setting("HEARING_CALLS", 200), setting("HEARING_SECS", 200));
    assert!((130..=800).contains(&secs), "a call must run on after its 90 seconds are full, and a ticket ends");
    let (model_ms, ears_ms, judge_ms) = (setting("HEARING_MODEL_MS", 600), setting("HEARING_EARS_MS", 500), setting("HEARING_JUDGE_MS", 900));
    let outside = Arc::new(Outside {
        model_ms,
        model_at_once: setting("HEARING_MODEL_AT_ONCE", 1_000_000) as usize,
        ..Outside::default()
    });
    let router = axum::Router::new()
        .route("/v1/messages", post(the_model))
        .route("/api/internal/madad/calls/pack", post(the_pack))
        .route("/api/internal/madad/calls/agreement", post(the_agreement))
        .with_state(outside.clone());
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let base = format!("http://{}", listener.local_addr().unwrap());
    tokio::spawn(async move { axum::serve(listener, router).await.unwrap() });

    let signer = CallSigner::new("load", &[5; 32]).unwrap();
    let (config, all_bytes) = settings_for(&signer, calls);
    let rows = json!({"engines": {}, "companies": {"anthropic": {"at_once": null, "a_minute": null, "a_day": null, "wait_seconds": 0}},
        "asks": {"first_look": {"models": [MODEL], "timeout_ms": 1_200, "most_asks": 1_000, "most_cents": 50},
                 "missed": {"models": [MODEL], "timeout_ms": 1_500, "most_asks": 20, "most_cents": 5}}});
    let (child, addr, told) = start_every_part(&json!({"config": config, "model": base, "server": base, "rows": rows,
        "ears_ms": ears_ms, "judge_ms": judge_ms}));
    let relay = Relay(child, std::thread::spawn(String::new));
    let process = relay.0.id();
    sleep(Duration::from_secs(4)).await;
    let (quiet_mb, _) = used(process);
    let quiet_tasks = told.lock().unwrap().inside("tasks");

    let sound = Arc::new(Sound {
        lines: (0..TALK.len()).map(|line| packed(Some(line))).collect(),
        quiet: packed(None),
    });
    let seen = Arc::new(Seen::default());
    let began = Instant::now();
    // All of them are there after 20 seconds at the latest.
    let between = Duration::from_millis(100).min(Duration::from_secs(20) / u32::try_from(calls).unwrap());
    let until = began + Duration::from_secs(secs);
    let running: Vec<_> = (0..calls)
        .map(|n| {
            let now = unix_now();
            let rights = ["ear2", "again", "checks", "sentences", "agreed"];
            let ticket = signer.sign(&CallClaims {
                iss: "echoledger".into(),
                aud: CALL_AUDIENCE.into(),
                sub: format!("user-{n}"),
                ws: "ws-1".into(),
                sid: format!("c-{n}"),
                dev: "d-1".into(),
                n: 1,
                rights: Some(rights.map(str::to_owned).to_vec()),
                iat: now,
                exp: now + 900,
                jti: "t-1".into(),
                role: None,
                cents: Some(500),
                file_id: Some("p_1".into()),
                file_v: Some(1),
            });
            let (seen, sound) = (seen.clone(), sound.clone());
            tokio::spawn(async move {
                sleep(between * u32::try_from(n).unwrap()).await;
                let app = App::new(addr, ticket, n, seen, began).await;
                app.talk(until, sound).await;
            })
        })
        .collect();

    let memory = tokio::spawn(async move {
        let mut seen = Vec::new();
        while Instant::now() < until {
            sleep(Duration::from_secs(1)).await;
            seen.push((began.elapsed(), used(process)));
        }
        seen
    });
    let memory = memory.await.unwrap();
    let mut failed = 0;
    for call in running {
        failed += usize::from(call.await.is_err());
    }
    let ended = Instant::now();
    while told.lock().unwrap().inside("calls") > 0 && ended.elapsed() < Duration::from_secs(30) {
        sleep(Duration::from_millis(500)).await;
    }
    let after = setting("HEARING_AFTER", 120);
    let left = |when: &str| {
        let (mb, _) = used(process);
        let told = told.lock().unwrap();
        let (calls, held, tasks) = (told.inside("calls"), told.inside("held"), told.inside("tasks"));
        println!("{when}: {calls} calls, {held} bytes of sound, {tasks} tasks ({quiet_tasks} before the first call), {mb:.0} MB");
        (calls, held, tasks, mb)
    };
    left("right after the end");
    sleep(Duration::from_secs(after)).await;
    let (calls_left, held_left, tasks_left, mb_left) = left(&format!("{after} s after the end"));

    // Every call has its 90 seconds.
    let full: Vec<_> = memory.iter().filter(|(at, _)| *at > Duration::from_secs(20 + 92)).collect();
    let (first, last) = (full[0], full[full.len() - 1]);
    let most = memory.iter().map(|(_, (mb, _))| *mb).fold(0.0, f64::max);
    let processors = (last.1.1 - first.1.1) / (last.0 - first.0).as_secs_f64();
    let each = (most - quiet_mb) / calls as f64;
    let (lines, lost) = (seen.lines.load(Ordering::Relaxed), seen.lost.load(Ordering::Relaxed) + failed);
    println!("{calls} calls with every part on for {secs} s: {lines} lines, {lost} connections lost");
    println!("memory: {quiet_mb:.0} MB before, {most:.0} MB at most, {each:.2} MB for each call; {processors:.2} processors");
    let mut took = std::mem::take(&mut *seen.took.lock().unwrap());
    let told = told.lock().unwrap();
    took.insert("the small model, as the relay counts it", told.looks_ms.clone());
    for (what, times) in &mut took {
        times.sort_by(f64::total_cmp);
        if let Some(longest) = times.last() {
            println!("{what}: {} times, p50 {:.0} ms, p95 {:.0} ms, longest {longest:.0} ms", times.len(), at(times, 0.5), at(times, 0.95));
        }
    }
    let mut gave_way: Vec<(String, (u64, f64))> = seen.gave_way.lock().unwrap().clone().into_iter().collect();
    gave_way.sort_by(|a, b| a.1.1.total_cmp(&b.1.1));
    for (what, (count, first)) in &gave_way {
        println!("gave way after {first:.0} s: {what}, {count} times");
    }
    println!("questions to the small model: {:?}", told.looks);
    println!("lines without a clip: {:?}; warnings: {:?}", told.no_clip, told.warned);
    let open = |open: &Open| open.most.load(Ordering::SeqCst);
    println!("open at the same moment: small model {}, our server {}, engines {}", open(&outside.model), open(&outside.server), told.inside["most"]);
    println!("tasks at most: {}; agreements that the server saved: {}", told.most_tasks, outside.saved.load(Ordering::SeqCst));
    let p95 = |what: &str| took.get(what).filter(|times| !times.is_empty()).map_or("-".to_owned(), |times| format!("{:.0} ms", at(times, 0.95)));
    println!("| calls | memory at most | for each call | processors | a line settled p95 | a card p95 | a yes p95 | small model p95 | gave way first | left after {after} s |");
    println!(
        "| {calls} | {most:.0} MB | {each:.2} MB | {processors:.2} | {} | {} | {} | {} | {} | {calls_left} calls, {held_left} bytes, {} tasks, {mb_left:.0} MB |",
        p95("a line that is settled"),
        p95("a card"),
        p95("a yes that is agreed"),
        p95("the small model, as the relay counts it"),
        gave_way.first().map_or("nothing", |(what, _)| what),
        tasks_left.saturating_sub(quiet_tasks)
    );

    assert_eq!(lost, 0, "connections");
    assert!(each <= 20.0, "{each:.1} MB for each call");
    assert_eq!((calls_left, held_left), (0, 0), "something of a call is left");
    assert!(tasks_left <= quiet_tasks, "{tasks_left} tasks, {quiet_tasks} before the first call");
    assert!(took["a card"].len() as u64 >= calls, "too few cards: nothing was measured");
    let sound_of_all = 1_150_000 * calls;
    if sound_of_all < all_bytes {
        assert!(!gave_way.iter().any(|(what, _)| what.starts_with("the checks")), "{gave_way:?}");
    }
}
