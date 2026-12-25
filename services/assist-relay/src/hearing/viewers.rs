//! The web pages that follow a running call (PROTOCOL.md, "A web page that follows a call").
//!
//! A page only reads: it has a ticket of its own kind, asks with a `GET`, and nothing it sends reaches the call. It gets the
//! messages of the recording app as they are, in their order, with one change: what comes from a private card or a private
//! rule is taken out on the way (docs/MADAD_CONTRACT.md, section 6.1).
//!
//! The relay keeps no words of the call for a page that comes later. The app has the whole call: the relay asks it, and what
//! the app then sends (`call.snapshot`, section 8) goes only to the pages that wait for it. A page that comes back with the
//! next number goes on without it. When a number is missing in what the app sends, the pages get the whole call again.
//!
//! A page that reads slower than people speak is let go. It never makes the call, the other pages or the live answers wait.

use std::borrow::Cow;
use std::collections::VecDeque;
use std::convert::Infallible;
use std::fmt;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
use std::time::Duration;

use axum::body::Bytes;
use futures_util::Stream;
use serde::Deserialize;
use serde_json::{Map, Value};
use tokio::sync::Notify;
use tokio::time::{Instant, sleep, timeout};

use super::limits::{Bucket, Hold, Meter};

/// Pages of one call at the same time. One person has a computer, a tablet and a phone, and a page whose ticket is renewed
/// has two connections for a moment. With one more, the oldest goes.
const MOST: usize = 5;
/// Pages of all calls together.
const MOST_IN_ALL: usize = 1_000;
/// What waits for one page, and for all pages of a call: a whole call of three hours, in parts of 64 KiB, is about 4 MB.
const MOST_WAITING: usize = 512;
const WAITING_BYTES: usize = 8 * 1024 * 1024;
const WAITING_BYTES_IN_ALL: usize = 64 * 1024 * 1024;
/// A page that takes nothing out for so long, while something waits for it, does not read any more.
const STUCK: Duration = Duration::from_secs(20);
/// What a page that was let go may still need to read its last words. Then its connection is cut.
const LAST_WORDS: Duration = Duration::from_secs(2);
/// A page without a byte for longer takes its connection for cut.
const SIGN_OF_LIFE: Duration = Duration::from_secs(15);

/// The app gets the same question again after this long without an answer.
const ASK_AGAIN: Duration = Duration::from_secs(2);
/// After so many questions the pages that wait are let go: this app does not know the question.
const MOST_QUESTIONS: u32 = 10;
/// What the app may send of a whole call besides what it may send at all ([`super::call`]): it must not hold up the sound
/// behind it.
const WHOLE_BYTES_PER_SECOND: u32 = 200_000;
const WHOLE_BYTES_AT_ONCE: u32 = 8 * 1024 * 1024;

const SNAPSHOT: &str = "call.snapshot";
/// The messages that a page may have. A type that is not one of these comes without its content: nobody here knows what
/// is in it, and a number that is missing would look like a loss.
const FOR_PAGES: [&str; 17] = [
    "call.state",
    "call.snapshot",
    "line.words",
    "line.final",
    "line.settled",
    "line.translation",
    "line.gone",
    "fact.checking",
    "fact.clear",
    "fact.ask",
    "fact.unsure",
    "fact.not_checked",
    "check.card",
    "check.gone",
    "say.text",
    "say.gone",
    "agreed.changed",
];
/// All that a page gets of a private card.
const OF_A_PRIVATE_CARD: [&str; 5] = ["id", "check", "level", "title_key", "private"];
/// The check of the person's own rules. Its cards are private, also when one does not say so.
const RULE_CHECK: u64 = 6;

// ---- What the relay's address gets

/// What is shared by the pages of all calls: how many there are, and the bytes that wait for them.
#[derive(Debug)]
pub(super) struct Room {
    pages: Arc<AtomicUsize>,
    waiting: Arc<Meter>,
}

impl Default for Room {
    fn default() -> Self {
        Room {
            pages: Arc::default(),
            waiting: Meter::for_all(WAITING_BYTES_IN_ALL),
        }
    }
}

impl Room {
    /// A page with this ticket's end, that wants what comes from message `from` on: the half for its call, and the half for
    /// its connection. `None`: there are too many pages.
    pub(super) fn page(&self, from: Option<u64>, until: Instant) -> Option<(Viewer, Viewing)> {
        let place = Place::take(&self.pages)?;
        let queue = Arc::<Queue>::default();
        Some((
            Viewer {
                queue: queue.clone(),
                all: self.waiting.clone(),
                until,
                from,
                at: At::Waits,
                moved: None,
            },
            Viewing {
                queue,
                _place: place,
            },
        ))
    }

    /// The pages whose connections are there.
    pub(super) fn count(&self) -> usize {
        self.pages.load(Ordering::Acquire)
    }

    /// The bytes that wait for all pages.
    pub(super) fn held(&self) -> usize {
        self.waiting.held()
    }
}

/// One page among all of them. It is given back when the connection ends.
#[derive(Debug)]
struct Place(Arc<AtomicUsize>);

impl Place {
    fn take(pages: &Arc<AtomicUsize>) -> Option<Place> {
        let place = Place(pages.clone());
        (pages.fetch_add(1, Ordering::AcqRel) < MOST_IN_ALL).then_some(place)
    }
}

impl Drop for Place {
    fn drop(&mut self) {
        self.0.fetch_sub(1, Ordering::AcqRel);
    }
}

/// Bytes on their way to the pages of one call, counted once and for as long as one of them has not taken them.
#[derive(Debug)]
struct Piece {
    bytes: Bytes,
    _held: Option<Hold>,
}

/// What waits for one page: its call puts it in, its connection takes it out. Whichever of the two is over first, the bytes
/// go at once: a connection that nobody reads can stay open for long.
#[derive(Debug, Default)]
struct Queue {
    waiting: Mutex<Waiting>,
    /// Something was put in, or the call is done with it.
    changed: Notify,
    /// One of the two is over.
    over: Notify,
}

#[derive(Debug, Default)]
struct Waiting {
    pieces: VecDeque<Arc<Piece>>,
    /// How many were taken out so far.
    taken: u64,
    /// The call puts nothing in any more.
    done: bool,
    /// The connection is closed.
    gone: bool,
}

impl Queue {
    fn waiting(&self) -> MutexGuard<'_, Waiting> {
        self.waiting.lock().unwrap_or_else(PoisonError::into_inner)
    }

    fn put(&self, piece: Arc<Piece>) {
        self.waiting().pieces.push_back(piece);
        self.changed.notify_one();
    }
}

/// What a page reads: the body of the answer to its `GET`. It ends when the call, the page's ticket or its place ends.
#[derive(Debug)]
pub struct Viewing {
    queue: Arc<Queue>,
    _place: Place,
}

impl Viewing {
    /// The next bytes, at the latest after 15 s: then a comment, which says only that the connection is there.
    pub async fn next(&mut self) -> Option<Bytes> {
        loop {
            {
                let mut waiting = self.queue.waiting();
                if let Some(piece) = waiting.pieces.pop_front() {
                    waiting.taken += 1;
                    return Some(piece.bytes.clone());
                }
                if waiting.done {
                    return None;
                }
            }
            if timeout(SIGN_OF_LIFE, self.queue.changed.notified())
                .await
                .is_err()
            {
                return Some(Bytes::from_static(b": \n\n"));
            }
        }
    }

    /// Waits until the page was let go. `true`: its connection is still there a moment later, because nobody reads it, and
    /// only whoever holds the connection can end that.
    pub(crate) fn overstays(&self) -> impl Future<Output = bool> + Send + 'static {
        let queue = self.queue.clone();
        async move {
            queue.over.notified().await;
            if !queue.waiting().gone {
                sleep(LAST_WORDS).await;
            }
            !queue.waiting().gone
        }
    }

    pub(crate) fn into_stream(
        self,
    ) -> impl Stream<Item = Result<Bytes, Infallible>> + Send + 'static {
        futures_util::stream::unfold(self, |mut viewing| async move {
            let bytes = viewing.next().await?;
            Some((Ok(bytes), viewing))
        })
    }
}

impl Drop for Viewing {
    fn drop(&mut self) {
        let mut waiting = self.queue.waiting();
        waiting.gone = true;
        waiting.pieces.clear();
        self.queue.over.notify_one();
    }
}

/// The number in `from=<seq>` of an address: the first message the page does not have.
pub(crate) fn from_of(query: Option<&str>) -> Option<u64> {
    query?
        .split('&')
        .find_map(|part| part.strip_prefix("from="))?
        .parse()
        .ok()
}

// ---- What the call has

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum At {
    /// For the whole call. Nothing else is of use to it before that.
    Waits,
    /// It has the first part of it, and gets the others and what is said meanwhile.
    Gets,
    Follows,
}

/// One page, as its call sees it.
pub(super) struct Viewer {
    queue: Arc<Queue>,
    /// The bytes that wait for the pages of all calls.
    all: Arc<Meter>,
    /// When its ticket ends.
    until: Instant,
    from: Option<u64>,
    at: At,
    /// How many pieces it had taken when it was last seen to read, and when that was.
    moved: Option<(u64, Instant)>,
}

impl fmt::Debug for Viewer {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Viewer")
            .field("at", &self.at)
            .finish_non_exhaustive()
    }
}

impl Viewer {
    fn is_gone(&self) -> bool {
        self.queue.waiting().gone
    }

    fn waits_for(&self) -> usize {
        self.queue.waiting().pieces.len()
    }

    /// Whether something waits for it for long, and it takes nothing.
    fn is_stuck(&mut self, now: Instant) -> bool {
        let (taken, waits) = {
            let waiting = self.queue.waiting();
            (waiting.taken, !waiting.pieces.is_empty())
        };
        match self.moved {
            Some((before, since)) if waits && before == taken => {
                now.saturating_duration_since(since) >= STUCK
            }
            _ => {
                self.moved = Some((taken, now));
                false
            }
        }
    }

    /// The last thing it hears. A page that knows no `end` sees that the answer is over.
    fn end(self, code: &'static str) {
        let bytes = format!("event: end\ndata: {{\"code\":\"{code}\"}}\n\n").into();
        self.queue.put(Arc::new(Piece { bytes, _held: None }));
    }

    /// It does not read: what waits for it goes, and all it can still hear is that.
    fn let_go(self) {
        self.queue.waiting().pieces.clear();
        self.end("too_slow");
    }
}

impl Drop for Viewer {
    fn drop(&mut self) {
        self.queue.waiting().done = true;
        self.queue.changed.notify_one();
        self.queue.over.notify_one();
    }
}

/// What the app is told: how many pages follow, and whether one of them needs the whole call.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) struct Asked {
    pub count: usize,
    pub whole: bool,
}

/// The pages of one call.
#[derive(Debug)]
pub(super) struct Viewers {
    all: Vec<Viewer>,
    /// The bytes that wait for them.
    held: Option<Arc<Meter>>,
    /// The number of the newest message of this record that came here. 0: none.
    last: u64,
    /// The part of the whole call that has to come next.
    next_part: Option<u64>,
    asked: Option<Instant>,
    /// Questions since the app sent the whole call.
    questions: u32,
    /// How many pages the app knows of.
    told: usize,
    whole: Bucket,
    /// All that came, for the log.
    pub(super) opened: usize,
}

impl Viewers {
    pub(super) fn new(now: Instant) -> Self {
        let whole = Bucket::new(WHOLE_BYTES_PER_SECOND, WHOLE_BYTES_AT_ONCE, now);
        Viewers {
            all: Vec::new(),
            held: None,
            last: 0,
            next_part: None,
            asked: None,
            questions: 0,
            told: 0,
            whole,
            opened: 0,
        }
    }

    pub(super) fn join(&mut self, mut viewer: Viewer) {
        self.opened += 1;
        self.held
            .get_or_insert_with(|| Meter::for_call(WAITING_BYTES, &viewer.all));
        self.all.retain(|viewer| !viewer.is_gone());
        if self.all.len() >= MOST {
            self.all.remove(0).end("replaced");
        }
        // Without a number it has nothing yet, so it wants the first message.
        if viewer.from.unwrap_or(1) == self.last + 1 {
            viewer.at = At::Follows;
        } else {
            self.asked = None;
        }
        self.all.push(viewer);
    }

    /// Another record begins: its messages count from 1 again, and a page empties itself when it sees the new name.
    pub(super) fn begin(&mut self) {
        (self.last, self.next_part, self.asked, self.questions) = (0, None, None, 0);
        self.all
            .iter_mut()
            .for_each(|viewer| viewer.at = At::Follows);
    }

    /// Another connection of the app: it knows nothing of the pages.
    pub(super) fn untold(&mut self) {
        (self.told, self.next_part, self.asked, self.questions) = (0, None, None, 0);
        self.move_all(At::Gets, At::Waits);
    }

    /// A numbered message of the app.
    pub(super) fn pass(&mut self, seq: u64, kind: &str, message: &[u8]) {
        if kind == SNAPSHOT {
            return self.pass_whole(seq, message);
        }
        if seq <= self.last {
            return;
        }
        let is_next = seq == self.last + 1;
        self.last = seq;
        if !is_next {
            self.next_part = None;
            self.all.iter_mut().for_each(|viewer| viewer.at = At::Waits);
            return;
        }
        if self.all.iter().all(|viewer| viewer.at == At::Waits) {
            return;
        }
        // The number of an event says: this page has everything up to here. One that still gets the whole call has not.
        let message = for_page(kind, message);
        for (at, id) in [(At::Follows, Some(seq)), (At::Gets, None)] {
            self.give(at, id, &message);
        }
    }

    /// A part of the whole call. The parts come one after another, all with the number of the newest message in them.
    fn pass_whole(&mut self, seq: u64, message: &[u8]) {
        #[derive(Deserialize)]
        struct Message {
            data: Part,
        }
        #[derive(Deserialize)]
        struct Part {
            part: u64,
            last: bool,
        }
        let Ok(Message {
            data: Part { part, last },
        }) = serde_json::from_slice(message)
        else {
            return;
        };
        if part == 1 {
            self.move_all(At::Waits, At::Gets);
            if seq != self.last {
                // It holds messages that never came here.
                self.move_all(At::Follows, At::Gets);
                self.last = seq;
            }
            self.questions = 0;
        } else if self.next_part != Some(part) {
            self.next_part = None;
            return self.move_all(At::Gets, At::Waits);
        }
        self.next_part = (!last).then_some(part + 1);
        if self.all.iter().any(|viewer| viewer.at == At::Gets) {
            // Only the last part has a number: that of the newest message, which may have come between the parts.
            let id = last.then_some(self.last);
            self.give(At::Gets, id, &for_page(SNAPSHOT, message));
        }
        if last {
            self.move_all(At::Gets, At::Follows);
        }
    }

    fn give(&mut self, to: At, id: Option<u64>, message: &[u8]) {
        let Some(meter) = self.held.clone() else {
            return;
        };
        if self.all.iter().all(|viewer| viewer.at != to) {
            return;
        }
        let bytes = event(id, message);
        let held = loop {
            match Hold::of(&meter, bytes.len()) {
                Ok(held) => break held,
                // The page that is furthest behind makes room. When nobody here is behind, others fill the relay, and
                // this message is lost: the whole call comes again.
                Err(_) => {
                    if !self.let_slowest_go() {
                        return self.move_all(to, At::Waits);
                    }
                }
            }
        };
        let piece = Arc::new(Piece {
            bytes,
            _held: Some(held),
        });
        self.all.retain(|viewer| !viewer.is_gone());
        self.all
            .extract_if(.., |viewer| {
                viewer.at == to && viewer.waits_for() >= MOST_WAITING
            })
            .for_each(Viewer::let_go);
        for viewer in self.all.iter().filter(|viewer| viewer.at == to) {
            viewer.queue.put(piece.clone());
        }
    }

    /// `false`: nothing waits for any of them.
    fn let_slowest_go(&mut self) -> bool {
        let behind = self.all.iter().map(Viewer::waits_for).enumerate();
        match behind.max_by_key(|(_, waits)| *waits) {
            Some((at, waits)) if waits > 0 => {
                self.all.remove(at).let_go();
                true
            }
            _ => false,
        }
    }

    fn move_all(&mut self, from: At, to: At) {
        self.all
            .iter_mut()
            .filter(|viewer| viewer.at == from)
            .for_each(|viewer| viewer.at = to);
    }

    /// Whether this is a part of the whole call that the app was asked for, and still has room for.
    pub(super) fn wanted(&mut self, message: &[u8], now: Instant) -> bool {
        let head = &message[..message.len().min(160)];
        let is_whole = head
            .windows(SNAPSHOT.len())
            .any(|text| text == SNAPSHOT.as_bytes());
        let is_asked =
            self.next_part.is_some() || self.all.iter().any(|viewer| viewer.at == At::Waits);
        is_whole && is_asked && self.whole.take(message.len(), now)
    }

    /// What the app has to hear now, if anything. It is connected, and has named its record.
    pub(super) fn ask(&mut self, now: Instant) -> Option<Asked> {
        let waits = self.all.iter().any(|viewer| viewer.at == At::Waits);
        let whole = waits
            && self
                .asked
                .is_none_or(|asked| now.saturating_duration_since(asked) >= ASK_AGAIN);
        let count = self.all.len();
        if whole {
            if self.questions == MOST_QUESTIONS {
                self.questions = 0;
                self.end_all("not_sent", |viewer| viewer.at == At::Waits);
                return self.ask(now);
            }
            self.asked = Some(now);
            self.questions += 1;
        }
        (whole || count != self.told).then(|| {
            self.told = count;
            Asked { count, whole }
        })
    }

    /// Once a second: a page that is gone, one that does not read, and one whose ticket is over.
    pub(super) fn tick(&mut self, now: Instant) {
        self.all.retain(|viewer| !viewer.is_gone());
        self.all
            .extract_if(.., |viewer| viewer.is_stuck(now))
            .for_each(Viewer::let_go);
        self.end_all("ticket_over", |viewer| viewer.until <= now);
    }

    /// The call is over here.
    pub(super) fn close(&mut self, reason: &'static str) {
        self.end_all(reason, |_| true);
    }

    fn end_all(&mut self, code: &'static str, which: impl Fn(&Viewer) -> bool) {
        self.all
            .extract_if(.., |viewer| which(viewer))
            .for_each(|viewer| viewer.end(code));
    }
}

// ---- What goes to a page

/// One message as an event. Its text is one line: a line end in it would begin another field.
fn event(id: Option<u64>, message: &[u8]) -> Bytes {
    let mut event = Vec::with_capacity(message.len() + 32);
    if let Some(id) = id {
        event.extend_from_slice(format!("id: {id}\n").as_bytes());
    }
    event.extend_from_slice(b"data: ");
    event.extend_from_slice(message);
    event.extend_from_slice(b"\n\n");
    event.into()
}

/// The message as a page may have it. Whatever cannot be read here goes without its content.
fn for_page<'m>(kind: &str, message: &'m [u8]) -> Cow<'m, [u8]> {
    // Between the fields of a message there may be line ends.
    let is_plain = !message.iter().any(|byte| matches!(byte, b'\n' | b'\r'));
    let Ok(Value::Object(mut whole)) = serde_json::from_slice(message) else {
        return Cow::Borrowed(b"{}");
    };
    if !FOR_PAGES.contains(&kind) {
        whole.insert("type".into(), "hidden".into());
        whole.insert("data".into(), Value::Object(Map::new()));
        whole.retain(|field, _| {
            matches!(
                field.as_str(),
                "v" | "seq" | "type" | "call" | "at_ms" | "data"
            )
        });
    } else if !hide(kind, whole.get_mut("data")) && is_plain {
        return Cow::Borrowed(message);
    }
    Cow::Owned(serde_json::to_vec(&whole).unwrap_or_else(|_| b"{}".to_vec()))
}

/// Takes out of `data` what no page may see. Whether there was anything.
fn hide(kind: &str, whole: Option<&mut Value>) -> bool {
    let Some(whole) = whole else { return false };
    // A sentence that leans on a rule may say it in its own words: nothing of it goes, only its number.
    if is_rule(whole) || kind.starts_with("say.") && has_rule(whole) {
        *whole = Value::Object(Map::new());
        return true;
    }
    let Some(data) = whole.as_object_mut() else {
        return false;
    };
    let mut hidden = false;
    if let Some(card) = data.get_mut("card").and_then(Value::as_object_mut)
        && is_private(card)
    {
        card.retain(|field, _| OF_A_PRIVATE_CARD.contains(&field.as_str()));
        card.insert("private".into(), true.into());
        hidden = true;
    }
    // What was agreed is a message of its own, or a part of a snapshot.
    if let Some(Value::Array(items)) = data.get_mut("items") {
        hidden |= without_rules(items);
    }
    if let Some(Value::Array(items)) = data.get_mut("agreed").and_then(|all| all.get_mut("items")) {
        hidden |= without_rules(items);
    }
    if let Some(line) = data.get_mut("line") {
        hidden |= without_meta(line);
    }
    if let Some(Value::Array(lines)) = data.get_mut("lines") {
        for line in lines {
            hidden |= without_meta(line);
        }
    }
    // Whatever else names a rule goes whole, like the sentence of a snapshot.
    let all = data.len();
    data.retain(|_, field| !has_rule(field));
    hidden || data.len() < all
}

fn is_private(card: &Map<String, Value>) -> bool {
    let says_so = card
        .get("private")
        .is_some_and(|private| private.as_bool() != Some(false));
    says_so
        || card.get("check").and_then(Value::as_u64) == Some(RULE_CHECK)
        || card.values().any(has_rule)
}

fn is_rule(value: &Value) -> bool {
    value.get("rule_id").is_some() || value.get("kind").and_then(Value::as_str) == Some("rule")
}

fn has_rule(value: &Value) -> bool {
    is_rule(value)
        || match value {
            Value::Array(all) => all.iter().any(has_rule),
            Value::Object(fields) => fields.values().any(has_rule),
            _ => false,
        }
}

/// The names, times and costs of the engines are for the Lab.
fn without_meta(line: &mut Value) -> bool {
    line.as_object_mut()
        .is_some_and(|line| line.remove("meta").is_some())
}

/// The deal without the rules among its proof. Was a rule all that stood behind a value, then the value is the rule's own and
/// goes too, and with its last value the whole point. Whether there was any.
fn without_rules(items: &mut Vec<Value>) -> bool {
    let mut hidden = false;
    items.retain_mut(|item| {
        if !has_rule(item) {
            return true;
        }
        hidden = true;
        let Some(fields) = item.as_object_mut() else {
            return false;
        };
        for name in ["deal", "offer"] {
            let Some(part) = fields.get_mut(name) else {
                continue;
            };
            let mut is_proved = true;
            if let Some(Value::Array(proof)) = part.get_mut("proof") {
                proof.retain(|one| !has_rule(one));
                is_proved = !proof.is_empty();
            }
            if !is_proved || has_rule(part) {
                fields.remove(name);
            }
        }
        (fields.contains_key("deal") || fields.contains_key("offer")) && !has_rule(item)
    });
    hidden
}

#[cfg(test)]
#[allow(clippy::unwrap_used, reason = "tests")]
mod tests {
    use serde_json::json;

    use super::*;

    fn seen(kind: &str, data: &Value) -> Value {
        let message =
            json!({"v": 1, "seq": 7, "type": kind, "call": "c_1", "at_ms": 5, "data": data})
                .to_string();
        serde_json::from_slice(&for_page(kind, message.as_bytes())).unwrap()
    }

    fn card(change: &Value) -> Value {
        let mut card = json!({"id": "card-7", "check": 1, "level": "amber", "title_key": "check.price_changed", "why": {"line_id": "them-3"},
            "vars": {"now": {"kind": "amount", "value": 4_000}}, "proof": [{"kind": "call", "recording_id": "r_1", "quote": "five"}]});
        for (field, value) in change.as_object().unwrap() {
            card[field] = value.clone();
        }
        card
    }

    #[test]
    fn a_private_card_keeps_its_name_and_level_and_an_open_one_all_of_it() {
        let open = card(&json!({"private": false}));
        assert_eq!(
            seen("check.card", &json!({"card": open}))["data"]["card"],
            open
        );
        assert_eq!(
            seen("check.card", &json!({"card": card(&json!({}))}))["data"]["card"],
            card(&json!({}))
        );
        let rule = json!([{"kind": "call", "recording_id": "r_1"}, {"kind": "rule", "rule_id": "rule-3", "text": "MARKER"}]);
        for private in [
            json!({"private": true}),
            // Whoever writes it in another way means it, and a card of a rule may never forget it.
            json!({"private": "yes"}),
            json!({"private": null}),
            json!({"check": 6}),
            json!({"proof": rule}),
            json!({"why": {"line_id": "them-3", "rule_id": "rule-3"}}),
        ] {
            let check = card(&private)["check"].clone();
            let left = json!({"id": "card-7", "check": check, "level": "amber", "title_key": "check.price_changed", "private": true});
            for kind in ["check.card", "call.snapshot"] {
                let got = seen(
                    kind,
                    &json!({"part": 1, "last": true, "card": card(&private), "lines": []}),
                );
                assert_eq!(
                    got["data"],
                    json!({"part": 1, "last": true, "card": left, "lines": []}),
                    "{kind} {private}"
                );
                assert_eq!(
                    (&got["seq"], &got["type"], &got["call"], &got["at_ms"]),
                    (&json!(7), &json!(kind), &json!("c_1"), &json!(5))
                );
            }
        }
    }

    /// Once as a message of its own, and once in a snapshot, where it stands in `field`.
    fn both(kind: &str, field: &str, data: &Value) -> [Value; 2] {
        let part = json!({"part": 1, "last": true, field: data, "lines": []});
        let whole = seen("call.snapshot", &part)["data"].clone();
        assert_eq!(
            (&whole["part"], &whole["last"], &whole["lines"]),
            (&json!(1), &json!(true), &json!([])),
            "the rest of a snapshot stays"
        );
        [seen(kind, data)["data"].clone(), whole[field].clone()]
    }

    #[test]
    fn a_sentence_that_leans_on_a_rule_goes_whole_and_every_other_one_stays() {
        let web = json!({"kind": "web", "url": "https://example.com"});
        let say = |sources: &Value| json!({"id": "say-2", "purpose": "answer", "lang": "en", "text": "MARKER", "sources": sources});
        for sources in [
            json!([{"kind": "rule", "rule_id": "rule-3"}]),
            json!([web, {"kind": "rule", "text": "MARKER"}]),
        ] {
            assert_eq!(
                both("say.text", "say", &say(&sources)),
                [json!({}), Value::Null],
                "{sources}"
            );
        }
        let open = say(&json!([web]));
        assert_eq!(both("say.text", "say", &open), [open.clone(), open.clone()]);
        let empty = seen("say.text", &say(&json!([{"kind": "rule"}])));
        assert_eq!(
            empty,
            json!({"v": 1, "seq": 7, "type": "say.text", "call": "c_1", "at_ms": 5, "data": {}}),
            "its number stays"
        );
    }

    #[test]
    fn a_value_that_only_a_rule_proves_goes_with_it_and_one_with_another_proof_stays() {
        let rule = json!({"kind": "rule", "rule_id": "rule-3", "text": "MARKER"});
        let call = json!({"kind": "call", "recording_id": "r_1", "quote": "five"});
        let topic = json!({"id": "t-1", "names": {"en": "Website"}});
        let part = |value: &str, proof: &Value| json!({"value": {"kind": "amount", "value": value}, "proof": proof});
        let by_call = part("5000", &json!([call]));
        let items = json!({"state": "draft", "items": [
            {"id": "ag-1", "topic": topic, "deal": by_call, "offer": by_call},
            {"id": "ag-2", "topic": topic, "deal": part("5000", &json!([rule, call])), "offer": part("MARKER", &json!([rule]))},
            {"id": "ag-3", "topic": topic, "deal": part("MARKER", &json!([rule, rule]))},
            {"id": "ag-4", "topic": topic, "deal": by_call, "offer": {"value": {"value": "MARKER"}, "by": rule}},
            {"id": "ag-5", "topic": {"id": "t-2", "from": rule}, "deal": by_call},
            {"id": "ag-6", "topic": topic},
        ]});
        let left = json!({"state": "draft", "items": [
            {"id": "ag-1", "topic": topic, "deal": by_call, "offer": by_call},
            {"id": "ag-2", "topic": topic, "deal": by_call},
            {"id": "ag-4", "topic": topic, "deal": by_call},
            {"id": "ag-6", "topic": topic},
        ]});
        assert_eq!(
            both("agreed.changed", "agreed", &items),
            [left.clone(), left]
        );
    }

    #[test]
    fn the_names_times_and_costs_of_the_engines_reach_no_page() {
        let line = json!({"id": "them-1", "shown": {"text": "Five."}, "facts": []});
        let mut measured = line.clone();
        measured["meta"] = json!({"engine": "MARKER", "ms": 310, "cost_micro_usd": 7});
        for kind in FOR_PAGES
            .iter()
            .filter(|kind| kind.starts_with("line.") || kind.starts_with("fact."))
        {
            let got = seen(kind, &json!({"line": measured, "changed": []}));
            assert_eq!(got["data"], json!({"line": line, "changed": []}), "{kind}");
        }
        let got = seen(
            "call.snapshot",
            &json!({"part": 2, "lines": [measured, line, measured]}),
        );
        assert_eq!(got["data"], json!({"part": 2, "lines": [line, line, line]}));
    }

    #[test]
    fn a_new_type_with_a_known_beginning_comes_as_a_number_alone_too() {
        for kind in ["say.rule", "call.", "line.words.all", "check"] {
            let got = seen(kind, &json!({"text": "MARKER"}));
            assert_eq!(
                (&got["type"], &got["data"]),
                (&json!("hidden"), &json!({})),
                "{kind}"
            );
        }
    }

    #[test]
    fn a_type_that_nobody_here_knows_comes_as_a_number_alone() {
        let got = seen("rule.changed", &json!({"text": "MARKER"}));
        assert_eq!(
            got,
            json!({"v": 1, "seq": 7, "type": "hidden", "call": "c_1", "at_ms": 5, "data": {}})
        );
        let more = br#"{"v": 1, "seq": 7, "type": "job", "call": "c_1", "at_ms": 5, "do": "second_ear", "data": {"heard": "MARKER"}}"#;
        assert!(!String::from_utf8_lossy(&for_page("job", more)).contains("MARKER"));
        assert!(!String::from_utf8_lossy(&for_page("job", more)).contains("second_ear"));
    }

    #[test]
    fn a_line_goes_as_it_is_and_no_line_end_begins_another_field() {
        let line = r#"{"v":1,"seq":7,"type":"line.words","call":"c_1","at_ms":5,"data":{"line":{"shown":{"text":"نعم\ndata: no"}}}}"#;
        assert!(
            matches!(for_page("line.words", line.as_bytes()), Cow::Borrowed(same) if same == line.as_bytes())
        );
        assert_eq!(
            event(Some(7), line.as_bytes()),
            format!("id: 7\ndata: {line}\n\n")
        );
        let wide = "{\"v\": 1,\r\n\"seq\": 7, \"type\": \"line.words\",\n\n\"call\": \"c_1\", \"at_ms\": 5, \"data\": {}}";
        let sent = event(None, &for_page("line.words", wide.as_bytes()));
        assert_eq!(
            (
                sent.iter().filter(|byte| **byte == b'\n').count(),
                sent.contains(&b'\r')
            ),
            (2, false)
        );
    }

    #[test]
    fn the_number_in_an_address_is_read_or_left_alone() {
        for (query, from) in [
            ("from=12", Some(12)),
            ("lines=5&from=1", Some(1)),
            ("from=", None),
            ("from=-1", None),
            ("afrom=3", None),
            ("", None),
        ] {
            assert_eq!(from_of(Some(query)), from, "{query}");
        }
        assert_eq!(from_of(None), None);
    }
}
