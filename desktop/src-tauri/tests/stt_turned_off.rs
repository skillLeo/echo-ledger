//! Madad in calls is switched off while a call is translated (docs/MADAD_API.md, MM-14d): the server can't end the
//! translated streams, so the app gives the call to plain captions at once, as it does before the end of a grant.

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use desktop_lib::audio::types::Channel;
use desktop_lib::net::api::EarSide;
use desktop_lib::stt::handover::{Chain, Opener, Outcome, Run, Socket, Timeline, hand_over, relay};
use desktop_lib::stt::heard::{Ears, Languages, Recording};
use desktop_lib::stt::one_stream::HandoverTiming;
use futures_util::future::BoxFuture;
use tokio::sync::mpsc::UnboundedReceiver;

/// The real ones are 20 s, 5 s and a minute. A grant lasts 15 minutes, as the server's.
const QUICK: HandoverTiming = HandoverTiming { lead: Duration::from_millis(400), margin: Duration::from_millis(200), min_grant: Duration::from_secs(60) };
const GRANT: u64 = 900;
/// Long enough for every step above, and nothing beside a grant.
const SOON: Duration = Duration::from_secs(5);

type Pcm = Arc<Mutex<Vec<UnboundedReceiver<Vec<u8>>>>>;

/// A run whose one stream has started.
fn started(chain: &Arc<Chain>, first: bool, translates: bool, sound: &Pcm) -> Arc<Run> {
    let (socket, pcm, _) = Socket::new(Channel::System, Some(GRANT), Timeline::new(0, Instant::now()));
    socket.clock.opened_at(Instant::now());
    sound.lock().unwrap().push(pcm);
    let make = if first { Run::first } else { Run::next };
    let run = make(chain.clone(), vec![socket], "soniox".into(), Instant::now());
    run.translates.store(translates, Ordering::SeqCst);
    run.socket_started();
    run
}

/// The app's part: the next run is a plain one, after `refused` tries without a token.
struct App {
    heard: Recording,
    refused: usize,
    asked: AtomicUsize,
    sound: Pcm,
}

impl Opener for App {
    fn open_next(&self, run: &Arc<Run>) -> BoxFuture<'static, Result<Arc<Run>, String>> {
        let refused = self.asked.fetch_add(1, Ordering::SeqCst) < self.refused;
        let next = if refused { Err("no token".into()) } else { Ok(started(&run.chain, false, false, &self.sound)) };
        Box::pin(async move { next })
    }

    fn list(&self, _run: &Run, _next: &Arc<Run>) -> bool {
        true
    }

    fn unlist(&self, _run: &Run) {}

    fn until_early(&self, run: &Arc<Run>) -> BoxFuture<'static, ()> {
        if run.translates.load(Ordering::SeqCst) { Box::pin(self.heard.until_turned_off(run.asked_at)) } else { Box::pin(std::future::pending()) }
    }
}

struct Call {
    ears: Arc<Ears>,
    app: Arc<App>,
    first: Arc<Run>,
    sound: Pcm,
}

fn languages() -> Languages {
    let side = |into: &str| EarSide { language: None, chosen: false, into: into.into(), speaks: None };
    Languages { me: side("en"), them: side("ur") }
}

fn call(translates: bool, refused: usize) -> (Call, tokio::sync::mpsc::UnboundedSender<Vec<u8>>) {
    let (ears, sound) = (Arc::new(Ears::default()), Pcm::default());
    ears.translate(Some(languages()));
    let chain = Chain::new();
    let first = started(&chain, true, translates, &sound);
    let (input, relayed) = relay(first.sockets[0].take_input().unwrap(), first.sockets[0].timeline.clone());
    chain.set_relays(vec![(Channel::System, relayed)]);
    let app = Arc::new(App { heard: ears.start("call", false), refused, asked: AtomicUsize::new(0), sound: sound.clone() });
    (Call { ears, app, first, sound }, input)
}

/// Somebody speaks without a pause: a piece every 5 ms, numbered in its first two bytes. Returns how many there were.
fn speak(input: tokio::sync::mpsc::UnboundedSender<Vec<u8>>) -> (tokio::sync::oneshot::Sender<()>, tokio::task::JoinHandle<u16>) {
    let (stop, mut stopped) = tokio::sync::oneshot::channel();
    let speaking = tokio::spawn(async move {
        for number in 0..u16::MAX {
            if stopped.try_recv() != Err(tokio::sync::oneshot::error::TryRecvError::Empty) {
                return number;
            }
            let mut piece = number.to_le_bytes().to_vec();
            piece.extend(9_000i16.to_le_bytes().repeat(79));
            input.send(piece).unwrap();
            tokio::time::sleep(Duration::from_millis(5)).await;
        }
        u16::MAX
    });
    (stop, speaking)
}

fn numbers(pcm: &mut UnboundedReceiver<Vec<u8>>) -> Vec<u16> {
    std::iter::from_fn(|| pcm.try_recv().ok()).map(|piece| u16::from_le_bytes([piece[0], piece[1]])).collect()
}

#[tokio::test]
async fn a_call_that_is_translated_goes_on_with_plain_captions_at_once_and_loses_no_sound() {
    // The second time the first two tries get no token: it asks again and doesn't wait for the end of the grant.
    for refused in [0, 2] {
        let (call, input) = call(true, refused);
        let (stop, speaking) = speak(input);
        let handing = tokio::spawn(hand_over(call.app.clone(), call.first.clone(), QUICK, false));
        tokio::time::sleep(Duration::from_millis(60)).await;
        assert_eq!(call.app.asked.load(Ordering::SeqCst), 0, "nothing is asked for while it is on");
        assert!(call.app.heard.translated(&[Channel::System], Instant::now()).is_some());
        call.ears.turned_off(Instant::now());
        assert_eq!(call.app.heard.translated(&[Channel::System], Instant::now()), None, "no translated streams any more");
        let outcome = tokio::time::timeout(SOON, handing).await.expect("not at the end of the grant").unwrap();
        let Outcome::HandedOver(next) = outcome else { panic!("{outcome:?}") };
        assert_eq!(call.app.asked.load(Ordering::SeqCst), refused + 1);
        assert!(call.first.sockets[0].moved_on() && !next.translates.load(Ordering::SeqCst));
        tokio::time::sleep(Duration::from_millis(60)).await;
        // Told again (the next call hears the same no): what runs now is plain already and stays.
        call.ears.turned_off(Instant::now());
        tokio::time::sleep(Duration::from_millis(60)).await;
        assert_eq!(call.app.asked.load(Ordering::SeqCst), refused + 1);
        stop.send(()).unwrap();
        let said = speaking.await.unwrap();
        tokio::time::sleep(Duration::from_millis(20)).await;
        let mut sound = call.sound.lock().unwrap();
        let (old, new) = (numbers(&mut sound[0]), numbers(&mut sound[1]));
        assert!(!old.is_empty() && !new.is_empty(), "{} and {}", old.len(), new.len());
        assert_eq!([old, new].concat(), (0..said).collect::<Vec<_>>(), "every piece once, in its order");
        assert!(sound[0].is_closed(), "the translated stream is let go, so it ends and is reported");
    }
}

#[tokio::test]
async fn a_no_that_came_while_the_streams_were_opening_counts_and_one_from_before_them_does_not() {
    let before = Instant::now();
    tokio::time::sleep(Duration::from_millis(5)).await;
    let (call, _input) = call(true, 0);
    call.ears.turned_off(before);
    let ends = call.app.until_early(&call.first);
    assert!(tokio::time::timeout(Duration::from_millis(50), ends).await.is_err(), "it was on again when they were asked for");
    call.ears.turned_off(Instant::now());
    // Nobody was listening when it came.
    tokio::time::timeout(SOON, call.app.until_early(&call.first)).await.expect("at once");
}

#[tokio::test]
async fn plain_captions_never_hear_of_it() {
    let (call, _input) = call(false, 0);
    let handing = tokio::spawn(hand_over(call.app.clone(), call.first.clone(), QUICK, false));
    call.ears.turned_off(Instant::now());
    tokio::time::sleep(Duration::from_millis(100)).await;
    assert_eq!(call.app.asked.load(Ordering::SeqCst), 0);
    assert!(!handing.is_finished());
    handing.abort();
}
