//! The words behind the captions (MA-01): what the shared first ear (`madad_ear::heard`) makes of a call's streams, every
//! line with its words' times, confidence and language and the engine's own translation. The phone uses the same. Here
//! stands what only this computer has: one reader, the timer that sends the translations that are due, and the languages
//! the streams are asked for with. Behind the flags [`FLAGS`]: with them off no stream keeps its words and nothing here
//! runs. The caption windows never hear of it; they get what they always got.

use std::sync::{Arc, LazyLock, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use madad_core::names::NameList;
use madad_ear::heard as ear;
use madad_ear::{AsCaption, Engine};
use madad_ear::line_sound::LineSounds;
use tokio::sync::mpsc::{UnboundedReceiver, UnboundedSender, unbounded_channel};
use tokio::sync::watch;

pub use madad_ear::heard::{Became, Key, Part, Told, in_urdu_letters, is_the_other_side};

use super::captions::{CaptionEvent, Heard};
use super::ear_clock::EarClock;
use super::protocol::SttEvent;
use super::seam::{self, Treat};
use crate::audio::types::Channel;
use crate::error::{AppError, AppResult};
use crate::net::api::EarSide;

/// Either of these flags turns the words on: translated captions, or the new call window.
pub const FLAGS: [&str; 2] = ["gt_captions", "md_window"];

/// After a no without a time of its own (a plan without it, a server that doesn't know it) the translated streams are
/// asked for again only this much later.
const ASK_AGAIN: Duration = Duration::from_secs(600);

/// What the two sides of the call speak, and what each is translated into: the other people's words into the language
/// our user reads, our user's into the one they read.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Languages {
    pub me: EarSide,
    pub them: EarSide,
}

/// How long after `error` the translated streams are asked for again (pure): when the server says so, at once after no
/// answer at all.
pub fn ask_again_after(error: &AppError) -> Duration {
    match (error.retry_after_secs(), error.status()) {
        (Some(secs), _) => Duration::from_secs(secs),
        (None, Some(_)) => ASK_AGAIN,
        (None, None) => Duration::ZERO,
    }
}

/// When a picked language asks again for its translated streams, each time after the last answer. The server gives a side only one
/// stream beside the one it has, and the report that the one before has ended may still be on its way to it. The ear that hears
/// goes on meanwhile. All of it fits into the time a change has ([`super::handover::NowTiming::LANGUAGE`]).
pub const ASK_SOON: [Duration; 3] = [Duration::from_secs(1), Duration::from_millis(1_500), Duration::from_secs(2)];

/// What the server says when it has no stream now, and how long it asks to wait then. A longer time has another reason, which is not
/// over in a few seconds.
const NO_ROOM: (&str, u64) = ("translation_unavailable", 30);

/// The answer to `ask`, asked again after each of `waits` as long as there is no room. None: no answer came in time.
pub async fn with_patience<T, Fut>(waits: &[Duration], ask: impl Fn() -> Fut) -> Option<AppResult<T>>
where
    Fut: Future<Output = Option<AppResult<T>>>,
{
    let has_no_room = |answer: &Option<AppResult<T>>| {
        let Some(Err(no)) = answer else { return false };
        no.code() == Some(NO_ROOM.0) && no.retry_after_secs().is_some_and(|secs| secs <= NO_ROOM.1)
    };
    let mut answer = ask().await;
    for wait in waits {
        if !has_no_room(&answer) {
            break;
        }
        tokio::time::sleep(*wait).await;
        answer = ask().await;
    }
    answer
}

#[derive(Default)]
struct State {
    ears: ear::Ears,
    languages: Option<Languages>,
    /// The translated streams are not asked for before this.
    ask_after: Option<Instant>,
    /// When [`Ears::translate`] last said what the call speaks.
    since: Option<Instant>,
    reader: Option<UnboundedSender<Told>>,
    /// A timer sends the translations that are due.
    watched: bool,
}

/// The ears of this computer: every recording's lines, one reader.
#[derive(Default)]
pub struct Ears {
    state: Mutex<State>,
    clock: EarClock,
    /// When the server last said that Madad in calls is switched off for everybody.
    turned_off: watch::Sender<Option<Instant>>,
}

static EARS: LazyLock<Arc<Ears>> = LazyLock::new(Arc::default);

/// The app's ears.
pub fn ears() -> &'static Arc<Ears> {
    &EARS
}

/// Whether the flags ask for the words (pure).
pub fn wanted(flags: &crate::ui_flags::UiFlags) -> bool {
    FLAGS.iter().any(|name| flags.is_on(name))
}

impl Ears {
    fn lock(&self) -> MutexGuard<'_, State> {
        self.state.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// Everything told from here on. One reader: a new one takes the place of the last.
    pub fn listen(&self) -> UnboundedReceiver<Told> {
        let (tx, rx) = unbounded_channel();
        self.lock().reader = Some(tx);
        rx
    }

    /// The names of the call from here on: people, companies, places, products.
    pub fn names(&self, names: NameList) {
        self.lock().ears.names(names);
    }

    /// Every word of `recording` goes now, and those that still come are nobody's ("Read only": the call is over).
    pub fn forget(&self, recording: &str) {
        self.lock().ears.leave(recording);
    }

    /// The streams of `recording` start (or start again after a break). `everybody`: its one microphone hears everybody.
    pub fn start(self: &Arc<Self>, recording: &str, everybody: bool) -> Recording {
        let of = self.lock().ears.start(recording, everybody);
        Recording { ears: self.clone(), of, everybody, other_side: None, own: None }
    }

    /// From here on the streams of a call translate what is said (`None`: they don't, as today). The streams that are
    /// open stay as they are; the next ones are asked for with it.
    pub fn translate(&self, languages: Option<Languages>) {
        let mut state = self.lock();
        (state.languages, state.ask_after, state.since) = (languages, None, Some(Instant::now()));
    }

    /// Madad in calls was switched off for everybody, as a call hears it with its next ticket (docs/MADAD_API.md, MM-14d).
    /// Nobody ends the translated streams that run, so they give the call to plain captions now
    /// ([`Recording::until_turned_off`]), and none are asked for again for a while.
    pub fn turned_off(&self, now: Instant) {
        self.lock().ask_after = Some(now + ASK_AGAIN);
        self.turned_off.send_replace(Some(now));
    }

    /// The server has no translation for the language of the call yet, as it answered to a question of `asked_at`: the same as
    /// [`Self::turned_off`] for the streams that were asked for until then. When the call has got other languages since, the
    /// answer is not about them.
    pub fn not_open(&self, asked_at: Instant) {
        if self.lock().since.is_some_and(|since| since > asked_at) {
            return;
        }
        self.turned_off(asked_at);
    }

    /// One step of the ears at `now`. What they tell goes to the reader under the same lock, so in the order decided.
    fn step<T>(&self, now: Instant, step: impl FnOnce(&mut ear::Ears, u64) -> T) -> T {
        let mut state = self.lock();
        let done = step(&mut state.ears, self.clock.ms(now));
        for told in state.ears.told() {
            if state.reader.as_ref().is_some_and(|reader| reader.send(told).is_err()) {
                state.reader = None;
            }
        }
        done
    }

    /// At `now`: the translations that have waited long enough go with what has come, and lines nothing more can come
    /// for are forgotten. Returns when to ask again.
    pub fn tick(&self, now: Instant) -> Option<Instant> {
        self.step(now, |ears, now| ears.tick(now)).map(|due| self.clock.at(due))
    }

    /// Lines the ears still know, the ones being spoken too.
    pub fn lines(&self) -> usize {
        self.lock().ears.lines()
    }

    /// Ticks while anything is kept (in the app; a test without a runtime ticks itself).
    fn watch(self: &Arc<Self>) {
        let Ok(runtime) = tokio::runtime::Handle::try_current() else { return };
        {
            let mut state = self.lock();
            if state.watched || state.ears.next().is_none() {
                return;
            }
            state.watched = true;
        }
        let ears = self.clone();
        runtime.spawn(async move {
            while let Some(due) = ears.tick(Instant::now()) {
                tokio::time::sleep_until(tokio::time::Instant::from_std(due)).await;
            }
            ears.lock().watched = false;
            ears.watch();
        });
    }
}

/// The ears of one start of a recording's streams.
#[derive(Clone)]
pub struct Recording {
    ears: Arc<Ears>,
    of: ear::Recording,
    everybody: bool,
    other_side: Option<OtherSide>,
    /// Its own languages ([`Self::with_languages`]).
    own: Option<Option<Languages>>,
}

/// Whether the side that is not `channel`'s was the louder one over a line that ended just now and was so many ms long.
pub type OtherSide = Arc<dyn Fn(Channel, u64) -> bool + Send + Sync>;

impl Recording {
    /// The same, and `other_side` says of a line of one or two words whether it may be the other side's: too few to be
    /// found out as an echo, so the line is only marked.
    pub fn with_other_side(self, other_side: OtherSide) -> Self {
        Self { other_side: Some(other_side), ..self }
    }

    /// The same, and its streams are asked for with `languages` until it ends, whatever [`Ears::translate`] says for another
    /// call (`None`: they don't translate).
    pub fn with_languages(self, languages: Option<Languages>) -> Self {
        Self { own: Some(languages), ..self }
    }

    /// Where the sound of the recording is measured, for its lines.
    pub fn sounds(&self) -> &Arc<LineSounds> {
        self.of.sounds()
    }

    /// The ears on the stream of `channel` in run `run`.
    pub fn ear(&self, channel: Channel, run: u64) -> Ear {
        self.ear_of(channel, run, None)
    }

    /// The same on a stream of `engine`: each line says whose engine wrote it, and that company never counts as its second ear.
    /// `None`: nobody knows it, and nothing is said.
    pub fn ear_of(&self, channel: Channel, run: u64, engine: Option<Engine>) -> Ear {
        let hears = self.ears.lock().ears.ear(&self.of, channel, run);
        let hears = match engine {
            Some(engine) => hears.written_by(engine),
            None => hears,
        };
        Ear { of: self.clone(), channel, hears: Mutex::new(hears) }
    }

    /// What the translated streams of `channels` are asked for with, each side by its name in a token request. None: the
    /// call isn't translated, or the server said when to ask again and it isn't yet. One microphone that hears everybody is
    /// translated into what our user reads.
    pub fn translated(&self, channels: &[Channel], now: Instant) -> Option<Vec<(&'static str, EarSide)>> {
        let state = self.ears.lock();
        let languages = self.own.as_ref().unwrap_or(&state.languages).as_ref().filter(|_| state.ask_after.is_none_or(|at| at <= now))?;
        Some(self.sides(languages, channels))
    }

    /// The same with `languages`, whatever the call has now.
    pub fn sides(&self, languages: &Languages, channels: &[Channel]) -> Vec<(&'static str, EarSide)> {
        let side = |channel: &Channel| match channel {
            _ if self.everybody => EarSide { language: None, chosen: false, into: languages.them.into.clone(), speaks: None },
            Channel::Mic => languages.me.clone(),
            Channel::System => languages.them.clone(),
        };
        channels.iter().map(|channel| (channel.grant_name(), side(channel))).collect()
    }

    /// What the call is translated into, also while the server said to ask later: that was about the languages before.
    /// `None`: it is not translated.
    pub fn languages(&self) -> Option<Languages> {
        self.own.clone().unwrap_or_else(|| self.ears.lock().languages.clone())
    }

    /// The translated streams were refused with `error`.
    pub fn not_translated(&self, error: &AppError, now: Instant) {
        self.ears.lock().ask_after = Some(now + ask_again_after(error));
    }

    /// Resolves once translated streams asked for at `asked_at` must end because Madad in calls was switched off; at once
    /// when it was meanwhile.
    pub fn until_turned_off(&self, asked_at: Instant) -> impl Future<Output = ()> + Send + 'static {
        let mut told = self.ears.turned_off.subscribe();
        async move {
            if told.wait_for(|at| at.is_some_and(|at| at >= asked_at)).await.is_err() {
                std::future::pending().await
            }
        }
    }

    /// `words`, a cut half that waited for the rest of its turn in vain, was kept on its own, and `heard` became of it.
    pub fn kept(&self, channel: Channel, words: &seam::Words, heard: &Heard) {
        let loud = self.was_loud(channel, self.of.asks_for(words));
        self.ears.step(Instant::now(), |ears, now| ears.kept(&self.of, channel, words, heard, &|_, _, _| loud, now));
        self.ears.watch();
    }

    /// Asked before the ears are held, and only when they want to know it (`said`): the answer waits for the capture.
    fn was_loud(&self, channel: Channel, said: Option<(u64, u64)>) -> bool {
        said.zip(self.other_side.as_ref()).is_some_and(|((from, to), loud)| loud(channel, to.saturating_sub(from)))
    }
}

/// The ears on one stream. Its own lock is always taken before the ears'.
pub struct Ear {
    of: Recording,
    channel: Channel,
    hears: Mutex<ear::Ear>,
}

impl Ear {
    fn hears(&self) -> MutexGuard<'_, ear::Ear> {
        self.hears.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The words behind the captions, as the stream tells them: those of the caption that comes next wait for it, and
    /// what changed without one goes to its line now. The stream began `base_ms` into the recording; `moved_on`: another
    /// run hears the side now, and this one only finishes its last line.
    pub fn words(&self, event: SttEvent, base_ms: u64, moved_on: bool, now: Instant) {
        let mut hears = self.hears();
        self.of.ears.step(now, |ears, now| hears.words(ears, event, base_ms, moved_on, now));
        drop(hears);
        self.of.ears.watch();
    }

    /// `caption` (on the recording's clock) with the words behind it; `now_ms` is that clock now. A caption whose words
    /// the engine didn't send has them from its text, with nothing known about them.
    pub fn part(&self, caption: Option<&CaptionEvent>, now_ms: u64) -> Option<Part> {
        self.hears().part(&caption?.as_caption()?, now_ms)
    }

    /// The caption of `part` went its way: `treat` is what the hand-over made of it, `became` what the echo filter did.
    pub fn became(&self, part: Part, treat: &Treat, became: &Became, moved_on: bool, now: Instant) {
        let loud = self.of.was_loud(self.channel, self.of.of.asks_for_end(&part, treat));
        let hears = self.hears();
        self.of.ears.step(now, |ears, now| hears.became(ears, part, treat, became, moved_on, &|_, _, _| loud, now));
        drop(hears);
        self.of.ears.watch();
    }

    /// Where the last finished line of the turn being spoken ends on the recording's clock: a long turn is cut while it is
    /// still being said. None: nothing of it is finished.
    pub fn finished_to(&self) -> Option<u64> {
        self.hears().finished_to(&self.of.ears.lock().ears)
    }

    /// The stream broke, and the sound of what it had not finished is heard again (`kept`): the line it was in the middle of
    /// stays as it is until its words come again, and is taken back then. Told before [`Self::ended`]. Returns the finished
    /// lines of the turn it was in, as the turn they are now: the rest of it comes as another.
    pub fn heard_again(&self) -> Option<seam::Words> {
        let hears = self.hears();
        self.of.ears.step(Instant::now(), |ears, _| hears.heard_again(ears))
    }

    /// The stream ended. `lost`: its run was the one that hears, and nothing hears this side until the next start.
    pub fn ended(&self, lost: bool) {
        let hears = self.hears();
        self.of.ears.step(Instant::now(), |ears, _| hears.ended(ears, lost));
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// Another language is another question, so whoever changes it doesn't wait until the no for the one before is over.
    #[test]
    fn the_languages_of_a_call_are_known_while_the_server_said_no() {
        let ears = Arc::<Ears>::default();
        let of = ears.start("r-1", false);
        assert_eq!(of.languages(), None, "with the switch off nothing is translated, whatever is picked");
        let side = |language: &str| EarSide { language: Some(language.into()), chosen: true, into: "en".into(), speaks: None };
        let urdu = Languages { me: side("ur"), them: side("ur") };
        ears.translate(Some(urdu.clone()));
        ears.not_open(Instant::now());
        assert!(of.translated(&[Channel::System], Instant::now()).is_none(), "the next stream of the same language waits");
        assert_eq!(of.languages(), Some(urdu));
        assert_eq!(ears.start("r-2", false).with_languages(None).languages(), None, "a call that is only read has its own");
        ears.translate(None);
        assert_eq!(of.languages(), None);
    }

    /// The server's no is about the languages it was asked for. One that comes late, when our user has already picked an open
    /// one, ends no stream of that and keeps nobody from asking for the next.
    #[tokio::test]
    async fn a_late_no_for_the_language_before_ends_nothing_of_the_one_after_it() {
        let ears = Arc::<Ears>::default();
        let of = ears.start("r-1", false);
        let side = |language: &str| EarSide { language: Some(language.into()), chosen: true, into: "en".into(), speaks: None };
        let speaks = |language: &str| ears.translate(Some(Languages { me: side(language), them: side(language) }));
        let is_asked = || of.translated(&[Channel::System], Instant::now()).is_some();

        speaks("ur");
        let asked = Instant::now();
        let streams = of.until_turned_off(asked);
        ears.not_open(asked);
        tokio::time::timeout(Duration::from_secs(5), streams).await.expect("the streams in a closed language end");
        assert!(!is_asked());

        let late = Instant::now();
        std::thread::sleep(Duration::from_millis(5));
        speaks("en");
        let streams = of.until_turned_off(Instant::now());
        ears.not_open(late);
        assert!(is_asked());
        assert!(tokio::time::timeout(Duration::from_millis(100), streams).await.is_err(), "the streams in the open one go on");
    }
}
