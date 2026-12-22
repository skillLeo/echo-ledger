//! The live captions' turns as the relay's `turn_partial` and `turn_final` (docs/API_ASSIST.md 1.9.0-e). The other
//! person (the system sound, `other`) is what suggestions answer: their partials and finals go out. The person using
//! EchoLedger (the microphone, `me`) never triggers a suggestion: only their finished turns go out, as context, never
//! their partials.
//!
//! Partials and the final of one turn share `turn_id` (`o-1`, `o-2`… and `m-1`…); a final closes the turn.
//!
//! V23-25, speed: a partial's `silence_ms` is real silence, how long the other side's audio has been quiet ([`Speech`],
//! from the channels' levels about every 50 ms: below about -36 dBFS, `stt::stream::voiced`'s level). Before any level
//! was voiced it is the old approximation (how long the partial's words have not changed). After a question-like
//! partial, once the other side has been quiet [`SpeechConfig::early_start_ms`] (150-250 ms), the partial goes again
//! with that silence ([`TurnFeeder::early_start`]): the relay starts drafting then, and cancels on its own if they go on
//! within 700 ms. [`Speech`] also says when the person speaks (`me_speaking`, no words), counting only speech the other
//! side's sound can't explain: with speakers the microphone hears the other side too.

use std::time::Instant;

use super::protocol::{Channel, ClientMessage, Turn};
use crate::audio::types::Channel as AudioChannel;

/// A caption line for the Assist card: both sides, partials and finals.
#[derive(Clone, PartialEq, Eq)]
pub struct CardTurn {
    pub turn_id: String,
    pub channel: Channel,
    pub text: String,
    pub is_final: bool,
    /// On the recording's clock, for a final.
    pub start_ms: Option<u64>,
    pub end_ms: Option<u64>,
}

/// The words stay out of logs.
impl std::fmt::Debug for CardTurn {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "CardTurn({}, final: {}, <{} chars>)", self.turn_id, self.is_final, self.text.chars().count())
    }
}

/// What one caption line gives: the relay's message (none for the microphone's partials) and the card's line.
#[derive(Debug, Default)]
pub struct Heard {
    pub relay: Option<ClientMessage>,
    pub card: Option<CardTurn>,
}

#[derive(Default)]
struct Open {
    number: u32,
    /// The words of the turn's last partial, and when they last changed.
    words: Option<(String, Instant)>,
    /// The early start went for this turn already (its partial sent again after a real pause).
    early_sent: bool,
}

/// The speed rules' numbers (V23-25), each tunable.
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct SpeechConfig {
    /// A channel is speech at this RMS level (0-1) and above: about -36 dBFS, `stt::stream::voiced`'s.
    pub voice_rms: f32,
    /// The other side quiet this long after a question-like partial: it goes again, so the relay starts drafting.
    pub early_start_ms: u64,
    /// With speakers, the microphone counts as the person only this much louder than the system sound (dB).
    pub me_louder_db: f32,
    /// The person counts as speaking this long after their speech ends.
    pub me_hold_ms: u64,
    /// While the person speaks, `me_speaking {on}` is said again this often (the relay holds one about 4 s).
    pub me_refresh_ms: u64,
    /// With speakers, the microphone is compared with the loudest system sound of this long (the room's echo of the
    /// other side trails their words by a few hundred milliseconds).
    pub echo_window_ms: u64,
}

impl Default for SpeechConfig {
    fn default() -> Self {
        SpeechConfig {
            voice_rms: (crate::stt::stream::VOICE_RMS / 32_768.0) as f32,
            early_start_ms: 200,
            me_louder_db: 6.0,
            me_hold_ms: 400,
            me_refresh_ms: 2_000,
            echo_window_ms: 300,
        }
    }
}

/// What the levels say about who speaks (pure; fed about every 50 ms during a session).
#[derive(Clone, Debug, Default)]
pub struct Speech {
    pub config: SpeechConfig,
    /// The other side's last voiced moment, and the same on the wall clock (for `e2e_ms`).
    other_voiced: Option<Instant>,
    other_voiced_wall_ms: Option<u64>,
    /// The system sound's levels of the last [`SpeechConfig::echo_window_ms`].
    recent_system: std::collections::VecDeque<(Instant, f32)>,
    /// The person speaks (as last said), their last speech, and when `on` was last said.
    me_on: bool,
    me_last: Option<Instant>,
    me_said: Option<Instant>,
    /// The last look, and how long the microphone heard the other side in all with speakers (V23-27: [`Speech::echo_ms`]).
    last_look: Option<Instant>,
    echo_ms: u64,
    /// Headphones were in use at the last look.
    headphones: bool,
}

/// How long the microphone hears the other side in all, with speakers, before headphones are suggested (V23-27).
pub const ECHO_SUGGEST_MS: u64 = 2_000;
/// One look counts for at most this long towards [`Speech::echo_ms`] (a late look after a sleep is not all echo).
const MAX_LOOK_MS: u64 = 250;

/// The longest silence a partial says (a minute).
pub const MAX_SILENCE_MS: u64 = 60_000;

/// dB of an RMS level (0-1); very quiet is very low.
fn db(rms: f32) -> f32 {
    20.0 * rms.max(1e-6).log10()
}

impl Speech {
    /// One look at both channels' levels (RMS 0-1, none for a channel that captured nothing) at `now` (and `wall_ms`, the
    /// wall clock). `headphones`: the output is a headset or earbuds, so the microphone hears only the person. Returns
    /// `me_speaking`'s message when it is due: a change, or a refresh while on.
    pub fn hear(&mut self, now: Instant, wall_ms: u64, mic: Option<f32>, system: Option<f32>, headphones: bool) -> Option<bool> {
        let voice = self.config.voice_rms;
        if system.is_some_and(|s| s >= voice) {
            self.other_voiced = Some(now);
            self.other_voiced_wall_ms = Some(wall_ms);
        }
        // The loudest system sound of the last few hundred milliseconds: its echo in the room is not the person.
        let window = std::time::Duration::from_millis(self.config.echo_window_ms);
        if let Some(level) = system {
            self.recent_system.push_back((now, level));
        }
        while self.recent_system.front().is_some_and(|(at, _)| now.saturating_duration_since(*at) > window) {
            self.recent_system.pop_front();
        }
        let loudest = self.recent_system.iter().map(|(_, l)| *l).fold(None, |m: Option<f32>, l| Some(m.map_or(l, |m| m.max(l))));
        let step = self.last_look.map_or(0, |at| (now.saturating_duration_since(at).as_millis() as u64).min(MAX_LOOK_MS));
        self.last_look = Some(now);
        self.headphones = headphones;
        if !headphones && self.is_echo(mic, loudest) {
            self.echo_ms += step;
        }
        if self.me_speaks(mic, loudest, headphones) {
            self.me_last = Some(now);
        }
        let speaking = self.me_last.is_some_and(|at| now.saturating_duration_since(at).as_millis() as u64 <= self.config.me_hold_ms);
        if speaking != self.me_on {
            self.me_on = speaking;
            self.me_said = Some(now);
            return Some(speaking);
        }
        if speaking && self.me_said.is_none_or(|at| now.saturating_duration_since(at).as_millis() as u64 >= self.config.me_refresh_ms) {
            self.me_said = Some(now);
            return Some(true);
        }
        None
    }

    /// Whether this look is the person speaking (pure): their microphone voiced, and with speakers louder than the other
    /// side's sound (`system`: its loudest of the last few hundred milliseconds) by [`SpeechConfig::me_louder_db`] (the
    /// microphone hears the other side through the speakers too, and their echo trails them).
    pub fn me_speaks(&self, mic: Option<f32>, system: Option<f32>, headphones: bool) -> bool {
        let Some(mic) = mic.filter(|m| *m >= self.config.voice_rms) else { return false };
        if headphones {
            return true;
        }
        match system {
            Some(system) if system >= self.config.voice_rms / 4.0 => db(mic) - db(system) >= self.config.me_louder_db,
            _ => true,
        }
    }

    /// Whether this look is the other side in the microphone (pure, V23-27): the microphone voiced while the other side's
    /// sound (its loudest of the last few hundred milliseconds) is voiced too, and not the person by the speakers' rule
    /// ([`Speech::me_speaks`] without headphones).
    pub fn is_echo(&self, mic: Option<f32>, system: Option<f32>) -> bool {
        let voiced = |level: Option<f32>| level.is_some_and(|l| l >= self.config.voice_rms);
        voiced(mic) && voiced(system) && !self.me_speaks(mic, system, false)
    }

    /// How long the microphone heard the other side in all (ms), while no headphones were in use.
    pub fn echo_ms(&self) -> u64 {
        self.echo_ms
    }

    /// Headphones were in use at the last look.
    pub fn headphones(&self) -> bool {
        self.headphones
    }

    /// Headphones are worth suggesting (pure, V23-27): the microphone heard the other side for [`ECHO_SUGGEST_MS`] in
    /// all, and no headphones are in use now.
    pub fn suggests_headphones(&self) -> bool {
        self.echo_ms >= ECHO_SUGGEST_MS && !self.headphones
    }

    /// How long the other side has been quiet at `now`, at most a minute: none until they were voiced once (their
    /// partials keep the old estimate until then, so a quiet app or a missing system sound never reads as a long pause).
    pub fn other_silence_ms(&self, now: Instant) -> Option<u64> {
        self.other_voiced.map(|at| (now.saturating_duration_since(at).as_millis() as u64).min(MAX_SILENCE_MS))
    }

    /// The other side was voiced at least once (V23-27: until then the card may say it can't hear them).
    pub fn other_heard(&self) -> bool {
        self.other_voiced.is_some()
    }

    /// The other side's last voiced moment on the wall clock (ms): `e2e_ms` counts from it to the first word painted.
    pub fn other_voiced_wall_ms(&self) -> Option<u64> {
        self.other_voiced_wall_ms
    }

    /// The person speaks now (as last said).
    pub fn me_on(&self) -> bool {
        self.me_on
    }
}

/// End to end (V23-25): from the other side's last voiced moment to the first word painted, both on the wall clock;
/// none when either is unknown, the paint came first, or it is more than a minute (another question's).
pub fn e2e_ms(other_voiced_wall_ms: Option<u64>, painted_wall_ms: Option<u64>) -> Option<u64> {
    let (voiced, painted) = (other_voiced_wall_ms?, painted_wall_ms?);
    painted.checked_sub(voiced).filter(|ms| *ms <= 60_000)
}

/// Words that start a question in English, after any lead-in word ([`LEAD_INS`]).
const QUESTION_STARTS: [&str; 24] = [
    "what", "why", "how", "when", "where", "who", "which", "whose", "can", "could", "would", "will", "do", "does", "did", "are",
    "is", "have", "has", "should", "tell", "describe", "explain", "walk",
];
/// Words people put before a question ("so what is…", "and how…").
const LEAD_INS: [&str; 10] = ["so", "and", "okay", "ok", "well", "now", "then", "but", "right", "alright"];
/// Roman Urdu's question words, wherever they are in the sentence ("aap kaise hain", "notice period kitna hai").
const ROMAN_QUESTION_WORDS: [&str; 10] = ["kya", "kaise", "kyun", "kyon", "kab", "kahan", "kaun", "kitna", "kitne", "kitni"];
/// Urdu's, wherever they are.
const URDU_QUESTION_WORDS: [&str; 6] = ["کیا", "کیسے", "کیوں", "کب", "کہاں", "کتنا"];

/// Whether partial words look like a question (pure): a question mark, an English question word first (after a
/// lead-in), or an Urdu or Roman Urdu question word anywhere. The relay decides; this only keeps the early start from
/// going for every pause.
pub fn question_like(text: &str) -> bool {
    let text = text.trim();
    if text.contains('?') || text.contains('؟') {
        return true;
    }
    let words: Vec<String> = text.split_whitespace().map(|w| w.trim_matches(|c: char| !c.is_alphanumeric()).to_lowercase()).collect();
    let first = words.iter().find(|w| !LEAD_INS.contains(&w.as_str()));
    first.is_some_and(|w| QUESTION_STARTS.contains(&w.as_str()))
        || words.iter().any(|w| ROMAN_QUESTION_WORDS.contains(&w.as_str()) || URDU_QUESTION_WORDS.contains(&w.as_str()))
}

/// Turns of one Live Assist session, per side, and who speaks.
#[derive(Default)]
pub struct TurnFeeder {
    me: Open,
    other: Open,
    pub speech: Speech,
    /// The relay takes `me_speaking` (its `ready.features` lists it): until then it is never sent.
    pub me_speaking: bool,
}

fn side(channel: AudioChannel) -> Channel {
    match channel {
        AudioChannel::Mic => Channel::Me,
        AudioChannel::System => Channel::Other,
    }
}

impl TurnFeeder {
    fn open(&mut self, channel: Channel) -> &mut Open {
        match channel {
            Channel::Me => &mut self.me,
            Channel::Other => &mut self.other,
        }
    }

    fn turn_id(channel: Channel, number: u32) -> String {
        format!("{}-{}", if channel == Channel::Me { "m" } else { "o" }, number)
    }

    /// A partial of the current turn: a `turn_partial` for the other person; none for the microphone (never a
    /// trigger) or for empty words.
    pub fn partial(&mut self, channel: AudioChannel, text: &str, now: Instant) -> Option<ClientMessage> {
        self.hear_partial(channel, text, now).relay
    }

    /// The early start (pure but for the turn it marks): the other side's open turn looks like a question and they have
    /// been quiet [`SpeechConfig::early_start_ms`] by the levels: its partial goes again with that silence, once a turn.
    pub fn early_start(&mut self, now: Instant) -> Option<ClientMessage> {
        let silence_ms = self.speech.other_silence_ms(now)?;
        let wait = self.speech.config.early_start_ms;
        let open = &mut self.other;
        let (text, _) = open.words.as_ref()?;
        if open.early_sent || silence_ms < wait || !question_like(text) {
            return None;
        }
        open.early_sent = true;
        let turn_id = Self::turn_id(Channel::Other, open.number);
        Some(ClientMessage::TurnPartial(Turn { turn_id, channel: Channel::Other, text: text.clone(), language: None, start_ms: None, end_ms: None, silence_ms: Some(silence_ms) }))
    }

    /// One look at the levels (about every 50 ms): `me_speaking` when it is due (only to a relay that takes it), and the
    /// early start's partial when a question-like turn paused long enough.
    pub fn tick(&mut self, now: Instant, wall_ms: u64, mic: Option<f32>, system: Option<f32>, headphones: bool) -> Vec<ClientMessage> {
        let mut out = Vec::new();
        if let Some(on) = self.speech.hear(now, wall_ms, mic, system, headphones)
            && self.me_speaking
        {
            out.push(ClientMessage::MeSpeaking { on });
        }
        out.extend(self.early_start(now));
        out
    }

    /// A partial for the relay (the other person's only) and for the card (both sides).
    pub fn hear_partial(&mut self, channel: AudioChannel, text: &str, now: Instant) -> Heard {
        let channel = side(channel);
        let text = text.trim();
        if text.is_empty() {
            return Heard::default();
        }
        // Real silence once the other side was voiced (theirs only: the microphone's partials never go out).
        let real = if channel == Channel::Other { self.speech.other_silence_ms(now) } else { None };
        let open = self.open(channel);
        if open.words.is_none() {
            open.number += 1;
        }
        let (approximation, changed) = match &open.words {
            Some((words, since)) if words == text => (now.saturating_duration_since(*since).as_millis() as u64, false),
            _ => {
                open.words = Some((text.to_string(), now));
                open.early_sent = false;
                (0, true)
            }
        };
        // Words that just changed mean they still speak: never a longer pause than the words' own age, whatever the
        // levels say (their sound may no longer reach the capture).
        let silence_ms = match real {
            Some(real) if changed => real.min(approximation),
            Some(real) => real,
            None => approximation,
        }
        .min(MAX_SILENCE_MS);
        let turn_id = Self::turn_id(channel, open.number);
        let card = CardTurn { turn_id: turn_id.clone(), channel, text: text.to_string(), is_final: false, start_ms: None, end_ms: None };
        // The microphone never triggers a suggestion: its partials stay on the card.
        let relay = (channel == Channel::Other).then(|| ClientMessage::TurnPartial(Turn { turn_id, channel, text: text.to_string(), language: None, start_ms: None, end_ms: None, silence_ms: Some(silence_ms) }));
        Heard { relay, card: Some(card) }
    }

    /// The turn's final words, on the recording's clock: a `turn_final` for either side (the microphone's as context);
    /// the turn closes.
    pub fn finished(&mut self, channel: AudioChannel, text: &str, start_ms: u64, end_ms: u64) -> Option<ClientMessage> {
        self.hear_final(channel, text, start_ms, end_ms).relay
    }

    /// A final for the relay (both sides) and for the card.
    pub fn hear_final(&mut self, channel: AudioChannel, text: &str, start_ms: u64, end_ms: u64) -> Heard {
        let channel = side(channel);
        let text = text.trim();
        let open = self.open(channel);
        // A final without partials before it is a turn of its own.
        if open.words.is_none() {
            open.number += 1;
        }
        let turn_id = Self::turn_id(channel, open.number);
        open.words = None;
        open.early_sent = false;
        if text.is_empty() {
            return Heard::default();
        }
        let card = CardTurn { turn_id: turn_id.clone(), channel, text: text.to_string(), is_final: true, start_ms: Some(start_ms), end_ms: Some(end_ms) };
        let relay = ClientMessage::TurnFinal(Turn { turn_id, channel, text: text.to_string(), language: None, start_ms: Some(start_ms), end_ms: Some(end_ms), silence_ms: None });
        Heard { relay: Some(relay), card: Some(card) }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::Duration;

    fn json(message: Option<ClientMessage>) -> serde_json::Value {
        serde_json::from_str(&message.expect("a message").frame(1)).unwrap()
    }

    #[test]
    fn the_other_person_s_partials_and_final_share_a_turn_and_the_next_turn_counts_on() {
        let mut feeder = TurnFeeder::default();
        let t0 = Instant::now();
        let first = json(feeder.partial(AudioChannel::System, "so what is", t0));
        assert_eq!((first["turn_id"].as_str(), first["channel"].as_str(), first["silence_ms"].as_u64()), (Some("o-1"), Some("other"), Some(0)));
        // The same words again 140 ms later: they have been still that long.
        let still = json(feeder.partial(AudioChannel::System, "so what is", t0 + Duration::from_millis(140)));
        assert_eq!(still["silence_ms"], 140);
        let more = json(feeder.partial(AudioChannel::System, "so what is your notice", t0 + Duration::from_millis(300)));
        assert_eq!((more["turn_id"].as_str(), more["silence_ms"].as_u64()), (Some("o-1"), Some(0)));
        let done = json(feeder.finished(AudioChannel::System, "So what is your notice period?", 81_200, 86_400));
        assert_eq!(done, serde_json::json!({"type": "turn_final", "seq": 1, "turn_id": "o-1", "channel": "other", "text": "So what is your notice period?", "start_ms": 81200, "end_ms": 86400}));
        let next = json(feeder.partial(AudioChannel::System, "and", t0 + Duration::from_secs(5)));
        assert_eq!(next["turn_id"], "o-2");
        // A final with no partials before it is a turn of its own.
        assert_eq!(json(feeder.finished(AudioChannel::System, "and your salary?", 90_000, 91_000))["turn_id"], "o-2");
        assert_eq!(json(feeder.finished(AudioChannel::System, "Thanks.", 92_000, 92_500))["turn_id"], "o-3");
    }

    #[test]
    fn the_microphone_never_triggers_its_finished_turns_are_context() {
        let mut feeder = TurnFeeder::default();
        assert!(feeder.partial(AudioChannel::Mic, "my notice is", Instant::now()).is_none(), "no partial of mine goes out");
        let mine = json(feeder.finished(AudioChannel::Mic, "My notice is one month.", 87_000, 89_000));
        assert_eq!((mine["type"].as_str(), mine["turn_id"].as_str(), mine["channel"].as_str()), (Some("turn_final"), Some("m-1"), Some("me")));
        // The sides count apart.
        assert_eq!(json(feeder.partial(AudioChannel::System, "okay", Instant::now()))["turn_id"], "o-1");
    }

    #[test]
    fn the_card_hears_both_sides_partials_and_finals_with_one_turn_id() {
        let mut feeder = TurnFeeder::default();
        let mine = feeder.hear_partial(AudioChannel::Mic, "my notice", Instant::now());
        assert!(mine.relay.is_none(), "never a trigger");
        let card = mine.card.expect("on the card");
        assert_eq!((card.turn_id.as_str(), card.channel, card.is_final), ("m-1", Channel::Me, false));
        let done = feeder.hear_final(AudioChannel::Mic, "My notice is one month.", 1_000, 2_000);
        assert_eq!(done.card.map(|c| (c.turn_id, c.is_final)), Some(("m-1".to_string(), true)), "the same turn");
        assert!(matches!(done.relay, Some(ClientMessage::TurnFinal(_))), "as context");
        let theirs = feeder.hear_partial(AudioChannel::System, "and", Instant::now());
        assert!(matches!(theirs.relay, Some(ClientMessage::TurnPartial(_))));
        assert_eq!(theirs.card.map(|c| c.turn_id), Some("o-1".to_string()));
        assert!(!format!("{:?}", feeder.hear_final(AudioChannel::System, "SECRET words", 3_000, 4_000)).contains("SECRET"));
    }

    #[test]
    fn empty_words_send_nothing() {
        let mut feeder = TurnFeeder::default();
        assert!(feeder.partial(AudioChannel::System, "  ", Instant::now()).is_none());
        assert!(feeder.finished(AudioChannel::System, "", 0, 0).is_none());
    }

    /// A level fixture (tests/fixtures/levels): its frames (ms, microphone RMS, system RMS) and whether headphones.
    fn fixture(name: &str) -> (serde_json::Value, Vec<(u64, f32, f32)>) {
        let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/fixtures/levels").join(name);
        let value: serde_json::Value = serde_json::from_str(&std::fs::read_to_string(path).unwrap()).unwrap();
        let frames = value["frames"].as_array().unwrap().iter().map(|f| (f[0].as_u64().unwrap(), f[1].as_f64().unwrap() as f32, f[2].as_f64().unwrap() as f32)).collect();
        (value, frames)
    }

    /// Plays a fixture into a feeder that takes `me_speaking`: every message with the ms it went at.
    fn play(feeder: &mut TurnFeeder, name: &str, t0: Instant, mut at: impl FnMut(&mut TurnFeeder, u64)) -> Vec<(u64, ClientMessage)> {
        let (value, frames) = fixture(name);
        let headphones = value["headphones"].as_bool().unwrap();
        let mut out = Vec::new();
        for (ms, mic, system) in frames {
            at(feeder, ms);
            for m in feeder.tick(t0 + Duration::from_millis(ms), 1_000_000 + ms, Some(mic), Some(system), headphones) {
                out.push((ms, m));
            }
        }
        out
    }

    fn me_speaking(sent: &[(u64, ClientMessage)]) -> Vec<(u64, bool)> {
        sent.iter().filter_map(|(ms, m)| match m {
            ClientMessage::MeSpeaking { on } => Some((*ms, *on)),
            _ => None,
        }).collect()
    }

    #[test]
    fn with_speakers_the_other_side_in_the_microphone_never_counts_as_the_person() {
        let mut feeder = TurnFeeder { me_speaking: true, ..TurnFeeder::default() };
        let sent = play(&mut feeder, "speakers_other_talking.json", Instant::now(), |_, _| {});
        assert_eq!(me_speaking(&sent), [], "me_speaking stays off");
        assert!(!feeder.speech.me_on());
    }

    #[test]
    fn with_speakers_the_person_talking_over_a_quiet_other_side_turns_on_within_300_ms() {
        let mut feeder = TurnFeeder { me_speaking: true, ..TurnFeeder::default() };
        let sent = me_speaking(&play(&mut feeder, "speakers_me_over_quiet_other.json", Instant::now(), |_, _| {}));
        let (at, on) = sent[0];
        assert!(on && (1_000..=1_300).contains(&at), "on at {at} ms");
        // Refreshed while it goes on past 2 s (the relay holds one about 4 s), then off after the hold.
        let ons: Vec<u64> = sent.iter().filter(|(_, on)| *on).map(|(at, _)| *at).collect();
        assert!(ons.len() >= 2 && ons[1] - ons[0] >= 2_000 && ons[1] - ons[0] <= 2_100, "{sent:?}");
        assert!(sent.last().is_some_and(|(at, on)| !on && (4_000..=4_500).contains(at)), "{sent:?}");
    }

    #[test]
    fn with_speakers_the_echo_trailing_the_other_side_never_counts_as_the_person() {
        let mut feeder = TurnFeeder { me_speaking: true, ..TurnFeeder::default() };
        let sent = play(&mut feeder, "speakers_echo_tail.json", Instant::now(), |_, _| {});
        assert_eq!(me_speaking(&sent), [], "the 150 ms echo after their question is theirs");
    }

    #[test]
    fn with_speakers_the_other_side_in_the_microphone_counts_as_echo_and_suggests_headphones() {
        let mut feeder = TurnFeeder::default();
        play(&mut feeder, "speakers_other_talking.json", Instant::now(), |_, _| {});
        let echo = feeder.speech.echo_ms();
        assert!((2_000..=3_000).contains(&echo), "3 s of their voice in the microphone: {echo} ms");
        assert!(feeder.speech.suggests_headphones());
        // The person talking over a quiet other side, or a quiet app: no echo. A question of 1.5 s with its tail: some,
        // not yet enough to suggest anything.
        for (name, most) in [("speakers_me_over_quiet_other.json", 0), ("system_never_voiced.json", 0), ("speakers_echo_tail.json", ECHO_SUGGEST_MS - 1)] {
            let mut feeder = TurnFeeder::default();
            play(&mut feeder, name, Instant::now(), |_, _| {});
            assert!(feeder.speech.echo_ms() <= most && !feeder.speech.suggests_headphones(), "{name}: {}", feeder.speech.echo_ms());
        }
        // Headphones: the microphone never hears the other side, so nothing is counted or suggested.
        let mut worn = TurnFeeder::default();
        let (_, frames) = fixture("speakers_other_talking.json");
        let t0 = Instant::now();
        for (ms, mic, system) in &frames {
            let _ = worn.tick(t0 + Duration::from_millis(*ms), *ms, Some(*mic), Some(*system), true);
        }
        assert_eq!(worn.speech.echo_ms(), 0);
        assert!(!worn.speech.suggests_headphones() && worn.speech.headphones());
        // Put on after the echo: not suggested any more.
        let mut later = TurnFeeder::default();
        play(&mut later, "speakers_other_talking.json", t0, |_, _| {});
        let _ = later.tick(t0 + Duration::from_secs(4), 4_000, None, None, true);
        assert!(!later.speech.suggests_headphones(), "headphones in use now");
        // A late look (the loop slept) counts at most a quarter second.
        let mut slow = Speech::default();
        slow.hear(t0, 0, Some(0.03), Some(0.08), false);
        slow.hear(t0 + Duration::from_secs(5), 5_000, Some(0.03), Some(0.08), false);
        assert_eq!(slow.echo_ms(), 250);
    }

    #[test]
    fn while_the_other_side_was_never_voiced_partials_keep_the_old_estimate_capped_at_a_minute() {
        let mut feeder = TurnFeeder::default();
        let t0 = Instant::now();
        let mut said = Vec::new();
        let sent = play(&mut feeder, "system_never_voiced.json", t0, |f, ms| {
            if ms == 500 || ms == 800 {
                said.push(f.partial(AudioChannel::System, "what is your notice period", t0 + Duration::from_millis(ms)));
            }
        });
        let silences: Vec<Option<u64>> = said.iter().map(|m| match m {
            Some(ClientMessage::TurnPartial(t)) => t.silence_ms,
            _ => None,
        }).collect();
        assert_eq!(silences, [Some(0), Some(300)], "the words' age, never a made-up pause");
        assert!(sent.iter().all(|(_, m)| !matches!(m, ClientMessage::TurnPartial(_))), "no early start without real silence");
        // Never more than a minute, whatever the words' age.
        let mut old = TurnFeeder::default();
        let _ = old.partial(AudioChannel::System, "so", t0);
        let late = old.partial(AudioChannel::System, "so", t0 + Duration::from_secs(600));
        assert!(matches!(late, Some(ClientMessage::TurnPartial(Turn { silence_ms: Some(60_000), .. }))));
    }

    #[test]
    fn with_headphones_the_person_talking_turns_on_within_300_ms_and_off_after_the_hold() {
        let mut feeder = TurnFeeder { me_speaking: true, ..TurnFeeder::default() };
        let sent = me_speaking(&play(&mut feeder, "headphones_me_talking.json", Instant::now(), |_, _| {}));
        let (at, on) = sent[0];
        assert!(on && (1_000..=1_300).contains(&at), "on at {at} ms, the other side's sound in the ears never mattering");
        // Ends 400 ms after their speech stops.
        let mut quiet = TurnFeeder { me_speaking: true, ..TurnFeeder::default() };
        let t0 = Instant::now();
        assert_eq!(quiet.speech.hear(t0, 0, Some(0.05), Some(0.0), true), Some(true));
        assert_eq!(quiet.speech.hear(t0 + Duration::from_millis(300), 300, Some(0.0), Some(0.0), true), None, "held");
        assert_eq!(quiet.speech.hear(t0 + Duration::from_millis(450), 450, Some(0.0), Some(0.0), true), Some(false));
        // Never sent to a relay that doesn't take it.
        let mut older = TurnFeeder::default();
        assert!(me_speaking(&play(&mut older, "headphones_me_talking.json", Instant::now(), |_, _| {})).is_empty());
    }

    #[test]
    fn the_early_start_fires_on_a_real_pause_after_a_question_and_once() {
        let mut feeder = TurnFeeder::default();
        let t0 = Instant::now();
        let mut during = None;
        let sent = play(&mut feeder, "other_pauses_after_question.json", t0, |f, ms| {
            if ms == 1_400 {
                // A question-like partial while they still speak: the levels' silence then (one look ago at most).
                let first = f.partial(AudioChannel::System, "so what is your notice period", t0 + Duration::from_millis(ms));
                assert!(matches!(first, Some(ClientMessage::TurnPartial(Turn { silence_ms: Some(s), .. })) if s <= 100));
            }
            if ms == 1_800 {
                // The same words again during the pause carry the real silence, not the words' age.
                during = f.partial(AudioChannel::System, "so what is your notice period", t0 + Duration::from_millis(ms));
            }
        });
        assert!(matches!(during, Some(ClientMessage::TurnPartial(Turn { silence_ms: Some(s), .. })) if (300..=400).contains(&s)), "{during:?}");
        let partials: Vec<(u64, u64)> = sent.iter().filter_map(|(ms, m)| match m {
            ClientMessage::TurnPartial(t) => Some((*ms, t.silence_ms.unwrap())),
            _ => None,
        }).collect();
        // Quiet from 1500 ms: the partial goes again 150-250 ms into the pause, with that silence, once.
        assert_eq!(partials.len(), 1, "{partials:?}");
        let (at, silence) = partials[0];
        assert!((1_650..=1_750).contains(&at) && (150..=250).contains(&silence), "{at} ms, silence {silence}");

    }

    #[test]
    fn new_words_never_say_a_pause_the_levels_alone_would() {
        let mut feeder = TurnFeeder::default();
        let t0 = Instant::now();
        let at = |ms: u64| t0 + Duration::from_millis(ms);
        let silence = |m: Option<ClientMessage>| match m {
            Some(ClientMessage::TurnPartial(t)) => t.silence_ms,
            other => panic!("{other:?}"),
        };
        // Voiced once, then the levels read quiet for 2 s (their sound no longer reaches the capture), while words come.
        feeder.speech.hear(t0, 0, Some(0.0), Some(0.05), false);
        feeder.speech.hear(at(2_000), 2_000, Some(0.0), Some(0.0), false);
        assert_eq!(silence(feeder.partial(AudioChannel::System, "so tell me", at(2_000))), Some(0), "new words: they still speak");
        assert_eq!(silence(feeder.partial(AudioChannel::System, "so tell me about", at(2_500))), Some(0));
        // The same words again: the real silence, as before.
        assert_eq!(silence(feeder.partial(AudioChannel::System, "so tell me about", at(3_000))), Some(3_000));
    }

    #[test]
    fn a_pause_after_words_that_are_no_question_starts_nothing() {
        let mut feeder = TurnFeeder::default();
        let t0 = Instant::now();
        let sent = play(&mut feeder, "other_pauses_after_question.json", t0, |f, ms| {
            if ms == 1_400 {
                let _ = f.partial(AudioChannel::System, "okay that sounds good", t0 + Duration::from_millis(ms));
            }
        });
        assert!(sent.iter().all(|(_, m)| !matches!(m, ClientMessage::TurnPartial(_))));
        assert!(question_like("What is your notice period") && question_like("so what is your notice period") && question_like("aap kaise hain"));
        assert!(question_like("notice period kitna hai") && question_like("notice period?") && question_like("آپ کیسے ہیں"));
        assert!(!question_like("okay great") && !question_like("so that is fine"));
    }

    #[test]
    fn end_to_end_counts_from_the_other_side_s_last_voiced_moment_to_the_first_word_painted() {
        assert_eq!(e2e_ms(Some(10_000), Some(11_150)), Some(1_150));
        assert_eq!(e2e_ms(None, Some(11_150)), None);
        assert_eq!(e2e_ms(Some(10_000), Some(9_000)), None, "painted before: another question's");
        assert_eq!(e2e_ms(Some(10_000), Some(80_000)), None, "more than a minute: not this answer's");
        let mut speech = Speech::default();
        let t0 = Instant::now();
        speech.hear(t0, 5_000, Some(0.0), Some(0.05), false);
        speech.hear(t0 + Duration::from_millis(50), 5_050, Some(0.0), Some(0.0), false);
        assert_eq!(speech.other_voiced_wall_ms(), Some(5_000));
    }


    #[test]
    fn the_levels_are_looked_at_every_50_ms_in_a_session_and_the_card_stays_built_for_it() {
        let module = include_str!("mod.rs");
        let speech = &module[module.find("pub fn spawn_speech(").unwrap()..];
        assert!(speech.contains("state.capture.levels_between(wall.saturating_sub(100), wall)"));
        assert!(speech.contains("crate::lifecycle::keep_card_warm(&app, keep);"));
        assert_eq!(super::super::SPEECH_TICK, Duration::from_millis(50));
        assert!(include_str!("../lib.rs").contains("assist::spawn_speech(handle.clone());"));
        // `me_speaking` only to a relay whose ready lists it.
        assert!(include_str!("live.rs").contains("r.turns.me_speaking = me_speaking;"));
        // The card kept built for the session is let go when it ends.
        assert_eq!(crate::lifecycle::card_warm_change(false, true), Some(true));
        assert_eq!(crate::lifecycle::card_warm_change(true, false), Some(false));
        assert_eq!(crate::lifecycle::card_warm_change(true, true), None);
        // Headphones when the system says nothing of the device's type: a Bluetooth device, or one named a headset or
        // headphones (audio/devices.rs has the type's own cases).
        use crate::audio::devices::headphones_in_use;
        use crate::audio::platform::{OutputDevice, OutputForm};
        let out = |name: &str, bluetooth: bool| OutputDevice { name: name.into(), bluetooth, form: OutputForm::Unknown };
        assert!(headphones_in_use(Some(&out("AirPods Pro", true))));
        assert!(headphones_in_use(Some(&out("Headphones (Realtek USB Audio)", false))));
        assert!(!headphones_in_use(Some(&out("MacBook Pro Speakers", false))));
        assert!(!headphones_in_use(Some(&out("Speakers (Realtek High Definition Audio)", false))));
        assert!(!headphones_in_use(None));
        // Read off the async runtime, about every 5 s in a session; the loop sleeps a second while none runs.
        assert!(speech.contains("spawn_blocking(crate::audio::devices::headphones_now)"));
        assert_eq!(super::super::speech_sleep(false), Duration::from_secs(1));
        assert_eq!(super::super::speech_sleep(true), Duration::from_millis(50));
        // The voice level is the stream's own.
        assert_eq!(SpeechConfig::default().voice_rms, (crate::stt::stream::VOICE_RMS / 32_768.0) as f32);
        // End to end goes with the shown report (an automatic answer's only: live.rs `shown_e2e`).
        let live = include_str!("live.rs");
        assert!(live.contains("then(|| super::turns::e2e_ms(other_voiced_wall_ms, painted_wall_ms))"));
    }

}
