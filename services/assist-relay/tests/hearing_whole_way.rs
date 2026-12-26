//! The clip that leaves the relay holds the words of its line, all of them and whole, and no other: the whole way from the app's
//! keeper over a real socket through the relay to the engines, in English, Arabic and Urdu.
//!
//! Every word has a sound of its own, another one for each speaker. The engines here know nothing about the call: they write the
//! words that they find whole in the sound they get, and [`CUT`] for a part of one. So a clip from a wrong place, of the other
//! side, of another call or without the end of a word gives another text. All words, voices and numbers are invented.

#[path = "../../madad-sound/tests/common/mod.rs"]
mod sound;

mod common;
mod stage;

use std::net::SocketAddr;
use std::sync::{Arc, Mutex, OnceLock};
use std::time::Duration;

use assist_relay::config::RelayConfig;
use assist_relay::hearing::Calls;
use assist_relay::hearing::ears::{Ears, SecondEars};
use futures_util::StreamExt;
use futures_util::future::join_all;
use madad_engines::engine::Pending;
use madad_engines::{
    Ask, Choice, Clip, ClipEngine, EngineError, Heard, Info, Judge, JudgeAsk, Verdict, registry,
};
use madad_sound::{Encoder, Format, PACKET_SAMPLES, SAMPLES_PER_MS, Side};
use serde_json::{Value, json};
use sound::{Numbers, voice};
use tokio::net::TcpStream;
use tokio::time::sleep;
use tokio_tungstenite::MaybeTlsStream;
use tokio_tungstenite::tungstenite::client::IntoClientRequest;

use common::{harness, listen_with};
use stage::{AGAIN, App, claims, signer};

/// What an engine writes for sound that is no whole word.
const CUT: &str = "[cut]";
/// So much sound around its line a second engine gets: 0.3 s before it and after it (plan 10, section 4). A clip that starts at
/// the pause has edges on whole packets of 20 ms.
const AROUND_MS: u64 = 300 + 20;
/// An ear can put the edge of a line so far inside its words. Without this much sound beside it nobody knows whether a word is cut.
const EDGE_MS: u64 = 150;
/// A call that this machine was too slow for says nothing about the way: it runs again, so often in all. What left the relay is
/// looked at every time, and one wrong clip is one too many.
const TRIES: usize = 3;
/// The calls begin one after the other, only the first two at once.
const APART: Duration = Duration::from_millis(400);

// ---- What is said ----

/// One language: what stands before and after a number, and numbers as people say them.
struct Speech {
    lang: &'static str,
    around: [(&'static str, &'static str); 3],
    numbers: [(&'static str, u64); 5],
}

const SPEECHES: [Speech; 3] = [
    Speech {
        lang: "en",
        around: [
            ("We can deliver", "pieces to your shop."),
            ("The price is now", "riyals for the machine."),
            ("I will pay", "dollars to the driver."),
        ],
        numbers: [
            ("four thousand", 4_000),
            ("twelve thousand", 12_000),
            ("thirty five thousand", 35_000),
            ("nine hundred", 900),
            ("two thousand", 2_000),
        ],
    },
    Speech {
        lang: "ar",
        around: [
            ("نقدر نسلم", "قطعة للمحل"),
            ("السعر الآن", "ريال للمكينة"),
            ("أنا أدفع", "درهم للسائق"),
        ],
        numbers: [
            ("أربعة آلاف", 4_000),
            ("اثني عشر ألف", 12_000),
            ("خمسة وعشرين ألف", 25_000),
            ("ثلاثين ألف", 30_000),
            ("تسعة آلاف", 9_000),
        ],
    },
    Speech {
        lang: "ur",
        around: [
            ("ہم", "پیس دے سکتے ہیں"),
            ("قیمت اب", "روپے ہے"),
            ("میں ڈرائیور کو", "درہم دوں گا"),
        ],
        numbers: [
            ("چار ہزار", 4_000),
            ("بارہ ہزار", 12_000),
            ("پچیس ہزار", 25_000),
            ("تیس ہزار", 30_000),
            ("نو ہزار", 9_000),
        ],
    },
];

/// What the live engine makes of a number.
#[derive(Debug, Clone, Copy, PartialEq)]
enum Ear1 {
    Sure,
    /// The right one, and it says that it is not sure: one more engine listens, and nobody sees it.
    Unsure,
    /// Another number, and it is sure: a red line, and the line is heard again.
    Wrong,
}

/// Who speaks: the call, and the side in it.
type Speaker = (usize, Side);

/// One line as it is said, with its places in the recording.
#[derive(Clone)]
struct Line {
    side: Side,
    lang: &'static str,
    said: String,
    value: u64,
    /// First and last sound of its words.
    from_ms: u64,
    to_ms: u64,
    ear1: Ear1,
    /// What the live engine writes, where it says that the line is, and when it says so.
    wrote: String,
    ear1_ms: (u64, u64),
    ends_ms: u64,
}

// ---- The sound of it ----

/// A word of a speaker, and how it sounds.
#[derive(Clone)]
struct Sounds {
    who: Speaker,
    word: String,
    samples: Vec<i16>,
}

fn at(ms: u64) -> usize {
    ms as usize * SAMPLES_PER_MS
}

/// The sound of this word, 130 to 300 ms long. Nobody else says it like this.
fn sound_of(who: Speaker, word: &str) -> Vec<i16> {
    let start = (who.0 as u64 * 2 + u64::from(who.1 == Side::Me) + 1).wrapping_mul(0x9e37_79b9);
    let seed = word.bytes().fold(start, |seed, byte| {
        (seed ^ u64::from(byte)).wrapping_mul(0x100_0000_01b3)
    });
    voice(seed, 130 + (seed >> 20) as usize % 170)
}

/// One call: its lines, the sound of both sides, and what the app does about it.
#[derive(Clone)]
struct Call {
    number: usize,
    /// Where the recording is when the app connects. All places of its lines count from here.
    began_at_ms: u64,
    /// How late its sound comes to the relay.
    late_ms: u64,
    lines: Vec<Line>,
    sides: [(Side, Vec<Vec<u8>>); 2],
    dictionary: Vec<Sounds>,
    /// The pieces of the other side that start here get lost.
    lost_ms: Vec<u64>,
}

impl Call {
    /// Five lines, the fourth one by our user while the other side still talks.
    fn new(number: usize) -> Call {
        // The first two calls run on one clock, to the millisecond.
        let mut chance = Numbers::new(40 + number.max(1) as u64);
        let speech = &SPEECHES[number % 3];
        let mut call = Call {
            number,
            began_at_ms: 0,
            late_ms: 0,
            lines: Vec::new(),
            sides: [(Side::Them, Vec::new()), (Side::Me, Vec::new())],
            dictionary: Vec::new(),
            lost_ms: Vec::new(),
        };
        // Two people in a room that is not quite silent.
        let mut noise = Numbers::new(7 + number as u64);
        let mut room =
            |ms: u64| -> Vec<i16> { (0..at(ms)).map(|_| noise.between(0, 25) as i16 - 12).collect() };
        let mut sides = [room(40_000), room(40_000)];
        let mut next_ms = 600;
        for n in 0..5 {
            let side = if n == 3 { Side::Me } else { Side::Them };
            let (before, after) = speech.around[(n + number) % 3];
            let k = (2 * n + number) % 5;
            let ((words, value), (wrong, _)) = (speech.numbers[k], speech.numbers[(k + 2) % 5]);
            let line = |number: &str| format!("{before} {number} {after}");
            let said = line(words);
            let ear1 = [Ear1::Wrong, Ear1::Unsure, Ear1::Sure][(n + number / 3) % 3];
            // Our user begins while the third line runs.
            let from_ms = match (side, call.lines.last()) {
                (Side::Me, Some(last)) => last.from_ms + 350,
                _ => next_ms,
            };
            let mut now_ms = from_ms;
            let mut to_ms = from_ms;
            // In some lines one word runs into the next.
            let most_quiet = [1, 130, 90][n % 3];
            for word in said.split_whitespace() {
                let samples = sound_of((number, side), word);
                let track = &mut sides[usize::from(side == Side::Me)];
                track[at(now_ms)..][..samples.len()].copy_from_slice(&samples);
                to_ms = now_ms + (samples.len() / SAMPLES_PER_MS) as u64;
                now_ms = to_ms + chance.between(most_quiet / 2, most_quiet);
                if !call.dictionary.iter().any(|known| known.who.1 == side && known.word == word) {
                    call.dictionary.push(Sounds {
                        who: (number, side),
                        word: word.to_owned(),
                        samples,
                    });
                }
            }
            // An ear puts the edges of a line up to 120 ms inside its words.
            let ear1_ms = (from_ms + chance.between(0, 120), to_ms - chance.between(0, 120));
            call.lines.push(Line {
                side,
                lang: speech.lang,
                value,
                from_ms,
                to_ms,
                ear1,
                wrote: if ear1 == Ear1::Wrong { line(wrong) } else { said.clone() },
                said,
                ear1_ms,
                ends_ms: to_ms + chance.between(350, 900),
            });
            if side == Side::Them {
                next_ms = to_ms + chance.between(750, 1_400);
            }
        }
        // The last sound has some room behind it.
        for (samples, (_, packets)) in sides.iter().zip(&mut call.sides) {
            let mut encoder = Encoder::new(Format::Opus).unwrap();
            let until = at(next_ms.next_multiple_of(100) + 1_000);
            let parts = samples[..until].as_chunks::<PACKET_SAMPLES>().0;
            packets.extend(parts.iter().map(|part| encoder.encode(part).unwrap().as_ref().to_vec()));
        }
        call
    }

    /// Whether a piece that got lost can have sound of this line, by what ear 1 says about its edges.
    fn is_lost(&self, line: &Line) -> bool {
        let is_in = |lost: &u64| *lost < line.ear1_ms.1 + EDGE_MS && line.ear1_ms.0 < lost + 100 + EDGE_MS;
        line.side == Side::Them && self.lost_ms.iter().any(is_in)
    }

    fn name(&self) -> &'static str {
        const NAMES: [&str; 12] = [
            "c-1", "c-2", "c-3", "c-4", "c-5", "c-6", "c-7", "c-8", "c-9", "c-10", "c-11", "c-12",
        ];
        NAMES[self.number]
    }
}

/// The ten calls, made once: to pack that much sound takes a while.
fn calls() -> Vec<Call> {
    static CALLS: OnceLock<Vec<Call>> = OnceLock::new();
    let made = || {
        std::thread::scope(|threads| {
            let calls: Vec<_> = (0..10).map(|number| threads.spawn(move || Call::new(number))).collect();
            calls.into_iter().map(|call| call.join().unwrap()).collect()
        })
    };
    CALLS.get_or_init(made).clone()
}

// ---- Engines that hear ----

/// A clip that left the relay, and the words in it.
#[derive(Debug, Clone)]
struct Left {
    engine: &'static str,
    ms: u64,
    words: Vec<(Option<Speaker>, String)>,
}

impl Left {
    fn text(&self) -> String {
        let words: Vec<&str> = self.words.iter().map(|(_, word)| word.as_str()).collect();
        words.join(" ")
    }

    /// Whether these words of this speaker are in it, all of them and one after the other.
    fn holds(&self, who: Speaker, said: &str) -> bool {
        let said: Vec<_> = said
            .split_whitespace()
            .map(|word| (Some(who), word.to_owned()))
            .collect();
        self.words.windows(said.len()).any(|part| part == said)
    }
}

/// How alike two pieces are in every `step`th sample: 1 is the same but for the volume, 0 has nothing in common.
fn alike(one: &[i16], two: &[i16], step: usize) -> f64 {
    let (mut both, mut of_one, mut of_two) = (0_i64, 0_i64, 0_i64);
    for n in (0..two.len()).step_by(step) {
        let (x, y) = (i64::from(one[n]), i64::from(two[n]));
        both += x * y;
        of_one += x * x;
        of_two += y * y;
    }
    both as f64 / (of_one as f64 * of_two as f64).sqrt().max(1.0)
}

/// What all engines share: how every word of all calls sounds, and every clip they got.
#[derive(Default)]
struct Hearing {
    dictionary: OnceLock<Vec<Sounds>>,
    left: Mutex<Vec<(&'static str, Clip)>>,
}

impl Hearing {
    /// The words in this sound, one after the other.
    fn listen(&self, clip: &[i16]) -> Vec<(Option<Speaker>, String)> {
        const MS: usize = SAMPLES_PER_MS;
        /// So much of a word tells it from nearly all others.
        const FIRST: usize = 30 * MS;
        let loud = |from: usize| {
            let part = &clip[from..clip.len().min(from + MS)];
            part.iter().map(|sample| u32::from(sample.unsigned_abs())).sum::<u32>() > 150 * part.len() as u32
        };
        /// Packed sound rings on for a moment behind a word.
        const RINGS: usize = 20 * MS;
        let mut words = Vec::new();
        let (mut now, mut rings_until) = (0, 0);
        let mut speaker = None;
        while now < clip.len() {
            if !loud(now) {
                now += MS;
                continue;
            }
            // The one who spoke before most likely speaks on. All others are tried after that.
            let (own, others): (Vec<_>, Vec<_>) =
                self.dictionary.get().unwrap().iter().partition(|known| Some(known.who) == speaker);
            let best = [own, others].iter().find_map(|all| {
                (now.saturating_sub(4 * MS)..=now + 4 * MS)
                    .step_by(MS)
                    .flat_map(|from| all.iter().map(move |known| (from, known)))
                    .filter_map(|(from, known)| {
                        let part = clip.get(from..from + known.samples.len())?;
                        (alike(part, &known.samples[..FIRST], 4) > 0.6).then(|| (alike(part, &known.samples, 2), from, *known))
                    })
                    .filter(|(alike, ..)| *alike > 0.85)
                    .max_by(|one, two| one.0.total_cmp(&two.0))
            });
            if let Some((_, from, known)) = best {
                speaker = Some(known.who);
                words.push((Some(known.who), known.word.clone()));
                now = from + known.samples.len();
                rings_until = now + RINGS;
                continue;
            }
            if now < rings_until {
                now += MS;
                continue;
            }
            words.push((None, CUT.to_owned()));
            // On to the next quiet moment: 20 ms without a voice.
            while now < clip.len() && (0..20).any(|ms| now + ms * MS < clip.len() && loud(now + ms * MS)) {
                now += MS;
            }
        }
        words
    }

    /// What this engine writes for the clip. It counts as gone out at once, also when nobody waits for the answer any more.
    async fn hear(self: &Arc<Self>, engine: &'static str, clip: &Clip) -> String {
        self.left.lock().unwrap().push((engine, clip.clone()));
        let (hearing, clip) = (Arc::clone(self), clip.clone());
        let words = tokio::task::spawn_blocking(move || hearing.listen(clip.samples())).await.unwrap();
        let words: Vec<String> = words.into_iter().filter(|(who, _)| who.is_some()).map(|(_, word)| word).collect();
        words.join(" ")
    }

    /// Every clip that left the relay, in its order.
    fn all_left(&self) -> Vec<Left> {
        let left = self.left.lock().unwrap();
        let each = |(engine, clip): &(&'static str, Clip)| Left { engine, ms: clip.ms(), words: self.listen(clip.samples()) };
        std::thread::scope(|threads| {
            let parts: Vec<_> = left.chunks(left.len().div_ceil(6).max(1)).map(|part| threads.spawn(move || part.iter().map(each).collect::<Vec<_>>())).collect();
            parts.into_iter().flat_map(|part| part.join().unwrap()).collect()
        })
    }
}

struct Listens {
    info: &'static Info,
    hearing: Arc<Hearing>,
}

impl std::fmt::Debug for Listens {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(self.info.id)
    }
}

impl ClipEngine for Listens {
    fn info(&self) -> &'static Info {
        self.info
    }

    fn hear<'a>(&'a self, clip: &'a Clip, _: &'a Ask<'a>) -> Pending<'a, Result<Heard, EngineError>> {
        Box::pin(async move {
            let text = self.hearing.hear(self.info.id, clip).await;
            sleep(Duration::from_millis(250)).await;
            Ok(Heard {
                engine: self.info.id,
                model: self.info.models[0],
                text,
                words: Vec::new(),
                confidence: None,
                ms: 250,
                billed_ms: clip.ms(),
                cost_micro_usd: 100,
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

impl Judge for Listens {
    fn info(&self) -> &'static Info {
        self.info
    }

    fn decide<'a>(&'a self, clip: &'a Clip, ask: &'a JudgeAsk<'a>) -> Pending<'a, Result<Verdict, EngineError>> {
        Box::pin(async move {
            let heard = self.hearing.hear(self.info.id, clip).await;
            sleep(Duration::from_millis(250)).await;
            let choice = match (heard.contains(ask.a), heard.contains(ask.b)) {
                (true, false) => Choice::A,
                (false, true) => Choice::B,
                _ => Choice::CannotTell,
            };
            Ok(Verdict {
                judge: self.info.id,
                model: self.info.models[0],
                choice,
                ms: 250,
                cost_micro_usd: 100,
            })
        })
    }

    fn set_enabled(&self, _: bool) {}

    fn give_way(&self, _: Duration) {}
}

// ---- The relay, and the app on its socket ----

/// The relay as it runs, with its own server and sockets. Only the companies behind the engines are not there.
async fn relay(hearing: &Arc<Hearing>) -> SocketAddr {
    let mut config = RelayConfig::built_in();
    config.calls.enabled = true;
    config.calls.keys = vec![signer().public()];
    let mut harness = harness(config);
    let config = harness.state.config.clone();
    let (ears, again) = {
        let now = config.get();
        (now.ears.clone(), now.again.clone())
    };
    let (engines, judges) = (Arc::clone(hearing), Arc::clone(hearing));
    let ears = Arc::new(SecondEars::made_by(
        ears,
        again,
        Box::new(move |id, _, _| {
            let info = registry::info(id).unwrap();
            Ok(Arc::new(Listens { info, hearing: Arc::clone(&engines) }))
        }),
        Box::new(move |id, _, _| {
            let info = registry::info(id).unwrap();
            Ok(Arc::new(Listens { info, hearing: Arc::clone(&judges) }))
        }),
    ));
    let companies = ["azure_mai", "openai", "elevenlabs", "groq", "echonova", "munsit", "gemini"];
    let keys: serde_json::Map<String, Value> =
        companies.iter().map(|company| ((*company).to_owned(), json!({"key": "a"}))).collect();
    ears.take_keys(serde_json::from_value(json!({ "keys": keys })).unwrap());
    harness.state.calls = Calls::new(config, "echoledger", ears);
    listen_with(harness).await.addr
}

/// The app of this call, from its first sound until all its lines are clear by two ears, or 8 seconds after its last sound.
async fn runs(addr: SocketAddr, call: &Call) -> App<MaybeTlsStream<TcpStream>> {
    let user = format!("user-{}", call.number);
    let token = signer().sign(&claims(AGAIN, call.name(), &user));
    let mut request = format!("ws://{addr}/v1/call").into_client_request().unwrap();
    request.headers_mut().insert("authorization", format!("Bearer {token}").parse().unwrap());
    let (mut socket, _) = tokio_tungstenite::connect_async(request).await.expect("a socket");
    let ready = socket.next().await.unwrap().unwrap();
    let ready: Value = serde_json::from_str(ready.to_text().unwrap()).unwrap();
    assert_eq!((&ready["type"], &ready["sound"]), (&json!("ready"), &json!(true)));
    let mut app = App::over(socket, true, call.name(), call.began_at_ms).await;

    // When what goes to the relay: each piece when its last sound is over, each line when the live engine ends it.
    enum Goes<'a> {
        Piece(Side, u64, &'a [Vec<u8>]),
        End(&'a Line),
    }
    let mut goes: Vec<(u64, Goes<'_>)> = Vec::new();
    for (side, packets) in &call.sides {
        for (n, piece) in packets.chunks(5).enumerate() {
            let from_ms = n as u64 * 100;
            if !call.lost_ms.contains(&from_ms) || *side == Side::Me {
                goes.push((from_ms + 100 + call.late_ms, Goes::Piece(*side, from_ms, piece)));
            }
        }
    }
    goes.extend(call.lines.iter().map(|line| (line.ends_ms, Goes::End(line))));
    goes.sort_by_key(|(at_ms, _)| *at_ms);
    for (at_ms, what) in goes {
        app.pass((call.began_at_ms + at_ms).saturating_sub(app.at_ms())).await;
        match what {
            Goes::Piece(side, from_ms, packets) => app.piece(side, call.began_at_ms + from_ms, packets).await,
            Goes::End(line) => {
                let conf = if line.ear1 == Ear1::Unsure { 0.4 } else { 0.97 };
                let words: Vec<Value> =
                    line.wrote.split_whitespace().map(|word| json!({"text": word, "conf": conf})).collect();
                let side = if line.side == Side::Me { "me" } else { "them" };
                let (start_ms, end_ms) = (call.began_at_ms + line.ear1_ms.0, call.began_at_ms + line.ear1_ms.1);
                app.put("end", json!({"side": side, "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms,
                    "text": line.wrote, "words": words, "conf": 0.9, "lang": line.lang}))
                    .await;
            }
        }
    }
    for _ in 0..16 {
        app.pass(500).await;
        if call.lines.iter().all(|line| shown(&app, line).is_some_and(|shown| call.is_lost(line) || is_clear(shown))) {
            break;
        }
    }
    app
}

/// Runs these calls at the same time. Every clip that left.
async fn run(calls: &[&Call]) -> (Vec<App<MaybeTlsStream<TcpStream>>>, Vec<Left>) {
    let hearing = Arc::new(Hearing::default());
    let all = calls.iter().flat_map(|call| call.dictionary.clone()).collect();
    assert!(hearing.dictionary.set(all).is_ok());
    let addr = relay(&hearing).await;
    let apps = join_all(calls.iter().copied().enumerate().map(|(n, call)| async move {
        sleep(APART * n.saturating_sub(1) as u32).await;
        runs(addr, call).await
    }))
    .await;
    (apps, hearing.all_left())
}

/// How the windows show this line at the end.
fn shown<'a, S>(app: &'a App<S>, line: &Line) -> Option<&'a Value> {
    let side = if line.side == Side::Me { "me" } else { "them" };
    let lines = app.seen.iter().rev().filter_map(|(_, message)| message.pointer("/data/line"));
    lines.into_iter().find(|shown| shown["side"] == side && shown["heard"]["text"] == line.wrote.as_str())
}

/// Clear, and not only because the second ear is late: its answer may still open a doubt.
fn is_clear(line: &Value) -> bool {
    line["ears"] == 2 && line["facts"].as_array().unwrap().iter().all(|fact| fact["state"] == "clear")
}

// ---- The tests ----

/// 50 lines in 10 calls at once, two of them on the same clock. Some have slow sound, one is three hours old. Every clip that any
/// engine or judge gets holds a line whole, and the ordinary one nothing else. What ear 1 heard wrong is right at the end.
#[tokio::test(flavor = "multi_thread")]
async fn fifty_of_fifty_lines_reach_the_engines_with_all_their_words_and_no_other() {
    let mut calls = calls();
    calls[4].began_at_ms = 3 * 60 * 60 * 1_000;
    (calls[6].late_ms, calls[7].late_ms) = (450, 450);
    assert_eq!(calls.iter().map(|call| call.lines.len()).sum::<usize>(), 50);
    let whole = run_and_check(&calls).await;
    assert_eq!(whole, 50);
}

/// A line with a hole in its sound is given to nobody, and the app is told: an engine would hear a part of it and take that for
/// all. That holds beside the edges of ear 1 too, which lie inside the words. The lines around it are as whole as ever, and one
/// with a hole further away has all its words.
#[tokio::test(flavor = "multi_thread")]
async fn a_line_that_lost_a_piece_of_its_sound_reaches_no_engine_and_its_neighbours_are_whole() {
    let mut calls = calls();
    calls.truncate(9);
    for call in &mut calls {
        // Two lines of each call, so that every language has each kind. The first line has no early start, these have.
        let (one, two) = (&call.lines[1], &call.lines[4]);
        let hole = |at_ms: u64| at_ms / 100 * 100;
        let inside = [one.ear1_ms.0, one.from_ms.midpoint(one.to_ms), one.ear1_ms.1 - 1][call.number / 3];
        let (first, last) = (hole(two.from_ms), hole(two.to_ms - 1));
        let (from_ms, to_ms) = two.ear1_ms;
        let (beside, ear1_ms) = match call.number / 3 {
            // The first sound of the line is gone, and ear 1 says that it begins right behind that.
            0 => (first, (first + 100, to_ms)),
            // The same at its end.
            1 => (last, (from_ms, last - 10)),
            // This one lies before the line.
            _ => (hole(from_ms - EDGE_MS) - 100, (from_ms, to_ms)),
        };
        call.lost_ms = vec![hole(inside), beside];
        call.lines[4].ear1_ms = ear1_ms;
        let lost: Vec<bool> = call.lines.iter().map(|line| call.is_lost(line)).collect();
        assert_eq!(lost, [false, true, false, false, call.number < 6], "call {}", call.number);
    }
    assert_eq!(run_and_check(&calls).await, 6 * 3 + 3 * 4);
}

/// Sound that comes later than the relay waits for it: a line gets no clip then, and never one without its last word.
#[tokio::test(flavor = "multi_thread")]
async fn a_line_whose_last_sound_is_too_late_reaches_no_engine() {
    let mut calls = calls().split_off(4);
    for (call, late_ms) in calls.iter_mut().zip([1_150, 1_250, 1_350, 1_450, 1_550, 1_650]) {
        call.late_ms = late_ms;
    }
    let calls: Vec<&Call> = calls.iter().collect();
    let (apps, left) = run(&calls).await;
    let (mut wrong, mut known, mut told) = (Vec::new(), vec![false; left.len()], 0);
    for (call, app) in calls.iter().zip(&apps) {
        looks_at(call, app, &left, &mut known, &mut wrong);
        told += app.no_clip.iter().filter(|why| *why == "not_yet").count();
    }
    wrong.extend(unknown(&left, &known));
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
    assert!(told > 0, "no line was too late");
}

/// The clips that hold no line of any call.
fn unknown<'a>(left: &'a [Left], known: &'a [bool]) -> impl Iterator<Item = String> + 'a {
    let clips = left.iter().zip(known).filter(|(_, known)| !**known).map(|(clip, _)| clip);
    clips.map(|clip| format!("no line of any call in {} ms for {}: {}", clip.ms, clip.engine, clip.text()))
}

/// Runs the calls and looks at every clip that left. How many lines reached an engine whole and alone.
async fn run_and_check(calls: &[Call]) -> usize {
    let mut calls: Vec<&Call> = calls.iter().collect();
    let mut whole = 0;
    for tries_left in (0..TRIES).rev() {
        let (apps, left) = run(&calls).await;
        let mut wrong = Vec::new();
        let mut known = vec![false; left.len()];
        let mut again = Vec::new();
        for (call, app) in calls.into_iter().zip(&apps) {
            let (lines, missing) = looks_at(call, app, &left, &mut known, &mut wrong);
            if missing.is_empty() {
                whole += lines;
            } else if tries_left > 0 {
                println!("call {} runs again: {}", call.number, missing.join("; "));
                again.push(call);
            } else {
                wrong.extend(missing);
            }
        }
        wrong.extend(unknown(&left, &known));
        println!("{whole} lines whole and alone until now, {} clips", left.len());
        assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
        calls = again;
        if calls.is_empty() {
            break;
        }
    }
    whole
}

/// Looks at one call. How many of its lines reached an engine whole and alone, and what is not there although it should be: then
/// something is too slow, or broken. A clip that is there and not right goes to `wrong`.
fn looks_at<S>(call: &Call, app: &App<S>, left: &[Left], known: &mut [bool], wrong: &mut Vec<String>) -> (usize, Vec<String>) {
    let (mut whole, mut lost, mut missing) = (0, Vec::new(), Vec::new());
    for line in &call.lines {
        let who = (call.number, line.side);
        let what = format!("call {} {:?} {}, {:?}, late {}", call.number, line.side, line.lang, line.ear1, call.late_ms);
        let end = shown(app, line).unwrap_or_else(|| panic!("{what}: no such line"));
        let holds: Vec<usize> = (0..left.len()).filter(|n| left[*n].holds(who, &line.said)).collect();
        if call.is_lost(line) {
            lost.push("gap");
            // Then only ear 1 speaks for its number.
            if !holds.is_empty() || end["ears"] != 1 {
                wrong.push(format!("{what}: a line with a hole is in {} clips, at the end {end}", holds.len()));
            }
            continue;
        }
        // The edges of ear 1 lie inside the words, so no ordinary clip is longer.
        let most_ms = line.to_ms - line.from_ms + 2 * AROUND_MS;
        let (mut short, mut longer) = (0, 0);
        for n in holds {
            let clip = &left[n];
            known[n] = true;
            if clip.ms <= most_ms {
                short += 1;
                if clip.words.len() != line.said.split_whitespace().count() {
                    wrong.push(format!("{what}: more than the line in {} ms for {}: {}", clip.ms, clip.engine, clip.text()));
                }
                continue;
            }
            longer += 1;
            // Around it are its neighbours of the same side, and only the outermost word may be cut.
            let last = clip.words.len() - 1;
            let mut words = clip.words.iter().enumerate();
            if words.any(|(n, (from, _))| from.map_or(n != 0 && n != last, |from| from != who)) {
                wrong.push(format!("{what}: not its neighbours in {} ms for {}: {}", clip.ms, clip.engine, clip.text()));
            }
        }
        if short == 0 {
            missing.push(format!("{what}: no clip with these words alone: {}", line.said));
        }
        if line.ear1 == Ear1::Wrong && (short < 2 || longer == 0) {
            missing.push(format!("{what}: heard again {longer} times with more around it, {short} times without"));
        }
        let facts = &end["facts"];
        if !is_clear(end) || facts[0]["value"] != line.value || !facts[1].is_null() {
            missing.push(format!("{what}: said {}, at the end {facts}", line.said));
        }
        whole += usize::from(short > 0);
    }
    if app.no_clip != lost || !app.told.is_empty() {
        missing.push(format!("call {}: {:?} {:?}", call.number, app.no_clip, app.told));
    }
    (whole, missing)
}
