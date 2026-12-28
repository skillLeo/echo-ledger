//! Openings of the computer's sound that are waited for only so long. macOS comes back from one when it likes: while a question of
//! it stands on the screen, or when its sound service hangs, it does not come back at all. Until 27 December 2026 the whole start of
//! a recording stood still with it, and nobody was told.
//!
//! Each opening runs on a thread of its own ([`Opening`]) and touches no recording: only what is taken gets one. What comes too late
//! can still be taken, and is closed when nobody wants it any more. While one hangs, no other one is put on top of it ([`Openings`]).
//! [`Door`] decides what is recorded meanwhile: the microphone alone, and both sides as soon as the computer answers.

use std::convert::Infallible;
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
    openings: &'static Openings,
}

impl<S: Send + 'static, E: Send + 'static> Opening<S, E> {
    /// Runs `open` on a thread of its own, listed in `openings` as one of its `kind` until it comes back. It is given a question it may
    /// ask before it starts anything: whether anybody still wants it.
    pub fn begin(openings: &'static Openings, kind: Kind, open: impl FnOnce(&dyn Fn() -> bool) -> Result<S, E> + Send + 'static, close: fn(S)) -> std::io::Result<Self> {
        let shared = Arc::new(Shared { slot: Mutex::new(Slot::Waiting), came: Condvar::new() });
        let (opening, under_way) = (shared.clone(), openings.begins(kind));
        std::thread::Builder::new().name("el-audio-opening".into()).spawn(move || {
            let result = open(&|| !matches!(*opening.lock(), Slot::Done));
            let at = openings.now();
            let mut slot = opening.lock();
            // Whoever sees that it came finds nothing in the way of the next one, and the other way round.
            drop(under_way);
            if matches!(*slot, Slot::Waiting) {
                *slot = Slot::Came(result, at);
                opening.came.notify_all();
                return;
            }
            drop(slot);
            if let Ok(stream) = result {
                close(stream);
            }
        })?;
        Ok(Self { shared, close, openings })
    }
}

impl<S, E> Opening<S, E> {
    /// What came, once, waited for up to `within` and only while `goes_on`.
    pub fn wait(&mut self, within: Duration, goes_on: &dyn Fn() -> bool) -> Option<Result<S, E>> {
        let until = self.openings.now() + within;
        loop {
            let left = until.saturating_duration_since(self.openings.now());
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
        let now = self.openings.now();
        matches!(&*self.shared.lock(), Slot::Came(_, at) if now.saturating_duration_since(*at) >= long)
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

/// What the computer may never come back from, each by itself.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Kind {
    /// An opening of the microphone alone.
    Microphone,
    /// An opening with the computer's sound.
    WithSound,
    /// The question which devices there are now.
    Devices,
    /// The question what this app is allowed to do.
    Allowed,
}

impl From<bool> for Kind {
    fn from(with_tap: bool) -> Self {
        if with_tap { Self::WithSound } else { Self::Microphone }
    }
}

/// The openings of the whole app that are under way, whoever asked for them: a recording, the look at a permission, a listener.
/// And the small questions beside them ([`Question`]).
#[derive(Default)]
pub struct Openings {
    listed: Mutex<Listed>,
    /// Whoever asks what is allowed has this ([`Openings::allowed`]).
    asks: Mutex<()>,
    #[cfg(test)]
    clock: Option<Clock>,
}

/// The time of the tests, given what is under way.
#[cfg(test)]
type Clock = Arc<dyn Fn(&[Kind]) -> Instant + Send + Sync>;

#[derive(Default)]
struct Listed {
    count: u64,
    /// Its number, what it is, and since when.
    now: Vec<(u64, Kind, Instant)>,
}

pub static OPENINGS: Openings = Openings {
    listed: Mutex::new(Listed { count: 0, now: Vec::new() }),
    asks: Mutex::new(()),
    #[cfg(test)]
    clock: None,
};

/// Lives as long as one opening.
pub struct UnderWay {
    openings: &'static Openings,
    number: u64,
}

impl Openings {
    fn lock(&self) -> MutexGuard<'_, Listed> {
        self.listed.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The time that every limit of an opening is measured by.
    fn now(&self) -> Instant {
        #[cfg(test)]
        if let Some(clock) = &self.clock {
            let under_way: Vec<Kind> = self.lock().now.iter().map(|(_, kind, _)| *kind).collect();
            return clock(&under_way);
        }
        Instant::now()
    }

    /// With a clock of the tests.
    #[cfg(test)]
    pub fn by(clock: impl Fn(&[Kind]) -> Instant + Send + Sync + 'static) -> &'static Self {
        Box::leak(Box::new(Self { clock: Some(Arc::new(clock)), ..Self::default() }))
    }

    /// Whether nothing at all is under way.
    #[cfg(test)]
    pub fn are_over(&self) -> bool {
        self.lock().now.is_empty()
    }

    /// One begins now.
    pub fn begins(&'static self, kind: impl Into<Kind>) -> UnderWay {
        let now = self.now();
        let mut all = self.lock();
        all.count += 1;
        let number = all.count;
        all.now.push((number, kind.into(), now));
        UnderWay { openings: self, number }
    }

    /// Whether one of this kind is under way for `after` already: another one would only wait behind it.
    pub fn hangs(&self, kind: impl Into<Kind>, after: Duration) -> bool {
        let (kind, now) = (kind.into(), self.now());
        self.lock().now.iter().any(|(_, of, since)| *of == kind && now.saturating_duration_since(*since) >= after)
    }
}

impl Drop for UnderWay {
    fn drop(&mut self) {
        self.openings.lock().now.retain(|(number, ..)| *number != self.number);
    }
}

/// A small question to the computer beside an opening: which devices there are, what is allowed. The answer is there at once, unless
/// the service behind it hangs. So it is asked on a thread of its own and waited for only so long, as an opening is.
struct Question<T> {
    ask: Arc<dyn Fn() -> T + Send + Sync>,
    kind: Kind,
    openings: &'static Openings,
    within: Duration,
    /// Asked, and not answered yet.
    coming: Option<(Opening<T, Infallible>, Instant)>,
}

impl<T: Send + 'static> Question<T> {
    fn new(kind: Kind, ask: impl Fn() -> T + Send + Sync + 'static, openings: &'static Openings, within: Duration) -> Self {
        Self { ask: Arc::new(ask), kind, openings, within, coming: None }
    }

    /// Asks it now, for an answer that is wanted later. Not while another one of its kind hangs: this one would only hang behind it.
    fn begin(&mut self) {
        if self.coming.is_some() || self.openings.hangs(self.kind, self.within * 4 / 5) {
            return;
        }
        let (ask, since) = (self.ask.clone(), self.openings.now());
        let asked = Opening::begin(self.openings, self.kind, move |_| Ok(ask()), drop);
        self.coming = asked.ok().map(|asked| (asked, since));
    }

    /// The answer; none when it does not come within the limit, or nobody waits for it any more. One that is still to come is waited
    /// for the next time, and not asked for again.
    fn answer(&mut self, goes_on: &dyn Fn() -> bool) -> Option<T> {
        self.begin();
        let (asked, since) = self.coming.as_mut()?;
        let left = self.within.saturating_sub(self.openings.now().saturating_duration_since(*since));
        let answer = asked.wait(left, goes_on)?;
        self.coming = None;
        answer.ok()
    }
}

/// What this app is allowed to do, asked by `ask`: none when the computer does not say it in time. Before a start, for the words after
/// a stop, and again and again while a recording runs.
pub fn allowed<T: Send + 'static>(ask: impl Fn() -> T + Send + Sync + 'static) -> Option<T> {
    OPENINGS.allowed(ask, OPENS_WITHIN)
}

impl Openings {
    /// One after the other: who comes while somebody else asks waits for that one, and when that one hangs he asks nothing more and
    /// has no answer either. So never more than one thread of these waits for a computer that says nothing.
    fn allowed<T: Send + 'static>(&'static self, ask: impl Fn() -> T + Send + Sync + 'static, within: Duration) -> Option<T> {
        let _one = self.asks.lock().unwrap_or_else(|p| p.into_inner());
        Question::new(Kind::Allowed, ask, self, within).answer(&|| true)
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
}

impl<S: Send + 'static> Door<S> {
    pub fn new(open: impl Fn(&Asked, &dyn Fn() -> bool) -> Result<S, CaptureError> + Send + Sync + 'static, close: fn(S), delivers: fn(&S) -> bool, openings: &'static Openings, within: Duration) -> Self {
        Self { open: Arc::new(open), close, delivers, sounds_within: super::devices::FIRST_PACKET_WITHIN, openings, within, refused: false, coming: [None, None], owes: None }
    }

    /// The same with another time for the first sound of a stream that came late.
    #[cfg(test)]
    pub fn sounds_within(self, sounds_within: Duration) -> Self {
        Self { sounds_within, ..self }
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
        let (open, what) = (self.open.clone(), asked.clone());
        let opening = Opening::begin(self.openings, asked.with_tap.into(), move |wanted| open(&what, wanted), self.close);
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
    /// devices it opened on. `want` and `asks` may hang as well ([`Question`]): then the start is over in time all the same.
    pub fn open_first(
        &mut self,
        want: impl Fn() -> Route + Send + Sync + 'static,
        streams: Streams,
        asks: impl Fn() -> bool + Send + Sync + 'static,
        goes_on: &dyn Fn() -> bool,
    ) -> Result<(Route, (S, Option<String>)), CaptureError> {
        let mut want = Question::new(Kind::Devices, want, self.openings, self.within);
        let mut asks = Question::new(Kind::Allowed, asks, self.openings, self.within);
        let mut route = want.answer(goes_on).ok_or(CaptureError::NoAnswer)?;
        // Asked beside the first opening: one that comes at once does not wait for this.
        asks.begin();
        let (mut has_moved, mut is_open, mut answered_at) = (false, None, None);
        loop {
            let error = match self.open(&route, streams, false, goes_on) {
                Ok(opened) => return Ok((route, opened)),
                Err(error) => error,
            };
            let mut is_open_now = is_open.or_else(|| asks.answer(goes_on)).unwrap_or(false);
            loop {
                // Without an answer nobody knows of a question that the person reads: the limit counts from here.
                let was_open = std::mem::replace(&mut is_open_now, asks.answer(goes_on).unwrap_or(false));
                is_open = Some(is_open_now);
                if was_open && !is_open_now {
                    answered_at = Some(self.openings.now());
                }
                let is_waited_for = matches!(error, CaptureError::NoAnswer) || self.coming.iter().any(Option::is_some);
                if !goes_on() {
                    return Err(error);
                }
                if !is_waited_for {
                    let Some(now) = want.answer(goes_on).filter(|now| !has_moved && *now != route) else { return Err(error) };
                    // What the devices of before answered says nothing about these.
                    (route, has_moved, self.refused) = (now, true, false);
                    break;
                }
                // What has come goes before any limit. An opening of another part of the app may have been in the way, too.
                let was_in_the_way = !self.refused && self.coming[usize::from(streams.system)].is_none();
                if self.has_come() || ((is_open_now || answered_at.is_some()) && was_in_the_way && !self.hangs(streams.system)) {
                    break;
                }
                if !is_open_now && answered_at.is_none_or(|at| self.openings.now().saturating_duration_since(at) >= self.within) {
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

/// Waits for `threads` up to `within`, for all of them together. One that hangs is left behind: it ends by itself when its device
/// comes back.
pub fn ends_within(threads: impl IntoIterator<Item = JoinHandle<()>>, within: Duration) {
    end_within(threads, within, Instant::now);
}

/// [`ends_within`] by this clock.
fn end_within(threads: impl IntoIterator<Item = JoinHandle<()>>, within: Duration, now: impl Fn() -> Instant) {
    let until = now() + within;
    for thread in threads {
        while !thread.is_finished() && now() < until {
            std::thread::sleep(Duration::from_millis(2));
        }
        if thread.is_finished() {
            let _ = thread.join();
        } else {
            eprintln!("{}", left_behind(&thread, within));
        }
    }
}

/// What the log says of a thread that did not end in time.
fn left_behind(thread: &JoinHandle<()>, within: Duration) -> String {
    let name = thread.thread().name().unwrap_or("a thread");
    format!("[echoledger] capture: {name} did not end within {} ms; the recording is finished without it", within.as_millis())
}

/// The time of a pretend computer, for the tests: how fast the one is that runs them changes nothing. It stands still while something
/// is on its way that is sure to come, so a limit is over only for what hangs, however long a thread waits for its turn.
#[cfg(test)]
pub struct Time(Mutex<Passed>);

#[cfg(test)]
struct Passed {
    now: Instant,
    /// It goes on by so much as soon as nothing is on its way.
    owed: Duration,
    looked: Instant,
    stands: bool,
}

#[cfg(test)]
impl Default for Time {
    fn default() -> Self {
        let now = Instant::now();
        Self(Mutex::new(Passed { now, owed: Duration::ZERO, looked: now, stands: false }))
    }
}

#[cfg(test)]
impl Time {
    /// `comes`: something is on its way that is sure to come.
    pub fn now(&self, comes: bool) -> Instant {
        let mut time = self.0.lock().unwrap();
        let looked = Instant::now();
        let passed = looked.duration_since(std::mem::replace(&mut time.looked, looked));
        if !comes {
            let owed = std::mem::take(&mut time.owed);
            // Never more than the time between two looks of whoever waits.
            let by_itself = if time.stands { Duration::ZERO } else { passed.min(LOOK_EVERY) };
            time.now += owed + by_itself;
        }
        time.now
    }

    pub fn forward(&self, by: Duration) {
        self.0.lock().unwrap().owed += by;
    }

    /// Everybody who waits has seen how far the test has moved it.
    pub fn is_seen(&self) -> bool {
        self.0.lock().unwrap().owed.is_zero()
    }

    /// From now on only the test moves it.
    pub fn stands(&self, stands: bool) {
        self.0.lock().unwrap().stands = stands;
    }
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use std::sync::atomic::AtomicU32;
    use std::sync::mpsc::{Receiver, channel};

    const SHORT: Duration = Duration::from_millis(30);
    const LONG: Duration = Duration::from_secs(60);
    const BOTH: Streams = Streams { mic: true, system: true };
    /// How long the pretend devices are waited for.
    const WITHIN: Duration = Duration::from_millis(90);
    /// Only so that a test which hangs is red one day: whoever waits for what hangs is never back. No measure of speed, as a computer that
    /// is busy with other things can take minutes.
    pub const AT_LAST: Duration = Duration::from_secs(600);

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
    /// A list of its own, by the usual clock.
    fn list() -> &'static Openings {
        Box::leak(Box::default())
    }

    type Told = (Sender<Result<(), &'static str>>, Receiver<bool>, Opening<Stream, &'static str>);

    /// An opening that waits until the sender says what comes of it, and says whether it was wanted then.
    fn held(closed: &'static AtomicU32) -> Told {
        let ((go, waits), (says, wanted)) = (channel(), channel());
        let opening = Opening::begin(list(), Kind::WithSound, move |is_wanted| {
            let result: Result<(), &'static str> = waits.recv().unwrap();
            says.send(is_wanted()).unwrap();
            result.map(|()| Stream(closed))
        }, close).unwrap();
        (go, wanted, opening)
    }

    fn soon(is: impl Fn() -> bool) -> bool {
        let since = Instant::now();
        while since.elapsed() < AT_LAST {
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
        let mut opening = Opening::begin(list(), Kind::WithSound, |wanted| if wanted() { Ok::<_, &str>(Stream(closed)) } else { Err("nobody wants it") }, close).unwrap();
        assert!(matches!(opening.wait(LONG, &always), Some(Ok(_))));
        let mut refused = Opening::begin(list(), Kind::WithSound, |_| Err::<Stream, _>("no device"), close).unwrap();
        assert!(matches!(refused.wait(LONG, &always), Some(Err("no device"))));
        assert!(since.elapsed() < AT_LAST, "nobody waits for the limit");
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
        assert!(since.elapsed() < AT_LAST);
    }

    #[test]
    fn whoever_is_first_no_stream_is_left_open_or_closed_two_times() {
        for round in 0..400_u32 {
            let closed = closed();
            let mut opening = Opening::begin(list(), Kind::WithSound, move |_| {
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
        let openings = list();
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
        /// So many of each kind came back.
        came_back: [AtomicU32; 2],
        /// The service that is asked hangs ([`Service`]).
        says_nothing: AtomicBool,
        time: Time,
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

        /// The time by which this computer is measured: a limit is over only for what hangs.
        fn openings(&'static self) -> &'static Openings {
            Openings::by(move |under_way| self.time.now(under_way.iter().any(|kind| self.comes(*kind))))
        }

        fn comes(&self, kind: Kind) -> bool {
            match kind {
                Kind::Devices | Kind::Allowed => !self.says_nothing.load(Ordering::SeqCst),
                kind => self.does.lock().unwrap()[usize::from(kind == Kind::WithSound)] != Some(Does::Hangs),
            }
        }

        /// Both have come back when this ends, so whoever waits for the person's answer finds both, on a fast computer and on a slow
        /// one. (When the microphone alone is there first it records, and the other side joins: other tests.)
        fn both_open(&self) {
            self.now(true, Does::Opens);
            self.now(false, Does::Opens);
            assert!(soon(|| [false, true].into_iter().all(|kind| self.came_back[usize::from(kind)].load(Ordering::SeqCst) as usize == self.began(kind))));
            std::thread::sleep(Duration::from_millis(10));
        }

        fn began(&self, with_tap: bool) -> usize {
            self.began.lock().unwrap().iter().filter(|(tap, _)| *tap == with_tap).count()
        }

        fn door(&'static self) -> Door<Pretend> {
            self.door_of(self.openings())
        }

        fn door_of(&'static self, openings: &'static Openings) -> Door<Pretend> {
            Door::new(move |asked, _| {
                let number = {
                    let mut began = self.began.lock().unwrap();
                    began.push((asked.with_tap, asked.route.output.clone()));
                    began.len() as u32
                };
                let came = loop {
                    let does = self.does.lock().unwrap()[usize::from(asked.with_tap)];
                    match does {
                        Some(Does::Opens) if asked.route.output == *self.gone.lock().unwrap() => break Err(CaptureError::Device("gone".into())),
                        Some(Does::Opens) => break Ok(Pretend { number, with_tap: asked.with_tap, devices: self }),
                        Some(Does::Fails) => break Err(CaptureError::Permission("told no".into())),
                        _ => std::thread::sleep(Duration::from_millis(1)),
                    }
                };
                self.came_back[usize::from(asked.with_tap)].fetch_add(1, Ordering::SeqCst);
                came
            }, close_pretend, |_| true, openings, WITHIN)
        }
    }

    /// A question of our own app that is answered in this look. From each look to the next goes far more than the limit, also up to the
    /// one that finds the answer: a slow Mac. After that the clock stands still.
    fn answered_in_look(answer: u32, time: &'static Time, then: impl Fn() + Send + Sync + 'static) -> impl Fn() -> bool + Send + Sync + 'static {
        let looks = AtomicU32::new(0);
        move || {
            let look = looks.fetch_add(1, Ordering::SeqCst) + 1;
            if look <= answer {
                time.forward(WITHIN * 10);
            }
            if look == answer {
                time.stands(true);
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
        let devices = Devices::new(Does::Opens, Does::Hangs);
        let openings = devices.openings();
        let mut first = devices.door_of(openings);
        first.open(&on("speaker"), BOTH, false, &always).ok().unwrap();
        drop(first);
        let mut second = devices.door_of(openings);
        // At once: the time stands still, and it is told all the same.
        devices.time.stands(true);
        assert_eq!(told(&second.open(&on("speaker"), BOTH, false, &always)), Some(NOT_YET));
        devices.time.stands(false);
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
        let refused = door.open_first(|| on("speaker"), BOTH, || false, &always).err();
        assert!(matches!(refused, Some(CaptureError::NoAnswer)) && since.elapsed() < AT_LAST);
        assert_eq!(CaptureError::NoAnswer.to_string(), NOT_YET);
        // A device that says no is told at once, also while a question is open.
        let devices = Devices::new(Does::Fails, Does::Fails);
        assert!(matches!(devices.door().open_first(|| on("speaker"), BOTH, always, &always).err(), Some(CaptureError::Permission(_))));
    }

    #[test]
    fn while_our_own_question_is_open_the_person_has_all_the_time_and_presses_nothing_again() {
        let devices = Devices::new(Does::Hangs, Does::Hangs);
        let opened = devices.door().open_first(|| on("speaker"), BOTH, answered_in_look(12, &devices.time, || devices.both_open()), &always);
        let (_, (stream, why)) = opened.ok().unwrap();
        assert!(stream.with_tap && why.is_none(), "both sides");
        assert_eq!((devices.began(true), devices.began(false)), (1, 1), "each asked for once");
        assert!(soon(|| devices.closed.lock().unwrap().len() == 1), "the microphone alone is not needed any more");
        // The recording is given up while the question stands.
        let devices = Devices::new(Does::Hangs, Does::Hangs);
        let since = Instant::now();
        assert!(devices.door().open_first(|| on("speaker"), BOTH, always, &|| since.elapsed() < SHORT * 6).is_err());
        assert!(since.elapsed() < AT_LAST);
    }

    #[test]
    fn from_the_answer_on_the_computer_has_the_whole_limit_also_when_it_came_during_the_first_wait() {
        // Look 1 is before anything opens. The answer comes in the first wait, and the devices need three more looks.
        let (devices, looks) = (Devices::new(Does::Hangs, Does::Hangs), AtomicU32::new(0));
        let opened = devices.door().open_first(|| on("speaker"), BOTH, move || {
            match looks.fetch_add(1, Ordering::SeqCst) + 1 {
                2 => devices.time.stands(true),
                5 => devices.both_open(),
                look => return look == 1,
            }
            false
        }, &always);
        assert!(opened.expect("a yes in the first seconds counts like a later one").1.0.with_tap);
        // Nothing comes after the answer: told when the limit is over, not before and not later. Each look after it is a tenth of that.
        let (devices, later) = (Devices::new(Does::Hangs, Does::Hangs), Arc::new(AtomicU32::new(0)));
        let (question, is_answered) = (answered_in_look(4, &devices.time, || {}), Arc::new(AtomicBool::new(false)));
        let looks = later.clone();
        let opened = devices.door().open_first(|| on("speaker"), BOTH, move || {
            if is_answered.load(Ordering::SeqCst) {
                looks.fetch_add(1, Ordering::SeqCst);
                devices.time.forward(WITHIN / 10);
            }
            let stands = question();
            is_answered.store(!stands, Ordering::SeqCst);
            stands
        }, &always);
        assert!(matches!(opened.err(), Some(CaptureError::NoAnswer)));
        assert_eq!(later.load(Ordering::SeqCst), 10);
    }

    #[test]
    fn devices_that_change_while_the_first_question_stands_are_the_ones_that_record_after_the_yes() {
        // The headset is taken off while the question stands; then the person says yes.
        let answered = |now: &'static str| {
            let devices = Devices::new(Does::Hangs, Does::Hangs);
            let output = Arc::new(Mutex::new("headset"));
            let changes = output.clone();
            let opened = devices.door().open_first(move || on(*output.lock().unwrap()), BOTH, answered_in_look(12, &devices.time, move || {
                *changes.lock().unwrap() = now;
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
        assert!(devices.door().open_first(move || on(&looks.fetch_add(1, Ordering::SeqCst).to_string()), BOTH, always, &always).is_err());
        assert_eq!((devices.began(true), devices.began(false)), (2, 2), "once more, and only once");
    }

    #[test]
    fn a_refused_sound_is_not_asked_for_again_and_again_while_the_microphone_waits_for_its_answer() {
        let devices = Devices::new(Does::Hangs, Does::Fails);
        let opened = devices.door().open_first(|| on("speaker"), BOTH, answered_in_look(12, &devices.time, || devices.now(false, Does::Opens)), &always).map(|(_, opened)| opened);
        assert_eq!(told(&opened), Some("permission denied for told no"));
        assert!(!opened.unwrap().0.with_tap);
        assert!(devices.began(true) <= 2 && devices.began(false) == 1, "{} openings of the sound", devices.began(true));
    }

    #[test]
    fn a_first_opening_that_waited_behind_another_part_of_the_app_opens_when_that_is_back() {
        let devices = Devices::new(Does::Hangs, Does::Hangs);
        let openings = devices.openings();
        let other = openings.begins(true);
        devices.time.forward(WITHIN);
        assert!(openings.hangs(true, WITHIN));
        let ends = std::thread::spawn(move || {
            std::thread::sleep(SHORT * 5);
            assert_eq!(devices.began(true), 0, "nothing is put on top of it");
            devices.now(true, Does::Opens);
            drop(other);
        });
        let (_, (stream, why)) = devices.door_of(openings).open_first(|| on("speaker"), Streams { mic: false, system: true }, always, &always).ok().unwrap();
        assert!(stream.with_tap && why.is_none());
        ends.join().unwrap();
    }

    /// A service of the computer that answers nobody until it is back; it counts who asked.
    #[derive(Default)]
    struct Service {
        is_back: AtomicBool,
        asked: AtomicU32,
    }

    impl Service {
        fn stuck() -> &'static Self {
            Box::leak(Box::default())
        }

        /// `devices`: whose time goes on now, as this one is not sure to come.
        fn answers<T>(&self, devices: &Devices, answer: T) -> T {
            devices.says_nothing.store(!self.is_back.load(Ordering::SeqCst), Ordering::SeqCst);
            self.asked.fetch_add(1, Ordering::SeqCst);
            while !self.is_back.load(Ordering::SeqCst) {
                std::thread::sleep(Duration::from_millis(1));
            }
            answer
        }
    }

    /// What `does` gives, and none when it does not end: the test says so then, and does not hang itself.
    fn ends<T: Send + 'static>(does: impl FnOnce() -> T + Send + 'static) -> Option<T> {
        let (tx, rx) = channel();
        std::thread::spawn(move || drop(tx.send(does())));
        rx.recv_timeout(AT_LAST).ok()
    }

    #[test]
    fn a_computer_that_does_not_even_say_its_devices_ends_the_start_in_time() {
        let (devices, service) = (Devices::new(Does::Opens, Does::Opens), Service::stuck());
        let openings = devices.openings();
        let start = move || ends(move || devices.door_of(openings).open_first(|| service.answers(devices, on("speaker")), BOTH, always, &always).map(|(route, (stream, why))| (route, stream.with_tap, why)));
        assert!(matches!(start().expect("the start has an end"), Err(CaptureError::NoAnswer)));
        // Every further press is told the same at once: the time stands still, and it has its end all the same. It asks nothing on top of
        // the one that hangs.
        devices.time.stands(true);
        for _ in 0..3 {
            assert!(matches!(start().expect("this one too"), Err(CaptureError::NoAnswer)));
        }
        assert_eq!((service.asked.load(Ordering::SeqCst), devices.began.lock().unwrap().len()), (1, 0));
        // The computer is back: the next press records.
        service.is_back.store(true, Ordering::SeqCst);
        assert!(soon(|| openings.are_over()));
        let (route, both, why) = start().unwrap().expect("it records again");
        assert!(route == on("speaker") && both && why.is_none());
        // Somebody ends a start that waits for this answer. No limit does: the time stands still.
        let (devices, service, since) = (Devices::new(Does::Opens, Does::Opens), Service::stuck(), Instant::now());
        devices.time.stands(true);
        let refused = ends(move || devices.door().open_first(|| service.answers(devices, on("speaker")), BOTH, always, &|| since.elapsed() < SHORT).err());
        assert!(matches!(refused, Some(Some(CaptureError::NoAnswer))));
    }

    #[test]
    fn a_computer_that_does_not_say_what_is_allowed_ends_the_start_in_time_and_holds_no_sound_up() {
        // It answers so many times, and then never again: from the first look on, and in the middle of the person's question.
        for answered in [0, 1, 3] {
            let (devices, service, looks) = (Devices::new(Does::Hangs, Does::Hangs), Service::stuck(), AtomicU32::new(0));
            let openings = devices.openings();
            let asks = move || if looks.fetch_add(1, Ordering::SeqCst) < answered { true } else { service.answers(devices, true) };
            let told = ends(move || devices.door_of(openings).open_first(|| on("speaker"), BOTH, asks, &always).err());
            assert!(matches!(told.expect("the start has an end"), Some(CaptureError::NoAnswer)), "after {answered} answers");
            assert_eq!(service.asked.load(Ordering::SeqCst), 1, "after {answered} answers");
            // The next one does not ask on top of it, and records when the devices open.
            devices.both_open();
            assert!(soon(|| !openings.hangs(true, Duration::ZERO) && !openings.hangs(false, Duration::ZERO)));
            let opened = ends(move || devices.door_of(openings).open_first(|| on("speaker"), BOTH, || service.answers(devices, true), &always).map(|(_, (stream, why))| (stream.with_tap, why)).ok());
            assert_eq!(opened, Some(Some((true, None))), "after {answered} answers");
            assert_eq!(service.asked.load(Ordering::SeqCst), 1);
        }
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
        ends_within([ends], AT_LAST);
        assert!(done.load(Ordering::SeqCst) == 1 && since.elapsed() < AT_LAST);
        // One that hangs takes nothing from the next one.
        let ended = std::thread::spawn(|| {});
        assert!(soon(|| ended.is_finished()));
        let since = Instant::now();
        ends_within([hangs, ended], SHORT * 10);
        assert!(since.elapsed() >= SHORT * 9 && since.elapsed() < AT_LAST);
        drop(go);
    }

    #[test]
    fn a_stop_waits_a_second_and_a_half_for_devices_that_hang_and_not_longer() {
        // By a clock that goes on by 10 ms with each look at it: the computer that runs this may be as slow as it likes.
        for hanging in [1, 3] {
            let (go, waits) = (Arc::new(AtomicBool::new(false)), std::cell::Cell::new(0));
            let threads: Vec<_> = (0..hanging).map(|_| go.clone()).map(|go| std::thread::spawn(move || while !go.load(Ordering::SeqCst) { std::thread::sleep(Duration::from_millis(2)) })).collect();
            let begun = Instant::now();
            let clock = || {
                waits.set(waits.get() + 1);
                begun + Duration::from_millis(10) * waits.get()
            };
            end_within(threads, CLOSES_WITHIN, clock);
            // The first look says until when, the last ones that it is over.
            assert!((150..=150 + hanging).contains(&(waits.get() - 1)), "{hanging} that hang: {} looks", waits.get());
            go.store(true, Ordering::SeqCst);
        }
        assert_eq!(CLOSES_WITHIN, Duration::from_millis(1_500), "the person pressed Stop and waits");
        // That is all that a stop waits for, on both systems.
        let stop = |code: &'static str, of: &str| {
            let from = &code[code.find(of).unwrap_or_else(|| panic!("{of}"))..];
            let from = &from[from.find("    fn stop(&mut self) {\n").unwrap()..];
            from[..from.find("\n    }\n").unwrap()].lines().skip(1).map(str::trim).filter(|line| !line.starts_with("//")).collect::<Vec<_>>()
        };
        assert_eq!(stop(include_str!("platform/macos.rs"), "impl CaptureBackend for MacBackend {"), ["self.stop.store(true, Ordering::SeqCst);", "ends_within(self.watcher.take(), CLOSES_WITHIN);"]);
        assert_eq!(stop(include_str!("platform/windows.rs"), "impl CaptureBackend for "), ["self.stop.store(true, Ordering::SeqCst);", "ends_within(self.threads.drain(..), CLOSES_WITHIN);", "self.way.close();"]);
    }

    #[test]
    fn the_log_says_what_was_left_behind_and_calls_nothing_else_a_device() {
        let named = |name: &str| std::thread::Builder::new().name(name.into()).spawn(|| {}).unwrap();
        for name in ["el-screens", "el-audio-devices", "el-audio-mic"] {
            assert_eq!(left_behind(&named(name), CLOSES_WITHIN), format!("[echoledger] capture: {name} did not end within 1500 ms; the recording is finished without it"));
        }
        assert!(left_behind(&std::thread::spawn(|| {}), CLOSES_WITHIN).contains("capture: a thread did not end"));
        // The names they really have.
        assert!(include_str!("../screens/mod.rs").contains(".name(\"el-screens\".into())") && include_str!("platform/macos.rs").contains(".name(\"el-audio-devices\".into())"));
    }

    #[test]
    fn looks_at_what_is_allowed_never_pile_up_behind_one_that_hangs() {
        let (openings, go, asked) = (list(), Arc::new(AtomicBool::new(false)), closed());
        let look = |within| {
            let go = go.clone();
            openings.allowed(move || {
                asked.fetch_add(1, Ordering::SeqCst);
                while !go.load(Ordering::SeqCst) {
                    std::thread::sleep(Duration::from_millis(2));
                }
                7
            }, within)
        };
        // The look of every three seconds, the one after a change of the other side, a start and the words after a stop, all at once.
        std::thread::scope(|all| {
            for _ in 0..5 {
                all.spawn(|| assert_eq!(look(WITHIN), None));
            }
        });
        for _ in 0..20 {
            assert_eq!(look(WITHIN), None);
        }
        assert_eq!(asked.load(Ordering::SeqCst), 1, "one waits, and nobody behind it");
        // The computer answers again: the next look has the answer of that moment.
        go.store(true, Ordering::SeqCst);
        assert!(soon(|| openings.are_over()));
        assert_eq!((look(AT_LAST), asked.load(Ordering::SeqCst)), (Some(7), 2));
    }
}
