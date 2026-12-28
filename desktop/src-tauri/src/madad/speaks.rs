//! The call goes on in the language they really speak, and nobody has to press anything. Ear 1's finished lines pass here on
//! their way to the record. `madad_ear::speaks` finds out from them that a side speaks another language than the ear was
//! asked for, and [`Changes::heard`] does the change: the ear before goes on until the new one hears, and no line is lost.
//!
//! Only their language is changed by it. The engine hears our user in any language, and what he reads is his to say. What he
//! picks for a call always counts more: then nothing is changed but how strictly the ear keeps to it. What he is heard to speak
//! himself is told to the server alone ([`Changes::heard_us`]).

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

/// What the lines say now.
#[derive(Debug, PartialEq, Eq)]
enum Now {
    /// They speak `speaks` since `from_ms`.
    They { speaks: String, from_ms: u64 },
    /// Our user speaks this one.
    We(&'static str),
}

impl Known {
    fn line(&mut self, of: &Arc<str>, line: &End, asked: &Asked) -> Option<Now> {
        if self.of.as_ref() != Some(of) {
            *self = Self { of: Some(of.clone()), ..Self::default() };
        }
        let was = self.asked.as_ref();
        if was != Some(asked) {
            // A change of theirs may be on its way, and what is heard of us says nothing about it.
            if was.is_none_or(|was| (&was.pair, was.is_picked) != (&asked.pair, asked.is_picked)) {
                self.speaks.asked(Side::Them, asked.pair.speaks.as_deref(), asked.is_picked);
            }
            // Ours is what the server is told (`hearing::app::spoken`), always: what was heard, and only a language he is thought
            // to speak because he picked it is a wall. Else his next lines would be counted against another one.
            let heard = asked.heard_of_us.as_deref();
            self.speaks.asked(Side::Me, heard.or(asked.pair.ours()), asked.is_picked && heard.is_none());
            self.asked = Some(asked.clone());
        }
        match self.speaks.line(line)? {
            Heard::Speaks { lang, .. } if line.side == Side::Me => {
                // From here on his lines are counted against this one. When he picks another before his next line, that shows.
                if let Some(asked) = &mut self.asked {
                    asked.heard_of_us = Some(lang.to_string());
                }
                Some(Now::We(lang))
            }
            Heard::Speaks { lang, since_ms } => Some(Now::They { speaks: lang.to_string(), from_ms: since_ms }),
            Heard::Open => Some(Now::They { speaks: asked.pair.speaks.clone()?, from_ms: line.start_ms }),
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
        let (speaks, from_ms) = match now {
            Now::We(language) => return self.changes.heard_us(&told.recording, language),
            Now::They { speaks, from_ms } => (speaks, from_ms),
        };
        let (watch, of, side) = (self.clone(), told.recording.clone(), line.side);
        tauri::async_runtime::spawn(async move {
            if watch.changes.heard(&of, &asked, &speaks, from_ms).await.is_err() {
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
