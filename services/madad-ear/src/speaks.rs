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
//! - A language that was picked for this call is a wall: the engine is told to hear no other. What shows then is that a line
//!   comes in another one of ours all the same, or in its letters, or that the engine was not sure of it. After three such
//!   lines the wall goes ([`Heard::Open`]), once, and the real language can be seen.
//! - A change that could not be done was none ([`Speaks::failed`]): it is tried again, each time after more lines.
//!
//! Only languages and counts are kept, never what was said.

use std::cmp::Ordering;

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
/// accident. It says little about a call that is set to the wrong language: of 80 lines of Arabic and Urdu that were asked for as
/// the other one, one was under it. There the letters tell ([`letters_of`]).
pub const BADLY: f64 = 0.75;
/// Each change starts a stream anew. Nobody changes more often in one call; an engine that cannot tell two languages apart
/// does.
pub const CHANGES: u8 = 6;
/// After each refusal it takes three lines more until the ear is asked again, up to so many times three.
const PATIENCE: u8 = 8;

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
    /// So many changes of this call could not be done.
    failed: u8,
    /// The last thing that was said about this side.
    last: Option<Heard>,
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

/// The letters that only one of the two writes. پ چ گ are not among Urdu's: Arabic of the Gulf has them too.
const URDU: &str = "ٹڈڑںےۓہھۂۃکی";
const ARABIC: &str = "ةكيىإأ";

/// The language whose letters `text` is written in, when they say it. Measured with the real engine on 26 December, 40 lines
/// each: Arabic asked for as Urdu shows its letters in 39, Urdu asked for as Arabic in 40, and in the right language no line
/// shows the other's. English is what has more words in Latin letters than in ours.
fn letters_of(text: &str) -> Option<&'static str> {
    let words = |is: &dyn Fn(char) -> bool| text.split_whitespace().filter(|word| word.chars().any(is)).count();
    let (urdu, arabic) = (words(&|ch| URDU.contains(ch)), words(&|ch| ARABIC.contains(ch)));
    match urdu.cmp(&arabic) {
        Ordering::Greater => Some("ur"),
        Ordering::Less => Some("ar"),
        Ordering::Equal if words(&|ch| ch.is_ascii_alphabetic()) > words(&is_arabic_script) => Some("en"),
        Ordering::Equal => None,
    }
}

fn is_arabic_script(ch: char) -> bool {
    ('\u{0620}'..='\u{06ff}').contains(&ch) && ch.is_alphabetic()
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
        // As it was said: the change is done, and the refusals before it are over.
        let is_done = match known.last {
            Some(Heard::Speaks { lang: heard, .. }) => lang.and_then(ours) == Some(heard),
            Some(Heard::Open) => !is_wall,
            None => false,
        };
        if is_done {
            (known.last, known.failed) = (None, 0);
        }
        // Another language was picked: that one may be the wrong one too.
        known.opened &= !is_new;
        (known.lang, known.is_wall) = (lang.map(str::to_string), is_wall && lang.is_some());
    }

    /// What was said last about `side` could not be done: the ear goes on as before. So it was no change, and the next lines
    /// may say it again.
    pub fn failed(&mut self, side: Side) {
        let Some(known) = place(side).map(|at| &mut self.sides[at]) else { return };
        match known.last.take() {
            Some(Heard::Speaks { .. }) => known.changes = known.changes.saturating_sub(1),
            Some(Heard::Open) => known.opened = false,
            None => return,
        }
        known.failed = known.failed.saturating_add(1);
    }

    /// A line has ended. What it says together with those before it, once.
    pub fn line(&mut self, line: &End) -> Option<Heard> {
        let known = &mut self.sides[place(line.side)?];
        let heard = known.line(line)?;
        known.last = Some(heard);
        Some(heard)
    }
}

impl Known {
    fn line(&mut self, line: &End) -> Option<Heard> {
        let known = self;
        if line.echo || line.text.split_whitespace().count() < MIN_WORDS {
            return None;
        }
        if known.is_wall {
            return known.behind_the_wall(line);
        }
        let lang = ours(line.lang.as_deref()?)?;
        let more = |row: Option<Row>| match row {
            Some(row) if row.lang == lang => Row { lines: row.lines.saturating_add(1), ..row },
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
        let (lines, since_ms) = (row.lines, row.since_ms);
        if lines < known.patient(if lang == "en" { ENGLISH_LINES } else { LINES }) {
            return None;
        }
        if known.changes == CHANGES {
            return None;
        }
        known.changes += 1;
        known.lang = Some(lang.to_string());
        Some(Heard::Speaks { lang, since_ms })
    }

    /// `lines`, and more of them after each refusal but the first.
    fn patient(&self, lines: u8) -> u8 {
        lines.max(LINES * self.failed.min(PATIENCE))
    }

    fn behind_the_wall(&mut self, line: &End) -> Option<Heard> {
        let picked = self.lang.as_deref().and_then(ours);
        let named = line.lang.as_deref().and_then(ours);
        // English is always heard, and people mix.
        let is_other = |lang: Option<&str>| lang.is_some_and(|lang| lang != "en" && Some(lang) != picked);
        let letters = letters_of(&line.text);
        let no_english = picked == Some("en") && letters != Some("en") && line.text.contains(is_arabic_script);
        if is_other(named) || is_other(letters) || no_english || line.conf.is_some_and(|conf| conf < BADLY) {
            self.badly = self.badly.saturating_add(1);
        } else if line.conf.is_some() && (named.is_none_or(|lang| Some(lang) == picked)) {
            self.badly = 0;
        }
        if self.badly < self.patient(LINES) || self.opened {
            return None;
        }
        (self.badly, self.opened, self.is_wall) = (0, true, false);
        Some(Heard::Open)
    }
}
