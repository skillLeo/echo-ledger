//! The load test of the captioned calls (src/hearing): many pretend calls at once on the real relay, with live answers in
//! the same process. The memory must stay under 80 % of what the service may use and grow by nothing but the lines that
//! the checks keep, the live answers must not get slower, no call may lose its checks, and 99 of 100 lines must get their
//! clip. It is not part of the ordinary tests:
//!
//! ```text
//! cargo test --release --test hearing_load -- --ignored --nocapture
//! ```
//!
//! That is the small one, about a minute and a half: as many calls as the relay takes (`calls.max_calls`), 100 of them
//! speaking in the same instant, so that their clips are cut at once, and all four times as fast as people do. The full
//! one, on a machine of its own, at the speed of people:
//!
//! ```text
//! HEARING_SPEED=1 HEARING_SECS=600 HEARING_LINE_MS=5000 cargo test --release --test hearing_load -- --ignored --nocapture
//! ```
//!
//! For a bigger server: `HEARING_CALLS=1000 HEARING_ALL_BYTES=2400000000`. Without the second one it shows the ceiling at
//! work: some calls lose their checks for a while, and nothing else changes. `HEARING_TOGETHER=1` lets the calls speak one
//! after the other.

mod common;

use std::collections::BTreeMap;
use std::io::{BufRead, BufReader, Read};
use std::net::SocketAddr;
use std::process::{Child, Command, Stdio};
use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use assist_relay::auth::MAX_TTL_SECS;
use assist_relay::config::{DEFAULT_CONFIG, RelayConfig};
use assist_relay::hearing::ticket::{CALL_AUDIENCE, CallClaims, CallSigner};
use assist_relay::time::unix_now;
use common::{SECRET, claims, receive, sign};
use futures_util::{SinkExt, StreamExt};
use madad_sound::frame::write;
use madad_sound::{Encoder, Format, Packet, Side};
use serde_json::{Value, json};
use tokio::time::{MissedTickBehavior, interval, sleep, timeout_at};
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::client::IntoClientRequest;

/// Live sessions that ask for an answer again and again.
const ASKING: usize = 20;
/// How long a line is.
const LINE_MS: u64 = 4_000;
/// What the checks keep of one line, for as long as its call goes on.
const KEPT: u64 = 3_000;
/// What the relay's log says about the lines of an ended call that got no clip: too many waited, no memory, the call has had
/// its seconds of clips, too many cuts at that moment, no sound there, the ticket does not allow them.
const NO_CLIP: [&str; 6] = [
    "no_row",
    "no_memory",
    "spent",
    "no_turn",
    "no_sound",
    "not_allowed",
];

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

/// What was measured in one second of the run.
struct Seen {
    at: Duration,
    /// The memory in MB and the processor time in seconds.
    used: (f64, f64),
    /// How many lines the calls have said until then.
    lines: u64,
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

/// Starts the relay with the calls switched on. Also gives the ceiling for the sound of all calls.
fn start(signer: &CallSigner, calls: u64) -> (Relay, SocketAddr, u64) {
    let public = signer.public();
    let on = format!(
        "\nenabled = true\nkeys = [{{ kid = {:?}, alg = \"EdDSA\", public = {:?} }}]\n# The server signs",
        public.kid, public.public
    );
    let file = DEFAULT_CONFIG.replacen("\nenabled = false\n# The server signs", &on, 1);
    let usual = RelayConfig::built_in().calls;
    let places = u64::try_from(usual.max_calls).unwrap();
    let file = file.replacen(
        &format!("max_calls = {places}"),
        &format!("max_calls = {}", calls.max(places)),
        1,
    );
    let usual = usual.all_calls_bytes as u64;
    let all_bytes = setting("HEARING_ALL_BYTES", usual);
    let file = file.replacen(
        &format!("all_calls_bytes = {usual}"),
        &format!("all_calls_bytes = {all_bytes}"),
        1,
    );
    let set = RelayConfig::parse(&file).expect("settings").calls;
    assert!(set.enabled && set.all_calls_bytes as u64 == all_bytes);
    assert!(set.max_calls as u64 == calls.max(places));
    let settings = std::env::temp_dir().join(format!(
        "assist-relay-hearing-load-{}.toml",
        std::process::id()
    ));
    std::fs::write(&settings, file).unwrap();
    let addr = common::address_for_a_program();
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
    let places = RelayConfig::built_in().calls.max_calls as u64;
    let calls = setting("HEARING_CALLS", places);
    let secs = setting("HEARING_SECS", 50);
    let talk = Talk {
        speed: setting("HEARING_SPEED", 4),
        line_every_ms: setting("HEARING_LINE_MS", 10_000),
    };
    let speed = talk.speed;
    // People do not all begin to speak at the same moment: the calls start one after the other, or some at a time, and so
    // do their lines.
    let together = setting("HEARING_TOGETHER", 100);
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
                // Half of the lines are of our user, with nothing in them that can hurt: `ear2_me` lets them be heard too.
                rights: Some(
                    ["ear2", "ear2_me", "checks", "agreed"]
                        .map(str::to_owned)
                        .to_vec(),
                ),
                iat: now,
                exp: now + 900,
                jti: "t-1".into(),
                role: None,
                cents: Some(50),
                file_id: None,
                file_v: None,
                pack_v: None,
                translator: None,
                quiet: None,
                trial: None,
                langs: None,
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

    // The memory once a second with the lines until then, and the answers from the moment every call has its 90 seconds.
    let said = counts.clone();
    let memory = tokio::spawn(async move {
        let mut seen = Vec::new();
        while Instant::now() < until {
            sleep(Duration::from_secs(1)).await;
            let lines = said.lines.load(Ordering::Relaxed);
            seen.push(Seen {
                at: started.elapsed(),
                used: used(process),
                lines,
            });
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

    let filled: Vec<&Seen> = memory
        .iter()
        .filter(|seen| seen.at > full + Duration::from_secs(3))
        .collect();
    let (first, last) = (filled[0], filled[filled.len() - 1]);
    let most = memory.iter().map(|seen| seen.used.0).fold(0.0, f64::max);
    let processors = (last.used.1 - first.used.1) / (last.at - first.at).as_secs_f64();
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
    let reasons = relay.no_clip();
    // No engine is there in this run: the relay says so for a line after it has cut its clip. Every line that really has none is
    // told to the app, and has its reason in the relay's log when the call ends.
    let told: u64 = heard.iter().filter(|(why, _)| *why != "\"no_ear\"").map(|(_, lines)| lines).sum();
    let without = told.max(reasons.values().sum());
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
        .map(|seen| format!("{:.0}", seen.used.0))
        .collect();
    println!("memory every 5 s: {} MB", every_5_s.join(" "));
    println!(
        "memory: {quiet_mb:.0} MB before, {:.0} MB with every call full, {:.0} MB at the end, {most:.0} MB at most, {after_mb:.0} MB after",
        first.used.0, last.used.0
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
        (last.used.0 - quiet_mb) / calls as f64,
        at(&before, 0.95),
        at(&during, 0.95),
        at(&after, 0.95),
        without as f64 * 100.0 / lines.max(1) as f64
    );

    // From the middle of the run to its end: ten measurements each, because one alone jumps.
    let half = memory.len().max(20) / 2;
    let second_half = &memory[half.max(memory.len() - filled.len())..];
    let some = (second_half.len() / 2).clamp(1, 10);
    let mean = |part: &[Seen]| part.iter().map(|seen| seen.used.0).sum::<f64>() / part.len() as f64;
    let (middle, end) = (
        &second_half[..some],
        &second_half[second_half.len() - some..],
    );
    let (middle_mb, end_mb) = (mean(middle), mean(end));
    // The checks look back at every line of a call: that is all that may grow with it.
    let kept_mb = ((end[0].lines - middle[0].lines) * KEPT) as f64 / 1_048_576.0;
    println!(
        "memory from the middle to the end: {middle_mb:.1} to {end_mb:.1} MB, of it {kept_mb:.1} for the lines that came: {:+.1} % beside them",
        ((end_mb - kept_mb) / middle_mb - 1.0) * 100.0
    );

    let limit_mb = 2_048.0;
    assert_eq!(lost, 0, "connections");
    assert!(most < 0.8 * limit_mb, "{most:.0} MB");
    assert!(
        end_mb <= middle_mb * 1.03 + kept_mb,
        "it grows: {middle_mb:.0} to {end_mb:.0} MB, and its lines may take {kept_mb:.0}"
    );
    // Every call that the relay takes with its own settings has room, whatever the others do.
    if calls <= places || sound + lines * KEPT <= all_bytes / 10 * 9 {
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
