//! One call's keeper for Kotlin: JSON in, lines of text out. One thread owns a [`Call`].
//!
//! # What comes back
//!
//! Text in lines, in the order in which everything has to leave. JSON never holds a raw line break.
//!
//! | Line | Meaning |
//! |---|---|
//! | `n<ms>` | always first: when `tick` is due, on the steady clock; `n-1`: nothing is due |
//! | `m<seq> <type> <message>` | a message, for every screen and the relay |
//! | `j<job>` | a job, for the relay alone |
//! | `b<place>` | alone: the rules broke there. This record is gone, and `open` begins a new one |

use std::fmt::Write;

use madad_record::json;
use madad_record::keeper::{Keeper, Now, Settings};
use madad_record::output::{Message, Out};

use crate::fault::guarded;

/// The keeper of the call that runs. Empty before the first `open` and after a fault.
#[derive(Default)]
pub struct Call {
    keeper: Option<Keeper>,
}

impl Call {
    /// Begins a call, or begins again after a fault: `call` is an id that was never used, `state` its whole first state.
    pub fn open(&mut self, call: &str, now: Now, state: &str, hear_all_of_me: bool) -> String {
        self.keeper = None;
        let Ok(state) = serde_json::from_str(state) else { return broke("the state can't be read") };
        self.done(guarded(|| {
            let (keeper, outs) = Keeper::new(call, now, state, Settings { hear_all_of_me });
            let text = answer(&outs, &keeper);
            (keeper, text)
        }))
    }

    /// From the app itself: the words of ear 1, the call, the names, what the person taps. What can't be read is dropped.
    pub fn app(&mut self, now: Now, input: &str) -> String {
        match serde_json::from_str(input) {
            Ok(input) => self.with(|keeper| keeper.take(now, input)),
            Err(_) => self.tick(now),
        }
    }

    /// From the relay: results only, the keeper drops everything else.
    pub fn relay(&mut self, now: Now, result: &str) -> String {
        self.with(|keeper| keeper.take_json(now, result))
    }

    /// Time has passed: at the time of the `n` line, and first of all when the phone wakes up.
    pub fn tick(&mut self, now: Now) -> String {
        self.with(|keeper| keeper.tick(now))
    }

    /// What a screen gets that comes late: everything from message `from` on, or the whole call with its newest `lines`.
    pub fn catch_up(&mut self, from: Option<u64>, lines: Option<usize>) -> String {
        self.with(|keeper| {
            // A number this call has not reached yet is one of another call: the screen has nothing of this one.
            let from = from.filter(|from| *from <= keeper.counts().messages + 1);
            keeper.catch_up(from, lines).into_iter().map(Out::Send).collect()
        })
    }

    /// Numbers for the log: never a word, a name or a value.
    pub fn counts(&self) -> String {
        self.keeper.as_ref().map_or_else(String::new, |keeper| format!("{:?}", keeper.counts()))
    }

    /// Breaks the rules on purpose, with `text` as the panic's own words.
    #[cfg(feature = "trial")]
    pub fn break_down(&mut self, text: &str) -> String {
        self.with(|_| panic!("{text}"))
    }

    fn with(&mut self, work: impl FnOnce(&mut Keeper) -> Vec<Out>) -> String {
        let Some(mut keeper) = self.keeper.take() else { return broke("no call is open") };
        self.done(guarded(move || {
            let outs = work(&mut keeper);
            let text = answer(&outs, &keeper);
            (keeper, text)
        }))
    }

    /// Keeps the keeper for the next time. One that broke was dropped on the way out and is never asked again.
    fn done(&mut self, given: Result<(Keeper, String), String>) -> String {
        match given {
            Ok((keeper, text)) => {
                self.keeper = Some(keeper);
                text
            }
            Err(place) => broke(&place),
        }
    }
}

/// What the crate answers to an invented call (`tests/call.jsonl`), asked without [`Call`]: one text for each line of it.
#[doc(hidden)]
pub fn answers_of(call: &str) -> Vec<String> {
    #[derive(serde::Deserialize)]
    struct Step {
        at: u64,
        from: String,
        text: String,
    }
    let mut keeper = None;
    let mut answers = Vec::new();
    for line in call.lines() {
        let step: Step = serde_json::from_str(line).expect("a step");
        let now = Now { steady_ms: INVENTED_START_MS + step.at, rec_ms: step.at };
        let outs = match (&mut keeper, step.from.as_str()) {
            (none, "open") => {
                let state = serde_json::from_str(&step.text).expect("a state");
                let (new, outs) = Keeper::new("c_1", now, state, Settings { hear_all_of_me: true });
                *none = Some(new);
                outs
            }
            (Some(keeper), "app") => match serde_json::from_str(&step.text) {
                Ok(input) => keeper.take(now, input),
                Err(_) => keeper.tick(now),
            },
            (Some(keeper), "relay") => keeper.take_json(now, &step.text),
            (Some(keeper), _) => keeper.tick(now),
            (None, _) => panic!("the call was not opened"),
        };
        answers.push(answer(&outs, keeper.as_ref().expect("a keeper")));
    }
    answers
}

/// Where the steady clock stands when an invented call begins.
#[doc(hidden)]
pub const INVENTED_START_MS: u64 = 5_000_000;

/// The lines for what leaves `keeper` now.
pub fn answer(outs: &[Out], keeper: &Keeper) -> String {
    let mut text = match keeper.next_ms() {
        Some(due) => format!("n{due}\n"),
        None => "n-1\n".to_string(),
    };
    for out in outs {
        // Writing into a text can't fail.
        let _ = match out {
            Out::Send(Message { seq, kind, json }) => writeln!(text, "m{seq} {kind} {json}"),
            Out::Do(job) => writeln!(text, "j{}", json::write(job)),
        };
    }
    text
}

fn broke(place: &str) -> String {
    format!("b{place}\n")
}
