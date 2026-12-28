//! Whether a stream still records the right device, asked beside the thread that takes the sound (Windows).
//!
//! To list the devices waits for another program of the system, which has no priority of its own. On a computer whose
//! processors are all full the answer may come late, and what does not fit into Windows' buffer meanwhile is lost. So the
//! thread that takes the sound never asks: it only reads here whether somebody has found out that the device moved.

use std::sync::mpsc::{Receiver, RecvTimeoutError, Sender, channel, sync_channel};
use std::time::Duration;

/// One stream's look. It ends with the stream: what it finds out later is nobody's.
pub struct DeviceLook {
    moved: Receiver<String>,
    /// Dropped with this: the look's thread ends then.
    _stream: Sender<()>,
}

impl DeviceLook {
    /// Looks once after each `every`, on a thread of its own, until `look` says why the stream has to open again. `make`
    /// runs on that thread, because what it needs of the system may not change threads.
    pub fn start<L: FnMut() -> Result<(), String>>(every: Duration, make: impl FnOnce() -> L + Send + 'static) -> std::io::Result<Self> {
        let (say, moved) = sync_channel(1);
        let (_stream, stands) = channel::<()>();
        std::thread::Builder::new().name("el-audio-device".into()).spawn(move || {
            let mut look = make();
            while stands.recv_timeout(every) == Err(RecvTimeoutError::Timeout) {
                if let Err(why) = look() {
                    let _ = say.try_send(why);
                    return;
                }
            }
        })?;
        Ok(Self { moved, _stream })
    }

    /// Why the stream has to open again, once. It never waits.
    pub fn moved(&self) -> Option<String> {
        self.moved.try_recv().ok()
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::Arc;
    use std::sync::atomic::{AtomicUsize, Ordering};
    use std::time::Instant;

    const EVERY: Duration = Duration::from_millis(5);

    fn until(what: impl Fn() -> bool) -> bool {
        let from = Instant::now();
        while !what() {
            if from.elapsed() > Duration::from_secs(5) {
                return false;
            }
            std::thread::sleep(Duration::from_millis(1));
        }
        true
    }

    #[test]
    fn a_device_that_moved_is_said_once_and_then_nobody_looks_any_more() {
        let looks = Arc::new(AtomicUsize::new(0));
        let counted = looks.clone();
        let look = DeviceLook::start(EVERY, move || move || if counted.fetch_add(1, Ordering::SeqCst) < 2 { Ok(()) } else { Err("it moved".into()) }).unwrap();
        assert_eq!(look.moved(), None, "nothing yet");
        let said = std::cell::RefCell::new(None);
        assert!(until(|| { let now = look.moved(); let some = now.is_some(); if some { said.replace(now); } some }));
        assert_eq!(said.into_inner().as_deref(), Some("it moved"));
        std::thread::sleep(EVERY * 10);
        assert_eq!((look.moved(), looks.load(Ordering::SeqCst)), (None, 3));
    }

    #[test]
    fn a_look_that_never_comes_back_keeps_nobody_waiting() {
        let (hold, held) = channel::<()>();
        let (tell, began) = channel::<()>();
        let look = DeviceLook::start(EVERY, move || move || { let _ = tell.send(()); let _ = held.recv(); Ok(()) }).unwrap();
        began.recv_timeout(Duration::from_secs(5)).expect("it looks");
        let from = Instant::now();
        assert!((0..1_000).all(|_| look.moved().is_none()));
        drop(look);
        assert!(from.elapsed() < Duration::from_secs(1), "{:?}", from.elapsed());
        drop(hold);
    }

    #[test]
    fn the_look_ends_with_its_stream() {
        let looks = Arc::new(AtomicUsize::new(0));
        let counted = looks.clone();
        let look = DeviceLook::start(EVERY, move || move || { counted.fetch_add(1, Ordering::SeqCst); Ok(()) }).unwrap();
        assert!(until(|| looks.load(Ordering::SeqCst) > 0));
        drop(look);
        // The thread held the other end of the count: it is gone.
        assert!(until(|| Arc::strong_count(&looks) == 1));
    }
}
