//! The agreement of a call goes to the server: `POST /api/internal/madad/calls/agreement`, docs/MADAD_API.md.
//!
//! The call says what is agreed now, each time that changes. This task sends it: after a moment, in which the other side may
//! still take the yes back; the same words again until the server has answered; and the next one only after that. It outlives
//! the call for as long as the server takes an agreement, and no longer.
//!
//! Nothing agreed any more is told as well, with no points. The server then takes the agreement of this call back.

use std::sync::Arc;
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
    /// The points as the server takes them. None: nothing is agreed any more.
    pub items: Vec<Value>,
}

pub(super) enum Order {
    Now(Agreement),
    /// This record is over, with what is agreed in it.
    Over,
    /// Another file is open. What was agreed for the old one and has not left yet is not for the new one.
    OtherFile,
}

/// The way to the task. Without it nothing more comes, and the task ends when all is sent.
pub(super) struct Saver {
    orders: mpsc::UnboundedSender<Order>,
    task: JoinHandle<()>,
}

impl Saver {
    pub fn new(server: Arc<InternalApi>, call: String) -> Self {
        let (orders, from_call) = mpsc::unbounded_channel();
        let task = tokio::spawn(run(server, call, from_call));
        Saver { orders, task }
    }

    pub fn tell(&self, order: Order) {
        let _ = self.orders.send(order);
    }

    /// The call is over. What it has agreed is sent at once.
    pub fn end(self) -> JoinHandle<()> {
        self.tell(Order::Over);
        self.task
    }
}

async fn run(server: Arc<InternalApi>, call: String, mut orders: mpsc::UnboundedReceiver<Order>) {
    // The points the server has for this record. `None`: a try had no good end, so nobody knows.
    let mut there: Option<Vec<Value>> = Some(Vec::new());
    // Only an agreement waits. What takes one back never does, so nothing can come between.
    let mut waits: Option<(Instant, Agreement)> = None;
    loop {
        let due = waits.as_ref().map(|(due, _)| *due);
        let order = tokio::select! {
            order = orders.recv() => order,
            () = sleep_until(due.unwrap_or_else(Instant::now)), if due.is_some() => {
                if let Some((_, agreement)) = waits.take() {
                    there = send(&server, &call, agreement, &orders).await;
                }
                continue;
            }
        };
        match order {
            Some(Order::Now(agreement)) => {
                waits = None;
                // Said again before it left, or back to what the server has: there is nothing to tell.
                if there.as_ref() == Some(&agreement.items) {
                    continue;
                }
                if agreement.items.is_empty() {
                    there = send(&server, &call, agreement, &orders).await;
                } else {
                    waits = Some((Instant::now() + SETTLES, agreement));
                }
            }
            Some(Order::OtherFile) => (waits, there) = (None, Some(Vec::new())),
            Some(Order::Over) | None => {
                if let Some((_, agreement)) = waits.take() {
                    send(&server, &call, agreement, &orders).await;
                }
                there = Some(Vec::new());
                if order.is_none() {
                    return;
                }
            }
        }
    }
}

/// Until the server has answered, and while it may still take it: the points it has then. Never a word or a value in the log.
async fn send(
    server: &InternalApi,
    call: &str,
    agreement: Agreement,
    orders: &mpsc::UnboundedReceiver<Order>,
) -> Option<Vec<Value>> {
    let Agreement {
        file_v,
        langs,
        at,
        items,
    } = agreement;
    let body =
        json!({"call": call, "file_v": file_v, "langs": langs, "agreed_at": at, "items": items})
            .to_string()
            .into_bytes();
    let (mut wait, mut ended) = (FIRST_WAIT, None);
    loop {
        let error = match server.ask(PATH, body.clone()).await {
            Ok(_) => {
                tracing::info!(event = "agreement_saved", call, points = items.len());
                return Some(items);
            }
            Err(error) => error,
        };
        let is_final = matches!(error, InternalError::Status(400..=499))
            && !matches!(error, InternalError::Status(401 | 408 | 425 | 429));
        // The sender is gone with the call.
        let is_late =
            orders.is_closed() && ended.get_or_insert_with(Instant::now).elapsed() >= TAKEN_AFTER;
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
