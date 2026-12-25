//! Which language a side really speaks (pure; unit-tested). The engine is asked with the language a side is thought to
//! speak. Somebody who goes on in another one gets wrong captions, so the finished lines are watched, and after a few of
//! them the ear is asked anew.
//!
//! - Three lines in a row in one other language of ours: they speak that one ([`Heard::Speaks`]). A line in the language
//!   we know starts the count again.
//! - A line that says nothing about it is passed over: a short one, an echo, one without a language or in one that is none
//!   of ours. The engine takes a cough or a name for any language.
//! - English in a call in Arabic or Urdu is no change: people mix, and the engine is always asked for English too. When
//!   nobody knows their language, English takes longer than the others, as many calls only begin with it, and it does not
//!   part the lines of another one.
//! - The change began with the first of these lines, not with the last: from there on the recording is in the new language.
//! - A language that was picked for this call is a wall: the engine names no other one. What shows then is that it hears
//!   badly. After three such lines the wall goes ([`Heard::Open`]), once, and the real language can be seen.
//!
//! Only languages and counts are kept, never what was said.

use madad_record::input::End;
use madad_record::record::Side;

/// The languages a call can go on in.
pub const OURS: [&str; 3] = ["ar", "ur", "en"];
/// So many lines in a row, and it is no accident.
pub const LINES: u8 = 3;
/// The same for English while nobody knows their language: "Hello? Can you hear me? One moment please."
pub const ENGLISH_LINES: u8 = 5;
/// Lines with fewer words ("okay, yes") say nothing about the language.
pub const MIN_WORDS: usize = 3;
/// A line the engine was less sure of was heard badly. Measured with the real engine on 25 December: of 4,116 made-up lines
/// that were asked for in the right language, 26 were under this limit and none was under 0.59, so three in a row are no
/// accident. TO BE MEASURED: how sure it is of a call that is set to the wrong language (card MA-06e).
pub const BADLY: f64 = 0.75;
/// Each change starts a stream anew. Nobody changes more often in one call; an engine that cannot tell two languages apart
/// does.
pub const CHANGES: u8 = 6;

/// What the lines of a side say about its language.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Heard {
    /// They speak `lang`, one of [`OURS`], since the line that began at `since_ms` of the recording.
    Speaks { lang: &'static str, since_ms: u64 },
    /// Not the one that was picked, it seems. Ask for it as a hint and no longer as a wall.
    Open,
}

/// Lines in one language, one after the other.
#[derive(Clone, Copy)]
struct Row {
    lang: &'static str,
    lines: u8,
    since_ms: u64,
}

#[derive(Default)]
struct Known {
    lang: Option<String>,
    is_wall: bool,
    /// The other language of the last lines.
    other: Option<Row>,
    /// The lines in English since the last one in another language, while nobody knows theirs.
    english: Option<Row>,
    badly: u8,
    opened: bool,
    changes: u8,
}

/// The languages of both sides of one call.
#[derive(Default)]
pub struct Speaks {
    sides: [Known; 2],
}

/// A language as it is asked for: without its country and letters, and Urdu where the engine wrote Hindi.
fn ours(lang: &str) -> Option<&'static str> {
    let base = lang.split(['-', '_']).next().unwrap_or_default().to_ascii_lowercase();
    let base = if base == "hi" { "ur" } else { &base };
    OURS.into_iter().find(|ours| *ours == base)
}

fn place(side: Side) -> Option<usize> {
    match side {
        Side::Me => Some(0),
        Side::Them => Some(1),
        // One microphone that hears everybody: whose language would it be?
        Side::Both | Side::Unknown => None,
    }
}

impl Speaks {
    /// The ear is asked for `side` with `lang` from here on (`None`: nobody knows it). `is_wall`: somebody picked it for
    /// this call, so the engine is told to hear no other.
    pub fn asked(&mut self, side: Side, lang: Option<&str>, is_wall: bool) {
        let Some(known) = place(side).map(|at| &mut self.sides[at]) else { return };
        let is_new = known.lang.as_deref() != lang;
        if is_new || known.is_wall != is_wall {
            (known.other, known.english, known.badly) = (None, None, 0);
        }
        // Another language was picked: that one may be the wrong one too.
        known.opened &= !is_new;
        (known.lang, known.is_wall) = (lang.map(str::to_string), is_wall && lang.is_some());
    }

    /// A line has ended. What it says together with those before it, once.
    pub fn line(&mut self, line: &End) -> Option<Heard> {
        let known = &mut self.sides[place(line.side)?];
        if line.echo || line.text.split_whitespace().count() < MIN_WORDS {
            return None;
        }
        if known.is_wall {
            return known.behind_the_wall(line.conf);
        }
        let lang = ours(line.lang.as_deref()?)?;
        let more = |row: Option<Row>| match row {
            Some(row) if row.lang == lang => Row { lines: row.lines + 1, ..row },
            _ => Row { lang, lines: 1, since_ms: line.start_ms },
        };
        let row = match known.lang.as_deref() {
            Some(before) if ours(before) == Some(lang) => {
                known.other = None;
                return None;
            }
            // English among Arabic or Urdu.
            Some(_) if lang == "en" => return None,
            // English between two lines of another language does not part them.
            None if lang == "en" => known.english.insert(more(known.english)),
            _ => {
                known.english = None;
                known.other.insert(more(known.other))
            }
        };
        if row.lines < if lang == "en" { ENGLISH_LINES } else { LINES } {
            return None;
        }
        let since_ms = row.since_ms;
        (known.other, known.english) = (None, None);
        if known.changes == CHANGES {
            return None;
        }
        known.changes += 1;
        known.lang = Some(lang.to_string());
        Some(Heard::Speaks { lang, since_ms })
    }
}

impl Known {
    fn behind_the_wall(&mut self, conf: Option<f64>) -> Option<Heard> {
        let conf = conf?;
        self.badly = if conf < BADLY { self.badly + 1 } else { 0 };
        if self.badly < LINES || self.opened {
            return None;
        }
        (self.badly, self.opened, self.is_wall) = (0, true, false);
        Some(Heard::Open)
    }
}
