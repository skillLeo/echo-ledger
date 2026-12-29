//! The sound of a call on its way to the relay (`hearing`), against a stand-in relay on this computer: the recording is
//! the same byte for byte whatever the relay does, what is sent is what is in the file at the same place, a gap stays a
//! gap, a muted or paused side sends nothing, and a relay that is away is told once and found again.

mod common;

use std::path::{Path, PathBuf};
use std::sync::mpsc::{SyncSender, sync_channel};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use chrono::Utc;
use desktop_lib::assist::client::{EndReason, RelayGrant};
use desktop_lib::audio::recorder::{Piece, Recorder};
use desktop_lib::audio::types::{AudioChunk, Channel};
use desktop_lib::audio::writer::read_mono_i16;
use desktop_lib::audio::{RecorderLink, pause_marker, recorder_loop, resume_marker};
use desktop_lib::hearing::line::{KEEP_PACKETS, Line};
use desktop_lib::hearing::sender::{self, Next, NoTicket, Policy, Sender, Sound, SoundEvent, Talk, Tickets};
use futures_util::{SinkExt, StreamExt};
use madad_sound::frame::{self, MAX_PACKET};
use madad_sound::{Format, Side};
use tokio::net::TcpListener;
use tokio::sync::Notify;
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::handshake::server::{ErrorResponse, Request, Response};
use tokio_tungstenite::tungstenite::protocol::CloseFrame;

const RATE: u64 = 16_000;
/// 10 ms, what a sound card gives at a time.
const PACKET: u64 = 160;
const SIDES: [Channel; 2] = [Channel::Mic, Channel::System];

/// Sound that is different at every place: a sample found at another place than its own is seen.
fn sample(side: Channel, at: u64) -> f32 {
    let mut x = (at + 1).wrapping_mul(0x9e37_79b9_7f4a_7c15) ^ (side.index() as u64 + 1);
    x = (x ^ (x >> 30)).wrapping_mul(0xbf58_476d_1ce4_e5b9);
    ((x >> 40) as u16 as i16) as f32 / 40_000.0
}

fn chunk(side: Channel, first: u64, frames: u64, at_ns: u64) -> AudioChunk {
    AudioChunk { channel: side, samples: (first..first + frames).map(|n| sample(side, n)).collect(), ts_ns: Some(1_000_000_000 + at_ns), discontinuity: false }
}

fn nanos(frames: u64) -> u64 {
    frames * 1_000_000_000 / RATE
}

/// What the stand-in relay does with a connection.
#[derive(Clone, Copy, PartialEq)]
enum Does {
    /// Takes everything.
    Listens,
    /// Is not there: 503.
    Away,
    /// Says `ready` and then never reads again.
    Sleeps,
    /// Reads everything, one message in 2 ms.
    Plods,
    /// Goes without a word after this many messages.
    Dies(usize),
    /// Closes with this code after this many messages.
    Closes(usize, u16),
    /// Reads no further behind a text until it may ([`Got::go`]).
    Waits,
}

#[derive(Default)]
struct Got {
    /// Everything in its order: a piece of sound, or a text as it came.
    all: Vec<Option<String>>,
    /// Side, start on the recording clock, samples: only plain messages are opened.
    messages: Vec<(Side, u64, Vec<i16>)>,
    raw: usize,
    tickets: Vec<String>,
    closed: Option<u16>,
    /// What its `ready` says of the call on each connection, the last one for all after it: whether it still knows it. Empty: nothing.
    resumed: Vec<bool>,
    /// So many texts [`Does::Waits`] may leave behind it.
    go: usize,
}

struct Relay {
    url: String,
    got: Arc<Mutex<Got>>,
}

impl Relay {
    /// `does`: what it does with each connection in turn, the last one for all after it.
    async fn start(does: Vec<Does>) -> Relay {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let url = format!("ws://{}/v1/call", listener.local_addr().unwrap());
        let got: Arc<Mutex<Got>> = Arc::default();
        let kept = got.clone();
        tokio::spawn(async move {
            for index in 0.. {
                let Ok((tcp, _)) = listener.accept().await else { return };
                let does = does[index.min(does.len() - 1)];
                tokio::spawn(serve(tcp, does, kept.clone()));
            }
        });
        Relay { url, got }
    }

    /// Hands out `t1`, `t2` and so on.
    fn tickets(&self) -> Tickets {
        let grant = RelayGrant { url: self.url.clone(), token: String::new(), expires_at: Utc::now() + chrono::Duration::hours(1), pins: vec![] };
        let count = Mutex::new(0);
        Arc::new(move || {
            let mut count = count.lock().unwrap();
            *count += 1;
            let next = RelayGrant { token: format!("t{count}"), ..grant.clone() };
            Box::pin(async move { Ok(next) })
        })
    }
}

async fn serve(tcp: tokio::net::TcpStream, does: Does, got: Arc<Mutex<Got>>) {
    let seen = got.clone();
    // The handshake callback's type is tungstenite's own.
    #[allow(clippy::result_large_err)]
    let callback = move |request: &Request, response: Response| -> Result<Response, ErrorResponse> {
        let ticket = request.headers().get("authorization").and_then(|v| v.to_str().ok()).unwrap_or("").to_string();
        seen.lock().unwrap().tickets.push(ticket);
        if does == Does::Away {
            let mut refused = ErrorResponse::new(None);
            *refused.status_mut() = 503.try_into().unwrap();
            return Err(refused);
        }
        Ok(response)
    };
    let Ok(mut ws) = tokio_tungstenite::accept_hdr_async(tcp, callback).await else { return };
    let ready = {
        let got = got.lock().unwrap();
        let resumed = got.resumed.get(got.tickets.len() - 1).or(got.resumed.last());
        resumed.map_or(r#"{"type":"ready"}"#.to_string(), |resumed| format!(r#"{{"type":"ready","resumed":{resumed}}}"#))
    };
    let _ = ws.send(Message::Text(ready.into())).await;
    if does == Does::Sleeps {
        tokio::time::sleep(Duration::from_secs(60)).await;
        return;
    }
    let (mut taken, mut texts) = (0, 0);
    while let Some(Ok(message)) = ws.next().await {
        match message {
            Message::Binary(bytes) => {
                let message = frame::read(&bytes).unwrap_or_else(|why| panic!("a broken message: {why}"));
                let mut got = got.lock().unwrap();
                got.all.push(None);
                got.raw += 1;
                if message.format() == Format::Plain {
                    let samples = message.packets().flat_map(|p| p.as_chunks::<2>().0.iter().map(|b| i16::from_le_bytes(*b)).collect::<Vec<_>>()).collect();
                    got.messages.push((message.side(), message.start_ms(), samples));
                }
                taken += 1;
            }
            Message::Text(text) => {
                got.lock().unwrap().all.push(Some(text.to_string()));
                texts += 1;
                while does == Does::Waits && got.lock().unwrap().go < texts {
                    tokio::time::sleep(Duration::from_millis(2)).await;
                }
            }
            Message::Close(frame) => got.lock().unwrap().closed = frame.map(|f| f.code.into()),
            _ => {}
        }
        match does {
            Does::Plods => tokio::time::sleep(Duration::from_millis(2)).await,
            Does::Dies(after) if taken == after => return,
            Does::Closes(after, code) if taken == after => {
                let _ = ws.send(Message::Close(Some(CloseFrame { code: code.into(), reason: "".into() }))).await;
                while let Some(Ok(_)) = ws.next().await {}
                return;
            }
            _ => {}
        }
    }
}

type Events = Arc<Mutex<Vec<SoundEvent>>>;

/// A call that is recorded and has nothing to say beside its sound.
#[derive(Default)]
struct OnlySound(Notify);

impl Talk for OnlySound {
    fn sound(&self) -> Sound {
        Sound::Goes
    }
    fn next(&self) -> Next {
        Next::Nothing
    }
    fn take(&self) -> Option<String> {
        None
    }
    fn news(&self) -> &Notify {
        &self.0
    }
    fn ready(&self, _: &str) {}
    fn heard(&self, _: &str) {}
    fn ticket(&self, _: &str) {}
    fn lost(&self) {}
}

fn sender_with(tickets: Tickets, talk: Arc<dyn Talk>, policy: Policy) -> (Sender, Events) {
    let events: Events = Arc::default();
    let heard = events.clone();
    (sender::spawn(tickets, talk, policy, Arc::new(move |event| heard.lock().unwrap().push(event))), events)
}

fn sender_to(relay: &Relay, policy: Policy) -> (Sender, Events) {
    sender_with(relay.tickets(), Arc::<OnlySound>::default(), policy)
}

/// Quick pauses between tries, and plain samples: they can be compared one by one.
fn quick() -> Policy {
    let mut policy = Policy { format: Format::Plain, ..Policy::default() };
    policy.connection.backoff = vec![Duration::from_millis(50)];
    policy
}

async fn until(what: &str, done: impl Fn() -> bool) {
    let deadline = Instant::now() + Duration::from_secs(20);
    while !done() {
        assert!(Instant::now() < deadline, "timed out: {what}");
        tokio::time::sleep(Duration::from_millis(10)).await;
    }
}

/// A recorder on its own thread, as in the app. A packet is taken before the next one can be given (`sync_channel(0)`), but
/// the last one given may still be in work: what is changed after it can count for it already ([`Self::is_done`]).
struct Recording {
    dir: tempfile::TempDir,
    link: RecorderLink,
    chunks: SyncSender<AudioChunk>,
    thread: std::thread::JoinHandle<PathBuf>,
}

impl Recording {
    fn start() -> Self {
        let dir = tempfile::tempdir().unwrap();
        let recorder = Recorder::create(dir.path(), false).unwrap();
        let link = RecorderLink::default();
        let (chunks, taken) = sync_channel(0);
        let own = link.clone();
        let thread = std::thread::spawn(move || recorder_loop(recorder, taken, &own).unwrap().primary);
        Self { dir, link, chunks, thread }
    }

    fn listen(&self, side: Channel, sender: Option<&Sender>) {
        self.link.checks.lock().unwrap()[side.index()] = sender.map(Sender::sink);
        self.link.live_version.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
    }

    /// Waits until the recorder is done with everything given so far: only then does it take this packet, which holds
    /// nothing and changes nothing.
    fn is_done(&self) {
        self.chunks.send(AudioChunk { channel: Channel::Mic, samples: Vec::new(), ts_ns: None, discontinuity: false }).unwrap();
    }

    /// The three files: the microphone, the computer, the upload.
    fn end(self) -> ([Vec<i16>; 2], [Vec<u8>; 3]) {
        drop(self.chunks);
        let upload = self.thread.join().unwrap();
        let wavs = ["mic.wav", "system.wav"].map(|name| self.dir.path().join(name));
        let bytes = |path: &Path| std::fs::read(path).unwrap();
        (wavs.clone().map(|wav| read_mono_i16(&wav).unwrap()), [bytes(&wavs[0]), bytes(&wavs[1]), bytes(&upload)])
    }
}

/// An Ogg file without what comes from its place on the disk: its stream number is made from its path (`audio::opus`), and
/// each page's checksum covers that. Everything else of every page stays: its place in time, its packets, their bytes.
fn without_its_path(ogg: &[u8]) -> Vec<u8> {
    let mut file = ogg.to_vec();
    let mut page = 0;
    while page < file.len() {
        assert_eq!(&file[page..page + 4], b"OggS", "a page at {page}");
        file[page + 14..page + 18].fill(0);
        file[page + 22..page + 26].fill(0);
        let sizes = usize::from(file[page + 26]);
        page += 27 + sizes + file[page + 27..page + 27 + sizes].iter().map(|&size| usize::from(size)).sum::<usize>();
    }
    assert_eq!(page, file.len(), "whole pages");
    file
}

/// Where two files begin to differ, and how long both are.
fn differ(one: &[u8], two: &[u8]) -> Option<String> {
    let at = one.iter().zip(two).position(|(a, b)| a != b);
    (one != two).then(|| format!("{} and {} bytes, the first other one at {at:?}", one.len(), two.len()))
}

/// 20 seconds of a call as sound cards give it: packets that come a little early or late, a device clock that runs 200
/// millionths off, a second in which the computer's side gives nothing, and one packet that got lost.
fn a_call() -> Vec<AudioChunk> {
    let mut chunks = Vec::new();
    for packet in 0..2_000u64 {
        let (first, late) = (packet * PACKET, (packet * 7_919 % 5) * 400_000);
        for side in SIDES {
            let gone = side == Channel::System && (700..800).contains(&packet) || side == Channel::Mic && packet == 1_200;
            if !gone {
                chunks.push(chunk(side, first, PACKET, nanos(first) * 1_000_200 / 1_000_000 + late));
            }
        }
    }
    chunks
}

/// Plays the call into a recording, never more than two seconds ahead of what `sender` has sent: its relay listens, and
/// packing takes long in a test build. A call comes as fast as it is spoken.
async fn play_with(recording: &Recording, sender: &Sender) {
    // A side counts what it sent, and what the call itself left out on it.
    let mut given = [0u64; 2];
    for (n, chunk) in a_call().into_iter().enumerate() {
        given[chunk.channel.index()] += PACKET * 1_000 / RATE;
        recording.chunks.send(chunk).unwrap();
        if n % 40 == 39 {
            until("the relay to have the sound", || sender.counts().sent.iter().zip(given).all(|(sent, given)| sent + 2_000 >= given)).await;
        }
    }
}

/// Plays `chunks` into a recording about 20 times faster than a call.
async fn play(recording: &Recording, chunks: Vec<AudioChunk>) {
    for (n, chunk) in chunks.into_iter().enumerate() {
        recording.chunks.send(chunk).unwrap();
        if n % 40 == 39 {
            tokio::time::sleep(Duration::from_millis(10)).await;
        }
    }
}

/// Every message holds exactly what the file holds at its place; returns the places that were sent, in samples.
fn compare(got: &Got, files: &[Vec<i16>; 2]) -> [Vec<bool>; 2] {
    let mut sent = [vec![false; files[0].len()], vec![false; files[1].len()]];
    for (side, start_ms, samples) in &got.messages {
        let side = usize::from(*side == Side::Them);
        let at = *start_ms as usize * 16;
        assert!(files[side][at..at + samples.len()] == samples[..], "side {side} at {start_ms} ms is not what was recorded");
        sent[side][at..at + samples.len()].fill(true);
    }
    sent
}

/// How many messages end at `ms` or later: with the end of the sound, one for each side.
fn ends_at(relay: &Relay, ms: u64) -> usize {
    relay.got.lock().unwrap().messages.iter().filter(|(_, start, samples)| start + samples.len() as u64 / 16 >= ms).count()
}

/// Runs of samples that were not sent: where they start and how long they are, in milliseconds.
fn holes(sent: &[bool]) -> Vec<(usize, usize)> {
    let mut found = Vec::new();
    let mut from = None;
    for (at, &there) in sent.iter().chain(std::iter::once(&true)).enumerate() {
        match (there, from) {
            (false, None) => from = Some(at),
            (true, Some(start)) => {
                found.push((start / 16, (at - start) / 16));
                from = None;
            }
            _ => {}
        }
    }
    found
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_recording_is_the_same_byte_for_byte_whatever_the_relay_does() {
    async fn recorded(does: Option<Vec<Does>>) -> ([Vec<u8>; 3], usize) {
        let recording = Recording::start();
        let mut relay_got = 0;
        if let Some(does) = does {
            let first = does[0];
            let relay = Relay::start(does).await;
            let (sender, _events) = sender_to(&relay, Policy::default());
            for side in SIDES {
                recording.listen(side, Some(&sender));
            }
            let got = || relay.got.lock().unwrap().raw;
            match first {
                Does::Listens => {
                    play_with(&recording, &sender).await;
                    // 20 seconds of one side and 19 of the other, 100 ms in a message.
                    until("nearly all of the sound", || got() > 370).await;
                    assert_eq!((sender.counts().thrown, sender.counts().missed), ([0, 0], [0, 0]), "a relay that listens gets it all");
                }
                Does::Dies(after) => {
                    play(&recording, a_call()).await;
                    until("the sound before it goes", || got() >= after).await;
                }
                _ => play(&recording, a_call()).await,
            }
            relay_got = got();
        } else {
            play(&recording, a_call()).await;
        }
        (recording.end().1, relay_got)
    }
    let (off, nothing) = recorded(None).await;
    assert!(nothing == 0 && off.iter().all(|file| file.len() > 1_000));
    let (listens, sleeps, dies, away) = tokio::join!(
        recorded(Some(vec![Does::Listens])),
        recorded(Some(vec![Does::Sleeps])),
        recorded(Some(vec![Does::Dies(30), Does::Away])),
        recorded(Some(vec![Does::Away])),
    );
    assert!(listens.1 > 370, "the relay that listens got the sound: {}", listens.1);
    assert!(dies.1 >= 30 && away.1 == 0, "{} {}", dies.1, away.1);
    for (what, files) in [("a relay that listens", listens.0), ("one that never reads", sleeps.0), ("one that dies", dies.0), ("none", away.0)] {
        for (name, at) in [("the microphone", 0), ("the computer", 1)] {
            assert_eq!(differ(&files[at], &off[at]), None, "{name} changed with {what}");
        }
        assert_eq!(differ(&without_its_path(&files[2]), &without_its_path(&off[2])), None, "the upload changed with {what}");
    }
    // It would see one sample that is another one, in the files and in the upload.
    let mut other = off[0].clone();
    let middle = other.len() / 2;
    other[middle] ^= 1;
    assert!(differ(&other, &off[0]).is_some() && differ(&without_its_path(&off[2][..]), &off[2]).is_some());
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn what_is_sent_is_what_is_in_the_file_at_the_same_place_and_a_gap_stays_a_gap() {
    let relay = Relay::start(vec![Does::Listens]).await;
    let (sender, events) = sender_to(&relay, quick());
    let recording = Recording::start();
    for side in SIDES {
        recording.listen(side, Some(&sender));
    }
    play(&recording, a_call()).await;
    let (files, _) = recording.end();
    sender.stop();
    until("the end", || events.lock().unwrap().contains(&SoundEvent::Ended(EndReason::Closed))).await;
    assert_eq!(*events.lock().unwrap(), [SoundEvent::Ended(EndReason::Closed)], "never paused");
    until("the goodbye", || relay.got.lock().unwrap().closed == Some(1_000)).await;
    let got = relay.got.lock().unwrap();
    let sent = compare(&got, &files);
    // The computer's second without sound is a gap at its place, the lost packet too; the steps of the clock are not. The
    // last packet of a side that is not whole does not go.
    let [mic, system] = sent.map(|sent| holes(&sent));
    let inside = |holes: &[(usize, usize)], end: usize| holes.iter().copied().filter(|&(from, _)| from + 40 < end).collect::<Vec<_>>();
    let (mic, system) = (inside(&mic, files[0].len() / 16), inside(&system, files[1].len() / 16));
    assert!(matches!(mic[..], [(at, long)] if (11_960..12_040).contains(&at) && (5..45).contains(&long)), "{mic:?}");
    assert!(matches!(system[..], [(at, long)] if (6_960..7_040).contains(&at) && (980..1_045).contains(&long)), "{system:?}");
    let counts = sender.counts();
    assert_eq!((counts.thrown, counts.missed), ([0, 0], [0, 0]), "{counts:?}");
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_relay_that_is_away_is_told_once_the_last_five_seconds_wait_and_it_comes_back() {
    let relay = Relay::start([vec![Does::Away; 40], vec![Does::Listens]].concat()).await;
    let (sender, events) = sender_to(&relay, quick());
    let recording = Recording::start();
    for side in SIDES {
        recording.listen(side, Some(&sender));
    }
    // 12 seconds in a moment: the relay is still away.
    for packet in 0..1_200 {
        for side in SIDES {
            recording.chunks.send(chunk(side, packet * PACKET, PACKET, nanos(packet * PACKET))).unwrap();
        }
        if packet % 50 == 49 {
            tokio::time::sleep(Duration::from_millis(5)).await;
        }
    }
    until("the word that it is paused", || events.lock().unwrap().contains(&SoundEvent::Paused)).await;
    assert_eq!(*events.lock().unwrap(), [SoundEvent::Paused], "said once");
    until("the relay again", || events.lock().unwrap().contains(&SoundEvent::Back)).await;
    // The call goes on.
    for packet in 1_200..1_300 {
        for side in SIDES {
            recording.chunks.send(chunk(side, packet * PACKET, PACKET, nanos(packet * PACKET))).unwrap();
        }
    }
    let (files, _) = recording.end();
    until("the last sound of both sides", || ends_at(&relay, 12_990) == 2).await;
    let sent = compare(&relay.got.lock().unwrap(), &files);
    for side in sent {
        assert_eq!(holes(&side), [(0, 7_000)], "the oldest 7 of 12 seconds are gone, everything after them is there");
    }
    assert_eq!(*events.lock().unwrap(), [SoundEvent::Paused, SoundEvent::Back]);
    assert_eq!(sender.counts().thrown, [7_000, 7_000]);
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_relay_that_never_reads_is_told_and_left() {
    let relay = Relay::start(vec![Does::Sleeps, Does::Listens]).await;
    let policy = Policy { ping_every: Duration::from_millis(100), lost_after: Duration::from_millis(600), ..quick() };
    let (sender, events) = sender_to(&relay, policy);
    let recording = Recording::start();
    for side in SIDES {
        recording.listen(side, Some(&sender));
    }
    // Until the network's own buffers are full nothing is seen; the missing answers to the pings end it.
    play(&recording, a_call()).await;
    until("a second connection with sound", || relay.got.lock().unwrap().raw > 0).await;
    assert_eq!(relay.got.lock().unwrap().tickets.len(), 2);
    assert!(!events.lock().unwrap().iter().any(|event| matches!(event, SoundEvent::Ended(_))));
}

/// Always has more to say.
#[derive(Default)]
struct Endless(Notify);

impl Talk for Endless {
    fn sound(&self) -> Sound {
        Sound::Waits
    }
    fn next(&self) -> Next {
        Next::Text
    }
    fn take(&self) -> Option<String> {
        Some("x".repeat(32 * 1024))
    }
    fn news(&self) -> &Notify {
        &self.0
    }
    fn ready(&self, _: &str) {}
    fn heard(&self, _: &str) {}
    fn ticket(&self, _: &str) {}
    fn lost(&self) {}
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_line_that_is_always_busy_is_not_taken_for_a_dead_one() {
    let relay = Relay::start(vec![Does::Plods]).await;
    let policy = Policy { ping_every: Duration::from_millis(100), lost_after: Duration::from_millis(1_500), ..quick() };
    let (_sender, events) = sender_with(relay.tickets(), Arc::<Endless>::default(), policy);
    let texts = || relay.got.lock().unwrap().all.len();
    // More than three times as long as a dead line gets, and it moves all the time, however fast this computer is.
    for _ in 0..10 {
        let before = texts();
        tokio::time::sleep(Duration::from_millis(500)).await;
        until("more texts", || texts() > before).await;
    }
    assert_eq!(relay.got.lock().unwrap().tickets.len(), 1, "one connection, busy all the time");
    assert!(events.lock().unwrap().is_empty());
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn left_at_once_nothing_goes_any_more_but_the_goodbye() {
    let relay = Relay::start(vec![Does::Listens]).await;
    // With everything that waits it would take as long as this: there is always more.
    let policy = Policy { goodbye: Duration::from_secs(30), ..quick() };
    let (sender, events) = sender_with(relay.tickets(), Arc::<Endless>::default(), policy);
    until("the first texts", || !relay.got.lock().unwrap().all.is_empty()).await;
    let since = Instant::now();
    sender.leave();
    until("the goodbye", || relay.got.lock().unwrap().closed == Some(1_000)).await;
    until("the end", || *events.lock().unwrap() == [SoundEvent::Ended(EndReason::Closed)]).await;
    assert!(since.elapsed() < Duration::from_secs(15));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_ticket_that_ran_out_is_renewed_and_no_sound_is_lost() {
    let relay = Relay::start(vec![Does::Closes(20, 4_401), Does::Listens]).await;
    let (sender, events) = sender_to(&relay, quick());
    let recording = Recording::start();
    recording.listen(Channel::Mic, Some(&sender));
    for packet in 0..600 {
        recording.chunks.send(chunk(Channel::Mic, packet * PACKET, PACKET, nanos(packet * PACKET))).unwrap();
        tokio::time::sleep(Duration::from_millis(1)).await;
    }
    until("the last sound", || relay.got.lock().unwrap().messages.iter().any(|(_, start, _)| *start >= 5_900)).await;
    let (files, _) = recording.end();
    let got = relay.got.lock().unwrap();
    assert_eq!(got.tickets, ["Bearer t1", "Bearer t2"]);
    let missing: usize = holes(&compare(&got, &files)[0]).iter().map(|(_, long)| long).sum();
    // What was already on its way when the relay closed is gone; nothing of what waited here is.
    assert!(missing <= 600, "{missing} ms");
    assert!(events.lock().unwrap().is_empty(), "a renewed ticket is nothing to tell");
}

/// Keeps the tickets it is told of.
#[derive(Default)]
struct Newer(Notify, Mutex<Vec<String>>);

impl Newer {
    fn all(&self) -> Vec<String> {
        self.1.lock().unwrap().clone()
    }
}

impl Talk for Newer {
    fn sound(&self) -> Sound {
        Sound::Goes
    }
    fn next(&self) -> Next {
        Next::Nothing
    }
    fn take(&self) -> Option<String> {
        None
    }
    fn news(&self) -> &Notify {
        &self.0
    }
    fn ready(&self, _: &str) {}
    fn heard(&self, _: &str) {}
    fn ticket(&self, token: &str) {
        self.1.lock().unwrap().push(token.into());
    }
    fn lost(&self) {}
}

/// A server whose answers wait until they may go: `t1`, `t2` and so on, or a no where `no` says so.
struct Slow {
    asked: Arc<Mutex<usize>>,
    may_go: Arc<tokio::sync::Semaphore>,
    tickets: Tickets,
}

fn slow(relay: &Relay, no: fn(usize) -> Option<NoTicket>) -> Slow {
    let (asked, may_go) = (Arc::new(Mutex::new(0)), Arc::new(tokio::sync::Semaphore::new(0)));
    let grant = RelayGrant { url: relay.url.clone(), token: String::new(), expires_at: Utc::now() + chrono::Duration::hours(1), pins: vec![] };
    let (count, gate) = (asked.clone(), may_go.clone());
    let tickets: Tickets = Arc::new(move || {
        let n = {
            let mut count = count.lock().unwrap();
            *count += 1;
            *count
        };
        let (gate, next) = (gate.clone(), RelayGrant { token: format!("t{n}"), ..grant.clone() });
        Box::pin(async move {
            gate.acquire().await.unwrap().forget();
            no(n).map_or(Ok(next), Err)
        })
    });
    Slow { asked, may_go, tickets }
}

impl Slow {
    async fn was_asked(&self, times: usize) {
        until("another question", || *self.asked.lock().unwrap() == times).await;
    }
}

/// Longer than anything here takes that would come by itself.
const A_MOMENT: Duration = Duration::from_millis(300);

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_ticket_with_something_else_in_it_comes_at_once_over_the_same_connection() {
    let relay = Relay::start(vec![Does::Listens]).await;
    let (talk, server) = (Arc::<Newer>::default(), slow(&relay, |_| None));
    let (sender, events) = sender_with(server.tickets.clone(), talk.clone(), quick());
    // Wanted while the first one is still on its way, so that one does not have it.
    server.was_asked(1).await;
    sender.wants_another();
    server.may_go.add_permits(1);
    server.was_asked(2).await;
    assert_eq!(relay.got.lock().unwrap().tickets, ["Bearer t1"], "the call does not wait for it");
    // Wanted again while that one is on its way: it is asked for once more, and only once for two.
    sender.wants_another();
    sender.wants_another();
    server.may_go.add_permits(1);
    server.was_asked(3).await;
    server.may_go.add_permits(5);
    until("the newest", || talk.all() == ["t2", "t3"]).await;
    tokio::time::sleep(A_MOMENT).await;
    assert_eq!((*server.asked.lock().unwrap(), talk.all().len(), relay.got.lock().unwrap().tickets.len()), (3, 2, 1), "and then it is quiet, on one connection");
    sender.wants_another();
    until("one more", || talk.all() == ["t2", "t3", "t4"]).await;
    assert!(events.lock().unwrap().is_empty(), "nothing to tell");
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_no_to_something_else_leaves_the_ticket_that_is_still_good() {
    let relay = Relay::start(vec![Does::Listens]).await;
    let (talk, server) = (Arc::<Newer>::default(), slow(&relay, |n| (n == 2).then_some(NoTicket::Never)));
    server.may_go.add_permits(100);
    let (sender, events) = sender_with(server.tickets.clone(), talk.clone(), quick());
    let recording = Recording::start();
    recording.listen(Channel::Mic, Some(&sender));
    until("the connection", || relay.got.lock().unwrap().tickets.len() == 1).await;
    sender.wants_another();
    server.was_asked(2).await;
    tokio::time::sleep(A_MOMENT).await;
    assert_eq!(*server.asked.lock().unwrap(), 2, "a no is not asked again and again");
    play(&recording, (0..100).map(|n| chunk(Channel::Mic, n * PACKET, PACKET, nanos(n * PACKET))).collect()).await;
    until("the sound", || relay.got.lock().unwrap().raw >= 8).await;
    // The next pick is a new question.
    sender.wants_another();
    until("the newest", || talk.all() == ["t3"]).await;
    let connection = {
        let got = relay.got.lock().unwrap();
        (got.closed, got.tickets.len())
    };
    assert_eq!(connection, (None, 1));
    assert!(events.lock().unwrap().is_empty());
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn what_is_wanted_while_a_no_is_on_its_way_is_a_new_question() {
    let relay = Relay::start(vec![Does::Listens]).await;
    let (talk, server) = (Arc::<Newer>::default(), slow(&relay, |n| (n == 2).then_some(NoTicket::Never)));
    server.may_go.add_permits(1);
    let (sender, events) = sender_with(server.tickets.clone(), talk.clone(), quick());
    until("the connection", || relay.got.lock().unwrap().tickets.len() == 1).await;
    sender.wants_another();
    server.was_asked(2).await;
    sender.wants_another();
    // The sender has seen it before the no comes.
    tokio::time::sleep(A_MOMENT).await;
    server.may_go.add_permits(100);
    until("the newest", || talk.all() == ["t3"]).await;
    tokio::time::sleep(A_MOMENT).await;
    assert_eq!(*server.asked.lock().unwrap(), 3, "once");
    assert!(events.lock().unwrap().is_empty());
}

/// The question that was on its way goes with the connection.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn what_was_asked_for_when_the_connection_broke_is_asked_for_on_the_next_one() {
    let relay = Relay::start(vec![Does::Dies(1), Does::Listens]).await;
    let (talk, server) = (Arc::<Newer>::default(), slow(&relay, |_| None));
    server.may_go.add_permits(1);
    let (sender, _events) = sender_with(server.tickets.clone(), talk.clone(), quick());
    let recording = Recording::start();
    recording.listen(Channel::Mic, Some(&sender));
    until("the connection", || relay.got.lock().unwrap().tickets.len() == 1).await;
    sender.wants_another();
    server.was_asked(2).await;
    play(&recording, (0..100).map(|n| chunk(Channel::Mic, n * PACKET, PACKET, nanos(n * PACKET))).collect()).await;
    until("the next connection", || relay.got.lock().unwrap().tickets.len() == 2).await;
    server.may_go.add_permits(100);
    until("the newest", || talk.all() == ["t3"]).await;
}

/// It takes the money of the old ticket for what is left, though some of it was spent before it started. A ticket that is new itself is enough,
/// and a relay that still knows the call has counted by itself.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_relay_that_has_started_again_gets_a_new_ticket_at_once() {
    let (soon, never) = (Duration::from_millis(600), Duration::from_secs(60));
    for (resumed, anew_after, newer) in [(Some(false), soon, &["t2"] as &[&str]), (Some(false), never, &[]), (Some(true), soon, &[]), (None, soon, &[])] {
        let relay = Relay::start(vec![Does::Dies(1), Does::Listens]).await;
        relay.got.lock().unwrap().resumed = resumed.into_iter().collect();
        let (talk, server) = (Arc::<Newer>::default(), slow(&relay, |_| None));
        server.may_go.add_permits(100);
        let (sender, _events) = sender_with(server.tickets.clone(), talk.clone(), Policy { anew_after, ..quick() });
        let recording = Recording::start();
        recording.listen(Channel::Mic, Some(&sender));
        until("the connection", || relay.got.lock().unwrap().tickets.len() == 1).await;
        tokio::time::sleep(soon + A_MOMENT).await;
        assert_eq!(*server.asked.lock().unwrap(), 1, "{resumed:?}: the call begins with a ticket that is new");
        play(&recording, (0..100).map(|n| chunk(Channel::Mic, n * PACKET, PACKET, nanos(n * PACKET))).collect()).await;
        until("the next connection", || relay.got.lock().unwrap().tickets.len() == 2).await;
        until("the newest", || talk.all().len() >= newer.len()).await;
        tokio::time::sleep(A_MOMENT).await;
        assert_eq!((talk.all(), *server.asked.lock().unwrap()), (newer.iter().map(ToString::to_string).collect(), 1 + newer.len()), "{resumed:?} {anew_after:?}");
        assert_eq!(relay.got.lock().unwrap().tickets, ["Bearer t1", "Bearer t1"], "the call does not wait for it");
    }
}

/// The question goes with the connection, and on the next one the relay knows the call again: it is asked for all the same.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_relay_that_has_started_again_gets_a_new_ticket_also_when_the_connection_breaks_before_it_comes() {
    let soon = Duration::from_millis(600);
    let relay = Relay::start(vec![Does::Dies(1), Does::Dies(1), Does::Listens]).await;
    relay.got.lock().unwrap().resumed = vec![false, false, true];
    let (talk, server) = (Arc::<Newer>::default(), slow(&relay, |_| None));
    server.may_go.add_permits(1);
    let (sender, _events) = sender_with(server.tickets.clone(), talk.clone(), Policy { anew_after: soon, ..quick() });
    let recording = Recording::start();
    recording.listen(Channel::Mic, Some(&sender));
    until("the connection", || relay.got.lock().unwrap().tickets.len() == 1).await;
    tokio::time::sleep(soon + A_MOMENT).await;
    let sound = |packets: std::ops::Range<u64>| packets.map(|n| chunk(Channel::Mic, n * PACKET, PACKET, nanos(n * PACKET))).collect();
    play(&recording, sound(0..100)).await;
    until("the relay that has started again", || relay.got.lock().unwrap().tickets.len() >= 2).await;
    // The first connection may have taken all of the sound with it.
    play(&recording, sound(100..300)).await;
    until("the one after it", || relay.got.lock().unwrap().tickets.len() == 3).await;
    assert!(talk.all().is_empty(), "no answer came until now");
    server.may_go.add_permits(100);
    until("the newest", || !talk.all().is_empty()).await;
    tokio::time::sleep(A_MOMENT).await;
    assert_eq!((talk.all().len(), relay.got.lock().unwrap().tickets.len()), (1, 3), "once, and on the same connection");
}

/// The relay takes what the old ticket names for unspent, and the server says that nothing is left. So that ticket does not count any more. A
/// relay that did not start again has counted, and goes on with it.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_relay_that_has_started_again_gets_nothing_from_the_old_ticket_when_nothing_is_left() {
    let soon = Duration::from_millis(600);
    for has_started_again in [true, false] {
        let relay = Relay::start(vec![Does::Dies(1), Does::Listens]).await;
        relay.got.lock().unwrap().resumed = vec![!has_started_again];
        let (talk, server) = (Arc::<Newer>::default(), slow(&relay, |n| (n > 1).then_some(NoTicket::Never)));
        server.may_go.add_permits(100);
        let (sender, events) = sender_with(server.tickets.clone(), talk.clone(), Policy { anew_after: soon, ..quick() });
        let recording = Recording::start();
        recording.listen(Channel::Mic, Some(&sender));
        until("the connection", || relay.got.lock().unwrap().tickets.len() == 1).await;
        tokio::time::sleep(soon + A_MOMENT).await;
        play(&recording, (0..100).map(|n| chunk(Channel::Mic, n * PACKET, PACKET, nanos(n * PACKET))).collect()).await;
        until("the next connection", || relay.got.lock().unwrap().tickets.len() == 2).await;
        if !has_started_again {
            sender.wants_another();
        }
        server.was_asked(2).await;
        let is_over = || events.lock().unwrap().contains(&SoundEvent::Ended(EndReason::GaveUp("The server gives this call no checks.".into())));
        if has_started_again {
            until("the end", is_over).await;
        }
        tokio::time::sleep(A_MOMENT).await;
        assert_eq!((is_over(), *server.asked.lock().unwrap(), talk.all().len()), (has_started_again, 2, 0));
    }
}

/// A relay that was away hears of it as soon as it is back, though the ticket it is opened with is still good.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn what_was_wanted_while_the_relay_was_away_comes_when_it_is_back() {
    let relay = Relay::start(vec![Does::Away, Does::Away, Does::Away, Does::Listens]).await;
    let (talk, server) = (Arc::<Newer>::default(), slow(&relay, |_| None));
    server.may_go.add_permits(100);
    let (sender, _events) = sender_with(server.tickets.clone(), talk.clone(), quick());
    until("the first try", || !relay.got.lock().unwrap().tickets.is_empty()).await;
    sender.wants_another();
    until("the newest", || !talk.all().is_empty()).await;
    tokio::time::sleep(A_MOMENT).await;
    assert_eq!((talk.all(), relay.got.lock().unwrap().tickets.len()), (vec!["t2".to_string()], 4));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_relay_that_refuses_the_call_ends_it_for_good() {
    let over = EndReason::GaveUp("The relay has ended this call.".into());
    for (code, reason) in [(4_403, EndReason::WrongSession), (4_409, EndReason::Replaced), (4_410, over)] {
        let relay = Relay::start(vec![Does::Closes(1, code), Does::Listens]).await;
        let (sender, events) = sender_to(&relay, quick());
        let recording = Recording::start();
        recording.listen(Channel::Mic, Some(&sender));
        for packet in 0..100 {
            recording.chunks.send(chunk(Channel::Mic, packet * PACKET, PACKET, nanos(packet * PACKET))).unwrap();
        }
        until("the end", || events.lock().unwrap().len() == 2).await;
        assert_eq!(*events.lock().unwrap(), [SoundEvent::Paused, SoundEvent::Ended(reason)]);
        // The recorder forgets a sink with nobody behind it and goes on.
        recording.chunks.send(chunk(Channel::Mic, 100 * PACKET, PACKET, nanos(100 * PACKET))).unwrap();
        assert_eq!(recording.end().0[0].len() as u64, 101 * PACKET);
        assert_eq!(relay.got.lock().unwrap().tickets.len(), 1, "never asked again");
    }
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_muted_side_and_a_paused_call_send_nothing_of_it() {
    const SECRET: f32 = 0.5;
    let relay = Relay::start(vec![Does::Listens]).await;
    let (sender, _events) = sender_to(&relay, quick());
    let recording = Recording::start();
    for side in SIDES {
        recording.listen(side, Some(&sender));
    }
    let give = |from: u64, to: u64, mic: f32| {
        for packet in from..to {
            for (side, value) in [(Channel::Mic, mic), (Channel::System, 0.1)] {
                let samples = vec![value; PACKET as usize];
                recording.chunks.send(AudioChunk { channel: side, samples, ts_ns: Some(1_000_000_000 + nanos(packet * PACKET)), discontinuity: false }).unwrap();
            }
        }
    };
    // A second of sound comes here in a few milliseconds, and the line to the sender holds two and a half: on a busy machine
    // it was full, and what did not go in was a hole nobody made. So each second is with the relay before the next one.
    let has = async |ms: u64, sides: usize| until(&format!("{sides} sides to {ms} ms"), || ends_at(&relay, ms) == sides).await;
    give(0, 100, 0.2);
    // The last packet given may still be in work: who hears it is asked then. Without this wait the mute begins a packet
    // early or ends one early, on a machine that is busy enough.
    recording.is_done();
    has(1_000, 2).await;
    recording.listen(Channel::Mic, None);
    give(100, 200, SECRET);
    recording.is_done();
    has(2_000, 1).await;
    recording.listen(Channel::Mic, Some(&sender));
    give(200, 300, 0.2);
    has(3_000, 2).await;
    // Paused: the recorder drops both sides itself, so nothing can reach the checks either.
    recording.chunks.send(pause_marker()).unwrap();
    give(300, 400, SECRET);
    // In the app no device runs while the call is paused, so nothing of the pause is still in work when it ends.
    recording.is_done();
    recording.chunks.send(resume_marker()).unwrap();
    give(400, 500, 0.2);
    let (files, _) = recording.end();
    has(3_980, 2).await;
    let counts = sender.counts();
    assert_eq!((counts.thrown, counts.missed[1]), ([0, 0], 0), "nothing was thrown away, and the line was never full");
    let got = relay.got.lock().unwrap();
    let loudest = got.messages.iter().flat_map(|(_, _, samples)| samples).max().copied().unwrap();
    assert!(f32::from(loudest) / 32_767.0 < 0.3, "nothing of the muted or the paused time was sent");
    let [mic, system] = compare(&got, &files).map(|sent| holes(&sent));
    assert_eq!(system, [], "the other side goes on, and a pause is no gap: the file has none there either");
    assert!(matches!(mic[..], [(1_000..=1_020, 960..=1_000)]), "the muted second stays a gap: {mic:?}");
}

/// A call of `seconds` on a device whose clock is `off` millionths wrong, through the recorder and the line that cuts
/// it, without a relay: every packet against the file. Returns the last place sent and the length of the file, in ms.
fn drift(seconds: u64, off: i64) -> (u64, u64) {
    const CHUNK: u64 = 1_600;
    let dir = tempfile::tempdir().unwrap();
    let mut recorder = Recorder::create(dir.path(), false).unwrap();
    let (sink, mut pieces) = tokio::sync::mpsc::channel::<Piece>(4);
    recorder.set_check_sink(Channel::System, Some(sink));
    let mut line = Line::new(Side::Them, Format::Plain);
    let mut sent: Vec<(u64, Vec<u8>)> = Vec::new();
    let mut end_ms = 0;
    for n in 0..seconds * RATE / CHUNK {
        let first = n * CHUNK;
        let at = (nanos(first) as i128 * (1_000_000 + i128::from(off)) / 1_000_000) as u64;
        recorder.push(chunk(Channel::System, first, CHUNK, at)).unwrap();
        while let Ok(piece) = pieces.try_recv() {
            line.push(&piece);
        }
        while let Some(ready) = line.take(false) {
            assert!(end_ms == ready.start_ms, "a step of the clock is no gap: {end_ms} then {}", ready.start_ms);
            end_ms = ready.end_ms;
            // The first and the last minute are compared, and a second out of each minute between them.
            if ready.start_ms < 60_000 || ready.start_ms + 60_000 > seconds * 1_000 || ready.start_ms % 60_000 < 1_000 {
                let message = frame::read(ready.bytes.as_ref()).unwrap();
                sent.push((ready.start_ms, message.packets().flatten().copied().collect()));
            }
        }
    }
    let recorded_ms = recorder.frames().1 / 16;
    // Its files are complete once it is gone; there is nothing to upload here.
    drop(recorder);
    let mut file = std::fs::File::open(dir.path().join("system.wav")).unwrap();
    assert!(sent.len() >= 1_200);
    for (start_ms, samples) in sent {
        use std::io::{Read, Seek, SeekFrom};
        // 44 bytes of head, then 32 for each millisecond.
        file.seek(SeekFrom::Start(44 + start_ms * 32)).unwrap();
        let mut there = vec![0; samples.len()];
        file.read_exact(&mut there).unwrap();
        assert!(there == samples, "at {start_ms} ms of {seconds} s");
    }
    (end_ms, recorded_ms)
}

#[test]
fn a_device_with_a_wrong_clock_never_moves_the_sound_away_from_its_place() {
    for off in [300, -300] {
        let (sent_to, recorded) = drift(180, off);
        assert!(recorded - sent_to < 120, "{sent_to} of {recorded} ms");
    }
}

/// Three hours, about 700 MB on the disk for as long as it runs: the builds of the apps run it by its name (desktop-mac.yml, desktop-windows.yml).
#[test]
#[ignore]
fn three_hours_with_a_wrong_clock() {
    let started = Instant::now();
    let (sent_to, recorded) = drift(3 * 3_600, 100);
    println!("3 hours: sent up to {sent_to} ms, recorded {recorded} ms, every packet looked at is at its place, {:.0} s", started.elapsed().as_secs_f32());
    assert!(recorded - sent_to < 120);
}

#[test]
fn a_line_keeps_five_seconds_and_a_piece_that_got_lost_stays_a_gap() {
    let piece = |start: u64, silence: u64, broken: bool| Piece { channel: Channel::Mic, start, silence, broken, samples: vec![7; 160] };
    let mut line = Line::new(Side::Me, Format::Plain);
    // 700 packets of 20 ms, nobody takes them.
    for n in 0..1_400 {
        line.push(&piece(n * 160, 0, false));
    }
    assert_eq!((line.trim(), line.waiting_ms()), (9_000, 5_000));
    assert_eq!(line.oldest_ms(), Some(9_000));
    let whole = line.take(false).unwrap();
    assert_eq!((whole.start_ms, whole.end_ms, whole.bytes.as_ref().len()), (9_000, 9_100, 10 + 5 * (2 + MAX_PACKET)));
    while line.take(false).is_some() {}
    assert!(!line.has_message(true) && KEEP_PACKETS == 250);
    // One piece never came (the way was full): the one after it starts a new message, at its own place.
    let mut line = Line::new(Side::Me, Format::Opus);
    for n in [0, 1, 2, 3, 5, 6, 7, 8] {
        line.push(&piece(n * 160, 0, false));
    }
    assert_eq!(line.missed_ms(), 10);
    let places: Vec<(u64, u64)> = std::iter::from_fn(|| line.take(true)).map(|m| (m.start_ms, m.end_ms)).collect();
    assert_eq!(places, [(0, 40), (50, 90)]);
    // 5 ms of silence are the recorder's own step of the clock, unless the device said that something is missing.
    for (silence, broken, places) in [(80, false, vec![(0, 40)]), (80, true, vec![(0, 20), (25, 45)]), (160, false, vec![(0, 20), (30, 50)])] {
        let mut line = Line::new(Side::Me, Format::Plain);
        line.push(&piece(0, 0, false));
        line.push(&piece(160, 0, false));
        line.push(&piece(320 + silence, silence, broken));
        line.push(&piece(480 + silence, 0, false));
        let got: Vec<(u64, u64)> = std::iter::from_fn(|| line.take(true)).map(|m| (m.start_ms, m.end_ms)).collect();
        assert_eq!(got, places, "{silence} {broken}");
        assert_eq!(line.missed_ms(), 0, "the recorder wrote that silence itself");
    }
}

/// Text waits here in a row, and the sound goes only when `sound` says so.
struct Words {
    waiting: Mutex<std::collections::VecDeque<String>>,
    after_sound: std::sync::atomic::AtomicBool,
    sound: Mutex<Sound>,
    news: Notify,
}

impl Talk for Words {
    fn sound(&self) -> Sound {
        *self.sound.lock().unwrap()
    }
    fn next(&self) -> Next {
        match self.waiting.lock().unwrap().front().map(String::as_str) {
            None => Next::Nothing,
            Some(_) if self.after_sound.load(std::sync::atomic::Ordering::SeqCst) => Next::AfterSound,
            // The first part of the whole call takes its turn as any other text.
            Some("t7") => Next::FirstPart,
            Some(_) => Next::Text,
        }
    }
    fn take(&self) -> Option<String> {
        self.waiting.lock().unwrap().pop_front()
    }
    fn news(&self) -> &Notify {
        &self.news
    }
    fn ready(&self, _: &str) {}
    fn heard(&self, _: &str) {}
    fn ticket(&self, _: &str) {}
    fn lost(&self) {}
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn sound_and_text_take_turns_and_a_word_for_the_end_waits_for_the_sound_before_it() {
    let relay = Relay::start(vec![Does::Listens]).await;
    let talk = Arc::new(Words { waiting: Mutex::default(), after_sound: false.into(), sound: Mutex::new(Sound::Waits), news: Notify::new() });
    let (sender, _events) = sender_with(relay.tickets(), talk.clone(), quick());
    let recording = Recording::start();
    recording.listen(Channel::Mic, Some(&sender));
    let give = |from: u64, to: u64| (from..to).for_each(|packet| recording.chunks.send(chunk(Channel::Mic, packet * PACKET, PACKET, nanos(packet * PACKET))).unwrap());
    // 2 seconds of sound and 30 texts wait: the relay may have the sound only after the first text.
    give(0, 200);
    tokio::time::sleep(Duration::from_millis(200)).await;
    assert_eq!(relay.got.lock().unwrap().all.len(), 0, "the sound waits for its word");
    *talk.sound.lock().unwrap() = Sound::Goes;
    talk.waiting.lock().unwrap().extend((0..30).map(|n| format!("t{n}")));
    talk.news.notify_one();
    until("both", || relay.got.lock().unwrap().all.len() >= 50).await;
    let all = relay.got.lock().unwrap().all.clone();
    let texts: Vec<String> = all.iter().flatten().cloned().collect();
    assert_eq!(texts, (0..30).map(|n| format!("t{n}")).collect::<Vec<_>>(), "in their order");
    assert!(all[..40].chunks(2).all(|two| two[0].is_some() != two[1].is_some()), "one after the other: {:?}", all.iter().map(Option::is_some).collect::<Vec<_>>());
    // The last word: 130 ms of sound come before it, the last 30 ms in a message of their own.
    let before = all.len();
    talk.after_sound.store(true, std::sync::atomic::Ordering::SeqCst);
    give(200, 213);
    talk.waiting.lock().unwrap().push_back("over".into());
    talk.news.notify_one();
    until("the last word", || relay.got.lock().unwrap().all.last() == Some(&Some("over".into()))).await;
    assert!(relay.got.lock().unwrap().all.len() >= before + 2, "sound before it");
    // Nobody wants the sound any more: what waits is thrown away, and nothing of it ever goes.
    *talk.sound.lock().unwrap() = Sound::Unwanted;
    let before = relay.got.lock().unwrap().raw;
    give(213, 400);
    recording.is_done();
    let way = sender.sink();
    until("all of it to be thrown away", || way.capacity() == way.max_capacity()).await;
    *talk.sound.lock().unwrap() = Sound::Goes;
    give(400, 430);
    until("the sound after it", || relay.got.lock().unwrap().raw > before + 1).await;
    recording.end();
    let got = relay.got.lock().unwrap();
    assert!(got.messages.iter().all(|(_, start, _)| *start < 2_130 || *start >= 4_000), "nothing of the time in between");
}

/// The whole call for a web page: all its parts are ready to go, and none is ever in a hurry.
struct Pages(Mutex<Vec<String>>, Notify);

impl Pages {
    fn of(count: usize) -> Arc<Self> {
        Arc::new(Self(Mutex::new((0..count).rev().map(|n| format!("part {n}")).collect()), Notify::new()))
    }

    fn left(&self) -> usize {
        self.0.lock().unwrap().len()
    }
}

impl Talk for Pages {
    fn sound(&self) -> Sound {
        Sound::Goes
    }
    fn next(&self) -> Next {
        match self.0.lock().unwrap().last().map(String::as_str) {
            None => Next::Nothing,
            Some("part 0") => Next::FirstPart,
            Some(_) => Next::Part,
        }
    }
    fn take(&self) -> Option<String> {
        self.0.lock().unwrap().pop()
    }
    fn news(&self) -> &Notify {
        &self.1
    }
    fn ready(&self, _: &str) {}
    fn heard(&self, _: &str) {}
    fn ticket(&self, _: &str) {}
    fn lost(&self) {}
}

/// A line that is slow has room for many parts, and the sound would wait behind them all.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn of_the_whole_call_one_part_is_on_its_way_at_a_time_and_the_sound_of_that_time_goes_before_the_next() {
    let relay = Relay::start(vec![Does::Waits]).await;
    let pages = Pages::of(4);
    let (sender, events) = sender_with(relay.tickets(), pages.clone(), quick());
    let (sink, mut packet) = (sender.sink(), 0);
    for part in 0..3 {
        until("the part", || relay.got.lock().unwrap().all.iter().flatten().count() == part + 1).await;
        // A second of sound comes, and all of it is on its way while the relay still has the part before it.
        for _ in 0..100 {
            sink.send(Piece { channel: Channel::Mic, start: packet * PACKET, silence: 0, broken: false, samples: vec![7; PACKET as usize] }).await.unwrap();
            packet += 1;
        }
        until("the sound", || sender.counts().sent[0] == 1_000 * (part as u64 + 1)).await;
        assert_eq!(pages.left(), 3 - part, "the next part waits");
        relay.got.lock().unwrap().go += 1;
    }
    until("the last part", || relay.got.lock().unwrap().all.last() == Some(&Some("part 3".into()))).await;
    let second = std::iter::repeat_n(None, 10);
    let wanted: Vec<Option<String>> = (0..3).flat_map(|part| std::iter::once(Some(format!("part {part}"))).chain(second.clone())).chain([Some("part 3".into())]).collect();
    assert_eq!(relay.got.lock().unwrap().all, wanted);
    assert!(events.lock().unwrap().is_empty(), "no sound waited for too long");
}

/// Nobody will ever say that a part was read that went with the old connection.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_part_that_was_on_its_way_when_the_line_broke_holds_up_no_other_and_the_end_waits_for_none() {
    let relay = Relay::start(vec![Does::Dies(0), Does::Waits]).await;
    let pages = Pages::of(4);
    let (sender, events) = sender_with(relay.tickets(), pages.clone(), quick());
    let texts = || relay.got.lock().unwrap().all.iter().flatten().cloned().collect::<Vec<_>>();
    until("a part on each connection", || texts() == ["part 0", "part 1"]).await;
    // The call is over with a part on its way and two that wait: the goodbye goes, and no page needs them any more.
    sender.stop();
    relay.got.lock().unwrap().go = 9;
    until("the goodbye", || relay.got.lock().unwrap().closed == Some(1_000)).await;
    until("the end", || *events.lock().unwrap() == [SoundEvent::Ended(EndReason::Closed)]).await;
    assert_eq!((texts().len(), pages.left()), (2, 2));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_server_that_says_no_ends_it_and_one_that_cannot_say_is_asked_again() {
    let relay = Relay::start(vec![Does::Listens]).await;
    let answers = [NoTicket::Later, NoTicket::Later, NoTicket::Never];
    let asked = Arc::new(Mutex::new(0));
    let tickets: Tickets = {
        let asked = asked.clone();
        Arc::new(move || {
            let mut asked = asked.lock().unwrap();
            *asked += 1;
            let answer = answers[*asked - 1];
            Box::pin(async move { Err(answer) })
        })
    };
    let (_sender, events) = sender_with(tickets, Arc::<OnlySound>::default(), quick());
    until("the end", || events.lock().unwrap().len() == 2).await;
    assert_eq!(events.lock().unwrap()[1], SoundEvent::Ended(EndReason::GaveUp("The server gives this call no checks.".into())));
    assert_eq!((*asked.lock().unwrap(), relay.got.lock().unwrap().tickets.len()), (3, 0));
}

/// The server's ticket, asked for over HTTP as the app does it: where, with what, and what each answer means.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn the_ticket_of_a_call_is_asked_for_and_read() {
    use desktop_lib::hearing::app::ticket;
    use desktop_lib::madad::call::Person;
    use desktop_lib::net::api::ApiClient;
    use tokio::io::{AsyncReadExt, AsyncWriteExt};

    async fn asked(status: u16, body: &'static str) -> (String, Result<RelayGrant, NoTicket>) {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let served = tokio::spawn(async move {
            let (mut tcp, _) = listener.accept().await.unwrap();
            let mut request = Vec::new();
            let mut part = [0; 4_096];
            while !request.ends_with(b"{}") {
                let read = tcp.read(&mut part).await.unwrap();
                assert!(read > 0, "the whole request");
                request.extend_from_slice(&part[..read]);
            }
            let answer = format!("HTTP/1.1 {status} X\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len());
            tcp.write_all(answer.as_bytes()).await.unwrap();
            String::from_utf8(request).unwrap()
        });
        common::init_tls();
        let api = ApiClient::new(&base, &[], Some("device-token".into())).unwrap();
        let answer = ticket(&api, "s-1", &Person::AsBefore, &Mutex::default(), vec!["pin".into()]).await;
        (served.await.unwrap(), answer)
    }
    let (request, answer) = asked(200, r#"{"url": "wss://relay.example.com/v1/call", "token": "t1", "expires_at": "2026-12-25T12:15:00+00:00", "rights": ["ear2"]}"#).await;
    assert!(request.starts_with("POST /api/madad/calls/s-1/ticket HTTP/1.1"), "{}", request.lines().next().unwrap_or_default());
    assert!(request.to_lowercase().contains("authorization: bearer device-token"));
    let grant = answer.unwrap();
    assert_eq!((grant.url.as_str(), grant.token.as_str(), grant.expires_at.timestamp(), grant.pins), ("wss://relay.example.com/v1/call", "t1", 1_798_200_900, vec!["pin".to_string()]));
    for status in [402, 403, 404, 409] {
        assert_eq!(asked(status, r#"{"code": "x", "message": "No."}"#).await.1, Err(NoTicket::Never), "{status}");
    }
    for (status, body) in [(429, "{}"), (500, "{}"), (503, r#"{"code": "relay_unavailable"}"#), (200, "{}")] {
        assert_eq!(asked(status, body).await.1, Err(NoTicket::Later), "{status}");
    }
    let nobody = ApiClient::new("http://127.0.0.1:1", &[], Some("t".into())).unwrap();
    assert_eq!(ticket(&nobody, "s-1", &Person::AsBefore, &Mutex::default(), vec![]).await, Err(NoTicket::Later));
}
