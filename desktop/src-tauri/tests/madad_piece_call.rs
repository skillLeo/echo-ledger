//! An older line that is heard again, over a real connection to a stand-in relay (`madad::call`, `hearing::sender`): its
//! sound goes between the sound that runs and holds up nothing, and a call that knows nothing of older lines sends byte
//! for byte what it sent before. What may go at all is in madad_piece.rs.

use std::path::PathBuf;
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use chrono::Utc;
use desktop_lib::assist::client::RelayGrant;
use desktop_lib::audio::recorder::{CheckSink, Piece};
use desktop_lib::audio::types::Channel;
use desktop_lib::hearing::line::Line;
use desktop_lib::hearing::sender::{self, Next, NoTicket, Policy, Sound, Talk, Tickets};
use desktop_lib::madad::call::{Calls, Here, Person};
use desktop_lib::madad::door::queue;
use futures_util::future::BoxFuture;
use futures_util::{SinkExt, StreamExt};
use madad_record::keeper::Now;
use madad_record::output::{Job, Message as Told, Out};
use madad_sound::frame::{is_piece, read, read_piece};
use madad_sound::{Format, Side};
use serde_json::{Value, json};
use tokio::net::TcpListener;
use tokio::sync::Notify;
use tokio_tungstenite::tungstenite::Message;

/// Ten minutes and a half into the call.
const NOW: u64 = 630_000;
const READY: &str = r#"{"type":"ready","call":"c_1","resumed":true,"rights":["ear2","again"],"sound":true,"piece":true}"#;

fn lock<T>(of: &Mutex<T>) -> MutexGuard<'_, T> {
    of.lock().unwrap_or_else(|p| p.into_inner())
}

async fn until(what: &str, mut done: impl FnMut() -> bool) {
    let deadline = Instant::now() + Duration::from_secs(30);
    while !done() {
        assert!(Instant::now() < deadline, "timed out: {what}");
        tokio::time::sleep(Duration::from_millis(5)).await;
    }
}

/// Quick pauses between tries, and patience with a busy computer.
fn quick(format: Format) -> Policy {
    let mut policy = Policy { format, ..Policy::default() };
    policy.connection.backoff = vec![Duration::from_millis(50)];
    policy.lost_after = Duration::from_secs(30);
    policy
}

/// A relay that takes everything and keeps it as it came.
struct Relay {
    url: String,
    got: Arc<Mutex<Vec<Message>>>,
}

impl Relay {
    async fn start(ready: &'static str) -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let url = format!("ws://{}/v1/call", listener.local_addr().unwrap());
        let got = Arc::<Mutex<Vec<Message>>>::default();
        let kept = got.clone();
        tokio::spawn(async move {
            while let Ok((tcp, _)) = listener.accept().await {
                let mut ws = tokio_tungstenite::accept_async(tcp).await.unwrap();
                ws.send(Message::Text(ready.into())).await.unwrap();
                while let Some(Ok(message)) = ws.next().await {
                    if message.is_text() || message.is_binary() {
                        lock(&kept).push(message);
                    }
                }
            }
        });
        Self { url, got }
    }

    fn grant(&self) -> RelayGrant {
        RelayGrant { url: self.url.clone(), token: "t1".into(), expires_at: Utc::now() + chrono::Duration::hours(1), pins: vec![] }
    }

    fn sound(&self) -> Vec<Vec<u8>> {
        lock(&self.got).iter().filter(|message| message.is_binary()).map(|message| message.clone().into_data().to_vec()).collect()
    }

    fn texts(&self) -> Vec<String> {
        lock(&self.got).iter().filter_map(|message| message.to_text().ok().filter(|_| message.is_text())).map(str::to_owned).collect()
    }

    fn pieces(&self) -> usize {
        self.sound().iter().filter(|bytes| is_piece(bytes)).count()
    }
}

/// The app around the call.
struct App {
    grant: RelayGrant,
    folder: PathBuf,
    sinks: Mutex<[Option<CheckSink>; 2]>,
    said: Mutex<Vec<bool>>,
}

impl Here for App {
    fn recording(&self) -> Option<Arc<str>> {
        Some("rec-1".into())
    }
    fn session(&self, _: &str) -> Option<String> {
        Some("s-1".into())
    }
    fn ticket(&self, _: String, _: Person) -> BoxFuture<'static, Result<RelayGrant, NoTicket>> {
        let grant = self.grant.clone();
        Box::pin(async move { Ok(grant) })
    }
    fn listen(&self, _: &str, side: Channel, sink: Option<CheckSink>) {
        lock(&self.sinks)[side.index()] = sink;
    }
    fn quiet(&self, _: &str, _: Channel, _: bool) {}
    fn translate(&self, _: Option<&str>) {}
    fn folder(&self, recording: &str) -> Option<PathBuf> {
        assert_eq!(recording, "rec-1");
        Some(self.folder.clone())
    }
    fn hears_older(&self, can: bool) {
        lock(&self.said).push(can);
    }
}

/// 40 seconds of the other side, 7 in every sample, with the head the recorder writes at the start.
fn recording(dir: &tempfile::TempDir) {
    let mut bytes = b"RIFF\x24\0\0\0WAVEfmt \x10\0\0\0\x01\0\x01\0".to_vec();
    bytes.extend([16_000u32.to_le_bytes(), 32_000u32.to_le_bytes()].concat());
    bytes.extend(b"\x02\0\x10\0data\0\0\0\0");
    bytes.extend([7, 0].repeat(40 * 16_000));
    std::fs::write(dir.path().join("system.wav"), bytes).unwrap();
}

fn said(kind: &'static str, data: Value) -> Out {
    Out::Send(Told { seq: 1, kind, json: json!({"v": 1, "seq": 1, "type": kind, "call": "c_1", "at_ms": 0, "data": data}).to_string().into() })
}

fn state(moment: &str) -> Out {
    said("call.state", json!({"state": moment, "captions": "on", "checks": "on", "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}}))
}

fn line(id: &str) -> Out {
    said("line.final", json!({"line": {"id": id, "side": "them", "n": 1, "rev": 1, "state": "clear", "start_ms": 30_000, "end_ms": 33_000, "lang": "en", "ears": 1,
        "heard": {"text": "Fifty percent."}, "shown": {"text": "Fifty percent.", "from": "ear1"}, "facts": []}}))
}

fn again(line_id: &str) -> Out {
    let id = format!("{line_id}/f1");
    let fact = json!({"id": id, "kind": "percent", "value": 50, "state": "checking", "ears": 1, "tries": 0, "in_heard": [0, 13], "in_shown": [0, 13]});
    let data = json!({"line_id": line_id, "fact_id": id, "round": 1, "side": "them", "lang": "en", "sound": [30_000, 33_000], "shown": "Fifty percent.", "fact": fact});
    Out::Do(serde_json::from_value::<Job>(json!({"do": "listen_again", "data": data})).unwrap())
}

/// 10 ms of a side as the recorder hands it over, every sample its own.
fn ten(channel: Channel, ms: u64) -> Piece {
    let of = |n: u64| ((ms * 16 + n) % 30_011) as i16 + channel.index() as i16;
    Piece { channel, start: ms * 16, silence: 0, broken: false, samples: (0..160).map(of).collect() }
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn an_older_line_goes_between_the_sound_that_runs_and_ends_with_a_press_on_mute() {
    let (relay, dir) = (Relay::start(READY).await, tempfile::tempdir().unwrap());
    recording(&dir);
    let app = Arc::new(App { grant: relay.grant(), folder: dir.path().into(), sinks: Mutex::default(), said: Mutex::default() });
    let calls = Calls::looking_every(app.clone(), tokio::runtime::Handle::current(), quick(Format::Plain), Duration::from_secs(5));
    let (door, orders) = queue();
    calls.joined(door);
    let mut link = calls.links()(&"c_1".into());
    let mut give = |rec_ms, out| link.give(Now { steady_ms: 0, rec_ms }, &out);
    until("the relay is there", || give(0, state("live"))).await;
    until("the state is there", || !relay.texts().is_empty()).await;
    give(34_000, line("them-1"));
    assert_eq!(*lock(&app.said), [true]);

    let speaks = |from: u64, to: u64| {
        let app = app.clone();
        async move {
            for ms in (from..to).step_by(10) {
                for side in [Channel::Mic, Channel::System] {
                    let sink = lock(&app.sinks)[side.index()].clone();
                    if let Some(sink) = sink {
                        sink.send(ten(side, ms)).await.unwrap();
                    }
                }
                tokio::time::sleep(Duration::from_millis(2)).await;
            }
        }
    };
    speaks(NOW, NOW + 300).await;
    assert!(give(NOW, again("them-1")));
    speaks(NOW + 300, NOW + 2_000).await;
    until("all of the line", || relay.pieces() == 67).await;
    until("all that was said", || relay.sound().len() == 67 + 40).await;
    // The sound that runs lost nothing, and the older line came in one run behind its job.
    let (older, runs): (Vec<_>, Vec<_>) = relay.sound().into_iter().partition(|bytes| is_piece(bytes));
    for side in [Side::Me, Side::Them] {
        let starts: Vec<u64> = runs.iter().map(|bytes| read(bytes).unwrap()).filter(|message| message.side() == side).map(|message| message.start_ms()).collect();
        assert_eq!(starts, (0..20).map(|n| NOW + n * 100).collect::<Vec<_>>());
    }
    let starts: Vec<u64> = older.iter().map(|bytes| read_piece(bytes).unwrap().start_ms()).collect();
    assert_eq!(starts, (0..67).map(|n| 28_200 + n * 100).collect::<Vec<_>>());
    let got = lock(&relay.got).clone();
    let job = got.iter().position(|message| message.to_text().is_ok_and(|text| text.contains("listen_again"))).unwrap();
    let first = got.iter().position(|message| message.is_binary() && is_piece(&message.clone().into_data())).unwrap();
    let last = got.iter().rposition(|message| message.is_binary() && is_piece(&message.clone().into_data())).unwrap();
    assert!(job < first && got[first..last].iter().any(|message| message.is_binary() && !is_piece(&message.clone().into_data())), "the call went on meanwhile");

    // Muted in the middle of the next one: from there on nothing of that side, and the record hears it.
    lock(&relay.got).clear();
    give(NOW, line("them-2"));
    give(NOW, again("them-2"));
    until("it began", || relay.pieces() > 0).await;
    calls.mute(Channel::System, true);
    tokio::time::sleep(Duration::from_millis(100)).await;
    let went = relay.pieces();
    tokio::time::sleep(Duration::from_millis(500)).await;
    assert!(went < 67 && relay.pieces() == went, "{went}");
    let mut answers = 0;
    while let desktop_lib::madad::door::Next::Order(order) = orders.next(Some(Duration::from_millis(1))) {
        if let desktop_lib::madad::door::Order::Relay { says: desktop_lib::madad::door::FromRelay::Result(text), .. } = order {
            // Every `ready` also says that sentences can be written, that a model looks at the lines, and which file the checks have.
            if [r#""in":"sentences""#, r#""in":"looks""#, r#""in":"pack""#].iter().any(|what| text.contains(what)) {
                continue;
            }
            assert!(text.contains("not_heard_again") && text.contains(r#""why":"gap""#), "{text}");
            answers += 1;
        }
    }
    assert_eq!(answers, 1);
    // The call is over, and the window hears that older lines can't be heard any more.
    give(NOW, state("ended"));
    until("the window knows", || lock(&app.said).last() == Some(&false)).await;
}

/// A call that has texts and sound, and no older lines: everything but `piece` is as it was.
struct AsBefore {
    texts: Mutex<Vec<String>>,
    news: Notify,
}

impl Talk for AsBefore {
    fn sound(&self) -> Sound {
        Sound::Goes
    }
    fn next(&self) -> Next {
        if lock(&self.texts).is_empty() { Next::Nothing } else { Next::Text }
    }
    fn take(&self) -> Option<String> {
        lock(&self.texts).pop()
    }
    fn news(&self) -> &Notify {
        &self.news
    }
    fn ready(&self, _: &str) {}
    fn heard(&self, _: &str) {}
    fn ticket(&self, _: &str) {}
    fn lost(&self) {}
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_call_without_older_lines_sends_byte_for_byte_what_it_sent_before() {
    for format in [Format::Plain, Format::Opus] {
        let relay = Relay::start(r#"{"type":"ready"}"#).await;
        let texts: Vec<String> = (0..12).map(|n| format!(r#"{{"type":"line.words","n":{n}}}"#)).collect();
        let talk = Arc::new(AsBefore { texts: Mutex::new(texts.iter().rev().cloned().collect()), news: Notify::new() });
        let grant = relay.grant();
        let tickets: Tickets = Arc::new(move || {
            let grant = grant.clone();
            Box::pin(async move { Ok(grant) })
        });
        let sender = sender::spawn(tickets, talk, quick(format), Arc::new(|_| {}));
        // The same sound through the cutter alone: that is what has to arrive.
        let mut lines = [Line::new(Side::Me, format), Line::new(Side::Them, format)];
        for ms in (0..2_000).step_by(10) {
            for side in [Channel::Mic, Channel::System] {
                lines[side.index()].push(&ten(side, ms));
                sender.sink().send(ten(side, ms)).await.unwrap();
            }
        }
        until("everything", || relay.sound().len() == 40 && relay.texts().len() == 12).await;
        for (side, line) in lines.iter_mut().enumerate() {
            let came: Vec<Vec<u8>> = relay.sound().into_iter().filter(|bytes| usize::from(bytes[1]) == side).collect();
            let made: Vec<Vec<u8>> = std::iter::from_fn(|| line.take(true)).map(|ready| ready.bytes.as_ref().to_vec()).collect();
            assert!(came == made, "side {side}: {} of {} messages are the same", came.iter().zip(&made).filter(|(a, b)| a == b).count(), made.len());
        }
        assert_eq!(relay.texts(), texts);
        // In turns, as before: a text, then a message of sound.
        let kinds: Vec<bool> = lock(&relay.got).iter().map(Message::is_text).collect();
        assert!(kinds.windows(2).all(|two| two != [true, true]) || kinds[..12].iter().all(|text| *text), "{kinds:?}");
        sender.leave();
    }
}
