//! The sound of one call: the last 90 seconds of each side, in memory only.
//!
//! The shared crate `madad-sound` keeps the packets, forgets the old ones and cuts clips. It has no clock, so this gives
//! it one: a piece is gone 90 seconds after it came, also when nothing comes any more (a muted side, a lost connection,
//! a paused recording whose own clock stands still).
//!
//! It also tells a piece that got lost from a side that was only quiet: some computers send nothing while nothing is
//! played, and in the ring both are the same hole ([`Timing`]).

use std::panic::{AssertUnwindSafe, catch_unwind};
use std::time::Duration;

use madad_sound::{Clip, KEEP_MS, Message, NoClip, PACKET_MS, Ring, Side};
use tokio::time::Instant;

use super::limits::{Full, Hold, Meter};
use super::pause::EDGE_MS;

/// A hole shorter than this is a piece that got lost.
const LOST_MS: u64 = 1_000;
/// Sound that comes so much later than the soonest of its call waited somewhere, and pieces may be lost there: a queue was
/// full, or the connection was away.
const LATE_MS: i64 = 1_000;
/// Two clocks can run apart by one part in so many.
const DRIFT: i64 = 5_000;
/// While a side is quiet for a second a second goes by. When the sound behind a hole comes so much sooner than that, it waited
/// somewhere together with the sound before it, and more may have waited there and got lost.
const SOONER_MS: u64 = 500;
/// Sound that is faster than the news that it goes on began at most so long before the place of that news: it is in time
/// ([`LATE_MS`]), and the soonest sound of a slow line is later than that by a little.
const BEFORE_NEWS_MS: u64 = 1_500;
/// The other side is so far behind the end of a line: then the connection is in time, and this side only has no more sound.
const OTHER_SIDE_MS: u64 = 500;

/// What cuts a clip out of the ring: [`cut`], or something that breaks in a test.
pub(super) type Cutter = fn(&Ring, Span, &Known) -> Result<Clip, NoClip>;

/// What the call knows about the sound that is not in the ring.
#[derive(Debug, Default)]
pub(super) struct Known {
    /// All sound before this place is gone.
    gone_ms: u64,
    /// Where this side of the line was quiet and sent nothing.
    quiet: Vec<Quiet>,
    /// The sound of the other side is far past the end of the line, so this side has no more of it. Nothing else says that: no
    /// pause, no end and no silence, because the last piece may still wait in the app, or the app may have thrown it away.
    is_past: bool,
}

/// A hole in the sound of a side that was quiet there. `None`: nobody knows where the quiet began, only that it was there before
/// the sound behind it. A line that ends where such a hole begins may have lost its last word.
type Quiet = (Option<u64>, u64);

/// Tells a side that was quiet from a piece that got lost, by when the sound came. While a side is quiet, time goes on as fast
/// as the recording: the sound before and behind the hole is in time. When it is lost the hole is short, or the sound on
/// one end of it is late. In doubt it is lost.
#[derive(Default)]
struct Timing {
    /// From where on the sound is measured, and when that was: the start of the first piece, or the end of the last one that the
    /// call did not take.
    first: Option<(Instant, u64)>,
    /// How many milliseconds the soonest piece came behind its place, and when that was. Both count from the first piece.
    soonest: Option<(i64, i64)>,
    /// The newest sound of me and of them.
    last: [Option<Last>; 2],
}

/// The newest sound of a side.
#[derive(Clone, Copy)]
struct Last {
    came: Instant,
    /// Since when nothing of it is missing and none of it waited anywhere.
    whole_since_ms: u64,
    end_ms: u64,
    /// How many milliseconds it came behind its place, as in [`Timing::soonest`].
    behind_ms: i64,
    in_time: bool,
}

impl Timing {
    /// A piece came. The hole before it, when its side was quiet there.
    fn came(&mut self, side: Side, (start_ms, end_ms): (u64, u64), now: Instant) -> Option<Quiet> {
        let (began, first_ms) = *self.first.get_or_insert((now, start_ms));
        let since = i64::try_from(now.saturating_duration_since(began).as_millis()).unwrap_or(i64::MAX);
        let behind = since.saturating_sub_unsigned(end_ms);
        let soonest = self.soonest.map(|(behind, at)| behind + (since - at) / DRIFT);
        let in_time = soonest.is_none_or(|soonest| behind - soonest <= LATE_MS);
        if soonest.is_none_or(|soonest| behind <= soonest) {
            self.soonest = Some((behind, since));
        }
        let before = self.last[side as usize];
        let whole = before.filter(|before| before.end_ms == start_ms);
        let whole_since_ms = whole.map_or(start_ms, |before| before.whole_since_ms);
        self.last[side as usize] = Some(Last {
            came: now,
            whole_since_ms: if in_time { whole_since_ms } else { end_ms },
            end_ms,
            behind_ms: behind,
            in_time,
        });
        // A side that has sent nothing yet was quiet before its first sound, since the other one began. But the other one may have
        // waited in the app while the last sound of this side went over the connection before and got lost.
        let (from_ms, was_in_time, came) =
            before.map_or((first_ms, true, began), |before| (before.end_ms, before.in_time, before.came));
        let hole_ms = start_ms.saturating_sub(from_ms);
        let is_as_long = now.saturating_duration_since(came) + Duration::from_millis(SOONER_MS)
            >= Duration::from_millis(hole_ms);
        let is_quiet = was_in_time && in_time && is_as_long && hole_ms >= LOST_MS;
        is_quiet.then_some((before.map(|before| before.end_ms), start_ms))
    }

    /// The other side is far past a line of this one that ends at `to_ms`: the sound of both came over this connection, and that of
    /// the other one is whole and in time from well before that place to well behind it. When this side always comes later than the
    /// other one, that is so much further away.
    fn is_past(&self, side: Side, to_ms: u64) -> bool {
        let other = match side {
            Side::Me => Side::Them,
            Side::Them => Side::Me,
        };
        let (Some(own), Some(other)) = (&self.last[side as usize], &self.last[other as usize]) else {
            return false;
        };
        let later_ms = u64::try_from(own.behind_ms.saturating_sub(other.behind_ms)).unwrap_or(0);
        own.in_time
            && other.in_time
            && other.whole_since_ms <= to_ms.saturating_sub(OTHER_SIDE_MS)
            && other.end_ms >= to_ms.saturating_add(OTHER_SIDE_MS).saturating_add(later_ms)
    }
}

/// The sound of one call. It has one owner, the call, and there is no other way to it.
///
/// It cannot be printed, saved or copied. The first line of each block compiles for text, the second must not for sound:
///
/// ```
/// fn print<T: std::fmt::Debug>() {}
/// print::<String>();
/// ```
/// ```compile_fail,E0277
/// fn print<T: std::fmt::Debug>() {}
/// print::<assist_relay::hearing::ring::CallSound>();
/// ```
/// ```
/// fn save<T: serde::Serialize>() {}
/// save::<String>();
/// ```
/// ```compile_fail,E0277
/// fn save<T: serde::Serialize>() {}
/// save::<assist_relay::hearing::ring::CallSound>();
/// ```
/// ```compile_fail,E0277
/// fn copy<T: Clone>() {}
/// copy::<assist_relay::hearing::ring::CallSound>();
/// ```
#[allow(missing_debug_implementations, reason = "sound is never printed")]
pub struct CallSound {
    ring: Ring,
    cutter: Cutter,
    held: Hold,
    /// When the newest piece came, and where it ends on the recording clock.
    newest: Option<(Instant, u64)>,
    /// Up to where the sound of me and of them has come.
    until_ms: [u64; 2],
    /// All sound before this place is gone.
    gone_ms: u64,
    timing: Timing,
    /// Where a side was quiet in the sound that is kept.
    quiet: Vec<(Side, Quiet)>,
}

/// Why a piece was not kept.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum NotKept {
    /// Too old, or this place has its sound already.
    Place,
    /// It does not fit into the memory of this call, or of all calls.
    Full(Full),
}

/// Which sound a clip holds: a line of one side with some sound around it, or as much of that as there is.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) struct Span {
    pub side: Side,
    pub from_ms: u64,
    pub to_ms: u64,
    pub before_ms: u64,
    pub after_ms: u64,
}

impl CallSound {
    pub(super) fn new(meter: &std::sync::Arc<Meter>, cutter: Cutter) -> Self {
        CallSound {
            ring: Ring::new(),
            cutter,
            held: Hold::none(meter),
            newest: None,
            until_ms: [0; 2],
            gone_ms: 0,
            timing: Timing::default(),
            quiet: Vec::new(),
        }
    }

    /// Keeps a piece that is `bytes` long.
    pub(super) fn push(
        &mut self,
        piece: Message,
        bytes: usize,
        now: Instant,
    ) -> Result<(), NotKept> {
        self.held.grow(bytes).map_err(NotKept::Full)?;
        let (side, start_ms, end_ms) = (piece.side(), piece.start_ms(), piece.end_ms());
        if self.ring.push(piece).is_err() {
            self.held.shrink_to(self.ring.bytes());
            return Err(NotKept::Place);
        }
        if self.newest.is_none_or(|(_, newest_ms)| newest_ms < end_ms) {
            self.newest = Some((now, end_ms));
        }
        let until_ms = &mut self.until_ms[side as usize];
        *until_ms = end_ms.max(*until_ms);
        if let Some(quiet) = self.timing.came(side, (start_ms, end_ms), now) {
            self.quiet.retain(|(_, (_, to_ms))| to_ms.saturating_add(KEEP_MS) >= end_ms);
            self.quiet.push((side, quiet));
        }
        Ok(())
    }

    /// Up to where the sound of a side has come.
    pub(super) fn until_ms(&self, side: Side) -> u64 {
        self.until_ms[side as usize]
    }

    /// Forgets what is older than 90 seconds at `now`.
    pub(super) fn age(&mut self, now: Instant) {
        let Some((came, end_ms)) = self.newest else {
            return;
        };
        let since =
            u64::try_from(now.saturating_duration_since(came).as_millis()).unwrap_or(u64::MAX);
        self.ring.tick(end_ms.saturating_add(since));
        let left = self.ring.bytes();
        self.held.shrink_to(left);
        if left == 0 {
            // A recording that stood still goes on where it stopped: a new ring does not take that for old.
            self.drop_all();
        }
    }

    /// Forgets all of it now.
    pub(super) fn clear(&mut self) {
        self.drop_all();
        self.starts_anew();
    }

    /// Sound may have got lost here whose place nobody can tell by the time: with a connection that died, in a pause, or because
    /// the call did not take it. What comes next is not measured by what was before, and a hole between the two counts as lost.
    pub(super) fn starts_anew(&mut self) {
        self.timing = Timing::default();
    }

    /// The app says that its sound stopped or goes on, and the recording is at this place. It throws sound away while it stands. Was
    /// newer sound here before this news, then a hole that ends there only looked quiet.
    pub(super) fn stops_or_goes_on(&mut self, at_ms: u64) {
        self.quiet.retain(|(_, (_, to_ms))| to_ms.saturating_add(BEFORE_NEWS_MS) < at_ms);
    }

    /// The call does not take this piece. A side that is quiet from here on is quiet again.
    pub(super) fn misses(&mut self, piece: &Message, now: Instant) {
        self.starts_anew();
        self.timing.first = Some((now, piece.end_ms()));
    }

    fn drop_all(&mut self) {
        self.ring = Ring::new();
        self.held.shrink_to(0);
        if let Some((_, end_ms)) = self.newest.take() {
            self.gone_ms = self.gone_ms.max(end_ms);
        }
    }

    /// Cuts a clip on a thread of its own, because it decodes. The ring goes there and comes back; nothing else of the
    /// call happens meanwhile, so a call cuts one clip at a time. `None`: the cut broke, and only this clip is lost.
    pub(super) async fn cut(&mut self, span: Span, now: Instant) -> Option<Result<Clip, NoClip>> {
        self.age(now);
        let quiet = self.quiet.iter().filter(|(side, _)| *side == span.side);
        let known = Known {
            gone_ms: self.gone_ms,
            quiet: quiet.map(|(_, quiet)| *quiet).collect(),
            is_past: self.timing.is_past(span.side, span.to_ms),
        };
        let cutter = self.cutter;
        let ring = std::mem::take(&mut self.ring);
        let cut = tokio::task::spawn_blocking(move || {
            // The ring is only read, so it is whole whatever happens to the clip.
            let clip = catch_unwind(AssertUnwindSafe(|| cutter(&ring, span, &known))).ok();
            (ring, clip)
        });
        match cut.await {
            Ok((ring, clip)) => {
                self.ring = ring;
                clip
            }
            // The process ends: there was no thread for it any more.
            Err(_) => {
                self.clear();
                None
            }
        }
    }
}

/// The whole line, or the reason why not. The sound around it only makes it easier to hear: where there is less of it (the
/// recording started, or was paused, or a piece is missing there), the clip has less.
///
/// But an ear puts the edge of a line up to [`EDGE_MS`] inside its words. When sound got lost nearer than that, a word may be
/// cut there and nobody could tell: an engine writes "thirty five" for "thirty five thousand". Such a line has no clip.
pub(super) fn cut(ring: &Ring, mut span: Span, known: &Known) -> Result<Clip, NoClip> {
    let gone_ms = known.gone_ms;
    let quiet_to = |place_ms: u64| known.quiet.iter().any(|(_, to_ms)| *to_ms == place_ms);
    // The end of packed sound cannot be unpacked, so a hole begins a few milliseconds before the piece ends.
    let quiet_from = |place_ms: u64| {
        let mut began = known.quiet.iter().filter_map(|(from_ms, _)| *from_ms);
        began.any(|from_ms| from_ms.abs_diff(place_ms) < PACKET_MS)
    };
    let near = |is_quiet: bool| if is_quiet { 0 } else { EDGE_MS };
    if span.from_ms < gone_ms {
        return Err(NoClip::TooOld { since_ms: gone_ms });
    }
    span.before_ms = span.before_ms.min(span.from_ms - gone_ms);
    // One try for each end that is short, and one for the clip.
    let mut tries = 3;
    loop {
        tries -= 1;
        let why = match ring.cut(
            span.side,
            span.from_ms,
            span.to_ms,
            span.before_ms,
            span.after_ms,
        ) {
            Err(why) if tries > 0 => why,
            done => return done,
        };
        match why {
            NoClip::Gap { to_ms, .. } if to_ms + near(quiet_to(to_ms)) <= span.from_ms => {
                span.before_ms = span.from_ms - to_ms
            }
            NoClip::TooOld { since_ms } if since_ms + EDGE_MS <= span.from_ms => {
                span.before_ms = span.from_ms - since_ms
            }
            NoClip::Gap { from_ms, .. } if from_ms >= span.to_ms + near(quiet_from(from_ms)) => {
                span.after_ms = from_ms - span.to_ms
            }
            NoClip::NotYet { until_ms } if until_ms >= span.to_ms + near(known.is_past) => {
                span.after_ms = until_ms - span.to_ms
            }
            why => return Err(why),
        }
    }
}

#[cfg(test)]
mod tests {
    use madad_sound::frame::{Format, Packet, read, write};

    use super::*;

    /// 100 ms of silence, as an app sends it: plain samples.
    fn piece(side: Side, start_ms: u64) -> (Message, usize) {
        let packets: Vec<Packet> = (0..5)
            .map(|_| Packet::new(Format::Plain, &[0; 640]).unwrap())
            .collect();
        let sent = write(side, start_ms, &packets).unwrap();
        (read(sent.as_ref()).unwrap(), sent.as_ref().len() - 10)
    }

    fn filled(
        meter: &std::sync::Arc<Meter>,
        places: impl IntoIterator<Item = u64>,
        now: Instant,
    ) -> CallSound {
        let mut sound = CallSound::new(meter, cut);
        for start_ms in places {
            let (piece, bytes) = piece(Side::Them, start_ms);
            sound.push(piece, bytes, now).unwrap();
        }
        sound
    }

    fn line(from_ms: u64, to_ms: u64) -> Span {
        Span {
            side: Side::Them,
            from_ms,
            to_ms,
            before_ms: 300,
            after_ms: 300,
        }
    }

    #[test]
    fn sound_is_gone_90_seconds_after_it_came_though_nothing_new_comes() {
        let meter = Meter::for_all(10_000_000);
        let came = Instant::now();
        let mut sound = filled(&meter, (0..2_000).step_by(100), came);
        let all = meter.held();
        sound.age(came + Duration::from_secs(88));
        assert_eq!(meter.held(), all);
        sound.age(came + Duration::from_secs(89));
        assert_eq!(meter.held(), all / 2, "the older second is gone");
        sound.age(came + Duration::from_secs(90));
        assert_eq!(meter.held(), 0);
        // The recording stood still meanwhile: it goes on at 2,000 ms, and its sound is new.
        let (next, bytes) = piece(Side::Them, 2_000);
        assert_eq!(
            sound.push(next, bytes, came + Duration::from_secs(300)),
            Ok(())
        );
        sound.age(came + Duration::from_secs(389));
        assert!(meter.held() > 0);
    }

    /// Sends 100 ms of a side at `at_ms` on the relay's own clock.
    fn sends(sound: &mut CallSound, began: Instant, side: Side, start_ms: u64, at_ms: u64) {
        let (piece, bytes) = piece(side, start_ms);
        sound.push(piece, bytes, began + Duration::from_millis(at_ms)).unwrap();
    }

    /// Their sound up to 2,000 ms, a hole, and two seconds more. A line begins right behind the hole, and one ends right before
    /// it: whether both have a clip. `late_ms`: how late the last piece before the hole came, and all behind it.
    async fn has_clips(hole_ms: u64, (before_ms, behind_ms): (u64, u64), from_ms: u64) -> [Result<(), &'static str>; 2] {
        let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
        // Not at the start of the clock: the call was there before.
        let began = Instant::now();
        for start_ms in (from_ms..from_ms + 2_000).step_by(100) {
            let late_ms = if start_ms + 100 == from_ms + 2_000 { before_ms } else { 0 };
            sends(&mut sound, began, Side::Them, start_ms, start_ms - from_ms + late_ms);
        }
        let (ends, begins) = (from_ms + 2_000, from_ms + 2_000 + hole_ms);
        for start_ms in (begins..begins + 2_000).step_by(100) {
            sends(&mut sound, began, Side::Them, start_ms, start_ms - from_ms + behind_ms);
        }
        let now = began + Duration::from_millis(begins + 2_000 - from_ms + behind_ms);
        let mut clips = [Ok(()); 2];
        for (clip, (from_ms, to_ms)) in clips.iter_mut().zip([(ends - 1_000, ends), (begins, begins + 1_000)]) {
            let got = sound.cut(line(from_ms, to_ms), now).await.expect("the cut");
            *clip = got.map(|_| ()).map_err(|why| why.code());
        }
        clips
    }

    #[tokio::test]
    async fn a_side_that_was_quiet_has_its_lines_and_one_that_lost_sound_has_none_at_the_hole() {
        let (quiet, lost) = ([Ok(()); 2], [Err("gap"); 2]);
        for (hole_ms, late_ms, clips, what) in [
            (1_000, (0, 0), quiet, "a second of quiet"),
            (900, (0, 0), lost, "less than a second"),
            (100, (0, 0), lost, "one piece"),
            (60_000, (0, 0), quiet, "a minute of quiet"),
            (3_000, (1_000, 1_000), quiet, "sound that is a little late"),
            (3_000, (0, 1_001), lost, "late behind the hole: the connection was away"),
            (3_000, (1_001, 0), lost, "late before the hole: a queue was full"),
            (3_000, (5_000, 5_000), lost, "late all the time"),
        ] {
            // The same in the first minute and after three hours.
            for from_ms in [0, 10_800_000] {
                assert_eq!(has_clips(hole_ms, late_ms, from_ms).await, clips, "{what}, from {from_ms}");
            }
        }
    }

    /// How the two lines beside a hole of 3 seconds end, and one behind another hole like that. Their sound is in time on both
    /// ends, but for a pause of `stood_ms` in the first hole. `anew`: how often the sound starts anew there.
    async fn over_a_break(anew: usize, stood_ms: u64, from_ms: u64) -> [Result<(), &'static str>; 3] {
        let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
        let began = Instant::now();
        let mut now = began;
        for (n, begins_ms) in [0, 5_000, 10_000].into_iter().enumerate() {
            for _ in 0..if n == 1 { anew } else { 0 } {
                sound.starts_anew();
            }
            for start_ms in (begins_ms..begins_ms + 2_000).step_by(100) {
                let at_ms = start_ms + if n == 0 { 0 } else { stood_ms };
                sends(&mut sound, began, Side::Them, from_ms + start_ms, at_ms);
                now = began + Duration::from_millis(at_ms);
            }
        }
        let mut clips = [Ok(()); 3];
        for (clip, line_ms) in clips.iter_mut().zip([1_000, 5_000, 10_000]) {
            let line = line(from_ms + line_ms, from_ms + line_ms + 1_000);
            let got = sound.cut(line, now).await.expect("the cut");
            *clip = got.map(|_| ()).map_err(|why| why.code());
        }
        clips
    }

    #[tokio::test]
    async fn a_hole_over_two_connections_is_lost_and_the_next_quiet_is_quiet_again() {
        let (quiet, lost) = (Ok(()), Err("gap"));
        for from_ms in [0, 10_800_000] {
            assert_eq!(over_a_break(0, 0, from_ms).await, [quiet; 3], "one connection");
            assert_eq!(over_a_break(1, 0, from_ms).await, [lost, lost, quiet], "a new one");
            assert_eq!(over_a_break(2, 0, from_ms).await, [lost, lost, quiet], "two in a row");
            // After a pause all sound comes later than before, for as long as the call goes on.
            for stood_ms in [1_500, 8_000, 3_600_000] {
                assert_eq!(over_a_break(0, stood_ms, from_ms).await[1..], [lost; 2], "nobody said that it stood");
                let clips = over_a_break(1, stood_ms, from_ms).await;
                // After an hour the sound before the pause is gone.
                assert!(clips[0].is_err(), "stood for {stood_ms}");
                assert_eq!(clips[1..], [lost, quiet], "stood for {stood_ms}");
            }
        }
    }

    /// Only their last piece is lost with the old connection. Mine waited in the app and goes on over the new one from the same
    /// place, so nothing of it is missing there, and their side is quiet for a while.
    #[tokio::test]
    async fn my_sound_over_a_new_connection_does_not_say_that_theirs_was_quiet_where_it_begins() {
        for quiet_ms in [1_000, 1_500, 5_000] {
            for mine_from_ms in [2_800, 2_900, 2_910, 3_000] {
                let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
                let began = Instant::now();
                for start_ms in (0..2_900).step_by(100) {
                    sends(&mut sound, began, Side::Them, start_ms, start_ms);
                }
                sound.starts_anew();
                let theirs_ms = 3_000 + quiet_ms;
                for start_ms in (mine_from_ms..theirs_ms + 2_000).step_by(100) {
                    sends(&mut sound, began, Side::Me, start_ms, start_ms);
                    if start_ms >= theirs_ms {
                        sends(&mut sound, began, Side::Them, start_ms / 100 * 100, start_ms);
                    }
                }
                let now = began + Duration::from_millis(theirs_ms + 2_000);
                let mut clips = [Ok(()); 2];
                for (clip, to_ms) in clips.iter_mut().zip([2_890, theirs_ms + 1_000]) {
                    let got = sound.cut(line(to_ms - 1_000, to_ms), now).await.expect("the cut");
                    *clip = got.map(|_| ()).map_err(|why| why.code());
                }
                assert_eq!(clips, [Err("gap"), Ok(())], "quiet for {quiet_ms}, mine from {mine_from_ms}");
            }
        }
    }

    /// The app had thrown sound away, and its new sound was faster than the news of that. A line that ended at such a hole, and one that
    /// begins there, may have lost a word; a quiet from well before the news stays quiet.
    #[tokio::test]
    async fn a_hole_right_before_the_news_that_the_sound_had_stopped_is_lost() {
        for (at_ms, clips) in [
            (None, [Ok(()); 2]),
            (Some(5_000), [Err("gap"); 2]),
            // What goes on began before the place where the recording is.
            (Some(5_100), [Err("gap"); 2]),
            (Some(6_500), [Err("gap"); 2]),
            (Some(6_501), [Ok(()); 2]),
            // The clock of the app is at another place than its sound.
            (Some(0), [Err("gap"); 2]),
        ] {
            let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
            let began = Instant::now();
            for start_ms in (0..2_000).chain(5_000..7_000).step_by(100) {
                sends(&mut sound, began, Side::Them, start_ms, start_ms);
            }
            if let Some(at_ms) = at_ms {
                sound.stops_or_goes_on(at_ms);
            }
            let now = began + Duration::from_secs(7);
            for (from_ms, clip) in [1_000, 5_000].into_iter().zip(clips) {
                let got = sound.cut(line(from_ms, from_ms + 1_000), now).await.expect("the cut");
                assert_eq!(got.map(|_| ()).map_err(|why| why.code()), clip, "news at {at_ms:?}, line from {from_ms}");
            }
        }
    }

    #[tokio::test]
    async fn a_piece_that_the_call_does_not_take_is_lost_and_what_is_quiet_behind_it_is_quiet() {
        for (hole_ms, waits_ms, clip) in [
            // The line begins in a piece that was not taken.
            (0, 0, Err("gap")),
            (900, 900, Err("gap")),
            (1_000, 1_000, Ok(())),
            (3_000, 2_500, Ok(())),
            // Both came nearly together, so something kept them, and what was between them.
            (3_000, 2_499, Err("gap")),
            (3_000, 0, Err("gap")),
        ] {
            let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
            let began = Instant::now();
            sends(&mut sound, began, Side::Them, 0, 0);
            let missed = piece(Side::Them, 5_000).0;
            sound.misses(&missed, began + Duration::from_secs(5));
            let from_ms = 5_100 + hole_ms;
            for start_ms in (from_ms..from_ms + 2_000).step_by(100) {
                sends(&mut sound, began, Side::Them, start_ms, 5_000 + waits_ms + start_ms - from_ms);
            }
            let now = began + Duration::from_millis(7_000 + waits_ms);
            let got = sound.cut(line(from_ms, from_ms + 1_000), now).await.expect("the cut");
            assert_eq!(got.map(|_| ()).map_err(|why| why.code()), clip, "{hole_ms} in {waits_ms}");
        }
    }

    #[tokio::test]
    async fn over_a_new_connection_nobody_says_that_nothing_more_comes_of_an_older_line() {
        // Where my sound over the new connection begins and ends, and where theirs goes on. The line ends at 3,000 ms with all of
        // their sound that was there before.
        for (mine_ms, theirs_ms, clip) in [
            (0..0, 3_000, Err("not_yet")),
            (3_100..5_000, 3_000, Err("not_yet")),
            (2_600..5_000, 3_000, Err("not_yet")),
            // Mine may have waited in the app while a piece of theirs went and got lost.
            (3_000..5_000, 3_000, Err("not_yet")),
            (2_500..5_000, 3_000, Err("not_yet")),
            // The end of theirs came over the new connection, but mine began there too late to say anything.
            (2_600..5_000, 2_700, Err("not_yet")),
            (2_500..3_400, 2_700, Err("not_yet")),
            // Both were there well before the line ended.
            (2_500..3_500, 2_700, Ok(())),
            (2_500..5_000, 2_900, Ok(())),
        ] {
            let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
            let began = Instant::now();
            for start_ms in (0..theirs_ms).step_by(100) {
                sends(&mut sound, began, Side::Them, start_ms, start_ms);
            }
            sound.starts_anew();
            for start_ms in (2_500..5_000).step_by(100) {
                if mine_ms.contains(&start_ms) {
                    sends(&mut sound, began, Side::Me, start_ms, start_ms);
                }
                if (theirs_ms..3_000).contains(&start_ms) {
                    sends(&mut sound, began, Side::Them, start_ms, start_ms);
                }
            }
            let now = began + Duration::from_secs(10);
            let got = sound.cut(line(2_000, 3_000), now).await.expect("the cut");
            assert_eq!(got.map(|_| ()).map_err(|why| why.code()), clip, "mine {mine_ms:?}, theirs from {theirs_ms}");
        }
    }

    #[tokio::test]
    async fn a_side_that_begins_later_was_quiet_since_the_other_one_began() {
        for (mine_ms, theirs_ms, clip) in [
            (0, 1_000, Ok(())),
            (0, 900, Err("gap")),
            // Mine begins in the call too, so nobody knows what was before it.
            (5_000, 6_000, Ok(())),
            (5_000, 5_900, Err("gap")),
            (5_000, 5_000, Err("gap")),
        ] {
            for cleared in [false, true] {
                let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
                let began = Instant::now();
                if cleared {
                    // What was before all of it was forgotten says nothing about the sound behind it.
                    sends(&mut sound, began, Side::Them, 0, 0);
                    sound.clear();
                }
                let (mine_ms, theirs_ms) = (mine_ms + 200, theirs_ms + 200);
                for start_ms in (mine_ms..9_000).step_by(100) {
                    sends(&mut sound, began, Side::Me, start_ms, start_ms);
                    if start_ms >= theirs_ms {
                        sends(&mut sound, began, Side::Them, start_ms, start_ms);
                    }
                }
                let now = began + Duration::from_secs(9);
                let got = sound.cut(line(theirs_ms, theirs_ms + 1_000), now).await.expect("the cut");
                assert_eq!(got.map(|_| ()).map_err(|why| why.code()), clip, "{mine_ms}, {theirs_ms}, {cleared}");
            }
        }
    }

    #[tokio::test]
    async fn a_line_at_the_end_of_the_sound_needs_to_know_that_nothing_more_comes() {
        for (mine_until_ms, clip) in [(0, Err("not_yet")), (3_400, Err("not_yet")), (3_500, Ok(())), (4_000, Ok(()))] {
            let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
            let began = Instant::now();
            for start_ms in (0..3_000).step_by(100) {
                sends(&mut sound, began, Side::Them, start_ms, start_ms);
            }
            for start_ms in (0..mine_until_ms).step_by(100) {
                sends(&mut sound, began, Side::Me, start_ms, start_ms);
            }
            let now = began + Duration::from_secs(4);
            let got = sound.cut(line(2_000, 3_000), now).await.expect("the cut");
            assert_eq!(got.map(|_| ()).map_err(|why| why.code()), clip, "mine up to {mine_until_ms}");
        }
        // Mine is further, but it lost a piece itself or waited somewhere: theirs may have lost its last word there.
        for (lost, late_ms, clip) in [
            (0..0, 0, Ok(())),
            (0..0, 1_000, Ok(())),
            (0..0, 1_001, Err("not_yet")),
            (2_500..3_000, 0, Err("not_yet")),
            (3_000..3_500, 0, Err("not_yet")),
            (3_000..3_500, 2_500, Err("not_yet")),
            // Before the line it says nothing about its end.
            (1_000..1_500, 0, Ok(())),
        ] {
            let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
            let began = Instant::now();
            for start_ms in (0..3_000).step_by(100) {
                sends(&mut sound, began, Side::Them, start_ms, start_ms);
            }
            for start_ms in (0..5_000).step_by(100).filter(|start| !lost.contains(start)) {
                let late_ms = if start_ms < 3_000 { 0 } else { late_ms };
                sends(&mut sound, began, Side::Me, start_ms, start_ms + late_ms);
            }
            let now = began + Duration::from_millis(5_000 + late_ms);
            let got = sound.cut(line(2_000, 3_000), now).await.expect("the cut");
            let got = got.map(|_| ()).map_err(|why| why.code());
            assert_eq!(got, clip, "mine lost {lost:?} and is {late_ms} late");
        }
        // The end of the line came to me too late, and only what follows is in time again: a queue was full meanwhile, and their last
        // piece may have been too much for it.
        for (late_ms, clip) in [(1_000, Ok(())), (1_001, Err("not_yet"))] {
            let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
            let began = Instant::now();
            for start_ms in (0..3_000).step_by(100) {
                sends(&mut sound, began, Side::Them, start_ms, start_ms);
            }
            for start_ms in (0..5_000).step_by(100) {
                let late_ms = if start_ms == 3_000 { late_ms } else { 0 };
                sends(&mut sound, began, Side::Me, start_ms, start_ms + late_ms);
            }
            let got = sound.cut(line(2_000, 3_000), began + Duration::from_secs(6)).await.expect("the cut");
            assert_eq!(got.map(|_| ()).map_err(|why| why.code()), clip, "the piece behind the line was {late_ms} late");
        }
        // Theirs is always later than mine: mine has to be so much further.
        for (later_ms, mine_until_ms, clip) in [
            (0, 3_500, Ok(())),
            (400, 3_800, Err("not_yet")),
            (400, 3_900, Ok(())),
            (900, 4_300, Err("not_yet")),
            (900, 4_400, Ok(())),
        ] {
            let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
            let began = Instant::now();
            for at_ms in (0..5_000).step_by(100) {
                if at_ms < mine_until_ms {
                    sends(&mut sound, began, Side::Me, at_ms, at_ms);
                }
                if (later_ms..later_ms + 3_000).contains(&at_ms) {
                    sends(&mut sound, began, Side::Them, at_ms - later_ms, at_ms);
                }
            }
            let got = sound.cut(line(2_000, 3_000), began + Duration::from_secs(6)).await.expect("the cut");
            assert_eq!(got.map(|_| ()).map_err(|why| why.code()), clip, "{later_ms} later, mine up to {mine_until_ms}");
        }
        // Nobody sends anything any more, for however long: the recording is paused or over right behind the last word, or its last
        // sound waits somewhere, or the app has thrown it away. Nobody can tell.
        for waits_ms in [0, 1_999, 2_000, 60_000] {
            let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
            let began = Instant::now();
            for start_ms in (0..3_000).step_by(100) {
                for side in [Side::Them, Side::Me] {
                    sends(&mut sound, began, side, start_ms, start_ms);
                }
            }
            let now = began + Duration::from_millis(2_900 + waits_ms);
            let got = sound.cut(line(2_000, 3_000), now).await.expect("the cut");
            assert_eq!(got.map(|_| ()).map_err(|why| why.code()), Err("not_yet"), "nothing for {waits_ms}");
            // Its own sound behind the line is enough at any time.
            let got = sound.cut(line(1_850, 2_850), now).await.expect("the cut");
            assert_eq!(got.map(|_| ()).map_err(|why| why.code()), Ok(()), "a line that ends before, nothing for {waits_ms}");
        }
    }

    #[tokio::test]
    async fn two_clocks_that_run_apart_make_nobody_late() {
        let mut sound = CallSound::new(&Meter::for_all(10_000_000), cut);
        let began = Instant::now();
        // Three hours, and the recording clock loses a second in each.
        let late = |place_ms: u64| place_ms + place_ms / 3_600;
        for start_ms in (0..10_800_000).step_by(1_000) {
            sends(&mut sound, began, Side::Them, start_ms, late(start_ms));
            sound.age(began + Duration::from_millis(late(start_ms)));
        }
        let from_ms = 10_800_000;
        for start_ms in (from_ms..from_ms + 2_000).step_by(100) {
            sends(&mut sound, began, Side::Them, start_ms, late(start_ms));
        }
        let now = began + Duration::from_millis(late(from_ms + 2_000));
        let got = sound.cut(line(from_ms, from_ms + 1_000), now).await.expect("the cut");
        assert_eq!(got.map(|_| ()).map_err(|why| why.code()), Err("gap"), "900 ms between two pieces");
        for start_ms in (from_ms + 4_000..from_ms + 6_000).step_by(100) {
            sends(&mut sound, began, Side::Them, start_ms, late(start_ms));
        }
        let now = began + Duration::from_millis(late(from_ms + 6_000));
        let got = sound.cut(line(from_ms + 4_000, from_ms + 5_000), now).await.expect("the cut");
        assert_eq!(got.map(|_| ()).map_err(|why| why.code()), Ok(()), "two seconds of quiet");
    }

    #[tokio::test]
    async fn a_line_has_the_sound_around_it_that_there_is_and_never_less_than_itself() {
        let meter = Meter::for_all(10_000_000);
        let now = Instant::now();
        let mut sound = filled(
            &meter,
            (0..1_000).step_by(100).chain((1_200..3_000).step_by(100)),
            now,
        );
        for (from_ms, to_ms, clip) in [
            (1_600, 2_000, Ok((1_300, 2_300))),
            (100, 400, Ok((0, 700))),
            (1_350, 2_000, Ok((1_200, 2_300))),
            (600, 850, Ok((300, 1_000))),
            (2_500, 2_850, Ok((2_200, 3_000))),
            // Nearer than an ear can be off a word may be cut there.
            (1_349, 2_000, Err("gap")),
            (600, 851, Err("gap")),
            (2_500, 2_851, Err("not_yet")),
            (900, 1_300, Err("gap")),
            (2_900, 3_100, Err("not_yet")),
            (900, 900, Err("empty")),
        ] {
            let got = sound.cut(line(from_ms, to_ms), now).await.expect("the cut");
            assert_eq!(
                got.map(|c| (c.from_ms(), c.to_ms()))
                    .map_err(|why| why.code()),
                clip,
                "{from_ms} to {to_ms}"
            );
        }
        assert!(meter.held() > 0, "the ring came back");

        sound.clear();
        assert_eq!(meter.held(), 0);
        let got = sound.cut(line(1_600, 2_000), now).await.expect("the cut");
        assert_eq!(got.map(|_| ()), Err(NoClip::TooOld { since_ms: 3_000 }));
        // After a pause: the first line starts where the old sound ended.
        for start_ms in (3_000..4_000).step_by(100) {
            let (piece, bytes) = piece(Side::Them, start_ms);
            sound.push(piece, bytes, now).unwrap();
        }
        let got = sound
            .cut(line(3_100, 3_500), now)
            .await
            .expect("the cut")
            .map_err(|why| why.code());
        assert_eq!(got.map(|c| (c.from_ms(), c.to_ms())), Ok((3_000, 3_800)));
    }
}
