//! Delete after use. Some vendors keep the clip or its text until they are told to delete it. A driver gives the delete
//! request to [`Copies`] as soon as it knows the vendor's id; the deletes go out when the driver is done, whether it
//! had an answer or failed, and nobody waits for them.
//!
//! For such a vendor (`Info::keeps_copy`) the call itself also goes on in the background after the caller's time limit
//! ([`crate::engine::Driver::linger`]), so the id of a late answer is still learned and its copy deleted.
//!
//! What may still lie there is said: every request of such a call that the vendor may have taken ([`crate::http`] counts
//! them) needs its delete, and every delete its success. Each one without is a log line with the engine's name, never
//! with an id, and is counted ([`crate::ClipEngine::copies_left`]).
//!
//! A restart forgets the deletes that were still to do. Where the vendor can list what it keeps, [`CleanUp`] finds those
//! copies by our mark and deletes them.

use std::collections::HashSet;
use std::fmt;
use std::future::Future;
use std::sync::{Arc, OnceLock};
use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering};
use std::time::Duration;

use reqwest::{Request, RequestBuilder};
use tokio::sync::watch;
use tokio::task::AbortHandle;
use tokio::time::MissedTickBehavior;

use crate::engine::Driver;
use crate::error::EngineError;
use crate::http::{Http, Outcome};

/// The waits before each further try. A vendor may refuse a delete while the job still runs, so the last ones are long.
const WAITS: [Duration; 5] =
    [Duration::from_millis(250), Duration::from_secs(1), Duration::from_secs(3), Duration::from_secs(10), Duration::from_secs(30)];
const ONE_TRY: Duration = Duration::from_secs(5);

/// The mark of a clip in the vendor's own field for one, to know it again among our customers' recordings. The same for
/// every clip: never an id of a call or a person.
pub const OURS: &str = "madad-clip";

tokio::task_local! {
    /// The requests of the running call that the vendor may have kept something of.
    static TAKEN: Arc<AtomicUsize>;
}

/// Runs a driver's call so that the requests the vendor may have taken are counted in [`Copies::counter`].
pub(crate) fn counting<F: Future>(counter: Arc<AtomicUsize>, call: F) -> impl Future<Output = F::Output> {
    TAKEN.scope(counter, call)
}

/// Counts a request that carries something to a vendor, before it goes out. Outside a call that needs deletes nothing is
/// counted.
pub(crate) fn may_be_taken() {
    let _ = TAKEN.try_with(|taken| taken.fetch_add(1, Ordering::Relaxed));
}

/// Whether the running call is one whose requests are counted: the vendor keeps a copy.
pub(crate) fn is_counting() -> bool {
    TAKEN.try_with(|_| ()).is_ok()
}

/// Takes it back: the vendor did not get the request, or refused it at the door.
pub(crate) fn was_not_taken() {
    let _ = TAKEN.try_with(|taken| taken.fetch_sub(1, Ordering::Relaxed));
}

/// Sends the deletes of one engine and knows how much is still under way.
#[derive(Clone)]
pub(crate) struct Eraser {
    engine: &'static str,
    http: Http,
    /// [`crate::engine::Driver::missing_is_gone`].
    missing_is_gone: bool,
    busy: Arc<watch::Sender<usize>>,
    left: Arc<AtomicU64>,
}

/// Counts as work under way until it is dropped.
pub(crate) struct Busy(Arc<watch::Sender<usize>>);

impl Drop for Busy {
    fn drop(&mut self) {
        self.0.send_modify(|count| *count = count.saturating_sub(1));
    }
}

impl Eraser {
    pub(crate) fn new(engine: &'static str, http: Http, missing_is_gone: bool) -> Self {
        Eraser { engine, http, missing_is_gone, busy: Arc::new(watch::Sender::new(0)), left: Arc::default() }
    }

    pub(crate) fn busy(&self) -> Busy {
        self.busy.send_modify(|count| *count += 1);
        Busy(Arc::clone(&self.busy))
    }

    pub(crate) fn copies(&self) -> Copies {
        Copies { eraser: self.clone(), deletes: Vec::new(), taken: Arc::default() }
    }

    /// Waits until nothing is under way, at most `limit`. False when something still is, or a copy may be left.
    pub(crate) async fn gone(&self, limit: Duration) -> bool {
        let mut busy = self.busy.subscribe();
        tokio::time::timeout(limit, busy.wait_for(|count| *count == 0)).await.is_ok() && self.left() == 0
    }

    /// How many copies may be left at the vendor.
    pub(crate) fn left(&self) -> u64 {
        self.left.load(Ordering::Relaxed)
    }

    /// A copy may be left: from now on this engine never says "all gone" again. `last`: what came of the last delete. The
    /// log says 0 when that had no answer, or when there was no id to delete.
    fn may_be_left(&self, last: Outcome, id_known: bool) {
        self.left.fetch_add(1, Ordering::Relaxed);
        let status = if let Outcome::Status(status) = last { status } else { 0 };
        let event = if status == 404 { "vendor_copy_not_found" } else { "vendor_copy_left" };
        tracing::warn!(event, engine = self.engine, status, id_known);
    }

    /// Deletes the copies that were there before `pace.old` and still are: by then no call works on them any more. By the
    /// two lists alone, so no clock of a vendor counts. One try each, the next round is soon.
    async fn erase_forgotten(&self, driver: &dyn Driver, pace: Pace, told: &mut HashSet<String>) -> Result<(), EngineError> {
        let Some(before) = driver.kept_copies() else {
            return Ok(());
        };
        let before = before.await?;
        tokio::time::sleep(pace.old).await;
        let Some(now) = driver.kept_copies().filter(|_| !before.is_empty()) else {
            return Ok(());
        };
        let now = now.await?;
        let _busy = self.busy();
        for path in now.into_iter().filter(|path| before.contains(path)) {
            let outcome = match self.http.delete(&path).build() {
                Ok(delete) => self.one_try(&delete).await,
                Err(_) => Outcome::NotSent,
            };
            // It stands in the list: a 404 is no sign that it is gone.
            if !matches!(outcome, Outcome::Status(200..=299)) && told.insert(path) {
                self.may_be_left(outcome, true);
            }
        }
        Ok(())
    }

    async fn erase(&self, delete: &Request) {
        let (mut waits, mut answer_lost) = (WAITS.into_iter(), false);
        let last = loop {
            let outcome = self.one_try(delete).await;
            match outcome {
                Outcome::Status(200..=299) => return,
                Outcome::Status(410) if self.missing_is_gone => return,
                // Our own try before it did the work. Without one, a wrong address answers the same for every clip.
                Outcome::Status(404) if self.missing_is_gone && answer_lost => return,
                // The vendor would say it again.
                Outcome::Status(404 | 410) => break outcome,
                Outcome::AnswerLost => answer_lost = true,
                Outcome::Status(_) | Outcome::NotSent => {}
            }
            match waits.next() {
                Some(wait) => tokio::time::sleep(wait).await,
                None => break outcome,
            }
        };
        self.may_be_left(last, true);
    }

    async fn one_try(&self, delete: &Request) -> Outcome {
        let Some(request) = delete.try_clone() else {
            return Outcome::NotSent;
        };
        tokio::time::timeout(ONE_TRY, self.http.status(request)).await.unwrap_or(Outcome::AnswerLost)
    }
}

/// The vendor's copies of one clip. Dropped with the driver's call, and then deleted.
pub struct Copies {
    eraser: Eraser,
    deletes: Vec<Request>,
    taken: Arc<AtomicUsize>,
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

    /// For [`counting`].
    pub(crate) fn counter(&self) -> Arc<AtomicUsize> {
        Arc::clone(&self.taken)
    }
}

impl Drop for Copies {
    fn drop(&mut self) {
        let deletes = std::mem::take(&mut self.deletes);
        for _ in deletes.len()..self.taken.load(Ordering::Relaxed) {
            self.eraser.may_be_left(Outcome::NotSent, false);
        }
        if deletes.is_empty() {
            return;
        }
        let Ok(runtime) = tokio::runtime::Handle::try_current() else {
            for _ in &deletes {
                self.eraser.may_be_left(Outcome::NotSent, true);
            }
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

/// When forgotten copies are looked for.
#[derive(Debug, Clone, Copy)]
pub(crate) struct Pace {
    /// A copy that is there for so long belongs to no open call.
    pub(crate) old: Duration,
    /// From one round to the next.
    pub(crate) every: Duration,
}

impl Pace {
    pub(crate) const USUAL: Pace = Pace { old: Duration::from_secs(2 * 60), every: Duration::from_secs(10 * 60) };
}

/// The rounds of one engine that look for forgotten copies. They end with it.
#[derive(Default)]
pub(crate) struct CleanUp {
    /// None: no rounds.
    pace: Option<Pace>,
    running: OnceLock<AbortHandle>,
}

impl CleanUp {
    pub(crate) fn at(pace: Pace) -> Self {
        CleanUp { pace: Some(pace), running: OnceLock::new() }
    }

    /// The first call inside a runtime starts them. An engine may be made before there is one.
    pub(crate) fn start(&self, driver: &Arc<dyn Driver>, eraser: &Eraser) {
        let (Some(pace), Ok(runtime)) = (self.pace, tokio::runtime::Handle::try_current()) else {
            return;
        };
        self.running.get_or_init(|| {
            let (driver, eraser) = (Arc::clone(driver), eraser.clone());
            let rounds = async move {
                let (mut told, mut next) = (HashSet::new(), tokio::time::interval(pace.every));
                next.set_missed_tick_behavior(MissedTickBehavior::Delay);
                loop {
                    next.tick().await;
                    if let Err(error) = eraser.erase_forgotten(driver.as_ref(), pace, &mut told).await {
                        tracing::warn!(event = "vendor_copies_not_listed", engine = eraser.engine, status = error.name());
                    }
                }
            };
            runtime.spawn(rounds).abort_handle()
        });
    }
}

impl Drop for CleanUp {
    fn drop(&mut self) {
        if let Some(running) = self.running.get() {
            running.abort();
        }
    }
}
