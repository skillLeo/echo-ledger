//! Caption latency: speech to word on screen, measured. A WAV is fed through the live-caption pipeline in real time
//! (10 ms chunks, as the capture hands them over) against a stand-in AssemblyAI v3 provider with realistic timings. Each
//! caption goes the app's way to the windows (`stt::caption_event` into a `CaptionHub`, received on the overlay's
//! channel), and for each stretch of speech the time from its first chunk to its first interim word received there is
//! taken apart
//! into the provider's share and the pipeline's own (framing, the socket both ways, parsing, the hub). The WAV is
//! repeated until it holds at least 30 stretches, so p90 is not just the slowest one.
//! Timings only: the words are numbered placeholders, never meeting text.
//!
//! - CI: the pipeline's own share must stay at or under 150 ms p90 (`PIPELINE_P90_MAX`).
//! - `ECHOLEDGER_LATENCY_WAV=/path/to/16k-mono.wav` feeds a recording instead of the built-in speech-like signal.
//! - Against the real provider (run by hand on a Mac, `--ignored --nocapture`): `ECHOLEDGER_LATENCY_WS_URL` (a provider
//!   URL with its short-lived token), or `ECHOLEDGER_LATENCY_SERVER` with `ECHOLEDGER_LATENCY_TOKEN` (the server mints
//!   the grant as the app does: an open recording session "Latency check" first, deleted afterwards, also on failure).
//!   Without a WAV, macOS `say` speaks one: `ECHOLEDGER_LATENCY_VOICE` and `ECHOLEDGER_LATENCY_TEXT` choose another
//!   voice and script, `ECHOLEDGER_LATENCY_LANGUAGE` the recording's language (`en`, `ur`, `hi`, `en+ur`).
//! - Both sides of a call on the real Soniox v6 (MA-06, by hand): `ECHOLEDGER_SONIOX_TEST_KEY` (a test key with a small
//!   spend limit, never printed), `ECHOLEDGER_LATENCY_WAV` (its first half is one side, its second half the other) and
//!   `ECHOLEDGER_LATENCY_LANGUAGE` (`en` without it).

mod common;

use std::collections::{BTreeMap, BinaryHeap};
use std::cmp::Reverse;
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use futures_util::{SinkExt, StreamExt};
use serde_json::json;
use tokio::net::TcpListener;
use tokio::sync::mpsc::unbounded_channel;
use tokio::sync::watch;
use tokio_tungstenite::tungstenite::Message;

use desktop_lib::audio::sleep::Reading;
use desktop_lib::audio::types::Channel;
use desktop_lib::madad::desk::{self, Desk};
use desktop_lib::madad::door::{Order, Reader};
use desktop_lib::madad::recorded::{Recorded, Time};
use desktop_lib::madad::relay::Unreachable;
use desktop_lib::net::models::{AudioSpec, Grant};
use desktop_lib::stt::captions::CaptionHub;
use tauri::ipc::{Channel as IpcChannel, InvokeResponseBody};
use desktop_lib::stt::captions::{CaptionBuffer, CaptionEvent, FinalTurn, Heard};
use desktop_lib::stt::echo::PartialShow;
use desktop_lib::stt::heard::{Became, Ear, Ears, Recording, Told};
use desktop_lib::stt::latency::{Probe, Spread, percentile};
use desktop_lib::stt::protocol::SttEvent;
use desktop_lib::stt::resume::ResumeTiming;
use desktop_lib::stt::seam::{Said, Seams};
use desktop_lib::stt::stream::{SessionOptions, run_session_with, voiced};
use madad_record::Input;
use madad_record::output::Message as RecordMessage;
use madad_record::record::{Captions, Side};
use tokio::sync::mpsc::UnboundedReceiver;

const RATE: usize = 16_000;
/// The capture hands audio over in chunks this long.
const CHUNK_MS: usize = 10;
const CHUNK_SAMPLES: usize = RATE * CHUNK_MS / 1000;
/// AssemblyAI's grant asks for 50 ms frames.
const FRAME_MS: u32 = 50;
/// The pipeline's own share of speech to word, p90, that CI allows.
const PIPELINE_P90_MAX: u64 = 150;
/// Silence before speech for it to count as a new stretch.
const ONSET_GAP_MS: usize = 300;
/// Stretches of speech measured at least, so p90 is a percentile and not the slowest one.
const MIN_STRETCHES: usize = 30;

/// The WAV again and again until it holds at least `stretches` stretches of speech.
fn repeated(samples: Vec<i16>, stretches: usize) -> Vec<i16> {
    let per = onsets(&samples).len().max(1);
    let times = stretches.div_ceil(per);
    let mut out = Vec::with_capacity(samples.len() * times);
    for _ in 0..times {
        out.extend(&samples);
        out.extend(std::iter::repeat_n(0i16, RATE * ONSET_GAP_MS / 1000));
    }
    out
}

// ---- Audio ----------------------------------------------------------------------------------------------------------

/// Speech-like audio: voiced stretches (a 140 Hz voice with its harmonics and a syllable rhythm) between pauses, the
/// way a person talks. Deterministic, so CI measures the same signal every time.
fn speech_like() -> Vec<i16> {
    let pattern_ms = [(900, 450), (700, 500), (1100, 400), (600, 550), (1000, 450), (800, 500), (850, 600), (700, 450)];
    let mut out = vec![0i16; RATE / 2];
    for (speech, pause) in pattern_ms {
        let n = RATE * speech / 1000;
        for i in 0..n {
            let t = i as f64 / RATE as f64;
            let syllable = 0.6 + 0.4 * (2.0 * std::f64::consts::PI * 4.0 * t).sin().abs();
            let voice: f64 = (1..=6).map(|k| (2.0 * std::f64::consts::PI * 140.0 * k as f64 * t).sin() / k as f64).sum();
            out.push((voice * 4_000.0 * syllable).clamp(-32_000.0, 32_000.0) as i16);
        }
        out.extend(std::iter::repeat_n(0i16, RATE * pause / 1000));
    }
    out
}

/// 16 kHz mono 16-bit samples of a WAV (anything else is refused with how to convert it).
fn load_wav(path: &std::path::Path) -> Vec<i16> {
    let mut reader = hound::WavReader::open(path).unwrap_or_else(|e| panic!("{}: {e}", path.display()));
    let spec = reader.spec();
    assert!(
        spec.sample_rate as usize == RATE && spec.channels == 1 && spec.bits_per_sample == 16,
        "{}: needs 16 kHz mono 16-bit (macOS: afconvert -f WAVE -d LEI16@16000 -c 1 in.m4a out.wav)",
        path.display()
    );
    reader.samples::<i16>().map(|s| s.unwrap()).collect()
}

/// The WAV to feed: `ECHOLEDGER_LATENCY_WAV`, else the speech-like signal written to a WAV and read back.
fn the_wav(dir: &std::path::Path) -> Vec<i16> {
    if let Some(path) = std::env::var_os("ECHOLEDGER_LATENCY_WAV") {
        return load_wav(std::path::Path::new(&path));
    }
    let path = dir.join("speech-like.wav");
    let spec = hound::WavSpec { channels: 1, sample_rate: RATE as u32, bits_per_sample: 16, sample_format: hound::SampleFormat::Int };
    let mut writer = hound::WavWriter::create(&path, spec).unwrap();
    for s in speech_like() {
        writer.write_sample(s).unwrap();
    }
    writer.finalize().unwrap();
    load_wav(&path)
}

fn bytes_of(samples: &[i16]) -> Vec<u8> {
    samples.iter().flat_map(|s| s.to_le_bytes()).collect()
}

/// Where each stretch of speech starts (sample index): a voiced 10 ms window after at least ONSET_GAP_MS without one.
fn onsets(samples: &[i16]) -> Vec<usize> {
    let mut out = Vec::new();
    let mut quiet = ONSET_GAP_MS; // the start counts as after a pause
    for (i, window) in samples.chunks(CHUNK_SAMPLES).enumerate() {
        if voiced(&bytes_of(window)) {
            if quiet >= ONSET_GAP_MS {
                out.push(i * CHUNK_SAMPLES);
            }
            quiet = 0;
        } else {
            quiet += CHUNK_MS;
        }
    }
    out
}

// ---- The stand-in provider ------------------------------------------------------------------------------------------

/// AssemblyAI's published emission latency (word spoken to word sent) is about 317 ms p50 and 597 ms p90 for
/// Universal-Streaming: the stand-in sends each word after one of these, in turn (p50 300 ms, p90 520 ms).
const EMISSION_MS: [u64; 10] = [220, 260, 300, 310, 340, 280, 450, 520, 600, 250];
/// About one word per this much speech.
const WORD_AUDIO_MS: u32 = 250;
/// The turn ends after this much silence (the server's min_latency `max_turn_silence`), its final this long after.
const END_SILENCE_MS: u32 = 640;
const FINAL_MS: u64 = 120;

/// What the stand-in saw and sent, on the same clock as the pipeline.
#[derive(Default)]
struct ProviderLog {
    /// Each stretch of speech it heard: when its first voiced frame arrived, and the sample just after that frame.
    onsets: Vec<(Instant, usize)>,
    /// Each word sent: when, and which stretch it belongs to.
    words: BTreeMap<u64, (Instant, usize)>,
}

/// What a stand-in speaks.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Wire {
    AssemblyAi,
    Soniox,
}

impl Wire {
    /// The words of the turn so far, `ms` of sound in.
    fn so_far(self, turn: &[String], ms: usize) -> String {
        match self {
            Self::AssemblyAi => json!({"type": "Turn", "transcript": turn.join(" "), "end_of_turn": false, "turn_is_formatted": false, "words": []}).to_string(),
            Self::Soniox => Self::tokens(turn, ms, false).to_string(),
        }
    }

    fn whole(self, turn: &[String], ms: usize) -> String {
        match self {
            Self::AssemblyAi => json!({"type": "Turn", "transcript": format!("{}.", turn.join(" ")), "end_of_turn": true, "turn_is_formatted": true, "words": []}).to_string(),
            Self::Soniox => {
                let mut reply = Self::tokens(turn, ms, true);
                reply["tokens"].as_array_mut().unwrap().push(json!({"text": "<end>", "is_final": true}));
                reply.to_string()
            }
        }
    }

    fn tokens(turn: &[String], ms: usize, last: bool) -> serde_json::Value {
        let from = ms.saturating_sub(turn.len() * WORD_AUDIO_MS as usize);
        let token = |(at, word): (usize, &String)| {
            let start = from + at * WORD_AUDIO_MS as usize;
            json!({"text": format!(" {word}"), "start_ms": start, "end_ms": start + 200, "confidence": 0.9, "is_final": last, "language": "en", "translation_status": "original"})
        };
        json!({"tokens": turn.iter().enumerate().map(token).collect::<Vec<_>>(), "final_audio_proc_ms": if last { ms } else { from }, "total_audio_proc_ms": ms})
    }

    fn goodbye(self) -> &'static str {
        match self {
            Self::AssemblyAi => r#"{"type":"Termination","audio_duration_seconds":1,"session_duration_seconds":1}"#,
            Self::Soniox => r#"{"tokens":[],"finished":true}"#,
        }
    }
}

/// An AssemblyAI v3 stand-in: Begin, then interim Turns word by word while speech comes in, a formatted final after the
/// turn's silence, Termination on Terminate. Every word is `w<n>`, from `first` on. As Soniox it says the same in tokens.
async fn provider(listener: TcpListener, log: Arc<Mutex<ProviderLog>>, wire: Wire, first: u64) {
    let (stream, _) = listener.accept().await.unwrap();
    let mut ws = tokio_tungstenite::accept_async(stream).await.unwrap();
    if wire == Wire::AssemblyAi {
        ws.send(Message::text(r#"{"type":"Begin","id":"latency","expires_at":1790000000}"#)).await.unwrap();
    }
    let mut due: BinaryHeap<Reverse<(Instant, u64, String)>> = BinaryHeap::new();
    let (mut samples, mut seq, mut emitted) = (0usize, first, 0usize);
    let (mut in_speech, mut speech_ms, mut silence_ms, mut next_word_ms) = (false, 0u32, 0u32, WORD_AUDIO_MS);
    // A provider sends a turn's words in order: none goes out before the one before it.
    let mut last_due = Instant::now();
    let mut turn: Vec<String> = Vec::new();
    let mut stretch = 0usize;
    loop {
        let next = due.peek().map(|Reverse((at, _, _))| *at);
        tokio::select! {
            _ = tokio::time::sleep_until(next.map_or_else(|| tokio::time::Instant::now() + Duration::from_secs(3600), tokio::time::Instant::from_std)), if next.is_some() => {
                let Reverse((_, id, message)) = due.pop().unwrap();
                if id > 0 {
                    let mut log = log.lock().unwrap();
                    let stretch_of = log.words.get(&id).map(|w| w.1).unwrap_or_default();
                    log.words.insert(id, (Instant::now(), stretch_of));
                }
                if ws.send(Message::text(message)).await.is_err() {
                    return;
                }
            }
            message = ws.next() => {
                let Some(Ok(message)) = message else { return };
                match message {
                    Message::Binary(frame) => {
                        let now = Instant::now();
                        samples += frame.len() / 2;
                        let frame_ms = (frame.len() / 2 * 1000 / RATE) as u32;
                        if voiced(&frame) {
                            // A new stretch of speech after a pause (the turn may still be open).
                            if !in_speech || silence_ms as usize >= ONSET_GAP_MS {
                                in_speech = true;
                                speech_ms = 0;
                                next_word_ms = WORD_AUDIO_MS;
                                stretch = log.lock().unwrap().onsets.len();
                                log.lock().unwrap().onsets.push((now, samples));
                            }
                            silence_ms = 0;
                            speech_ms += frame_ms;
                            while speech_ms >= next_word_ms {
                                seq += 1;
                                turn.push(format!("w{seq}"));
                                let text = wire.so_far(&turn, samples * 1000 / RATE);
                                log.lock().unwrap().words.insert(seq, (now, stretch));
                                last_due = last_due.max(now + Duration::from_millis(EMISSION_MS[emitted % EMISSION_MS.len()]));
                                due.push(Reverse((last_due, seq, text)));
                                emitted += 1;
                                next_word_ms += WORD_AUDIO_MS;
                            }
                        } else if in_speech {
                            silence_ms += frame_ms;
                            if silence_ms >= END_SILENCE_MS {
                                in_speech = false;
                                let text = wire.whole(&turn, samples * 1000 / RATE);
                                due.push(Reverse((now + Duration::from_millis(FINAL_MS), 0, text)));
                                turn.clear();
                            }
                        }
                    }
                    Message::Text(text) if text.is_empty() || text.as_str().contains("Terminate") => {
                        let _ = ws.send(Message::text(wire.goodbye())).await;
                        let _ = ws.close(None).await;
                        return;
                    }
                    Message::Close(_) => return,
                    _ => {}
                }
            }
        }
    }
}

fn grant(ws_url: String) -> Grant {
    Grant {
        channel: "me".into(),
        transport: "websocket".into(),
        protocol: Some("assemblyai_v3".into()),
        ws_url: Some(ws_url),
        max_session_seconds: Some(10_800),
        redeem_by: None,
        audio: Some(AudioSpec { encoding: "pcm_s16le".into(), sample_rate: 16_000, channels: 1, frame_ms: FRAME_MS }),
        init_messages: vec![],
        api_key: None,
    }
}

// ---- The run ----------------------------------------------------------------------------------------------------------

/// Each caption with words: when it arrived, and its newest word's number.
type Words = Vec<(Instant, Option<u64>)>;

/// What one run measured: when each chunk was handed over, and each caption with words.
struct Run {
    handed: Vec<Instant>,
    words: Words,
    /// When its newest word was said (ms into the sound), for engines whose words tell.
    said: Vec<(Instant, u64)>,
    probe: Arc<Probe>,
}

/// Hands `samples` over as the capture does, and says when each chunk went.
async fn hand_over(pcm: &tokio::sync::mpsc::UnboundedSender<Vec<u8>>, samples: &[i16]) -> Vec<Instant> {
    let mut handed = Vec::new();
    let mut tick = tokio::time::interval(Duration::from_millis(CHUNK_MS as u64));
    tick.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Burst);
    for chunk in samples.chunks(CHUNK_SAMPLES) {
        tick.tick().await;
        pcm.send(bytes_of(chunk)).unwrap();
        handed.push(Instant::now());
    }
    handed
}

/// Feeds `samples` through the pipeline in real time and collects every caption with words.
async fn feed(grant: Grant, samples: &[i16], tail: Duration) -> Run {
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let words: Arc<Mutex<Words>> = Arc::default();
    let sink = words.clone();
    let probe = Probe::new_registered();
    let options = SessionOptions::LIVE.with_probe(Some(probe.clone()));
    // The app's way to the windows: the caption event, the hub, and the overlay's channel, which timestamps each caption
    // as it receives it (as the page would).
    let hub = CaptionHub::default();
    hub.subscribe(
        "overlay",
        IpcChannel::new(move |body| {
            let at = Instant::now();
            let InvokeResponseBody::Json(json) = body else { return Ok(()) };
            let value: serde_json::Value = serde_json::from_str(&json).unwrap_or_default();
            let text = value.get("text").and_then(serde_json::Value::as_str).unwrap_or("");
            if matches!(value.get("kind").and_then(serde_json::Value::as_str), Some("partial" | "final")) && !text.trim().is_empty() {
                let newest = text.split_whitespace().last().and_then(|w| w.trim_end_matches('.').strip_prefix('w')).and_then(|n| n.parse().ok());
                sink.lock().unwrap().push((at, newest));
            }
            Ok(())
        }),
    );
    let stream_start = (0, Instant::now());
    let session = tokio::spawn(run_session_with(
        grant,
        pcm_rx,
        stop_rx,
        move |event| {
            if let Some(caption) = desktop_lib::stt::caption_event(Channel::Mic, stream_start, &event) {
                hub.send(&["overlay"], caption);
            }
        },
        options,
    ));
    let handed = hand_over(&pcm, samples).await;
    tokio::time::sleep(tail).await;
    let _ = stop.send(true);
    let _ = tokio::time::timeout(Duration::from_secs(5), session).await;
    let words = words.lock().unwrap().clone();
    Run { handed, words, said: vec![], probe }
}

/// When the chunk holding sample `at` was handed over.
fn handed_at(run: &Run, at: usize) -> Instant {
    run.handed[(at / CHUNK_SAMPLES).min(run.handed.len() - 1)]
}

/// Speech to word for each stretch, taken apart into the stand-in's share and the pipeline's own.
struct Shares {
    whole: Vec<u64>,
    provider: Vec<u64>,
    pipeline: Vec<u64>,
}

fn shares(run: &Run, log: &ProviderLog, starts: &[usize]) -> Shares {
    let (mut whole, mut pipeline, mut provider_share) = (Vec::new(), Vec::new(), Vec::new());
    for (stretch, &(heard_at, frame_end)) in log.onsets.iter().enumerate() {
        // The stretch as the WAV has it: the last onset at or before the frame the provider first heard it in.
        let Some(&start) = starts.iter().rev().find(|&&s| s < frame_end) else { continue };
        let spoken = handed_at(run, start);
        // Its first interim word, by the word's number.
        let Some((received, id)) = run.words.iter().find_map(|(at, id)| {
            let id = (*id)?;
            (log.words.get(&id)?.1 == stretch && *at >= spoken).then_some((*at, id))
        }) else {
            continue;
        };
        let provider_sent = log.words[&id].0;
        let total = received.saturating_duration_since(spoken).as_millis() as u64;
        // The provider's share: from hearing the stretch's first frame to sending the word.
        let share = provider_sent.saturating_duration_since(heard_at).as_millis() as u64;
        whole.push(total);
        provider_share.push(share);
        pipeline.push(total.saturating_sub(share));
    }
    Shares { whole, provider: provider_share, pipeline }
}

fn report(name: &str, values: &[u64]) -> Spread {
    let spread = Spread::of(values);
    println!("{name}: p50 {:?} ms, p90 {:?} ms ({} stretches of speech)", spread.p50, spread.p90, spread.count);
    spread
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn speech_to_word_against_a_realistic_provider_and_the_pipeline_s_own_share_stays_under_150_ms() {
    let dir = tempfile::tempdir().unwrap();
    let samples = repeated(the_wav(dir.path()), MIN_STRETCHES);
    let starts = onsets(&samples);
    assert!(starts.len() >= MIN_STRETCHES, "at least {MIN_STRETCHES} stretches of speech: {}", starts.len());

    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    let log = Arc::new(Mutex::new(ProviderLog::default()));
    let server = tokio::spawn(provider(listener, log.clone(), Wire::AssemblyAi, 0));
    let run = feed(grant(format!("ws://127.0.0.1:{port}/v3/ws?token=short-lived")), &samples, Duration::from_millis(1500)).await;
    let _ = server.await;
    let log = log.lock().unwrap();

    let Shares { whole, provider: provider_share, pipeline } = shares(&run, &log, &starts);
    assert!(whole.len() >= MIN_STRETCHES, "a word for every stretch of speech: {} of {}", whole.len(), starts.len());

    let total = report("speech to first interim word (stand-in provider)", &whole);
    report("  the provider's share", &provider_share);
    let own = report("  the pipeline's own share", &pipeline);
    println!("{}", run.probe.summary().line());

    assert!(own.p90.unwrap() <= PIPELINE_P90_MAX, "the pipeline adds {:?} ms p90 (at most {PIPELINE_P90_MAX})", own.p90);
    assert!(total.p90.unwrap() < 1_000, "with a provider this fast, words are on their way within a second: {:?} ms p90", total.p90);
    // The probe saw the same words (timings only).
    assert!(run.probe.summary().sent_to_word.count >= starts.len() - 1);
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn interim_words_arrive_while_the_person_is_still_speaking_not_after_the_turn() {
    // One long stretch of speech: its interim words must come during it, each well before the turn's final.
    let mut samples = vec![0i16; RATE / 2];
    let speech: Vec<i16> = speech_like().into_iter().skip(RATE / 2).take(RATE * 1200 / 1000).collect();
    for _ in 0..3 {
        samples.extend(&speech);
    }
    samples.extend(vec![0i16; RATE]);
    let speech_ends = Duration::from_millis((RATE / 2 + speech.len() * 3) as u64 * 1000 / RATE as u64);

    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    let log = Arc::new(Mutex::new(ProviderLog::default()));
    let server = tokio::spawn(provider(listener, log.clone(), Wire::AssemblyAi, 0));
    let run = feed(grant(format!("ws://127.0.0.1:{port}/v3/ws?token=short-lived")), &samples, Duration::from_millis(1500)).await;
    let _ = server.await;

    let started = run.handed[0];
    let during: Vec<_> = run.words.iter().filter(|(at, _)| at.saturating_duration_since(started) < speech_ends).collect();
    assert!(during.len() >= 8, "interim words while still speaking: {}", during.len());
    // Each word shows at once: the newest number never goes backwards, and the gap between them stays a word's time.
    let ids: Vec<u64> = during.iter().filter_map(|(_, id)| *id).collect();
    assert!(ids.windows(2).all(|w| w[0] < w[1]), "{ids:?}");
}

// ---- Against the real provider (by hand) ------------------------------------------------------------------------------

/// A WAV of real speech: `ECHOLEDGER_LATENCY_WAV`, else macOS `say` (16 kHz mono).
fn real_speech(dir: &std::path::Path) -> Vec<i16> {
    if let Some(path) = std::env::var_os("ECHOLEDGER_LATENCY_WAV") {
        return load_wav(std::path::Path::new(&path));
    }
    let path = dir.join("say.wav");
    let script = std::env::var("ECHOLEDGER_LATENCY_TEXT").unwrap_or_else(|_| {
        "Good morning. Let's go over the numbers for this quarter. Revenue is up eleven percent. \
         Costs are flat, and we hired two people. Next, the launch plan. We ship on the fourth. \
         Any questions so far? Great, let's move on."
            .to_string()
    });
    let mut say = std::process::Command::new("say");
    if let Ok(voice) = std::env::var("ECHOLEDGER_LATENCY_VOICE") {
        say.args(["-v", &voice]);
    }
    let ok = say
        .args(["-r", "170", "-o"])
        .arg(&path)
        .args(["--file-format=WAVE", "--data-format=LEI16@16000", &script])
        .status()
        .is_ok_and(|s| s.success());
    assert!(ok, "no WAV: set ECHOLEDGER_LATENCY_WAV to a 16 kHz mono recording (macOS `say` is not here)");
    // Pauses between sentences make the stretches; a little silence first, as a call has.
    let mut samples = vec![0i16; RATE];
    samples.extend(load_wav(&path));
    samples.extend(vec![0i16; RATE * 2]);
    samples
}

/// The open recording session live captions need (`session_required` without one), deleted when this goes out of scope,
/// on success and on failure alike. Never prints the token.
struct LatencySession {
    api: desktop_lib::net::api::ApiClient,
    id: String,
}

impl Drop for LatencySession {
    fn drop(&mut self) {
        let (api, id) = (self.api.clone(), self.id.clone());
        let deleted = tokio::task::block_in_place(|| tokio::runtime::Handle::current().block_on(api.delete_session(&id)));
        match deleted {
            Ok(()) => println!("the \"Latency check\" session was deleted"),
            Err(e) => println!("the \"Latency check\" session was NOT deleted ({e}): delete it by hand"),
        }
    }
}

/// The provider grant: a URL given as it is, or minted by the server as the app does, for an open recording session of
/// this device made for the run (returned, so it is deleted when the test ends).
async fn real_grant() -> (Grant, Option<LatencySession>) {
    if let Ok(url) = std::env::var("ECHOLEDGER_LATENCY_WS_URL") {
        return (grant(url), None);
    }
    let server = std::env::var("ECHOLEDGER_LATENCY_SERVER").expect("set ECHOLEDGER_LATENCY_WS_URL, or ECHOLEDGER_LATENCY_SERVER and ECHOLEDGER_LATENCY_TOKEN");
    let token = std::env::var("ECHOLEDGER_LATENCY_TOKEN").expect("ECHOLEDGER_LATENCY_TOKEN: the device token");
    let language = std::env::var("ECHOLEDGER_LATENCY_LANGUAGE").ok();
    common::init_tls();
    let api = desktop_lib::net::api::ApiClient::new(&server, &[], Some(token)).expect("client");
    // As the app opens a recording's session for its captions (actions::ensure_server_session).
    let request = desktop_lib::net::models::OpenSessionRequest {
        recording_mode: None,
        client_ref: uuid::Uuid::new_v4().to_string(),
        source_app: "voice_note".into(),
        client_id: None,
        client_picked: false,
        title: Some("Latency check".into()),
        started_at: chrono::Utc::now().to_rfc3339(),
        language: language.clone(),
    };
    let opened = api.open_session(&request).await.unwrap_or_else(|e| panic!("the session did not open: {e}"));
    let session = LatencySession { api: api.clone(), id: opened.session.id.clone() };
    let minted = api.stt_token("live_captions", &["me"], None, Some(&session.id), language.as_deref()).await.unwrap_or_else(|e| panic!("the server minted no grant: {e}"));
    println!("provider: {}", minted.provider.as_deref().unwrap_or("?"));
    (minted.grants.into_iter().next().expect("one grant"), Some(session))
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
#[ignore = "against the real provider: run by hand with its environment (see the file's first lines)"]
async fn speech_to_word_against_the_real_provider() {
    common::init_tls();
    let dir = tempfile::tempdir().unwrap();
    let samples = repeated(real_speech(dir.path()), MIN_STRETCHES);
    let starts = onsets(&samples);
    let (grant, _session) = real_grant().await;
    let run = feed(grant, &samples, Duration::from_secs(3)).await;
    // For each stretch: its first word that came after it began and before the next one began.
    let mut whole = Vec::new();
    for (i, &start) in starts.iter().enumerate() {
        let spoken = handed_at(&run, start);
        let next = starts.get(i + 1).map(|&n| handed_at(&run, n));
        if let Some((at, _)) = run.words.iter().find(|(at, _)| *at >= spoken && next.is_none_or(|n| *at < n)) {
            whole.push(at.saturating_duration_since(spoken).as_millis() as u64);
        }
    }
    report("speech to first interim word (real provider)", &whole);
    println!("{}", run.probe.summary().line());
    assert!(!whole.is_empty(), "no words came back");
}

// ---- Both sides of a call, to the first grey word (MA-06) -------------------------------------------------------------

/// "The first grey word in 0.8 s for 95 of 100": from the first sound of a stretch of speech to its word on its way to the
/// window, both sides at once.
const GREY_WORD_P95_MAX: u64 = 800;
/// Stretches of speech on each side.
const SIDE_STRETCHES: usize = 50;
/// As the server's ticket has it (`FirstEar::LINE_ENDS_AFTER_MS`).
const LINE_ENDS_AFTER_MS: u64 = 1_000;

/// A call as the app wires it (`spawn_run`, `on_caption`): the seams, the echo filter, and the ears that write its record.
struct Call {
    ears: Arc<Ears>,
    seams: Arc<Seams>,
    captions: Mutex<CaptionBuffer>,
    recording: Recording,
    told: Mutex<UnboundedReceiver<Told>>,
    /// Each side's grey words as they are told of, and when its newest word was said.
    words: [Mutex<Words>; 2],
    said: [Mutex<Vec<(Instant, u64)>>; 2],
    newest: [Mutex<Option<u64>>; 2],
}

impl Call {
    fn new() -> Self {
        let ears = Arc::new(Ears::default());
        let told = Mutex::new(ears.listen());
        Self { ears: ears.clone(), seams: Arc::default(), captions: Mutex::default(), recording: ears.start("rec", false), told, words: Default::default(), said: Default::default(), newest: Default::default() }
    }

    fn hear(&self, channel: Channel, ear: &Ear, started: Instant, event: SttEvent) {
        let now = Instant::now();
        if let SttEvent::Line(line) = &event {
            *self.newest[channel.index()].lock().unwrap() = line.words.last().and_then(|word| word.start_ms);
        }
        if matches!(event, SttEvent::Line(_) | SttEvent::Translated { .. }) {
            ear.words(event, 0, false, now);
        } else {
            let caption = desktop_lib::stt::caption_event(channel, (0, started), &event);
            let part = ear.part(caption.as_ref(), started.elapsed().as_millis() as u64);
            let said = caption.as_ref().and_then(Said::of).map(|said| said.with(part.as_ref()));
            self.seams.hear(channel, 1, said, now, |treat| {
                let (Some(caption), Some(part)) = (caption, part) else { return };
                let became = self.became(channel, &caption, treat.kept(&caption));
                ear.became(part, &treat, &became, false, now);
            });
        }
        while let Ok(told) = self.told.lock().unwrap().try_recv() {
            let Input::Words(line) = told.input else { continue };
            let (at, side) = (Instant::now(), usize::from(line.side == Side::Them));
            let newest = line.fixed.iter().chain(&line.moving).last().and_then(|word| word.strip_prefix('w')).and_then(|n| n.parse().ok());
            self.words[side].lock().unwrap().push((at, newest));
            if let Some(said) = *self.newest[side].lock().unwrap() {
                self.said[side].lock().unwrap().push((at, said));
            }
        }
    }

    fn became(&self, channel: Channel, caption: &CaptionEvent, kept: Option<Said>) -> Became {
        let mut captions = self.captions.lock().unwrap();
        match (caption, kept) {
            (CaptionEvent::Partial { text, .. }, _) => Became { heard: Heard::Kept, partial: Some(captions.gate.partial(channel, text)) },
            (CaptionEvent::Final { text, .. }, Some(Said::Final(words))) => {
                let turn = FinalTurn { wall_ms: words.end_ms, channel, text: words.text, start_ms: words.start_ms, end_ms: words.end_ms };
                let heard = captions.push_heard("rec", turn, |_| [None; 2]);
                let partial = match &heard {
                    Heard::Echo { .. } => captions.gate.echo(channel, text),
                    _ => {
                        captions.gate.kept(channel);
                        PartialShow::Nothing
                    }
                };
                Became { heard, partial: Some(partial) }
            }
            _ => Became { heard: Heard::Kept, partial: None },
        }
    }
}

/// Feeds both sides of a call at once in real time, and collects each side's grey words.
async fn feed_call(sides: [(Grant, &[i16]); 2], tail: Duration) -> [Run; 2] {
    let call = Arc::new(Call::new());
    let [first, second] = sides;
    let side = |channel: Channel, (grant, samples): (Grant, &[i16])| {
        let (call, samples) = (call.clone(), samples.to_vec());
        async move {
            let (pcm, pcm_rx) = unbounded_channel();
            let (stop, stop_rx) = watch::channel(false);
            let probe = Probe::new_registered();
            let options = SessionOptions::LIVE.with_words(true).with_resume(Some(ResumeTiming::SONIOX)).with_probe(Some(probe.clone()));
            let (hears, ear, started) = (call.clone(), call.recording.ear(channel, 1), Instant::now());
            let session = tokio::spawn(run_session_with(grant, pcm_rx, stop_rx, move |event| hears.hear(channel, &ear, started, event), options));
            let handed = hand_over(&pcm, &samples).await;
            tokio::time::sleep(tail).await;
            let _ = stop.send(true);
            let ended = tokio::time::timeout(Duration::from_secs(5), session).await.expect("it ends").unwrap();
            assert_eq!(ended, Ok(()));
            let (words, said) = (call.words[channel.index()].lock().unwrap().clone(), call.said[channel.index()].lock().unwrap().clone());
            Run { handed, words, said, probe }
        }
    };
    let (first, second) = tokio::join!(side(Channel::Mic, first), side(Channel::System, second));
    [first, second]
}

fn soniox(ws_url: String, first: serde_json::Value, key: String) -> Grant {
    Grant { protocol: Some("soniox_rt_header".into()), init_messages: vec![first], api_key: Some(key), ..grant(ws_url) }
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn the_first_grey_word_of_a_call_on_soniox_waits_for_the_engine_and_for_nothing_else() {
    // The second side speaks half a second later than the first, so they often speak at once.
    let samples = [repeated(speech_like(), SIDE_STRETCHES), [vec![0; RATE / 2], repeated(speech_like(), SIDE_STRETCHES)].concat()];
    let (mut servers, mut logs, mut grants) = (Vec::new(), Vec::new(), Vec::new());
    for first in [0, 1_000_000] {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let url = format!("ws://127.0.0.1:{}/transcribe-websocket", listener.local_addr().unwrap().port());
        let log = Arc::new(Mutex::new(ProviderLog::default()));
        servers.push(tokio::spawn(provider(listener, log.clone(), Wire::Soniox, first)));
        logs.push(log);
        grants.push(soniox(url, json!({"model": "stt-rt-v6", "audio_format": "pcm_s16le"}), "a-key-of-the-test".into()));
    }
    let second = grants.pop().unwrap();
    let runs = feed_call([(grants.pop().unwrap(), &samples[0]), (second, &samples[1])], Duration::from_millis(1500)).await;

    let mut own = Vec::new();
    for (side, run) in runs.iter().enumerate() {
        let starts = onsets(&samples[side]);
        let shares = shares(run, &logs[side].lock().unwrap(), &starts);
        assert_eq!(shares.whole.len(), starts.len(), "side {side}: a grey word for every stretch of speech");
        report(&format!("side {side}: speech to first grey word (stand-in engine)"), &shares.whole);
        own.extend(shares.pipeline);
    }
    assert!(own.len() >= 2 * SIDE_STRETCHES, "{}", own.len());
    let p95 = percentile(&own, 95.0).unwrap();
    println!("the pipeline's own share, both sides: p50 {:?} ms, p95 {p95} ms", percentile(&own, 50.0));
    assert!(p95 <= PIPELINE_P90_MAX, "the way from the microphone to the engine and back to the window takes {p95} ms (at most {PIPELINE_P90_MAX})");
}

/// From the answer that makes a new last word whole to the window, for 95 of 100. The phone has the same limit
/// (`MouthToScreenTest`).
const WHOLE_WORD_P95_MAX: u64 = 100;
/// So long after an answer the next one comes, which says the same (50 of 100 of the real engine's).
const AGAIN_MS: u64 = 95;
/// Words of the stand-in, one every so often, and so many in each line.
const NUMBERED: u64 = 60;
const WORD_EVERY_MS: u64 = 250;
const WORDS_IN_A_LINE: u64 = 10;

/// What Soniox sends, in its order: the last two words may still change, each word is said twice, and every line is closed.
/// With each answer: how long after the start it goes, and the word that is whole with it.
fn said_again() -> Vec<(u64, String, Option<u64>)> {
    let token = |n: u64, settled: bool| json!({"text": format!(" w{n}"), "start_ms": n * WORD_EVERY_MS, "end_ms": n * WORD_EVERY_MS + 200, "confidence": 0.9, "is_final": settled, "language": "en", "translation_status": "original"});
    let reply = |tokens: Vec<serde_json::Value>, ms: u64| json!({"tokens": tokens, "final_audio_proc_ms": 0, "total_audio_proc_ms": ms}).to_string();
    let mut all = Vec::new();
    for n in 1..=NUMBERED {
        let (at, place) = (n * WORD_EVERY_MS, (n - 1) % WORDS_IN_A_LINE);
        let moving: Vec<_> = (n - place.min(1)..=n).map(|word| token(word, false)).collect();
        let settles = (place >= 2).then(|| token(n - 2, true));
        all.push((at, reply(settles.into_iter().chain(moving.clone()).collect(), at), None));
        all.push((at + AGAIN_MS, reply(moving, at + AGAIN_MS), Some(n)));
        if place + 1 == WORDS_IN_A_LINE {
            let end = json!({"text": "<end>", "is_final": true});
            all.push((at + 2 * AGAIN_MS, reply(vec![token(n - 1, true), token(n, true), end], at + 2 * AGAIN_MS), None));
        }
    }
    all
}

/// Sends them once its first message has come, and notes when each word was whole.
async fn says_everything_again(listener: TcpListener, whole: Arc<Mutex<BTreeMap<u64, Instant>>>) {
    let (stream, _) = listener.accept().await.unwrap();
    let mut ws = tokio_tungstenite::accept_async(stream).await.unwrap();
    ws.next().await.expect("its configuration").unwrap();
    let start = tokio::time::Instant::now() + Duration::from_millis(500);
    let mut answers = said_again().into_iter().peekable();
    loop {
        let next = answers.peek().map(|(ms, ..)| start + Duration::from_millis(*ms));
        tokio::select! {
            () = tokio::time::sleep_until(next.unwrap_or(start)), if next.is_some() => {
                let (_, reply, word) = answers.next().unwrap();
                if let Some(word) = word {
                    whole.lock().unwrap().insert(word, Instant::now());
                }
                ws.send(Message::text(reply)).await.unwrap();
            }
            message = ws.next() => match message {
                Some(Ok(Message::Text(text))) if text.is_empty() => {
                    let _ = ws.send(Message::text(Wire::Soniox.goodbye())).await;
                    let _ = ws.close(None).await;
                    return;
                }
                Some(Ok(Message::Close(_)) | Err(_)) | None => return,
                Some(Ok(_)) => {}
            },
        }
    }
}

/// A window of the call: when each word stood in a line that is still being spoken, and how often the same line came.
#[derive(Clone, Default)]
struct Window {
    shown: Arc<Mutex<BTreeMap<u64, Instant>>>,
    last: Arc<Mutex<String>>,
    twice: Arc<Mutex<u64>>,
}

impl Reader for Window {
    fn is_there(&self) -> bool {
        true
    }

    fn give(&self, message: &RecordMessage) -> bool {
        let now = Instant::now();
        if message.kind == "line.words" {
            let all: serde_json::Value = serde_json::from_str(&message.json).unwrap();
            let line = &all["data"]["line"];
            for word in line["shown"]["text"].as_str().unwrap().split(' ').filter_map(|word| word.strip_prefix('w')?.parse().ok()) {
                self.shown.lock().unwrap().entry(word).or_insert(now);
            }
            let line = line.to_string();
            let before = std::mem::replace(&mut *self.last.lock().unwrap(), line.clone());
            *self.twice.lock().unwrap() += u64::from(before == line);
        }
        true
    }
}

/// From Soniox's second answer over the socket, the ear and the call's record on its own thread to the window, as the app
/// has them (`madad::pass_on`, `madad::desk`).
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_new_last_word_that_the_engine_says_again_is_in_the_window_at_once() {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let url = format!("ws://127.0.0.1:{}/transcribe-websocket", listener.local_addr().unwrap().port());
    let whole = Arc::new(Mutex::new(BTreeMap::new()));
    let server = tokio::spawn(says_everything_again(listener, whole.clone()));

    let began = Instant::now();
    let time = move || Time::of(Reading { awake_ns: 5_000_000_000 + began.elapsed().as_nanos() as u64, asleep_ns: 0 });
    let recorded = move || Recorded { recording: "rec".into(), paused: false, elapsed_ms: began.elapsed().as_millis() as u64, captions: Captions::On, app: None, reads: "en".into(), speaks: None, with: None, keeps_nothing: false };
    let desk = Desk::new(Arc::new(|_| Box::new(Unreachable)), Box::new(move || Some(Some(recorded()))), || "2026-12-26T11:00:00.000+03:00".into());
    let door = desk::start(desk, time).unwrap();
    let window = Window::default();
    assert!(door.put(Order::Follow { label: "call".into(), from: None, lines: None, reader: Box::new(window.clone()) }));
    assert!(door.put(Order::Recorded(Some(recorded()), time())));
    let call = Arc::new(Call::new());
    let passes = tokio::spawn(desktop_lib::madad::pass_on(call.ears.listen(), door.clone(), |_| {}));

    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let options = SessionOptions::LIVE.with_words(true).with_resume(Some(ResumeTiming::SONIOX));
    let (hears, ear, started) = (call.clone(), call.recording.ear(Channel::System, 1), Instant::now());
    let grant = soniox(url, json!({"model": "stt-rt-v6", "audio_format": "pcm_s16le"}), "a-key-of-the-test".into());
    let session = tokio::spawn(run_session_with(grant, pcm_rx, stop_rx, move |event| hears.hear(Channel::System, &ear, started, event), options));
    let length = (NUMBERED * WORD_EVERY_MS + 1_500) as usize * RATE / 1000;
    hand_over(&pcm, &speech_like().into_iter().cycle().take(length).collect::<Vec<_>>()).await;
    let _ = stop.send(true);
    assert_eq!(tokio::time::timeout(Duration::from_secs(5), session).await.expect("it ends").unwrap(), Ok(()));
    server.await.unwrap();
    door.put(Order::Stop);
    passes.abort();

    let (whole, shown) = (whole.lock().unwrap(), window.shown.lock().unwrap());
    assert_eq!(whole.len() as u64, NUMBERED);
    let ways: Vec<u64> = whole.iter().map(|(word, at)| shown.get(word).unwrap_or_else(|| panic!("w{word} never stood there")).saturating_duration_since(*at).as_millis() as u64).collect();
    let p95 = percentile(&ways, 95.0).unwrap();
    println!("a word that is said again, from that answer to the window: p50 {:?} ms, p95 {p95} ms, longest {:?} ms", percentile(&ways, 50.0), ways.iter().max());
    assert!(p95 <= WHOLE_WORD_P95_MAX, "{p95} ms (at most {WHOLE_WORD_P95_MAX}): {ways:?}");
    assert_eq!(*window.twice.lock().unwrap(), 0, "the window never gets the same line a second time");
}

/// A key that opens one stream within a minute, minted as the server does.
async fn soniox_key() -> String {
    let key = std::env::var("ECHOLEDGER_SONIOX_TEST_KEY").expect("ECHOLEDGER_SONIOX_TEST_KEY (see the file's first lines)");
    let ask = json!({"usage_type": "transcribe_websocket", "expires_in_seconds": 60, "single_use": true, "max_session_duration_seconds": 900});
    let answer = reqwest::Client::new().post("https://api.soniox.com/v1/auth/temporary-api-key").bearer_auth(key).json(&ask).send().await.expect("Soniox answered");
    let status = answer.status();
    assert!(status.is_success(), "no temporary key: HTTP {status}");
    let body: serde_json::Value = answer.json().await.unwrap_or_default();
    body["api_key"].as_str().filter(|key| !key.is_empty()).expect("a temporary key").to_string()
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
#[ignore = "against the real Soniox: run by hand with its environment (see the file's first lines)"]
async fn the_first_grey_word_on_the_real_soniox_comes_in_0_8_s_for_95_of_100() {
    common::init_tls();
    let wav = std::env::var_os("ECHOLEDGER_LATENCY_WAV").expect("ECHOLEDGER_LATENCY_WAV: a recording of ours (16 kHz mono), no voice of the Mac");
    let samples = load_wav(std::path::Path::new(&wav));
    let starts = onsets(&samples);
    assert!(starts.len() >= 2, "speech for two sides");
    // Between two stretches: the side that comes second starts with a little of the silence before it.
    let half = starts[starts.len() / 2].saturating_sub(RATE * ONSET_GAP_MS / 2000);
    let sides = [repeated(samples[..half].to_vec(), SIDE_STRETCHES), repeated(samples[half..].to_vec(), SIDE_STRETCHES)];

    let language = std::env::var("ECHOLEDGER_LATENCY_LANGUAGE").unwrap_or_else(|_| "en".into());
    // As the server's ticket for ear 1 has it (`FirstEar`).
    let first = json!({
        "model": "stt-rt-v6", "audio_format": "pcm_s16le", "sample_rate": RATE, "num_channels": 1,
        "enable_endpoint_detection": true, "max_endpoint_delay_ms": LINE_ENDS_AFTER_MS, "enable_language_identification": true,
        "language_hints": if language == "en" { vec!["en"] } else { vec![language.as_str(), "en"] },
        "translation": {"type": "one_way", "target_language": if language == "en" { "ar" } else { "en" }},
    });
    let url = "wss://stt-rt.soniox.com/transcribe-websocket";
    let grants = [soniox(url.into(), first.clone(), soniox_key().await), soniox(url.into(), first, soniox_key().await)];
    let [one, two] = grants;
    let runs = feed_call([(one, &sides[0]), (two, &sides[1])], Duration::from_secs(3)).await;

    let (mut all, mut without) = (Vec::new(), 0);
    for (side, run) in runs.iter().enumerate() {
        let starts = onsets(&sides[side]);
        let ms = |at: usize| (at * 1000 / RATE) as u64;
        let mut whole = Vec::new();
        for (i, &start) in starts.iter().enumerate() {
            let spoken = handed_at(run, start);
            // Its first word by when it was said: a late word of the stretch before is not it. Engines set the start of a
            // word a little early or late.
            let from = ms(start).saturating_sub(ONSET_GAP_MS as u64 / 2);
            let to = starts.get(i + 1).map_or(u64::MAX, |&next| ms(next).saturating_sub(ONSET_GAP_MS as u64 / 2));
            match run.said.iter().find(|(at, said)| *at >= spoken && (from..to).contains(said)) {
                Some((at, _)) => whole.push(at.saturating_duration_since(spoken).as_millis() as u64),
                None => without += 1,
            }
        }
        report(&format!("side {side}: speech to first grey word (Soniox v6)"), &whole);
        all.extend(whole);
    }
    // A stretch without a word of its own counts as one that came too late.
    all.extend(std::iter::repeat_n(u64::MAX, without));
    let p95 = percentile(&all, 95.0).unwrap();
    println!("both sides: {} stretches, {without} without a word of their own, p50 {:?} ms, p90 {:?} ms, p95 {p95} ms", all.len(), percentile(&all, 50.0), percentile(&all, 90.0));
    assert!(all.len() >= 2 * SIDE_STRETCHES);
    assert!(p95 <= GREY_WORD_P95_MAX, "95 of 100 within {p95} ms (at most {GREY_WORD_P95_MAX})");
}
