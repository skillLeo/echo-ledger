//! Pure parsers for provider streaming messages (unit-tested with fixtures in Phase 4).
//! AssemblyAI v3: docs/research/stt-assemblyai.md R3. ElevenLabs realtime: docs/research/stt-elevenlabs.md R8.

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
/// tokens is the Partial. A translation's tokens are never this stream's (it asks for none).
#[derive(Debug, Default)]
pub struct SonioxLines {
    settled: String,
    start_ms: Option<u64>,
    end_ms: Option<u64>,
    shown: String,
}

impl SonioxLines {
    /// The events of one reply: an error ends the stream with its code ([`soniox_error`]); else each line `<end>` closes
    /// as its Final, the line now as its Partial when it changed, and Terminated with the last reply (`finished`).
    pub fn take(&mut self, raw: &str) -> Vec<SttEvent> {
        let Ok(reply) = serde_json::from_str::<Value>(raw) else {
            return vec![SttEvent::Error(soniox_error(-1, "Soniox sent something that is not JSON."))];
        };
        if let Some(code) = reply.get("error_code").and_then(Value::as_i64) {
            return vec![SttEvent::Error(soniox_error(code, reply.get("error_message").and_then(Value::as_str).unwrap_or("")))];
        }
        let mut events = Vec::new();
        let mut changing = String::new();
        for token in reply.get("tokens").and_then(Value::as_array).into_iter().flatten() {
            let Some(text) = token.get("text").and_then(Value::as_str) else { continue };
            if token.get("translation_status").and_then(Value::as_str) == Some("translation") {
                continue;
            }
            if text == "<end>" || text == "<fin>" {
                self.close(&mut events);
                changing.clear();
            } else if token.get("is_final").and_then(Value::as_bool).unwrap_or(false) {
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
            self.close(&mut events);
            changing.clear();
        }
        let partial = format!("{}{changing}", self.settled).trim().to_string();
        if !partial.is_empty() && partial != self.shown {
            self.shown = partial.clone();
            events.push(SttEvent::Partial { text: partial });
        }
        if finished {
            events.push(SttEvent::Terminated);
        }
        events
    }

    /// The line so far as its Final (none when it has no words), and the next one starts empty.
    fn close(&mut self, events: &mut Vec<SttEvent>) {
        let text = self.settled.trim().to_string();
        let (start_ms, end_ms) = (self.start_ms.take(), self.end_ms.take());
        self.settled.clear();
        self.shown.clear();
        if !text.is_empty() {
            events.push(SttEvent::Final { text, start_ms, end_ms });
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
