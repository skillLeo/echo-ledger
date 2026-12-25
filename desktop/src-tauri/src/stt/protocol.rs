//! What the providers' streams say and are told. The replies are read by the shared first ear (`madad_ear::protocol`), the
//! same on the computer and on the phone; what a stream is sent, and what only its run needs to know, stands here.
//! AssemblyAI v3: docs/research/stt-assemblyai.md R3. ElevenLabs realtime: docs/research/stt-elevenlabs.md R8.

use std::time::{Duration, Instant};

use madad_ear::protocol as ear;
use serde_json::Value;

pub use madad_ear::protocol::{HeardLine, HeardTranslation, HeardWord, SttEvent, TranslatedWord, TurnWords, ends_a_sentence, parse_assemblyai, parse_elevenlabs, soniox_error};

use super::ear_clock::EarClock;

/// How long after its end a line's translation is waited for (docs/MADAD_CONTRACT.md 5: settled 2 s after the end).
pub const TRANSLATION_WAIT: Duration = Duration::from_millis(ear::TRANSLATION_WAIT);

/// A Soniox stream's lines so far ([`ear::SonioxLines`]), on this computer's clock.
#[derive(Default)]
pub struct SonioxLines {
    lines: ear::SonioxLines,
    clock: EarClock,
}

impl SonioxLines {
    /// `keep_words`: the words behind the captions come too ([`SttEvent::Line`]).
    pub fn new(keep_words: bool) -> Self {
        Self { lines: ear::SonioxLines::new(keep_words), clock: EarClock::default() }
    }

    /// What one reply says.
    pub fn take(&mut self, raw: &str) -> Vec<SttEvent> {
        self.take_at(raw, Instant::now())
    }

    /// [`Self::take`] of a reply that came at `now`.
    pub fn take_at(&mut self, raw: &str, now: Instant) -> Vec<SttEvent> {
        self.lines.take_at(raw, self.clock.ms(now))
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

/// The code of a Soniox error end ([`soniox_error`]); None for any other end.
pub fn soniox_code(error: &str) -> Option<i64> {
    let lower = error.to_ascii_lowercase();
    let rest = &lower[lower.find(ear::SONIOX_REFUSED)? + ear::SONIOX_REFUSED.len()..];
    rest[..rest.find(')')?].trim().parse().ok()
}
