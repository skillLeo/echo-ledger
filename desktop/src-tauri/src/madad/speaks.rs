//! The call goes on in the language they really speak, and nobody has to press anything. Ear 1's finished lines pass here on
//! their way to the record. `madad_ear::speaks` finds out from them that a side speaks another language than the ear was
//! asked for, and [`Changes::heard`] does the change: the ear before goes on until the new one hears, and no line is lost.
//!
//! Only their language is changed by it. The engine hears our user in any language, and what he reads is his to say. What he
//! picks for a call always counts more: then nothing is changed but how strictly the ear keeps to it.

use std::sync::{Arc, Mutex, MutexGuard};

use madad_ear::speaks::{Heard, Speaks};
use madad_record::Input;
use madad_record::input::End;
use madad_record::record::Side;

use super::languages::{Asked, Changes};
use crate::stt::heard::Told;

pub struct Watch {
    changes: Arc<Changes>,
    known: Mutex<Known>,
}

#[derive(Default)]
struct Known {
    /// The call these languages were heard in.
    of: Option<Arc<str>>,
    speaks: Speaks,
    /// What `speaks` was told that the ear is asked for.
    asked: Option<Asked>,
}

/// They speak `speaks` since `from_ms`.
#[derive(Debug, PartialEq, Eq)]
struct Now {
    speaks: String,
    from_ms: u64,
}

impl Known {
    fn line(&mut self, of: &Arc<str>, line: &End, asked: &Asked) -> Option<Now> {
        if self.of.as_ref() != Some(of) {
            *self = Self { of: Some(of.clone()), ..Self::default() };
        }
        if self.asked.as_ref() != Some(asked) {
            // As the ear is asked (`hearing::app::translated`): ours only where the call is in what our user reads.
            let theirs = asked.pair.speaks.as_deref();
            let ours = theirs.filter(|theirs| *theirs == asked.pair.reads);
            self.speaks.asked(Side::Me, ours, asked.is_picked);
            self.speaks.asked(Side::Them, theirs, asked.is_picked);
            self.asked = Some(asked.clone());
        }
        match self.speaks.line(line)? {
            Heard::Speaks { lang, since_ms } => (line.side == Side::Them).then(|| Now { speaks: lang.to_string(), from_ms: since_ms }),
            Heard::Open => Some(Now { speaks: asked.pair.speaks.clone()?, from_ms: line.start_ms }),
        }
    }

    /// The ear before goes on in its language, and the next lines say it again. Not when the next call has begun meanwhile.
    fn failed(&mut self, of: &Arc<str>, side: Side) {
        if self.of.as_ref() == Some(of) {
            self.speaks.failed(side);
            self.asked = None;
        }
    }
}

impl Watch {
    pub fn new(changes: Arc<Changes>) -> Arc<Self> {
        Arc::new(Self { changes, known: Mutex::default() })
    }

    /// Another word of ear 1. The change goes its own way: the ear before has more to say meanwhile.
    pub fn hears(self: &Arc<Self>, told: &Told) {
        let Input::End(line) = &told.input else { return };
        let Some(asked) = self.changes.asked(&told.recording) else { return };
        let Some(now) = self.known().line(&told.recording, line, &asked) else { return };
        let (watch, of, side) = (self.clone(), told.recording.clone(), line.side);
        tauri::async_runtime::spawn(async move {
            if watch.changes.heard(&of, &asked, &now.speaks, now.from_ms).await.is_err() {
                watch.known().failed(&of, side);
            }
        });
    }

    fn known(&self) -> MutexGuard<'_, Known> {
        self.known.lock().unwrap_or_else(|p| p.into_inner())
    }
}

#[cfg(test)]
mod tests;
