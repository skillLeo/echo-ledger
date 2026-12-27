//! "What did I miss?": our user presses the button, and at most three points of the last minute come back, each in words that
//! were said. What may be told, and which words, code decides (`madad-missed`); a small model only says which of them matter,
//! by their numbers. Here stand the minute, the request and its clock.
//!
//! How a call uses it:
//! 1. A record begins, also one after another in the same connection: [`Minute::begin`].
//! 2. Every line of the call goes into [`Minute::line`], and out with [`Minute::gone`].
//! 3. The button: [`Minute::ask`]. Then [`Minute::next`] waits for the points, as the app gets them.
//! 4. The checks were switched off, or the ticket is over: [`Minute::stop`].
//!
//! **The time.** 1.5 seconds from the press, all together. After that, or without a key, room or money, code chooses: the
//! newest lines with a clear number, as they are then. When there is none, nothing comes, and the window says so in its own words.
//!
//! **What the model gets.** The settled lines of these 60 seconds and which side said them. No name, no fact, no rule and no
//! file. Its answer is numbers, so nothing that is said in the call can put a word on the screen that nobody said.
//!
//! No word of the call is in a log line, an error or a `Debug` text.

use std::collections::VecDeque;
use std::fmt;
use std::future::poll_fn;
use std::pin::Pin;
use std::sync::Arc;
use std::task::{Context, Poll};
use std::time::Duration;

use axum::body::Bytes;
use futures_util::future::BoxFuture;
use madad_missed::{Missed, Point, Request, WINDOW_MS};
use madad_record::record::Line;
use serde_json::{Value, json};
use tokio::time::{Instant, Sleep, sleep_until};

use super::look::FirstLook;
use super::used::{Asker, Kind, Question, WhyNot};
use crate::hearing::numbers::row_of;
use crate::provider::Usage;
use crate::text::upper_tokens;

pub const MODEL: &str = "claude-haiku-5-5";
/// All the time there is from the press.
pub const IN_TIME: Duration = Duration::from_millis(1_500);
/// The call tells no line that ended more than [`WINDOW_MS`] before the answer is there, and an answer takes its time. So a
/// press looks a little less far back, and no point is chosen that the window would not get.
const BACK_MS: u64 = WINDOW_MS - 2_000;
/// Three numbers and the signs around them.
const MOST_TOKENS: u32 = 60;
/// Nobody says so many lines in a minute.
const MOST_LINES: usize = 200;
/// Nobody says so much in one line either. All lines are read again at each press.
pub(super) const MOST_BYTES: usize = 6_000;
const MOST_FACTS: usize = 100;

/// The last minute of one call.
#[derive(Default)]
pub struct Minute {
    /// The newest form of each line, in the order in which they began to be told.
    lines: VecDeque<Line>,
    asking: Option<Asking>,
    /// How many presses had something to tell from. It goes on when another record begins: no id comes twice in a call.
    presses: u64,
}

struct Asking {
    missed: Missed,
    /// The lines the model was asked about.
    lines: Vec<Line>,
    /// Where the recording was when our user pressed.
    at_ms: u64,
    /// In a pause the recording stands still, so the place alone does not tell two presses apart.
    press: u64,
    /// The language our user reads.
    reads: String,
    over: Pin<Box<Sleep>>,
    /// `None`: nobody was asked.
    answer: Option<BoxFuture<'static, Result<String, WhyNot>>>,
}

/// Numbers only.
impl fmt::Debug for Minute {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Minute").field("lines", &self.lines.len()).field("asking", &self.asking.is_some()).finish()
    }
}

impl Minute {
    /// Another record begins, with nothing of the one before: no line of it, and no answer to its press.
    pub fn begin(&mut self) {
        *self = Self { presses: self.presses, ..Self::default() };
    }

    /// A line as it stands now, told at `at_ms` of the recording.
    pub fn line(&mut self, line: &Line, at_ms: u64) {
        if is_too_long(line) {
            // What it was before is not what was said.
            return self.gone(&line.id);
        }
        match self.lines.iter_mut().find(|known| known.id == line.id) {
            Some(known) => known.clone_from(line),
            None => self.lines.push_back(line.clone()),
        }
        // One that is still spoken has no end.
        self.lines.retain(|line| line.end_ms.is_none_or(|end| end + WINDOW_MS >= at_ms));
        if self.lines.len() > MOST_LINES {
            self.lines.pop_front();
        }
    }

    pub fn gone(&mut self, line_id: &str) {
        self.lines.retain(|line| line.id != line_id);
    }

    /// Our user pressed the button at `at_ms` of the recording, and reads the language `reads`. A second press while the first
    /// one still waits gets the same answer. Without an `asker` no model is asked.
    pub fn ask(&mut self, asker: Option<&Asker>, model: &Arc<FirstLook>, at_ms: u64, reads: &str) {
        if self.asking.is_some() {
            return;
        }
        let missed = self.missed(at_ms);
        let until = Instant::now() + IN_TIME;
        let answer = match missed.request() {
            Some(request) => asker.and_then(|asker| send(asker, model, &request, reads, until).ok()),
            // One line, and something clear in it: code tells it, and there is nothing to choose.
            None if !missed.without_model().is_empty() => None,
            None => return,
        };
        let lines = self.lines.iter().cloned().collect();
        self.presses += 1;
        self.asking = Some(Asking { missed, lines, at_ms, press: self.presses, reads: reads.to_owned(), over: Box::pin(sleep_until(until)), answer });
    }

    /// The minute before `at_ms`, of the lines as they are now.
    fn missed(&self, at_ms: u64) -> Missed {
        Missed::new(self.lines.iter().filter(|line| line.end_ms.is_none_or(|end| end + BACK_MS >= at_ms)), at_ms)
    }

    /// Nothing comes any more for the last press. The lines stay: the checks may be switched on again in the same minute.
    pub fn stop(&mut self) {
        self.asking = None;
    }

    /// The points for the last press, as `say` takes them (`FromChecks` in services/madad-record). It may be dropped and called
    /// again at any time; when there is nothing to tell, and without a press, it waits for ever.
    pub async fn next(&mut self) -> Value {
        poll_fn(|cx| self.poll_next(cx)).await
    }

    fn poll_next(&mut self, cx: &mut Context<'_>) -> Poll<Value> {
        let Some(asking) = &mut self.asking else { return Poll::Pending };
        let answer = match &mut asking.answer {
            // The clock first: an answer that lay here while the call was busy is late as well.
            Some(_) if asking.over.as_mut().poll(cx).is_ready() => None,
            Some(answer) => match answer.as_mut().poll(cx) {
                Poll::Ready(answer) => answer.ok(),
                Poll::Pending => return Poll::Pending,
            },
            None => None,
        };
        let Some(asking) = self.asking.take() else { return Poll::Pending };
        match self.say(&asking, answer.as_deref()) {
            Some(say) => Poll::Ready(say),
            None => Poll::Pending,
        }
    }

    fn say(&self, asking: &Asking, answer: Option<&str>) -> Option<Value> {
        let now = |id: &str| self.lines.iter().find(|line| line.id == id);
        let was = |id: &str| asking.lines.iter().find(|line| line.id == id);
        let is_same = |point: &Point| now(&point.line_id).zip(was(&point.line_id)).is_some_and(|(now, was)| says(now) == says(was));
        let by_code = self.missed(asking.at_ms).without_model();
        // Other words or a doubt came to one line while the model read: only this line is told as code tells it now, or not
        // at all. The others were chosen well.
        let as_it_is = |point: Point| if is_same(&point) { Some(point) } else { by_code.iter().find(|new| new.line_id == point.line_id).cloned() };
        let chosen = answer.map(|answer| asking.missed.points(answer)).unwrap_or_default();
        let mut points: Vec<Point> = chosen.into_iter().filter_map(as_it_is).collect();
        if points.is_empty() {
            points = by_code;
        }
        let newest = points.last()?;
        let made_from: Vec<Value> = points.iter().filter_map(|point| now(&point.line_id)).map(|line| json!({"line_id": line.id, "text": line.shown.text})).collect();
        let id = format!("missed-{}-{}", asking.at_ms, asking.press);
        let item = json!({"id": id, "purpose": "missed", "lang": asking.reads, "points": points, "why": {"line_id": newest.line_id}});
        Some(json!({"made_from": made_from, "item": item}))
    }
}

fn is_too_long(line: &Line) -> bool {
    let heard = line.heard.as_ref().map(|heard| &heard.text);
    let translation = line.translation.as_ref().map(|translation| &translation.text);
    line.facts.len() > MOST_FACTS || [Some(&line.shown.text), heard, translation].into_iter().flatten().any(|text| text.len() > MOST_BYTES)
}

/// What a point of this line is made of. That a second ear agreed, for example, changes none.
fn says(line: &Line) -> impl PartialEq + '_ {
    (&line.side, &line.state, line.echo, &line.lang, &line.shown.text, &line.translation, &line.facts)
}

/// The question leaves with the first poll. An error: it may not.
fn send(asker: &Asker, model: &Arc<FirstLook>, request: &Request, reads: &str, until: Instant) -> Result<BoxFuture<'static, Result<String, WhyNot>>, WhyNot> {
    let key = model.key().ok_or(WhyNot::NoKey)?;
    let (instruction, text) = (request.instruction(), request.text());
    let body: Bytes = json!({
        "model": MODEL,
        "thinking": {"type": "disabled"},
        "output_config": {"effort": "low", "format": {"type": "json_schema", "schema": form()}},
        "system": [{"type": "text", "text": instruction}],
        "messages": [{"role": "user", "content": [{"type": "text", "text": text}]}],
        "max_tokens": MOST_TOKENS,
    })
    .to_string()
    .into();
    let input_tokens = std::str::from_utf8(&body).map_or(u32::MAX, upper_tokens);
    let most = Usage { input_tokens, output_tokens: MOST_TOKENS, ..Usage::default() };
    let leave = asker.open(Question { kind: Kind::Missed, model: MODEL, language: row_of(reads, false), most, until })?;
    Ok(Box::pin(model.clone().text(key, body, leave)))
}

/// The form of the answer: numbers and nothing else.
fn form() -> Value {
    json!({"type": "object", "required": ["points"], "additionalProperties": false, "properties": {"points": {"type": "array", "items": {"type": "integer"}}}})
}
