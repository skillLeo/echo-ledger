//! The agreement of a call goes to the server: `POST /api/internal/madad/calls/agreement`, docs/MADAD_API.md.
//!
//! The call says what is agreed now, each time that changes. This task sends it: after a moment, in which the other side may
//! still take the yes back; the same words again until the server has answered; and the next one only after that. It outlives
//! the call for as long as the server takes an agreement, and no longer.
//!
//! Nothing agreed any more is told as well, with no points. The server then takes the agreement of this call back, but for the
//! topics that the message keeps: they were agreed before this relay was there.

use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::Duration;

use serde_json::{Value, json};
use tokio::sync::mpsc;
use tokio::task::JoinHandle;
use tokio::time::{Instant, sleep, sleep_until};

use crate::internal::{InternalApi, InternalError};

pub const PATH: &str = "/api/internal/madad/calls/agreement";
/// After a yes: what they say in the next four seconds still belongs to it, and an ear may take six for that.
const SETTLES: Duration = Duration::from_secs(10);
/// Between two tries when the server cannot be reached or is busy: the first wait, then twice as long each time.
const FIRST_WAIT: Duration = Duration::from_secs(1);
const LONGEST_WAIT: Duration = Duration::from_secs(30);
/// Which agreements the app has from before this relay. The relay before may still be sending the newest of them, and tries at
/// least once in [`LONGEST_WAIT`]: its word has to be there first, or it would come after this one and stand.
const NEWS: Duration = Duration::from_secs(40);
/// So long after the end of a call the server still takes its agreement.
const TAKEN_AFTER: Duration = Duration::from_secs(10 * 60);

/// What is agreed now.
#[derive(Clone)]
pub(super) struct Agreement {
    /// The number of the file choice, and the languages of the card.
    pub file_v: u64,
    pub langs: Vec<&'static str>,
    /// When both had said yes, or when that was over. For the server it is the name of this message: each has another one.
    pub at: String,
    /// When both had said yes, when that was before `at`: a point went since then, or an older value counts again. The app has
    /// this time, and finds by it what is saved.
    pub yes_at: Option<String>,
    /// The points as the server takes them. None: nothing is agreed any more.
    pub items: Vec<Value>,
    /// The topics that were agreed in this call before this relay was there, each with its version and its yes. The server
    /// keeps them as it has them, and none that it has in another version.
    pub keeps: Vec<Value>,
    /// One of them is not agreed any more. The server has it from another relay, so it has to be told in any case.
    pub is_less: bool,
    /// Nobody told the server yet which versions these are. That is told in any case too, after [`NEWS`] or with the next yes.
    pub is_news: bool,
}

impl Agreement {
    fn has_to_be_told(&self) -> bool {
        self.is_less || self.is_news
    }
}

/// The points of an agreement, and the topics it keeps.
type There = (Vec<Value>, Vec<Value>);

pub(super) enum Order {
    Now(Agreement),
    /// This record is over, with what is agreed in it.
    Over,
    /// Another file is open. What was agreed for the old one and has not left yet is not for the new one.
    OtherFile,
}

/// The way to the task. Without it nothing more comes, and the task ends when all is sent.
pub(super) struct Saver {
    orders: mpsc::UnboundedSender<(Order, u64)>,
    task: JoinHandle<()>,
    /// How often it was stopped.
    stops: Arc<AtomicU64>,
}

/// An agreement on its way. It goes on for as long as nobody stopped it after it was given.
struct Way<'a> {
    server: &'a InternalApi,
    call: &'a str,
    orders: &'a mpsc::UnboundedReceiver<(Order, u64)>,
    stops: &'a AtomicU64,
}

impl Saver {
    pub fn new(server: Arc<InternalApi>, call: String) -> Self {
        let (orders, from_call) = mpsc::unbounded_channel();
        let stops = Arc::new(AtomicU64::new(0));
        let task = tokio::spawn(run(server, call, from_call, stops.clone()));
        Saver {
            orders,
            task,
            stops,
        }
    }

    pub fn tell(&self, order: Order) {
        let _ = self
            .orders
            .send((order, self.stops.load(Ordering::Acquire)));
    }

    /// The call may not have an agreement any more: what was given before and has not reached the server stays here. Only
    /// what takes one back still goes.
    pub fn stop(&self) {
        self.stops.fetch_add(1, Ordering::AcqRel);
    }

    /// The call is over. What it has agreed is sent at once.
    pub fn end(self) -> JoinHandle<()> {
        self.tell(Order::Over);
        self.task
    }
}

async fn run(
    server: Arc<InternalApi>,
    call: String,
    mut orders: mpsc::UnboundedReceiver<(Order, u64)>,
    stops: Arc<AtomicU64>,
) {
    // The points the server has for this record. `None`: a try had no good end, so nobody knows.
    let mut there: Option<There> = Some(There::default());
    // Only an agreement waits, and what was agreed before. What takes one back never does, so nothing can come between.
    let mut waits: Option<(Instant, Agreement, u64)> = None;
    loop {
        let due = waits.as_ref().map(|(due, ..)| *due);
        let order = tokio::select! {
            order = orders.recv() => order,
            () = sleep_until(due.unwrap_or_else(Instant::now)), if due.is_some() => {
                if let Some((_, agreement, given)) = waits.take() {
                    there = way(&server, &call, &orders, &stops).send(agreement, given).await;
                }
                continue;
            }
        };
        let (order, given) = order.map_or((None, 0), |(order, given)| (Some(order), given));
        match order {
            Some(Order::Now(mut agreement)) => {
                // What still waits may be about a point that the server has from another relay. That is told in any case.
                if let Some((_, waiting, _)) = waits.take() {
                    agreement.is_less |= waiting.is_less;
                    agreement.is_news |= waiting.is_news;
                }
                // Said again before it left, or back to what the server has: there is nothing to tell.
                let is_there = |(items, keeps): &There| {
                    *items == agreement.items && (items.is_empty() || *keeps == agreement.keeps)
                };
                if !agreement.has_to_be_told() && there.as_ref().is_some_and(is_there) {
                    continue;
                }
                let wait = match (agreement.items.is_empty(), agreement.is_less) {
                    (false, _) => Some(SETTLES),
                    (true, false) if agreement.is_news => Some(NEWS),
                    (true, _) => None,
                };
                if let Some(wait) = wait {
                    waits = Some((Instant::now() + wait, agreement, given));
                } else {
                    there = way(&server, &call, &orders, &stops)
                        .send(agreement, given)
                        .await;
                }
            }
            Some(Order::OtherFile) => (waits, there) = (None, Some(There::default())),
            Some(Order::Over) | None => {
                if let Some((_, agreement, given)) = waits.take() {
                    way(&server, &call, &orders, &stops)
                        .send(agreement, given)
                        .await;
                }
                there = Some(There::default());
                if order.is_none() {
                    return;
                }
            }
        }
    }
}

fn way<'a>(
    server: &'a InternalApi,
    call: &'a str,
    orders: &'a mpsc::UnboundedReceiver<(Order, u64)>,
    stops: &'a AtomicU64,
) -> Way<'a> {
    Way {
        server,
        call,
        orders,
        stops,
    }
}

impl Way<'_> {
    /// Until the server has answered, and while it may still take it: the points it has then. `given`: how often it had been
    /// stopped then. Never a word or a value in the log.
    async fn send(&self, agreement: Agreement, given: u64) -> Option<There> {
        let Agreement {
            file_v,
            langs,
            at,
            yes_at,
            items,
            keeps,
            ..
        } = agreement;
        let call = self.call;
        let mut body = json!({"call": call, "file_v": file_v, "langs": langs, "agreed_at": at, "items": items});
        if !keeps.is_empty() {
            body["keeps"] = json!(keeps);
        }
        if let Some(yes_at) = yes_at {
            body["yes_at"] = json!(yes_at);
        }
        let body = body.to_string().into_bytes();
        let (mut wait, mut ended) = (FIRST_WAIT, None);
        loop {
            if !items.is_empty() && self.stops.load(Ordering::Acquire) != given {
                tracing::info!(event = "agreement_stopped", call, points = items.len());
                return None;
            }
            let error = match self.server.ask(PATH, body.clone()).await {
                Ok(_) => {
                    tracing::info!(event = "agreement_saved", call, points = items.len());
                    return Some((items, keeps));
                }
                Err(error) => error,
            };
            let is_final = matches!(error, InternalError::Status(400..=499))
                && !matches!(error, InternalError::Status(401 | 408 | 425 | 429));
            // The sender is gone with the call.
            let is_late = self.orders.is_closed()
                && ended.get_or_insert_with(Instant::now).elapsed() >= TAKEN_AFTER;
            if is_final || is_late {
                tracing::warn!(event = "agreement_not_saved", call, points = items.len(), reason = %error);
                return None;
            }
            // Once, and not twice a minute.
            if wait == FIRST_WAIT {
                tracing::warn!(event = "agreement_waits", call, reason = %error);
            }
            sleep(wait).await;
            wait = (wait * 2).min(LONGEST_WAIT);
        }
    }
}
