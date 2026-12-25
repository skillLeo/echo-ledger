//! Delete after use. Some vendors keep the clip or its text until they are told to delete it. A driver gives the delete
//! request to [`Copies`] as soon as it knows the vendor's id; the deletes go out when the driver is done, whether it
//! had an answer or failed, and nobody waits for them.
//!
//! For such a vendor (`Info::keeps_copy`) the call itself also goes on in the background after the caller's time limit,
//! so the id of a late answer is still learned and its copy deleted.

use std::fmt;
use std::sync::Arc;
use std::time::Duration;

use reqwest::{Request, RequestBuilder};
use tokio::sync::watch;

use crate::http::Http;

/// The waits before each try. A vendor may refuse a delete while the job still runs, so the last ones are long.
const WAITS: [Duration; 6] = [
    Duration::ZERO,
    Duration::from_millis(250),
    Duration::from_secs(1),
    Duration::from_secs(3),
    Duration::from_secs(10),
    Duration::from_secs(30),
];
const ONE_TRY: Duration = Duration::from_secs(5);

/// Sends the deletes of one engine and knows how much is still under way.
#[derive(Clone)]
pub(crate) struct Eraser {
    engine: &'static str,
    http: Http,
    busy: Arc<watch::Sender<usize>>,
}

/// Counts as work under way until it is dropped.
pub(crate) struct Busy(Arc<watch::Sender<usize>>);

impl Drop for Busy {
    fn drop(&mut self) {
        self.0.send_modify(|count| *count = count.saturating_sub(1));
    }
}

impl Eraser {
    pub(crate) fn new(engine: &'static str, http: Http) -> Self {
        Eraser { engine, http, busy: Arc::new(watch::Sender::new(0)) }
    }

    pub(crate) fn busy(&self) -> Busy {
        self.busy.send_modify(|count| *count += 1);
        Busy(Arc::clone(&self.busy))
    }

    pub(crate) fn copies(&self) -> Copies {
        Copies { eraser: self.clone(), deletes: Vec::new() }
    }

    /// Waits until nothing is under way, at most `limit`. False when something still is.
    pub(crate) async fn done(&self, limit: Duration) -> bool {
        let mut busy = self.busy.subscribe();
        tokio::time::timeout(limit, busy.wait_for(|count| *count == 0)).await.is_ok()
    }

    async fn erase(&self, delete: &Request) {
        let mut last = None;
        for wait in WAITS {
            tokio::time::sleep(wait).await;
            let Some(request) = delete.try_clone() else {
                break;
            };
            last = tokio::time::timeout(ONE_TRY, self.http.status(request)).await.ok().flatten();
            // Gone already is as good as deleted.
            if last.is_some_and(|status| status.is_success() || matches!(status.as_u16(), 404 | 410)) {
                return;
            }
        }
        let status = last.map_or(0, |status| status.as_u16());
        tracing::warn!(event = "vendor_copy_left", engine = self.engine, status);
    }
}

/// The vendor's copies of one clip. Dropped with the driver's call, and then deleted.
pub struct Copies {
    eraser: Eraser,
    deletes: Vec<Request>,
}

impl fmt::Debug for Copies {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Copies({})", self.deletes.len())
    }
}

impl Copies {
    /// Remembers a delete for the end. The last one added goes out first, one after the other: a job before the file it
    /// was made from. An id in the path must have passed [`crate::http::path_id`].
    pub fn delete_later(&mut self, delete: RequestBuilder) {
        if let Ok(delete) = delete.build() {
            self.deletes.push(delete);
        }
    }
}

impl Drop for Copies {
    fn drop(&mut self) {
        let deletes = std::mem::take(&mut self.deletes);
        if deletes.is_empty() {
            return;
        }
        let Ok(runtime) = tokio::runtime::Handle::try_current() else {
            tracing::warn!(event = "vendor_copy_left", engine = self.eraser.engine, status = 0);
            return;
        };
        let (eraser, busy) = (self.eraser.clone(), self.eraser.busy());
        runtime.spawn(async move {
            let _busy = busy;
            for delete in deletes.iter().rev() {
                eraser.erase(delete).await;
            }
        });
    }
}
