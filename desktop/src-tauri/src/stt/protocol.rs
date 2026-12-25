//! Pure parsers for provider streaming messages (unit-tested with fixtures in Phase 4).
//! AssemblyAI v3: docs/research/stt-assemblyai.md R3. ElevenLabs realtime: docs/research/stt-elevenlabs.md R8.

use std::collections::VecDeque;
use std::time::{Duration, Instant};

use serde_json::Value;

#[derive(Clone, Debug, PartialEq)]
pub enum SttEvent {
    /// Provider accepted the session; send init messages now.
    Started,
    /// Interim text for the current turn (replaces the previous partial).
    Partial { text: String },
    /// Final text for a turn; times are ms from stream start when the provider reports them.
    Final { text: String, start_ms: Option<u64>, end_ms: Option<u64> },
    /// Session ended (after Terminate).
    Terminated,
    Error(String),
    /// The words behind the captions, only from a stream that keeps them (`stream::SessionOptions::words`): the line so far or, closed,
    /// the whole line. With `captioned` the line's Partial or Final comes right after it; without, only its translation
    /// or its settled words changed, and no caption follows. No window ever gets it.
    Line(Box<HeardLine>),
    /// More of the translation of a line that is closed already: all of it so far, never the next line's.
    Translated { line: u64, translation: HeardTranslation },
}

/// One word as an engine heard it, with what the engine sent about it. A missing field was not sent: not known, never a
/// guess.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct HeardWord {
    pub text: String,
    /// From the start of the stream (from the start of the recording once `heard` has it).
    pub start_ms: Option<u64>,
    pub end_ms: Option<u64>,
    /// 0 to 1.
    pub conf: Option<f64>,
    pub lang: Option<String>,
    pub speaker: Option<String>,
}

/// One word of an engine's own translation. It has no time of its own; `after` is how many words of the line had been
/// heard when it came (all of them: `usize::MAX`).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct TranslatedWord {
    pub text: String,
    pub after: usize,
}

/// An engine's own translation of a line.
#[derive(Clone, Default, PartialEq, Eq)]
pub struct HeardTranslation {
    pub words: Vec<TranslatedWord>,
    /// How many of them, from the first, will not change any more.
    pub fixed: usize,
    /// Everything of it that is settled, as one text: also a last word that may still go on.
    pub text: String,
    /// Nothing more of it is expected (nor was, for a line that is in the reader's language already).
    pub whole: bool,
}

/// One line as a stream hears it: all its words so far.
#[derive(Clone, Default, PartialEq)]
pub struct HeardLine {
    /// The line's number in its stream, from 1.
    pub n: u64,
    pub words: Vec<HeardWord>,
    /// How many of them, from the first, will not change any more.
    pub fixed: usize,
    /// None: this stream translates nothing.
    pub translation: Option<HeardTranslation>,
    pub closed: bool,
    pub captioned: bool,
}

// What people say never reaches a log or a panic message by accident: counts only.
impl std::fmt::Debug for HeardTranslation {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "HeardTranslation({} words, {} fixed, whole: {})", self.words.len(), self.fixed, self.whole)
    }
}

impl std::fmt::Debug for HeardLine {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "HeardLine({}, {} words, {} fixed, closed: {}, captioned: {}, {:?})", self.n, self.words.len(), self.fixed, self.closed, self.captioned, self.translation)
    }
}

pub fn parse_assemblyai(raw: &str) -> Option<SttEvent> {
    let v: Value = serde_json::from_str(raw).ok()?;
    match v.get("type")?.as_str()? {
        "Begin" => Some(SttEvent::Started),
        "Turn" => {
            let text = v.get("transcript").and_then(Value::as_str).unwrap_or("").trim().to_string();
            let end_of_turn = v.get("end_of_turn").and_then(Value::as_bool).unwrap_or(false);
            let formatted = v.get("turn_is_formatted").and_then(Value::as_bool).unwrap_or(false);
            if end_of_turn && formatted {
                let words = v.get("words").and_then(Value::as_array);
                let start_ms = words.and_then(|w| w.first()).and_then(|w| w.get("start")).and_then(Value::as_u64);
                let end_ms = words.and_then(|w| w.last()).and_then(|w| w.get("end")).and_then(Value::as_u64);
                if text.is_empty() { None } else { Some(SttEvent::Final { text, start_ms, end_ms }) }
            } else if end_of_turn {
                None // unformatted final; the formatted one follows
            } else {
                Some(SttEvent::Partial { text })
            }
        }
        "Termination" => Some(SttEvent::Terminated),
        "Error" => Some(SttEvent::Error(v.get("error").and_then(Value::as_str).unwrap_or("streaming error").to_string())),
        _ => None,
    }
}

/// The billed length of an AssemblyAI session: `session_duration_seconds` of its `Termination` message
/// (docs/research/stt-assemblyai.md R3; docs/API.md `POST /api/usage` "streamed_ms"). `None` for any other message.
pub fn assemblyai_session_seconds(raw: &str) -> Option<u64> {
    let v: Value = serde_json::from_str(raw).ok()?;
    if v.get("type")?.as_str()? != "Termination" {
        return None;
    }
    let seconds = v.get("session_duration_seconds")?;
    seconds.as_u64().or_else(|| seconds.as_f64().filter(|s| s.is_finite() && *s >= 0.0).map(|s| s.ceil() as u64))
}

pub fn parse_elevenlabs(raw: &str) -> Option<SttEvent> {
    let v: Value = serde_json::from_str(raw).ok()?;
    let kind = v.get("message_type")?.as_str()?;
    let text = || v.get("text").and_then(Value::as_str).unwrap_or("").trim().to_string();
    match kind {
        "session_started" => Some(SttEvent::Started),
        "partial_transcript" => {
            let t = text();
            if t.is_empty() { None } else { Some(SttEvent::Partial { text: t }) }
        }
        "committed_transcript" | "committed_transcript_with_timestamps" => {
            let t = text();
            if t.is_empty() {
                return None;
            }
            let words = v.get("words").and_then(Value::as_array);
            let secs = |w: Option<&Value>, k: &str| w.and_then(|w| w.get(k)).and_then(Value::as_f64).map(|s| (s * 1000.0).round() as u64);
            Some(SttEvent::Final { text: t, start_ms: secs(words.and_then(|w| w.first()), "start"), end_ms: secs(words.and_then(|w| w.last()), "end") })
        }
        k if v.get("error").is_some() || k.contains("error") => {
            Some(SttEvent::Error(v.get("error").and_then(Value::as_str).unwrap_or(k).to_string()))
        }
        _ => None,
    }
}

/// The words behind the captions of one AssemblyAI or ElevenLabs stream, told as [`SttEvent::Line`] right before their
/// caption (`stream`), when the stream keeps its words. These engines say of a turn only what it is now,
/// so nothing but the turn's number is kept between two messages.
#[derive(Debug)]
pub struct TurnWords {
    keep: bool,
    closed: u64,
}

impl TurnWords {
    pub fn new(keep_words: bool) -> Self {
        Self { keep: keep_words, closed: 0 }
    }

    /// The words of `raw`, the message that became `caption` ([`parse_assemblyai`], [`parse_elevenlabs`]). Both name their
    /// fields alike; AssemblyAI counts in milliseconds and says how sure it is, ElevenLabs counts in seconds and says it
    /// as a logarithm. None: `caption` is no caption, or this stream doesn't keep its words.
    pub fn of(&mut self, raw: &str, caption: &SttEvent) -> Option<SttEvent> {
        let (text, closed) = match caption {
            _ if !self.keep => return None,
            SttEvent::Partial { text } if !text.trim().is_empty() => (text, false),
            SttEvent::Final { text, .. } => (text, true),
            _ => return None,
        };
        let message: Value = serde_json::from_str(raw).ok()?;
        let seconds = message.get("message_type").is_some();
        let name = |of: &Value, key: &str| of.get(key).and_then(Value::as_str).filter(|name| !name.is_empty()).map(str::to_string);
        let lang = name(&message, "language_code").map(|lang| two_letters(&lang));
        let turn_speaker = name(&message, "speaker_label");
        let time = |word: &Value, key: &str| {
            let at = word.get(key).and_then(Value::as_f64).filter(|at| at.is_finite() && *at >= 0.0)?;
            Some((if seconds { at * 1_000.0 } else { at }).round() as u64)
        };
        let mut words = Vec::new();
        let mut fixed = 0;
        for word in message.get("words").and_then(Value::as_array).into_iter().flatten() {
            let kind = word.get("type").and_then(Value::as_str).unwrap_or("word");
            let Some(text) = word.get("text").and_then(Value::as_str).map(str::trim).filter(|text| kind == "word" && !text.is_empty()) else { continue };
            let sure = word.get("confidence").and_then(Value::as_f64).or_else(|| word.get("logprob").and_then(Value::as_f64).map(f64::exp));
            if fixed == words.len() && word.get("word_is_final").and_then(Value::as_bool).unwrap_or(false) {
                fixed += 1;
            }
            words.push(HeardWord {
                text: text.to_string(),
                start_ms: time(word, "start"),
                end_ms: time(word, "end"),
                conf: sure.filter(|sure| (0.0..=1.0).contains(sure)),
                lang: lang.clone(),
                speaker: name(word, "speaker").or_else(|| name(word, "speaker_id")).or_else(|| turn_speaker.clone()),
            });
        }
        let known = words.len();
        let words = as_written(text, words, lang.as_deref());
        // Settled words are counted in the engine's list: they hold only while the text has the same ones.
        let fixed = if closed { words.len() } else if words.len() == known { fixed } else { 0 };
        let n = self.closed + 1;
        self.closed += u64::from(closed);
        Some(SttEvent::Line(Box::new(HeardLine { n, words, fixed, translation: None, closed, captioned: true })))
    }
}

/// A language by its two letters: ElevenLabs may say "eng".
fn two_letters(lang: &str) -> String {
    match lang {
        "eng" => "en",
        "ara" => "ar",
        "urd" => "ur",
        "hin" => "hi",
        lang => lang,
    }
    .to_string()
}

/// The words of `text`, each with what the engine sent about it. An engine lists the words of its text one by one, but may
/// write the text anew ("fifteen thousand" as "15,000"): what stands between two words that are the same then has the time
/// of what stood there, and only the times that are known.
fn as_written(text: &str, heard: Vec<HeardWord>, lang: Option<&str>) -> Vec<HeardWord> {
    let same = |a: &str, b: &str| {
        let bare = |word: &str| word.chars().filter(|c| c.is_alphanumeric()).flat_map(char::to_lowercase).collect::<String>();
        a == b || (!bare(a).is_empty() && bare(a) == bare(b))
    };
    let written: Vec<&str> = text.split_whitespace().collect();
    let as_text = |text: &str, word: &HeardWord| HeardWord { text: text.to_string(), ..word.clone() };
    if written.len() == heard.len() {
        return written.iter().zip(&heard).map(|(text, word)| as_text(text, word)).collect();
    }
    let mut words = Vec::with_capacity(written.len());
    let (mut at, mut from) = (0, 0);
    while at < written.len() {
        // The next word that is the same in both, not far away.
        let next = (at..written.len()).flat_map(|w| (from..heard.len()).map(move |h| (w, h))).filter(|(w, h)| w - at + h - from <= 12 && same(written[*w], &heard[*h].text)).min_by_key(|(w, h)| w - at + h - from);
        let (upto, to) = next.unwrap_or((written.len(), heard.len()));
        let (here, there) = (&written[at..upto], &heard[from..to]);
        for (i, text) in here.iter().enumerate() {
            let sure = there.iter().filter_map(|word| word.conf).min_by(f64::total_cmp);
            words.push(match (here.len() == there.len(), there.first(), there.last()) {
                (true, ..) => as_text(text, &there[i]),
                (false, Some(first), Some(last)) => HeardWord {
                    text: text.to_string(),
                    start_ms: if i == 0 { first.start_ms } else { None },
                    end_ms: if i + 1 == here.len() { last.end_ms } else { None },
                    conf: sure,
                    lang: first.lang.clone(),
                    speaker: first.speaker.clone(),
                },
                _ => HeardWord { text: text.to_string(), lang: lang.map(str::to_string), ..HeardWord::default() },
            });
        }
        if upto < written.len() {
            words.push(as_text(written[upto], &heard[to]));
        }
        (at, from) = (upto + 1, (to + 1).min(heard.len()));
    }
    words
}

/// ElevenLabs audio frame: base64 PCM in a JSON text message.
pub fn elevenlabs_audio_message(pcm: &[u8], commit: bool) -> String {
    use base64::Engine;
    serde_json::json!({
        "message_type": "input_audio_chunk",
        "audio_base_64": base64::engine::general_purpose::STANDARD.encode(pcm),
        "commit": commit,
        "sample_rate": 16000
    })
    .to_string()
}

pub const ASSEMBLYAI_TERMINATE: &str = r#"{"type":"Terminate"}"#;

/// AssemblyAI v3: resets the session's inactivity timer during silence, so it is never closed (3006) and reopened.
pub const ASSEMBLYAI_KEEPALIVE: &str = r#"{"type":"KeepAlive"}"#;

/// The provider's own words in an error message (`{"type":"Error","error":"…"}` or a bare `{"error":"…"}`), kept only
/// to tell a refusal's reason; never shown.
pub fn provider_error_text(raw: &str) -> Option<String> {
    let v: Value = serde_json::from_str(raw).ok()?;
    let error = v.get("error")?.as_str()?.trim();
    (!error.is_empty()).then(|| error.to_string())
}

/// AssemblyAI v3: ends the current turn now, so its text comes back as a final (docs/research/stt-assemblyai.md 2.6).
pub const ASSEMBLYAI_FORCE_ENDPOINT: &str = r#"{"type":"ForceEndpoint"}"#;

/// Soniox's real-time stream (`soniox_rt`, the CA-A9 fallback when AssemblyAI is busy): the stream Live Translate
/// speaks (`translate::protocol`), without translation. It sends nothing first: its configuration goes as the first
/// text frame, then binary PCM; KeepAlive while no audio goes; an empty text frame ends the stream.
pub const SONIOX_KEEPALIVE: &str = crate::translate::protocol::KEEPALIVE;
pub const SONIOX_END_OF_AUDIO: &str = crate::translate::protocol::END_OF_AUDIO;

/// One Soniox stream's lines, its reply's tokens read in order: settled (final) tokens are kept until `<end>` (or `<fin>`)
/// closes the line exactly there, as a Final; the words after it start the next line. The line so far with the changing
/// tokens is the Partial. A translation's tokens are never in a caption; with the words kept ([`Self::new`]) they stay
/// with their line.
#[derive(Debug)]
pub struct SonioxLines {
    settled: String,
    start_ms: Option<u64>,
    end_ms: Option<u64>,
    shown: String,
    /// How much of the stream's sound Soniox had heard at its last reply.
    heard_ms: Option<u64>,
    words: Option<LineWords>,
}

impl Default for SonioxLines {
    fn default() -> Self {
        Self::new(false)
    }
}

impl SonioxLines {
    /// A stream that keeps the words behind its captions, or one that doesn't.
    pub fn new(keep_words: bool) -> Self {
        Self { settled: String::new(), start_ms: None, end_ms: None, shown: String::new(), heard_ms: None, words: keep_words.then(LineWords::default) }
    }

    /// The events of one reply: an error ends the stream with its code ([`soniox_error`]); else each line `<end>` closes
    /// as its Final, the line now as its Partial when it changed, and Terminated with the last reply (`finished`).
    pub fn take(&mut self, raw: &str) -> Vec<SttEvent> {
        self.take_at(raw, Instant::now())
    }

    /// [`Self::take`] of a reply that came at `now`.
    pub fn take_at(&mut self, raw: &str, now: Instant) -> Vec<SttEvent> {
        let Ok(reply) = serde_json::from_str::<Value>(raw) else {
            return vec![SttEvent::Error(soniox_error(-1, "Soniox sent something that is not JSON."))];
        };
        if let Some(code) = reply.get("error_code").and_then(Value::as_i64) {
            return vec![SttEvent::Error(soniox_error(code, reply.get("error_message").and_then(Value::as_str).unwrap_or("")))];
        }
        self.heard_ms = reply.get("total_audio_proc_ms").and_then(Value::as_u64).or(self.heard_ms);
        let now = Moment { came: now, heard_ms: self.heard_ms };
        let mut events = Vec::new();
        let mut changing = String::new();
        if let Some(words) = &mut self.words {
            words.next_reply();
        }
        for token in reply.get("tokens").and_then(Value::as_array).into_iter().flatten() {
            let Some(text) = token.get("text").and_then(Value::as_str) else { continue };
            if token.get("translation_status").and_then(Value::as_str) == Some("translation") {
                if let Some(words) = &mut self.words {
                    words.translated(token, text, now);
                }
                continue;
            }
            if text == "<end>" || text == "<fin>" {
                self.close(&mut events, now);
                changing.clear();
                continue;
            }
            if let Some(words) = &mut self.words {
                words.heard(token, text);
            }
            if token.get("is_final").and_then(Value::as_bool).unwrap_or(false) {
                self.settled.push_str(text);
                let at = |key: &str| token.get(key).and_then(Value::as_u64);
                self.start_ms = self.start_ms.or_else(|| at("start_ms"));
                self.end_ms = at("end_ms").or(self.end_ms);
            } else {
                changing.push_str(text);
            }
        }
        let finished = reply.get("finished").and_then(Value::as_bool).unwrap_or(false);
        if finished {
            self.close(&mut events, now);
            changing.clear();
        }
        let partial = format!("{}{changing}", self.settled).trim().to_string();
        let shows = !partial.is_empty() && partial != self.shown;
        if let Some(words) = &mut self.words {
            words.tell(&mut events, shows, finished, now);
        }
        if shows {
            self.shown = partial.clone();
            events.push(SttEvent::Partial { text: partial });
        }
        if finished {
            events.push(SttEvent::Terminated);
        }
        events
    }

    /// The line so far as its Final (none when it has no words), and the next one starts empty.
    fn close(&mut self, events: &mut Vec<SttEvent>, now: Moment) {
        let text = self.settled.trim().to_string();
        if let Some(line) = self.words.as_mut().and_then(|words| words.close(!text.is_empty(), now)) {
            events.push(SttEvent::Line(Box::new(line)));
        }
        let (start_ms, end_ms) = (self.start_ms.take(), self.end_ms.take());
        self.settled.clear();
        self.shown.clear();
        if !text.is_empty() {
            events.push(SttEvent::Final { text, start_ms, end_ms });
        }
    }
}

/// A piece of text as Soniox sends it (a word, or a part of one), with what came with it.
#[derive(Clone)]
struct Piece {
    word: HeardWord,
    fixed: bool,
    /// Words of the line heard before it (a translation's).
    after: usize,
    /// It was said in the reader's language already: no translation of it comes.
    stays: bool,
}

impl Piece {
    fn new(token: &Value, text: &str, after: usize) -> Self {
        let at = |key: &str| token.get(key).and_then(Value::as_u64);
        let name = |key: &str| token.get(key).and_then(Value::as_str).filter(|name| !name.is_empty()).map(str::to_string);
        let speaker = name("speaker").or_else(|| at("speaker").map(|n| n.to_string()));
        Self {
            word: HeardWord {
                text: text.to_string(),
                start_ms: at("start_ms"),
                end_ms: at("end_ms"),
                conf: token.get("confidence").and_then(Value::as_f64).filter(|conf| (0.0..=1.0).contains(conf)),
                lang: name("language"),
                speaker,
            },
            fixed: token.get("is_final").and_then(Value::as_bool).unwrap_or(false),
            after,
            stays: name("translation_status").as_deref() == Some("none"),
        }
    }
}

/// Whole words from an engine's pieces, and how many of them, from the first, will not change any more. A piece that
/// starts with a space starts a word (`madad_core::caption_line::whole_words`, the shared rule); a word is fixed once all
/// its pieces are and the next word has begun, or the line is closed. A word begins with its first piece and ends with
/// its last; it is as sure as its least sure piece, where a comma or a full stop says nothing about the word before it.
fn whole_words<'a>(pieces: impl Iterator<Item = &'a Piece>, closed: bool) -> (Vec<(HeardWord, usize)>, usize) {
    struct Whole {
        word: HeardWord,
        after: usize,
        fixed: bool,
        /// `conf` is a letter's or a digit's, not a mark's.
        lettered: bool,
    }
    let mut words: Vec<Whole> = Vec::new();
    // The last piece ended with a space: the next one starts a word whether or not it begins with one.
    let mut gap = true;
    for piece in pieces {
        let text = piece.word.text.as_str();
        if text.is_empty() {
            continue;
        }
        gap |= text.starts_with(char::is_whitespace);
        for part in text.split_whitespace() {
            if gap {
                words.push(Whole { word: HeardWord::default(), after: piece.after, fixed: true, lettered: false });
            }
            gap = true;
            let last = words.last_mut().expect("the first part always starts a word");
            let lettered = part.chars().any(char::is_alphanumeric);
            let word = &mut last.word;
            word.text.push_str(part);
            word.start_ms = word.start_ms.or(piece.word.start_ms);
            word.end_ms = piece.word.end_ms.or(word.end_ms);
            last.fixed &= piece.fixed;
            if lettered && !last.lettered {
                (word.conf, word.lang, word.speaker) = (piece.word.conf, piece.word.lang.clone(), piece.word.speaker.clone());
            } else if lettered == last.lettered {
                word.conf = match (word.conf, piece.word.conf) {
                    (Some(a), Some(b)) => Some(a.min(b)),
                    (a, b) => a.or(b),
                };
                word.lang = word.lang.take().or_else(|| piece.word.lang.clone());
                word.speaker = word.speaker.take().or_else(|| piece.word.speaker.clone());
            }
            last.lettered |= lettered;
        }
        gap = text.ends_with(char::is_whitespace);
    }
    let ready = if closed { words.len() } else { words.len().saturating_sub(1) };
    let fixed = words[..ready].iter().take_while(|w| w.fixed).count();
    (words.into_iter().map(|w| (w.word, w.after)).collect(), fixed)
}

/// How long after its end a line's translation is waited for (docs/MADAD_CONTRACT.md 5: settled 2 s after the end).
pub const TRANSLATION_WAIT: Duration = Duration::from_millis(1_500);
/// A line that has nothing of its translation yet is waited for this long once the next line speaks. Later than this
/// the engine left it out, and what comes is the next line's.
const TRANSLATION_LATEST: Duration = Duration::from_millis(3_000);

/// The words of `pieces`, one space between them.
fn text_of<'a>(pieces: impl IntoIterator<Item = &'a Piece>) -> String {
    whole_words(pieces.into_iter(), true).0.iter().map(|(word, _)| word.text.as_str()).collect::<Vec<_>>().join(" ")
}

/// Whether `translation` holds all of these words once more: "The remaining 39,000" before "We'll pay the remaining 39,000".
fn says_again(words: &str, translation: &str) -> bool {
    let bare = |word: &str| word.trim_matches(|c: char| !c.is_alphanumeric()).to_lowercase();
    let there: Vec<String> = translation.split_whitespace().map(bare).collect();
    words.split_whitespace().map(bare).all(|word| word.is_empty() || there.contains(&word))
}

/// The line as its reader gets it, as its tokens come: what is translated, and between it the words that were said in the
/// reader's language already, for which the engine sends no translation ("Shipment today" آئے گی: "Shipment today will
/// arrive"). First what is settled, then this reply's changing rest.
#[derive(Default)]
struct Translating {
    fixed: Vec<Piece>,
    moving: Vec<Piece>,
}

impl Translating {
    fn push(&mut self, piece: Piece) {
        if piece.fixed { self.fixed.push(piece) } else { self.moving.push(piece) }
    }

    fn is_begun(&self) -> bool {
        self.fixed.iter().any(|piece| !piece.stays)
    }

    fn still_moves(&self) -> bool {
        self.moving.iter().any(|piece| !piece.stays)
    }

    /// What the engine translated, alone: the settled part.
    fn translated(&self) -> String {
        text_of(self.fixed.iter().filter(|piece| !piece.stays))
    }

    fn so_far(&self, whole: bool) -> HeardTranslation {
        let mut told = HeardTranslation { whole, ..HeardTranslation::default() };
        let pieces: Vec<&Piece> = self.fixed.iter().chain(&self.moving).collect();
        // A line in the reader's own language has no translation, nor has one whose translation has yet to come.
        if pieces.iter().all(|piece| piece.stays) {
            return told;
        }
        let runs: Vec<&[&Piece]> = pieces.chunk_by(|a, b| a.stays == b.stays).collect();
        let (mut settled, mut text) = (true, String::new());
        // What still changes behind a run can go again, and then the run goes on.
        let is_over = |at: usize| whole || runs.get(at + 1).is_some_and(|next| next[0].fixed);
        for (at, run) in runs.iter().enumerate() {
            if run[0].stays {
                // Now and then the engine says these words once more in the sentence it translates next. Then that is enough.
                let (next, ready) = runs.get(at + 1).map_or_else(Default::default, |next| whole_words(next.iter().copied(), is_over(at + 1)));
                let next: Vec<&str> = next.iter().map(|(word, _)| word.text.as_str()).collect();
                let sentence = next.iter().position(|word| ends_a_sentence(word)).map(|last| last + 1);
                if says_again(&text_of(run.iter().copied()), &next[..sentence.unwrap_or(next.len())].join(" ")) {
                    continue;
                }
                settled &= is_over(at + 1) || sentence.is_some_and(|words| words <= ready);
            }
            let (words, fixed) = whole_words(run.iter().copied(), is_over(at));
            if settled {
                told.fixed += fixed;
                settled = fixed == words.len();
            }
            told.words.extend(words.into_iter().map(|(word, after)| TranslatedWord { text: word.text, after }));
            let ready = text_of(run.iter().copied().filter(|piece| piece.fixed));
            if !text.is_empty() && !ready.is_empty() {
                text.push(' ');
            }
            text.push_str(&ready);
        }
        if self.is_begun() {
            told.text = text;
        }
        told
    }
}

/// When a reply came, and how much of the stream's sound Soniox had heard by then (it says so in every reply).
#[derive(Clone, Copy, Debug)]
struct Moment {
    came: Instant,
    heard_ms: Option<u64>,
}

impl Moment {
    /// How long ago `earlier` was, by the clock and by the sound, whichever is less. After a connection dropped the clock
    /// is far ahead of the sound, and while the stream catches up the sound is: neither says that a translation is late.
    fn since(self, earlier: Self) -> Duration {
        let came = self.came.saturating_duration_since(earlier.came);
        match (self.heard_ms, earlier.heard_ms) {
            (Some(now), Some(then)) => came.min(Duration::from_millis(now.saturating_sub(then))),
            _ => came,
        }
    }
}

/// A closed line whose translation may still come.
struct Owed {
    n: u64,
    /// Those of the line's words that need a translation.
    said: String,
    closed_at: Moment,
    ours: Translating,
    whole: bool,
    /// What was told of it last.
    told: HeardTranslation,
}

impl Owed {
    /// Whether a translation that comes now, while the next line speaks, is still this line's.
    fn waits(&self, now: Moment) -> bool {
        let limit = if self.ours.is_begun() { TRANSLATION_WAIT } else { TRANSLATION_LATEST };
        !self.whole && now.since(self.closed_at) < limit
    }
}

/// The marks that end a sentence, in the languages of a call.
pub fn ends_sentence(c: char) -> bool {
    matches!(c, '.' | '?' | '!' | '\u{061f}' | '\u{06d4}' | '\u{2026}' | '\u{0964}')
}

/// Whether `word` is a short title or shortening whose point ends no sentence ("Mr.", "No.").
pub fn is_title(word: &str) -> bool {
    const TITLES: [&str; 12] = ["mr", "mrs", "ms", "dr", "eng", "prof", "st", "no", "vs", "inc", "ltd", "co"];
    TITLES.contains(&word.trim_matches(|c: char| !c.is_alphanumeric()).to_lowercase().as_str())
}

/// Whether `word` ends a sentence. A point inside a number or after a title ends none.
pub fn ends_a_sentence(word: &str) -> bool {
    word.trim_end_matches(|c: char| !c.is_alphanumeric() && !ends_sentence(c)).ends_with(ends_sentence) && !is_title(word)
}

/// How many sentences `text` ends.
fn sentences(text: &str) -> usize {
    text.split_whitespace().filter(|word| ends_a_sentence(word)).count()
}

/// The letters and digits of `text`.
pub fn letters(text: &str) -> usize {
    text.chars().filter(|c| c.is_alphanumeric()).count()
}

/// How many letters the translation of `said` has about, in the script of `translation`: Arabic script writes no short
/// vowels, so a text in it is about three quarters as long as one in Latin letters.
pub fn translated_letters(said: &str, translation: &str) -> f64 {
    let arabic = |text: &str| text.contains(|c: char| ('\u{0600}'..='\u{06ff}').contains(&c));
    let share = match (arabic(said), arabic(translation)) {
        (true, false) => 1.3,
        (false, true) => 0.77,
        _ => 1.0,
    };
    letters(said) as f64 * share
}

/// Whether `translation` can be the translation of all of `said` (pure). Soniox says of no token which line it belongs
/// to, so this decides whose the next one is. As many sentences ended, and it is not far too short ("Okay." alone is not
/// all of a long line). Or fewer ended and it is as long as all of it: a translator joins two sentences now and then, but
/// the first of two is not both.
pub fn translates_all(said: &str, translation: &str) -> bool {
    let (wanted, ended) = (sentences(said), sentences(translation));
    let (ours, expected) = (letters(translation) as f64, translated_letters(said, translation));
    !translation.is_empty() && (wanted == 0 || (ended >= wanted && ours >= expected * 0.2) || (ended > 0 && ours >= expected * 0.85))
}

/// The words behind [`SonioxLines`]' captions, told as [`SttEvent::Line`] and [`SttEvent::Translated`].
#[derive(Default)]
struct LineWords {
    /// Lines closed so far.
    closed: u64,
    fixed: Vec<Piece>,
    moving: Vec<Piece>,
    ours: Translating,
    /// Words of this line are being translated (not all are: some are in the reader's language already).
    wanted: bool,
    /// The stream was asked for a translation: its words say whether they get one.
    translates: bool,
    told: HeardLine,
    /// Closed lines whose translation may still come, the oldest first; the newest closed line is always among them.
    owed: VecDeque<Owed>,
}

impl std::fmt::Debug for LineWords {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "LineWords({} closed, {} owed)", self.closed, self.owed.len())
    }
}

impl LineWords {
    /// Each reply sends what still changes anew.
    fn next_reply(&mut self) {
        self.moving.clear();
        self.ours.moving.clear();
        for line in &mut self.owed {
            line.ours.moving.clear();
        }
    }

    fn heard(&mut self, token: &Value, text: &str) {
        if let Some(status) = token.get("translation_status").and_then(Value::as_str) {
            self.translates = true;
            self.wanted |= status == "original";
        }
        let mut piece = Piece::new(token, text, 0);
        // A mark alone belongs to the word before it.
        if piece.stays && !text.contains(char::is_alphanumeric) {
            piece.stays = self.fixed.iter().chain(&self.moving).next_back().is_some_and(|before| before.stays);
        }
        if piece.fixed { self.fixed.push(piece.clone()) } else { self.moving.push(piece.clone()) }
        if piece.stays {
            piece.after = whole_words(self.fixed.iter().chain(&self.moving), true).0.len();
            self.ours.push(piece);
        }
    }

    /// The settled words that need a translation.
    fn asked(&self) -> String {
        text_of(self.fixed.iter().filter(|piece| !piece.stays))
    }

    /// A piece of a translation, to the line it translates. Soniox sends it after the words it translates, sometimes only
    /// once the line is closed: until the next line speaks it is the closed line's, and after that the oldest line's that
    /// still waits for some of its own.
    fn translated(&mut self, token: &Value, text: &str, now: Moment) {
        self.translates = true;
        let speaks = !(self.fixed.is_empty() && self.moving.is_empty());
        let waiting = self.owed.iter().position(|line| line.waits(now));
        let to = waiting.or_else(|| if speaks { None } else { self.owed.len().checked_sub(1) });
        match to {
            Some(at) => {
                // The translations come in the order of the lines.
                for line in self.owed.iter_mut().take(at) {
                    line.whole = true;
                }
                let line = &mut self.owed[at];
                line.ours.push(Piece::new(token, text, usize::MAX));
                line.whole = !line.ours.still_moves() && translates_all(&line.said, &line.ours.translated());
            }
            None => {
                let after = whole_words(self.fixed.iter().chain(&self.moving), true).0.len();
                self.ours.push(Piece::new(token, text, after));
                for line in &mut self.owed {
                    line.whole = true;
                }
            }
        }
    }

    /// The line now, all its words so far.
    fn line(&self, closed: bool) -> HeardLine {
        let (words, fixed) = whole_words(self.fixed.iter().chain(&self.moving), closed);
        let whole = closed && self.translation_is_whole();
        HeardLine {
            n: self.closed + 1,
            words: words.into_iter().map(|(word, _)| word).collect(),
            fixed,
            translation: self.translates.then(|| self.ours.so_far(whole)),
            closed,
            captioned: false,
        }
    }

    fn translation_is_whole(&self) -> bool {
        !self.wanted || (!self.ours.still_moves() && translates_all(&self.asked(), &self.ours.translated()))
    }

    /// The line is closed: all of it (none when it never had a word), and the next one starts. What still changed goes:
    /// before a line's end everything of it is settled.
    fn close(&mut self, captioned: bool, now: Moment) -> Option<HeardLine> {
        let spoke = !self.told.words.is_empty() || !self.fixed.is_empty();
        self.moving.clear();
        self.ours.moving.retain(|piece| !piece.stays);
        let line = HeardLine { captioned, ..self.line(true) };
        let (said, whole) = (self.asked(), self.translation_is_whole());
        let ours = std::mem::take(&mut self.ours);
        (self.fixed, self.wanted, self.told) = (Vec::new(), false, HeardLine::default());
        if !spoke {
            return None;
        }
        self.closed += 1;
        if let Some(translation) = &line.translation {
            self.owed.push_back(Owed { n: line.n, said, closed_at: now, ours, whole, told: translation.clone() });
        }
        Some(line)
    }

    /// What this reply changed: more of a closed line's translation, then the line now (its caption `shows`, or not).
    fn tell(&mut self, events: &mut Vec<SttEvent>, shows: bool, finished: bool, now: Moment) {
        let speaks = !(self.fixed.is_empty() && self.moving.is_empty());
        for line in &mut self.owed {
            // The last reply holds everything there will be.
            line.whole |= finished || (speaks && now.since(line.closed_at) >= TRANSLATION_LATEST);
            let translation = line.ours.so_far(line.whole);
            if translation != line.told {
                line.told = translation.clone();
                events.push(SttEvent::Translated { line: line.n, translation });
            }
        }
        while self.owed.len() > 1 && self.owed.front().is_some_and(|line| line.whole) {
            self.owed.pop_front();
        }
        let line = self.line(false);
        if shows || (speaks && line != self.told) {
            self.told = line.clone();
            events.push(SttEvent::Line(Box::new(HeardLine { captioned: shows, ..line })));
        }
    }
}

const SONIOX_REFUSED: &str = "soniox refused the stream (";

/// A Soniox error reply as the stream's end (pure): its code first, so [`soniox_code`] and `one_stream::classify` read
/// it (a busy Soniox, 429 or 503, is retried like a busy AssemblyAI); its words are kept for the logs only.
pub fn soniox_error(code: i64, message: &str) -> String {
    format!("{SONIOX_REFUSED}{code}): {}", message.trim())
}

/// The code of a Soniox error end ([`soniox_error`]); None for any other end.
pub fn soniox_code(error: &str) -> Option<i64> {
    let lower = error.to_ascii_lowercase();
    let rest = &lower[lower.find(SONIOX_REFUSED)? + SONIOX_REFUSED.len()..];
    rest[..rest.find(')')?].trim().parse().ok()
}

#[cfg(test)]
mod tests {
    use super::*;

    /// Four minutes without a network are no four minutes that a translation takes, and neither is the sound that is caught
    /// up with afterwards.
    #[test]
    fn a_translation_is_late_only_when_the_clock_and_the_sound_both_say_so() {
        let start = Instant::now();
        let at = |clock: u64, heard: Option<u64>| Moment { came: start + Duration::from_secs(clock), heard_ms: heard.map(|heard| heard * 1_000) };
        let since_ten = |reply: Moment| reply.since(at(10, Some(10))).as_secs();
        assert_eq!(since_ten(at(14, Some(14))), 4);
        assert_eq!(since_ten(at(250, Some(12))), 2, "the network was gone");
        assert_eq!(since_ten(at(11, Some(50))), 1, "the stream catches up");
        assert_eq!(since_ten(at(14, None)), 4, "Soniox did not say how far it is");
    }
}
