//! Openings of the computer's sound that are waited for only so long. macOS comes back from one when it likes: while a question of
//! it stands on the screen, or when its sound service hangs, it does not come back at all. Until 27 December 2026 the whole start of
//! a recording stood still with it, and nobody was told.
//!
//! Each opening runs on a thread of its own ([`Opening`]) and touches no recording: only what is taken gets one. What comes too late
//! can still be taken, and is closed when nobody wants it any more. While one hangs, no other one is put on top of it ([`Openings`]).
//! [`Door`] decides what is recorded meanwhile: the microphone alone, and both sides as soon as the computer answers.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::Sender;
use std::sync::{Arc, Condvar, Mutex, MutexGuard};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

use super::devices::Route;
use super::platform::{Streams, open_keeping_mic};
use super::types::{AudioChunk, CaptureError, NOT_YET};

/// So long an opening is waited for. Usual ones take less than a second, a headset up to three.
pub const OPENS_WITHIN: Duration = Duration::from_secs(5);
/// So long the devices have to close when a recording stops. After that it is finished without them.
pub const CLOSES_WITHIN: Duration = Duration::from_millis(1_500);
/// How often whoever waits looks whether that is still wanted.
pub(super) const LOOK_EVERY: Duration = Duration::from_millis(50);

enum Slot<S, E> {
    /// It is not there yet.
    Waiting,
    Came(Result<S, E>, Instant),
    /// It was taken, or nobody wants it any more.
    Done,
}

struct Shared<S, E> {
    slot: Mutex<Slot<S, E>>,
    came: Condvar,
}

impl<S, E> Shared<S, E> {
    fn lock(&self) -> MutexGuard<'_, Slot<S, E>> {
        self.slot.lock().unwrap_or_else(|p| p.into_inner())
    }
}

/// One opening under way. Dropped, what it opened is closed: at once when it has come, else when it comes.
pub struct Opening<S, E> {
    shared: Arc<Shared<S, E>>,
    close: fn(S),
}

impl<S: Send + 'static, E: Send + 'static> Opening<S, E> {
    /// Runs `open` on a thread of its own. It is given a question it may ask before it starts anything: whether anybody still wants it.
    pub fn begin(open: impl FnOnce(&dyn Fn() -> bool) -> Result<S, E> + Send + 'static, close: fn(S)) -> std::io::Result<Self> {
        let shared = Arc::new(Shared { slot: Mutex::new(Slot::Waiting), came: Condvar::new() });
        let opening = shared.clone();
        std::thread::Builder::new().name("el-audio-opening".into()).spawn(move || {
            let result = open(&|| !matches!(*opening.lock(), Slot::Done));
            let mut slot = opening.lock();
            if matches!(*slot, Slot::Waiting) {
                *slot = Slot::Came(result, Instant::now());
                opening.came.notify_all();
                return;
            }
            drop(slot);
            if let Ok(stream) = result {
                close(stream);
            }
        })?;
        Ok(Self { shared, close })
    }
}

impl<S, E> Opening<S, E> {
    /// What came, once, waited for up to `within` and only while `goes_on`.
    pub fn wait(&mut self, within: Duration, goes_on: &dyn Fn() -> bool) -> Option<Result<S, E>> {
        let until = Instant::now() + within;
        loop {
            let left = until.saturating_duration_since(Instant::now());
            if self.has_come() || left.is_zero() || !goes_on() {
                return self.take();
            }
            drop(self.shared.came.wait_timeout_while(self.shared.lock(), left.min(LOOK_EVERY), |slot| matches!(slot, Slot::Waiting)));
        }
    }

    pub fn has_come(&self) -> bool {
        matches!(*self.shared.lock(), Slot::Came(..))
    }

    /// It has come, and it could not open.
    fn has_failed(&self) -> bool {
        matches!(*self.shared.lock(), Slot::Came(Err(_), _))
    }

    /// It has come, and its sound has begun.
    fn has_begun(&self, delivers: fn(&S) -> bool) -> bool {
        matches!(&*self.shared.lock(), Slot::Came(Ok(stream), _) if delivers(stream))
    }

    /// It came so long ago.
    fn came_before(&self, long: Duration) -> bool {
        matches!(&*self.shared.lock(), Slot::Came(_, at) if at.elapsed() >= long)
    }

    fn take(&mut self) -> Option<Result<S, E>> {
        let mut slot = self.shared.lock();
        if !matches!(*slot, Slot::Came(..)) {
            return None;
        }
        match std::mem::replace(&mut *slot, Slot::Done) {
            Slot::Came(result, _) => Some(result),
            _ => None,
        }
    }
}

impl<S, E> Drop for Opening<S, E> {
    fn drop(&mut self) {
        // Closed outside of the lock: that takes a moment too.
        let left = std::mem::replace(&mut *self.shared.lock(), Slot::Done);
        if let Slot::Came(Ok(stream), _) = left {
            (self.close)(stream);
        }
    }
}

/// The openings of the whole app that are under way, whoever asked for them: a recording, the look at a permission, a listener.
#[derive(Default)]
pub struct Openings(Mutex<Listed>);

#[derive(Default)]
struct Listed {
    count: u64,
    /// Its number, whether it is one with the computer's sound, and since when.
    now: Vec<(u64, bool, Instant)>,
}

pub static OPENINGS: Openings = Openings(Mutex::new(Listed { count: 0, now: Vec::new() }));

/// Lives as long as one opening.
pub struct UnderWay {
    openings: &'static Openings,
    number: u64,
}

impl Openings {
    fn lock(&self) -> MutexGuard<'_, Listed> {
        self.0.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// One begins now, with the computer's sound or for the microphone alone.
    pub fn begins(&'static self, with_tap: bool) -> UnderWay {
        let mut all = self.lock();
        all.count += 1;
        let number = all.count;
        all.now.push((number, with_tap, Instant::now()));
        UnderWay { openings: self, number }
    }

    /// Whether one of this kind is under way for `after` already: another one would only wait behind it.
    pub fn hangs(&self, with_tap: bool, after: Duration) -> bool {
        self.lock().now.iter().any(|(_, tap, since)| *tap == with_tap && since.elapsed() >= after)
    }
}

impl Drop for UnderWay {
    fn drop(&mut self) {
        self.openings.lock().now.retain(|(number, ..)| *number != self.number);
    }
}

/// What one opening is to open.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Asked {
    pub route: Route,
    pub streams: Streams,
    pub with_tap: bool,
    /// After a stop of the system's sound (`sound_stops`).
    pub quickly: bool,
}

type Open<S> = dyn Fn(&Asked, &dyn Fn() -> bool) -> Result<S, CaptureError> + Send + Sync;

/// What a look at the late openings found.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Came {
    Nothing,
    /// A stream is there: the next [`Door::open`] on the same devices hands it over at once.
    Stream,
    /// The computer has answered, and its sound could not open: the reason.
    Failed(String),
}

/// Opens the streams of one recording, each for so long only.
pub struct Door<S: Send + 'static> {
    open: Arc<Open<S>>,
    close: fn(S),
    /// Whether the first sound of a stream is there.
    delivers: fn(&S) -> bool,
    /// So long a stream that came late may take for its first sound. The microphone records on meanwhile.
    sounds_within: Duration,
    openings: &'static Openings,
    within: Duration,
    /// The computer's sound was refused: the first opening does not ask for it again while it waits for the microphone.
    refused: bool,
    /// What was not there in time: the microphone alone, and with the computer's sound.
    coming: [Option<(Asked, Opening<S, CaptureError>)>; 2],
    /// The microphone records alone, only because the computer's sound was not there in time.
    owes: Option<Streams>,
    /// What says how long ago the person answered.
    clock: Arc<dyn Fn() -> Instant + Send + Sync>,
}

impl<S: Send + 'static> Door<S> {
    pub fn new(open: impl Fn(&Asked, &dyn Fn() -> bool) -> Result<S, CaptureError> + Send + Sync + 'static, close: fn(S), delivers: fn(&S) -> bool, openings: &'static Openings, within: Duration) -> Self {
        Self { open: Arc::new(open), close, delivers, sounds_within: super::devices::FIRST_PACKET_WITHIN, openings, within, refused: false, coming: [None, None], owes: None, clock: Arc::new(Instant::now) }
    }

    /// The same with another time for the first sound of a stream that came late.
    #[cfg(test)]
    pub fn sounds_within(self, sounds_within: Duration) -> Self {
        Self { sounds_within, ..self }
    }

    /// The same with a clock that the test moves.
    #[cfg(test)]
    pub fn clock(self, clock: impl Fn() -> Instant + Send + Sync + 'static) -> Self {
        Self { clock: Arc::new(clock), ..self }
    }

    pub fn owes_the_other_side(&self) -> bool {
        self.owes.is_some()
    }

    /// Opens a stream on `route`: with the computer's sound, else for a call without it, and why. That is [`NOT_YET`] when the
    /// computer has not answered; [`Door::came`] tells when it has.
    pub fn open(&mut self, route: &Route, streams: Streams, quickly: bool, goes_on: &dyn Fn() -> bool) -> Result<(S, Option<String>), CaptureError> {
        self.owes = None;
        let opened = open_keeping_mic(streams, |with_tap| {
            let streams = if with_tap { streams } else { Streams { mic: true, system: false } };
            self.one(Asked { route: route.clone(), streams, with_tap, quickly }, goes_on)
        })?;
        if opened.1.as_deref() == Some(NOT_YET) {
            self.owes = Some(streams);
        } else {
            self.coming = [None, None];
        }
        Ok(opened)
    }

    fn one(&mut self, asked: Asked, goes_on: &dyn Fn() -> bool) -> Result<S, CaptureError> {
        let slot = usize::from(asked.with_tap);
        if self.coming[slot].as_ref().is_some_and(|(coming, _)| coming.route != asked.route || coming.streams != asked.streams) {
            self.coming[slot] = None;
        }
        // One that was waited for before is taken when it is there, and not waited for again.
        let mut within = Duration::ZERO;
        if self.coming[slot].is_none() {
            if self.hangs(asked.with_tap) {
                return Err(CaptureError::NoAnswer);
            }
            self.begin(asked)?;
            within = self.within;
        }
        let came = self.coming[slot].as_mut().and_then(|(_, opening)| opening.wait(within, goes_on));
        if let Some(result) = &came {
            self.coming[slot] = None;
            if slot == 1 {
                self.refused = result.is_err();
            }
        }
        came.unwrap_or(Err(CaptureError::NoAnswer))
    }

    fn begin(&mut self, asked: Asked) -> Result<(), CaptureError> {
        let (open, openings, what) = (self.open.clone(), self.openings, asked.clone());
        let opening = Opening::begin(move |wanted| {
            let _under_way = openings.begins(what.with_tap);
            open(&what, wanted)
        }, self.close);
        let slot = usize::from(asked.with_tap);
        self.coming[slot] = Some((asked, opening.map_err(|e| CaptureError::Device(e.to_string()))?));
        Ok(())
    }

    fn hangs(&self, with_tap: bool) -> bool {
        self.openings.hangs(with_tap, self.within * 4 / 5)
    }

    fn has_come(&self) -> bool {
        self.coming.iter().flatten().any(|(_, opening)| opening.has_come())
    }

    /// The first opening of a recording: its error is the recording's. While the computer asks a question of our own app (`asks`)
    /// the person has all the time to read it: what they allow records without another press. From the look that finds it answered the
    /// computer has the whole limit once more, however long a look takes, and also when the answer came during the first wait. When it
    /// opens nothing and the devices changed meanwhile (`want`: those of now), it opens on the new ones, once. Handed over with the
    /// devices it opened on.
    pub fn open_first(&mut self, want: &dyn Fn() -> Route, streams: Streams, asks: &dyn Fn() -> bool, goes_on: &dyn Fn() -> bool) -> Result<(Route, (S, Option<String>)), CaptureError> {
        let (mut route, mut has_moved) = (want(), false);
        let (mut is_open, mut answered_at) = (asks(), None);
        loop {
            let error = match self.open(&route, streams, false, goes_on) {
                Ok(opened) => return Ok((route, opened)),
                Err(error) => error,
            };
            loop {
                let was_open = std::mem::replace(&mut is_open, asks());
                if was_open && !is_open {
                    answered_at = Some((self.clock)());
                }
                let is_waited_for = matches!(error, CaptureError::NoAnswer) || self.coming.iter().any(Option::is_some);
                if !goes_on() {
                    return Err(error);
                }
                if !is_waited_for {
                    let now = want();
                    if has_moved || now == route {
                        return Err(error);
                    }
                    // What the devices of before answered says nothing about these.
                    (route, has_moved, self.refused) = (now, true, false);
                    break;
                }
                // What has come goes before any limit. An opening of another part of the app may have been in the way, too.
                let was_in_the_way = !self.refused && self.coming[usize::from(streams.system)].is_none();
                if self.has_come() || ((is_open || answered_at.is_some()) && was_in_the_way && !self.hangs(streams.system)) {
                    break;
                }
                if !is_open && answered_at.is_none_or(|at| (self.clock)().saturating_duration_since(at) >= self.within) {
                    return Err(error);
                }
                std::thread::sleep(LOOK_EVERY.min(self.within / 5));
            }
        }
    }

    /// One look, some times a second: whether what was not there in time has come. `want`: the devices of now.
    pub fn came(&mut self, want: impl FnOnce() -> Route) -> Came {
        let Some(streams) = self.owes else {
            // Nothing records at all then.
            return if self.has_come() { Came::Stream } else { Came::Nothing };
        };
        match &self.coming[1] {
            // Another opening hung before it. It opens now, beside the microphone.
            None if !self.hangs(true) => {
                if let Err(error) = self.begin(Asked { route: want(), streams, with_tap: true, quickly: false }) {
                    self.owes = None;
                    return Came::Failed(error.to_string());
                }
                Came::Nothing
            }
            Some((asked, opening)) if opening.has_come() => {
                if opening.has_failed() {
                    self.owes = None;
                    let failed = self.coming[1].take().and_then(|(_, mut opening)| opening.take());
                    return match failed {
                        Some(Err(error)) => Came::Failed(error.to_string()),
                        _ => Came::Nothing,
                    };
                }
                if asked.route != want() {
                    // The devices changed meanwhile: it closes, and one on the new devices opens with the next look.
                    self.coming[1] = None;
                    return Came::Nothing;
                }
                if opening.has_begun(self.delivers) {
                    return Came::Stream;
                }
                if !opening.came_before(self.sounds_within) {
                    return Came::Nothing;
                }
                // It opened and brings nothing. The microphone, which records, never makes room for that. Closing it may take a while too.
                self.owes = None;
                let silent = self.coming[1].take();
                let _ = std::thread::Builder::new().name("el-audio-close".into()).spawn(move || drop(silent));
                Came::Failed(super::platform::TAP_GAVE_NOTHING.to_owned())
            }
            _ => Came::Nothing,
        }
    }
}

/// The way of one opened device to the recorder. The recorder outlives a pause, and a driver may come back long after its stop was over:
/// what it brings then is sound of the pause, by the clock of the pause, and reaches nobody.
#[derive(Clone)]
pub struct WayIn {
    tx: Sender<AudioChunk>,
    over: Arc<AtomicBool>,
}

impl WayIn {
    pub fn new(tx: Sender<AudioChunk>) -> Self {
        Self { tx, over: Arc::default() }
    }

    /// False: nobody takes it any more.
    pub fn send(&self, chunk: AudioChunk) -> bool {
        !self.over.load(Ordering::SeqCst) && self.tx.send(chunk).is_ok()
    }

    /// Its stop is over.
    pub fn close(&self) {
        self.over.store(true, Ordering::SeqCst);
    }
}

/// Waits for `threads` up to `within`. One that hangs is left behind: it ends by itself when its device comes back.
pub fn ends_within(threads: impl IntoIterator<Item = JoinHandle<()>>, within: Duration) {
    let until = Instant::now() + within;
    for thread in threads {
        while !thread.is_finished() && Instant::now() < until {
            std::thread::sleep(Duration::from_millis(2));
        }
        if thread.is_finished() {
            let _ = thread.join();
        } else {
            eprintln!("[echoledger] capture: a device did not close within {} ms; the recording is finished without it", within.as_millis());
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::atomic::AtomicU32;
    use std::sync::mpsc::{Receiver, channel};

    const SHORT: Duration = Duration::from_millis(30);
    const LONG: Duration = Duration::from_secs(60);
    const BOTH: Streams = Streams { mic: true, system: true };
    /// How long the pretend devices are waited for.
    const WITHIN: Duration = Duration::from_millis(90);

    /// A clock that only the test moves: how fast the computer is that runs the test changes nothing.
    #[derive(Clone)]
    struct Hand(Instant, Arc<AtomicU32>);

    impl Hand {
        fn new() -> Self {
            Self(Instant::now(), Arc::default())
        }

        fn forward(&self, by: Duration) {
            self.1.fetch_add(by.as_millis() as u32, Ordering::SeqCst);
        }

        fn reads(&self) -> Instant {
            self.0 + Duration::from_millis(self.1.load(Ordering::SeqCst).into())
        }
    }

    /// A pretend stream that counts how many of its kind were closed.
    struct Stream(&'static AtomicU32);
    fn close(stream: Stream) {
        stream.0.fetch_add(1, Ordering::SeqCst);
    }
    fn closed() -> &'static AtomicU32 {
        Box::leak(Box::default())
    }
    fn always() -> bool {
        true
    }

    type Told = (Sender<Result<(), &'static str>>, Receiver<bool>, Opening<Stream, &'static str>);

    /// An opening that waits until the sender says what comes of it, and says whether it was wanted then.
    fn held(closed: &'static AtomicU32) -> Told {
        let ((go, waits), (says, wanted)) = (channel(), channel());
        let opening = Opening::begin(move |is_wanted| {
            let result: Result<(), &'static str> = waits.recv().unwrap();
            says.send(is_wanted()).unwrap();
            result.map(|()| Stream(closed))
        }, close).unwrap();
        (go, wanted, opening)
    }

    fn soon(is: impl Fn() -> bool) -> bool {
        let since = Instant::now();
        while since.elapsed() < Duration::from_secs(10) {
            if is() {
                return true;
            }
            std::thread::sleep(Duration::from_millis(2));
        }
        false
    }

    #[test]
    fn what_opens_in_time_is_there_at_once_and_stays_open() {
        let closed = closed();
        let since = Instant::now();
        let mut opening = Opening::begin(|wanted| if wanted() { Ok::<_, &str>(Stream(closed)) } else { Err("nobody wants it") }, close).unwrap();
        assert!(matches!(opening.wait(LONG, &always), Some(Ok(_))));
        let mut refused = Opening::begin(|_| Err::<Stream, _>("no device"), close).unwrap();
        assert!(matches!(refused.wait(LONG, &always), Some(Err("no device"))));
        assert!(since.elapsed() < Duration::from_secs(30), "nobody waits for the limit");
        drop((opening, refused));
        assert_eq!(closed.load(Ordering::SeqCst), 0, "who took it closes it");
    }

    #[test]
    fn what_comes_late_can_still_be_taken_once() {
        for result in [Ok(()), Err("told no")] {
            let closed = closed();
            let (go, wanted, mut late) = held(closed);
            assert!(late.wait(SHORT, &always).is_none() && !late.has_come());
            go.send(result).unwrap();
            assert!(wanted.recv().unwrap(), "somebody waits for it");
            assert!(soon(|| late.has_come()));
            assert_eq!(late.has_failed(), result.is_err());
            assert_eq!(late.wait(Duration::ZERO, &always).unwrap().map(|_| ()), result);
            assert!(!late.has_come() && late.wait(Duration::ZERO, &always).is_none(), "once");
            drop(late);
            assert_eq!(closed.load(Ordering::SeqCst), 0, "who took it closes it");
        }
    }

    #[test]
    fn what_nobody_wants_any_more_is_closed_whenever_it_comes() {
        // The recording ended first.
        let closed_later = closed();
        let (go, wanted, late) = held(closed_later);
        drop(late);
        go.send(Ok(())).unwrap();
        assert!(!wanted.recv().unwrap(), "it may stop before it starts a device");
        assert!(soon(|| closed_later.load(Ordering::SeqCst) == 1));
        // It came, and nobody looked before the recording ended.
        let closed_now = closed();
        let (go, _wanted, late) = held(closed_now);
        go.send(Ok(())).unwrap();
        assert!(soon(|| late.has_come()));
        assert_eq!(closed_now.load(Ordering::SeqCst), 0);
        drop(late);
        assert_eq!(closed_now.load(Ordering::SeqCst), 1);
    }

    #[test]
    fn who_does_not_want_to_wait_any_more_goes_at_once() {
        let (_go, _wanted, mut late) = held(closed());
        let since = Instant::now();
        assert!(late.wait(LONG, &|| since.elapsed() < SHORT).is_none());
        assert!(since.elapsed() < Duration::from_secs(5));
    }

    #[test]
    fn whoever_is_first_no_stream_is_left_open_or_closed_two_times() {
        for round in 0..400_u32 {
            let closed = closed();
            let mut opening = Opening::begin(move |_| {
                std::thread::sleep(Duration::from_micros(u64::from(round % 20) * 10));
                Ok::<_, &str>(Stream(closed))
            }, close).unwrap();
            std::thread::sleep(Duration::from_micros(u64::from(round % 7) * 25));
            let kept = opening.wait(Duration::ZERO, &always).and_then(Result::ok);
            drop(opening);
            match kept {
                Some(_) => assert_eq!(closed.load(Ordering::SeqCst), 0, "round {round}: it is in use"),
                None => assert!(soon(|| closed.load(Ordering::SeqCst) == 1), "round {round}: left open"),
            }
        }
    }

    #[test]
    fn one_that_hangs_is_known_to_the_whole_app_until_it_comes_back() {
        let openings: &'static Openings = Box::leak(Box::<Openings>::default());
        let first = openings.begins(true);
        assert!(!openings.hangs(true, LONG), "a slow one is under way");
        assert!(openings.hangs(true, Duration::ZERO));
        assert!(!openings.hangs(false, Duration::ZERO), "the microphone alone may still open");
        let second = openings.begins(true);
        drop(first);
        assert!(openings.hangs(true, Duration::ZERO), "the other one still does");
        drop(second);
        assert!(!openings.hangs(true, Duration::ZERO));
    }

    /// What a pretend device does with the next opening of its kind.
    #[derive(Clone, Copy, Debug, PartialEq)]
    enum Does {
        Opens,
        Fails,
        /// Until the test says how it ends.
        Hangs,
    }

    #[derive(Default)]
    struct Devices {
        /// What each kind does: the microphone alone, and with the computer's sound.
        does: Mutex<[Option<Does>; 2]>,
        began: Mutex<Vec<(bool, Option<String>)>>,
        closed: Mutex<Vec<u32>>,
        /// Nothing opens on this output any more.
        gone: Mutex<Option<String>>,
    }

    struct Pretend {
        number: u32,
        with_tap: bool,
        devices: &'static Devices,
    }

    fn close_pretend(stream: Pretend) {
        stream.devices.closed.lock().unwrap().push(stream.number);
    }

    impl Devices {
        fn new(mic: Does, tap: Does) -> &'static Self {
            Box::leak(Box::new(Self { does: Mutex::new([Some(mic), Some(tap)]), ..Self::default() }))
        }

        fn now(&self, with_tap: bool, does: Does) {
            self.does.lock().unwrap()[usize::from(with_tap)] = Some(does);
        }

        fn both_open(&self) {
            self.now(true, Does::Opens);
            self.now(false, Does::Opens);
        }

        fn began(&self, with_tap: bool) -> usize {
            self.began.lock().unwrap().iter().filter(|(tap, _)| *tap == with_tap).count()
        }

        fn door(&'static self) -> Door<Pretend> {
            self.door_of(Box::leak(Box::<Openings>::default()))
        }

        fn door_by(&'static self, clock: &Hand) -> Door<Pretend> {
            let clock = clock.clone();
            self.door().clock(move || clock.reads())
        }

        fn door_of(&'static self, openings: &'static Openings) -> Door<Pretend> {
            Door::new(move |asked, _| {
                let number = {
                    let mut began = self.began.lock().unwrap();
                    began.push((asked.with_tap, asked.route.output.clone()));
                    began.len() as u32
                };
                loop {
                    let does = self.does.lock().unwrap()[usize::from(asked.with_tap)];
                    match does {
                        Some(Does::Opens) if asked.route.output == *self.gone.lock().unwrap() => return Err(CaptureError::Device("gone".into())),
                        Some(Does::Opens) => return Ok(Pretend { number, with_tap: asked.with_tap, devices: self }),
                        Some(Does::Fails) => return Err(CaptureError::Permission("told no".into())),
                        _ => std::thread::sleep(Duration::from_millis(1)),
                    }
                }
            }, close_pretend, |_| true, openings, WITHIN)
        }
    }

    /// A question of our own app that is answered in this look. From each look to the next goes far more than the limit, also up to the
    /// one that finds the answer: a slow Mac. After that the clock stands still.
    fn answered_in_look<'a>(answer: u32, clock: &'a Hand, then: impl Fn() + 'a) -> impl Fn() -> bool + 'a {
        let looks = AtomicU32::new(0);
        move || {
            let look = looks.fetch_add(1, Ordering::SeqCst) + 1;
            if look <= answer {
                clock.forward(WITHIN * 10);
            }
            if look == answer {
                then();
            }
            look < answer
        }
    }

    fn on(output: &str) -> Route {
        Route { mic: Some("mic".into()), output: Some(output.into()) }
    }

    /// Looks until something came.
    fn came(door: &mut Door<Pretend>, output: &str) -> Came {
        for _ in 0..5_000 {
            match door.came(|| on(output)) {
                Came::Nothing => std::thread::sleep(Duration::from_millis(2)),
                came => return came,
            }
        }
        Came::Nothing
    }

    fn told<S>(opened: &Result<(S, Option<String>), CaptureError>) -> Option<&str> {
        opened.as_ref().ok().and_then(|(_, why)| why.as_deref())
    }

    #[test]
    fn a_healthy_opening_is_as_before() {
        let devices = Devices::new(Does::Opens, Does::Opens);
        let mut door = devices.door();
        let (stream, why) = door.open(&on("speaker"), BOTH, false, &always).unwrap();
        assert!(stream.with_tap && why.is_none() && !door.owes_the_other_side());
        assert_eq!((devices.began(true), devices.began(false)), (1, 0));
        assert_eq!(door.came(|| panic!("nothing is waited for")), Came::Nothing);
        // A tap that is refused leaves the microphone, with the reason, and is not asked for again by itself.
        devices.now(true, Does::Fails);
        let opened = door.open(&on("speaker"), BOTH, false, &always);
        assert_eq!(told(&opened), Some("permission denied for told no"));
        assert!(!door.owes_the_other_side() && !opened.unwrap().0.with_tap);
        assert_eq!(door.came(|| panic!("nothing is waited for")), Came::Nothing);
    }

    #[test]
    fn a_computer_that_does_not_answer_leaves_the_microphone_and_both_sides_come_when_it_does() {
        let devices = Devices::new(Does::Opens, Does::Hangs);
        let mut door = devices.door();
        let opened = door.open(&on("speaker"), BOTH, false, &always);
        assert_eq!(told(&opened), Some(NOT_YET));
        assert!(door.owes_the_other_side());
        // However long it takes, and however often the microphone opens anew, no second one is put on top.
        for _ in 0..20 {
            assert_eq!(door.came(|| on("speaker")), Came::Nothing);
            assert_eq!(told(&door.open(&on("speaker"), BOTH, true, &always)), Some(NOT_YET));
        }
        assert_eq!(devices.began(true), 1);
        devices.now(true, Does::Opens);
        assert_eq!(came(&mut door, "speaker"), Came::Stream);
        let (stream, why) = door.open(&on("speaker"), BOTH, false, &always).unwrap();
        assert!(stream.with_tap && why.is_none() && !door.owes_the_other_side());
        assert_eq!(devices.began(true), 1, "the one that came is used");
        assert!(!devices.closed.lock().unwrap().contains(&stream.number));
    }

    #[test]
    fn an_answer_that_is_a_no_is_told_and_the_microphone_goes_on() {
        let devices = Devices::new(Does::Opens, Does::Hangs);
        let mut door = devices.door();
        door.open(&on("speaker"), BOTH, false, &always).ok().unwrap();
        devices.now(true, Does::Fails);
        assert_eq!(came(&mut door, "speaker"), Came::Failed("permission denied for told no".into()));
        assert!(!door.owes_the_other_side());
        assert_eq!(door.came(|| on("speaker")), Came::Nothing, "told once");
        assert_eq!(devices.began(true), 1, "and not asked again");
    }

    #[test]
    fn what_comes_for_devices_that_changed_meanwhile_is_closed_and_the_new_ones_open() {
        let devices = Devices::new(Does::Opens, Does::Hangs);
        let mut door = devices.door();
        door.open(&on("speaker"), BOTH, false, &always).ok().unwrap();
        // The recording has moved already: the old one is not wanted any more, and it still hangs.
        assert_eq!(told(&door.open(&on("headset"), BOTH, false, &always)), Some(NOT_YET));
        assert_eq!(devices.began(true), 1, "no second one on top");
        devices.now(true, Does::Opens);
        assert_eq!(came(&mut door, "headset"), Came::Stream);
        assert_eq!(devices.closed.lock().unwrap().first(), Some(&1), "the old one closed");
        assert!(door.open(&on("headset"), BOTH, false, &always).unwrap().0.with_tap);
        // The devices change in the moment it comes, before the recording has moved.
        let devices = Devices::new(Does::Opens, Does::Hangs);
        let mut door = devices.door();
        door.open(&on("speaker"), BOTH, false, &always).ok().unwrap();
        devices.now(true, Does::Opens);
        assert_eq!(came(&mut door, "headset"), Came::Stream);
        assert_eq!(devices.began.lock().unwrap().last(), Some(&(true, Some("headset".into()))));
        // It comes in the moment in which the recording moves, and nobody has looked since: the one on the old devices is not taken.
        let devices = Devices::new(Does::Opens, Does::Hangs);
        let mut door = devices.door();
        door.open(&on("speaker"), BOTH, false, &always).ok().unwrap();
        devices.now(true, Does::Opens);
        assert!(soon(|| door.has_come()));
        let (stream, _) = door.open(&on("headset"), BOTH, false, &always).unwrap();
        assert_eq!(devices.began.lock().unwrap()[stream.number as usize - 1], (true, Some("headset".into())));
        assert_eq!(*devices.closed.lock().unwrap(), [1], "the old one closed");
    }

    #[test]
    fn a_recording_that_ends_first_closes_what_comes_later() {
        let devices = Devices::new(Does::Opens, Does::Hangs);
        let mut door = devices.door();
        door.open(&on("speaker"), BOTH, false, &always).ok().unwrap();
        drop(door);
        devices.now(true, Does::Opens);
        assert!(soon(|| *devices.closed.lock().unwrap() == [1]));
    }

    #[test]
    fn the_next_recording_puts_nothing_on_top_and_gets_the_other_side_too() {
        let openings: &'static Openings = Box::leak(Box::<Openings>::default());
        let devices = Devices::new(Does::Opens, Does::Hangs);
        let mut first = devices.door_of(openings);
        first.open(&on("speaker"), BOTH, false, &always).ok().unwrap();
        drop(first);
        let mut second = devices.door_of(openings);
        let since = Instant::now();
        assert_eq!(told(&second.open(&on("speaker"), BOTH, false, &always)), Some(NOT_YET));
        assert!(since.elapsed() < Duration::from_secs(5));
        assert_eq!(devices.began(true), 1);
        devices.now(true, Does::Opens);
        assert_eq!(came(&mut second, "speaker"), Came::Stream);
        assert_eq!(devices.closed.lock().unwrap().first(), Some(&1), "never the stream of the recording before");
        assert!(second.open(&on("speaker"), BOTH, false, &always).unwrap().0.with_tap);
    }

    #[test]
    fn when_nothing_opens_the_recording_is_told_so_after_the_limit() {
        let devices = Devices::new(Does::Hangs, Does::Hangs);
        let mut door = devices.door();
        let since = Instant::now();
        let refused = door.open_first(&|| on("speaker"), BOTH, &|| false, &always).err();
        assert!(matches!(refused, Some(CaptureError::NoAnswer)) && since.elapsed() < Duration::from_secs(5));
        assert_eq!(CaptureError::NoAnswer.to_string(), NOT_YET);
        // A device that says no is told at once, also while a question is open.
        let devices = Devices::new(Does::Fails, Does::Fails);
        assert!(matches!(devices.door().open_first(&|| on("speaker"), BOTH, &always, &always).err(), Some(CaptureError::Permission(_))));
    }

    #[test]
    fn while_our_own_question_is_open_the_person_has_all_the_time_and_presses_nothing_again() {
        let (devices, clock) = (Devices::new(Does::Hangs, Does::Hangs), Hand::new());
        let opened = devices.door_by(&clock).open_first(&|| on("speaker"), BOTH, &answered_in_look(12, &clock, || devices.both_open()), &always);
        let (_, (stream, why)) = opened.ok().unwrap();
        assert!(stream.with_tap && why.is_none(), "both sides");
        assert_eq!((devices.began(true), devices.began(false)), (1, 1), "each asked for once");
        assert!(soon(|| devices.closed.lock().unwrap().len() == 1), "the microphone alone is not needed any more");
        // The recording is given up while the question stands.
        let devices = Devices::new(Does::Hangs, Does::Hangs);
        let since = Instant::now();
        assert!(devices.door().open_first(&|| on("speaker"), BOTH, &always, &|| since.elapsed() < SHORT * 6).is_err());
        assert!(since.elapsed() < Duration::from_secs(5));
    }

    #[test]
    fn from_the_answer_on_the_computer_has_the_whole_limit_also_when_it_came_during_the_first_wait() {
        // Look 1 is before anything opens. The answer comes in the first wait, and the devices need three more looks.
        let (devices, clock, looks) = (Devices::new(Does::Hangs, Does::Hangs), Hand::new(), AtomicU32::new(0));
        let opened = devices.door_by(&clock).open_first(&|| on("speaker"), BOTH, &|| {
            let look = looks.fetch_add(1, Ordering::SeqCst) + 1;
            if look == 5 {
                devices.both_open();
            }
            look == 1
        }, &always);
        assert!(opened.expect("a yes in the first seconds counts like a later one").1.0.with_tap);
        // Nothing comes after the answer: told when the limit is over, not before and not later.
        let (devices, clock, answered) = (Devices::new(Does::Hangs, Does::Hangs), Hand::new(), Mutex::new(None));
        let question = answered_in_look(4, &clock, || *answered.lock().unwrap() = Some(clock.reads()));
        let opened = devices.door_by(&clock).open_first(&|| on("speaker"), BOTH, &|| {
            if answered.lock().unwrap().is_some() {
                clock.forward(WITHIN / 10);
            }
            question()
        }, &always);
        assert!(matches!(opened.err(), Some(CaptureError::NoAnswer)));
        assert_eq!(clock.reads() - answered.lock().unwrap().unwrap(), WITHIN);
    }

    #[test]
    fn devices_that_change_while_the_first_question_stands_are_the_ones_that_record_after_the_yes() {
        // The headset is taken off while the question stands; then the person says yes.
        let answered = |now: &'static str| {
            let devices = Devices::new(Does::Hangs, Does::Hangs);
            let (clock, output) = (Hand::new(), Mutex::new("headset"));
            let opened = devices.door_by(&clock).open_first(&|| on(*output.lock().unwrap()), BOTH, &answered_in_look(12, &clock, || {
                *output.lock().unwrap() = now;
                *devices.gone.lock().unwrap() = Some("headset".into());
                devices.both_open();
            }), &always);
            (devices, opened)
        };
        let (devices, opened) = answered("speaker");
        let (route, (stream, why)) = opened.expect("it records without another press");
        assert!(stream.with_tap && why.is_none() && route == on("speaker"), "both sides, and the watcher knows on which devices");
        assert_eq!(devices.began.lock().unwrap().last(), Some(&(true, Some("speaker".into()))));
        // The same devices, or none that open: the reason is told, and nothing is tried again and again.
        let (devices, opened) = answered("headset");
        assert!(matches!(opened.err(), Some(CaptureError::Device(_))));
        assert_eq!((devices.began(true), devices.began(false)), (1, 1));
        let devices = Devices::new(Does::Fails, Does::Fails);
        let looks = AtomicU32::new(0);
        assert!(devices.door().open_first(&|| on(&looks.fetch_add(1, Ordering::SeqCst).to_string()), BOTH, &always, &always).is_err());
        assert_eq!((devices.began(true), devices.began(false)), (2, 2), "once more, and only once");
    }

    #[test]
    fn a_refused_sound_is_not_asked_for_again_and_again_while_the_microphone_waits_for_its_answer() {
        let (devices, clock) = (Devices::new(Does::Hangs, Does::Fails), Hand::new());
        let opened = devices.door_by(&clock).open_first(&|| on("speaker"), BOTH, &answered_in_look(12, &clock, || devices.now(false, Does::Opens)), &always).map(|(_, opened)| opened);
        assert_eq!(told(&opened), Some("permission denied for told no"));
        assert!(!opened.unwrap().0.with_tap);
        assert!(devices.began(true) <= 2 && devices.began(false) == 1, "{} openings of the sound", devices.began(true));
    }

    #[test]
    fn a_first_opening_that_waited_behind_another_part_of_the_app_opens_when_that_is_back() {
        let openings: &'static Openings = Box::leak(Box::<Openings>::default());
        let devices = Devices::new(Does::Hangs, Does::Opens);
        let other = openings.begins(true);
        std::thread::sleep(SHORT);
        let ends = std::thread::spawn(move || {
            std::thread::sleep(SHORT * 5);
            drop(other);
        });
        let (_, (stream, why)) = devices.door_of(openings).open_first(&|| on("speaker"), Streams { mic: false, system: true }, &always, &always).ok().unwrap();
        assert!(stream.with_tap && why.is_none());
        ends.join().unwrap();
    }

    #[test]
    fn a_thread_that_hangs_is_left_behind_and_one_that_ends_is_waited_for() {
        let (go, waits) = channel::<()>();
        let since = Instant::now();
        let done: &'static AtomicU32 = closed();
        let hangs = std::thread::spawn(move || {
            let _ = waits.recv();
        });
        let ends = std::thread::spawn(move || {
            std::thread::sleep(SHORT);
            done.fetch_add(1, Ordering::SeqCst);
        });
        ends_within([ends, hangs], SHORT * 10);
        assert_eq!(done.load(Ordering::SeqCst), 1);
        assert!(since.elapsed() >= SHORT * 9 && since.elapsed() < Duration::from_secs(5));
        drop(go);
    }
}
