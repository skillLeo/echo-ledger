//! Work that may break without taking the app with it: it is done on a thread of its own ([`Apart`], [`guarded`]), and a
//! panic there ends that thread and nothing else.
//!
//! In a release build nothing can catch a panic: it ends the whole app (`panic = "abort"`, Cargo.toml), and a recording
//! that runs with it. But the panic hook runs first. So on such a thread the hook tells the one who waits that the work
//! broke, and then never returns: the thread stays where it is, asleep, with what it had in hand, and the app goes on.
//! Where a panic unwinds (debug and test builds) the thread simply ends. For the one who waits both are the same.
//!
//! One thing is not the same, and no test shows it: what the sleeping thread had locked stays locked for ever, and whoever
//! wants that lock waits for ever too. So while a lock that others need is held there, only what can't break is done.
//!
//! The text of a panic can hold what the work was busy with (a text cut in the wrong place is printed whole), and here
//! that is what people said. So only the place in the code is told. The hooks from before, which print the text or send
//! a report, never hear of it; a panic on any other thread is theirs as always. Its tests are in tests/madad_apart.rs:
//! the hook belongs to the whole process, so they need one of their own.

use std::cell::Cell;
use std::panic::{self, AssertUnwindSafe, Location};
use std::sync::Once;
use std::sync::mpsc::{Sender, channel};
use std::thread;

/// The work broke: at `keeper/line.rs:120`, never with the text.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Broke(pub String);

impl Broke {
    fn at(place: Option<&Location<'_>>) -> Self {
        let Some(at) = place else {
            return Self("an unknown place".to_string());
        };
        // The file and its folder. What stands before them can hold the name of whoever built the app.
        let folder = at
            .file()
            .rmatch_indices(['/', '\\'])
            .nth(1)
            .map_or(0, |(end, _)| end + 1);
        Self(format!("{}:{}", &at.file()[folder..], at.line()))
    }
}

/// Says whether the thread can take more work.
type Work<S> = Box<dyn FnOnce(&mut S) -> bool + Send>;

/// An `S` that lives on a thread of its own and is used there only. Dropped, its thread ends.
pub struct Apart<S> {
    work: Option<Sender<Work<S>>>,
}

type Tell = Box<dyn FnOnce(Broke)>;

thread_local! {
    /// Set while such a thread works: tells the one who waits that it broke.
    static TELL: Cell<Option<Tell>> = const { Cell::new(None) };
}

impl<S: 'static> Apart<S> {
    /// Makes an `S` on a new thread, and gives back what else came of it.
    pub fn start<R: Send + 'static>(
        name: &str,
        make: impl FnOnce() -> (S, R) + Send + 'static,
    ) -> Result<(Self, R), Broke> {
        listen();
        let (work, to_do) = channel::<Work<S>>();
        let (answer, first) = channel();
        let run = move || {
            let mut state = None;
            let made = careful(answer, || {
                let (made, first) = make();
                state = Some(made);
                first
            });
            let Some(mut state) = state.filter(|_| made) else {
                return;
            };
            while to_do.recv().is_ok_and(|work| work(&mut state)) {}
        };
        thread::Builder::new()
            .name(name.to_string())
            .spawn(run)
            .map_err(|e| Broke(format!("no new thread: {:?}", e.kind())))?;
        let first = first.recv().unwrap_or_else(|_| Err(Broke::at(None)))?;
        Ok((Self { work: Some(work) }, first))
    }

    /// Has `work` done there and waits for what it gives. Once something broke, nothing is asked of it any more.
    pub fn with<R: Send + 'static>(
        &mut self,
        work: impl FnOnce(&mut S) -> R + Send + 'static,
    ) -> Result<R, Broke> {
        let (answer, given) = channel();
        let work: Work<S> = Box::new(move |state| careful(answer, || work(state)));
        let sent = self.work.as_ref().is_some_and(|to| to.send(work).is_ok());
        let given = if sent {
            given.recv().unwrap_or_else(|_| Err(Broke::at(None)))
        } else {
            Err(Broke::at(None))
        };
        if given.is_err() {
            self.work = None;
        }
        given
    }
}

/// Does `work` on a new thread. When it breaks, `broke` hears where, and nobody else hears of it.
pub fn guarded(
    name: &str,
    work: impl FnOnce() + Send + 'static,
    broke: impl FnOnce(Broke) + Send + 'static,
) -> std::io::Result<()> {
    listen();
    let run = move || {
        caught(Box::new(broke), work);
    };
    thread::Builder::new().name(name.to_string()).spawn(run)?;
    Ok(())
}

/// Does the work and sends what it gives, or where it broke. `false`: it broke.
fn careful<R: 'static>(answer: Sender<Result<R, Broke>>, work: impl FnOnce() -> R) -> bool {
    let broke = answer.clone();
    let given = caught(Box::new(move |why| drop(broke.send(Err(why)))), work);
    let is_done = given.is_some();
    if let Some(given) = given {
        // Nobody waits any more: nothing to say.
        let _ = answer.send(Ok(given));
    }
    is_done
}

/// Does the work, and says where it broke when it gives nothing.
fn caught<R>(tell: Tell, work: impl FnOnce() -> R) -> Option<R> {
    TELL.set(Some(tell));
    let given = panic::catch_unwind(AssertUnwindSafe(work)).ok();
    // Told by the hook already, unless another hook has taken its place (a test's own).
    if let Some(tell) = TELL.take().filter(|_| given.is_none()) {
        tell(Broke::at(None));
    }
    given
}

/// Puts the hook in front of the one that is there: once, with the first such thread. Until then nothing is changed.
fn listen() {
    static ONCE: Once = Once::new();
    ONCE.call_once(|| {
        let before = panic::take_hook();
        panic::set_hook(Box::new(move |info| {
            match TELL.try_with(Cell::take).ok().flatten() {
                None => before(info),
                Some(tell) => {
                    tell(Broke::at(info.location()));
                    if cfg!(panic = "abort") {
                        loop {
                            thread::park();
                        }
                    }
                }
            }
        }));
    });
}
