//! How much may run at the same time and how much it may cost: a [`Limit`] for each call, inside one for all calls.
//!
//! Money is set aside before a clip leaves, at the highest price it can have, and corrected when the bill is known. So
//! many calls at once can never spend more than the limit together. What does not come back (a late answer, a broken
//! connection) stays counted at its highest price: nobody knows whether the vendor bills it.

use std::sync::{Arc, Mutex, MutexGuard, PoisonError};

use tokio::sync::watch;

use super::news::Why;
use crate::engine::Pending;

/// The highest numbers of a [`Limit`].
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Highest {
    /// Places that are heard again at the same time.
    pub loops: usize,
    /// Money in millionths of a US dollar, for the whole life of the [`Limit`]: a call's own, or a new one each day.
    pub micro_usd: u64,
}

/// What may still run and be spent. A clone is the same limit.
#[derive(Debug, Clone)]
pub struct Limit(Arc<Inner>);

#[derive(Debug)]
struct Inner {
    highest: Highest,
    used: Mutex<Used>,
    stopped: watch::Sender<bool>,
    around: Option<Limit>,
}

#[derive(Debug, Default)]
struct Used {
    loops: usize,
    micro_usd: u64,
}

impl Limit {
    /// For all calls together.
    pub fn new(highest: Highest) -> Self {
        Limit::with(highest, None)
    }

    /// For one call: what it uses counts here and in `self`.
    pub fn inside(&self, highest: Highest) -> Self {
        Limit::with(highest, Some(self.clone()))
    }

    fn with(highest: Highest, around: Option<Limit>) -> Self {
        Limit(Arc::new(Inner { highest, used: Mutex::default(), stopped: watch::Sender::new(false), around }))
    }

    /// Ends every loop that runs under this limit, and lets no new one start: the call is over, or the feature was
    /// switched off. It cannot be taken back; make a new limit.
    pub fn stop(&self) {
        self.0.stopped.send_replace(true);
    }

    /// The money that is spent or set aside.
    pub fn micro_usd(&self) -> u64 {
        self.used().micro_usd
    }

    /// The loops that run now.
    pub fn loops(&self) -> usize {
        self.used().loops
    }

    fn used(&self) -> MutexGuard<'_, Used> {
        self.0.used.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// Room for one more loop, here and in the limit around.
    pub(super) fn enter(&self) -> Result<Pass, Why> {
        if *self.0.stopped.borrow() {
            return Err(Why::Stopped);
        }
        {
            let mut used = self.used();
            if used.loops >= self.0.highest.loops {
                return Err(Why::TooMany);
            }
            used.loops += 1;
        }
        let mut pass = Pass { limit: self.clone(), _around: None };
        if let Some(around) = &self.0.around {
            pass._around = Some(Box::new(around.enter()?));
        }
        Ok(pass)
    }

    /// Sets `price` aside, here and in the limit around. `None`: it does not fit.
    pub(super) fn hold(&self, price: u64) -> Option<Held> {
        {
            let mut used = self.used();
            used.micro_usd = used.micro_usd.checked_add(price).filter(|sum| *sum <= self.0.highest.micro_usd)?;
        }
        let mut held = Held { limit: self.clone(), price, around: None };
        if let Some(around) = &self.0.around {
            match around.hold(price) {
                Some(there) => held.around = Some(Box::new(there)),
                None => {
                    held.settle(0);
                    return None;
                }
            }
        }
        Some(held)
    }

    /// Ready when this limit or the one around it is stopped.
    pub(super) fn when_stopped(&self) -> Pending<'_, ()> {
        Box::pin(async move {
            let mut stopped = self.0.stopped.subscribe();
            let own = async {
                while !*stopped.borrow_and_update() {
                    if stopped.changed().await.is_err() {
                        std::future::pending::<()>().await;
                    }
                }
            };
            match &self.0.around {
                Some(around) => tokio::select! { biased; () = own => {}, () = around.when_stopped() => {} },
                None => own.await,
            }
        })
    }
}

/// The place of one running loop; given back when it is dropped.
#[derive(Debug)]
pub(super) struct Pass {
    limit: Limit,
    _around: Option<Box<Pass>>,
}

impl Drop for Pass {
    fn drop(&mut self) {
        let mut used = self.limit.used();
        used.loops = used.loops.saturating_sub(1);
    }
}

/// Money set aside for one question. Dropped without [`Held::settle`] it stays spent.
#[derive(Debug)]
pub(super) struct Held {
    limit: Limit,
    price: u64,
    around: Option<Box<Held>>,
}

impl Held {
    /// The bill is known.
    pub(super) fn settle(self, micro_usd: u64) {
        {
            let mut used = self.limit.used();
            used.micro_usd = used.micro_usd.saturating_sub(self.price).saturating_add(micro_usd);
        }
        if let Some(around) = self.around {
            around.settle(micro_usd);
        }
    }
}

#[cfg(test)]
#[allow(clippy::unwrap_used)]
mod tests {
    use super::*;

    #[test]
    fn a_call_can_use_no_more_than_its_own_and_no_more_than_all_calls_together() {
        let all = Limit::new(Highest { loops: 3, micro_usd: 1_000 });
        let (one, two) = (all.inside(Highest { loops: 2, micro_usd: 700 }), all.inside(Highest { loops: 2, micro_usd: 700 }));
        let passes = [one.enter().unwrap(), one.enter().unwrap(), two.enter().unwrap()];
        assert_eq!((one.enter().unwrap_err(), two.enter().unwrap_err()), (Why::TooMany, Why::TooMany));
        assert_eq!((one.loops(), two.loops(), all.loops()), (2, 1, 3), "a loop that did not fit leaves nothing behind");
        drop(passes);
        assert_eq!((one.loops(), two.loops(), all.loops()), (0, 0, 0));

        let held = one.hold(600).unwrap();
        assert!(one.hold(101).is_none() && two.hold(401).is_none());
        assert_eq!((one.micro_usd(), two.micro_usd(), all.micro_usd()), (600, 0, 600));
        held.settle(50);
        assert_eq!((one.micro_usd(), all.micro_usd()), (50, 50), "the bill was lower");
        drop(two.hold(700).unwrap());
        assert_eq!((two.micro_usd(), all.micro_usd()), (700, 750), "no bill came: the highest price stays");
        assert!(two.hold(u64::MAX).is_none(), "a nonsense price never wraps around");
    }

    /// Real threads, no clock and no engine: at no moment is more set aside or running than a limit allows.
    #[test]
    fn three_calls_on_many_threads_never_pass_a_limit() {
        const PRICE: u64 = 700;
        let all = Limit::new(Highest { loops: 5, micro_usd: 10_000 });
        let calls = [(); 3].map(|()| all.inside(Highest { loops: 3, micro_usd: 5_000 }));
        std::thread::scope(|threads| {
            for n in 0..9 {
                let (all, call) = (&all, &calls[n % 3]);
                threads.spawn(move || {
                    for turn in 0..4_000 {
                        let pass = call.enter();
                        assert!(call.loops() <= 3 && all.loops() <= 5);
                        let held = call.hold(PRICE);
                        assert!(call.micro_usd() <= 5_000 && all.micro_usd() <= 10_000);
                        std::thread::yield_now();
                        // Most bills are nothing; one in a thousand never comes, and its price stays.
                        if let Some(held) = held.filter(|_| turn % 1_000 != 999) {
                            held.settle(0);
                        }
                        drop(pass);
                    }
                });
            }
        });
        assert_eq!((all.loops(), calls.each_ref().map(Limit::loops)), (0, [0; 3]));
        assert_eq!(all.micro_usd(), calls.iter().map(Limit::micro_usd).sum::<u64>(), "what one call gave back is back for all");
        assert_eq!(all.micro_usd() % PRICE, 0);
        // The room that is left can be used to the last whole price, and not further.
        while calls.iter().any(|call| call.hold(PRICE).is_some()) {}
        assert_eq!(all.micro_usd(), 9_800);
    }

    #[tokio::test]
    async fn a_stop_reaches_the_calls_inside_and_not_the_ones_beside() {
        let all = Limit::new(Highest { loops: 9, micro_usd: 9 });
        let (one, two) = (all.inside(Highest { loops: 9, micro_usd: 9 }), all.inside(Highest { loops: 9, micro_usd: 9 }));
        one.stop();
        one.when_stopped().await;
        assert_eq!(one.enter().unwrap_err(), Why::Stopped);
        assert!(two.enter().is_ok());
        let waiting = tokio::spawn({
            let two = two.clone();
            async move { two.when_stopped().await }
        });
        tokio::task::yield_now().await;
        all.stop();
        waiting.await.unwrap();
        assert_eq!(two.enter().unwrap_err(), Why::Stopped);
        assert_eq!(two.loops(), 0);
    }
}
