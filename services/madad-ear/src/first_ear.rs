//! One call's first ear, whole: the streams of its two sides (or of its one microphone), the hand-over from one stream to
//! the next, the echo of a loudspeaker, and the lines for the call's record.
//!
//! An app opens its streams itself and says here what happens to them, each step with the time ([`Now`]) and in the order
//! it happened. Every step answers with what goes into the record, in its order:
//!
//! 1. [`FirstEar::start`]: the streams start, or start again after a break of the network.
//! 2. [`FirstEar::opened`] for each stream, with a number (`run`) that is higher than those of all streams of its side before it.
//! 3. [`FirstEar::heard`]: a message of the engine, as it came, with the place in the recording where the sound of its
//!    stream began: an engine counts its times from there.
//! 4. [`FirstEar::moved`]: from here on the sound of a side goes to its next stream. The old one still says its last words.
//! 5. [`FirstEar::heard_again`], right before the end of a stream that broke, when the app has kept its sound: the next stream
//!    hears it from [`FirstEar::finished_to`] on.
//! 6. [`FirstEar::ended`]: a stream is over. `lost`: nothing hears this side until the next start.
//!
//! [`FirstEar::level`] says how loud each side is. Without it an echo is judged by its words and times alone, and what is
//! heard on both sides counts as said by the other people. So it does while the call is on the device's loudspeaker
//! ([`FirstEar::loudspeaker`]): the microphone lies right beside it and can hear it louder than the call itself is.
//!
//! [`FirstEar::sound`] takes the sound itself on its way to the engine, and keeps only how it was: without it no line says
//! that it was hard to hear.
//!
//! [`FirstEar::tick`] at [`FirstEar::due`]: something waits that nobody follows any more.

use madad_core::names::NameList;
use madad_record::{Input, Now};

use crate::echo::{self, PartialShow};
use crate::heard::{Became, Ear, Ears, Recording, is_the_other_side};
use crate::levels::LevelHistory;
use crate::protocol::{SonioxLines, SttEvent, TurnWords, parse_assemblyai, parse_elevenlabs};
use crate::seam::{Said, Seam, Treat, Words};
use crate::turns::{Caption, Channel, FinalTurn, Heard, Turns};

/// Whose messages a stream brings.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Engine {
    /// With a translation when the stream was asked for one, or without.
    Soniox,
    AssemblyAi,
    ElevenLabs,
}

impl Engine {
    /// The company, as the relay names the family of its engines: whoever wrote a line live is no second ear for it.
    pub fn name(self) -> &'static str {
        match self {
            Self::Soniox => "soniox",
            Self::AssemblyAi => "assemblyai",
            Self::ElevenLabs => "elevenlabs",
        }
    }
}

enum Reads {
    Soniox(Box<SonioxLines>),
    AssemblyAi(TurnWords),
    ElevenLabs(TurnWords),
}

impl Reads {
    fn new(engine: Engine) -> Self {
        match engine {
            Engine::Soniox => Self::Soniox(Box::new(SonioxLines::new(true))),
            Engine::AssemblyAi => Self::AssemblyAi(TurnWords::new(true)),
            Engine::ElevenLabs => Self::ElevenLabs(TurnWords::new(true)),
        }
    }

    /// What `raw` says: the words behind a caption right before it.
    fn read(&mut self, raw: &str, now: u64) -> Vec<SttEvent> {
        let (words, caption) = match self {
            Self::Soniox(lines) => return lines.take_at(raw, now),
            Self::AssemblyAi(words) => (words, parse_assemblyai(raw)),
            Self::ElevenLabs(words) => (words, parse_elevenlabs(raw)),
        };
        let Some(caption) = caption else { return Vec::new() };
        words.of(raw, &caption).into_iter().chain([caption]).collect()
    }
}

struct Stream {
    channel: Channel,
    run: u64,
    ear: Ear,
    reads: Reads,
    /// Its side's sound goes to the next stream.
    moved_on: bool,
}

/// The first ear of one call.
pub struct FirstEar {
    ears: Ears,
    /// One track with everybody on it: nobody knows who speaks.
    everybody: bool,
    /// The streams that hear since the last start.
    now: Recording,
    streams: Vec<Stream>,
    /// Where the sound of a side moved on last (index [`Channel::index`]).
    seams: [Option<Seam>; 2],
    turns: Turns,
    levels: LevelHistory,
    /// Up to when the call was on the loudspeaker (the end of time: it is now).
    loudspeaker: u64,
}

impl FirstEar {
    /// `everybody`: the call has one track with all voices. Its streams are [`Channel::Mic`]'s, and its lines `both`.
    pub fn new(everybody: bool) -> Self {
        Self::after(0, everybody)
    }

    /// The same for a call whose lines have numbers up to `line` already ([`Self::newest`]): in place of one that is lost.
    pub fn after(line: u64, everybody: bool) -> Self {
        let mut ears = Ears::after(line);
        let now = ears.start("", everybody);
        Self { ears, everybody, now, streams: Vec::new(), seams: [None, None], turns: Turns::default(), levels: LevelHistory::default(), loudspeaker: 0 }
    }

    /// The highest number a line has.
    pub fn newest(&self) -> u64 {
        self.ears.newest()
    }

    /// The names of the call from here on: a line is never cut inside one.
    pub fn names(&mut self, names: NameList) {
        self.ears.names(names);
    }

    /// How loud `channel` was just now (RMS, 0 to 1).
    pub fn level(&mut self, channel: Channel, now: Now, rms: f32) {
        self.levels.push(channel, now.steady_ms, rms);
    }

    /// The next sound of `channel` as its stream gets it (16 kHz), also while no stream is open. The first of `samples` stands
    /// `at` samples into the recording. It comes before the engine can answer, or its line ends without it.
    pub fn sound(&self, channel: Channel, at: u64, samples: &[i16]) {
        self.now.sounds().push(channel, at, samples.iter().copied());
    }

    /// The call is on the device's loudspeaker from now on, or no more. A device that never says so is judged by the levels.
    pub fn loudspeaker(&mut self, on: bool, now: Now) {
        if on {
            self.loudspeaker = u64::MAX;
        } else if self.loudspeaker == u64::MAX {
            self.loudspeaker = now.steady_ms;
        }
    }

    /// The streams start, or start again after a break. What still waited for the rest of its turn goes as it is.
    pub fn start(&mut self, now: Now) -> Vec<Input> {
        self.wake(now);
        for channel in [Channel::Mic, Channel::System] {
            if let Some(mut seam) = self.seams[channel.index()].take() {
                self.keep(channel, seam.settle(), now);
            }
        }
        self.now = self.ears.start("", self.everybody);
        self.told()
    }

    /// The stream `run` of `channel` was opened.
    pub fn opened(&mut self, channel: Channel, run: u64, engine: Engine) {
        let ear = self.ears.ear(&self.now, channel, run).written_by(engine);
        self.streams.push(Stream { channel, run, ear, reads: Reads::new(engine), moved_on: false });
    }

    /// The stream `run` of `channel` sent `raw`; its sound began `base_ms` into the recording.
    pub fn heard(&mut self, channel: Channel, run: u64, base_ms: u64, now: Now, raw: &str) -> Vec<Input> {
        self.wake(now);
        if let Some(at) = self.stream(channel, run) {
            for event in self.streams[at].reads.read(raw, now.steady_ms) {
                self.event(at, base_ms, now, event);
            }
        }
        self.told()
    }

    /// From here on the sound of `channel` goes to the stream `to` and no more to `from`.
    pub fn moved(&mut self, channel: Channel, from: u64, to: u64, now: Now) -> Vec<Input> {
        self.wake(now);
        if let Some(at) = self.stream(channel, from) {
            self.streams[at].moved_on = true;
        }
        if let Some(mut seam) = self.seams[channel.index()].replace(Seam::moved(from, to, now.steady_ms)) {
            self.keep(channel, seam.settle(), now);
        }
        self.told()
    }

    /// Where the last finished line of the turn that `run` is in ends in the recording: what comes before is never heard again.
    /// None: nothing of this turn is finished.
    pub fn finished_to(&self, channel: Channel, run: u64) -> Option<u64> {
        self.streams[self.stream(channel, run)?].ear.finished_to(&self.ears)
    }

    /// The stream `run` of `channel` broke, and the next one hears the sound of what it had not finished once more: the line
    /// it was in the middle of stays until its words come again. Said right before [`Self::ended`].
    pub fn heard_again(&mut self, channel: Channel, run: u64, now: Now) -> Vec<Input> {
        self.wake(now);
        if let Some(at) = self.stream(channel, run)
            && let Some(half) = self.streams[at].ear.heard_again(&mut self.ears)
        {
            self.keep(channel, vec![half], now);
        }
        self.told()
    }

    /// The stream `run` of `channel` is open and has no sound any more: it moved on before this ear took the place of another.
    pub fn had_moved(&mut self, channel: Channel, run: u64) {
        if let Some(at) = self.stream(channel, run) {
            self.streams[at].moved_on = true;
        }
    }

    /// The stream `run` of `channel` is over. `lost`: it was the one that heard, and nothing hears this side now.
    pub fn ended(&mut self, channel: Channel, run: u64, lost: bool, now: Now) -> Vec<Input> {
        self.wake(now);
        if let Some(seam) = &mut self.seams[channel.index()]
            && let Some(side) = seam.side(run)
        {
            let waited = seam.ended(side);
            self.keep(channel, waited, now);
        }
        if let Some(at) = self.stream(channel, run) {
            self.streams.remove(at).ear.ended(&mut self.ears, lost);
        }
        self.told()
    }

    /// Time has passed: at [`Self::due`], and first of all when the device wakes up.
    pub fn tick(&mut self, now: Now) -> Vec<Input> {
        self.wake(now);
        self.told()
    }

    /// When [`Self::tick`] is to be called, on the steady clock (none: nothing waits).
    pub fn due(&self) -> Option<u64> {
        self.seams.iter().flatten().filter_map(Seam::due).chain(self.ears.next()).min()
    }

    /// How many lines are still known, the ones being spoken too.
    pub fn lines(&self) -> usize {
        self.ears.lines()
    }

    fn stream(&self, channel: Channel, run: u64) -> Option<usize> {
        self.streams.iter().position(|stream| stream.channel == channel && stream.run == run)
    }

    fn told(&mut self) -> Vec<Input> {
        self.ears.told().into_iter().map(|told| told.input).collect()
    }

    /// What was due up to `now` comes before anything new.
    fn wake(&mut self, now: Now) {
        for channel in [Channel::Mic, Channel::System] {
            if let Some(seam) = &mut self.seams[channel.index()] {
                let waited = seam.tick(now.steady_ms);
                self.keep(channel, waited, now);
            }
        }
        self.ears.tick(now.steady_ms);
        self.turns.forget(now.steady_ms);
    }

    fn event(&mut self, at: usize, base_ms: u64, now: Now, event: SttEvent) {
        let stream = &mut self.streams[at];
        let (channel, run, moved_on) = (stream.channel, stream.run, stream.moved_on);
        if matches!(event, SttEvent::Line(_) | SttEvent::Translated { .. }) {
            stream.ear.words(&mut self.ears, event, base_ms, moved_on, now.steady_ms);
            return;
        }
        // Once the sound moved on to the next stream, this one's unfinished words would only fight its; its last turn
        // still comes, timed where it was said.
        if matches!(event, SttEvent::Partial { .. }) && moved_on {
            return;
        }
        let Some(caption) = Caption::of(&event, base_ms, now.rec_ms.saturating_sub(base_ms)) else { return };
        let part = stream.ear.part(&caption, now.rec_ms);
        let Some(said) = Said::of(&caption).map(|said| said.with(part.as_ref())) else { return };
        let seam = self.seams[channel.index()].as_mut().and_then(|seam| Some((seam.side(run)?, seam)));
        let (before, treat) = match seam {
            Some((side, seam)) => seam.said(side, &said, now.steady_ms),
            None => (Vec::new(), Treat::Whole),
        };
        self.keep(channel, before, now);
        let became = self.became(channel, &caption, treat.kept(&caption), now);
        if let Some(part) = part {
            let (levels, loudspeaker) = (&self.levels, self.loudspeaker);
            self.streams[at].ear.became(&mut self.ears, part, &treat, &became, moved_on, &|channel, from, to| other_side(levels, loudspeaker, now, channel, from, to), now.steady_ms);
        }
    }

    /// What becomes of a caption: shown or kept as it is, or found out as the echo of the other side.
    fn became(&mut self, channel: Channel, caption: &Caption, kept: Option<Said>, now: Now) -> Became {
        match caption {
            Caption::Partial { text } => Became { heard: Heard::Kept, partial: Some(self.turns.gate.partial(channel, text)) },
            Caption::Final { text, .. } => {
                // A cut half waits for the rest of its turn; it is compared once joined.
                let heard = match &kept {
                    Some(Said::Final(words)) => self.push(channel, words, now),
                    _ => Heard::Kept,
                };
                let partial = match &heard {
                    Heard::Echo { .. } => self.turns.gate.echo(channel, text),
                    _ => {
                        self.turns.gate.kept(channel);
                        PartialShow::Nothing
                    }
                };
                Became { heard, partial: Some(partial) }
            }
        }
    }

    /// Finished turns that waited at a hand-over and go on their own.
    fn keep(&mut self, channel: Channel, waited: Vec<Words>, now: Now) {
        for words in waited {
            let heard = self.push(channel, &words, now);
            let (levels, loudspeaker) = (&self.levels, self.loudspeaker);
            self.ears.kept(&self.now, channel, &words, &heard, &|channel, from, to| other_side(levels, loudspeaker, now, channel, from, to), now.steady_ms);
        }
    }

    fn push(&mut self, channel: Channel, words: &Words, now: Now) -> Heard {
        let turn = FinalTurn { wall_ms: now.steady_ms, channel, text: words.text.clone(), start_ms: words.start_ms, end_ms: words.end_ms };
        let (levels, loudspeaker) = (&self.levels, self.loudspeaker);
        self.turns.push_heard("", turn, |turn| {
            let (from, to) = echo::heard_span(turn);
            let [mic, system] = levels.levels(from, to);
            // On the loudspeaker the microphone is never the louder one.
            let mic = if from < loudspeaker { mic.and_then(|mic| system.map(|system| mic.min(system))) } else { mic };
            [mic, system]
        })
    }
}

/// Sound at least this loud is speech, as the computer has it (500 of 32,768).
const VOICE: f32 = 500.0 / 32_768.0;
/// Their words are in the microphone so long after the call had them: the way through the loudspeaker and the air.
const THROUGH_THE_AIR_MS: u64 = 100;

/// Whether the side that is not `channel`'s was the loud one over a line that ended just now, said from `start` to `end` of
/// the recording. That is the louder one. But on the loudspeaker the microphone can hear the call louder than it is, so
/// there it is enough that somebody spoke in the call at that moment; our own quick answer comes when they have ended.
fn other_side(levels: &LevelHistory, loudspeaker: u64, now: Now, channel: Channel, start: u64, end: u64) -> bool {
    let line = FinalTurn { wall_ms: now.steady_ms, channel, text: String::new(), start_ms: start, end_ms: end };
    let (from, to) = echo::heard_span(&line);
    if from >= loudspeaker {
        return is_the_other_side(channel, levels.levels(from, to));
    }
    if channel == Channel::System {
        // A loud microphone hears them here. It says nothing about whose words stand in the call.
        return false;
    }
    if start == end || end > now.rec_ms {
        // The engine gives no times: anywhere in the last seconds.
        return levels.level(Channel::System, from, to).is_some_and(|rms| rms >= VOICE);
    }
    let at = |ms: u64| now.steady_ms.saturating_sub(now.rec_ms - ms + THROUGH_THE_AIR_MS);
    levels.loud(Channel::System, at(start), at(end), VOICE)
}
