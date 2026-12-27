//! A Soniox stream that goes on after its connection drops (docs.soniox.com, "Stream reconnect"): the stream waits at
//! Soniox for a while, a new connection takes it over, Soniox says what was not heard yet and sends the messages it got,
//! and what was missed is sent and answered. So nothing said is lost or heard twice, a line in the middle goes on, and
//! its translation stays its own. What is kept here is the stream's own sound since Soniox last said that it had it, in
//! memory only, never longer than the stream can wait.
//!
//! The connection is lost when it ends without Soniox's last reply, or when a ping has no answer in time: many drops are
//! silent. This file decides (pure, [`Resume`]); `stream` connects and sends.

use std::collections::VecDeque;
use std::time::Duration;

use serde_json::{Value, json};
use tokio::time::Instant;
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::http::Uri;

/// When a stream is asked whether it is there, how long it waits after a drop, and the pause between two tries.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct ResumeTiming {
    /// A ping this often, and its answer within as long; a try to take the stream over gets as long too.
    pub ping: Duration,
    /// How long Soniox keeps a stream that sends nothing (its idle timeout).
    pub window: Duration,
    pub retry: Duration,
}

impl ResumeTiming {
    /// Soniox's default idle timeout, and a quarter of it for a ping, as it asks for.
    pub const SONIOX: Self = Self { ping: Duration::from_secs(5), window: Duration::from_secs(20), retry: Duration::from_millis(500) };
}

/// How the end of a stream reads that dropped and could not go on (a dropped connection to `one_stream::classify`).
pub const NOT_RESUMED_ERROR: &str = "The connection dropped and the stream could not go on.";

/// The most kept before Soniox says that the stream can go on after a drop (it says so first of all).
const UNOFFERED_MAX_BYTES: usize = 16_000 * 2 * 60;

/// What a message from Soniox is to this file.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Read {
    /// Its own (the offer to go on after a drop, the answer to a ping, a reply that came already): no words in it.
    Own,
    /// A reply with words, or an error.
    Reply,
}

/// What is due ([`Resume::tick`]).
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Due {
    Ping(String),
    Lost,
    Nothing,
}

/// What Soniox answered the connection that takes the stream over.
#[derive(Clone, Debug, PartialEq)]
pub enum Resumed {
    /// It goes on: these are sent again, in this order.
    With(Vec<Message>),
    /// This stream never goes on: a new one starts.
    Refused,
    /// No answer to the question (its own trouble, another message): asked again.
    Again,
}

/// One stream's side of it.
pub struct Resume {
    timing: ResumeTiming,
    /// Where the stream was opened: it is taken over at the same place only, since its key goes along.
    home: Uri,
    offer: Option<(String, Uri)>,
    /// Soniox can't take this stream up again: nothing is kept.
    off: bool,
    /// The number of its last reply that was read.
    seen: u64,
    /// Messages since the first one (its configuration), and those not known to have arrived: the last is number `count`.
    count: u64,
    kept: VecDeque<Message>,
    kept_bytes: usize,
    pings: u64,
    /// The ping without an answer yet: its number, and the messages sent before it.
    asked: Option<(u64, u64)>,
    due: Instant,
    /// When Soniox was last known to have everything sent before.
    known_at: Instant,
}

impl Resume {
    pub fn new(home: Uri, timing: ResumeTiming, now: Instant) -> Self {
        Self { timing, home, offer: None, off: false, seen: 0, count: 0, kept: VecDeque::new(), kept_bytes: 0, pings: 0, asked: None, due: now, known_at: now }
    }

    pub fn timing(&self) -> ResumeTiming {
        self.timing
    }

    /// Whether the stream can go on after a drop.
    pub fn offered(&self) -> bool {
        self.offer.is_some()
    }

    /// Sound and messages kept now, in bytes.
    pub fn kept_bytes(&self) -> usize {
        self.kept_bytes
    }

    /// `message` goes to Soniox now (every one after the configuration, but no ping).
    pub fn sent(&mut self, message: &Message) {
        self.count += 1;
        if self.off {
            return;
        }
        self.kept_bytes += message.len();
        self.kept.push_back(message.clone());
        if self.offer.is_none() && self.kept_bytes > UNOFFERED_MAX_BYTES {
            self.give_up();
        }
    }

    fn give_up(&mut self) {
        self.off = true;
        self.offer = None;
        self.asked = None;
        self.kept = VecDeque::new();
        self.kept_bytes = 0;
    }

    /// The messages up to number `to` have arrived.
    fn arrived(&mut self, to: u64) {
        while self.count - (self.kept.len() as u64) < to {
            let Some(message) = self.kept.pop_front() else { return };
            self.kept_bytes -= message.len();
        }
    }

    /// A text message of Soniox's that came at `now`.
    pub fn read(&mut self, raw: &str, now: Instant) -> Read {
        let Ok(message) = serde_json::from_str::<Value>(raw) else { return Read::Reply };
        match message.get("type").and_then(Value::as_str) {
            Some("reconnect") => {
                if !self.off
                    && let (Some(token), Some(url)) = (text(&message, "reconnect_token"), text(&message, "reconnect_url").and_then(|url| self.at_home(&url)))
                {
                    self.offer = Some((token, url));
                    self.due = now;
                    self.known_at = now;
                }
                Read::Own
            }
            Some("pong") => {
                if let Some((id, before)) = self.asked
                    && message.get("id").and_then(Value::as_u64) == Some(id)
                {
                    self.asked = None;
                    self.known_at = now;
                    self.arrived(before);
                }
                Read::Own
            }
            _ => {
                // Soniox offers it before its first reply, or not at all.
                if self.offer.is_none() && message.get("error_code").is_none() {
                    self.give_up();
                }
                match message.get("seq").and_then(Value::as_u64) {
                    Some(seq) if seq <= self.seen => Read::Own,
                    Some(seq) => {
                        self.seen = seq;
                        Read::Reply
                    }
                    None => Read::Reply,
                }
            }
        }
    }

    /// `url` when it is where the stream was opened: the same kind of address on the same computer.
    fn at_home(&self, url: &str) -> Option<Uri> {
        let url: Uri = url.parse().ok()?;
        let same = url.scheme_str() == self.home.scheme_str() && url.host() == self.home.host() && url.port_u16() == self.home.port_u16();
        same.then_some(url)
    }

    /// When [`Self::tick`] has something to do (none: this stream can't go on after a drop).
    pub fn due(&self) -> Option<Instant> {
        self.offer.as_ref().map(|_| self.due)
    }

    /// The next ping, or that the last one had no answer in time.
    pub fn tick(&mut self, now: Instant) -> Due {
        if self.offer.is_none() || now < self.due {
            return Due::Nothing;
        }
        if self.asked.is_some() {
            return Due::Lost;
        }
        self.pings += 1;
        self.asked = Some((self.pings, self.count));
        self.due = now + self.timing.ping;
        Due::Ping(json!({"type": "ping", "id": self.pings}).to_string())
    }

    /// Until when Soniox waits for the stream to be taken over.
    pub fn until(&self) -> Instant {
        self.known_at + self.timing.window
    }

    /// Where the stream is taken over, and what goes there first.
    pub fn request(&self) -> Option<(Uri, String)> {
        let (token, url) = self.offer.as_ref()?;
        Some((url.clone(), json!({"type": "reconnect", "reconnect_token": token, "last_seq": self.seen}).to_string()))
    }

    /// Soniox's answer to [`Self::request`], at `now`.
    pub fn resumed(&mut self, raw: &str, now: Instant) -> Resumed {
        let Ok(answer) = serde_json::from_str::<Value>(raw) else { return Resumed::Again };
        if answer.get("error_type").and_then(Value::as_str) == Some("reconnect_failed") {
            return Resumed::Refused;
        }
        let (Some("reconnected"), Some(token), Some(got)) = (answer.get("type").and_then(Value::as_str), text(&answer, "reconnect_token"), answer.get("last_request").and_then(Value::as_u64)) else {
            return Resumed::Again;
        };
        // Messages that are gone here, or that were never sent: what comes next would not be this stream.
        if got > self.count || got < self.count - self.kept.len() as u64 {
            return Resumed::Refused;
        }
        if let Some((known, _)) = &mut self.offer {
            *known = token;
        }
        self.asked = None;
        self.due = now;
        self.known_at = now;
        self.arrived(got);
        Resumed::With(self.kept.iter().cloned().collect())
    }
}

fn text(message: &Value, key: &str) -> Option<String> {
    message.get(key).and_then(Value::as_str).filter(|text| !text.is_empty()).map(str::to_string)
}

#[cfg(test)]
mod tests {
    use super::*;

    const HOME: &str = "wss://stt.example/transcribe";

    fn sound(n: u8) -> Message {
        Message::binary(vec![n; 4])
    }

    fn offer(url: &str) -> String {
        json!({"type": "reconnect", "reconnect_token": "one", "reconnect_url": url}).to_string()
    }

    fn offered(now: Instant) -> Resume {
        let mut resume = Resume::new(HOME.parse().unwrap(), ResumeTiming::SONIOX, now);
        assert_eq!(resume.read(&offer("wss://stt.example/transcribe?r=1"), now), Read::Own);
        resume
    }

    fn reconnected(token: &str, last_request: u64) -> String {
        json!({"type": "reconnected", "reconnect_token": token, "last_request": last_request}).to_string()
    }

    #[tokio::test]
    async fn only_what_has_not_arrived_is_sent_again_and_in_its_order() {
        let now = Instant::now();
        let mut resume = offered(now);
        (1..=3).for_each(|n| resume.sent(&sound(n)));
        let Due::Ping(ping) = resume.tick(now) else { panic!("a ping is due at once") };
        assert_eq!(serde_json::from_str::<Value>(&ping).unwrap(), json!({"type": "ping", "id": 1}));
        resume.sent(&sound(4));
        assert_eq!(resume.read(r#"{"type":"pong","id":1}"#, now), Read::Own);
        assert_eq!(resume.kept_bytes(), 4, "the three before the ping have arrived");
        (5..=6).for_each(|n| resume.sent(&sound(n)));
        assert_eq!(resume.read(r#"{"tokens":[],"seq":3}"#, now), Read::Reply);
        let (url, request) = resume.request().unwrap();
        assert_eq!(url, "wss://stt.example/transcribe?r=1");
        assert_eq!(serde_json::from_str::<Value>(&request).unwrap(), json!({"type": "reconnect", "reconnect_token": "one", "last_seq": 3}));
        assert_eq!(resume.resumed(&reconnected("two", 4), now), Resumed::With(vec![sound(5), sound(6)]));
        assert!(resume.request().unwrap().1.contains("two"), "every time a new token");
        assert_eq!(resume.resumed(&reconnected("three", 6), now), Resumed::With(vec![]), "it had them all");
        assert_eq!(resume.kept_bytes(), 0);
    }

    #[tokio::test]
    async fn a_reply_that_comes_twice_is_read_once() {
        let now = Instant::now();
        let mut resume = offered(now);
        assert_eq!(resume.read(r#"{"tokens":[],"seq":1}"#, now), Read::Reply);
        assert_eq!(resume.read(r#"{"tokens":[],"seq":2}"#, now), Read::Reply);
        assert_eq!(resume.read(r#"{"tokens":[],"seq":2}"#, now), Read::Own);
        assert_eq!(resume.read(r#"{"tokens":[],"seq":3}"#, now), Read::Reply);
    }

    #[tokio::test]
    async fn a_ping_without_an_answer_in_time_is_a_lost_connection() {
        let now = Instant::now();
        let mut resume = offered(now);
        assert!(matches!(resume.tick(now), Due::Ping(_)));
        assert_eq!(resume.tick(now + Duration::from_secs(4)), Due::Nothing);
        assert_eq!(resume.read(r#"{"type":"pong","id":9}"#, now), Read::Own, "the answer to another ping says nothing");
        assert_eq!(resume.tick(now + Duration::from_secs(5)), Due::Lost);
        assert_eq!(resume.until(), now + Duration::from_secs(20));
    }

    #[tokio::test]
    async fn a_stream_soniox_never_offers_to_keep_keeps_nothing() {
        let now = Instant::now();
        let mut resume = Resume::new(HOME.parse().unwrap(), ResumeTiming::SONIOX, now);
        resume.sent(&sound(1));
        assert_eq!(resume.read(r#"{"tokens":[]}"#, now), Read::Reply);
        resume.sent(&sound(2));
        assert_eq!((resume.kept_bytes(), resume.offered(), resume.due()), (0, false, None));
        let mut silent = Resume::new(HOME.parse().unwrap(), ResumeTiming::SONIOX, now);
        (0..70).for_each(|_| silent.sent(&Message::binary(vec![0; 32_000])));
        assert_eq!(silent.kept_bytes(), 0, "never more than a minute, whatever Soniox says or doesn't");
    }

    /// The key goes along: an offer that names another place is not taken.
    #[tokio::test]
    async fn the_stream_is_taken_over_at_its_own_place_only() {
        let now = Instant::now();
        for elsewhere in ["wss://stt.example.org/transcribe", "ws://stt.example/transcribe", "wss://stt.example:444/transcribe", "not an address", ""] {
            let mut resume = Resume::new(HOME.parse().unwrap(), ResumeTiming::SONIOX, now);
            assert_eq!(resume.read(&offer(elsewhere), now), Read::Own);
            assert!(resume.request().is_none(), "{elsewhere}");
        }
    }

    #[tokio::test]
    async fn a_refusal_ends_it_and_any_other_answer_is_asked_again() {
        let now = Instant::now();
        let mut resume = offered(now);
        resume.sent(&sound(1));
        assert_eq!(resume.resumed(r#"{"error_code":400,"error_type":"reconnect_failed","error_message":"x"}"#, now), Resumed::Refused);
        assert_eq!(resume.resumed(r#"{"error_code":503,"error_type":"unavailable"}"#, now), Resumed::Again);
        assert_eq!(resume.resumed("?", now), Resumed::Again);
        assert_eq!(resume.resumed(&reconnected("two", 2), now), Resumed::Refused, "more than was ever sent");
        resume.tick(now);
        resume.read(r#"{"type":"pong","id":1}"#, now);
        assert_eq!(resume.resumed(&reconnected("two", 0), now), Resumed::Refused, "it lacks a message that is gone here");
    }
}
