//! Where a recording has no sound of the other side although there was some: a hole of a second or more is told with its place and
//! its length, so nobody takes it for a silence (macOS 26 loses the computer's sound now and then, `sound_stops`).
//!
//! That nothing was recorded proves nothing: the other person may have said nothing. Two things do:
//!
//! - The recording's own blocks. A broken tap leaves the same part of every block empty ([`Counted::broken_to_ns`]). For a moment
//!   other sounds do that too, so it has to go on for a second.
//! - The listener, a second tap beside the recording. It hears somebody, and the recording has nothing for longer than the two can
//!   be out of step.
//!
//! A hole in pieces has whole moments too: it is over after a while of clear sound, as for the repair ([`Counted::is_in_pieces`]).
//!
//! Between the first sign of trouble and the listener that proves it there may be a while in which nobody listened, because the
//! listener came late or the one before it was bad. How much is missing there is not known. Then the hole begins at that sign, and it
//! is told as one that may be there ([`Hole::maybe`]): never with a length that is too short. While a good listener hears nothing they
//! are quiet, and that sign moves along with it: nothing is missing in a quiet that was listened to.
//!
//! So a hole that nobody can prove is not told: nothing but zeros in both taps, or while no second tap listens (a side that turned
//! to zeros without a jump, `sound_stops`).
//! All times are nanoseconds awake (`mach_absolute_time`), as the blocks have them.
//! This only counts. It opens nothing, closes nothing and changes nothing in a recording.

use std::sync::{Mutex, MutexGuard};

use super::notes::{MAX_MARKERS, MAX_NOTE_CHARS, MAX_TAG_CHARS, clean};
use super::sound_stops::{AHEAD_MS, Counted, HEARD_MS, LASTS_MS, LONGEST_BLOCK_MS, PAUSE_NS, SURE_FOR, WHOLE_MS};
use crate::net::models::MarkerDto;

const MS: u64 = 1_000_000;
/// A shorter hole is not told.
pub const TOLD_FROM_MS: u64 = 1_000;
/// The recording's stream closed inside a hole and opened anew within this time: one hole. After longer nobody knows.
const OPENING_NS: u64 = 5_000 * MS;
/// They spoke when the sound stood still: heard at most so long before.
const RIGHT_BEFORE_NS: u64 = 500 * MS;
const SURE_NS: u64 = SURE_FOR.as_millis() as u64 * MS;
/// A listener whose last block is so much older than the recording's hears nothing any more.
const DEAD_NS: u64 = 1_000 * MS;
/// The torn end of a word is no longer than this.
const WORDS_END_NS: u64 = 500 * MS;
/// The end of one block and the beginning of a stop right after it are not known more exactly.
const SAME_NS: u64 = 5 * MS;

/// From when to when there is no sound of the other side.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Hole {
    pub from_ns: u64,
    pub to_ns: u64,
    /// Some of it is there, a piece of each block; else nothing at all.
    pub in_pieces: bool,
    /// Nobody listened for a part of it, so it is not known whether anything is missing there: it is as long as it can be.
    pub maybe: bool,
}

impl Hole {
    pub fn ms(&self) -> u64 {
        self.to_ns.saturating_sub(self.from_ns) / MS
    }
}

/// Watches the open stream beside `sound_stops::Mending`, with the same looks.
#[derive(Debug, Default)]
pub struct MissingSound {
    /// The hole that goes on. Its end is where somebody was last known to speak in it, and `sure_ns` where that began.
    hole: Option<Hole>,
    sure_ns: u64,
    /// A new stream opened since then, and when its first block came: there the hole is over if nothing says else.
    opened: bool,
    anew_ns: Option<u64>,
    /// Of a hole in pieces: what the recording and the listener had counted when it was last seen to be broken, and where the first
    /// clear sound since then began.
    seen: Option<(Counted, Option<Counted>)>,
    back_ns: Option<u64>,
    /// Until when the recording had clear sound, until when it had some and was not in pieces, and when the first stop after that
    /// began.
    clear_ns: u64,
    whole_ns: u64,
    stop_ns: u64,
    /// How much of the recording's sound was torn, and since they were last heard whole: from when to when that came, and whether it was
    /// more than the end of a word. Until then a longer pause begins it anew.
    torn_ms: u64,
    torn: Option<(u64, u64, bool)>,
    /// Up to where the two signs were seen.
    broken_ns: u64,
    beside_ns: u64,
    /// Since the recording was last heard whole, or they were heard to be quiet. And where nobody listened before such a quiet.
    sign: Option<Sign>,
    before: Vec<Hole>,
    /// The same where the listener came without any sign, because nothing but zeros came for long (`sound_stops`): from the
    /// recording's last sound to the listener. Kept until a stop or another sign comes before anything is proven: that is then the
    /// moment of what breaks.
    unsigned: Option<Hole>,
    /// How much the recording had brought that was not nothing but zeros, and the look in which that last became more: a tap that
    /// brings a noise nobody hears is not broken.
    sounded: (u64, u64),
    /// The last look: the recording's last block, and since when there is a listener that nothing has happened to.
    looked: (u64, Option<u64>),
    /// How much the listener has heard, and up to when that became more.
    heard: (u64, u64),
    found: Vec<Hole>,
}

/// Something is wrong with the recording since it was last heard whole: its sound stood still or came in pieces, or a hole was proven.
#[derive(Clone, Copy, Debug)]
struct Sign {
    from_ns: u64,
    /// Up to here it is known what is missing.
    known_ns: u64,
    /// This stream had a hole since.
    is_told: bool,
}

impl MissingSound {
    /// One look, with what [`super::sound_stops::Mending::look`] gets.
    pub fn look(&mut self, ours: Counted, beside: Option<Counted>) {
        if ours.first_ns == 0 {
            return;
        }
        if ours.block_ms > LONGEST_BLOCK_MS || beside.is_some_and(|theirs| theirs.first_ns > 0 && ours.is_unlike(&theirs)) {
            // The amounts are not compared there, and the repair answers only a stop. What went on is over, and what comes later begins here.
            self.ends();
            (self.clear_ns, self.whole_ns) = (ours.last_ns, ours.last_ns);
            return;
        }
        if std::mem::take(&mut self.opened)
            && let Some(hole) = self.hole
        {
            self.anew_ns = Some(ours.first_ns).filter(|first| *first <= hole.to_ns + OPENING_NS);
            if self.anew_ns.is_none() {
                self.ends();
            }
        }
        let is_good = |theirs: &Counted| theirs.jumps() == 0 && theirs.broken_to_ns == 0 && theirs.first_ns > ours.stop_ns && theirs.last_ns + DEAD_NS > ours.last_ns;
        let ear = beside.filter(is_good).map(|theirs| theirs.first_ns);
        if ours.torn_ms() != std::mem::replace(&mut self.torn_ms, ours.torn_ms()) {
            // It came since the last look.
            let (from_ns, _, is_more) = self.torn.filter(|(_, to_ns, is_more)| *is_more || self.looked.0 <= to_ns + PAUSE_NS).unwrap_or((self.looked.0, 0, false));
            self.torn = Some((from_ns, ours.last_ns, is_more || ours.last_ns > from_ns + WORDS_END_NS));
        }
        self.looked = (ours.last_ns, ear);
        // The lengths are rounded: less than this is no sound.
        let not_zeros_ms = ours.brought_ms.saturating_sub(ours.nothing_ms);
        if not_zeros_ms >= self.sounded.0 + HEARD_MS {
            self.sounded = (not_zeros_ms, ours.last_ns);
        }
        let (heard_ms, listened) = beside.map_or((0, 0), |theirs| (theirs.clear_ms, theirs.last_ns));
        if heard_ms != self.heard.0 {
            self.heard = (heard_ms, listened);
        }
        self.is_in_pieces(&ours, beside);
        self.is_heard(&ours);
        self.has_sign(&ours);
        if self.stop_ns == 0 && ours.stop_ns + SAME_NS > self.whole_ns {
            self.stop_ns = ours.stop_ns;
        }
        if let Some(theirs) = beside {
            self.is_heard_beside(&ours, &theirs);
        }
        if let Some(ear) = ear.filter(|ear| self.hole.is_none() && listened > self.heard.1.max(*ear) + SURE_NS) {
            self.was_quiet(ear, listened);
        }
        // They have said nothing for a while, or the new stream is whole and they are quiet.
        if let Some(last) = self.last_ns()
            && ours.last_ns > last + PAUSE_NS
        {
            self.is_over(last, true);
        }
    }

    fn has_sign(&mut self, ours: &Counted) {
        for (from_ns, to_ns) in [(ours.first_ns, ours.first_ns), (ours.stop_ns, ours.stop_ns), (ours.small_ns, ours.small_ns), (ours.broken_from_ns, ours.broken_to_ns)] {
            if to_ns > 0 && to_ns + SAME_NS > self.whole_ns {
                // Not the stream that opens because the break is proven already.
                self.unsigned = self.unsigned.filter(|dark| self.hole.is_some() || to_ns <= dark.to_ns);
                let sign = self.sign.get_or_insert(Sign { from_ns, known_ns: to_ns, is_told: false });
                // Between two that stand further apart than a pause nobody knows it. And a stop alone says nothing.
                if to_ns > from_ns && from_ns <= sign.known_ns + PAUSE_NS {
                    sign.known_ns = sign.known_ns.max(to_ns);
                }
            }
        }
    }

    /// A good listener is there since `ear`, and up to `now` it heard nothing for longer than between two words: what may be missing was
    /// before it came.
    fn was_quiet(&mut self, ear: u64, now: u64) {
        // A listener that came because nothing but zeros came for long (`sound_stops`) has no sign before it. If the tap broke at all,
        // nobody knows when: the zeros may have begun with it, in the middle of their words. That is told only when what is proven
        // later in this quiet has no moment of its own. The torn end of their last word is no sign.
        let has_sign = self.sign.is_some() || self.torn.is_some_and(|(.., is_more)| is_more);
        let sign = self.is_wrong();
        let dark = |from_ns: u64| Hole { from_ns, to_ns: ear, in_pieces: false, maybe: true };
        if sign.is_told && ear > sign.known_ns + PAUSE_NS {
            self.found.push(dark(sign.from_ns));
        } else {
            let from_ns = if sign.is_told { sign.known_ns } else { sign.from_ns };
            if has_sign {
                self.before.extend((ear > from_ns).then_some(dark(from_ns)));
            } else {
                // Not before the zeros began.
                let from_ns = from_ns.max(self.sounded.1);
                self.unsigned = (ear > from_ns).then_some(dark(from_ns));
            }
        }
        self.sign = Some(Sign { from_ns: now, known_ns: now, ..sign });
    }

    /// Since when something may be missing. Without a sign: since the recording's last sound, or since single blocks of theirs came
    /// after a longer pause.
    fn is_wrong(&self) -> Sign {
        let from_ns = self.torn.map_or(self.clear_ns, |(from_ns, ..)| if from_ns > self.clear_ns + PAUSE_NS { from_ns } else { self.clear_ns });
        self.sign.unwrap_or(Sign { from_ns, known_ns: from_ns, is_told: false })
    }

    /// The hole that goes on was just found. When they spoke already as the listener came, or when there was none, nobody knows since
    /// when: then it begins at the first sign.
    fn begins(&mut self, from: u64) {
        if let Some(ear) = self.looked.1.filter(|ear| from > ear + SURE_NS) {
            return self.was_quiet(ear, from);
        }
        let sign_ns = self.is_wrong().from_ns;
        // They spoke until the stop and soon after it: that is no question.
        if let Some(hole) = self.hole.as_mut().filter(|hole| hole.from_ns > sign_ns + SAME_NS) {
            (hole.from_ns, hole.maybe) = (sign_ns, true);
        }
    }

    /// The recording was not heard whole up to here since a hole was told, and for a while nobody listened.
    fn was_dark(&mut self, to: u64) {
        let sign = self.sign.take();
        if self.hole.is_some() {
            return;
        }
        self.before.clear();
        self.unsigned = None;
        if let Some(sign) = sign.filter(|sign| sign.is_told) {
            let to = self.looked.1.map_or(to, |ear| ear.max(sign.known_ns).min(to));
            // They may have paused.
            if to > sign.known_ns + PAUSE_NS {
                self.found.push(Hole { from_ns: sign.from_ns, to_ns: to, in_pieces: true, maybe: true });
            }
        }
    }

    fn is_heard(&mut self, ours: &Counted) {
        let has_more = ours.clear_to_ns > self.clear_ns && ours.clear_to_ns.saturating_sub(ours.clear_from_ns) >= HEARD_MS * MS;
        if let Some((then, _)) = self.seen {
            // One block is enough for the place: how much came since is known by the count.
            let since = ours.clear_ms.saturating_sub(then.clear_ms);
            if since > 0 {
                let back_ns = *self.back_ns.get_or_insert(ours.clear_from_ns);
                if since >= WHOLE_MS && !ours.is_in_pieces() {
                    self.is_over(self.anew_ns.unwrap_or(back_ns), false);
                }
            }
        } else if has_more {
            self.is_over(self.anew_ns.unwrap_or(ours.clear_from_ns), false);
        }
        if has_more {
            (self.clear_ns, self.torn) = (ours.clear_to_ns, None);
            if !ours.is_in_pieces() {
                self.was_dark(ours.clear_from_ns);
                (self.whole_ns, self.stop_ns) = (ours.clear_to_ns, 0);
            }
        }
    }

    fn is_in_pieces(&mut self, ours: &Counted, beside: Option<Counted>) {
        // Each stretch proves itself by its length, or by the listener that heard somebody in it. Read while the block writes, its
        // beginning may be newer than its end: the next look has both.
        let long_enough = ours.broken_to_ns.saturating_sub(ours.broken_from_ns) >= TOLD_FROM_MS * MS;
        let is_heard = self.hole.is_some_and(|hole| (ours.broken_from_ns..ours.broken_to_ns).contains(&hole.to_ns));
        if ours.broken_to_ns > self.broken_ns && (long_enough || is_heard) {
            self.broken_ns = ours.broken_to_ns;
            self.is_lost(ours.broken_from_ns, ours.broken_to_ns, true);
            // What was clear since then counts for its end.
            let then = Counted { clear_ms: ours.clear_ms.saturating_sub(ours.since_pieces_ms), ..*ours };
            (self.seen, self.back_ns) = (Some((then, beside)), None);
        }
    }

    fn is_heard_beside(&mut self, ours: &Counted, theirs: &Counted) {
        let (from, to) = (theirs.clear_from_ns, theirs.clear_to_ns);
        if let Some((then, theirs_then)) = &mut self.seen {
            // Pieces that turned to nothing at all. The same measure as for the repair: a listener that is only ahead proves nothing.
            let theirs_then = theirs_then.get_or_insert(*theirs);
            if theirs_then.first_ns != theirs.first_ns {
                *theirs_then = *theirs;
            } else if ours.behind_ms(then, theirs, theirs_then) >= AHEAD_MS {
                (self.seen, self.back_ns) = (Some((*ours, Some(*theirs))), None);
                self.is_lost(from, to, true);
            }
            return;
        }
        // The listener may be a moment behind: what it hears so soon after the recording's own sound may be that same sound. When it
        // is ahead, the recording's own sound comes at once and ends a hole that is too short to tell.
        if to > self.beside_ns && to > self.clear_ns + SURE_FOR.as_nanos() as u64 && to.saturating_sub(from) >= LASTS_MS * MS {
            self.beside_ns = to;
            self.is_lost(from, to, false);
        }
    }

    /// Somebody was there from `from` to `to`, and the recording does not have it.
    fn is_lost(&mut self, from: u64, to: u64, in_pieces: bool) {
        // The whole moments of a side in pieces belong to the hole.
        let clear_ns = if in_pieces { self.whole_ns } else { self.clear_ns };
        // They spoke until the sound stood still, and soon after it: the hole began there, before anybody listened.
        let spoke = clear_ns > 0 && self.stop_ns + SAME_NS > clear_ns && self.stop_ns.saturating_sub(clear_ns) <= RIGHT_BEFORE_NS;
        let begins = if spoke && from.saturating_sub(self.stop_ns) <= PAUSE_NS { from.min(self.stop_ns) } else { from };
        let is_new = self.hole.is_none();
        if is_new {
            self.sure_ns = from.max(clear_ns);
        }
        let hole = self.hole.get_or_insert(Hole { from_ns: begins.max(clear_ns), to_ns: to, in_pieces, maybe: false });
        if in_pieces {
            // The listener came later than the first pieces.
            (hole.from_ns, self.sure_ns) = (hole.from_ns.min(from.max(clear_ns)), self.sure_ns.min(from.max(clear_ns)));
        }
        (hole.to_ns, hole.in_pieces) = (hole.to_ns.max(to), hole.in_pieces || in_pieces);
        // An opening in between has not helped.
        self.anew_ns = None;
        if is_new {
            self.begins(from);
        }
    }

    fn last_ns(&self) -> Option<u64> {
        self.hole.map(|hole| hole.to_ns.max(self.anew_ns.unwrap_or(0)))
    }

    /// `is_late`: long after that the recording still had nothing.
    fn is_over(&mut self, at_ns: u64, is_late: bool) {
        // A listener that is only ahead of the recording says nothing about the time before. A recording that was closed without them does.
        let is_anew = self.anew_ns.is_some();
        let is_sure = is_late || is_anew || at_ns.saturating_sub(self.sure_ns) >= SURE_NS;
        (self.anew_ns, self.seen, self.back_ns) = (None, None, None);
        if let Some(hole) = self.hole.take() {
            let before = if is_sure { std::mem::take(&mut self.before) } else { Vec::new() };
            let mut hole = Hole { from_ns: if is_sure { hole.from_ns } else { self.sure_ns }, to_ns: at_ns, ..hole };
            // The time before a listener that came without a sign is told with a break that is proven: the stream was opened anew, or
            // the hole is long enough to be told itself. A moment that the recording's own sound ends says nothing about that time.
            let unsigned = self.unsigned.take_if(|_| is_sure && (is_anew || hole.ms() >= TOLD_FROM_MS));
            if is_sure {
                // Of a new stream nothing is known yet.
                let sign = self.sign.filter(|_| !is_anew).unwrap_or(Sign { from_ns: at_ns, known_ns: at_ns, is_told: false });
                self.sign = Some(Sign { known_ns: sign.known_ns.max(at_ns), is_told: !is_anew, ..sign });
            }
            if let Some(last) = before.last().filter(|last| last.ms().max(hole.ms()) < TOLD_FROM_MS && hole.from_ns <= last.to_ns + PAUSE_NS) {
                // Each of them is too short to be told, both together are not.
                (hole.from_ns, hole.maybe) = (last.from_ns, true);
            }
            self.found.extend(unsigned.into_iter().chain(before).chain([hole]).filter(|hole| hole.ms() >= TOLD_FROM_MS));
        }
    }

    /// The recording closes to open anew: the listener has heard what it has not. When that was no hole yet, it came just now.
    pub fn opens_anew(&mut self) {
        if self.hole.is_none() {
            let last = self.looked.0;
            self.is_lost(last.saturating_sub(SURE_NS), last, false);
        }
    }

    /// Another stream is open, whatever for.
    pub fn new_stream(&mut self) {
        (self.opened, self.anew_ns, self.broken_ns, self.back_ns, self.torn_ms, self.torn) = (true, None, 0, None, 0, None);
        self.sounded.0 = 0;
        // It counts from the beginning again, and so does the next listener.
        self.seen = self.seen.map(|_| Default::default());
    }

    /// The hole that goes on ends where it is known to be: the recording stops or pauses, or nobody has spoken for a while.
    pub fn ends(&mut self) {
        if let Some(last) = self.last_ns() {
            self.is_over(last, false);
        }
        self.was_dark(self.looked.0);
    }

    /// The holes that are over and were not told yet, the oldest first.
    pub fn take(&mut self) -> Vec<Hole> {
        std::mem::take(&mut self.found)
    }
}

/// A hole in recorded time.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Missing {
    pub from_ms: u64,
    pub to_ms: u64,
    /// [`Hole::maybe`].
    pub maybe: bool,
}

impl Missing {
    /// Its length as it is told. One that is only as long as it can be is never told too short.
    pub fn seconds(&self) -> u64 {
        let ms = self.to_ms.saturating_sub(self.from_ms);
        if self.maybe { ms.div_ceil(1_000).max(2) } else { (ms + 500) / 1_000 }
    }
}

/// A recording keeps so many. Of more the shortest go.
pub const MOST: usize = 200;
/// The last recordings whose holes can still be asked for: the call that is over keeps its record for a while.
const RECORDINGS: usize = 8;

/// The holes of the last recordings, by client_ref. Only recordings that have one stand here.
static KEPT: Mutex<Vec<(String, Vec<Missing>)>> = Mutex::new(Vec::new());

fn kept() -> MutexGuard<'static, Vec<(String, Vec<Missing>)>> {
    KEPT.lock().unwrap_or_else(|p| p.into_inner())
}

/// This recording has one more hole.
pub fn keep(recording: &str, hole: Missing) {
    let mut kept = kept();
    let at = kept.iter().position(|(of, _)| of == recording).unwrap_or_else(|| {
        if kept.len() == RECORDINGS {
            kept.remove(0);
        }
        kept.push((recording.into(), Vec::new()));
        kept.len() - 1
    });
    let holes = &mut kept[at].1;
    // What was told of a place before more was known about it.
    holes.retain(|old| old.from_ms < hole.from_ms || old.to_ms > hole.to_ms);
    holes.push(hole);
    if holes.len() > MOST
        && let Some((shortest, _)) = holes.iter().enumerate().min_by_key(|(_, hole)| hole.to_ms.saturating_sub(hole.from_ms))
    {
        holes.remove(shortest);
    }
}

/// `missing.mark`, `missing.soundOne`, `missing.sound` and `missing.maybe` of tokens/words/call.json, in the languages of the call
/// window.
const SAID: [(&str, [&str; 4]); 3] = [
    ("en", ["Sound missing", "The computer’s sound was missing for 1 second", "The computer’s sound was missing for {n} seconds", "The computer’s sound may be missing for up to {n} seconds"]),
    ("ar", ["صوت مفقود", "غاب صوت الكمبيوتر لمدة ثانية واحدة", "غاب صوت الكمبيوتر. عدد الثواني: {n}", "ربما غاب صوت الكمبيوتر. أقصى عدد للثواني: {n}"]),
    ("ur", ["آواز غائب", "کمپیوٹر کی آواز 1 سیکنڈ تک غائب رہی", "کمپیوٹر کی آواز {n} سیکنڈ تک غائب رہی", "شاید کمپیوٹر کی آواز {n} سیکنڈ تک غائب رہی"]),
];

/// The bookmarks of a recording with one more at each of its holes, in time order: what it is, and its length. The person's own
/// go first when there are too many.
pub fn bookmarked(mut markers: Vec<MarkerDto>, holes: &[Missing], language: &str) -> Vec<MarkerDto> {
    let (_, [tag, one, many, maybe]) = SAID.iter().find(|(of, _)| *of == language).unwrap_or(&SAID[0]);
    let room = MAX_MARKERS.saturating_sub(markers.len());
    markers.extend(holes.iter().take(room).map(|hole| {
        let note = match hole.seconds() {
            1 => one.to_string(),
            n => if hole.maybe { maybe } else { many }.replace("{n}", &n.to_string()),
        };
        MarkerDto { at_ms: hole.from_ms, tag: clean(Some(tag), MAX_TAG_CHARS), note: clean(Some(&note), MAX_NOTE_CHARS) }
    }));
    markers.sort_by_key(|marker| marker.at_ms);
    markers
}

/// The holes of a recording so far, the oldest first.
pub fn of(recording: &str) -> Vec<Missing> {
    kept().iter().find(|(of, _)| of == recording).map(|(_, holes)| holes.clone()).unwrap_or_default()
}

#[cfg(test)]
mod tests {
    use std::cell::RefCell;
    use std::collections::HashMap;
    use std::time::{Duration, Instant};

    use super::super::sound_stops::{Counts, Mending};
    use super::*;

    const RATE: u32 = 48_000;
    const BLOCK: u64 = 512;

    #[derive(Clone, Copy, Debug, PartialEq)]
    enum Tap {
        Whole,
        Zeros,
        /// These frames of each block, the rest is zeros.
        Piece(usize, usize),
        /// One block of so many, nearly whole, and nothing of the others.
        OneOf(u64),
        /// Four of ten blocks have only a piece, each another one, and the others are whole (real-62, 60.2 min).
        /// So many of ten blocks have a gap.
        Torn(u64),
    }
    use Tap::*;

    /// The shape that was measured on macOS 26.7.3 on 27 December 2026 (real-46): 19 s of it in one piece.
    const MEASURED: Tap = Piece(13, 87);

    /// A pretend Mac that gives real blocks. Every time in ms from the beginning of the recording.
    struct Mac<'a> {
        /// How loud the other side is at this moment; 0 is digital silence.
        speaks: &'a dyn Fn(u64) -> f32,
        /// What the recording's stream with this number (the first is 0) gives at this moment, and the listener with its number.
        ours: &'a dyn Fn(u64, usize) -> Tap,
        theirs: &'a dyn Fn(u64, u64) -> Tap,
        /// When the sound stands still for 40 ms, for every device.
        stops: &'a [u64],
        /// How long the sound stands still at each of them, in ms.
        stands: u64,
        /// And for the first listener alone.
        alone: Option<u64>,
        /// The listener answers so long after it was asked for; `None`: never.
        answers: Option<u64>,
        /// The recording has everything so much later than the listener, or so much sooner.
        later: i64,
        /// Nothing of ours opens: only the holes are looked at.
        mends: bool,
        /// So many frames are in a block of the recording and of the listener.
        frames: u64,
        /// From here to there the recording's blocks are so many times as long, as with a headset in a call.
        longer: (u64, u64, u64),
    }

    const HEALTHY: Mac = Mac { speaks: &|_| 0.3, ours: &|_, _| Whole, theirs: &|_, _| Whole, stops: &[], stands: 40, alone: None, answers: Some(300), later: 0, mends: true, frames: BLOCK, longer: (0, 0, 1) };

    /// Words of 300 ms and pauses of 100.
    fn talks(ms: u64) -> f32 {
        if ms % 400 < 300 { 0.3 } else { 0.0 }
    }

    thread_local! {
        /// The wave of a voice at each level, a block longer than it takes to begin again.
        static WAVES: RefCell<Vec<(f32, Vec<f32>)>> = RefCell::default();
    }

    #[derive(Debug, PartialEq)]
    struct Came {
        /// From when to when, in ms, and whether in pieces.
        holes: Vec<(u64, u64, bool)>,
        /// Of each of them whether it only may be missing.
        maybe: Vec<bool>,
        opened: usize,
        /// When it was opened anew, in ms.
        anew: Vec<u64>,
        listeners: u64,
    }

    impl Mac<'_> {
        fn block(&self, tap: Tap, from_frame: u64) -> Vec<f32> {
            let there = match tap {
                Whole => 0..self.frames as usize,
                Zeros => 0..0,
                Piece(from, to) => from..to,
                OneOf(blocks) if (from_frame / self.frames).is_multiple_of(blocks) => 20..470,
                OneOf(_) => 0..0,
                Torn(of_ten) => match (from_frame / self.frames).wrapping_mul(0x9e37_79b9_7f4a_7c15) >> 40 {
                    dice if dice % 10 < of_ten => {
                        let (from, long) = ([0, 21, 40, 300][(dice / 10 % 4) as usize], 90 + dice / 40 % 110);
                        (from * self.frames / 512) as usize..((from + long) * self.frames / 512) as usize
                    }
                    _ => 0..self.frames as usize,
                },
            };
            let (mut block, mut n) = (vec![0.0; self.frames as usize], there.start);
            // What has one level is copied in one piece from the wave of that level: these tests are hours of sound.
            while n < there.end {
                let frame = from_frame + n as u64;
                let (level, mut ms) = ((self.speaks)(frame / 48), frame / 48 + 1);
                while ms * 48 < from_frame + there.end as u64 && (self.speaks)(ms) == level {
                    ms += 1;
                }
                let to = there.end.min((ms * 48 - from_frame) as usize);
                if level != 0.0 {
                    WAVES.with_borrow_mut(|waves| {
                        let known = waves.iter().position(|(of, _)| *of == level).unwrap_or_else(|| {
                            waves.push((level, (0..97 + 4_096).map(|n| level * ((n % 97) as f32 / 48.0 - 1.0)).collect()));
                            waves.len() - 1
                        });
                        block[n..to].copy_from_slice(&waves[known].1[(frame % 97) as usize..][..to - n]);
                    });
                }
                n = to;
            }
            block
        }

        /// The recording of so many seconds, and what was told of it, also at its end.
        fn records(&self, seconds: u64) -> Came {
            const BEGAN: u64 = 7_000_000_000_000;
            let (t0, frames_ns) = (Instant::now(), |frames: u64| BEGAN + frames * 1_000_000_000 / u64::from(RATE));
            let (mut mending, mut missing) = (Mending::default(), MissingSound::default());
            mending.new_stream(false, t0);
            missing.new_stream();
            let mut stream = (0, Counts::new(RATE), 0);
            let mut beside: Option<(u64, Counts, u64)> = None;
            let (mut frame, mut jumped, mut listeners, mut anew) = (0, 0, 0, Vec::new());
            let mut found = Vec::<Hole>::new();
            // As `keep` does it.
            let mut tells = |holes: Vec<Hole>| {
                for hole in holes {
                    found.retain(|old| old.from_ns < hole.from_ns || old.to_ns > hole.to_ns);
                    found.push(hole);
                }
            };
            for look in 1..=seconds * 10 {
                while frame < look * 4_800 {
                    let ms = frame / 48;
                    let times = if (self.longer.0..self.longer.1).contains(&ms) { self.longer.2 } else { 1 };
                    let long = Mac { frames: self.frames * times, ..*self };
                    if self.stops.iter().any(|stop| (ms.saturating_sub(self.frames / 48)..=ms).contains(stop)) && jumped + 100 < ms.max(100) {
                        (jumped, frame) = (ms, frame + self.stands * 48);
                    }
                    let ms = frame / 48;
                    let (number, counts, from) = &stream;
                    if ms >= *from {
                        let late = frame.saturating_sub(self.later.max(0) as u64 * 48);
                        counts.block(Some(frame as f64), frames_ns(frame), long.frames as usize, &long.block((self.ours)(ms, *number), late));
                    }
                    if let Some((number, counts, _)) = beside.as_ref().filter(|(.., from)| ms >= *from) {
                        let alone = if *number == 1 && self.alone.is_some_and(|stop| ms >= stop) { 1_920 } else { 0 };
                        for frame in (frame..frame + long.frames).step_by(self.frames as usize) {
                            let late = frame.saturating_sub(self.later.min(0).unsigned_abs() * 48);
                            counts.block(Some((frame + alone) as f64), frames_ns(frame), self.frames as usize, &self.block((self.theirs)(ms, *number), late));
                        }
                    }
                    frame += long.frames;
                }
                let now = t0 + Duration::from_millis(look * 100);
                let (ours, theirs) = (stream.1.so_far(), beside.as_ref().map(|(_, counts, _)| counts.so_far()).filter(|theirs| theirs.first_ns > 0));
                missing.look(ours, theirs);
                if let Some(broken) = mending.look(ours, theirs, now).filter(|_| self.mends) {
                    mending.opens_anew(broken, ours);
                    missing.opens_anew();
                    mending.new_stream(true, now);
                    missing.new_stream();
                    anew.push(look * 100);
                    stream = (stream.0 + 1, Counts::new(RATE), look * 100 + 100);
                }
                if beside.as_ref().map(|(number, ..)| *number) != mending.listener() {
                    listeners += u64::from(mending.listener().is_some());
                    beside = mending.listener().map(|number| (number, Counts::new(RATE), self.answers.map_or(u64::MAX, |after| look * 100 + after)));
                }
                tells(missing.take());
            }
            missing.ends();
            tells(missing.take());
            let ms = |ns: u64| (ns - BEGAN) / MS;
            Came { holes: found.iter().map(|hole| (ms(hole.from_ns), ms(hole.to_ns), hole.in_pieces)).collect(), maybe: found.iter().map(|hole| hole.maybe).collect(), opened: stream.0, anew, listeners }
        }
    }

    /// One hole, from and to about these ms.
    #[track_caller]
    fn one_hole(came: &Came, from: u64, to: u64, within: u64) {
        let [(is_from, is_to, _)] = came.holes[..] else { panic!("one hole: {came:?}") };
        assert!(is_from.abs_diff(from) <= within && is_to.abs_diff(to) <= within, "from {from} to {to}: {came:?}");
    }

    #[test]
    fn a_side_that_breaks_and_is_opened_anew_has_one_hole_from_the_stop_to_the_opening() {
        for tap in [Zeros, MEASURED, Piece(0, 299), Piece(200, 300)] {
            let came = Mac { ours: &|ms, stream| if ms >= 20_000 && stream == 0 { tap } else { Whole }, stops: &[20_000], answers: Some(600), ..HEALTHY }.records(60);
            let [(from, to, in_pieces)] = came.holes[..] else { panic!("{tap:?}: {came:?}") };
            assert!((19_980..=20_050).contains(&from) && (21_000..=21_900).contains(&to), "{tap:?}: {came:?}");
            assert_eq!((in_pieces, came.opened), (tap != Zeros, 1), "{tap:?}");
        }
    }

    /// real-60, 28 December 2026: 18.2 s in the middle of their words, and no line. The jumps under 23 ms were not looked at.
    #[test]
    fn a_side_that_turns_to_nothing_after_a_small_jump_is_opened_anew_and_told() {
        for stands in [4, 11, 16, 22] {
            let ours = |ms, stream| if ms >= 20_000 && stream == 0 { Zeros } else { Whole };
            let came = Mac { speaks: &talks, ours: &ours, stops: &[20_000], stands, ..HEALTHY }.records(60);
            one_hole(&came, 20_000, 21_200, 500);
            assert_eq!(came.opened, 1, "{stands} ms: {came:?}");
            // In a pause of theirs only the first moment of their next words is lost. That is too little to be told, and the pause is
            // never told.
            let speaks = |ms| if (19_000..24_000).contains(&ms) { 0.0 } else { talks(ms) };
            let came = Mac { speaks: &speaks, ours: &ours, stops: &[20_000], stands, ..HEALTHY }.records(60);
            assert!(matches!(came.anew[..], [at] if (24_100..=24_900).contains(&at)), "{stands} ms: {came:?}");
            assert_eq!(came.holes, [], "{stands} ms: {came:?}");
        }
    }

    /// real-61, 29 December 2026, 143.1 min: a jump of 21 ms, and for 36 s one block of 24 came, 450 frames of it. Three such blocks
    /// are as much clear sound as a short word has.
    #[test]
    fn a_side_of_which_one_block_comes_now_and_then_is_opened_anew_and_told() {
        for blocks in [6, 12, 24, 40] {
            for stands in [12, 21, 40] {
                let came = Mac { speaks: &talks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { OneOf(blocks) } else { Whole }, stops: &[20_000], stands, ..HEALTHY }.records(60);
                assert_eq!(came.opened, 1, "one of {blocks}, {stands} ms: {came:?}");
                one_hole(&came, 20_000, 21_300, 500);
            }
        }
    }

    #[test]
    fn a_side_of_which_one_block_comes_now_and_then_without_any_jump_is_opened_anew_and_told() {
        // real-62, 0.1 min: the recorder beside the app had a jump, the app had none.
        for blocks in [12, 24, 40] {
            for at in [20_000, 20_130, 20_290] {
                let came = Mac { speaks: &talks, ours: &|ms, stream| if ms >= at && stream == 0 { OneOf(blocks) } else { Whole }, ..HEALTHY }.records(60);
                assert!(came.opened == 1 && came.anew[0] < at + 4_500, "one of {blocks} at {at}: {came:?}");
                one_hole(&came, at, came.anew[0] + 100, 500);
            }
            // It breaks in a pause. Nothing is missing in that.
            let pauses = |ms| if (20_000..32_000).contains(&ms) { 0.0 } else { talks(ms) };
            let came = Mac { speaks: &pauses, ours: &|ms, stream| if ms >= 26_000 && stream == 0 { OneOf(blocks) } else { Whole }, ..HEALTHY }.records(72);
            assert!(came.opened == 1 && came.anew[0] < 36_500, "one of {blocks} in a pause: {came:?}");
            one_hole(&came, 32_000, came.anew[0] + 100, 500);
            // In a pause of a minute a listener waits from the 15th second of nothing but zeros on (`sound_stops`). Their first word
            // opens it anew, and less than a second of them is missing: that is not told. But no stop tells when the tap broke, and
            // nobody listened in the first 15 s of the pause: those may be missing.
            let pauses = |ms| if (20_000..80_000).contains(&ms) { 0.0 } else { talks(ms) };
            let came = Mac { speaks: &pauses, ours: &|ms, stream| if ms >= 50_000 && stream == 0 { OneOf(blocks) } else { Whole }, ..HEALTHY }.records(120);
            assert!(came.opened == 1 && came.anew[0] < 81_000 && came.maybe == [true], "one of {blocks} in a long pause: {came:?}");
            one_hole(&came, 20_000, 35_300, 500);
        }
    }

    #[test]
    fn a_side_of_which_four_of_ten_blocks_are_torn_is_opened_anew() {
        for stops in [&[][..], &[20_000][..]] {
            for answers in [100, 300, 800] {
                let came = Mac { speaks: &talks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { Torn(4) } else { Whole }, stops, stands: 21, answers: Some(answers), ..HEALTHY }.records(60);
                assert!(came.opened == 1 && came.anew[0] < 25_000, "{stops:?}, {answers} ms: {came:?}");
                assert!(came.holes.iter().all(|(from, to, _)| *from >= 19_500 && *to <= came.anew[0] + 200), "{came:?}");
            }
        }
    }

    #[test]
    fn a_side_that_is_torn_a_little_less_or_in_shorter_blocks_is_opened_anew_as_well() {
        // Four of ten blocks of 512 is what one Mac gave once. Another one may have it milder, and other blocks.
        for (of_ten, frames, within) in [(3, 512, 7_000), (2, 256, 7_000), (3, 256, 5_000), (4, 256, 5_000), (5, 256, 5_000), (5, 512, 5_000), (4, 1_024, 7_000)] {
            for later in [-200, 0, 200] {
                let came = Mac { speaks: &talks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { Torn(of_ten) } else { Whole }, later, frames, ..HEALTHY }.records(60);
                assert!(came.opened == 1 && came.anew[0] < 20_000 + within, "{of_ten} of ten blocks of {frames}, {later} ms: {came:?}");
            }
        }
    }

    #[test]
    fn a_voice_so_soft_that_it_is_hardly_heard_is_not_torn() {
        // It goes below what counts as somebody every 20 ms, and there is no zero in it: no listener comes but that of the new stream.
        for frames in [256, 512, 1_024] {
            for later in [-200, 0, 200] {
                let soft = |ms: u64| if ms % 700 < 500 && ms % 37 < 20 { 0.006 } else { 0.001 };
                let came = Mac { speaks: &soft, later, frames, ..HEALTHY }.records(900);
                assert!(came.opened == 0 && came.holes.is_empty() && came.listeners <= 1, "blocks of {frames}, {later} ms: {came:?}");
            }
        }
    }

    #[test]
    fn a_voice_that_looks_torn_for_half_an_hour_makes_no_other_break_wait() {
        // It has a gap every few milliseconds, and each listener comes for nothing. Then next to nothing of it comes.
        let gaps = |ms: u64| if ms % 400 < 300 && (!(ms / 300).is_multiple_of(3) || ms % 13 > 2) { 0.3 } else { 0.0 };
        for breaks in [1_500_000, 1_620_000, 1_740_000] {
            let came = Mac { speaks: &gaps, ours: &|ms, stream| if ms >= breaks && stream == 0 { OneOf(24) } else { Whole }, ..HEALTHY }.records(breaks / 1_000 + 30);
            assert!(came.opened == 1 && came.anew[0] < breaks + 6_000, "{breaks}: {came:?}");
        }
    }

    #[test]
    fn a_quiet_of_theirs_does_not_send_the_listener_of_a_torn_side_away() {
        // They say a short sentence into the broken tap, listen to our user for a while, and speak again.
        for tap in [OneOf(24), Torn(4)] {
            for turn in [2_100, 2_400, 3_000] {
                for quiet in [10_000, 29_000, 31_000, 60_000, 600_000] {
                    let speaks = |ms: u64| if ms < 20_000 + turn || ms >= 20_000 + turn + quiet { talks(ms) } else { 0.0 };
                    let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { tap } else { Whole }, ..HEALTHY }.records((20_000 + turn + quiet) / 1_000 + 30);
                    // The opening may still fall into the first sentence.
                    let spoken = came.anew.first().map(|at| at.saturating_sub(20_000).min(turn) + at.saturating_sub(20_000 + turn + quiet));
                    assert!(came.opened == 1 && spoken.is_some_and(|ms| ms < 5_000), "{tap:?}, {turn} ms and a quiet of {quiet}: {spoken:?}, {came:?}");
                }
            }
        }
    }

    #[test]
    fn short_sentences_with_long_quiets_between_them_do_not_keep_a_broken_side() {
        for tap in [OneOf(24), Torn(4)] {
            let speaks = |ms: u64| if ms < 20_000 || ms % 47_000 < 2_400 { talks(ms) } else { 0.0 };
            let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 47_000 && stream == 0 { tap } else { Whole }, ..HEALTHY }.records(300);
            assert!(came.opened == 1 && came.anew[0] < 98_000, "{tap:?}: {came:?}");
        }
    }

    /// People who speak in words of each length, with a soft beginning and gaps of nothing but zeros between and inside them.
    fn chats(ms: u64) -> f32 {
        let (word, at) = (ms / 370, ms % 370);
        let long = 60 + (word.wrapping_mul(0x9e37_79b9_7f4a_7c15) >> 56);
        let is_gap = word.is_multiple_of(9) || at >= long || at % 47 > 38;
        if is_gap { 0.0 } else { 0.05 + 0.2 * (at as f32 / 370.0) }
    }

    #[test]
    fn a_healthy_side_in_longer_blocks_than_the_listener_is_never_opened_and_has_no_mark() {
        // 16,000 a second in a headset: 512 frames are 32 ms, and the listener stays at 11. Also with short words in long pauses.
        for times in [2, 3, 4, 6, 8] {
            for speaks in [&chats as &dyn Fn(u64) -> f32, &talks, &|ms| if ms % 610 < 110 { 0.3 } else { 0.0 }] {
                for later in [-250, -100, 0, 130, 250] {
                    for stops in [&[][..], &[20_000, 31_250, 55_500, 90_070]] {
                        let came = Mac { speaks, stops, stands: 200, later, longer: (0, u64::MAX, times), ..HEALTHY }.records(150);
                        assert!(came.opened == 0 && came.holes.is_empty(), "{times} times as long, {later} ms, {} stops: {came:?}", stops.len());
                    }
                }
            }
        }
    }

    #[test]
    fn blocks_that_get_longer_in_a_call_and_short_again_open_no_healthy_side() {
        // A headset comes in at a stop, soon after it and later, and goes again.
        for times in [2, 3, 6, 8] {
            for begins in [20_000, 20_300, 20_700, 21_100, 21_600, 24_000] {
                for lasts in [200, 900, 3_000, 20_000] {
                    for later in [-250, 0, 250] {
                        let longer = (begins, begins + lasts, times);
                        let came = Mac { speaks: &chats, stops: &[20_000, 45_000], stands: 200, later, longer, ..HEALTHY }.records(70);
                        assert!(came.opened == 0 && came.holes.is_empty(), "{longer:?}, {later} ms: {came:?}");
                        // And a side that broke at the stop is healed with them too.
                        let came = Mac { speaks: &talks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { Zeros } else { Whole }, stops: &[20_000], stands: 200, later, longer, ..HEALTHY }.records(40);
                        assert!(came.opened == 1 && came.anew[0] < 24_500, "{longer:?}, {later} ms: {came:?}");
                    }
                }
            }
        }
    }

    /// Blocks of an old headset in a call: 512 and 680 frames at 8,000 a second.
    const LONG: [u64; 2] = [3_072, 4_096];

    #[test]
    fn a_side_that_breaks_at_a_stop_is_opened_anew_in_long_blocks_too() {
        for frames in LONG {
            for stop in [20_000, 20_110, 20_250, 20_370] {
                for (later, answers) in [(-200, 300), (0, 300), (200, 300), (-200, 1_000), (0, 1_000), (200, 1_000)] {
                    let came = Mac { speaks: &talks, ours: &|ms, stream| if ms >= stop && stream == 0 { Zeros } else { Whole }, stops: &[stop], stands: 200, later, answers: Some(answers), frames, ..HEALTHY }.records(60);
                    assert!(came.opened == 1 && came.anew[0] < stop + 2_200 + answers, "blocks of {frames}, a stop at {stop}, {later} ms, answers after {answers}: {came:?}");
                }
            }
        }
    }

    #[test]
    fn a_healthy_side_in_long_blocks_is_never_opened_after_a_stop() {
        // Words of each length, cut out of nothing but zeros, so that a short one lies across two blocks. Also hardly loud enough.
        for frames in LONG {
            for (long, every) in [(30, 500), (70, 430), (100, 700), (110, 610), (130, 900), (300, 400), (2_000, 9_000)] {
                for level in [0.3, 0.002_5] {
                    for later in [-250, -100, 0, 130, 250] {
                        let speaks = |ms: u64| if ms % every < long { level } else { 0.0 };
                        let came = Mac { speaks: &speaks, stops: &[20_000, 31_250, 55_500, 90_070], stands: 200, later, frames, ..HEALTHY }.records(150);
                        assert!(came.opened == 0 && came.holes.is_empty() && came.listeners <= 5, "blocks of {frames}, {long} of {every} ms, {level}, {later} ms: {came:?}");
                    }
                }
            }
        }
    }

    #[test]
    fn a_quiet_after_a_stop_opens_nothing_in_long_blocks_until_they_speak_again() {
        for frames in LONG {
            for tap in [Whole, Zeros] {
                let speaks = |ms: u64| if (19_500..320_000).contains(&ms) { 0.0 } else { talks(ms) };
                let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { tap } else { Whole }, stops: &[20_000], stands: 200, frames, ..HEALTHY }.records(350);
                assert!(came.anew.iter().all(|at| (320_000..322_000).contains(at)) && came.opened == usize::from(tap == Zeros), "blocks of {frames}, {tap:?}: {came:?}");
            }
        }
    }

    #[test]
    fn a_torn_side_that_heals_by_itself_is_not_opened_any_more() {
        for heals in (21_000..24_000).step_by(130) {
            let came = Mac { speaks: &talks, ours: &|ms, _| if (20_000..heals).contains(&ms) { Torn(4) } else { Whole }, ..HEALTHY }.records(40);
            assert!(came.anew.iter().all(|at| *at <= heals + 400), "whole again at {heals}: {came:?}");
        }
    }

    #[test]
    fn a_pause_of_theirs_inside_scraps_does_not_make_the_mark_shorter() {
        // No jump tells of it, and the listener answers late.
        for pause in [21_000..24_000, 21_500..25_500, 22_500..26_300] {
            let speaks = |ms: u64| if pause.contains(&ms) { 0.0 } else { talks(ms) };
            let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { OneOf(24) } else { Whole }, answers: Some(6_000), ..HEALTHY }.records(60);
            assert!(came.opened == 1 && came.holes.len() == 1 && came.holes[0].0.abs_diff(20_000) <= 300, "{pause:?}: {came:?}");
        }
    }

    #[test]
    fn a_listener_that_is_there_for_earlier_pieces_proves_a_torn_side_too() {
        for tap in [Torn(4), OneOf(24)] {
            let ours = |ms: u64, stream: usize| if stream > 0 { Whole } else if (20_000..20_250).contains(&ms) { MEASURED } else if ms >= 30_000 { tap } else { Whole };
            let came = Mac { speaks: &talks, ours: &ours, ..HEALTHY }.records(60);
            assert!(came.opened == 1 && came.anew[0] < 34_500 && came.listeners <= 3, "{tap:?}: {came:?}");
        }
    }

    #[test]
    fn a_side_that_only_looked_torn_for_long_is_opened_anew_all_the_same_when_it_breaks() {
        // Clicks in the pauses for ten minutes, each time for nothing. Then they only speak, and the tap breaks.
        let speaks = |ms: u64| if ms < 600_000 && ms % 9_000 >= 5_000 { if ms % 701 < 20 { 0.3 } else { 0.0 } } else { talks(ms) };
        for tap in [OneOf(24), Torn(4)] {
            let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 1_100_000 && stream == 0 { tap } else { Whole }, ..HEALTHY }.records(1_140);
            assert!(came.opened == 1 && came.anew[0] < 1_105_000, "{tap:?}: {came:?}");
        }
    }

    #[test]
    fn a_healthy_side_with_hard_edges_asks_for_few_listeners_and_is_never_opened_or_told() {
        // Words that are cut out of nothing but zeros, as the test's voice and some calls have them: each has two torn blocks. The same
        // with clicks of 5 to 25 ms in the pauses, clicks alone, and a voice that has a gap every few milliseconds. The first listener is
        // that of the new stream.
        let word = |ms: u64, long: u64, every: u64| ms % every < long;
        type Kind<'a> = (&'a str, &'a dyn Fn(u64) -> bool, u64);
        let kinds: [Kind; 9] = [
            ("somebody who is cut off after 20 ms of a word", &|ms| ms % 9_000 < 4_800 && word(ms, 300, 400) || (5_000..5_022).contains(&(ms % 9_000)), 1),
            ("the end of a word, four quiet seconds and the next word", &|ms| ms % 9_000 < 5_000 && word(ms, 300, 400), 1),
            ("the same with words that end anywhere", &|ms| ms % 9_013 < 5_007 && word(ms, 293, 397), 1),
            ("a voice full of gaps", &|ms| word(ms, 300, 400) && (ms / 300 % 3 > 0 || ms % 13 > 2), 7),
            ("words of 300 ms", &|ms| word(ms, 300, 400), 1),
            ("words of 110 ms", &|ms| word(ms, 110, 237), 1),
            ("words and pauses with clicks", &|ms| if ms % 9_000 < 5_000 { word(ms, 260, 353) } else { word(ms, 5 + ms / 9_000 % 20, 701) }, 7),
            ("clicks alone", &|ms| word(ms, 5 + ms / 7_000 % 20, 331), 7),
            ("beats of 40 ms", &|ms| word(ms, 40, 500), 7),
        ];
        for (kind, is, most) in kinds {
            for later in [-200, 0, 200] {
                let came = Mac { speaks: &|ms| if is(ms) { 0.3 } else { 0.0 }, later, ..HEALTHY }.records(900);
                assert!(came.opened == 0 && came.holes.is_empty() && came.listeners <= most, "{kind}, {later} ms: {came:?}");
            }
        }
    }

    #[test]
    fn a_small_jump_that_breaks_the_recording_and_the_listener_asks_for_another_listener() {
        // They pause from 9 s to 24 s. The first jump brings the listener, the second one breaks both.
        let speaks = |ms| if (9_000..24_000).contains(&ms) { 0.0 } else { talks(ms) };
        for stands in [4, 12, 22] {
            let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { Zeros } else { Whole }, theirs: &|ms, number| if ms >= 20_000 && number == 1 { Zeros } else { Whole }, stops: &[10_000, 20_000], stands, ..HEALTHY }.records(60);
            assert!(matches!(came.anew[..], [at] if (24_100..=25_000).contains(&at)), "{stands} ms: {came:?}");
            // So little is not told, and nothing is missing in the pause before the second jump.
            assert_eq!(came.holes, [], "{stands} ms: {came:?}");
        }
    }

    #[test]
    fn small_jumps_that_break_nothing_are_never_told_and_open_nothing() {
        let jumps: Vec<u64> = (1..170).map(|n| n * 21_137).collect();
        for speaks in [&talks as &dyn Fn(u64) -> f32, &|_| 0.0, &|ms| if ms % 9_000 < 4_000 { talks(ms) } else { 0.0 }] {
            let came = Mac { speaks, stops: &jumps, stands: 12, ..HEALTHY }.records(3_600);
            assert_eq!((&came.holes[..], came.opened), (&[][..], 0));
            assert!(came.listeners <= 1 + jumps.len() as u64, "{came:?}");
        }
    }

    #[test]
    fn a_side_in_pieces_is_whole_again_within_a_second_when_a_second_tap_is_quick() {
        // Music, so that no pause of theirs costs time. The listener is there after 0.3 s, and the new stream after 0.1 s.
        let ms = |tap: Tap| {
            let came = Mac { ours: &|ms, stream| if ms >= 20_000 && stream == 0 { tap } else { Whole }, stops: &[20_000], ..HEALTHY }.records(30);
            assert_eq!(came.opened, 1, "{tap:?}");
            came.holes.first().map_or(0, |(from, to, _)| to - from)
        };
        assert_eq!(ms(MEASURED), 0, "too short to be told");
        assert!((1_000..=1_450).contains(&ms(Zeros)), "silence has to last before it is called broken: {} ms", ms(Zeros));
    }

    #[test]
    fn nineteen_seconds_in_pieces_that_no_second_tap_hears_whole_are_one_hole_with_their_length() {
        // As in real-46: a stop, then both taps bring a piece of each block, and both are whole again in the same moment.
        let broken = |ms: u64| if (30_000..49_300).contains(&ms) { MEASURED } else { Whole };
        for answers in [Some(300), None] {
            let came = Mac { speaks: &talks, ours: &|ms, _| broken(ms), theirs: &|ms, _| broken(ms), stops: &[30_000], answers, ..HEALTHY }.records(90);
            one_hole(&came, 30_000, 49_300, 450);
            assert_eq!(came.opened, 0, "nobody heard more than the recording");
        }
        // Without a stop that is seen, too.
        one_hole(&Mac { speaks: &talks, ours: &|ms, _| broken(ms), theirs: &|ms, _| broken(ms), ..HEALTHY }.records(90), 30_000, 49_300, 450);
    }

    /// A layout by its name, and whether a block at this moment is whole.
    type Layout = (&'static str, fn(u64) -> bool);

    /// Whole moments in a side that is in pieces, as measured and in other layouts.
    fn whole_moments() -> Vec<Layout> {
        // The same dice for each block.
        fn dice(ms: u64, of_a_hundred: u64) -> bool {
            (ms * 48 / BLOCK).wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407) % 1_000_003 % 100 < of_a_hundred
        }
        vec![
            ("none", |_| false),
            ("the first 11 ms of each sound", |ms| ms % 400 < 11),
            ("the first 43 ms of each sound", |ms| ms % 400 < 43),
            ("the first 54 ms of each sound", |ms| ms % 400 < 54),
            ("the first 100 ms of each sound", |ms| ms % 400 < 100),
            ("the last 54 ms of each sound", |ms| (246..300).contains(&(ms % 400))),
            ("43 ms in each second sound", |ms| ms % 800 < 43),
            ("three single blocks in each sound", |ms| matches!(ms % 400, 20..=30 | 120..=130 | 220..=230)),
            ("two blocks and one", |ms| matches!(ms % 400, 20..=41 | 180..=190)),
            ("75 ms in each second", |ms| ms % 1_000 < 75),
            ("100 ms in each half second", |ms| ms % 500 < 100),
            ("150 ms in every two seconds", |ms| ms % 2_000 < 150),
            ("one block in a hundred", |ms| dice(ms, 1)),
            ("one block in seven", |ms| dice(ms, 14)),
        ]
    }

    #[test]
    fn whole_moments_in_a_side_in_pieces_neither_end_its_hole_nor_stop_its_repair() {
        for (name, whole) in whole_moments() {
            for speaks in [&talks as &dyn Fn(u64) -> f32, &|_| 0.3] {
                let broken = |ms: u64| if (10_000..29_300).contains(&ms) && !whole(ms) { MEASURED } else { Whole };
                // Both taps are in the same trouble, or no second one answers: one hole of 19 s, and nothing is opened for it.
                for answers in [Some(300), None] {
                    let came = Mac { speaks, ours: &|ms, _| broken(ms), theirs: &|ms, _| broken(ms), stops: &[10_000], answers, ..HEALTHY }.records(45);
                    let one = came.holes.len() == 1 && came.holes[0].0.abs_diff(10_000) < 460 && came.holes[0].1.abs_diff(29_300) < 460;
                    assert!(one && came.opened == 0, "{name}, an answer after {answers:?} ms: {came:?}");
                }
                // As in real-46 at 149.4 min: the second tap is whole. One opening, soon.
                let came = Mac { speaks, ours: &|ms, stream| if stream == 0 { broken(ms) } else { Whole }, stops: &[10_000], ..HEALTHY }.records(45);
                assert_eq!(came.opened, 1, "{name}: {came:?}");
                assert!(came.holes.len() <= 1 && came.holes.iter().all(|(from, to, _)| from.abs_diff(10_000) < 460 && *to < 12_300), "{name}: {came:?}");
            }
        }
    }

    #[test]
    fn pieces_that_turn_to_nothing_at_all_stay_one_hole() {
        // As in real-46, the recorder alone: a minute in pieces, and then zeros. A second tap hears it all, and nothing opens.
        for (name, whole) in whole_moments() {
            let ours = |ms: u64, _| if !(20_000..50_000).contains(&ms) || ms < 30_000 && whole(ms) { Whole } else if ms < 30_000 { MEASURED } else { Zeros };
            // With another stop, and so another listener, as well.
            for stops in [&[20_000][..], &[20_000, 31_000]] {
                let came = Mac { speaks: &talks, ours: &ours, stops, mends: false, ..HEALTHY }.records(58);
                assert!(came.holes.len() == 1 && came.holes[0].0.abs_diff(20_000) < 460 && came.holes[0].1.abs_diff(50_000) < 460, "{name}, {stops:?}: {came:?}");
            }
        }
    }

    #[test]
    fn an_opening_whose_first_moment_only_was_whole_makes_no_second_mark() {
        // The new stream is whole for a moment and then as broken as the one before, once with many whole moments. The next opening
        // comes after ten seconds.
        for (whole, again) in [(0, 0), (20, 0), (60, 0), (150, 0), (0, 140)] {
            let began = std::cell::Cell::new(0);
            let ours = |ms: u64, stream: usize| {
                if stream == 1 && began.get() == 0 {
                    began.set(ms);
                }
                if ms < 20_000 || stream == 2 || stream == 1 && (ms < began.get() + whole || ms % 400 < again) { Whole } else { MEASURED }
            };
            let came = Mac { ours: &ours, stops: &[20_000], ..HEALTHY }.records(60);
            assert_eq!((came.holes.len(), came.opened), (1, 2), "{whole} ms: {came:?}");
            assert!(came.holes[0].0.abs_diff(20_000) < 60 && (30_000..32_500).contains(&came.holes[0].1), "{whole} ms: {came:?}");
        }
    }

    /// What a recording and a listener have counted, looked at ten times a second for forty seconds: all marks in ms. The recording comes in
    /// pieces from the 20th to the 22nd second, then as nothing at all, and is whole from the 30th on. They speak until the 22nd.
    fn beside_pieces(change: impl Fn(u64, &mut Counted, &mut Counted)) -> Vec<(u64, u64, bool)> {
        let ms = |ms: u64| 1 + ms * MS;
        let (mut missing, mut told) = (MissingSound::default(), Vec::new());
        for now in (10_100..40_000).step_by(100) {
            let (before, again) = (now.min(20_000), now.max(30_000));
            let mut ours = Counted { first_ns: 1, last_ns: ms(now), clear_from_ns: ms(10_000), clear_to_ns: ms(before), clear_ms: before, since_pieces_ms: before, ..Counted::default() };
            if now > 20_000 {
                (ours.broken_from_ns, ours.broken_to_ns, ours.since_pieces_ms) = (ms(20_000), ms(now.min(22_000)), again - 30_000);
                ours.clear_ms += again - 30_000;
            }
            if now > 30_000 {
                (ours.clear_from_ns, ours.clear_to_ns) = (ms(30_000), ms(now));
            }
            let mut theirs = Counted { first_ns: ms(22_200), last_ns: ms(now), ..Counted::default() };
            change(now, &mut ours, &mut theirs);
            missing.look(ours, (now >= 22_200).then_some(theirs));
            told.extend(missing.take());
        }
        missing.ends();
        told.extend(missing.take());
        told.iter().map(|hole| (hole.from_ns / MS, hole.to_ns / MS, hole.maybe)).collect()
    }

    #[test]
    fn only_a_listener_that_nothing_has_happened_to_says_that_they_were_quiet() {
        let pieces = (20_000, 22_000, false);
        assert_eq!(beside_pieces(|_, _, _| {}), [pieces], "a good one heard nothing: they were quiet");
        type Changes = fn(u64, &mut Counted, &mut Counted);
        let bad: [(&str, Changes); 4] = [
            ("its own sound stood still", |now, _, theirs| theirs.stops = u64::from(now > 22_300)),
            ("it came in pieces itself", |now, _, theirs| theirs.broken_to_ns = if now > 22_300 { theirs.first_ns } else { 0 }),
            ("it is dead", |now, _, theirs| theirs.last_ns = 1 + now.min(23_000) * MS),
            ("the sound stood still for both", |now, ours, _| ours.stop_ns = if now > 24_000 { 1 + 24_000 * MS } else { 0 }),
        ];
        for (why, how) in bad {
            assert_eq!(beside_pieces(how), [pieces, (20_000, 30_000, true)], "{why}");
        }
    }

    #[test]
    fn a_short_stretch_at_another_place_does_not_make_a_hole_longer() {
        // In pieces from 20 to 22 s. Then a buzzer whose gaps wander: each stretch is another one and lasts 0.4 s.
        let ms = |ms: u64| 1 + ms * MS;
        let mut missing = MissingSound::default();
        for tenth in 101..400 {
            let now = tenth * 100;
            let (from, to) = if now < 22_000 { (20_000, now) } else { (now / 500 * 500, now.min(now / 500 * 500 + 400)) };
            let (from, to) = if now > 20_000 && from < to { (ms(from), ms(to)) } else { (0, 0) };
            let clear = Counted { clear_from_ns: ms(10_000), clear_to_ns: ms(now.min(20_000)), clear_ms: now.min(20_000), since_pieces_ms: if now > 20_000 { 0 } else { now }, ..Counted::default() };
            missing.look(Counted { first_ns: 1, last_ns: ms(now), broken_from_ns: from, broken_to_ns: to, ..clear }, None);
        }
        missing.ends();
        assert_eq!(missing.take(), [Hole { from_ns: ms(20_000), to_ns: ms(21_900), in_pieces: true, maybe: false }]);
    }

    #[test]
    fn a_stop_before_a_whole_moment_says_nothing_about_what_comes_later() {
        // A stop, half a second in pieces, 0.2 s whole. They are quiet, and nothing at all comes from the moment on when they speak.
        let speaks = |ms: u64| if (20_700..21_700).contains(&ms) { 0.0 } else { 0.3 };
        let ours = |ms: u64, _| if (20_000..20_500).contains(&ms) { MEASURED } else if (20_700..26_000).contains(&ms) { Zeros } else { Whole };
        let came = Mac { speaks: &speaks, ours: &ours, stops: &[20_000], mends: false, ..HEALTHY }.records(40);
        one_hole(&came, 21_700, 26_000, 60);
    }

    #[test]
    fn an_old_stretch_in_pieces_does_not_move_the_end_of_a_later_hole() {
        // Pieces for five seconds, whole again, and ten seconds later nothing at all.
        for whole in [1_000, 10_000] {
            let from = 25_000 + whole;
            let ours = |ms: u64, _| if (20_000..25_000).contains(&ms) { MEASURED } else if (from..from + 4_000).contains(&ms) { Zeros } else { Whole };
            let came = Mac { ours: &ours, stops: &[20_000, from], mends: false, ..HEALTHY }.records(60);
            assert_eq!(came.holes.len(), 2, "{came:?}");
            assert!(came.holes[0].1.abs_diff(25_000) < 60 && came.holes[1].0.abs_diff(from) < 60 && came.holes[1].1.abs_diff(from + 4_000) < 60, "{came:?}");
        }
    }

    #[test]
    fn short_words_after_a_side_in_pieces_was_whole_again_are_no_hole() {
        // In pieces for three seconds. From then on one short word every two seconds, whole, and never 300 ms of them at once.
        for later in [-250, 0, 250] {
            for word in [80, 200, 280] {
                let speaks = |ms: u64| if ms < 23_000 || ms % 1_900 < word { 0.3 } else { 0.0 };
                let came = Mac { speaks: &speaks, ours: &|ms, _| if (20_000..23_000).contains(&ms) { MEASURED } else { Whole }, stops: &[20_000], later, mends: false, ..HEALTHY }.records(90);
                assert_eq!(came.holes.len(), 1, "{word} ms, {later}: {came:?}");
                assert!(came.holes[0].0.abs_diff(20_000) < 60 && came.holes[0].1 <= 23_300, "{word} ms, {later}: {came:?}");
            }
        }
    }

    #[test]
    fn another_second_tap_that_is_whole_ends_a_stretch_in_pieces() {
        // The first listener opens into the same trouble. The next one is whole.
        let came = Mac { speaks: &talks, ours: &|ms, stream| if ms >= 30_000 && stream == 0 { MEASURED } else { Whole }, theirs: &|_, number| if number == 1 { MEASURED } else { Whole }, stops: &[30_000], ..HEALTHY }.records(90);
        assert_eq!(came.opened, 1, "{came:?}");
        let [(from, to, true)] = came.holes[..] else { panic!("{came:?}") };
        assert!(from.abs_diff(30_000) < 100 && to < 36_000, "{came:?}");
    }

    #[test]
    fn a_quiet_side_is_never_a_hole() {
        // Quiet for minutes, on a broken tap as well: nothing was lost.
        for tap in [Whole, Zeros, MEASURED] {
            let came = Mac { speaks: &|ms| if ms < 10_000 { 0.3 } else { 0.0 }, ours: &|ms, _| if ms >= 15_000 { tap } else { Whole }, stops: &[15_000], ..HEALTHY }.records(200);
            assert_eq!((came.holes.len(), came.opened), (0, 0), "{tap:?}");
        }
        // They speak again after ten minutes: what is missing counts from then on, and is too short to tell.
        let came = Mac { speaks: &|ms| if (10_000..600_000).contains(&ms) { 0.0 } else { 0.3 }, ours: &|ms, stream| if ms >= 15_000 && stream == 0 { Zeros } else { Whole }, stops: &[15_000], ..HEALTHY }.records(630);
        assert_eq!((came.holes.len(), came.opened), (0, 1), "{came:?}");
    }

    #[test]
    fn a_healthy_recording_has_no_hole_whatever_is_played_and_however_often_the_sound_stops() {
        let ring = |ms: u64| if ms % 6_000 < 2_000 && ms % 40 < 20 { 0.2 } else { 0.0 };
        let clicks = |ms: u64| if ms % 128 < 4 { 0.5 } else { 0.0 };
        let yes = |ms: u64| if ms % 7_300 < 280 { 0.1 } else { 0.0 };
        let sentences = |ms: u64| if ms % 9_000 < 5_000 { talks(ms) } else { 0.0 };
        // Its gaps are at the same place of a block for a fifth of a second, and then they wander on.
        let buzzer = |ms: u64| if ms * 48 % 500 < 100 { 0.3 } else { 0.0 };
        let answers = |ms: u64| if ms % 1_800 < 280 { 0.3 } else { 0.0 };
        let shapes: [(&str, &dyn Fn(u64) -> f32); 9] = [("short answers", &answers), ("music", &|_| 0.3), ("noise at the level of nothing", &|_| 0.003_47), ("words", &talks), ("a ringing tone", &ring), ("clicks", &clicks), ("a buzzer", &buzzer), ("yes", &yes), ("sentences", &sentences)];
        let often: Vec<u64> = (1..15).map(|n| n * 3_000 + 700).collect();
        for (name, speaks) in shapes {
            for later in [-250, -100, 0, 128, 250] {
                for stops in [&[][..], &often[..]] {
                    for answers in [Some(100), Some(2_000)] {
                        let came = Mac { speaks, stops, later, answers, ..HEALTHY }.records(40);
                        assert_eq!((came.holes.len(), came.opened), (0, 0), "{name}, {later} ms, {} stops, {answers:?}: {came:?}", stops.len());
                        if came.listeners == 0 {
                            break; // Nobody was asked, so it does not matter how soon they answer.
                        }
                    }
                }
            }
            // In blocks of each length that a device was seen with.
            for (frames, later) in [1_024, 2_048, 4_096].into_iter().flat_map(|frames| [-100, 0, 128].map(|later| (frames, later))) {
                for stops in [&[][..], &often[..], &[15_700]] {
                    let came = Mac { speaks, stops, stands: 200, later, frames, ..HEALTHY }.records(40);
                    assert_eq!((came.holes.len(), came.opened), (0, 0), "{name}, {later} ms, {} stops, blocks of {frames}: {came:?}", stops.len());
                }
            }
        }
    }

    #[test]
    fn a_side_in_blocks_too_long_to_compare_is_told_nothing_about() {
        for (frames, compared) in [(512, true), (1_024, true), (2_048, true), (4_096, false)] {
            for tap in [Zeros, Piece(0, frames as usize / 2)] {
                let came = Mac { ours: &|ms, stream| if ms >= 20_000 && stream == 0 { tap } else { Whole }, stops: &[20_000], stands: 200, answers: Some(600), frames, ..HEALTHY }.records(60);
                // After a stop it is healed there as well, only not told.
                assert_eq!((came.opened, came.holes.is_empty()), (1, !compared), "{frames}, {tap:?}: {came:?}");
            }
        }
        // What went on before them is over, and what comes after them begins there: heard until the 10th second, a stop at the 12th, long
        // blocks from the 15th to the 300th, and then nothing, while they speak.
        let (ms, mut missing) = (|ms: u64| 1 + ms * MS, MissingSound::default());
        missing.new_stream();
        for now in (100..=303_000).step_by(100) {
            let heard = now.min(10_000);
            let block_ms = if (15_000..300_000).contains(&now) { 85 } else { 10 };
            let ours = Counted { first_ns: 1, last_ns: ms(now), block_ms, clear_from_ns: 1, clear_to_ns: ms(heard), clear_ms: heard, since_pieces_ms: heard, stop_ns: if now > 12_000 { ms(12_000) } else { 0 }, ..Counted::default() };
            let spoken = now.saturating_sub(300_400);
            let theirs = Counted { first_ns: ms(300_400), last_ns: ms(now), block_ms: 10, clear_ms: spoken, lasting_ms: spoken, clear_from_ns: ms(300_400), clear_to_ns: ms(now), ..Counted::default() };
            missing.look(ours, (now > 300_400).then_some(theirs));
        }
        missing.ends();
        let told: Vec<_> = missing.take().iter().map(|hole| (hole.from_ns / MS, hole.to_ns / MS)).collect();
        assert_eq!(told, [(299_900, 303_000)]);
    }

    #[test]
    fn a_hole_that_ends_by_itself_is_told_once_with_its_length() {
        for tap in [Zeros, MEASURED] {
            let came = Mac { ours: &|ms, _| if (20_000..28_500).contains(&ms) { tap } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(60);
            one_hole(&came, 20_000, 28_500, 60);
        }
        // Less than a second is not told.
        let came = Mac { ours: &|ms, _| if (20_000..20_900).contains(&ms) { MEASURED } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(60);
        assert_eq!(came.holes, []);
    }

    #[test]
    fn a_hole_is_told_once_wherever_it_ends_between_two_looks() {
        for later in (0..100).step_by(10) {
            let to = 28_500 + later;
            for speaks in [&(|_: u64| 0.3_f32) as &dyn Fn(u64) -> f32, &talks] {
                let came = Mac { speaks, ours: &|ms, _| if (20_000..to).contains(&ms) { MEASURED } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(32);
                one_hole(&came, 20_000, to, 350);
            }
        }
    }

    #[test]
    fn a_pause_after_a_hole_is_no_hole() {
        // In pieces for five seconds, whole again wherever that is between two looks, and after so long they pause.
        for (later, whole) in (0..100).step_by(10).flat_map(|later| [(later, 60), (later, 300)]) {
            let to = 25_000 + later;
            let speaks = |ms: u64| if (to + whole..to + 1_600 + whole).contains(&ms) { 0.0 } else { 0.3 };
            let came = Mac { speaks: &speaks, ours: &|ms, _| if (20_000..to).contains(&ms) { MEASURED } else { Whole }, stops: &[20_000], answers: None, ..HEALTHY }.records(32);
            one_hole(&came, 20_000, to, 60);
        }
    }

    #[test]
    fn a_hole_ends_where_the_new_stream_begins_also_when_they_pause_just_then() {
        let one = |speaks: &dyn Fn(u64) -> f32| Mac { speaks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { Zeros } else { Whole }, stops: &[20_000], answers: Some(600), ..HEALTHY }.records(40);
        let whole = one(&|_| 0.3).holes[0].1;
        for again in [whole + 1_500, whole + 9_000] {
            let came = one(&|ms| if (whole..again).contains(&ms) { 0.0 } else { 0.3 });
            one_hole(&came, 20_000, whole, 20);
        }
    }

    #[test]
    fn a_side_that_comes_back_by_itself_after_an_opening_that_did_not_help_ends_its_hole_there() {
        let came = Mac { ours: &|ms, _| if (20_000..27_000).contains(&ms) { Zeros } else { Whole }, stops: &[20_000], ..HEALTHY }.records(60);
        assert_eq!(came.opened, 1, "the next opening waits longer: {came:?}");
        one_hole(&came, 20_000, 27_000, 60);
    }

    #[test]
    fn what_they_did_not_say_before_or_after_the_stop_is_not_counted() {
        // Quiet from the 17th second on, a stop at 20 s, and they speak again at 21.5 s.
        let speaks = |ms: u64| if (17_000..21_500).contains(&ms) { 0.0 } else { 0.3 };
        let came = Mac { speaks: &speaks, ours: &|ms, _| if (20_000..26_000).contains(&ms) { Zeros } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(40);
        one_hole(&came, 21_500, 26_000, 60);
        // They begin to speak at 22 s and are heard for 0.2 s. Then the side breaks, and no stop is seen.
        let speaks = |ms: u64| if (17_000..22_000).contains(&ms) { 0.0 } else { 0.3 };
        let came = Mac { speaks: &speaks, ours: &|ms, _| if (22_200..26_000).contains(&ms) { Zeros } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(40);
        one_hole(&came, 22_200, 26_000, 30);
    }

    #[test]
    fn an_opening_that_does_not_help_makes_no_second_hole() {
        let came = Mac { ours: &|ms, stream| if ms >= 20_000 && stream < 3 { Zeros } else { Whole }, stops: &[20_000], ..HEALTHY }.records(120);
        assert_eq!(came.opened, 3, "{came:?}");
        let [(from, to, false)] = came.holes[..] else { panic!("one hole over all openings: {came:?}") };
        assert!(from.abs_diff(20_000) < 60 && (55_000..70_000).contains(&to), "after 10 and 30 seconds: {came:?}");
    }

    #[test]
    fn a_person_who_stops_speaking_inside_a_hole_ends_it() {
        // Nothing opens anew. They speak until the 26th second, and again from the 50th on.
        let came = Mac { speaks: &|ms| if (26_000..50_000).contains(&ms) { 0.0 } else { 0.3 }, ours: &|ms, _| if ms >= 20_000 { Zeros } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(56);
        assert_eq!(came.holes.len(), 2, "{came:?}");
        assert!(came.holes[0].0.abs_diff(20_000) < 60 && came.holes[0].1.abs_diff(26_000) < 60, "{came:?}");
        assert!(came.holes[1].0.abs_diff(50_000) < 60 && came.holes[1].1.abs_diff(56_000) < 60, "the end of the recording ends it: {came:?}");
    }

    #[test]
    fn a_device_that_was_away_for_long_is_not_part_of_a_hole() {
        // The stream closes at 24 s inside a hole and the next one opens so much later.
        for (away, to) in [(3_000, 27_000), (60_000, 24_000)] {
            let ms = |ms: u64| 1 + ms * MS;
            let ours = |from: u64, to: u64| Counted { first_ns: ms(from), last_ns: ms(to), clear_from_ns: ms(from), clear_to_ns: ms(to), clear_ms: to - from, since_pieces_ms: to - from, ..Counted::default() };
            let broken = Counted { last_ns: ms(24_000), stop_ns: ms(20_000), broken_from_ns: ms(20_000), broken_to_ns: ms(24_000), since_pieces_ms: 0, ..ours(10_000, 20_000) };
            let mut missing = MissingSound::default();
            missing.look(ours(10_000, 20_000), None);
            missing.look(broken, None);
            missing.new_stream();
            missing.look(ours(24_000 + away, 24_300 + away), None);
            assert_eq!(missing.take(), [Hole { from_ns: ms(20_000), to_ns: ms(to), in_pieces: true, maybe: false }], "{away}");
        }
    }

    #[test]
    fn a_recording_keeps_its_own_holes_and_of_very_many_the_longest() {
        let hole = |from_ms: u64, ms: u64| Missing { from_ms, to_ms: from_ms + ms, maybe: false };
        keep("missing-a", hole(5_000, 1_000));
        keep("missing-b", hole(9_000, 8_000));
        (1..=MOST as u64).for_each(|n| keep("missing-a", hole(n * 10_000, 2_000)));
        assert_eq!((of("missing-a").len(), of("missing-a")[0], of("missing-b"), of("missing-c")), (MOST, hole(10_000, 2_000), vec![hole(9_000, 8_000)], Vec::new()));
        // More is known about a place that was told already: one mark, not two. One that only touches it stays.
        keep("missing-b", hole(8_000, 10_000));
        keep("missing-b", hole(17_000, 3_000));
        assert_eq!(of("missing-b"), [hole(8_000, 10_000), hole(17_000, 3_000)]);
    }

    #[test]
    fn a_mark_that_is_not_sure_of_its_length_is_never_told_too_short() {
        let told = |ms: u64| [false, true].map(|maybe| Missing { from_ms: 7_000, to_ms: 7_000 + ms, maybe }.seconds());
        assert_eq!([1_000, 1_499, 2_000, 2_001, 8_400].map(told), [[1, 2], [1, 2], [2, 2], [2, 3], [8, 9]]);
        let all = bookmarked(Vec::new(), &[Missing { from_ms: 5_000, to_ms: 6_200, maybe: true }], "en");
        assert_eq!(all[0].note.as_deref(), Some("The computer’s sound may be missing for up to 2 seconds"));
    }

    #[test]
    fn a_hole_is_a_bookmark_with_its_length_and_never_takes_the_place_of_one_of_the_person() {
        let mark = |at_ms: u64| MarkerDto { at_ms, tag: Some("Budget".into()), note: None };
        let holes = [Missing { from_ms: 5_000, to_ms: 13_400, maybe: false }, Missing { from_ms: 90_000, to_ms: 91_499, maybe: false }];
        let all = bookmarked(vec![mark(1_000), mark(20_000)], &holes, "en");
        let (eight, one) = ("The computer’s sound was missing for 8 seconds", "The computer’s sound was missing for 1 second");
        assert_eq!(all.iter().map(|m| (m.at_ms, m.note.as_deref())).collect::<Vec<_>>(), [(1_000, None), (5_000, Some(eight)), (20_000, None), (90_000, Some(one))]);
        assert_eq!(all[1].tag.as_deref(), Some("Sound missing"));
        assert_eq!(bookmarked(vec![mark(1_000)], &[], "en"), [mark(1_000)]);
        let many: Vec<_> = (0..MAX_MARKERS as u64 - 1).map(mark).collect();
        let all = bookmarked(many.clone(), &holes, "en");
        assert_eq!((all.len(), all.iter().filter(|m| m.note.is_none()).count()), (MAX_MARKERS, many.len()));
    }

    #[test]
    fn a_bookmark_says_what_the_call_window_says_in_its_three_languages() {
        let words: serde_json::Value = serde_json::from_str(include_str!("../../../../tokens/words/call.json")).unwrap();
        for (language, texts) in SAID {
            assert_eq!(["missing.mark", "missing.soundOne", "missing.sound", "missing.maybe"].map(|key| words["words"][key][language].as_str().unwrap()), texts, "{language}");
            assert!(texts[0].chars().count() <= MAX_TAG_CHARS && texts[2..].iter().all(|text| text.chars().count() + 8 <= MAX_NOTE_CHARS));
            // One that may be missing is told a second too long, never too short, and never as one second.
            for (ms, maybe, text, n) in [(12_000, false, texts[2], "12"), (12_400, false, texts[2], "12"), (12_400, true, texts[3], "13"), (1_000, true, texts[3], "2"), (1_400, false, texts[1], "")] {
                let said = bookmarked(Vec::new(), &[Missing { from_ms: 0, to_ms: ms, maybe }], language)[0].note.clone();
                assert_eq!(said, Some(text.replace("{n}", n)));
            }
        }
        let hole = [Missing { from_ms: 0, to_ms: 2_000, maybe: false }];
        assert_eq!(bookmarked(Vec::new(), &hole, "fr"), bookmarked(Vec::new(), &hole, "en"));
    }

    #[test]
    fn two_holes_one_after_the_other_are_two() {
        let tap = |ms: u64, _| if (20_000..22_000).contains(&ms) || (24_000..27_000).contains(&ms) { MEASURED } else { Whole };
        let came = Mac { ours: &tap, stops: &[20_000, 24_000], mends: false, ..HEALTHY }.records(40);
        assert_eq!(came.holes.len(), 2, "{came:?}");
        assert!(came.holes[0].1.abs_diff(22_000) < 60 && came.holes[1].0.abs_diff(24_000) < 60, "{came:?}");
    }

    #[test]
    fn without_an_answer_only_pieces_are_known() {
        let broken = |tap| Mac { ours: Box::leak(Box::new(move |ms: u64, _| if ms >= 20_000 { tap } else { Whole })), stops: &[20_000], answers: None, ..HEALTHY }.records(40);
        assert_eq!(broken(Zeros).holes, [], "nobody can say that somebody spoke");
        one_hole(&broken(MEASURED), 20_000, 40_000, 60);
    }

    /// So many seconds of a Mac where every tap, the listener's too, comes in pieces a while after it opened, without a stop:
    /// `whole(number)` is how long that one stays whole, in ms.
    fn breaks_by_itself(seconds: u64, whole: impl Fn(u64) -> u64) -> Came {
        let of = |begins: &RefCell<HashMap<u64, u64>>, ms: u64, number: u64| {
            let from = *begins.borrow_mut().entry(number).or_insert(ms);
            if ms > from + whole(number) { MEASURED } else { Whole }
        };
        let (ours, theirs) = (RefCell::default(), RefCell::default());
        Mac { speaks: &talks, ours: &|ms, stream| of(&ours, ms, stream as u64), theirs: &|ms, number| of(&theirs, ms, number), ..HEALTHY }.records(seconds)
    }

    #[test]
    fn a_side_that_breaks_soon_after_each_opening_is_opened_ever_more_seldom_and_told_all_the_same() {
        for whole in [1_000, 2_000, 5_000] {
            let came = breaks_by_itself(300, |_| whole);
            let apart: Vec<u64> = came.anew.windows(2).map(|two| two[1] - two[0]).collect();
            // The next one is as quick as ever; a listener that broke by then makes room for another one after three seconds.
            assert!(apart[0] <= 6_500, "{whole}: {came:?}");
            assert!((10_000..20_000).contains(&apart[1]) && apart[2..].iter().all(|apart| *apart >= 30_000), "{whole}: {apart:?}");
            assert!(came.listeners <= 30, "{whole}: {} listeners in five minutes", came.listeners);
            // And nothing of what is lost stays untold, but holes of less than a second. The last stream may not have broken yet.
            let told: u64 = came.holes.iter().map(|(from, to, _)| to - from).sum();
            let last = (300_000 - came.anew[came.opened - 1]).min(whole + 100);
            let lost = 300_000 - came.opened as u64 * (whole + 100) - last;
            assert!(told.abs_diff(lost) < 3_000, "{whole}: {told} of {lost} ms are told");
        }
    }

    #[test]
    fn a_side_that_held_for_a_minute_is_opened_anew_as_quickly_as_the_first_time() {
        // Four that hold for a second, one that holds, and more.
        let came = breaks_by_itself(180, |number| if number == 4 { 70_000 } else { 1_000 });
        let held = came.anew.windows(2).position(|two| two[1] - two[0] >= 70_000).unwrap();
        assert!(held == 3 && came.anew[3] - came.anew[2] >= 30_000, "{came:?}");
        assert!(came.anew[4] - came.anew[3] < 71_500 && came.anew[5] - came.anew[4] <= 6_500, "{came:?}");
    }

    #[test]
    fn pieces_and_whole_moments_in_turn_do_not_ask_for_a_listener_each_time() {
        let came = Mac { speaks: &talks, ours: &|ms, _| if ms % 1_300 < 600 { MEASURED } else { Whole }, ..HEALTHY }.records(300);
        assert!(came.listeners <= 25, "{} in five minutes", came.listeners);
        // Almost half of the talk is damaged, and a new stream heals it.
        let came = Mac { speaks: &talks, ours: &|ms, stream| if stream == 0 && ms >= 20_000 && ms % 1_300 < 600 { MEASURED } else { Whole }, ..HEALTHY }.records(60);
        assert!(came.opened == 1 && came.anew[0] < 23_000, "{came:?}");
    }

    #[test]
    fn the_listener_stays_until_the_side_was_whole_for_half_a_minute() {
        // Of their talk about seven tenths are clear sound: half a minute of that is 42 seconds.
        for (again, listeners) in [(5_000, 1), (28_000, 1), (40_000, 1), (44_000, 2), (60_000, 2)] {
            let tap = |ms: u64, _| if [20_000, 20_000 + again].iter().any(|from| (*from..from + 200).contains(&ms)) { MEASURED } else { Whole };
            let came = Mac { speaks: &talks, ours: &tap, ..HEALTHY }.records(100);
            assert_eq!((came.listeners, came.opened), (listeners, 0), "again after {again} ms");
        }
        // One that comes in pieces itself makes room for another one ever more seldom, whole moments or not.
        let both = |ms: u64| if ms % 1_300 < 600 { MEASURED } else { Whole };
        let came = Mac { speaks: &talks, ours: &|ms, _| both(ms), theirs: &|ms, _| both(ms), ..HEALTHY }.records(300);
        assert!(came.opened == 0 && (8..=14).contains(&came.listeners), "{came:?}");
    }

    #[test]
    fn a_side_that_turns_to_nothing_before_the_listener_answers_is_opened_anew_and_told() {
        // Half a second in pieces, whole for a second and a half, then nothing at all. The listener needs three seconds and more.
        for (answers, opens) in [(300, 22_000..23_000), (2_700, 22_000..24_500), (3_200, 23_000..25_000), (6_000, 25_000..28_000), (9_500, 29_000..31_500)] {
            let ours = |ms: u64, stream: usize| if stream > 0 { Whole } else if (20_000..20_500).contains(&ms) { MEASURED } else if ms < 22_000 { Whole } else { Zeros };
            let came = Mac { ours: &ours, answers: Some(answers), ..HEALTHY }.records(106);
            assert!(came.opened == 1 && opens.contains(&came.anew[0]), "{answers}: {came:?}");
            if answers == 300 {
                assert!(came.holes.is_empty() && came.anew[0] + 100 < 23_000, "back in less than a second: {came:?}");
                continue;
            }
            one_hole(&came, 22_000, came.anew[0] + 100, 60);
            assert_eq!(came.maybe, [true], "nobody listened as it began: {answers}: {came:?}");
        }
        // Pieces every eight seconds, too few for an opening, and from the 32nd second on nothing.
        let ours = |ms: u64, stream: usize| if stream > 0 { Whole } else if ms >= 32_000 { Zeros } else if ms >= 16_000 && ms % 8_000 < 200 { MEASURED } else { Whole };
        for answers in [300, 3_200] {
            let came = Mac { ours: &ours, answers: Some(answers), ..HEALTHY }.records(120);
            assert!(came.opened == 1 && (32_000..33_000).contains(&came.anew[0]), "{answers}: {came:?}");
        }
    }

    #[test]
    fn what_is_missing_after_a_stop_is_told_however_long_the_sound_stood_still() {
        // As measured on macOS 26 (real-51): the sound stood still for so long, and the second tap answered 0.6 s later.
        for stands in [123, 211, 468, 1_500, 2_500, 4_073, 8_000] {
            let came = Mac { ours: &|ms, stream| if ms >= 20_000 && stream == 0 { Zeros } else { Whole }, stops: &[20_000], stands, answers: Some(500), ..HEALTHY }.records(60);
            let again = 20_000 + stands;
            assert!(came.opened == 1 && (again + 900..again + 1_500).contains(&came.anew[0]), "{stands}: {came:?}");
            // They may have paused in a longer one: nobody knows.
            one_hole(&came, 20_000, came.anew[0] + 100, 60);
            assert_eq!(came.maybe, [stands >= 1_500], "{stands}: {came:?}");
        }
    }

    #[test]
    fn a_quiet_that_a_listener_heard_is_never_told_as_missing() {
        // They are quiet for five minutes. A stop that breaks nothing, and later one that does.
        let quiet = |ms: u64| if (20_000..320_000).contains(&ms) { 0.0 } else { 0.3 };
        for (first, second) in [(30_000, 310_000), (30_000, 319_800), (200_000, 230_000)] {
            let came = Mac { speaks: &quiet, ours: &|ms, stream| if ms >= second && stream == 0 { Zeros } else { Whole }, stops: &[first, second], ..HEALTHY }.records(340);
            assert!(came.opened == 1 && came.anew[0] < 321_500, "{came:?}");
            assert!(came.holes.iter().all(|(from, to, _)| *from >= 319_700 && *to < 321_700), "{first}, {second}: {came:?}");
        }
        // The hole before the quiet keeps its own length, also when the sound stands still for four seconds in the quiet.
        let quiet = |ms: u64| if (26_000..330_000).contains(&ms) { 0.0 } else { 0.3 };
        for stands in [40, 4_000] {
            let came = Mac { speaks: &quiet, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { Zeros } else { Whole }, stops: &[20_000, 310_000], stands, answers: Some(600), ..HEALTHY }.records(340);
            assert!(came.opened == 1 && came.anew[0] <= 25_500, "{came:?}");
            one_hole(&came, 20_000, came.anew[0] + 100, 60);
        }
    }

    #[test]
    fn words_that_may_be_lost_before_a_listener_for_zeros_came_are_told_only_when_the_tap_is_proven_broken() {
        // The tap breaks without any jump while they speak. They speak for 13 s more and are silent when the listener comes, 15 s
        // after the zeros began. Their next word proves the break: what they said before the listener came may be missing.
        for (from, to) in [(61_000, 74_000), (65_000, 68_000)] {
            let speaks = |ms| if ms < 60_000 || (from..to).contains(&ms) || ms >= 130_000 { talks(ms) } else { 0.0 };
            let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 60_000 && stream == 0 { Zeros } else { Whole }, ..HEALTHY }.records(190);
            assert!(came.opened == 1 && came.anew[0] < 131_000 && came.maybe == [true], "{from} to {to}: {came:?}");
            one_hole(&came, 60_000, 75_300, 500);
        }
        // They only pause. The listener hears them come back, and the recording has them too: nothing is told, however long it goes on.
        let speaks = |ms| if (60_000..130_000).contains(&ms) || (200_000..290_000).contains(&ms) { 0.0 } else { talks(ms) };
        let came = Mac { speaks: &speaks, ..HEALTHY }.records(400);
        assert_eq!((came.opened, &came.holes[..]), (0, &[][..]), "{came:?}");
        assert!(came.listeners >= 2, "each pause had its listener: {came:?}");
        // A stop in the same quiet is the moment of what breaks then: the time before the listener came is not told with it.
        let speaks = |ms| if (60_000..130_000).contains(&ms) { 0.0 } else { talks(ms) };
        let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 100_000 && stream == 0 { Zeros } else { Whole }, stops: &[100_000], ..HEALTHY }.records(190);
        assert!(came.opened == 1 && came.anew[0] < 131_500 && came.holes.iter().all(|(from, ..)| *from >= 129_700), "{came:?}");
        // The same wherever their last word ends, also in the middle of a block: the torn end of a word is no sign. And so for the
        // quiet with two stops of `a_quiet_that_a_listener_heard_is_never_told_as_missing`.
        for longer in [1_u64, 3, 5, 8, 10, 12, 20, 50, 99, 101, 105, 108] {
            let speaks = move |ms: u64| if (60_000 + longer..130_000).contains(&ms) { 0.0 } else { 0.3 };
            let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 100_000 && stream == 0 { Zeros } else { Whole }, stops: &[100_000], ..HEALTHY }.records(190);
            assert!(came.opened == 1 && came.holes.iter().all(|(from, ..)| *from >= 129_700), "{longer} ms longer: {came:?}");
            let quiet = move |ms: u64| if (20_000 + longer..320_000).contains(&ms) { 0.0 } else { 0.3 };
            let came = Mac { speaks: &quiet, ours: &|ms, stream| if ms >= 230_000 && stream == 0 { Zeros } else { Whole }, stops: &[200_000, 230_000], ..HEALTHY }.records(340);
            assert!(came.opened == 1 && came.holes.iter().all(|(from, to, _)| *from >= 319_700 && *to < 321_700), "{longer} ms longer: {came:?}");
        }
        // A noise that nobody hears goes on for five minutes after their last word, as a call app makes it, and only then nothing
        // but zeros come. The tap brought that noise: only the time since it ended may be missing.
        let speaks = |ms| if !(60_000..500_000).contains(&ms) { talks(ms) } else if ms < 360_000 { 0.001 } else { 0.0 };
        let came = Mac { speaks: &speaks, ours: &|ms, stream| if ms >= 400_000 && stream == 0 { Zeros } else { Whole }, ..HEALTHY }.records(560);
        assert!(came.opened == 1 && came.anew[0] < 501_000 && came.maybe == [true], "{came:?}");
        one_hole(&came, 360_000, 375_300, 500);
    }

    #[test]
    fn a_new_stream_that_opens_in_a_quiet_says_nothing_about_the_time_before_it() {
        // Heard until the 20th second, another device from the 100th on, whose tap is broken. They speak again after five minutes.
        let (ms, mut missing, mut told) = (|ms: u64| 1 + ms * MS, MissingSound::default(), Vec::new());
        missing.new_stream();
        for now in (100..=330_000).step_by(100) {
            let ours = if now < 100_000 {
                Counted { first_ns: 1, last_ns: ms(now), clear_from_ns: 1, clear_to_ns: ms(now.min(20_000)), clear_ms: now.min(20_000), since_pieces_ms: now.min(20_000), ..Counted::default() }
            } else {
                Counted { first_ns: ms(100_000), last_ns: ms(now), ..Counted::default() }
            };
            if now == 100_000 {
                missing.new_stream();
            }
            let spoken = now.saturating_sub(320_000);
            let theirs = Counted { first_ns: ms(101_500), last_ns: ms(now), clear_ms: spoken, lasting_ms: spoken, clear_from_ns: ms(320_000), clear_to_ns: ms(now), ..Counted::default() };
            let theirs = if spoken == 0 { Counted { clear_from_ns: 0, clear_to_ns: 0, ..theirs } } else { theirs };
            missing.look(ours, (now >= 101_500).then_some(theirs));
            told.extend(missing.take());
        }
        missing.ends();
        told.extend(missing.take());
        let told: Vec<_> = told.iter().map(|hole| (hole.from_ns / MS, hole.to_ns / MS, hole.maybe)).collect();
        assert_eq!(told, [(100_000, 101_500, true), (320_000, 330_000, false)]);
    }

    #[test]
    fn a_side_that_dies_in_a_quiet_is_opened_anew_within_a_second_of_their_next_word() {
        // Some pieces, and they are quiet from the 24th second to the 52nd, or for ten minutes. The tap dies in between.
        for (dies, again) in [(45_000, 52_000), (30_000, 52_000), (300_000, 624_000)] {
            let ours = |ms: u64, stream: usize| if stream > 0 { Whole } else if (20_000..20_500).contains(&ms) { MEASURED } else if ms < dies { Whole } else { Zeros };
            let came = Mac { speaks: &|ms| if (24_000..again).contains(&ms) { 0.0 } else { 0.3 }, ours: &ours, ..HEALTHY }.records(again / 1_000 + 30);
            assert!(came.opened == 1 && (again..again + 900).contains(&came.anew[0]) && came.listeners == 1 && came.holes.is_empty(), "{came:?}");
        }
    }

    #[test]
    fn with_no_listener_left_a_hole_is_told_from_the_first_pieces_to_the_opening() {
        // Both taps come in pieces every four seconds, until no listener is left. Then the recording breaks: pieces, and nothing.
        let bad = |ms: u64| (20_000..60_000).contains(&ms) && ms % 4_000 < 300;
        for pieces in [500, 3_000] {
            let ours = |ms: u64, stream: usize| if stream > 0 { Whole } else if bad(ms) || (63_000..63_000 + pieces).contains(&ms) { MEASURED } else if ms < 63_000 { Whole } else { Zeros };
            let came = Mac { ours: &ours, theirs: &|ms, _| if bad(ms) { MEASURED } else { Whole }, answers: Some(3_200), ..HEALTHY }.records(140);
            assert_eq!(came.opened, 1, "{came:?}");
            one_hole(&came, 63_000, came.anew[0] + 100, 60);
            assert_eq!(came.maybe, [came.anew[0] > 66_000], "{came:?}");
        }
    }

    #[test]
    fn a_listener_that_goes_bad_beside_a_whole_side_is_not_the_one_for_the_next_pieces() {
        // Half a second in pieces brings the listener. Five seconds later it goes bad, and then the recording breaks for good.
        let ours = |ms: u64, stream: usize| if stream == 0 && ((20_000..20_500).contains(&ms) || ms >= 40_000) { MEASURED } else { Whole };
        for (theirs, alone) in [(Zeros, Some(25_000)), (Zeros, None), (MEASURED, None), (Whole, Some(25_000))] {
            let came = Mac { speaks: &talks, ours: &ours, theirs: &|ms, number| if number == 1 && ms >= 25_000 { theirs } else { Whole }, alone, ..HEALTHY }.records(60);
            assert!(came.opened == 1 && (40_000..42_000).contains(&came.anew[0]) && came.listeners == 2, "{theirs:?}, {alone:?}: {came:?}");
        }
        // Many listeners in pieces while the recording is too, and the last of them still is when the recording is whole again.
        let ours = |ms: u64, stream: usize| if stream == 0 && ((20_000..35_000).contains(&ms) || ms >= 40_000) { MEASURED } else { Whole };
        let came = Mac { speaks: &talks, ours: &ours, theirs: &|ms, _| if ms < 38_000 { MEASURED } else { Whole }, ..HEALTHY }.records(70);
        assert!(came.opened == 1 && (40_000..42_000).contains(&came.anew[0]), "{came:?}");
    }

    #[test]
    fn a_stop_is_answered_at_once_whatever_came_before_it() {
        // Some pieces again and again, too few for an opening, then a stop that breaks the side for good.
        for stop in [40_000, 50_000, 60_000] {
            let tap = |ms: u64, stream: usize| if stream == 0 && (ms >= stop || ms % 1_300 < 200) { MEASURED } else { Whole };
            let came = Mac { speaks: &talks, ours: &tap, stops: &[stop], ..HEALTHY }.records(90);
            assert!(came.opened == 1 && (stop..stop + 2_000).contains(&came.anew[0]), "{came:?}");
        }
    }

    #[test]
    fn pieces_that_turn_to_nothing_are_told_whole_also_when_they_came_and_went_before() {
        // Without a stop: some pieces every few seconds, and then so many ms of them that turn to nothing at all.
        for every in [1_300, 4_000, 20_000] {
            for pieces in [500, 3_000] {
                let tap = |ms: u64, stream: usize| match ms {
                    _ if stream > 0 => Whole,
                    20_000..60_000 if ms % every < 300 => MEASURED,
                    0..60_000 => Whole,
                    _ if ms < 60_000 + pieces => MEASURED,
                    _ => Zeros,
                };
                let came = Mac { speaks: &talks, ours: &tap, ..HEALTHY }.records(90);
                let last = came.anew.last().copied().unwrap_or(90_000);
                assert!(last < 62_000, "every {every}, {pieces}: {came:?}");
            }
        }
        // And when no opening helps, the mark is as long as the loss.
        let tap = |ms: u64, _| if ms < 20_000 || ms < 60_000 && ms % 4_000 >= 300 { Whole } else if ms < 63_000 { MEASURED } else { Zeros };
        let came = Mac { speaks: &talks, ours: &tap, mends: false, ..HEALTHY }.records(90);
        assert!(came.holes.last().is_some_and(|(from, to, _)| from.abs_diff(60_000) < 200 && *to > 89_000), "{came:?}");
    }

    #[test]
    fn a_side_that_breaks_by_itself_after_some_stops_is_opened_as_quickly_as_after_one() {
        for every in [10_000, 40_000] {
            let again = |stops: u64| {
                let stops: Vec<u64> = (1..=stops).map(|n| n * every).collect();
                let begins: RefCell<HashMap<usize, u64>> = RefCell::default();
                // Each stop breaks it, and the last new stream breaks by itself after a second.
                let tap = |ms: u64, stream: usize| {
                    let from = *begins.borrow_mut().entry(stream).or_insert(ms);
                    if stops.get(stream).map_or(stream == stops.len() && ms > from + 1_000, |stop| ms >= *stop) { MEASURED } else { Whole }
                };
                let came = Mac { speaks: &talks, ours: &tap, stops: &stops, ..HEALTHY }.records(every * stops.len() as u64 / 1_000 + 60);
                assert_eq!(came.opened, stops.len() + 1, "{came:?}");
                came.anew[stops.len()] - stops[stops.len() - 1]
            };
            let one = again(1);
            assert!(one < 5_500 && [3, 5, 6].iter().all(|stops| again(*stops).abs_diff(one) <= 200), "every {every}: {one}, {:?}", [3, 5, 6].map(again));
        }
    }

    #[test]
    fn a_hole_every_fifteen_seconds_has_one_mark_each_time() {
        let tap = |ms: u64, stream: usize| if ms >= 15_000 && ms % 15_000 < 10_000 && stream < (ms / 15_000) as usize { Zeros } else { Whole };
        let stops: Vec<u64> = (1..80).map(|n| n * 15_000).collect();
        let came = Mac { speaks: &talks, ours: &tap, stops: &stops, answers: Some(500), ..HEALTHY }.records(1_200);
        assert_eq!((came.holes.len(), came.opened), (79, 79));
        assert!(came.holes.iter().all(|(from, to, _)| from % 15_000 < 100 && to - from < 2_500), "{:?}", &came.holes[..5]);
    }
}
