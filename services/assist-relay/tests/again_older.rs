//! An older line is listened to again: its sound left the relay long ago, and the app hands over this one line once more. The
//! app's real keeper gives the job and shows what comes of it. The engines only pretend, all words are invented, the voice is
//! a tone, and the clock is the test's own.

mod stage;

use std::sync::OnceLock;
use std::sync::atomic::{AtomicU32, Ordering};
use std::time::Duration;

use futures_util::{SinkExt, StreamExt};
use madad_record::input::Input;
use madad_record::output::{Job, Out};
use madad_sound::frame::{write, write_piece};
use madad_sound::{Encoder, Format, Packet, Side};
use serde_json::{Value, json};
use tokio::time::{Instant, timeout_at};
use tokio_tungstenite::tungstenite::Message;

use stage::{AGAIN, App, CALL, EAR2, RECORD, Relay, claims, fails, relay, relay_with, says, voice};

const FOUR: &str = "We can deliver 4000 pieces in March.";
/// It sounds like no other number, so two that heard it are enough.
const SIX: &str = "We can deliver 6000 pieces in March.";
const NOW_SIX: &str = "We can deliver 6,000 pieces in March.";
/// What the relay takes around a line to listen again.
const AROUND_MS: u64 = 1_800;

fn silence() -> &'static [Vec<u8>] {
    static SILENCE: OnceLock<Vec<Vec<u8>>> = OnceLock::new();
    SILENCE.get_or_init(|| {
        let mut encoder = Encoder::new(Format::Opus).unwrap();
        let mut packet = |_| encoder.encode(&[0; 320]).unwrap().as_ref().to_vec();
        (0..5).map(&mut packet).collect()
    })
}

fn packets() -> Vec<Packet> {
    let packet = |bytes: &Vec<u8>| Packet::new(Format::Opus, bytes).unwrap();
    voice().iter().map(packet).collect()
}

/// A finished line, as the app's record has it.
#[derive(Clone)]
struct Old {
    id: String,
    start_ms: u64,
    end_ms: u64,
    heard: String,
    at: Value,
}

/// The sound that a job announces.
#[derive(Clone, Copy)]
struct Sound {
    side: Side,
    start_ms: u64,
    frames: u64,
}

impl Old {
    /// The line with its whole margin, up to a full message.
    fn sound(&self) -> Sound {
        let start_ms = self.start_ms - AROUND_MS;
        let ms = self.end_ms + AROUND_MS + 20 - start_ms;
        let (side, frames) = (Side::Them, ms.div_ceil(100));
        Sound {
            side,
            start_ms,
            frames,
        }
    }
}

impl App {
    /// The last line on the screen.
    fn line_now(&self) -> Old {
        let line = self.now_shown();
        Old {
            id: line["id"].as_str().unwrap().to_owned(),
            start_ms: line["start_ms"].as_u64().unwrap(),
            end_ms: line["end_ms"].as_u64().unwrap(),
            heard: line["heard"]["text"].as_str().unwrap().to_owned(),
            at: line["facts"][0]["in_shown"].clone(),
        }
    }

    /// The call goes on for so long, and nobody says a word.
    async fn runs_on(&mut self, ms: u64) {
        let from = self.at_ms().next_multiple_of(100);
        for at in (from..from + ms).step_by(100) {
            self.piece(Side::Them, at, silence()).await;
            self.pass((at + 100).saturating_sub(self.at_ms())).await;
        }
    }

    /// Our user taps a number of this line: the job that the app's record makes of it.
    async fn taps(&mut self, line: &Old) -> Value {
        // The record takes a command once, and two taps may fall into one millisecond.
        static TAPS: AtomicU32 = AtomicU32::new(0);
        let id = format!("tap-{}", TAPS.fetch_add(1, Ordering::Relaxed));
        let data = json!({"line_id": line.id, "at": line.at});
        let data = json!({"command": "line.listen_again", "command_id": id, "call": self.record, "data": data});
        let input: Input = serde_json::from_value(json!({"in": "command", "data": data})).unwrap();
        let mut job = None;
        for out in self.keeper.take(self.now(), input) {
            match out {
                Out::Do(Job::ListenAgain(found)) => job = Some(json!(found)),
                out => self.give(vec![out]).await,
            }
        }
        job.unwrap_or_else(|| panic!("no job: {} {:?}", line.at, self.seen.last()))
    }

    async fn gives_job(&mut self, data: Value) {
        let message = json!({"type": "job", "call": RECORD, "at_ms": self.at_ms(), "do": "listen_again", "data": data});
        self.send(&message).await;
    }

    async fn announces(&mut self, line: &Old, sound: Sound) {
        let mut job = self.taps(line).await;
        for (name, value) in [
            ("start_ms", json!(line.start_ms)),
            ("end_ms", json!(line.end_ms)),
            ("heard", json!(line.heard)),
            ("ear1", json!("soniox-rt-v6")),
            (
                "piece",
                json!({"start_ms": sound.start_ms, "frames": sound.frames}),
            ),
        ] {
            job[name] = value;
        }
        self.gives_job(job).await;
    }

    async fn frame(&mut self, side: Side, start_ms: u64) {
        let bytes = write_piece(side, start_ms, &packets()).unwrap();
        self.binary(bytes.as_ref().to_vec()).await;
    }

    async fn binary(&mut self, bytes: Vec<u8>) {
        let sent = self.socket.send(Message::Binary(bytes.into())).await;
        sent.expect("sent");
    }

    /// What the relay says of facts in this time, without giving it to the app's record.
    async fn news(&mut self, ms: u64) -> Vec<Value> {
        let until = Instant::now() + Duration::from_millis(ms);
        let mut news = Vec::new();
        while let Ok(Some(Ok(message))) = timeout_at(until, self.socket.next()).await {
            let Message::Text(text) = message else {
                continue;
            };
            let message: Value = serde_json::from_str(text.as_str()).unwrap();
            if message["type"] == "result" {
                news.push(message["data"].clone());
            }
        }
        news
    }

    async fn hands_over(&mut self, sound: Sound) {
        for n in 0..sound.frames {
            self.frame(sound.side, sound.start_ms + n * 100).await;
        }
    }

    async fn pauses_its_checks(&mut self) {
        let data =
            json!({"contract": "1.1.0", "state": "live", "captions": "on", "checks": "paused"});
        let state = json!({"type": "call.state", "call": RECORD, "at_ms": 100_000, "data": data});
        self.send(&state).await;
    }

    async fn state_of(&mut self, line: &Old) -> Value {
        let lines = self.seen.iter().rev();
        let mut lines = lines.filter_map(|(_, message)| message.pointer("/data/line"));
        let line = lines.find(|now| now["id"] == line.id).expect("the line");
        line["facts"][0].clone()
    }
}

/// A call with one line whose number was never checked, and `ms` later: ear 1 was not sure of it, and nobody could hear the
/// line a second time.
async fn a_line_and_then(relay: &Relay, ms: u64) -> (App, Old) {
    let mut app = App::new(relay, AGAIN).await;
    app.runs_on(3_000).await;
    app.line(FOUR, "en", "4000").await;
    app.runs_on(8_000).await;
    let line = app.line_now();
    assert_eq!(app.state_of(&line).await["state"], "not_checked");
    app.runs_on(ms).await;
    relay.stage.who();
    app.no_clip.clear();
    (app, line)
}

fn two_hear(relay: &Relay, words: &'static str) {
    relay.stage.does("mai-2.5", says(700, words));
    relay.stage.does("gpt-transcribe", says(700, words));
}

// ---- What comes of it ----

/// The same line, tapped after a minute, when the relay still has its sound, and after ten minutes.
#[tokio::test(start_paused = true)]
async fn an_older_line_gets_the_same_answer_as_a_young_one_for_the_same_price() {
    for words in [SIX, FOUR] {
        let mut both = Vec::new();
        for is_older in [false, true] {
            let relay = relay();
            let (mut app, line) =
                a_line_and_then(&relay, if is_older { 300_000 } else { 55_000 }).await;
            if is_older {
                // A ticket lasts for ten minutes, and the app brings the next one in time.
                app.renew(&assist_relay::hearing::ticket::CallClaims {
                    n: 2,
                    ..claims(AGAIN, CALL, "user-1")
                })
                .await;
                app.runs_on(300_000).await;
            }
            two_hear(&relay, words);
            let tapped = Instant::now();
            if is_older {
                app.announces(&line, line.sound()).await;
                app.hands_over(line.sound()).await;
            } else {
                let job = app.taps(&line).await;
                app.gives_job(job).await;
            }
            while app.state_of(&line).await["state"] == "checking" {
                app.pass(100).await;
            }
            assert!(tapped.elapsed().as_millis() <= 6_000);
            let fact = app.state_of(&line).await;
            let how = format!("{words} older {is_older} {:?} {fact}", app.no_clip);
            assert_eq!(fact["state"], "clear", "{how}");
            let asked: Vec<(&str, u64)> = relay
                .stage
                .asked()
                .iter()
                .map(|asked| (asked.engine, asked.clip_ms))
                .collect();
            both.push((
                fact["value"].clone(),
                fact["tries"].clone(),
                fact["readings"].clone(),
                app.now_shown()["shown"]["text"].clone(),
                asked,
            ));
            assert_eq!(app.no_clip, Vec::<String>::new());
        }
        assert_eq!(both[0], both[1]);
        let shown = if words == SIX { NOW_SIX } else { FOUR };
        assert_eq!(both[1].3, shown);
    }
}

/// An engine writes a second number behind an older line, and the person says that number now, ten minutes later. That is not the line that came
/// after it, so the old number is not clear.
#[tokio::test(start_paused = true)]
async fn what_is_said_now_is_no_next_line_of_an_older_one() {
    let relay = relay();
    let (mut app, line) = a_line_and_then(&relay, 300_000).await;
    app.renew(&assist_relay::hearing::ticket::CallClaims {
        n: 2,
        ..claims(AGAIN, CALL, "user-1")
    })
    .await;
    app.runs_on(300_000).await;
    two_hear(&relay, "We can deliver 4000 pieces in March, I mean 6000 pieces.");
    app.announces(&line, line.sound()).await;
    app.hands_over(line.sound()).await;
    app.line("I mean 6000 pieces.", "en", "").await;
    while app.state_of(&line).await["state"] == "checking" {
        app.pass(100).await;
    }
    app.runs_on(3_000).await;
    let fact = app.state_of(&line).await;
    assert_eq!(fact["state"], "not_checked", "{fact}");
    assert!(relay.stage.asked().iter().any(|asked| asked.engine == "gpt-transcribe"), "another company listened");
}

#[tokio::test(start_paused = true)]
async fn the_relay_says_first_whether_it_takes_an_older_line() {
    let off = |config: &mut assist_relay::config::RelayConfig| config.again.enabled = false;
    for (relay, takes) in [(relay(), true), (relay_with(off), false)] {
        let ready = first_words(&relay).await;
        assert_eq!(ready["type"], "ready");
        assert_eq!(ready.get("piece"), takes.then_some(&json!(true)));
    }
}

async fn first_words(relay: &Relay) -> Value {
    use assist_relay::hearing::Wire;
    use tokio_tungstenite::WebSocketStream;
    use tokio_tungstenite::tungstenite::protocol::Role;
    let token = stage::ticket(AGAIN, CALL, "user-1", 1);
    let claims = relay.calls.admit(&token).unwrap();
    let (near, far) = tokio::io::duplex(1024 * 1024);
    relay.calls.connect(claims, Wire::new(Box::new(far)));
    let mut socket = WebSocketStream::from_raw_socket(near, Role::Client, None).await;
    let ready = socket.next().await.unwrap().unwrap();
    serde_json::from_str(ready.to_text().unwrap()).unwrap()
}

/// Two numbers of one line: the sound comes once, and both are listened to.
#[tokio::test(start_paused = true)]
async fn one_more_fact_of_the_line_joins_the_sound_that_is_there() {
    const TWO: &str = "We can deliver 4000 pieces on March 15.";
    let relay = relay();
    let mut app = App::new(&relay, AGAIN).await;
    app.runs_on(3_000).await;
    app.line(TWO, "en", "").await;
    app.runs_on(100_000).await;
    let line = app.line_now();
    let facts = app.now_shown()["facts"].as_array().unwrap().clone();
    assert_eq!(facts.len(), 2, "{facts:?}");
    two_hear(&relay, TWO);
    relay.stage.who();
    app.announces(&line, line.sound()).await;
    app.hands_over(line.sound()).await;
    let second = Old {
        at: facts[1]["in_shown"].clone(),
        ..line.clone()
    };
    let job = app.taps(&second).await;
    app.gives_job(job).await;
    app.pass(6_000).await;
    let shown = app.now_shown()["facts"].clone();
    let states: Vec<&Value> = shown
        .as_array()
        .unwrap()
        .iter()
        .map(|fact| &fact["state"])
        .collect();
    assert_eq!(states, ["clear", "clear"]);
    assert_eq!(relay.stage.asked().len(), 4, "two listens for each");
}

// ---- Only this line, only for this job ----

/// Without a job, after one, and for another one: nobody hears it, nothing of it is kept, and the call goes on.
#[tokio::test(start_paused = true)]
async fn sound_of_an_older_line_without_a_job_is_thrown_away() {
    let relay = relay();
    let (mut app, line) = a_line_and_then(&relay, 100_000).await;
    two_hear(&relay, SIX);
    let before = relay.calls.held_bytes();
    app.hands_over(line.sound()).await;
    app.pass(50).await;
    assert_eq!(relay.calls.held_bytes(), before);

    app.announces(&line, line.sound()).await;
    app.hands_over(line.sound()).await;
    app.pass(5_000).await;
    assert_eq!(app.state_of(&line).await["state"], "clear");
    assert_eq!(relay.stage.who().len(), 2);
    let before = relay.calls.held_bytes();
    app.hands_over(line.sound()).await;
    app.pass(3_000).await;
    assert!(relay.calls.held_bytes() <= before, "once, and no more");
    assert_eq!(relay.stage.who(), Vec::<&str>::new());

    // The sound that runs has none of it, and the relay does not know the line any more: without its own sound nobody hears
    // it, and the app's record ends the job by itself.
    let job = app.taps(&line).await;
    app.gives_job(job).await;
    app.pass(7_000).await;
    assert_eq!(app.state_of(&line).await["state"], "clear", "as it was");
    assert_eq!(relay.stage.who(), Vec::<&str>::new());
    assert_eq!(app.told, [], "and the checks are on");
}

/// The answer comes at once, with both readings as they were, and no company got anything.
#[tokio::test(start_paused = true)]
async fn sound_that_is_not_what_the_job_said_ends_it() {
    type Change = fn(&mut Sound);
    let announced: [(&str, Change, &str); 5] = [
        ("too much before", |sound| sound.start_ms -= 1, "gap"),
        ("too much behind", |sound| sound.frames += 2, "gap"),
        ("not the whole line", |sound| sound.frames -= 19, "gap"),
        ("nothing", |sound| sound.frames = 0, "gap"),
        ("too long", |sound| sound.frames = 201, "too_long"),
    ];
    for (what, change, why) in announced {
        let relay = relay();
        let (mut app, line) = a_line_and_then(&relay, 100_000).await;
        two_hear(&relay, SIX);
        let before = relay.calls.held_bytes();
        let mut sound = line.sound();
        change(&mut sound);
        app.announces(&line, sound).await;
        app.hands_over(sound).await;
        app.pass(100).await;
        assert_eq!(app.no_clip, [why], "{what}");
        assert_eq!(app.state_of(&line).await["state"], "not_checked", "{what}");
        assert!(relay.calls.held_bytes() <= before, "{what}");
        app.pass(3_000).await;
        assert_eq!(relay.stage.who(), Vec::<&str>::new(), "{what}");
    }

    for what in ["another side", "a hole", "again", "broken", "plain"] {
        let relay = relay();
        let (mut app, line) = a_line_and_then(&relay, 100_000).await;
        two_hear(&relay, SIX);
        let before = relay.calls.held_bytes();
        let sound = line.sound();
        app.announces(&line, sound).await;
        for n in 0..10 {
            app.frame(sound.side, sound.start_ms + n * 100).await;
        }
        let next_ms = sound.start_ms + 1_000;
        match what {
            "another side" => app.frame(Side::Me, next_ms).await,
            "a hole" => app.frame(sound.side, next_ms + 100).await,
            "again" => app.frame(sound.side, next_ms - 100).await,
            "broken" => app.binary(vec![0x11, 1, 0]).await,
            _ => {
                let plain = [Packet::new(Format::Plain, &[7; 640]).unwrap()];
                let plain = write_piece(sound.side, next_ms, &plain).unwrap();
                app.binary(plain.as_ref().to_vec()).await;
            }
        }
        app.pass(100).await;
        assert_eq!(app.no_clip, ["gap"], "{what}");
        assert!(relay.calls.held_bytes() <= before, "{what}");
        app.pass(3_000).await;
        assert_eq!(app.state_of(&line).await["state"], "not_checked", "{what}");
        assert_eq!(relay.stage.who(), Vec::<&str>::new(), "{what}");
    }
}

/// One message more than was said: what is being heard stops, too.
#[tokio::test(start_paused = true)]
async fn one_message_too_many_ends_the_listens() {
    let relay = relay();
    let (mut app, line) = a_line_and_then(&relay, 100_000).await;
    two_hear(&relay, SIX);
    let sound = line.sound();
    app.announces(&line, sound).await;
    app.hands_over(sound).await;
    app.pass(100).await;
    assert_eq!(relay.stage.asked().len(), 2);
    app.frame(sound.side, sound.start_ms + sound.frames * 100)
        .await;
    app.pass(5_000).await;
    assert_eq!(app.no_clip, ["gap"]);
    assert_eq!(app.state_of(&line).await["state"], "not_checked");
}

/// Our user taps a second line while the first one is on its way. The first one is heard, and the second one says why not.
#[tokio::test(start_paused = true)]
async fn one_older_line_at_a_time() {
    let relay = relay();
    let mut app = App::new(&relay, AGAIN).await;
    app.runs_on(3_000).await;
    app.line(FOUR, "en", "4000").await;
    app.runs_on(8_000).await;
    let first = app.line_now();
    app.line(FOUR, "en", "4000").await;
    app.runs_on(100_000).await;
    let second = app.line_now();
    assert_ne!(first.id, second.id);
    two_hear(&relay, SIX);
    app.no_clip.clear();
    relay.stage.who();
    let sound = first.sound();
    app.announces(&first, sound).await;
    for n in 0..sound.frames {
        if n == 20 {
            // Its job and its sound come in between: they change nothing of the first one.
            app.announces(&second, second.sound()).await;
            app.hands_over(second.sound()).await;
        }
        app.frame(sound.side, sound.start_ms + n * 100).await;
    }
    app.pass(5_000).await;
    assert_eq!(app.no_clip, ["busy"]);
    assert_eq!(app.state_of(&first).await["state"], "clear");
    assert_eq!(app.state_of(&second).await["state"], "not_checked");
    assert_eq!(relay.stage.who().len(), 2);

    app.announces(&second, second.sound()).await;
    app.hands_over(second.sound()).await;
    app.pass(5_000).await;
    assert_eq!(app.state_of(&second).await["state"], "clear");
}

// ---- It is gone ----

/// Nobody may listen: the answer is there before the first sound, and what comes all the same is not kept.
#[tokio::test(start_paused = true)]
async fn without_the_right_or_the_checks_nothing_of_it_is_kept() {
    for what in ["no right", "a pause"] {
        let relay = relay();
        let (mut app, line) = a_line_and_then(&relay, 100_000).await;
        two_hear(&relay, SIX);
        if what == "no right" {
            app.renew(&assist_relay::hearing::ticket::CallClaims {
                n: 2,
                ..claims(EAR2, CALL, "user-1")
            })
            .await;
        } else {
            app.pauses_its_checks().await;
        }
        app.pass(10).await;
        let before = relay.calls.held_bytes();
        let sound = line.sound();
        app.announces(&line, sound).await;
        let news = app.news(10).await;
        assert_eq!(news.len(), 1, "{what}: {news:?}");
        assert_eq!(news[0]["line_id"], json!(line.id), "{what}");
        assert_ne!(news[0]["fact"]["state"], "checking", "{what}");
        app.hands_over(sound).await;
        assert_eq!(app.news(20).await, Vec::<Value>::new(), "{what}");
        let held = relay.calls.held_bytes();
        assert!(held <= before, "{what}: {held} of {before}");
        assert_eq!(app.news(12_000).await, Vec::<Value>::new(), "{what}");
        assert_eq!(relay.stage.who(), Vec::<&str>::new(), "{what}");
    }
}

#[tokio::test(start_paused = true)]
async fn the_sound_is_gone_with_the_answer_and_at_every_end() {
    let ends = [
        "an answer",
        "a tap on a reading",
        "no first message",
        "no last message",
        "the line is taken back",
        "the checks pause",
        "the checks are off",
        "the right is gone",
        "the connection breaks",
        "the call is over",
    ];
    for what in ends {
        let relay = relay();
        let (mut app, line) = a_line_and_then(&relay, 100_000).await;
        two_hear(&relay, SIX);
        let sound = line.sound();
        app.announces(&line, sound).await;
        // From here on no other sound comes, so what is held can only grow by the older line.
        app.pass(10).await;
        let before = relay.calls.held_bytes();
        let comes = match what {
            "an answer" => sound.frames,
            "no first message" => 0,
            _ => sound.frames - 1,
        };
        for n in 0..comes {
            app.frame(sound.side, sound.start_ms + n * 100).await;
        }
        app.pass(20).await;
        let message = |kind: &str, data: Value| json!({"type": kind, "call": RECORD, "at_ms": 100_000, "data": data});
        let is_held = relay.calls.held_bytes() > before;
        assert_eq!(is_held, what != "no first message", "{what}");
        let left = match what {
            "an answer" => {
                app.pass(1_700).await;
                assert_eq!(app.state_of(&line).await["state"], "clear");
                before
            }
            "a tap on a reading" => {
                let id = app.state_of(&line).await["id"].clone();
                let data = json!({"line_id": line.id, "fact_id": id, "round": 9});
                let job = json!({"type": "job", "call": RECORD, "at_ms": 100_000, "do": "stop_listening", "data": data});
                app.send(&job).await;
                before
            }
            "no first message" => {
                app.pass(4_900).await;
                assert_eq!(app.no_clip, Vec::<String>::new());
                app.pass(200).await;
                assert_eq!(app.no_clip, ["gap"]);
                before
            }
            "no last message" => {
                app.stands_still(10_000).await;
                assert_eq!(app.no_clip, ["gap"]);
                before
            }
            "the line is taken back" => {
                let data = json!({"line_id": line.id, "reason": "echo"});
                app.send(&message("line.gone", data)).await;
                before
            }
            "the checks pause" => {
                app.pauses_its_checks().await;
                before
            }
            "the checks are off" => {
                let data = json!({"contract": "1.1.0", "state": "live", "captions": "on", "checks": "off"});
                app.send(&message("call.state", data)).await;
                0
            }
            "the right is gone" => {
                app.renew(&assist_relay::hearing::ticket::CallClaims {
                    n: 2,
                    ..claims(EAR2, CALL, "user-1")
                })
                .await;
                before
            }
            "the connection breaks" => {
                let (near, _) = tokio::io::duplex(64);
                app.socket = tokio_tungstenite::WebSocketStream::from_raw_socket(
                    near,
                    tokio_tungstenite::tungstenite::protocol::Role::Client,
                    None,
                )
                .await;
                before
            }
            _ => {
                let data = json!({"contract": "1.1.0", "state": "ended", "captions": "on", "checks": "on"});
                app.send(&message("call.state", data)).await;
                0
            }
        };
        tokio::time::sleep(std::time::Duration::from_secs(1)).await;
        assert!(
            relay.calls.held_bytes() <= left,
            "{what}: {} of {left}",
            relay.calls.held_bytes()
        );
        if what != "an answer" {
            assert_eq!(relay.stage.who(), Vec::<&str>::new(), "{what}");
        }
    }
}

/// The app's record gives a job six seconds and then says stop. The relay does not count on that: ten seconds after the
/// first message everything is gone, and whoever sends slowly leaves less time to listen.
#[tokio::test(start_paused = true)]
async fn it_ends_after_ten_seconds_while_an_engine_still_listens() {
    let relay = relay();
    let (mut app, line) = a_line_and_then(&relay, 100_000).await;
    relay.stage.does("mai-2.5", says(2_000, SIX));
    relay.stage.does("gpt-transcribe", says(2_000, SIX));
    let sound = line.sound();
    app.announces(&line, sound).await;
    let held = relay.calls.held_bytes();
    // From here on the app's record is not asked, so nobody says stop.
    app.frame(sound.side, sound.start_ms).await;
    assert_eq!(app.news(9_600).await, Vec::<Value>::new());
    for n in 1..sound.frames {
        app.frame(sound.side, sound.start_ms + n * 100).await;
    }
    let before = app.news(300).await;
    assert!(!relay.stage.who().is_empty(), "it is being heard");
    assert!(before.iter().all(|news| news["no_clip"].is_null()));
    let last = app.news(200).await;
    assert_eq!(last.len(), 1, "{last:?}");
    assert_eq!(last[0]["no_clip"], "no_ear", "the sound was there");
    assert_eq!(last[0]["fact"]["state"], "ask", "the question to our user");
    assert!(relay.calls.held_bytes() <= held);
    assert_eq!(app.news(5_000).await, Vec::<Value>::new());
}

/// All of it was here and is being heard when our user pauses the checks: it goes all the same, and no answer comes.
#[tokio::test(start_paused = true)]
async fn a_pause_of_the_checks_ends_it_while_an_engine_still_listens() {
    let relay = relay();
    let (mut app, line) = a_line_and_then(&relay, 100_000).await;
    relay.stage.does("mai-2.5", says(3_000, SIX));
    relay.stage.does("gpt-transcribe", says(3_000, SIX));
    let sound = line.sound();
    app.announces(&line, sound).await;
    app.pass(10).await;
    let before = relay.calls.held_bytes();
    app.hands_over(sound).await;
    app.pass(100).await;
    assert!(!relay.stage.who().is_empty(), "it is being heard");
    assert!(relay.calls.held_bytes() > before);
    app.pauses_its_checks().await;
    app.pass(1_000).await;
    let held = relay.calls.held_bytes();
    assert!(held <= before, "{held} of {before}");
    assert_eq!(app.news(5_000).await, Vec::<Value>::new());
}

// ---- Limits ----

/// Nothing is set aside for sound that is only announced, and a full call says no to the older line, not to its own sound.
#[tokio::test(start_paused = true)]
async fn a_full_call_refuses_the_older_line_and_keeps_its_checks() {
    let relay = relay_with(|config| config.calls.call_bytes = 60_000);
    let (mut app, line) = a_line_and_then(&relay, 100_000).await;
    two_hear(&relay, SIX);
    let before = relay.calls.held_bytes();
    app.announces(&line, line.sound()).await;
    app.pass(10).await;
    // The job itself is no sound.
    assert!(relay.calls.held_bytes() <= before);
    app.hands_over(line.sound()).await;
    app.pass(3_000).await;
    assert_eq!(app.no_clip, ["busy"]);
    assert_eq!(app.state_of(&line).await["state"], "not_checked");
    assert_eq!(app.told, [], "the checks never paused");
}

/// A quarter of the call's memory stays free for the sound that runs: the older line is refused although it would still fit.
#[tokio::test(start_paused = true)]
async fn an_older_line_leaves_room_for_the_sound_that_runs() {
    let first = relay();
    let (app, most) = almost_handed_over(&first).await;
    assert_eq!(app.no_clip, Vec::<String>::new());
    for (call_bytes, says) in [(most / 4 * 5, vec!["busy"]), (most / 2 * 3, vec![])] {
        let relay = relay_with(|config| config.calls.call_bytes = call_bytes);
        let (app, held) = almost_handed_over(&relay).await;
        assert_eq!(app.no_clip, says, "{call_bytes} for {most}, held {held}");
    }
}

/// All of an older line but its last message is here: the call, and what it holds then.
async fn almost_handed_over(relay: &Relay) -> (App, usize) {
    let (mut app, line) = a_line_and_then(relay, 100_000).await;
    let sound = line.sound();
    app.announces(&line, sound).await;
    for n in 0..sound.frames - 1 {
        app.frame(sound.side, sound.start_ms + n * 100).await;
    }
    app.pass(20).await;
    (app, relay.calls.held_bytes())
}

/// A hundred taps one after the other: the money of the call holds, and a new line is still heard.
#[tokio::test(start_paused = true)]
async fn a_hundred_taps_stay_inside_the_limits_and_the_call_goes_on() {
    let relay = relay_with(|config| config.again.usd_per_call = 0.05);
    let (mut app, line) = a_line_and_then(&relay, 100_000).await;
    relay.stage.does("mai-2.5", says(300, SIX));
    relay.stage.does(
        "gpt-transcribe",
        fails(300, madad_engines::EngineError::Network),
    );
    let mut heard = 0;
    for _ in 0..100 {
        app.announces(&line, line.sound()).await;
        app.hands_over(line.sound()).await;
        app.runs_on(2_000).await;
        assert_ne!(app.state_of(&line).await["state"], "checking");
        heard += relay.stage.who().len();
        // The next tap needs a fact that is not a question.
        let id = app.state_of(&line).await["id"].clone();
        let data = json!({"line_id": line.id, "fact_id": id, "reading": 0});
        app.command("fact.pick", data).await;
        if app.state_of(&line).await["state"] == "ask" {
            break;
        }
    }
    println!("{heard} listens");
    let codes: Vec<&str> = app.told.iter().map(|(code, _)| code.as_str()).collect();
    assert!(
        codes.iter().all(|code| *code == "no_more_tries"),
        "{codes:?}"
    );

    two_hear(&relay, FOUR);
    app.line(FOUR, "en", "").await;
    app.runs_on(3_000).await;
    let new = app.line_now();
    assert_ne!(new.id, line.id);
    assert_eq!(app.state_of(&new).await["state"], "clear");
}

/// An ordinary message of the call is no sound of an older line, whatever is open.
#[tokio::test(start_paused = true)]
async fn the_sound_that_runs_goes_on_beside_it() {
    let relay = relay();
    let (mut app, line) = a_line_and_then(&relay, 100_000).await;
    two_hear(&relay, SIX);
    let sound = line.sound();
    app.announces(&line, sound).await;
    for n in 0..sound.frames {
        // Ten messages of the older line for each one of the call: an app has all of it, and does not wait.
        if n % 10 == 0 {
            app.pass(100).await;
            let at = app.at_ms().next_multiple_of(100);
            let runs = write(Side::Them, at, &packets()).unwrap();
            app.binary(runs.as_ref().to_vec()).await;
        }
        app.frame(sound.side, sound.start_ms + n * 100).await;
    }
    app.pass(5_000).await;
    assert_eq!(app.state_of(&line).await["state"], "clear");
    assert_eq!((app.no_clip.len(), app.told.len()), (0, 0));
}
