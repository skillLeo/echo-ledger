//! The clip that leaves the relay holds the words of its line, all of them and whole, and no other: the whole way from the app's
//! keeper over a connection through the relay to the engines, in English, Arabic and Urdu.
//!
//! The clock is tokio's own, which stands still while anything works, and the connection is in memory: so no line depends on how
//! fast this machine is. On a real clock a machine that stood for a second looked like a connection that did, and the relay then
//! rightly gave a line to nobody. The relay behind a real socket: `hearing_load.rs`.
//!
//! Every word has a sound of its own, another one for each speaker. The engines here know nothing about the call: they write the
//! words that they find whole in the sound they get, and [`CUT`] for a part of one. So a clip from a wrong place, of the other
//! side, of another call or without the end of a word gives another text. All words, voices and numbers are invented.

#[path = "../../madad-sound/tests/common/mod.rs"]
mod sound;

mod common;
mod stage;

use std::collections::VecDeque;
use std::sync::{Arc, Mutex, OnceLock};
use std::time::Duration;

use assist_relay::config::RelayConfig;
use assist_relay::hearing::Calls;
use assist_relay::hearing::ears::{Ears, SecondEars};
use assist_relay::server::router;
use axum::Router;
use futures_util::StreamExt;
use futures_util::future::join_all;
use hyper::server::conn::http1;
use hyper_util::rt::TokioIo;
use hyper_util::service::TowerToHyperService;
use madad_engines::engine::Pending;
use madad_engines::{
    Ask, Choice, Clip, ClipEngine, EngineError, Heard, Info, Judge, JudgeAsk, Verdict, registry,
};
use madad_record::output::Message as Said;
use madad_record::way::{Next, Sound, Way};
use madad_record::{Job, Out};
use madad_sound::{Encoder, Format, PACKET_SAMPLES, SAMPLES_PER_MS, Side};
use serde_json::{Value, json};
use sound::{Numbers, voice};
use tokio::io::{AsyncRead, AsyncWrite, DuplexStream, duplex};
use tokio::time::sleep;
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::client::IntoClientRequest;

use common::harness;
use stage::{AGAIN, App, claims, signer};

/// What an engine writes for sound that is no whole word.
const CUT: &str = "[cut]";
/// So much sound around its line a second engine gets: 0.3 s before it and after it (plan 10, section 4). A clip that starts at
/// the pause has edges on whole packets of 20 ms.
const AROUND_MS: u64 = 300 + 20;
/// An ear can put the edge of a line so far inside its words. Without this much sound beside it nobody knows whether a word is cut.
const EDGE_MS: u64 = 150;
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
    /// The word behind the number when it is a coin.
    coin: Option<&'static str>,
    /// What ear 1 heard for it when that is wrong.
    misheard: Option<u64>,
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
    /// The pieces of the other side that start here get lost, and those of our user.
    lost_ms: Vec<u64>,
    lost_mine_ms: Vec<u64>,
    /// The sound of the other side comes so much later than that of our user, all the time.
    theirs_later_ms: u64,
    /// From here on everything comes so much later.
    slow_from_ms: (u64, u64),
    /// The connection stalls from here to here: what is due meanwhile goes at its end.
    stall_ms: (u64, u64),
    /// The live engine ends a line at its own time, however late the sound is.
    is_end_in_time: bool,
    /// The app's connection has died, and here it is back with a new one. What it says of a line meanwhile goes over that one.
    back_at_ms: Option<u64>,
    /// What our user said while the connection was dead waited in the app, and goes over the new one.
    is_mine_kept: bool,
    /// The recording is paused at these places, for so long.
    pauses_ms: Vec<(u64, u64)>,
    /// Our user pauses here for good, and the app throws away the sound that still waits. What it says of the captions then.
    ends_ms: Option<(u64, &'static str)>,
    /// The app's connection takes nothing for a while, and meanwhile its sound stops and goes on.
    blocked: Option<Blocked>,
    /// The app has thrown the pieces of the other side away that start here.
    thrown_ms: Vec<u64>,
    /// The computer of the other side's sound sends nothing while nobody speaks there.
    is_quiet_unsent: bool,
    /// What the app is told of a line that lost sound.
    no_clip: &'static str,
}

/// The app's connection takes nothing from here to here. All places are of the recording.
#[derive(Clone, Copy)]
struct Blocked {
    from_ms: u64,
    /// The captions go off: what waits is thrown away, and what comes too.
    off_ms: u64,
    on_ms: u64,
    until_ms: u64,
    /// They go off because the recording is paused, and it stands still for so long.
    stands_ms: Option<u64>,
    /// The sound goes before all texts, whatever the way says: as from an app that does not know better.
    is_sound_first: bool,
}

/// How the lines of a call are made.
#[derive(Clone, Copy, PartialEq)]
enum Made {
    /// The number is in the middle.
    AsUsual,
    /// The number is the last word: without its end it is another number.
    NumberLast,
    /// The other side is quiet for more than a second before its first line, and for more than two after each one.
    FarApart,
}

impl Call {
    /// Five lines, the fourth one by our user while the other side still talks.
    fn new(number: usize, made: Made) -> Call {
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
            lost_mine_ms: Vec::new(),
            theirs_later_ms: 0,
            slow_from_ms: (u64::MAX, 0),
            stall_ms: (u64::MAX, 0),
            is_end_in_time: false,
            back_at_ms: None,
            is_mine_kept: false,
            pauses_ms: Vec::new(),
            ends_ms: None,
            blocked: None,
            thrown_ms: Vec::new(),
            is_quiet_unsent: false,
            no_clip: "gap",
        };
        // Two people in a room that is not quite silent.
        let mut noise = Numbers::new(7 + number as u64);
        let mut room =
            |ms: u64| -> Vec<i16> { (0..at(ms)).map(|_| noise.between(0, 25) as i16 - 12).collect() };
        let mut sides = [room(40_000), room(40_000)];
        let mut next_ms = if made == Made::FarApart { 1_400 } else { 600 };
        for n in 0..5 {
            let side = if n == 3 { Side::Me } else { Side::Them };
            let (before, after) = speech.around[(n + number) % 3];
            let k = (2 * n + number) % 5;
            let ((words, value), (wrong, misheard)) = (speech.numbers[k], speech.numbers[(k + 2) % 5]);
            let line = |number: &str| match made {
                Made::NumberLast => format!("{before} {number}"),
                _ => format!("{before} {number} {after}"),
            };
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
                coin: after.split(' ').next().filter(|word| made != Made::NumberLast && ["riyals", "dollars", "ريال", "روپے"].contains(word)),
                misheard: (ear1 == Ear1::Wrong).then_some(misheard),
                from_ms,
                to_ms,
                ear1,
                wrote: if ear1 == Ear1::Wrong { line(wrong) } else { said.clone() },
                said,
                ear1_ms,
                ends_ms: to_ms + chance.between(350, 900),
            });
            if side == Side::Them {
                next_ms = to_ms + if made == Made::FarApart { 2_200 } else { chance.between(750, 1_400) };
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

    /// Whether the app sends the piece of this side that starts here, and the relay gets it.
    fn has(&self, side: Side, from_ms: u64) -> bool {
        if side == Side::Me {
            return !self.lost_mine_ms.contains(&from_ms);
        }
        // A packet of 20 ms does not hold its own last few milliseconds: they come with the next one.
        let is_said = |line: &Line| line.side == side && from_ms < line.to_ms + 20 && line.from_ms < from_ms + 100;
        !self.lost_ms.contains(&from_ms) && (!self.is_quiet_unsent || self.lines.iter().any(is_said))
    }

    /// When something that is due at this place goes.
    fn goes_at(&self, at_ms: u64) -> u64 {
        let (from_ms, late_ms) = self.slow_from_ms;
        at_ms + self.late_ms + if at_ms > from_ms { late_ms } else { 0 }
    }

    /// Clear, and not only because the second ear is late: its answer may still open a doubt. The relay waits a second for more
    /// sound of a side that sends no quiet, so there the second ear may come after the app has stopped waiting.
    ///
    /// `is_far`: [`is_ten_times_away`]. Then it is a question, "Did you say 35,000 riyals?". It offers what was heard in this line, never the earlier number.
    fn is_clear(&self, line: &Line, shown: &Value, is_far: bool) -> bool {
        let is_heard = shown["ears"] == 2 || self.is_quiet_unsent && line.side == Side::Them && line.ear1 == Ear1::Sure;
        let facts = shown["facts"].as_array().unwrap();
        if !is_far {
            return is_heard && facts.iter().all(|fact| fact["state"] == "clear");
        }
        let readings: Vec<&Value> = facts.iter().flat_map(|fact| fact["readings"].as_array().unwrap()).map(|reading| &reading["value"]).collect();
        let Some((Value::Null, heard)) = readings.split_last() else { return false };
        // Two numbers that were heard here are two ears, and none of them agrees with the other.
        let is_as_heard = if line.ear1 == Ear1::Wrong { heard.len() == 2 } else { heard.len() == 1 && is_heard };
        is_as_heard && heard.contains(&&json!(line.value)) && facts.iter().all(|fact| fact["state"] == "ask")
    }

    /// Whether a piece that got lost can have sound of this line, by what ear 1 says about its edges.
    fn is_lost(&self, line: &Line) -> bool {
        let is_in = |lost: &u64| *lost < line.ear1_ms.1 + EDGE_MS && line.ear1_ms.0 < lost + 100 + EDGE_MS;
        line.side == Side::Them && self.lost_ms.iter().chain(&self.thrown_ms).any(is_in)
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
    CALLS.get_or_init(|| calls_made(10, Made::AsUsual)).clone()
}

fn calls_made(many: usize, made: Made) -> Vec<Call> {
    std::thread::scope(|threads| {
        let calls: Vec<_> = (0..many).map(|number| threads.spawn(move || Call::new(number, made))).collect();
        calls.into_iter().map(|call| call.join().unwrap()).collect()
    })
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

/// The relay as it runs, with its own server. Only the companies behind the engines are not there.
fn relay(hearing: &Arc<Hearing>) -> Router {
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
    router(harness.state)
}

/// A new connection of this call. `again`: the relay knows the call already.
async fn connect(relay: &Router, call: &Call, again: bool) -> WebSocketStream<DuplexStream> {
    let user = format!("user-{}", call.number);
    let token = signer().sign(&claims(AGAIN, call.name(), &user));
    let mut request = "ws://relay/v1/call".into_client_request().unwrap();
    request.headers_mut().insert("authorization", format!("Bearer {token}").parse().unwrap());
    let (near, far) = duplex(1024 * 1024);
    let serves = http1::Builder::new().serve_connection(TokioIo::new(far), TowerToHyperService::new(relay.clone()));
    tokio::spawn(serves.with_upgrades());
    let (mut socket, _) = tokio_tungstenite::client_async(request, near).await.expect("a socket");
    let ready = socket.next().await.unwrap().unwrap();
    let ready: Value = serde_json::from_str(ready.to_text().unwrap()).unwrap();
    assert_eq!((&ready["type"], &ready["sound"], &ready["resumed"]), (&json!("ready"), &json!(true), &json!(again)));
    socket
}

/// The app while its connection takes nothing: the texts wait in the way that the apps have, and the sound beside it.
struct Waits<'a> {
    way: Way,
    sound: VecDeque<(Side, u64, &'a [Vec<u8>])>,
    /// The places of the other side's sound that was thrown away.
    thrown_ms: Vec<u64>,
}

impl<'a> Waits<'a> {
    /// The relay has heard everything until now.
    fn new<S: AsyncRead + AsyncWrite + Unpin>(app: &mut App<S>) -> Self {
        app.held = Some(Vec::new());
        let now = app.now();
        let mut way = Way::new(app.record.as_str().into(), now.steady_ms);
        way.ready(now.steady_ms, &json!({"type": "ready", "call": app.record, "resumed": false, "sound": true}).to_string());
        let state = app.seen.iter().rev().find(|(_, message)| message["type"] == "call.state").expect("the app has said it");
        way.give(now, &Out::Send(Said { seq: 0, kind: "call.state", json: state.1.to_string().into() }));
        while way.take().is_some() {}
        assert_eq!((way.sound(), way.next(now.steady_ms)), (Sound::Goes, Next::Nothing));
        Waits { way, sound: VecDeque::new(), thrown_ms: Vec::new() }
    }

    /// Takes what the keeper gave out for the relay, but for the jobs that nobody looks at here.
    fn takes<S>(&mut self, app: &mut App<S>) {
        for (now, out) in app.held.as_mut().expect("it waits").drain(..) {
            if !matches!(out, Out::Do(Job::Translate(_))) {
                self.way.give(now, &out);
            }
        }
        if self.way.sound() == Sound::Unwanted {
            let theirs = self.sound.drain(..).filter(|(side, ..)| *side == Side::Them);
            self.thrown_ms.extend(theirs.map(|(_, from_ms, _)| from_ms));
        }
    }

    /// The connection takes everything again. Sound and text take turns, as `turn` in the app's `hearing/sender.rs` has it; a text
    /// went last.
    async fn goes<S: AsyncRead + AsyncWrite + Unpin>(mut self, app: &mut App<S>, is_sound_first: bool) {
        app.held = None;
        let mut text_went = true;
        loop {
            let next = self.way.next(app.now().steady_ms);
            let may_go = is_sound_first || self.way.sound() == Sound::Goes;
            let is_text = match (next, may_go && !self.sound.is_empty()) {
                (Next::Nothing, false) => break,
                (Next::Text, true) => !is_sound_first && !text_went,
                (_, has_sound) => !has_sound,
            };
            text_went = is_text;
            if !is_text {
                let (side, from_ms, packets) = self.sound.pop_front().expect("it is there");
                app.piece(side, from_ms, packets).await;
                continue;
            }
            let mut text: Value = serde_json::from_str(&self.way.take().expect("it is there")).unwrap();
            if text["do"] == "second_ear" {
                text["data"]["ear1"] = json!("soniox-rt-v6");
            }
            app.send(&text).await;
        }
        assert!(self.sound.is_empty(), "it waits for ever");
    }
}

/// The app of this call, from its first sound until all its lines are clear by two ears, or 8 seconds after its last sound.
async fn runs(relay: &Router, call: &Call) -> App {
    let mut app = App::over(connect(relay, call, false).await, true, call.name(), call.began_at_ms).await;

    // When what goes to the relay: each piece when its last sound is over, each line when the live engine ends it.
    enum Goes<'a> {
        Piece(Side, u64, &'a [Vec<u8>]),
        Pause(u64),
        Stop(&'static str),
        Back,
        End(&'a Line),
        Blocks,
        /// The captions go on again with it when the recording goes on.
        Off(Option<u64>),
        On,
        Unblocks,
    }
    let mut goes: Vec<(u64, Goes<'_>)> = Vec::new();
    for (side, packets) in &call.sides {
        for (n, piece) in packets.chunks(5).enumerate() {
            let from_ms = n as u64 * 100;
            if call.has(*side, from_ms) {
                let is_kept = call.is_mine_kept && *side == Side::Me && call.lost_ms.first().is_some_and(|lost_ms| from_ms >= *lost_ms);
                let back_at_ms = call.back_at_ms.filter(|_| is_kept).unwrap_or(0);
                let later_ms = if *side == Side::Them { call.theirs_later_ms } else { 0 };
                goes.push((call.goes_at(from_ms + 100).max(back_at_ms + 1) + later_ms, Goes::Piece(*side, from_ms, piece)));
            }
        }
    }
    goes.extend(call.pauses_ms.iter().map(|(at_ms, ms)| (*at_ms, Goes::Pause(*ms))));
    goes.extend(call.back_at_ms.map(|at_ms| (at_ms, Goes::Back)));
    let first_lost_ms = call.lost_ms.first().copied();
    goes.extend(call.lines.iter().map(|line| {
        let at_ms = if call.is_end_in_time { line.ends_ms } else { call.goes_at(line.ends_ms) - call.late_ms };
        let is_dead = first_lost_ms.is_some_and(|lost_ms| lost_ms < at_ms);
        (at_ms.max(call.back_at_ms.filter(|_| is_dead).unwrap_or(0)), Goes::End(line))
    }));
    if let Some((ends_ms, captions)) = call.ends_ms {
        goes.retain(|(at_ms, what)| *at_ms < ends_ms || matches!(what, Goes::End(_)));
        goes.iter_mut().for_each(|(at_ms, _)| *at_ms = (*at_ms).min(ends_ms - 10));
        goes.push((ends_ms, Goes::Stop(captions)));
    }
    if let Some(blocked) = &call.blocked {
        // What the connection does not take waits from the moment it was recorded.
        for (at_ms, what) in &mut goes {
            if let Goes::Piece(_, from_ms, _) = what
                && *at_ms > blocked.from_ms
                && *from_ms + 100 <= blocked.until_ms
            {
                *at_ms = (*from_ms + 100).max(blocked.from_ms + 1);
            }
        }
        goes.extend([(blocked.from_ms, Goes::Blocks), (blocked.off_ms, Goes::Off(blocked.stands_ms))]);
        goes.extend(blocked.stands_ms.is_none().then_some((blocked.on_ms, Goes::On)));
        goes.push((blocked.until_ms, Goes::Unblocks));
    }
    let (stalls_ms, until_ms) = call.stall_ms;
    for (at_ms, _) in goes.iter_mut().filter(|(at_ms, _)| (stalls_ms..until_ms).contains(at_ms)) {
        *at_ms = until_ms;
    }
    goes.sort_by_key(|(at_ms, _)| *at_ms);
    let mut goes = VecDeque::from(goes);
    let mut waits: Option<Waits<'_>> = None;
    while let Some((at_ms, what)) = goes.pop_front() {
        app.pass((call.began_at_ms + at_ms).saturating_sub(app.at_ms())).await;
        if let Some(waits) = &mut waits {
            waits.takes(&mut app);
        }
        match what {
            Goes::Piece(side, from_ms, packets) => match &mut waits {
                Some(waits) => waits.sound.push_back((side, call.began_at_ms + from_ms, packets)),
                None => app.piece(side, call.began_at_ms + from_ms, packets).await,
            },
            Goes::Blocks => waits = Some(Waits::new(&mut app)),
            Goes::Off(None) => app.put("call", json!({"captions": "off"})).await,
            Goes::Off(Some(ms)) => {
                app.stands_and_says(json!({"state": "paused", "captions": "off"})).await;
                waits.as_mut().expect("it waits").takes(&mut app);
                app.pass(ms).await;
                app.resumes_and_says(json!({"state": "live", "captions": "on"})).await;
            }
            Goes::On => app.put("call", json!({"captions": "on"})).await,
            Goes::Unblocks => {
                let waits = waits.take().expect("it waits");
                let thrown = |from_ms: &u64| waits.thrown_ms.contains(&(call.began_at_ms + from_ms));
                assert!(call.thrown_ms.iter().all(thrown), "call {}: the app threw away {:?}", call.number, waits.thrown_ms);
                waits.goes(&mut app, call.blocked.is_some_and(|blocked| blocked.is_sound_first)).await;
            }
            Goes::Pause(ms) => {
                app.stands().await;
                // The live engine still ends what was said right before the pause.
                let mut stood_ms = 0;
                let is_due = |(ends_ms, what): &(u64, Goes<'_>)| matches!(what, Goes::End(line) if line.to_ms <= at_ms && *ends_ms < at_ms + ms);
                while let Some((ends_ms, Goes::End(line))) = goes.iter().position(is_due).and_then(|n| goes.remove(n)) {
                    app.pass(ends_ms - at_ms - stood_ms).await;
                    stood_ms = ends_ms - at_ms;
                    ends(&mut app, call, line).await;
                }
                app.pass(ms - stood_ms).await;
                app.resumes().await;
            }
            Goes::Stop(captions) => app.put("call", json!({"state": "paused", "captions": captions})).await,
            Goes::Back => {
                // The relay has not seen that the old one is dead, and hears first of all what the call is at.
                app.socket = connect(relay, call, true).await;
                let state = app.seen.iter().rev().map(|(_, message)| message).find(|message| message["type"] == "call.state");
                app.send(&state.cloned().expect("the app has said it")).await;
            }
            Goes::End(line) => ends(&mut app, call, line).await,
        }
        if let Some(waits) = &mut waits {
            waits.takes(&mut app);
        }
    }
    let lost = call.lines.iter().filter(|line| call.is_lost(line)).count();
    for _ in 0..16 {
        app.pass(500).await;
        if app.no_clip.len() >= lost && call.lines.iter().all(|line| shown(&app, line).is_some_and(|shown| call.is_lost(line) || is_right(call, &app, line, shown))) {
            break;
        }
    }
    app
}

/// Whether a number stands before it in the record that is 8 to 12 times as large or as small and may be the same money: 4,000 riyals, and then 35,000
/// pieces. When both sides speak at the same time, the line that came first into the record is the earlier one.
/// `value`: which number of the earlier line.
fn is_ten_times_away<S>(call: &Call, app: &App<S>, line: &Line, value: impl Fn(&Line) -> Option<u64>) -> bool {
    let place = |line: &Line| {
        let id = shown(app, line)?["id"].as_str()?;
        app.seen.iter().position(|(_, message)| message.pointer("/data/line/id").is_some_and(|other| other == id))
    };
    let is_before = |other: &&Line| place(other).zip(place(line)).is_some_and(|(other, line)| other < line);
    let is_one_money = |other: &&Line| other.coin.zip(line.coin).is_none_or(|(a, b)| a == b);
    let mut before = call.lines.iter().filter(is_before).filter(is_one_money).filter_map(value).map(|other| (other.max(line.value), other.min(line.value)));
    before.any(|(large, small)| (8 * small..=12 * small).contains(&large))
}

/// Whether the line ends as it should: clear, or a question when its number is ten times away from an earlier one. While the earlier one is checked,
/// what was misheard for it counts too, and whether that is over in time is no matter of this test.
fn is_right<S>(call: &Call, app: &App<S>, line: &Line, shown: &Value) -> bool {
    let is_far = is_ten_times_away(call, app, line, |other| Some(other.value));
    call.is_clear(line, shown, is_far) || (is_ten_times_away(call, app, line, |other| other.misheard) && call.is_clear(line, shown, true))
}

/// The live engine ends this line.
async fn ends(app: &mut App, call: &Call, line: &Line) {
    let conf = if line.ear1 == Ear1::Unsure { 0.4 } else { 0.97 };
    let words: Vec<Value> =
        line.wrote.split_whitespace().map(|word| json!({"text": word, "conf": conf})).collect();
    let side = if line.side == Side::Me { "me" } else { "them" };
    let (start_ms, end_ms) = (call.began_at_ms + line.ear1_ms.0, call.began_at_ms + line.ear1_ms.1);
    app.put("end", json!({"side": side, "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms,
        "text": line.wrote, "words": words, "conf": 0.9, "lang": line.lang}))
        .await;
}

/// Runs these calls at the same time. Every clip that left.
async fn run(calls: &[&Call]) -> (Vec<App>, Vec<Left>) {
    let hearing = Arc::new(Hearing::default());
    let all = calls.iter().flat_map(|call| call.dictionary.clone()).collect();
    assert!(hearing.dictionary.set(all).is_ok());
    let relay = &relay(&hearing);
    let apps = join_all(calls.iter().copied().enumerate().map(|(n, call)| async move {
        sleep(APART * n.saturating_sub(1) as u32).await;
        runs(relay, call).await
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

// ---- The tests ----

/// 50 lines in 10 calls at once, two of them on the same clock. Some have slow sound, one is three hours old. Every clip that any
/// engine or judge gets holds a line whole, and the ordinary one nothing else. What ear 1 heard wrong is right at the end.
#[tokio::test(start_paused = true)]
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
#[tokio::test(start_paused = true)]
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
#[tokio::test(start_paused = true)]
async fn a_line_whose_last_sound_is_too_late_reaches_no_engine() {
    let mut calls = calls().split_off(4);
    for (call, late_ms) in calls.iter_mut().zip([1_150, 1_250, 1_350, 1_450, 1_550, 1_650]) {
        call.late_ms = late_ms;
    }
    assert!(run_and_look(&calls).await > 0, "no line was too late");
}

/// Runs calls in which some lines may have no clip, and looks at every clip that left: each holds a line whole. How many lines had
/// none because their sound was not all there.
async fn run_and_look(calls: &[Call]) -> usize {
    let calls: Vec<&Call> = calls.iter().collect();
    let (apps, left) = run(&calls).await;
    let (mut wrong, mut known, mut told) = (Vec::new(), vec![false; left.len()], 0);
    for (call, app) in calls.iter().zip(&apps) {
        looks_at(call, app, &left, &mut known, &mut wrong);
        told += app.no_clip.iter().filter(|why| *why == "not_yet").count();
    }
    wrong.extend(unknown(&left, &known));
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
    told
}

/// The number is the last word of the last line, and its last sound is lost. Everything else is in time, so by the time alone it
/// looks as if the other side was only quiet.
fn without_its_last_sound(many: usize) -> Vec<(Call, u64)> {
    let calls = calls_made(many, Made::NumberLast).into_iter();
    calls
        .map(|mut call| {
            let line = &mut call.lines[4];
            let last_ms = (line.to_ms - 1) / 100 * 100;
            line.ear1_ms.1 = last_ms - 10;
            (call, last_ms)
        })
        .collect()
}

/// A connection dies without a word, and what was on its way is lost: more than a second of both sides. The app is back at once
/// and all sound after that is in time.
#[tokio::test(start_paused = true)]
async fn a_line_that_lost_its_end_with_a_dead_connection_reaches_no_engine() {
    let mut calls = Vec::new();
    for (mut call, last_ms) in without_its_last_sound(9) {
        let (lost, back_at_ms) = match call.number / 3 {
            // The sound goes on in time.
            0 => (12, 1_250),
            // The same after a longer while.
            1 => (15, 1_550),
            // The recording is over with the last word: over the new connection no sound comes at all.
            _ => (200, 1_600),
        };
        call.lost_ms = (0..lost).map(|n| last_ms + n * 100).collect();
        call.lost_mine_ms = call.lost_ms.clone();
        call.back_at_ms = Some(last_ms + back_at_ms);
        call.no_clip = if call.number / 3 == 2 { "not_yet" } else { "gap" };
        calls.push(call);
    }
    assert_eq!(run_and_check(&calls).await, 9 * 4);
}

/// The same when only the last piece of the line was on its way. What our user said waited in the app and goes on from the same
/// place over the new connection, and the other side is quiet for a while: no sound of our user is missing there.
#[tokio::test(start_paused = true)]
async fn a_line_that_lost_only_its_last_piece_with_a_dead_connection_reaches_no_engine() {
    let mut calls = Vec::new();
    for (mut call, last_ms) in without_its_last_sound(9) {
        // The last ones are quiet for longer than a line waits for its sound.
        let (quiet, no_clip) = [(10, "gap"), (11, "gap"), (30, "not_yet")][call.number / 3];
        call.lost_ms = (0..=quiet).map(|n| last_ms + n * 100).collect();
        call.no_clip = no_clip;
        call.is_mine_kept = true;
        call.back_at_ms = Some(last_ms + 400);
        calls.push(call);
    }
    assert_eq!(run_and_check(&calls).await, 9 * 4);
}

/// The last piece of the line is lost and its side sends nothing more. The sound of our user has a hole there too and comes late:
/// that says nothing about the end of the line.
#[tokio::test(start_paused = true)]
async fn a_line_that_lost_its_end_reaches_no_engine_though_our_user_is_further() {
    let mut calls = Vec::new();
    for (mut call, last_ms) in without_its_last_sound(9) {
        call.lost_ms = (0..200).map(|n| last_ms + n * 100).collect();
        call.lost_mine_ms = (0..5).map(|n| last_ms + n * 100).collect();
        call.slow_from_ms = (last_ms, 2_500);
        call.no_clip = "not_yet";
        calls.push(call);
    }
    assert_eq!(run_and_check(&calls).await, 9 * 4);
}

/// A recording is paused for a while and goes on. The other side sends only what is said there, and its lines after the pause are
/// heard twice as those before it.
#[tokio::test(start_paused = true)]
async fn after_a_pause_the_lines_of_a_side_that_sends_no_quiet_reach_the_engines() {
    let mut calls = calls_made(9, Made::FarApart);
    for call in &mut calls {
        call.is_quiet_unsent = true;
        // Not right behind the last word: our user's sound says that nothing more of the line comes.
        let at_ms = call.lines[0].ends_ms.max(call.lines[0].to_ms + 600).next_multiple_of(100);
        call.pauses_ms = vec![(at_ms, [1_500, 3_000, 7_000][call.number / 3])];
    }
    assert_eq!(run_and_check(&calls).await, 9 * 5);
}

/// The live engine ends a line, and its last piece is still in the app: the connection stalls right before it. That nothing comes
/// for a while says nothing about the end of the line. The sound comes in time, or late all the time.
#[tokio::test(start_paused = true)]
async fn a_line_whose_last_piece_waits_in_a_connection_that_stalls_reaches_no_engine_without_it() {
    let stalls = [1_500, 2_500].map(|stall_ms| async move {
        let mut calls = Vec::new();
        for (mut call, last_ms) in without_its_last_sound(9) {
            call.late_ms = [0, 450, 900][call.number / 3];
            call.slow_from_ms = (last_ms, stall_ms);
            call.is_end_in_time = true;
            calls.push(call);
        }
        assert!(run_and_look(&calls).await > 0, "no line was too late after {stall_ms}");
    });
    join_all(stalls).await;
}

/// The same when only the other side is late, all the time: our user's sound is far past the line while its last piece is still on its
/// way.
#[tokio::test(start_paused = true)]
async fn a_line_whose_side_is_always_later_than_our_user_reaches_no_engine_without_its_last_piece() {
    let mut calls = Vec::new();
    for (mut call, last_ms) in without_its_last_sound(9) {
        let later_ms = [700, 800, 900][call.number / 3];
        call.theirs_later_ms = later_ms;
        call.is_end_in_time = true;
        call.lines[4].ends_ms = call.lines[4].to_ms + 350;
        call.stall_ms = (last_ms + 100 + later_ms, last_ms + 100 + later_ms + 2_500);
        calls.push(call);
    }
    assert!(run_and_look(&calls).await > 0, "no line was too late");
}

/// Our user pauses while the last piece of a line still waits in the app, and the app throws it away: it does so when the captions
/// go off, and that can be news which the relay has not heard yet. The pause does not say that the line is all there.
#[tokio::test(start_paused = true)]
async fn a_line_whose_last_piece_the_app_throws_away_at_a_pause_reaches_no_engine_without_it() {
    let mut calls = Vec::new();
    for (mut call, last_ms) in without_its_last_sound(12) {
        let (late_ms, captions) = [(450, "off"), (900, "off"), (450, "on"), (900, "on")][call.number / 3];
        call.late_ms = late_ms;
        call.is_end_in_time = true;
        call.ends_ms = Some((last_ms + 100 + late_ms - 50, captions));
        calls.push(call);
    }
    assert!(run_and_look(&calls).await > 0, "no line was too late");
}

/// The app's connection takes nothing for more than half a second, while the last piece of a line still waits in the app. Meanwhile the
/// captions go off, and the app throws that piece away, and on again: by the time alone the hole looks as if the other side was only
/// quiet. The same when the recording is paused and goes on. The sound is late all the time.
fn calls_that_stop_and_go(stands_ms: Option<u64>, is_sound_first: bool) -> Vec<Call> {
    let calls = without_its_last_sound(9).into_iter();
    calls
        .map(|(mut call, last_ms)| {
            call.late_ms = 450;
            call.is_end_in_time = true;
            call.lines[4].ends_ms = call.lines[4].to_ms + 350;
            let on_ms = last_ms + 1_010;
            call.blocked = Some(Blocked {
                from_ms: last_ms + 530,
                off_ms: if stands_ms.is_some() { on_ms } else { last_ms + 700 },
                on_ms,
                // The relay waits a second for the sound of a line: the new sound is here before that is over.
                until_ms: last_ms + if stands_ms.is_some() { [1_120, 1_130, 1_140] } else { [1_130, 1_180, 1_240] }[call.number / 3],
                stands_ms,
                is_sound_first,
            });
            call.thrown_ms = vec![last_ms];
            call
        })
        .collect()
}

#[tokio::test(start_paused = true)]
async fn a_line_whose_last_piece_was_thrown_away_while_captions_went_off_and_on_reaches_no_engine() {
    assert_eq!(run_and_check(&calls_that_stop_and_go(None, false)).await, 9 * 4);
}

#[tokio::test(start_paused = true)]
async fn a_line_whose_last_piece_was_thrown_away_in_a_pause_that_is_over_reaches_no_engine() {
    assert_eq!(run_and_check(&calls_that_stop_and_go(Some(100), false)).await, 9 * 4);
}

/// The new sound is faster than the news of both: the relay has taken the hole for quiet already when it hears of them. A line that
/// ends after that has no clip all the same.
#[tokio::test(start_paused = true)]
async fn the_news_that_the_sound_had_stopped_makes_a_hole_of_what_looked_quiet() {
    let runs = [None, Some(100)].map(|stands_ms| async move {
        let mut calls = calls_that_stop_and_go(stands_ms, true);
        for call in &mut calls {
            call.lines[4].ends_ms = call.blocked.expect("it is").until_ms + 50;
        }
        assert_eq!(run_and_check(&calls).await, 9 * 4, "{stands_ms:?}");
    });
    join_all(runs).await;
}

/// Two pauses in a call, each so soon after a line of the other side, and whether the line is heard twice then: when enough sound came
/// behind it. Else only ear 1 speaks for it. There is never a clip without its last word.
async fn runs_with_two_pauses(is_quiet_unsent: bool, soon: [(u64, bool); 4]) {
    let mut calls = calls_made(12, Made::FarApart);
    let mut expected = Vec::new();
    for call in &mut calls {
        call.is_quiet_unsent = is_quiet_unsent;
        let (after_ms, is_heard) = soon[call.number / 3];
        for n in [1, 4] {
            let line = &mut call.lines[n];
            // Ear 1 is right about the edge of these lines, so that only the pause counts.
            line.ear1_ms.1 = line.to_ms - 1;
            call.pauses_ms.push(((line.to_ms + after_ms).next_multiple_of(100), 2_000));
            expected.extend((!is_heard).then_some((call.number, n)));
        }
    }
    let (apps, left) = run(&calls.iter().collect::<Vec<_>>()).await;
    let (mut wrong, mut known, mut once) = (Vec::new(), vec![false; left.len()], Vec::new());
    for (call, app) in calls.iter().zip(&apps) {
        looks_at(call, app, &left, &mut known, &mut wrong);
        let is_heard = |line: &Line| left.iter().any(|clip| clip.holds((call.number, line.side), &line.said));
        let not_heard: Vec<usize> = (0..call.lines.len()).filter(|n| !is_heard(&call.lines[*n])).collect();
        assert_eq!(app.no_clip.len(), not_heard.len(), "call {}: the app hears of each line that has no second ear", call.number);
        once.extend(not_heard.into_iter().map(|n| (call.number, n)));
    }
    wrong.extend(unknown(&left, &known));
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
    println!("quiet unsent {is_quiet_unsent}: {} of 60 lines have no second ear: {once:?}", once.len());
    assert_eq!(once, expected);
}

/// Their own sound behind the line is enough: 150 ms of it.
#[tokio::test(start_paused = true)]
async fn a_line_right_before_a_pause_is_heard_twice_only_when_there_is_sound_behind_it() {
    runs_with_two_pauses(false, [(0, false), (50, false), (300, true), (500, true)]).await;
}

/// A side that sends no quiet needs the sound of our user behind its line: half a second of it.
#[tokio::test(start_paused = true)]
async fn a_line_of_a_side_that_sends_no_quiet_right_before_a_pause_needs_the_sound_of_our_user() {
    runs_with_two_pauses(true, [(0, false), (350, false), (600, true), (900, true)]).await;
}

/// There is no microphone, and the other side sends only what is said there: often nothing says that a line is over. Then it has
/// no second ear, and never a clip without its last word.
#[tokio::test(start_paused = true)]
async fn without_any_sound_of_our_user_no_line_reaches_an_engine_in_part() {
    let mut calls = calls_made(9, Made::FarApart);
    for call in &mut calls {
        call.is_quiet_unsent = true;
        call.lost_mine_ms = (0..400).map(|n| n * 100).collect();
        call.lines.remove(3);
    }
    assert!(run_and_look(&calls).await > 0, "every line was over");
}

/// The clips that hold no line of any call.
fn unknown<'a>(left: &'a [Left], known: &'a [bool]) -> impl Iterator<Item = String> + 'a {
    let clips = left.iter().zip(known).filter(|(_, known)| !**known).map(|(clip, _)| clip);
    clips.map(|clip| format!("no line of any call in {} ms for {}: {}", clip.ms, clip.engine, clip.text()))
}

/// Runs the calls and looks at every clip that left. How many lines reached an engine whole and alone.
async fn run_and_check(calls: &[Call]) -> usize {
    let calls: Vec<&Call> = calls.iter().collect();
    let (apps, left) = run(&calls).await;
    let (mut wrong, mut known, mut whole) = (Vec::new(), vec![false; left.len()], 0);
    for (call, app) in calls.into_iter().zip(&apps) {
        let (lines, missing) = looks_at(call, app, &left, &mut known, &mut wrong);
        whole += lines;
        wrong.extend(missing);
    }
    wrong.extend(unknown(&left, &known));
    println!("{whole} lines whole and alone, {} clips", left.len());
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
    whole
}

/// Looks at one call. How many of its lines reached an engine whole and alone, and what is not there although it should be: then
/// something is broken. A clip that is there and not right goes to `wrong`.
fn looks_at<S>(call: &Call, app: &App<S>, left: &[Left], known: &mut [bool], wrong: &mut Vec<String>) -> (usize, Vec<String>) {
    let (mut whole, mut lost, mut missing) = (0, Vec::new(), Vec::new());
    for line in &call.lines {
        let who = (call.number, line.side);
        let what = format!("call {} {:?} {}, {:?}, late {}", call.number, line.side, line.lang, line.ear1, call.late_ms);
        let end = shown(app, line).unwrap_or_else(|| panic!("{what}: no such line"));
        let holds: Vec<usize> = (0..left.len()).filter(|n| left[*n].holds(who, &line.said)).collect();
        if call.is_lost(line) {
            lost.push(call.no_clip);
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
        // Where a side sent nothing around its line, the longer clip has no more than the others.
        let is_heard_again = if call.is_quiet_unsent && line.side == Side::Them { short > 2 } else { short > 1 && longer > 0 };
        if line.ear1 == Ear1::Wrong && !is_heard_again {
            missing.push(format!("{what}: heard again {longer} times with more around it, {short} times without"));
        }
        let facts = &end["facts"];
        // Between two numbers that were heard here only our user chooses, when the right one is ten times away from an earlier one.
        let is_open = line.ear1 == Ear1::Wrong && end["facts"][0]["state"] == "ask";
        if !is_right(call, app, line, end) || (facts[0]["value"] != line.value && !is_open) || !facts[1].is_null() {
            missing.push(format!("{what}: said {}, at the end {facts}", line.said));
        }
        whole += usize::from(short > 0);
    }
    if app.no_clip != lost || !app.told.is_empty() {
        missing.push(format!("call {}: {:?} {:?}", call.number, app.no_clip, app.told));
    }
    (whole, missing)
}
